# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_application.py
# Module Type: Qt desktop composition
# Purpose: Run the Qt WinApp frontend in one supervised event loop.
# Responsibilities: Compose the shell, navigation, tray, layout, settings,
#   supported workspaces and sanitized startup/readiness diagnostics.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Own Qt presentation and delegate profile operations to their shared owners."""

from contextlib import contextmanager
from dataclasses import dataclass, replace
import logging
import os
from pathlib import Path
import platform
import sys
import time
from threading import Event
from typing import Callable, Iterator, Literal

from PySide6.QtCore import (
    QEventLoop, QMessageLogContext, QObject, QtMsgType, QSize, Qt, QTimer, QUrl, Slot,
    qInstallMessageHandler, qVersion,
)
from PySide6.QtGui import (
    QAction, QCloseEvent, QDesktopServices, QIcon, QKeySequence, QMoveEvent, QResizeEvent,
)
from PySide6.QtQuick import QQuickWindow
from PySide6.QtWidgets import (
    QApplication, QButtonGroup, QDialog, QFileDialog, QFrame, QHBoxLayout, QInputDialog, QLabel,
    QMainWindow, QMenu, QMenuBar, QMessageBox, QPlainTextEdit, QScrollArea, QSizePolicy,
    QSystemTrayIcon, QTabWidget, QVBoxLayout, QWidget,
)

from .watcher.capture_session import CaptureCommands, CaptureStatus
from .config import load_ui_language
from .desktop_connection import ConnectionActions, DependencyActions, RuntimeSettings, RuntimeValues
from .flight_dispatch_owner import live_dispatch_identity, load_live_dispatch
from .flight_jobs import FlightPreferences
from .import_commands import ImportActions
from .flight_report_translations import tr
from .flight_simbrief import identity_query
from .game_presence import GamePresence
from .gui_backend_profile import GuiProfileWork
from .localization import configure_language, current_language, gettext
from .models import ActivityEvent
from .qt_ai import AiWorkerFactory, QtAiWorker
from .qt_capture import QtCapture
from .qt_command_help import QtCommandHelp
from .qt_flight_reports import QtFlightReports
from .qt_import import QtImport
from .qt_operator_views import QtOperatorViews
from .qt_overlay import OverlayDesigner
from .qt_overlay_guide import QtOverlayGuide
from .qt_photos import QtPhotos
from .photos.qt.support import LinkWriteOwner
from .qt_read_lane import QtReadLane
from .qt_settings import QtSettings
from .qt_shell import QtAppHeader
from .qt_theme import ActionButton, apply_qt_theme, qt_icon
from .qt_update import QtUpdater
from .overlay.runtime import OverlayRuntime
from .flight_telemetry import FlightTelemetry
from .state_store import ActivityWriter, JobStateStore
from .support_report import (
    build_support_report, format_live_support_snapshot, format_overlay_support,
    format_support_incidents, format_utc_preference_support,
    format_watch_incident_support,
    redact_support_text, save_support_report,
)
from .translation_catalog.watcher_translation_catalog import recovery_text
from .ui_layout import (
    HEADER_WORKSPACE_GAP, PHOTOS_TREE_WIDTH, SHELL_ICON_BUTTON_EDGE, SHELL_INSETS, SHELL_RAIL_GAP,
    UI_LAYOUT_CLOSE_FLUSH_SECONDS, UI_LAYOUT_SAVE_DELAY_MS, WATCHER_HEADER_METRIC_MIN_CELLS,
    WATCHER_WINDOW_GEOMETRY, WATCHER_WINDOW_MINIMUM,
    AsyncLayoutWriter, ViewLayoutState, _clamp_ui_layout_state, _read_ui_layout,
)
from .ui_palette import PALETTE
from .watcher.update_policy import FINISH_INSPECTION_RETRY_SECONDS
from .windows_startup import ACTIVATION_POLL_MS

_ICON_PATH = Path(__file__).resolve().parents[1] / "assets" / "tray-icon.png"

QT_WINDOW_MINIMUM = WATCHER_WINDOW_MINIMUM
# Purpose: Keep header artwork within its native control slots.
# Type: int. Units: logical pixels. Scope: Qt header glyph slots.
# Consumers: QtWindow header construction and updates. Rationale: 16 fits the header.
SHELL_HEADER_ICON_SIZE = 16
# Purpose: Match the small activity-monitor light in the reference header.
# Type: int. Units: logical pixels. Scope: Qt header status marker.
# Consumers: QtWindow._build_header. Rationale: 12 px fits the monitor cell.
SHELL_MONITOR_ICON_SIZE = 12
# Purpose: Keep the monitor indicator within a stable header cell.
# Type: int. Units: logical pixels. Scope: Qt header monitor slot.
# Consumers: QtWindow._build_header. Rationale: the 12 px dot sits in a 16 px cell.
SHELL_MONITOR_SLOT_EDGE = 16
# Purpose: Keep the brand prominent across native font rendering differences.
# Type: int. Units: points. Scope: Qt header brand only.
# Consumers: QtWindow._build_header. Rationale: 24 pt gives the measured
# desktop glyph height on the hosted macOS parity capture.
SHELL_BRAND_POINTS = 24
# Purpose: Keep semantic text glyphs legible in the compact navigation rail.
# Type: int. Units: points. Scope: Qt workspace glyphs.
# Consumers: QtWindow.__init__. Rationale: the reference rail uses 12 pt glyphs.
SHELL_RAIL_GLYPH_POINTS = 12
# Purpose: Use the shared glyph raster where the theme draws that symbol.
# Type: int. Units: logical pixels. Scope: Qt workspace raster icons.
# Consumers: QtWindow.__init__. Rationale: 20 is the common native icon edge.
SHELL_RAIL_ART_SIZE = 20
# Purpose: Keep the header tagline and version distinct from the brand.
# Type: int. Units: points. Scope: Qt tagline and version labels.
# Consumers: QtWindow._build_header. Rationale: the native Qt fallback renders
# the shared 8 pt token smaller on macOS, so 9 pt retains its measured height.
SHELL_HEADER_EYEBROW_POINTS = 9
# Purpose: Preserve the reference footer's compact but readable card insets.
# Type: tuple[int, int, int, int]. Units: logical pixels, left/top/right/bottom.
# Scope: latest-activity footer. Consumers: QtWindow._build_footer.
# Rationale: 12 px horizontal and 8 px vertical padding align the footer.
SHELL_FOOTER_INSETS = (12, 8, 12, 8)
# Purpose: Retain the reference history trigger in the latest-activity strip.
# Type: int. Units: logical pixels. Scope: Qt footer history action.
# Consumers: QtWindow._build_footer. Rationale: 24 with 16 pixels of padding
# matches the 40-pixel activity card.
SHELL_FOOTER_ACTION_EDGE = 24
# Purpose: Keep compact gutters inside header and footer badges.
# Type: tuple[int, int, int, int]. Units: logical pixels. Scope: metric layout.
# Consumers: QtWindow. Rationale: Shared card footprint and vertical rhythm.
SHELL_BADGE_INSETS = (8, 4, 8, 4)
# Purpose: Cap the optional Activity flush delay before shell close.
# Type: float. Units: seconds. Scope: final Qt shell shutdown.
# Consumers: QtWindow.closeEvent and QtWindow._poll_activity_close.
# Rationale: A one-second ceiling covers the local writer's 50 ms batch window.
QT_ACTIVITY_FLUSH_SECONDS = 1.0
# Purpose: Keep Qt's final optional-write observation responsive without busy polling.
# Type: int. Units: milliseconds. Scope: Qt Activity and layout flushes at close.
# Consumers: QtWindow._schedule_activity_close_poll and QtWindow.__init__.
# Rationale: A 25 ms observation keeps the event loop responsive and close bounded.
QT_ACTIVITY_CLOSE_POLL_MS = 25
# Purpose: Limit repeat reads while an exact startup journal is unavailable.
# Type: int. Units: milliseconds. Scope: one Qt child before its first frame.
# Consumers: _recover_startup_work. Rationale: A half-second cadence spaces
# complete profile rechecks and leaves time for normal startup supervision.
QT_PROFILE_RECHECK_MS = 500
# Purpose: Limit repeated local reads during a long Watcher storage outage.
# Type: float. Units: seconds. Scope: one open Qt profile recovery owner.
# Consumers: QtProfileRecovery._finish_check. Rationale: A 30-second ceiling
# keeps unattended recovery responsive after backoff without a tight retry loop.
QT_PROFILE_RECHECK_MAX_SECONDS = 30.0
# Purpose: Space successive rechecks while the original queue is unavailable.
# Type: int. Units: multiplier. Scope: one open Qt profile recovery owner.
# Consumers: QtProfileRecovery._finish_check. Rationale: Doubling reduces
# repeated full profile reads quickly while preserving the bounded ceiling.
QT_PROFILE_RECHECK_BACKOFF_FACTOR = 2
# Purpose: Coalesce visible Activity reloads while workers continuously publish.
# Type: int. Units: milliseconds. Scope: one visible Activity refresh batch.
# Consumers: QtWindow._record_activity. Rationale: Five seconds keeps the
# visible history current while bounding repeated log and history reads.
QT_ACTIVITY_REFRESH_MS = 5000
# Purpose: Show connection or SimBrief feedback outside its owning workspace.
# Type: int. Units: milliseconds. Scope: existing Qt latest-activity footer.
# Consumers: QtWindow._show_operation_status.
# Rationale: Five seconds lets the operator read the result without replacing history.
DISPATCH_STATUS_DURATION_MS = 5000
# Purpose: Keep native Qt diagnostics bounded before the shared rotating logger.
# Type: int. Units: characters. Scope: One Qt message line.
# Consumers: _qt_log_message. Rationale: Startup diagnostics must be concise.
QT_LOG_MESSAGE_CHARS = 800
_QT_LOG_LEVELS = {
    QtMsgType.QtDebugMsg: logging.DEBUG,
    QtMsgType.QtInfoMsg: logging.INFO,
    QtMsgType.QtWarningMsg: logging.WARNING,
    QtMsgType.QtCriticalMsg: logging.ERROR,
    QtMsgType.QtFatalMsg: logging.CRITICAL,
}


def _qt_log_message(
    message_type: QtMsgType, context: QMessageLogContext, message: str,
) -> None:
    """Send bounded, redacted Qt runtime messages to the configured Python log.

    Args:
        message_type (QtMsgType): Native Qt severity for the diagnostic.
        context (QMessageLogContext): Native category metadata.
        message (str): Qt diagnostic text to sanitize before persistence.
    Returns:
        None: Writes the message without forwarding it to stderr.
    """
    logger = logging.getLogger("qt")
    level = _QT_LOG_LEVELS.get(message_type, logging.WARNING)
    if not logger.isEnabledFor(level):
        return
    category = context.category or "default"
    entry = redact_support_text(f"Qt [{category}]: {message}")
    logger.log(level, "%s", " ".join(entry.split())[:QT_LOG_MESSAGE_CHARS])


@contextmanager
def _qt_log_capture() -> Iterator[None]:
    """Install Qt-to-Python logging for one runtime and restore its predecessor.

    Returns:
        Iterator[None]: Context manager that captures native Qt diagnostics
            until the wrapped runtime exits.

    Yields:
        None: Runs code with bounded Qt messages routed to the configured logger.
    """
    previous_handler = qInstallMessageHandler(_qt_log_message)
    try:
        yield
    finally:
        qInstallMessageHandler(previous_handler)


@dataclass(frozen=True)
class _DeferredClose:
    """Keep the original close choice while one exact command finishes.

    Attributes:
        generation (int): Exact Settings generation or retained owner identity.
        relaunch (bool): Whether the operator selected Restart.
        notice (str): Exact status text owned by this deferred close.
        watcher_start (bool): Whether the close waits for canceled startup work.
        finish_identity (int | None): Exact ordinary Finish owner, if any.
        contextual_target_identity (int): Captured temporary upload target identity.
        utc_generation (int): Exact UTC command generation, if any.
        utc_owner_identity (int): Exact physical UTC owner identity, if any.
        capture_commands_identity (int): Capture command owner identity for UTC.
        link_write_owner (LinkWriteOwner | None): Exact accepted Photos link token.
    """

    generation: int
    relaunch: bool
    notice: str
    watcher_start: bool = False
    finish_identity: int | None = None
    contextual_target_identity: int = 0
    utc_generation: int = 0
    utc_owner_identity: int = 0
    capture_commands_identity: int = 0
    link_write_owner: LinkWriteOwner | None = None


@dataclass(frozen=True)
class RecoveredQtStartupWork:
    """Carry verified commands and the exact recovery presentation choice.

    Attributes:
        work (GuiProfileWork): Complete read-only profile admission result.
        capture (CaptureCommands | None): Existing capture commands, absent for
            an Import-only review result.
        import_actions (ImportActions): Shared commands for the current profile.
        runtime_settings (RuntimeSettings): Existing settings owner.
        is_current (Callable[[], bool] | None): Lock-free publication veto.
        settings_values (RuntimeValues | None): Exact checked settings snapshot.
        flight_preferences (FlightPreferences | None): Checked flight preferences.
        recovery_kind (Literal['finish', 'import_review']): UI path to apply
            without granting a new worker admission.
    """

    work: GuiProfileWork
    capture: CaptureCommands | None
    import_actions: ImportActions
    runtime_settings: RuntimeSettings
    is_current: Callable[[], bool] | None = None
    settings_values: RuntimeValues | None = None
    flight_preferences: FlightPreferences | None = None
    recovery_kind: Literal['finish', 'import_review'] = 'finish'


QtStartupWorkProbe = Callable[[], RecoveredQtStartupWork | Literal[False] | None]


class QtProfileRecovery(QObject):
    """Keep one exact profile inspection through startup and the open shell."""

    def __init__(self, verify: QtStartupWorkProbe) -> None:
        """Bind the complete launcher recheck before opening any upload owner.

        Args:
            verify (QtStartupWorkProbe): Background verifier returning current
                commands, False on permanent refusal, or None to retry.
        Returns:
            None: One empty read lane follows the same startup recovery intent.
        """
        super().__init__()
        self._verify = verify
        self._result: RecoveredQtStartupWork | Literal[False] | None = None
        self._pending = True
        self._window_open = False
        self._reading = Event()
        self._started_at = time.monotonic()
        self._next_probe = 0.0
        self._retry_delay = FINISH_INSPECTION_RETRY_SECONDS
        self._lane = QtReadLane[RecoveredQtStartupWork | Literal[False]](
            self._receive, self._finish_check, self,
        )

    def pending(self) -> bool:
        """Report whether the original profile observation is still owned.

        Returns:
            bool: True while it can retry or publish an eligible admission.
        """
        return self._pending

    def support_snapshot(self, *, import_review: bool) -> str:
        """Report the cached lifetime of this exact background verification.

        Args:
            import_review (bool): True for an Import recheck, False for a
                retained Watcher Finish verification.
        Returns:
            str: Fixed scope, age, physical read state and next observation.
        """
        now = time.monotonic()
        scope = 'paused Import' if import_review else 'Watcher Finish'
        reading = self._reading.is_set()
        if self._lane.busy():
            phase = 'reading' if reading else 'settling'
            next_check = 'after the current observation'
        else:
            phase = 'waiting'
            next_check = f'{max(0.0, self._next_probe - now):.1f}s'
        return (
            f'Local profile recheck: {scope}, {phase}, age {now - self._started_at:.1f}s, '
            f'physical read: {"live" if reading else "idle"}, next check: {next_check}'
        )

    def poll(self, *, admit: bool = True, window_open: bool = False) -> RecoveredQtStartupWork | None:
        """Observe an ordered completion and admit only current verified work.

        Args:
            admit (bool): The shell has no competing protected owner.
            window_open (bool): The first-frame budget has yielded to live recovery.
        Returns:
            RecoveredQtStartupWork | None: Complete current commands at most
                once, or None while these commands are unavailable.
        """
        if not self._pending:
            return None
        self._window_open = window_open
        self._lane.observe()
        if self._lane.busy():
            return None
        result, self._result = self._result, None
        if result is False:
            self.close()
            return None
        if (result is not None and admit
                and (result.is_current is None or result.is_current())):
            self.close()
            return result
        if admit and time.monotonic() >= self._next_probe:
            self._lane.submit(self._inspect)
        return None

    def close(self) -> None:
        """Withdraw admission without treating a held local call as cancelled.

        Returns:
            None: A late physical read can finish but cannot mount commands.
        """
        self._pending = False
        self._result = None
        self._lane.close()

    def _inspect(
        self, cancelled: Event,
        publish: Callable[[RecoveredQtStartupWork | Literal[False]], None],
    ) -> None:
        """Reopen owned storage on the same bounded background read lane.

        Args:
            cancelled (Event): Publication fence for the current inspection.
            publish (Callable[[RecoveredQtStartupWork | Literal[False]], None]):
                Receiver for an exact admission or a final refusal.
        Returns:
            None: Publishes a current decision after the verification returns.
        """
        if cancelled.is_set():
            return
        self._reading.set()
        try:
            result = self._verify()
        finally:
            self._reading.clear()
        if result is not None and not cancelled.is_set():
            publish(result)

    def _receive(self, result: RecoveredQtStartupWork | Literal[False]) -> None:
        """Retain the result until the original read retires in FIFO order.

        Args:
            result (RecoveredQtStartupWork | Literal[False]): Exact worker decision.
        Returns:
            None: Defers all widget changes to the shell's admission poll.
        """
        self._result = result

    def _finish_check(self, failure: str) -> None:
        """Space completed attempts without creating another physical reader.

        Args:
            failure (str): Sanitized exception class from the read lane, if any.
        Returns:
            None: Sets the next observation time on a monotonic clock.
        """
        if failure:
            logging.debug('Could not recheck saved desktop work: %s', failure)
        if self._window_open:
            self._next_probe = time.monotonic() + self._retry_delay
            self._retry_delay = min(
                QT_PROFILE_RECHECK_MAX_SECONDS,
                self._retry_delay * QT_PROFILE_RECHECK_BACKOFF_FACTOR,
            )


@dataclass(frozen=True)
class _CapturePresentation:
    """Keep the most recent folder and destination labels separate from authority."""

    target_label: str
    linked_selected: bool
    delete_uploaded: bool | None
    report_target: tuple[str, str] | None


class QtWindow(QMainWindow):
    """Own the visible Qt shell and its restart and tray lifecycle."""

    def __init__(
        self, profile: Path, version: str, gallery_address: str, history_limit: int,
        close_to_tray: bool, *, ai_factory: AiWorkerFactory | None = None,
        redact_ai: Callable[[str], str] | None = None,
        import_actions: ImportActions | None = None,
        capture: CaptureCommands | None = None, recoverable_capture: bool = False,
        runtime_settings: RuntimeSettings | None = None, connections: ConnectionActions | None = None,
        dependencies: DependencyActions | None = None,
        import_state_unverified: bool = False,
        capture_queue_unavailable: bool = False,
        flight_telemetry: FlightTelemetry | None = None,
    ) -> None:
        """Compose native pages and restore shared window geometry.

        Args:
            profile (Path): Profile owned for the complete desktop process.
            version (str): Current WinApp application version.
            gallery_address (str): Saved non-secret URL suggested by Photos.
            history_limit (int): Shared bound for recent Activity records.
            close_to_tray (bool): Saved preference for hiding on window close.
            ai_factory (AiWorkerFactory | None): Optional existing Windows
                legacy AI mode owner, bound to the saved profile.
            redact_ai (Callable[[str], str] | None): Credential-aware worker
                event redactor, or None for an isolated profile.
            import_actions (ImportActions | None): Available manual import
                commands for the profile's exact current connection mode.
            capture (CaptureCommands | None): Available shared Watcher and
                Flight owner for the saved connection.
            recoverable_capture (bool): An exact pending plan is available for review.
            runtime_settings (RuntimeSettings | None): Existing writable profile settings.
            connections (ConnectionActions | None): Shared explicit upload mode transitions.
            dependencies (DependencyActions | None): Existing runtime diagnostics and repair operations.
            import_state_unverified (bool): Retained Import failed the local
                work verification and upload commands were withheld at startup.
            capture_queue_unavailable (bool): A known Watcher journal remained
                unavailable through the startup recheck.
            flight_telemetry (FlightTelemetry | None): Native acquisition shared
                by the launcher and any admitted recorder for this profile.
        Returns:
            None: Creates the Qt shell without automatically resuming a writer.
        """
        super().__init__()
        self.profile = profile
        self.version = version
        self.close_to_tray = close_to_tray
        self.restart_requested = False
        self._exiting = False
        self._shutdown_done = False
        self._exit_after_ai = False
        self._deferred_close: _DeferredClose | None = None
        self._profile_recovery: QtProfileRecovery | None = None
        self._profile_recovery_import_review = False
        self._history_limit = history_limit
        self._runtime_settings = runtime_settings
        self._connections = connections
        self.capture: QtCapture | None = None
        self._game_presence: GamePresence | None = None
        self._flight_telemetry = flight_telemetry or FlightTelemetry(
            lambda: str(runtime_settings.load().get('simconnect_dll_path', ''))
            if runtime_settings is not None else '',
        )
        self._overlay = OverlayRuntime(
            profile / "overlay", current_language(), version,
            live_demand=self._flight_telemetry.set_overlay,
            acquisition_status=self._flight_telemetry.diagnostics,
        )
        self._overlay.set_source(self._flight_telemetry.overlay_input)
        self._overlay_designer: OverlayDesigner | None = None
        self._overlay_guide: QtOverlayGuide | None = None
        self._overlay_restore_lane: QtReadLane[bool] | None = None
        self._overlay_dispatch_lane = QtReadLane[str](
            self._overlay_dispatch_message, self._overlay_dispatch_finished, self,
        )
        self._edit_focus: QWidget | None = None
        self._support_dialog: QDialog | None = None
        self._saved_reports_dialog: QDialog | None = None
        self._support_preview: QPlainTextEdit | None = None
        self._support_status: QLabel | None = None
        self._lightbox_active = False
        self._background_activity: dict[str, bool] = {
            'watcher': False, 'import': False, 'ai': False,
        }
        self._monitor_active: bool | None = None
        self._monitor_indicator: QLabel | None = None
        self._header_has_link = False
        self._support_lane = QtReadLane[str](self._show_support_report, self._finish_support_report, self)
        self._capture_presentation_lane = QtReadLane[_CapturePresentation](
            self._show_capture_context, lambda _failure: None, self,
        )
        self._report_presentation: tuple[str, str] | None = None
        self._presentation_capture_busy = False
        self._activity_timer = QTimer(self)
        self._activity_timer.setSingleShot(True)
        self._activity_timer.setInterval(QT_ACTIVITY_REFRESH_MS)
        self._activity_timer.timeout.connect(self._refresh_visible_activity)
        self._deferred_close_timer = QTimer(self)
        self._deferred_close_timer.setSingleShot(True)
        self._deferred_close_timer.setInterval(ACTIVATION_POLL_MS)
        self._deferred_close_timer.timeout.connect(self._continue_waiting_close)
        self._sanitize_worker = redact_ai or (lambda message: message)
        self._activity_writer = (
            ActivityWriter(JobStateStore(profile / 'upload_state.json', history_limit))
            if ai_factory is not None or import_actions is not None or capture is not None else None
        )
        self._activity_close_timer: QTimer | None = None
        self._activity_close_deadline: float | None = None
        self._activity_close_ready = False
        self._activity_close_reported = False
        self._layout_path = profile / "ui-layout.json"
        self._layout_writer = AsyncLayoutWriter(self._layout_path)
        self._layout_generation = 0  # No optional placement save has been submitted.
        self._layout_close_deadline: float | None = None
        self._layout_close_timer = QTimer(self)
        self._layout_close_timer.setSingleShot(True)
        self._layout_close_timer.setInterval(QT_ACTIVITY_CLOSE_POLL_MS)
        self._layout_close_timer.timeout.connect(self.close)
        self._layout_timer = QTimer(self)
        self._layout_timer.setInterval(UI_LAYOUT_SAVE_DELAY_MS)
        self._layout_timer.setSingleShot(True)
        self._layout_timer.timeout.connect(self._save_layout)
        self._tray: QSystemTrayIcon | None = None
        self._import_menu_actions: list[QAction] = []
        self._capture_menu_actions: list[QAction] = []
        self._tray_start_watcher_action: QAction | None = None
        self._tray_finish_watcher_action: QAction | None = None
        self._layout: ViewLayoutState | None = None
        name = gettext("PHP Gallery uploader")
        self.setWindowTitle(f"{name} {version}")
        icon = QIcon(str(_ICON_PATH))
        self.setWindowIcon(icon)
        root = QWidget()
        layout = QVBoxLayout(root)
        layout.setContentsMargins(*SHELL_INSETS)
        layout.setSpacing(HEADER_WORKSPACE_GAP)
        self._shell_layout = layout
        self._shell_margins = layout.contentsMargins()
        self._shell_spacing = layout.spacing()
        self.setCentralWidget(root)
        self.header = QtAppHeader(version)
        if sys.platform == 'darwin':
            self.header.brand.setStyleSheet(
                f"font-size: {SHELL_BRAND_POINTS}pt; font-weight: 700;",
            )
            for identity_label in (self.header.tagline, self.header.version):
                identity_label.setStyleSheet(f"font-size: {SHELL_HEADER_EYEBROW_POINTS}pt;")
        layout.addWidget(self.header)
        self.update_banner = QWidget()
        self.update_banner.setProperty("shellCard", True)
        update_row = QHBoxLayout(self.update_banner)
        update_row.setContentsMargins(*SHELL_BADGE_INSETS)
        self.update_label = QLabel()
        update_row.addWidget(self.update_label, stretch=1)
        update_row.addWidget(ActionButton(gettext("Open update"), self.check_updates, primary=True))
        self.update_banner.hide()
        layout.addWidget(self.update_banner)
        self.rail = QWidget()
        self.rail.setObjectName("workspace-rail")
        rail = QVBoxLayout(self.rail)
        rail.setContentsMargins(0, 0, 0, 0)
        rail.setSpacing(SHELL_RAIL_GAP)
        self.rail.setStyleSheet(
            'QPushButton[compactIcon="true"] {'
            f'border-radius: 8px; padding: 2px; font-size: {SHELL_RAIL_GLYPH_POINTS}pt;'
            '}'
        )
        self._navigation = QButtonGroup(self)
        self._nav_buttons: list[ActionButton] = []
        body = QHBoxLayout()
        body.setSpacing(SHELL_RAIL_GAP)
        body.addWidget(self.rail)
        self.updater = QtUpdater(profile, version, self.update_protected, self)
        self.updater.ready_to_exit.connect(self.exit_window)
        self.updater.release_changed.connect(self._update_offer)
        self.tabs = QTabWidget()
        self.tabs.setDocumentMode(True)
        self.tabs.tabBar().hide()
        body.addWidget(self.tabs, stretch=1)
        layout.addLayout(body, stretch=1)
        self.photos = QtPhotos(
            profile, gallery_address, connections, self.transfer_busy,
            capture.start_contextual if capture is not None else None,
            gallery_rename_busy=lambda: self.transfer_busy(allow_linked_rename=True),
            gallery_create_busy=lambda: self.transfer_busy(
                allow_failed_cleanup=True,
            ),
        )
        self.photos.choose_watcher_folder = self._choose_watcher_folder
        self.photos.contextual_watcher_blocked = lambda: (
            self.capture is not None and self.capture.defers_photos_start()
        )
        self.photos.splitter_moved.connect(self._schedule_layout_save)
        self.photos.watcher_start_requested.connect(
            self._cancel_profile_recovery_for_user_action,
        )
        self.operator = QtOperatorViews(
            profile, history_limit, self,
            open_import=lambda: self.show_page('import'), retry_import=self._retry_import_from_activity,
            open_folder=lambda: self.open_local(profile), open_log=self._open_log,
            open_support=self.open_support_report, copy_support=self.copy_diagnostics,
            sanitize=self._sanitize_worker,
        )
        self.flight_reports = QtFlightReports(
            profile / 'flights', self.operator.selected_flight_directory, capture, self._sanitize_worker,
            upload_selection=self.operator.saved_report_upload_selection,
        )
        self.flight_reports.finished.connect(self.operator.refresh)
        self.operator.flights.layout_body.addWidget(self.flight_reports)
        self.flight_reports.add_dispatch_action(self.operator.saved_flight_simbrief_button)
        self.import_flow: QtImport | None = None
        import_notice = (
            tr(current_language(), 'watcher_import_state_unverified')
            if import_state_unverified else ''
        )
        if import_actions is not None:
            self._attach_import(import_actions)
        elif import_notice:
            self.operator.imports.notice.setText(import_notice)
        import_scroll = QScrollArea()
        import_scroll.setWidgetResizable(True)
        import_scroll.setFrameShape(QFrame.Shape.NoFrame)
        import_scroll.setWidget(self.operator.imports)
        self.ai = QtAiWorker(
            ai_factory, self._sanitize_worker, runtime_settings, dependencies,
            self.settings_protected,
        )
        self.ai.stopped.connect(self._ai_finished)
        self.ai.status_event.connect(self._ai_event)
        self.ai.work_changed.connect(
            lambda active: self._set_background_activity('ai', active),
        )
        self.photos.work_changed.connect(self._capture_busy)
        self.updater.gate_changed.connect(self._capture_busy)
        self.updater.gate_changed.connect(lambda busy: self.ai.setEnabled(not busy))
        ai_host = QWidget()
        ai_layout = QVBoxLayout(ai_host)
        ai_layout.setContentsMargins(0, 0, 0, 0)
        ai_layout.addWidget(self.ai)
        ai_layout.addStretch()
        ai_scroll = QScrollArea()
        ai_scroll.setWidgetResizable(True)
        ai_scroll.setFrameShape(QFrame.Shape.NoFrame)
        ai_scroll.setWidget(ai_host)
        self.settings = QtSettings(
            profile, self.restart, runtime_settings, self.settings_protected, connections=connections,
        )
        self.settings.add_overlay_actions(self.open_overlay, self._open_overlay_guide)
        self.settings.interface_preference_blocked = lambda: (
            self.updater.gate.active or self._exiting or self._deferred_close is not None
            or self._exit_after_ai or self._layout_close_deadline is not None
            or self._activity_close_deadline is not None
        )
        self.settings.runtime_values_changed.connect(self.ai.accept_runtime_values)
        self.ai.accept_runtime_values(self.settings.cached_runtime_values())
        self.ai.set_runtime_save_handler(self.settings.submit_ai_runtime_draft)
        if dependencies is not None:
            self.settings.show_runtime_dependencies(self.ai.dependency_status(), self.ai.repair_dependencies)
            self.ai.runtime_changed.connect(self.settings.refresh_dependency_status)
        self.settings.batch_changed.connect(self.photos.set_batch_limit)
        self.settings.runtime_changed.connect(self._settings_applied)
        self.settings.manage_links_requested.connect(self.photos.manage_link)
        self.settings.revoke_requested.connect(self._request_key_revocation)
        if self.import_flow is None:
            self.operator.activity.retry.hide()
        watcher_host = QWidget()
        self._watcher_body = QVBoxLayout(watcher_host)
        self._watcher_body.setContentsMargins(0, 0, 0, 0)
        self._watcher_body.addStretch()
        self._watcher_scroll = QScrollArea()
        self._watcher_scroll.setWidgetResizable(True)
        self._watcher_scroll.setFrameShape(QFrame.Shape.NoFrame)
        self._watcher_scroll.setWidget(watcher_host)
        self._watcher_notice: QLabel | None = None
        if capture is None:
            watcher_notice = import_notice or gettext('Gallery connection is unavailable.')
            if capture_queue_unavailable:
                watcher_notice = recovery_text(
                    current_language(), 'watch_health_reason_journal_unavailable',
                )
            self._watcher_notice = QLabel(watcher_notice)
            self._watcher_notice.setObjectName('notice')
            self._watcher_notice.setWordWrap(True)
            self._watcher_body.insertWidget(0, self._watcher_notice)
        self.operator.flights.setObjectName("workspace-flight")
        self._pages = {
            "photos": self.photos,
            "watcher": self._watcher_scroll,
            "import": import_scroll,
            "activity": self.operator.activity,
            "flight": self._watcher_scroll,
            "ai": ai_scroll,
            "settings": self.settings,
        }
        self._workspace_labels = (
            ("photos", "▧", tr(current_language(), "photos_pane_title")),
            ("watcher", "◉", gettext("Watcher")),
            ("import", "⇧", gettext("Import")),
            ("activity", "≡", gettext("Activity")),
            ("ai", "✦", gettext("AI")),
            ("settings", "⚙", gettext("Settings")),
        )
        for page, symbol, label in self._workspace_labels:
            view = self._pages[page]
            view.setObjectName("workspace-" + page)
            self.tabs.addTab(view, label)
            button = ActionButton(label, lambda key=page: self.show_page(key))
            tone = PALETTE['ink']
            artwork = qt_icon(symbol, size=SHELL_RAIL_ART_SIZE, tone=tone, checked_tone=tone)
            if artwork.isNull():
                button.setText(symbol)
            else:
                button.setText('')
                button.setIcon(artwork)
                button.setIconSize(QSize(SHELL_RAIL_ART_SIZE, SHELL_RAIL_ART_SIZE))
            button.setAccessibleName(label)
            button.setToolTip(label)
            button.setProperty("compactIcon", True)
            button.setFixedSize(SHELL_ICON_BUTTON_EDGE, SHELL_ICON_BUTTON_EDGE)
            button.setCheckable(True)
            button.setObjectName("rail-" + page)
            self._navigation.addButton(button)
            rail.addWidget(button)
            self._nav_buttons.append(button)
        rail.addStretch()
        self._build_header()
        self._footer = self._build_footer()
        layout.addWidget(self._footer)
        if capture is not None:
            self._attach_capture(capture, recoverable_capture)
        self.photos.lightbox_state_changed.connect(self._show_lightbox_shell)
        self.tabs.currentChanged.connect(self._page_changed)
        self._nav_buttons[0].setChecked(True)
        self._make_menu()
        self._make_tray(icon)
        self._sync_recovered_actions()
        self._restore_layout()
        self._refresh_capture_context()
        self.operator.refresh()
        if self._overlay.has_saved_library():
            self._overlay_restore_lane = QtReadLane[bool](
                lambda _value: None, self._overlay_restore_finished, self,
            )
            self._overlay_restore_lane.submit(self._restore_overlay)

    def _restore_overlay(
        self, cancelled: Event, publish: Callable[[bool], None],
    ) -> None:
        """Restore explicitly saved output on the desktop read lane.

        Args:
            cancelled (Event): Cancellation fence for the outgoing window.
            publish (Callable[[bool], None]): Publishes restore completion.
        Returns:
            None: Loads any saved consent and binds the configured port.
        """
        if not cancelled.is_set():
            self._overlay.restore()
            publish(True)

    def _overlay_restore_finished(self, failure: str) -> None:
        """Surface failed saved enablement in the shared status area.

        Args:
            failure (str): Safe error class from the startup read lane.
        Returns:
            None: Reports a startup problem without gating Watcher.
        """
        self._refresh_overlay_context()
        port = self._overlay.fault_port
        if port is not None:
            self._show_operation_status(
                gettext("Overlay port {port} is unavailable.").format(port=port),
            )
        elif failure:
            self._show_operation_status(gettext("Could not restore the overlay source."))

    def open_overlay(self) -> None:
        """Open one reusable native overlay designer for this desktop profile.

        Returns:
            None: Presents the designer independently of Watcher admission.
        """
        if self._overlay_designer is None:
            try:
                self._overlay_designer = OverlayDesigner(
                    self._overlay.store, self._overlay, self,
                )
            except (OSError, ValueError):
                self._show_operation_status(gettext("Could not open the overlay designer."))
                return
            self._overlay_designer.guide_requested.connect(self._open_overlay_guide)
            self._overlay_designer.publication_changed.connect(self._refresh_overlay_context)
            self._overlay_designer.test_flight.changed.connect(self._refresh_overlay_context)
        self._overlay_designer.show()
        self._overlay_designer.raise_()
        self._overlay_designer.activateWindow()

    def _open_overlay_guide(self) -> None:
        """Open the same OBS source and profile selector from either entry point.

        Returns:
            None: Reuses the setup dialog on its main page.
        """
        try:
            if self._overlay_guide is None:
                self._overlay_guide = QtOverlayGuide(self._overlay, self)
                self._overlay_guide.test_changed.connect(self._refresh_overlay_context)
                self._overlay_guide.library_changed.connect(self._overlay_setup_changed)
                self._overlay_guide.simbrief_requested.connect(self._load_overlay_dispatch)
                self._overlay_guide.simbrief_clear_requested.connect(self._clear_overlay_dispatch)
            self._overlay_guide.tabs.setCurrentIndex(0)
            self._overlay_guide.refresh()
        except (OSError, ValueError):
            self._show_operation_status(gettext("Could not open OBS setup."))
            return
        self._overlay_guide.show()
        self._overlay_guide.raise_()
        self._overlay_guide.activateWindow()

    def _load_overlay_dispatch(self) -> None:
        """Ask for an explicit SimBrief identity in the OBS setup window.

        Returns:
            None: Uses the same provider and live generation with or without Watcher.
        """
        guide = self._overlay_guide
        if guide is None or self._overlay_dispatch_lane.busy():
            return
        capture = self.capture.commands if self.capture is not None else None
        saved = capture.dispatch_identity() if capture is not None else live_dispatch_identity(self.profile)
        identity, accepted = QInputDialog.getText(
            guide, 'SimBrief', tr(current_language(), 'simbrief_identity'), text=saved,
        )
        if not accepted:
            return
        identity = identity.strip()
        try:
            identity_query(identity)
        except ValueError:
            self._overlay_dispatch_message(tr(current_language(), 'simbrief_identity_invalid'))
            return
        self._overlay_dispatch_message(gettext('Loading…'))
        self._overlay_dispatch_lane.submit(lambda stop, publish: publish(
            capture.load_dispatch(identity) if capture is not None else
            load_live_dispatch(self._flight_telemetry, self.profile, identity),
        ) if not stop.is_set() else None)

    def _clear_overlay_dispatch(self) -> None:
        """Clear the current live or staged plan through its existing owner.

        Returns:
            None: Refreshes the OBS setup result after the accepted clear.
        """
        if self._overlay_dispatch_lane.busy():
            return
        capture = self.capture.commands if self.capture is not None else None

        def clear(stop: Event, publish: Callable[[str], None]) -> None:
            """Perform the selected local dispatch operation off the event loop.

            Args:
                stop (Event): Cancellation fence for this view.
                publish (Callable[[str], None]): Current setup message receiver.
            Returns:
                None: Publishes a localized completion message.
            """
            if not stop.is_set():
                if capture is not None:
                    capture.clear_dispatch()
                else:
                    self._flight_telemetry.clear_dispatch()
                publish(gettext('SimBrief plan cleared.'))

        self._overlay_dispatch_lane.submit(clear)

    def _overlay_dispatch_message(self, message: str) -> None:
        """Show a safe SimBrief result in the current setup window.

        Args:
            message (str): Localized status or approved airport pair.
        Returns:
            None: Updates setup feedback if the guide is present.
        """
        if self._overlay_guide is not None:
            self._overlay_guide.notice.setText(message)

    def _overlay_dispatch_finished(self, failure: str) -> None:
        """Show a generic SimBrief failure without exposing provider details.

        Args:
            failure (str): Safe operation failure class or empty success value.
        Returns:
            None: Retains the result view and lets the user retry explicitly.
        """
        if failure:
            self._overlay_dispatch_message(gettext('Could not update the SimBrief plan.'))

    def _overlay_setup_changed(self) -> None:
        """Synchronize the Designer after an OBS profile or canvas change.

        Returns:
            None: Refreshes an existing editor without opening one for setup.
        """
        if self._overlay_designer is not None:
            self._overlay_designer.refresh_publication()

    def _refresh_overlay_context(self) -> None:
        """Refresh open native surfaces after a publication or test change.

        Returns:
            None: Shows the shared runtime state without opening another window.
        """
        if self._overlay_designer is not None:
            self._overlay_designer.refresh_test_controls()
        if self._overlay_guide is not None:
            self._overlay_guide.refresh()

    def _attach_import(self, actions: ImportActions) -> None:
        """Install the verified Import owner into the existing workspace.

        Args:
            actions (ImportActions): Shared Import command port for the current profile.
        Returns:
            None: Connects the same native Import surface during startup or recovery.
        """
        if self.import_flow is not None:
            return
        panel = QtImport(
            actions, self.operator.show_import_snapshot, self.operator.selected_import_id,
            self._sanitize_worker, self._review_pending_uploads,
            self._startup_import_recovery_allowed,
        )
        self.import_flow = panel
        panel.connection_settings_requested.connect(self._open_connection_settings)
        panel.pause_terminal.connect(self.operator.mark_import_paused)
        panel.paused_job_ready.connect(self.operator.review_startup_import)
        self.operator.set_import_pause_observer(panel.set_history_paused)
        panel.busy_changed.connect(self.operator.set_import_busy)
        panel.busy_changed.connect(lambda active: self._set_background_activity('import', active))
        panel.finished.connect(self.operator.refresh)
        panel.activity.connect(self._import_event)
        for history_widget in (
            self.operator.imports.notice, self.operator.imports.refresh_button,
            self.operator.imports.table, self.operator.imports.status,
            self.operator.import_table, self.operator.import_summary,
        ):
            history_widget.hide()
        self.operator.imports.layout_body.addWidget(panel)
        self.operator.imports.layout_body.addStretch()
        self.operator.activity.retry.show()
        self._sync_recovered_actions()

    def _startup_import_recovery_allowed(self) -> bool:
        """Recheck shell and competing owners before recovered Import starts.

        Returns:
            bool: True while the exact startup worker may enter its normal lane.
        """
        return bool(
            not self._exiting and self._deferred_close is None
            and not self._exit_after_ai and not self._shutdown_done
            and not self.updater.busy() and not self.updater.gate.active
            and not self.ai.has_work()
            and (self.capture is None or not self.capture.busy())
            and not self.settings.writes_storage()
            and not self.settings.writes_connection_test()
            and not self.flight_reports.busy() and not self.photos.busy()
        )

    def _attach_capture(
        self, commands: CaptureCommands, pending: bool,
        *, preferences: FlightPreferences | None = None,
    ) -> None:
        """Install one Watcher owner without changing the existing tab or window.

        Args:
            commands (CaptureCommands): Shared verified Watcher command port.
            pending (bool): Exact unfinished capture is available to this owner.
            preferences (FlightPreferences | None): Settings already read by
                the recovery worker, or None to use the normal initial load.
        Returns:
            None: Connects Watcher, Photos, reports, Import and the updater once.
        """
        if self.capture is not None:
            return
        runtime = self._runtime_settings
        if os.name == 'nt':
            self._game_presence = GamePresence(
                lambda: str(runtime.load().get('simconnect_dll_path', ''))
                if runtime is not None else '',
                self.profile, active_by_default=False,
            )
            self._game_presence.start()
        panel = QtCapture(
            commands, self.profile / 'flights', self.capture_command_busy,
            self._sanitize_worker, self.operator.selected_flight_directory,
            pending, presence=self._game_presence,
            start_blocked=self.capture_start_busy,
            start_block_reason=self.capture_start_blocker,
            command_block_reason=self.capture_command_block_reason,
            preferences=preferences,
        )
        self.capture = panel
        panel.overlay_requested.connect(self.open_overlay)
        self.flight_reports.attach_capture(commands)
        self.photos.start_contextual = commands.start_contextual
        panel.header_changed.connect(self._update_watcher_header)
        panel.activity.connect(self._watcher_event)
        panel.finished.connect(self.operator.refresh)
        panel.busy_changed.connect(self._capture_busy)
        panel.start_requested.connect(self._cancel_profile_recovery_for_user_action)
        panel.reset_requested.connect(self._cancel_profile_recovery_for_user_action)
        self.photos.watcher_start_requested.connect(
            panel.accept_photos_start_intent,
        )
        panel.import_admission_changed.connect(self._capture_busy)
        panel.watcher_activity_changed.connect(lambda active: self._set_background_activity('watcher', active))
        panel.replay_watcher_activity()
        panel.capture_target_changed.connect(self.photos.set_capture_target)
        panel.replay_capture_target()
        panel.capture_actions_changed.connect(self._sync_import_capture_actions)
        panel.restart_ready.connect(self._restart_ready)
        panel.queue_waiting.connect(self.photos.set_upload_pipeline_waiting)
        self.operator.configure_saved_report_actions(
            upload=lambda: self.flight_reports.upload_selected(
                *self.operator.saved_report_upload_selection(),
            ),
            load_dispatch=lambda flight: panel.load_saved_dispatch(flight, parent=self.flight_reports),
            attach_dispatch=panel.attach_dispatch,
            finish=panel.finish,
            report_busy=self.flight_reports.busy,
            report_target=lambda: self._report_presentation,
        )
        self.updater.capture_checkpoint = lambda: (
            commands.checkpoint_update if commands.snapshot().can_checkpoint else None
        )
        self.operator.flights.notice.setText(gettext('Select a saved flight.'))
        panel.reset_finished.connect(self.settings.reload_watcher)
        panel.reset_finished.connect(self._invalidate_capture_context)
        panel.folder_settings_requested.connect(self._open_watcher_settings)
        panel.connection_settings_requested.connect(self._open_connection_settings)
        panel.begin_connection_requested.connect(self._begin_connection_setup)
        panel.reconnect_gallery_requested.connect(self._reconnect_capture_gallery)
        panel.choose_folder_requested.connect(self._choose_watcher_folder)
        panel.reports_requested.connect(self._show_saved_flight_reports)
        panel.saved_dispatch_attached.connect(self.operator.refresh)
        panel.dispatch_status_changed.connect(self._show_operation_status)
        panel.dispatch_status_changed.connect(self.flight_reports.show_dispatch_status)
        panel.credentials_changed.connect(self.settings.reload_saved_connection)
        panel.credentials_changed.connect(self._invalidate_capture_context)
        self.photos.gallery_context_changed.connect(self._photos_presence_context_changed)
        self.photos.connection_changed.connect(self._invalidate_capture_context)
        self.settings.connection_changed.connect(self._invalidate_capture_context)
        self.photos.simbrief_available = panel.simbrief_available
        self.photos.simbrief_action = panel.photos_simbrief_action
        self.photos.load_simbrief_action = panel.load_simbrief
        panel.simbrief_route_changed.connect(self.photos.set_simbrief_route)
        panel.replay_simbrief_route()
        panel.simbrief_context_changed.connect(self.photos.update_simbrief_context)
        self.photos.update_simbrief_context(panel.simbrief_available())
        if self._watcher_notice is not None:
            self._watcher_notice.hide()
            self._watcher_body.removeWidget(self._watcher_notice)
            self._watcher_notice.deleteLater()
            self._watcher_notice = None
        self._watcher_body.insertWidget(0, panel)
        self._capture_busy(False)
        self._sync_import_capture_actions()
        self._sync_recovered_actions()

    def _sync_recovered_actions(self) -> None:
        """Expose the existing menu and tray commands when their port is mounted.

        Returns:
            None: Restricted views retain inert actions until exact admission.
        """
        for actions, enabled in (
            (self._import_menu_actions, self.import_flow is not None),
            (self._capture_menu_actions, self.capture is not None),
        ):
            for action in actions:
                action.setVisible(enabled)
                action.setEnabled(enabled)
        self._refresh_upload_menu_controls()

    def continue_profile_recovery(
        self, recovery: QtProfileRecovery, *, import_review: bool = False,
    ) -> None:
        """Keep the original startup inspection in this visible Qt shell.

        Args:
            recovery (QtProfileRecovery): The same serialized pre-frame observer.
            import_review (bool): Keep an Import-only transient read refusal
                separate from Watcher Finish status.
        Returns:
            None: Adopts its lifetime while the startup journal is unavailable.
        """
        if recovery.pending():
            recovery.setParent(self)
            self._profile_recovery = recovery
            self._profile_recovery_import_review = import_review
            if self._watcher_notice is not None and not import_review:
                self._watcher_notice.setText(gettext('Will retry reading the saved Finish request.'))

    def observe_profile_recovery(self) -> None:
        """Admit verified work once without changing the open workspace.

        Returns:
            None: Keeps browsing independent and leaves close or existing
                protected operations in control until they settle.
        """
        recovery = self._profile_recovery
        if recovery is None or self._shutdown_done:
            return
        admit = (not self._exiting and self._deferred_close is None
                 and not self._exit_after_ai and not self.operator_busy()
                 and not self.ai.has_work())
        recovered = recovery.poll(admit=admit, window_open=True)
        if not recovery.pending():
            self._profile_recovery = None
        if recovered is None:
            if (not recovery.pending() and self._watcher_notice is not None
                    and not self._profile_recovery_import_review):
                self._watcher_notice.setText(gettext(
                    'Pending Finish inspection could not verify retained work.',
                ))
            return
        if recovered.recovery_kind == 'import_review':
            if recovered.is_current is not None and not recovered.is_current():
                return
            self._attach_import(recovered.import_actions)
            if self._watcher_notice is not None:
                self._watcher_notice.setText(gettext('Gallery connection is unavailable.'))
            paused_imports = recovered.work.recoverable_imports
            running_imports = recovered.work.running_imports
            auto_recovery = (
                len(running_imports) == 1
                and callable(getattr(recovered.import_actions, 'recover', None))
            )
            if len(paused_imports) == 1 and not auto_recovery:
                self.operator.review_startup_import(paused_imports[0])
                if self.import_flow is not None:
                    self.import_flow.status.setText(gettext('Recover unfinished import'))
            elif paused_imports and not auto_recovery:
                self.operator.refresh()
            if auto_recovery and self.import_flow is not None:
                self.import_flow.recover_running(running_imports[0])
            self._profile_recovery_import_review = False
            logging.info('Qt verified saved Import rows after opening the window.')
            return
        finish = recovered.work.retry_finish
        values = recovered.settings_values
        if finish is None or values is None:
            logging.warning('Qt profile recheck did not return the exact saved Finish and settings.')
            return
        runtime = recovered.runtime_settings
        if (self._runtime_settings is not runtime
                and (not self.settings.attach_runtime(runtime, values)
                     or not self.ai.attach_runtime(runtime))):
            logging.warning('Qt profile recheck could not attach the existing settings views.')
            return
        self._runtime_settings = runtime
        if self._activity_writer is None:
            self._activity_writer = ActivityWriter(
                JobStateStore(self.profile / 'upload_state.json', self._history_limit),
            )
        self._attach_import(recovered.import_actions)
        self._attach_capture(
            recovered.capture, recovered.work.recoverable_capture,
            preferences=recovered.flight_preferences,
        )
        self._refresh_capture_context()
        self.operator.refresh()
        assert self.capture is not None
        self.capture.resume_pending_finish(finish)
        logging.info('Qt verified the saved Watcher journal after opening the window.')

    def _cancel_profile_recovery_for_user_action(self) -> None:
        """Retire optional startup recovery when the user requests Watcher work.

        Returns:
            None: Prevents an older automatic recovery from overriding the
                user's explicit Start or Reset request.
        """
        recovery, self._profile_recovery = self._profile_recovery, None
        if recovery is not None:
            recovery.close()
        self._profile_recovery_import_review = False
        if self._watcher_notice is not None:
            self._watcher_notice.clear()

    def _build_header(self) -> None:
        """Fill the link and action groups with their existing desktop commands.

        Returns:
            None: Connects the compact header to Photos, Watcher and updater.
        """
        links = QHBoxLayout()
        links.setSpacing(SHELL_RAIL_GAP)
        self.link_address = QLabel()
        self.link_address.setObjectName('headerLinkAddress')
        self.link_address.setTextFormat(Qt.TextFormat.PlainText)
        self.link_address.setSizePolicy(QSizePolicy.Policy.Preferred, QSizePolicy.Policy.Preferred)
        self.link_address.setWordWrap(True)
        links.addWidget(self.link_address)
        self._links_trigger = ActionButton(
            tr(current_language(), 'linking_address_manager'),
            lambda: self.photos.link(anchor=self._links_trigger),
            icon="more", icon_only=True,
        )
        self._links_trigger.setObjectName('headerGalleryLinks')
        links.addWidget(self._links_trigger)
        links.addStretch()
        self._link_choose = ActionButton(
            gettext("Choose gallery…"), self.photos.open_gallery_picker, icon="list", icon_only=True,
        )
        self._link_disconnect = ActionButton(
            gettext("Disconnect gallery"), self.photos.unlink, icon="close", icon_only=True,
        )
        self._link_connect = ActionButton(tr(current_language(), "linking_connect_website"), self.photos.link)
        self._link_connect.setObjectName("header-link-connect")
        self._link_connect.setSizePolicy(QSizePolicy.Policy.Fixed, QSizePolicy.Policy.Preferred)
        for action in (self._link_choose, self._link_disconnect, self._link_connect):
            links.addWidget(action)
        links.setAlignment(self._link_connect, Qt.AlignmentFlag.AlignRight)
        self.header.link_layout.addLayout(links)
        self.photos.connection_changed.connect(self._refresh_header_link)
        self.photos.link_action_reported.connect(self._show_operation_status)
        self.photos.diagnostic_reported.connect(
            lambda summary: self._record_activity('system', 'warning', '[Photos] ' + summary, ''),
        )
        # Win32 and X11 collapse the idle Photos link slot and use tighter
        # action spacing. Aqua keeps the native-sized group for its reserve.
        if sys.platform != 'darwin':
            self.header.action_layout.setSpacing(SHELL_RAIL_GAP)
        badge = QWidget()
        badge.setProperty("shellCard", True)
        badge.setObjectName("watcher-metrics")
        readings = QHBoxLayout(badge)
        readings.setContentsMargins(*SHELL_BADGE_INSETS)
        self._watcher_marker = QLabel()
        self._watcher_count = QLabel("–")
        self._watcher_clock = QLabel("–:–")
        readings.addWidget(self._watcher_marker)
        for art, label in (("queue", self._watcher_count), ("clock", self._watcher_clock)):
            icon_label = QLabel()
            icon_label.setPixmap(qt_icon(art, size=SHELL_HEADER_ICON_SIZE).pixmap(SHELL_HEADER_ICON_SIZE))
            readings.addWidget(icon_label)
            label.setMinimumWidth(
                label.fontMetrics().horizontalAdvance('0' * WATCHER_HEADER_METRIC_MIN_CELLS),
            )
            readings.addWidget(label)
        self._watcher_stop = ActionButton(
            tr(current_language(), "watcher_header_stop"), self._finish_watcher_from_header,
            icon="stop", icon_only=True, icon_size=SHELL_HEADER_ICON_SIZE,
        )
        self._watcher_stop.setObjectName('watcherHeaderFinish')
        self._watcher_stop.setFixedSize(SHELL_ICON_BUTTON_EDGE, SHELL_HEADER_ICON_SIZE)
        retained_size = self._watcher_stop.sizePolicy()
        retained_size.setRetainSizeWhenHidden(True)
        self._watcher_stop.setSizePolicy(retained_size)
        readings.addWidget(self._watcher_stop)
        self.header.action_layout.addWidget(badge)
        storage_label = tr(current_language(), 'photos_workspace_storage_scope')
        self._storage_button = ActionButton(
            storage_label, self._open_storage_details, icon='unknown', icon_size=SHELL_HEADER_ICON_SIZE,
        )
        self._storage_button.setObjectName('headerPhotoStorage')
        self._storage_button.setText('—')
        self.settings.storage_observed.connect(self._show_storage_summary)
        self.header.action_layout.addWidget(self._storage_button)
        self._monitor_indicator = QLabel()
        self._monitor_indicator.setObjectName('background-activity-monitor')
        self._monitor_indicator.setFixedSize(
            SHELL_MONITOR_SLOT_EDGE, SHELL_MONITOR_SLOT_EDGE,
        )
        self._monitor_indicator.setAlignment(Qt.AlignmentFlag.AlignCenter)
        self.header.action_layout.addWidget(self._monitor_indicator)
        self._sync_background_monitor()
        self.updates_button = ActionButton(
            gettext("Check for updates or open the available update"),
            self.check_updates, icon="refresh", icon_only=True,
        )
        self.header.action_layout.addWidget(self.updates_button)
        help_button = ActionButton(
            gettext("Watcher help"), self._show_watcher_help, icon="help", icon_only=True,
        )
        self.header.action_layout.addWidget(help_button)
        if sys.platform != 'darwin':
            for action in (
                self._links_trigger, self._link_choose, self._link_disconnect,
                self.updates_button, help_button,
            ):
                action.setFixedSize(SHELL_ICON_BUTTON_EDGE, SHELL_ICON_BUTTON_EDGE)
                action.setIconSize(QSize(SHELL_HEADER_ICON_SIZE, SHELL_HEADER_ICON_SIZE))
        self._update_watcher_header("–", "–:–", "stopped", False)
        self._refresh_header_link()

    def _build_footer(self) -> QWidget:
        """Mount the latest-activity strip below the current workspace.

        Returns:
            QWidget: Compact footer linking to the full Activity history.
        """
        footer = QWidget()
        footer.setObjectName("latest-activity")
        footer.setProperty("shellCard", True)
        row = QHBoxLayout(footer)
        row.setContentsMargins(*SHELL_FOOTER_INSETS)
        title = QLabel(gettext("LATEST"))
        title.setProperty("eyebrow", True)
        title.setObjectName("latest-activity-title")
        self.latest_activity = QLabel()
        self.latest_activity.setObjectName("latest-activity-message")
        self.latest_activity.setTextFormat(Qt.TextFormat.PlainText)
        self.latest_activity.setSizePolicy(QSizePolicy.Policy.Ignored, QSizePolicy.Policy.Preferred)
        self._latest_message = gettext("Ready when you are")
        self.latest_activity.setText(self._latest_message)
        self.statusBar().hide()
        self.statusBar().messageChanged.connect(self._show_footer_notice)
        row.addWidget(title)
        row.addWidget(self.latest_activity, stretch=1)
        history = ActionButton(
            gettext("Open full activity history"), lambda: self.show_page("activity"),
            icon="list", icon_only=True,
        )
        history.setFixedSize(SHELL_FOOTER_ACTION_EDGE, SHELL_FOOTER_ACTION_EDGE)
        row.addWidget(history)
        return footer

    def _publish_latest(self, message: str) -> None:
        """Retain the latest activity while a transient notice owns the footer.

        Args:
            message (str): Sanitized local activity text.
        Returns:
            None: Keeps the most recent message underneath temporary feedback.
        """
        self._latest_message = message
        self._show_footer_notice(self.statusBar().currentMessage())

    def _show_footer_notice(self, notice: str) -> None:
        """Render only changed text in the existing latest-activity strip.

        Args:
            notice (str): Current native status message, or empty after expiry.
        Returns:
            None: Preserves footer geometry during worker and selection changes.
        """
        text = notice or self._latest_message
        if self.latest_activity.text() != text:
            self.latest_activity.setText(text)
            self.latest_activity.setToolTip(text)

    def _set_background_activity(self, source: str, active: bool) -> None:
        """Update one existing worker's cached activity indicator state.

        Args:
            source (str): Stable activity owner key: watcher, import or ai.
            active (bool): Whether that owner currently has a live worker.
        Returns:
            None: Updates only the monitor dot when aggregate state changes.
        """
        if source not in self._background_activity:
            return
        state = bool(active)
        if self._background_activity[source] == state:
            return
        self._background_activity[source] = state
        self._sync_background_monitor()

    def _sync_background_monitor(self) -> None:
        """Render the idle or active monitor state.

        Returns:
            None: Uses cached worker signals and shared theme artwork only.
        """
        indicator = self._monitor_indicator
        if indicator is None:
            return
        active = any(self._background_activity.values())
        if self._monitor_active is active:
            return
        self._monitor_active = active
        caption = gettext(
            'Background activity is running.' if active
            else 'No background worker is active.',
        )
        color = PALETTE['success' if active else 'muted']
        indicator.setText('●')
        indicator.setStyleSheet(
            'QLabel#background-activity-monitor {'
            f'color: {color}; font-size: {SHELL_MONITOR_ICON_SIZE}px; padding: 0px;'
            '}',
        )
        indicator.setToolTip(caption)
        indicator.setAccessibleName(caption)

    def _refresh_header_link(self) -> None:
        """Show the live linked address above the same contextual actions.

        Returns:
            None: Presents the current safe address without reading credentials.
        """
        address = self.photos.linked_gallery_address()
        photos_selected = self.tabs.currentWidget() is self.photos
        disconnected_photos = not address and photos_selected
        # Reserve the unused Connect cell on macOS to retain the header
        # breakpoints. The Photos card owns the visible Connect action here.
        reserve_idle_link = sys.platform == 'darwin' and disconnected_photos
        for widget in (self._link_connect, self.header.links):
            policy = widget.sizePolicy()
            if policy.retainSizeWhenHidden() != reserve_idle_link:
                policy.setRetainSizeWhenHidden(reserve_idle_link)
                widget.setSizePolicy(policy)
        display_address = address.removeprefix("https://").removeprefix("http://")
        self.link_address.setText(display_address)
        self.link_address.setToolTip(address)
        self.link_address.setAccessibleName(address)
        self.link_address.setVisible(bool(address))
        self._links_trigger.setVisible(bool(address))
        self._link_connect.setVisible(not address and not photos_selected)
        for action in (self._link_choose, self._link_disconnect):
            size = action.sizePolicy()
            size.setRetainSizeWhenHidden(bool(address))
            action.setSizePolicy(size)
            action.setVisible(bool(address) and not photos_selected)
        self.header.links.setVisible(not disconnected_photos)
        observe_storage = bool(address) and not self._header_has_link
        self._header_has_link = bool(address)
        if observe_storage:
            self.settings.refresh_storage()
        self.header.reflow()

    def _show_storage_summary(self, summary: str) -> None:
        """Keep the shared thumbnail count and bytes in the adaptive header.

        Args:
            summary (str): Safe local totals or the existing unknown indicator.
        Returns:
            None: Keeps the latest local-cache summary available across link changes.
        """
        if self._storage_button.text() != summary:
            self._storage_button.setText(summary)
            self._storage_button.setIcon(qt_icon(
                'unknown' if summary == '—' else 'local', size=SHELL_HEADER_ICON_SIZE,
            ))
            self.header.reflow()

    def _open_storage_details(self) -> None:
        """Anchor local thumbnail accounting to the original header action.

        Returns:
            None: Shows shared measured totals and opens the same quota owner.
        """
        button = self._storage_button
        menu = QMenu(button)
        details = self.settings.storage_usage.text().splitlines()
        if not details:
            details = [tr(current_language(), 'photos_workspace_storage_loading')]
        for detail in details:
            menu.addAction(detail).setEnabled(False)
        menu.addSeparator()
        menu.addAction(gettext('Refresh'), self.settings.refresh_storage)
        menu.addAction(gettext('Settings'), self._show_storage_settings)
        menu.exec(button.mapToGlobal(button.rect().bottomLeft()))
        menu.deleteLater()

    def _show_storage_settings(self) -> None:
        """Open the one Settings surface that owns thumbnail limits.

        Returns:
            None: Selects Settings and focuses the cache quota control.
        """
        self.show_page('settings')
        self.settings.focus_storage()

    def _open_connection_settings(self) -> None:
        """Focus the existing API-key controls without switching connection mode.

        Returns:
            None: Opens Settings at the saved connection editor only; the
                current linked or legacy upload authority is not changed.
        """
        self.show_page('settings')
        api_key = self.settings.fields.get('api_key')
        if api_key is not None:
            self.settings.ensureWidgetVisible(api_key)
            api_key.setFocus(Qt.FocusReason.ShortcutFocusReason)

    def _begin_connection_setup(self) -> None:
        """Open the scoped connection editor over the current operator workspace.

        Returns:
            None: Leaves the active panel in place while the operator edits a draft.
        """
        self.settings.open_begin_connection_editor(self)

    def _reconnect_capture_gallery(self) -> None:
        """Open the live site's picker or reverify the exact saved upload grant.

        Returns:
            None: Keeps the established upload mode and any pending capture binding.
        """
        address = self.photos.linked_gallery_address()
        try:
            saved = self._connections.saved() if self._connections is not None else None
        except RuntimeError:
            saved = None
        if address and (saved is None or saved.issuer == address):
            self.photos.open_gallery_picker()
        else:
            self.photos.reconnect_uploads()

    def _review_pending_uploads(self) -> None:
        """Route the Import card to the current authorized recovery surface.

        Returns:
            None: Uses the live capture review when admitted and Import history otherwise.
        """
        capture = self.capture
        if capture is not None and capture.review_button.isEnabled():
            self.show_page('watcher')
            capture.review()
        else:
            self.show_page('activity')

    def _open_links(self, trigger: QWidget | None = None) -> None:
        """Anchor the connection actions to the compact header trigger.

        Args:
            trigger (QWidget | None): Explicit visible Settings action or the header/menu route.
        Returns:
            None: Displays existing link, renewal and removal commands.
        """
        anchor = trigger if trigger is not None and trigger.isVisible() else self._links_trigger
        if not anchor.isVisible():
            anchor = self._link_connect if self._link_connect.isVisible() else self.menuBar()
        menu = QMenu(anchor)
        menu.addAction(gettext("Open local photos"), self.photos.choose_files)
        menu.addSeparator()
        for caption, command in (
            (tr(current_language(), "linking_connect_website"), self.photos.link),
            ("&" + gettext("Reconnect saved link"), self.photos.reconnect_uploads),
            (gettext("Reapprove saved link"), self.photos.reapprove_uploads),
            (gettext("Forget saved link"), self.photos.forget_uploads),
        ):
            menu.addAction(caption, command)
        if self.photos.connections is not None:
            menu.addAction(
                gettext("Select upload gallery"),
                lambda: self.photos.select_upload_gallery(),
            )
        if self.settings.can_select_saved_api_key():
            menu.addAction(gettext("Use saved API key"), self.settings.select_saved_api_key)
        menu.addSeparator()
        menu.addAction(gettext("Disconnect"), self.photos.unlink)
        menu.exec(anchor.mapToGlobal(anchor.rect().bottomLeft()))
        menu.deleteLater()

    def _finish_watcher_from_header(self) -> None:
        """Use the Watcher workspace's existing guarded Finish command.

        Returns:
            None: Retains the live capture's normal bound dispatch sequence.
        """
        if self.capture is not None and self.capture.finish_button.isEnabled():
            self.restore_window()
            self.capture.finish()

    def _show_watcher_help(self) -> None:
        """Show the reference Watcher guidance without changing its state.

        Returns:
            None: Opens and dismisses a native modal information card.
        """
        QMessageBox.information(self, gettext("Watcher help"), gettext(
            "Choose a folder and connect a gallery. Start watching ignores files already present, "
            "then uploads new supported images after they finish copying. Files stay on this PC "
            "unless confirmed deletion is explicitly enabled.",
        ))

    def _show_help(self) -> None:
        """Show the local overview topic without blocking the current workflow.

        Returns:
            None: Opens the overview article in the searchable help surface.
        """
        self.command_help.show_topic("help.overview")

    def _show_about(self) -> None:
        """Show the current application version and license attribution.

        Returns:
            None: Displays the local version, author, license and project URL.
        """
        QMessageBox.information(self, gettext("About PHP Gallery"), gettext(
            "{app_display_name} {app_version}\n"
            "Author: Rudolf Klusal\nMIT License\n"
            "https://github.com/klusik/PHP_gallery"
        ).format(
            app_display_name=gettext("PHP Gallery uploader"),
            app_version=self.version,
        ))

    @Slot(str, str, str, bool)
    def _update_watcher_header(self, queued: str, last_scan: str, stage: str, stop: bool) -> None:
        """Render retained Watcher count, scan time and state on actual changes.

        Args:
            queued (str): Current queue count or its unknown marker.
            last_scan (str): Time of the last completed scan or unknown marker.
            stage (str): Locally authored Watcher stage for translated feedback.
            stop (bool): Whether the same captured worker can finish.
        Returns:
            None: Updates the shared icons and their focus/tooltips together.
        """
        language = current_language()
        tone = "recording" if stage == "running" else "warning" if stage != "stopped" else "muted"
        self._watcher_marker.setPixmap(qt_icon(
            "recording", size=SHELL_HEADER_ICON_SIZE, tone=tone,
            hollow=stage != "running",
        ).pixmap(SHELL_HEADER_ICON_SIZE))
        self._watcher_count.setText(queued)
        self._watcher_clock.setText(last_scan)
        self._watcher_stop.setVisible(stop)
        hint = "\n".join((
            tr(language, "watcher_header_" + stage),
            tr(language, "watcher_header_queue") + " · " + queued,
            tr(language, "watcher_header_last_scan") + " · " + last_scan,
        ))
        for label in (self._watcher_marker, self._watcher_count, self._watcher_clock):
            label.setToolTip(hint)
            label.setAccessibleName(hint)
        self.header.reflow()

    def _make_menu(self) -> None:
        """Present commands grouped by the user's workflow and object.

        Returns:
            None: Adds keyboard-accessible workflow menus and command discovery.
        """
        # Keep each command beside the object or task it affects.
        bar = self.menuBar()
        file_menu = bar.addMenu("&" + gettext("File"))
        files = file_menu.addAction(gettext("Import files…"), lambda: (
            self.import_flow.choose_files() if self.import_flow is not None else None
        ))
        files.setShortcut(QKeySequence.StandardKey.Open)
        files.setProperty("help_entry_id", "import.files")
        self._import_menu_actions.extend((
            files,
            file_menu.addAction(gettext("Import folder…"), lambda: (
                self.import_flow.choose_folder() if self.import_flow is not None else None
            )),
            file_menu.addAction(gettext("Import ZIP archive…"), lambda: (
                self.import_flow.choose_archive() if self.import_flow is not None else None
            )),
            file_menu.addSeparator(),
        ))
        self._import_menu_actions[1].setProperty("help_entry_id", "import.folder")
        self._import_menu_actions[2].setProperty("help_entry_id", "import.zip")
        file_menu.addAction(gettext("Open log folder"), lambda: self.open_local(self.profile)).setProperty(
            "help_entry_id", "app.logs",
        )
        quit_action = QAction(gettext("Exit"), self)
        quit_action.setShortcut(QKeySequence.StandardKey.Quit)
        quit_action.setProperty("help_entry_id", "app.exit")
        quit_action.setMenuRole(QAction.MenuRole.QuitRole)
        quit_action.triggered.connect(self.exit_window)
        file_menu.addAction(quit_action)
        edit = bar.addMenu("&" + gettext("Edit"))
        edit.aboutToShow.connect(self._remember_edit_focus)
        for caption, method in (("Cut", "cut"), ("Copy", "copy"), ("Paste", "paste"), ("Select all", "selectAll")):
            edit.addAction(gettext(caption), lambda _checked=False, command=method: self._edit_command(command))
        for action, entry_id in zip(edit.actions()[:4], (
            "edit.cut", "edit.copy", "edit.paste", "edit.select_all",
        )):
            action.setProperty("help_entry_id", entry_id)
        view = bar.addMenu("&" + gettext("View"))
        view.addAction(gettext("Activity"), lambda: self.show_page("activity")).setProperty(
            "help_entry_id", "activity.open",
        )
        view.addAction(gettext("AI"), lambda: self.show_page("ai")).setProperty(
            "help_entry_id", "ai.open",
        )
        photos_menu = bar.addMenu("&" + gettext("Photos"))
        photos_menu.addAction(gettext("Open photos"), lambda: self.show_page("photos")).setProperty(
            "help_entry_id", "photos.open",
        )
        photos_menu.addSeparator()
        photos_menu.addAction(gettext("Open local photo files…"), self.photos.choose_files).setProperty(
            'help_entry_id', 'photos.open_local',
        )
        choose_gallery = QAction(gettext("Choose gallery…"), self)
        choose_gallery.setShortcut(QKeySequence("Ctrl+Shift+G"))
        choose_gallery.setShortcutContext(Qt.ShortcutContext.WindowShortcut)
        choose_gallery.setProperty("help_entry_id", "photos.choose_gallery")
        choose_gallery.triggered.connect(self.photos.open_gallery_picker)
        self.addAction(choose_gallery)
        photos_menu.addAction(choose_gallery)

        uploads = bar.addMenu("&" + gettext("Uploads"))
        uploads.aboutToShow.connect(self._refresh_upload_menu_controls)
        uploads.addAction(gettext("Open upload queue"), lambda: self.show_page("import")).setProperty(
            "help_entry_id", "import.open",
        )
        self._pause_import_menu = uploads.addAction(gettext("Pause import"), lambda: (
            self.import_flow.pause_button.click() if self.import_flow is not None else None
        ))
        self._pause_import_menu.setProperty("help_entry_id", "import.pause")
        self._pause_import_menu.setProperty("help_unavailable", gettext(
            "Pause is available while an import is running.",
        ))
        self._resume_import_menu = uploads.addAction(gettext("Resume import"), lambda: (
            self.import_flow.resume_button.click() if self.import_flow is not None else None
        ))
        self._resume_import_menu.setProperty("help_entry_id", "import.resume")
        self._resume_import_menu.setProperty("help_unavailable", gettext(
            "Resume is available when an import is paused.",
        ))
        uploads.addAction(gettext("Open Watcher"), lambda: self.show_page("watcher")).setProperty(
            "help_entry_id", "watch.open",
        )
        uploads.addAction(gettext("Open watched folder"), self._open_watched_folder).setProperty(
            "help_entry_id", "watch.open_folder",
        )
        self._refresh_queue_menu = uploads.addAction(
            gettext("Refresh upload queue"), lambda: (
                self.capture.refresh_button.click() if self.capture is not None else None
            ),
        )
        self._refresh_queue_menu.setProperty("help_entry_id", "watch.refresh")
        self._refresh_queue_menu.setProperty("help_unavailable", gettext("Start Watcher first."))
        self._finish_watcher_menu = uploads.addAction(
            gettext("Finish Watcher"), self._finish_watcher_from_header,
        )
        self._finish_watcher_menu.setProperty("help_entry_id", "watch.finish")
        self._finish_watcher_menu.setProperty("help_unavailable", gettext("Start Watcher first."))
        self._refresh_upload_menu_controls()

        flight = bar.addMenu("&" + gettext("Flight"))
        flight.addAction(tr(current_language(), "saved_reports"), self._show_saved_flight_reports).setProperty(
            "help_entry_id", "flight.saved",
        )

        settings_menu = bar.addMenu("&" + gettext("Settings"))
        settings_action = settings_menu.addAction(gettext("Settings…"), lambda: self.show_page("settings"))
        settings_action.setProperty("help_entry_id", "settings.open")
        settings_action.setShortcut(QKeySequence("Ctrl+,"))
        settings_action.setShortcutContext(Qt.ShortcutContext.WindowShortcut)
        settings_action.setMenuRole(QAction.MenuRole.PreferencesRole)
        settings_menu.addAction(gettext("Watcher settings…"), self._open_watcher_settings).setProperty(
            "help_entry_id", "watch.settings",
        )
        settings_menu.addAction("&" + gettext("Gallery connections…"), self._open_links).setProperty(
            "help_entry_id", "settings.connections",
        )
        settings_menu.addAction(gettext("API-key connection…"), self._edit_api_connection).setProperty(
            "help_entry_id", "settings.api_key",
        )
        help_menu = bar.addMenu("&" + gettext("Help"))
        search_action = help_menu.addAction(gettext("Search commands and help…"), self._show_command_help)
        search_action.setShortcut(QKeySequence("Ctrl+Shift+P"))
        search_action.setProperty("help_entry_id", "help.search")
        self.addAction(search_action)
        help_action = help_menu.addAction(gettext("Using PHP Gallery"), self._show_help)
        help_action.setProperty("help_entry_id", "help.guide")
        contextual = help_menu.addAction(gettext("Contextual help"), self._show_context_help)
        contextual.setShortcut(QKeySequence("F1"))
        contextual.setShortcutContext(Qt.ShortcutContext.WindowShortcut)
        contextual.setProperty("help_entry_id", "help.context")
        self.addAction(contextual)
        help_menu.addAction(
            gettext("Keyboard shortcuts"), lambda: self.command_help.show_topic("help.keyboard"),
        ).setProperty(
            "help_entry_id", "help.shortcuts",
        )
        help_menu.addAction(gettext("Check for updates…"), self.check_updates).setProperty(
            "help_entry_id", "help.updates",
        )
        diagnostics = help_menu.addAction(gettext("Support diagnostics…"), self.open_support_report)
        diagnostics.setShortcut(QKeySequence("Ctrl+Shift+D"))
        diagnostics.setShortcutContext(Qt.ShortcutContext.WindowShortcut)
        self.addAction(diagnostics)
        diagnostics.setProperty("help_entry_id", "help.diagnostics")
        about = help_menu.addAction(gettext("About PHP Gallery"), self._show_about)
        about.setProperty("help_entry_id", "help.about")
        about.setMenuRole(QAction.MenuRole.AboutRole)
        self.command_help = QtCommandHelp(
            self, bar, context=self._help_context,
        )

    def _refresh_upload_menu_controls(self) -> None:
        """Use the Import and Watcher controls' current admission for menus.

        Returns:
            None: Mirrors ready controls and attaches recovered owners when ready.
        """
        if not hasattr(self, '_pause_import_menu'):
            return
        imports, capture = self.import_flow, self.capture
        for action, button in (
            (self._pause_import_menu, imports.pause_button if imports is not None else None),
            (self._resume_import_menu, imports.resume_button if imports is not None else None),
            (self._refresh_queue_menu, capture.refresh_button if capture is not None else None),
            (self._finish_watcher_menu, capture.finish_button if capture is not None else None),
        ):
            action.setProperty('help_owner_widget', button)
            action.setEnabled(button is not None and button.isEnabled())

    def _show_command_help(self) -> None:
        """Show searchable commands and contextual local guidance.

        Returns:
            None: Opens the Qt command-help dialog without invoking a result.
        """
        self.command_help.show_search()

    def _show_context_help(self) -> None:
        """Open help relevant to the currently visible workspace.

        Returns:
            None: Uses live page, lightbox and Settings context identifiers.
        """
        self.command_help.show_contextual_help()

    def _help_context(self) -> tuple[str, ...]:
        """Return current shell contexts for contextual search suggestions.

        Returns:
            tuple[str, ...]: Active page and modal Lightbox contexts.
        """
        page = next((name for name, widget in self._pages.items()
                     if self.tabs.currentWidget() is widget), "photos")
        values = [page]
        if self._lightbox_active:
            values.append("lightbox")
        if page == 'watcher' and self.capture is not None and self.capture.commands.snapshot().recording:
            values.append('flight')
        return tuple(values)

    def _remember_edit_focus(self) -> None:
        """Keep the field that was focused before opening the native Edit menu.

        Returns:
            None: Preserves the editor as the destination for its usual clipboard action.
        """
        self._edit_focus = self.command_help.focused_editor()

    def _edit_command(self, name: str) -> None:
        """Dispatch a native editing action only to the remembered editor.

        Args:
            name (str): Known text-edit operation from the shell menu.
        Returns:
            None: The existing widget determines whether the operation is supported.
        """
        target = self._edit_focus
        operation = getattr(target, name, None)
        if callable(operation) and target.isEnabled():
            operation()

    def _open_watched_folder(self) -> None:
        """Open the local watched directory from the shared settings view.

        Returns:
            None: Only an existing directory is opened by the platform shell.
        """
        if self._runtime_settings is None:
            self.show_page("watcher")
            return
        try:
            saved = self._runtime_settings.load().get("watched_folder")
        except (OSError, RuntimeError, ValueError):
            self.show_page("watcher")
            return
        if isinstance(saved, str) and saved and Path(saved).is_dir():
            self.open_local(Path(saved))
        else:
            self.show_page("watcher")

    def _edit_api_connection(self) -> None:
        """Open the same protected credential draft from the menu or tray.

        Returns:
            None: Restores the regular Settings workspace behind its dialog.
        """
        self.show_page('settings')
        self.settings.open_connection_editor()

    def _make_tray(self, icon: QIcon) -> None:
        """Keep the dispatchable window visible when a native tray is absent.

        Args:
            icon (QIcon): Existing shared WinApp application icon.
        Returns:
            None: Creates one native tray icon and its explicit application actions.
        """
        if icon.isNull() or not QSystemTrayIcon.isSystemTrayAvailable():
            return
        tray = QSystemTrayIcon(icon, self)
        tray.setToolTip(gettext("PHP Gallery uploader"))
        menu = QMenu(self)
        menu.addAction(gettext('Check for updates…'), self._open_tray_update)
        open_window = menu.addAction(gettext('Open'), self.restore_window)
        menu.setDefaultAction(open_window)
        menu.addAction(gettext('Open activity'), lambda: self.show_page('activity'))
        if self._connections is not None:
            menu.addAction(gettext('Connection / API key...'), self._edit_api_connection)
            self._capture_menu_actions.append(menu.addAction(
                gettext('Revoke API key...'), self._request_key_revocation,
            ))
        self._import_menu_actions.append(menu.addAction(
            gettext('Pause/resume current import'), self._toggle_tray_import,
        ))
        menu.addSeparator()
        self._tray_start_watcher_action = menu.addAction(
            gettext('Start Watcher'), self._start_watcher_from_tray,
        )
        self._tray_finish_watcher_action = menu.addAction(
            gettext('Finish Watcher'), self._finish_watcher_from_header,
        )
        self._capture_menu_actions.extend((
            self._tray_start_watcher_action, self._tray_finish_watcher_action,
        ))
        menu.aboutToShow.connect(self._refresh_tray_capture_actions)
        if not self.ai.isHidden():
            menu.addAction(gettext('Start AI metadata worker'), self._start_tray_ai)
            menu.addAction(gettext('Stop AI metadata worker'), self.ai.stop)
        menu.addSeparator()
        menu.addAction(gettext('Open log folder'), lambda: self.open_local(self.profile))
        menu.addAction(gettext("Exit"), self.exit_window)
        tray.setContextMenu(menu)
        tray.activated.connect(self._tray_activated)
        tray.show()
        self._tray = tray

    def _start_watcher_from_tray(self) -> None:
        """Send the tray Start through the same guarded Watcher lifecycle.

        Returns:
            None: Admits Start only through the current Qt capture owner.
        """
        if self.capture is not None:
            self.capture.start()

    def _refresh_tray_capture_actions(self) -> None:
        """Mirror current Watcher page controls when the native menu opens.

        Returns:
            None: Keeps tray captions and enabled states aligned with the page.
        """
        capture = self.capture
        start = self._tray_start_watcher_action
        finish = self._tray_finish_watcher_action
        if capture is None:
            if start is not None:
                start.setEnabled(False)
                start.setVisible(False)
            if finish is not None:
                finish.setEnabled(False)
            return
        if start is not None:
            start.setText(capture.start_button.text())
            start.setVisible(not capture.start_button.isHidden())
            start.setEnabled(
                not capture.start_button.isHidden() and capture.start_button.isEnabled(),
            )
        if finish is not None:
            finish.setText(capture.finish_button.text())
            finish.setEnabled(
                not capture.finish_button.isHidden() and capture.finish_button.isEnabled(),
            )

    def _open_tray_update(self) -> None:
        """Restore the native window before presenting the shared updater.

        Returns:
            None: Opens the same verified update notice as the shell button.
        """
        self.restore_window()
        self.check_updates()

    def _toggle_tray_import(self) -> None:
        """Toggle real Import pause state through its current native owner.

        Returns:
            None: Keeps progress and acknowledgement barriers in QtImport.
        """
        if self.import_flow is not None:
            self.import_flow.toggle_pause()

    def _start_tray_ai(self) -> None:
        """Dispatch the existing AI action when its view gate is enabled.

        Returns:
            None: Leaves actual gallery and worker admission to the current controller.
        """
        if self.ai.isEnabled():
            self.ai.start()

    def _tray_activated(self, reason: QSystemTrayIcon.ActivationReason) -> None:
        """Restore via the operating system's tray activation action.

        Args:
            reason (QSystemTrayIcon.ActivationReason): Native pointer action.
        Returns:
            None: Shows the existing window on click or double-click.
        """
        if reason in (QSystemTrayIcon.ActivationReason.Trigger, QSystemTrayIcon.ActivationReason.DoubleClick):
            self.restore_window()

    def show_page(self, page: str) -> None:
        """Restore the current process and select one existing workspace.

        Args:
            page (str): Toolkit-independent workspace navigation identifier.
        Returns:
            None: Shows and focuses the requested native page.
        """
        self.restore_window()
        self.tabs.setCurrentWidget(self._pages[page])
        if page == "flight":
            self._show_saved_flight_reports()
        elif page == "watcher":
            self._refresh_capture_context()
            self._watcher_scroll.verticalScrollBar().setValue(0)

    def _show_saved_flight_reports(self) -> None:
        """Open the existing saved-flight model over its owning workspace.

        Returns:
            None: Shows the catalog and actions without altering any active capture.
        """
        dialog = self._saved_reports_dialog
        create = dialog is None
        if dialog is None:
            dialog = QDialog(self)
            dialog.setWindowTitle(tr(current_language(), 'saved_reports'))
            dialog.setObjectName('savedReportsDialog')
            dialog.setWindowModality(Qt.WindowModality.WindowModal)
            layout = QVBoxLayout(dialog)
            report_bar = QMenuBar(dialog)
            layout.setMenuBar(report_bar)
            saved_menu = self.operator.saved_report_menu(
                self.flight_reports.create_action,
                self.flight_reports.refresh_create_action,
            )
            report_bar.addMenu(saved_menu)
            help_menu = report_bar.addMenu("&" + gettext("Help"))
            dialog.command_help = QtCommandHelp(
                dialog, report_bar, context=lambda: ("saved_flights", "flight"),
            )
            search_action = help_menu.addAction(gettext("Search commands and help…"))
            search_action.triggered.connect(dialog.command_help.show_search)
            contextual = help_menu.addAction(gettext("Contextual help"))
            contextual.setShortcut(QKeySequence("F1"))
            contextual.triggered.connect(
                lambda: dialog.command_help.show_contextual_help(("saved_flights", "flight")),
            )
            dialog.command_help.attach_context_action(self.operator.flights, "saved_flights")
            layout.addWidget(self.operator.flights)
            dialog.resize(900, 500)
            self._saved_reports_dialog = dialog
        if dialog.isMinimized():
            dialog.showNormal()
        else:
            dialog.show()
        if create:
            native_window = dialog.windowHandle()
            if native_window is not None:
                native_window.windowStateChanged.connect(self._saved_reports_window_state)
        self.operator.refresh_flight_target()
        self.operator.refresh()
        dialog.raise_()
        dialog.activateWindow()

    def _saved_reports_window_state(self, state: Qt.WindowState) -> None:
        """Refresh the saved-flight view when its native window is restored.

        Args:
            state (Qt.WindowState): New window state from the current report dialog.
        Returns:
            None: Reopens reads only while the report view can display them.
        """
        dialog = self._saved_reports_dialog
        if state != Qt.WindowState.WindowMinimized and dialog is not None and dialog.isVisible():
            self.operator.refresh()

    def _open_watcher_settings(self) -> None:
        """Open the focused Watcher preferences from the current workspace.

        Returns:
            None: Leaves Watcher presentation and active-session ownership in place.
        """
        self.settings.open_watcher_settings()

    def _choose_watcher_folder(self, finished: Callable[[bool], None] | None = None) -> None:
        """Choose a folder and keep the verified path until its save finishes.

        Args:
            finished (Callable[[bool], None] | None): Optional Photos continuation
                receiving True only after the selected folder is verified on disk.
        Returns:
            None: Submits the exact selection to the existing Settings writer.
        """
        logging.info('Qt Watcher folder: stage=picker_requested')
        if self._runtime_settings is None or self.settings_protected():
            logging.warning('Qt Watcher folder: stage=settings_unavailable')
            self.statusBar().showMessage(gettext('Wait for the current operation to finish.'))
            if finished is not None:
                finished(False)
            return
        current = str(self.settings.cached_runtime_values().get('watched_folder', ''))
        selected = QFileDialog.getExistingDirectory(self, gettext('Choose folder…'), current)
        if not selected or self.settings_protected():
            logging.info('Qt Watcher folder: stage=%s', 'save_blocked' if selected else 'cancelled')
            if finished is not None:
                finished(False)
            return

        def applied(folder: str) -> None:
            """Continue only after the Settings owner verifies its saved folder.

            Args:
                folder (str): Exact folder read back by the existing writer.
            Returns:
                None: Updates Watcher and resumes the accepted Photos action.
            """
            self._watcher_folder_saved(folder)
            logging.info('Qt Watcher folder: stage=saved')
            if finished is not None:
                finished(True)

        def refused() -> None:
            """Report a save failure and settle the current folder request.

            Returns:
                None: Leaves Watcher idle until a verified path is saved.
            """
            self._show_operation_status(gettext('Configuration error'))
            logging.warning('Qt Watcher folder: stage=save_failed')
            if finished is not None:
                finished(False)

        logging.info('Qt Watcher folder: stage=saving')
        if self.settings.submit_watched_folder(selected, applied, refused):
            self.statusBar().showMessage(gettext('Saving settings…'))

    def _watcher_folder_saved(self, folder: str) -> None:
        """Apply the verified folder to the Watcher label without new reads.

        Args:
            folder (str): Exact path from the completed Settings writer.
        Returns:
            None: Updates the Watcher workspace and shows saved status.
        """
        if self.capture is not None:
            self.capture.set_watched_folder(folder)
        self._show_operation_status(gettext('Configuration saved.'))

    def _request_key_revocation(self) -> None:
        """Admit the legacy key command against its actual writers and mode.

        Returns:
            None: Shows the confirmed Watcher command and its completion state.
        """
        self.show_page('settings')
        if self.capture is None or self.updater.busy():
            self.statusBar().showMessage(gettext('Wait for the current operation to finish.'))
            return
        if self.capture.revoke_legacy(
            lambda: self.updater.busy()
            or not self.settings.ready_for_legacy_revocation(),
        ):
            self.show_page('watcher')

    def _refresh_capture_context(self) -> None:
        """Show the cached folder and read target context off the Qt event loop.

        Returns:
            None: Schedules the latest projection without granting command authority.
        """
        commands = self.capture.commands if self.capture is not None else None
        if commands is None and self.import_flow is None:
            return
        if self.capture is not None:
            self.capture.set_watched_folder(str(
                self.settings.cached_runtime_values().get('watched_folder', ''),
            ))
        connections = self._connections
        sanitize = self._sanitize_worker

        def read(cancelled: Event, publish: Callable[[_CapturePresentation], None]) -> None:
            """Collect one display snapshot under the current lane generation.

            Args:
                cancelled (Event): Fence for a replaced view or destination.
                publish (Callable[[_CapturePresentation], None]): Native queued receiver.
            Returns:
                None: Leaves the Qt controls independent of local profile reads.
            """
            if cancelled.is_set():
                return
            target_label, linked_selected = '', False
            try:
                if connections is not None:
                    target = connections.active()
                    saved = connections.saved()
                    linked_selected = target is not None or saved is not None and saved.mode == 'linked'
                    if target is not None:
                        target_label = sanitize(target.title)
                    elif saved is not None and saved.mode == 'legacy':
                        target_label = gettext('API key')
            except (OSError, RuntimeError, ValueError):
                pass
            delete_uploaded, report_target = None, None
            if commands is not None and not cancelled.is_set():
                try:
                    delete_uploaded = commands.delete_uploaded_after_upload()
                    report_target = commands.report_target()
                except (OSError, RuntimeError, ValueError):
                    pass
            if not cancelled.is_set():
                publish(_CapturePresentation(target_label, linked_selected, delete_uploaded, report_target))

        self._capture_presentation_lane.submit(read)

    def _invalidate_capture_context(self) -> None:
        """Withdraw the displayed destination when a connection changes.

        Returns:
            None: Rechecks the new presentation without reusing an old upload label.
        """
        self._show_capture_context(_CapturePresentation('', False, None, None))
        self._refresh_capture_context()

    def _show_capture_context(self, view: _CapturePresentation) -> None:
        """Show the current destination and source disposition.

        Args:
            view (_CapturePresentation): Current presentation-only worker result.
        Returns:
            None: Paints the retained widgets without any mode or file reads.
        """
        self._report_presentation = view.report_target
        if self.capture is not None:
            folder = str(self.settings.cached_runtime_values().get('watched_folder', ''))
            self.capture.set_context(view.target_label, folder)
            self.capture.set_linked_upload_selected(view.linked_selected)
            self.capture.set_source_disposition(view.delete_uploaded)
            self.operator.refresh_flight_target()
        if self.import_flow is not None:
            self.import_flow.target.setText(
                gettext('Upload gallery: ') + view.target_label if view.target_label
                else gettext('Upload gallery: not set'),
            )

    def _photos_presence_context_changed(self, visible: bool) -> None:
        """Demand cached detection while linked Photos offers a SimBrief action.

        Args:
            visible (bool): Whether an eligible linked photo grid or its menu is shown.
        Returns:
            None: GamePresence also retains window and active-owner visibility gates.
        """
        if self.capture is None:
            return
        self.capture.set_photos_context_visible(visible)

    def _show_operation_status(self, message: str) -> None:
        """Expose a current connection or SimBrief result in the common footer.

        Args:
            message (str): Sanitized result emitted by the existing capture lane.
        Returns:
            None: Shows a brief native status message without switching pages.
        """
        self.statusBar().showMessage(message, DISPATCH_STATUS_DURATION_MS)

    def _page_changed(self, index: int) -> None:
        """Refresh passive rows when an operator page becomes visible.

        Args:
            index (int): Qt's selected tab position.
        Returns:
            None: Schedules a coalesced state projection when needed.
        """
        page = self.tabs.widget(index)
        if 0 <= index < len(self._nav_buttons):
            self._nav_buttons[index].setChecked(True)
        self._refresh_header_link()
        if page is not self.photos:
            if self.photos.detailOpen:
                self.photos.dismissPhoto()
            else:
                self.photos.stop_slideshow()
        if page in self.operator.pages or page is self._watcher_scroll or page is self._pages["import"]:
            self.operator.refresh()
        elif page is self.settings:
            self.settings.refresh()

    def _show_lightbox_shell(self, active: bool) -> None:
        """Give the retained Lightbox the full client area with its own controls.

        Args:
            active (bool): The Photos view entered or dismissed its detail surface.
        Returns:
            None: Restores chrome and pending update feedback after dismissal.
        """
        self._lightbox_active = active
        if active:
            self._shell_layout.setContentsMargins(0, 0, 0, 0)
        else:
            self._shell_layout.setContentsMargins(self._shell_margins)
        self._shell_layout.setSpacing(0 if active else self._shell_spacing)
        for surface in (self.header, self.rail, self._footer, self.menuBar()):
            surface.setVisible(not active)
        self.update_banner.setVisible(not active and bool(self.update_label.text()))

    def _ai_event(self, level: str, message: str) -> None:
        """Publish the AI worker event through the shared Activity writer.

        Args:
            level (str): Original stable event severity.
            message (str): Sanitized worker caption for the active process.
        Returns:
            None: Queues the event without emitting another server request.
        """
        self._record_activity('ai', level, message, '')

    def _import_event(self, level: str, message: str, job_id: str) -> None:
        """Record manual Import status through the common Activity writer.

        Args:
            level (str): Original Import worker severity.
            message (str): Activity caption from the current worker.
            job_id (str): Original durable job ID, or empty during preflight.
        Returns:
            None: Queues a sanitized recent Activity row off the event loop.
        """
        self._record_activity('import', level, message, job_id)

    def _watcher_event(self, level: str, message: str) -> None:
        """Record sanitized Watcher or Flight events in shared Activity.

        Args:
            level (str): Severity reported by the capture service.
            message (str): Redacted display message.
        Returns:
            None: Queues a recent status row for the existing disk writer.
        """
        self._record_activity('watcher', level, message, '')

    def _retry_import_from_activity(self) -> None:
        """Offer retry through the existing selected-job Import owner.

        Returns:
            None: Switches to Import for explicit preflight or progress feedback.
        """
        if self.import_flow is not None and not self.transfer_busy():
            self.show_page('import')
            self.import_flow.retry()

    def _capture_busy(self, _changed: bool) -> None:
        """Keep capture and mode-changing commands from racing shared writers.

        Args:
            _changed (bool): One participating writer's state notification.
        Returns:
            None: Report uploads retain their exact admitted destination.
        """
        exclusive = self.photos.busy() or self.updater.gate.active
        capture_owned = self.capture is not None and self.capture.busy()
        capture_writer_owned = (
            self.capture is not None and self.capture.blocks_import_admission()
        )
        self.flight_reports.setEnabled(not exclusive)
        self.flight_reports.set_capture_busy(capture_owned)
        self.operator.refresh_flight_target()
        if self._presentation_capture_busy != capture_owned:
            self._presentation_capture_busy = capture_owned
            self._refresh_capture_context()
        if self.import_flow is not None:
            self.import_flow.setEnabled(not exclusive)
            self.import_flow.set_admission_locked(capture_writer_owned)
        self.photos._schedule_contextual_watcher(False)

    def _sync_import_capture_actions(self) -> None:
        """Project live Finish, Progress, Review and safe cleanup into Import.

        Returns:
            None: Leaves every lifecycle action on the existing QtCapture owner.
        """
        if self.import_flow is None or self.capture is None:
            return
        self.import_flow.set_capture_actions(*self.capture.import_capture_actions())

    def _settings_applied(self, address: str, close_to_tray: bool) -> None:
        """Reflect accepted runtime settings in the existing Qt window.

        Args:
            address (str): Saved gallery endpoint used to suggest a connection.
            close_to_tray (bool): Current window close behavior.
        Returns:
            None: Updates the view without reloading or transmitting credentials.
        """
        self.photos.gallery_address = address
        self.close_to_tray = close_to_tray
        self._invalidate_capture_context()

    def settings_protected(self) -> bool:
        """Check current writers before admitting a profile change.

        Returns:
            bool: True if settings must wait for active ownership.
        """
        return self.operator_busy() or self.ai.has_work()

    def update_protected(self) -> bool:
        """Admit installation only when every active writer can reach quiescence.

        Returns:
            bool: True for work that the current update checkpoint cannot preserve.
        """
        if self.other_writer_busy() or self.ai.has_work():
            return True
        capture = self.capture
        if capture is None or not capture.busy():
            return False
        return not self.updater.installed or not capture.can_checkpoint()

    def transfer_busy(
        self, *, allow_linked_rename: bool = False, allow_failed_cleanup: bool = False,
    ) -> bool:
        """Keep gallery access alive while another view owns a transfer.

        Args:
            allow_linked_rename (bool): Allow a title edit during steady linked
                capture through the existing shared upload and writer fences.
            allow_failed_cleanup (bool): Allow creation through the current
                grant when a stopped Watcher's key closure awaits retry.
        Returns:
            bool: True if an active operation must block this Photos action.
        """
        return ((self.import_flow is not None and self.import_flow.blocks_capture())
                or (self.capture is not None and self.capture.blocks_connection_action(
                    allow_linked_rename=allow_linked_rename,
                    allow_failed_cleanup=allow_failed_cleanup,
                ))
                or self.flight_reports.busy() or self.ai.has_work() or self.updater.gate.active)

    def _record_activity(self, operation: str, level: str, message: str, job_id: str) -> None:
        """Translate the current footer while retaining durable source captions.

        Args:
            operation (str): Existing application Activity category.
            level (str): Worker event severity.
            message (str): Original statement to redact before persistence.
            job_id (str): Associated stable manual job, if present.
        Returns:
            None: Leaves all persistent Activity writes to the shared owner.
        """
        safe = self._sanitize_worker(message)
        self._publish_latest(gettext(safe))
        if self._activity_writer is not None:
            self._activity_writer.submit(ActivityEvent(
                level=level, message=safe,
                operation=operation, job_id=job_id,
            ))
        if (self.operator.activity.isVisible() and not self.isMinimized()
                and not self._activity_timer.isActive()):
            self._activity_timer.start()

    def _refresh_visible_activity(self) -> None:
        """Apply one queued history refresh only while its surface is visible.

        Returns:
            None: Leaves worker event recording independent of presentation.
        """
        if self.operator.activity.isVisible() and not self.isMinimized():
            self.operator.refresh()

    def _ai_finished(self) -> None:
        """Resume an explicitly requested exit after real worker completion.

        Returns:
            None: Acts only when a close or restart is already pending.
        """
        if self._exit_after_ai:
            self._exit_after_ai = False
            self._restart_ready(self.restart_requested)

    def _screen_bounds(self) -> tuple[int, int, int, int]:
        """Return the nearest available desktop rectangle in logical pixels.

        Returns:
            tuple[int, int, int, int]: Usable screen x, y, width and height.
        """
        screen = self.screen() or QApplication.primaryScreen()
        if screen is None:
            return 0, 0, *QT_WINDOW_MINIMUM
        area = screen.availableGeometry()
        return area.x(), area.y(), area.width(), area.height()

    def _restore_layout(self) -> None:
        """Restore the existing geometry schema with the current DPI bounds.

        Returns:
            None: Applies normal bounds and the saved maximization state.
        """
        bounds = self._screen_bounds()
        width, height = (int(value) for value in WATCHER_WINDOW_GEOMETRY.split("x"))
        state = _read_ui_layout(self._layout_path, bounds, QT_WINDOW_MINIMUM)
        self._layout = state or _clamp_ui_layout_state(
            ViewLayoutState(width, height, bounds[0], bounds[1], "normal", PHOTOS_TREE_WIDTH),
            bounds, QT_WINDOW_MINIMUM,
        )
        self.setMinimumSize(min(QT_WINDOW_MINIMUM[0], bounds[2]), min(QT_WINDOW_MINIMUM[1], bounds[3]))
        self.setGeometry(self._layout.x, self._layout.y, self._layout.width, self._layout.height)
        if self._layout.window_state == "zoomed":
            self.setWindowState(Qt.WindowState.WindowMaximized)
        self.photos.restore_tree_width(self._layout.photos_tree_width)
        self.photos.restore_inspector_width(self._layout.photos_info_width)

    def _schedule_layout_save(self) -> None:
        """Coalesce visible window or pane-split movement into one write.

        Returns:
            None: Starts the shared layout debounce timer when appropriate.
        """
        if self.isVisible() and self._layout is not None:
            self._layout_timer.start()

    def moveEvent(self, event: QMoveEvent) -> None:
        """Observe a Qt desktop position change.

        Args:
            event (QMoveEvent): Native window movement.
        Returns:
            None: Passes through default behavior and schedules one save.
        """
        super().moveEvent(event)
        self._schedule_layout_save()

    def resizeEvent(self, event: QResizeEvent) -> None:
        """Observe a Qt desktop size change.

        Args:
            event (QResizeEvent): Native window resize.
        Returns:
            None: Passes through default behavior and schedules one save.
        """
        super().resizeEvent(event)
        self._schedule_layout_save()

    def _save_layout(self) -> None:
        """Save only current ordinary window placement via the common owner.

        Returns:
            None: Queues a valid layout without storing maximized dimensions.
        """
        if (self._layout is None or not self.isVisible()
                or self.isMinimized() or self.isFullScreen()):
            return
        geometry = self.normalGeometry() if self.isMaximized() else self.geometry()
        state = _clamp_ui_layout_state(replace(
            self._layout,
            x=geometry.x(), y=geometry.y(), width=geometry.width(), height=geometry.height(),
            window_state="zoomed" if self.isMaximized() else "normal",
            photos_tree_width=self.photos.tree_width() or self._layout.photos_tree_width,
            photos_info_width=self.photos.preferred_inspector_width,
        ), self._screen_bounds(), QT_WINDOW_MINIMUM)
        if state == self._layout and self._layout_writer.poll(self._layout_generation) is not False:
            return
        try:
            self._layout_generation = self._layout_writer.submit(state)
        except RuntimeError:
            logging.debug("Qt window layout could not be queued.")
            return
        self._layout = state

    def restore_window(self) -> None:
        """Activate the current window without creating a second UI owner.

        Returns:
            None: Displays existing state with its established maximization.
        """
        if self.isMinimized():
            self.setWindowState(self.windowState() & ~Qt.WindowState.WindowMinimized)
        self.show()
        self.raise_()
        self.activateWindow()

    def hide_to_tray(self) -> None:
        """Hide only after an available tray can restore the same window.

        Returns:
            None: Leaves the window visible on platforms without a native tray.
        """
        if self._tray is not None and self._tray.isVisible():
            self._save_layout()
            self.hide()

    def open_local(self, path: Path) -> None:
        """Open an explicit user-owned application log or configuration path.

        Args:
            path (Path): Fixed existing local path from the application menu.
        Returns:
            None: Delegates to the native desktop shell.
        """
        QDesktopServices.openUrl(QUrl.fromLocalFile(str(path)))

    def graphics_api(self) -> str:
        """Return the observed Qt scene graph API without inferring hardware.

        Returns:
            str: Qt's reported API name for the live viewport.
        """
        return self.photos.quick.quickWindow().rendererInterface().graphicsApi().name

    def copy_diagnostics(self) -> None:
        """Copy the current cached owner and Watcher health snapshot.

        Returns:
            None: Copies immediately without config, log, network or owner I/O.
        """
        QApplication.clipboard().setText(self._current_live_support_report())
        self.statusBar().showMessage(gettext('Diagnostics copied.'))

    def _current_live_support_report(self) -> str:
        """Build an immediate privacy-filtered view from cached owner facts.

        Returns:
            str: Bounded live subsystem status without settings, log or I/O.
        """
        runtime = self._support_runtime_snapshot()
        return build_support_report(
            self._current_live_support_diagnostic(), {}, runtime,
        )

    def _support_runtime_snapshot(self) -> dict[str, str]:
        """Collect only fixed process metadata already available in memory.

        Returns:
            dict[str, str]: Allowlisted runtime labels for the support report.
        """
        return {
            'app_version': self.version,
            'python_version': sys.version.split()[0],
            'platform': f'{platform.system()} {platform.release()}',
            'machine': platform.machine(),
            'runtime': 'installed' if getattr(sys, 'frozen', False) else 'source',
        }

    def _current_live_support_diagnostic(
        self, *, include_incident_history: bool = True,
    ) -> str:
        """Capture fixed owner states and the cached Watcher health projection.

        Args:
            include_incident_history (bool): Whether to append the current
                in-memory history section to the captured diagnostic.

        Returns:
            str: Current redacted-schema diagnostic text with no owner I/O.
        """
        capture = self.capture
        health = (
            capture.commands.watcher_health()
            if capture is not None else None
        )
        import_flow = self.import_flow
        recovery = self._profile_recovery
        settings = getattr(self, 'settings', None)
        photos_busy = getattr(self.photos, 'busy', None)
        states: dict[str, str] = {
            'watcher': (
                'active' if health is not None else
                'unknown' if capture is not None else 'not_applicable'
            ),
            'import': (
                'active' if import_flow is not None and import_flow.busy()
                else 'idle' if import_flow is not None else 'not_applicable'
            ),
            'flight': 'active' if self.flight_reports.busy() else 'idle',
            'photos': (
                'active' if callable(photos_busy) and photos_busy() else
                'idle' if callable(photos_busy) else 'unknown'
            ),
            'ai': 'active' if self.ai.has_work() else 'idle',
            'settings': (
                'active' if settings is not None and (
                    settings.writes_storage()
                    or settings.writes_connection_test()
                ) else 'idle' if settings is not None else 'not_applicable'
            ),
            'updater': 'active' if self.updater.busy() else 'idle',
        }
        parts = [
            f'WinApp: {self.version}',
            f'Qt: {qVersion()} ({QApplication.platformName()})',
            f'Qt Quick API: {self.graphics_api()}',
            format_live_support_snapshot(states, health),
        ]
        if include_incident_history:
            parts.append(format_watch_incident_support(
                self.profile,
            ))
        parts.extend((
            format_utc_preference_support(
                getattr(capture.commands, 'utc_preference', None)
                if capture is not None else None,
            ),
            import_flow.support_health() if import_flow is not None else 'Import health: unavailable',
            recovery.support_snapshot(import_review=self._profile_recovery_import_review)
            if recovery is not None else 'Local profile recheck: idle',
            self.updater.support_snapshot(),
            format_overlay_support(self._overlay.diagnostics()),
        ))
        return '\n'.join(parts)

    def _open_log(self) -> None:
        """Open the existing local rotating log through the platform shell.

        Returns:
            None: Opens only the known file in the current profile if present.
        """
        path = self.profile / 'watcher.log'
        if path.is_file():
            self.open_local(path)

    def open_support_report(self) -> None:
        """Review redacted diagnostics before copying or saving them locally.

        Returns:
            None: Shows a modal native report with local-only actions.
        """
        if self._support_dialog is not None:
            self._support_dialog.raise_()
            return
        dialog = QDialog(self)
        dialog.setWindowTitle(gettext('Support diagnostics'))
        dialog.setAttribute(Qt.WidgetAttribute.WA_DeleteOnClose)
        layout = QVBoxLayout(dialog)
        notice = QLabel(gettext(
            'Review this report before sharing. Credentials, local paths '
            'and URL query values are filtered. Files and photographs are not '
            'attached. Nothing is sent automatically.'
        ))
        notice.setWordWrap(True)
        layout.addWidget(notice)
        controls = QHBoxLayout()
        controls.addWidget(ActionButton(gettext('Refresh report'), self._request_support_report, icon='refresh'))
        controls.addWidget(ActionButton(gettext('Copy report'), self._copy_displayed_support))
        controls.addWidget(ActionButton(gettext('Save report…'), self._save_displayed_support, primary=True))
        controls.addStretch()
        controls.addWidget(ActionButton(gettext('Close'), dialog.reject))
        layout.addLayout(controls)
        self._support_preview = QPlainTextEdit()
        self._support_preview.setAccessibleName(gettext('Support diagnostics'))
        self._support_preview.setReadOnly(True)
        layout.addWidget(self._support_preview, stretch=1)
        self._support_status = QLabel()
        layout.addWidget(self._support_status)
        self._support_dialog = dialog
        dialog.finished.connect(self._close_support_report)
        dialog.resize(self.centralWidget().size())
        dialog.open()
        self._support_preview.setFocus()
        self._request_support_report()

    def _request_support_report(self) -> None:
        """Collect local support data without blocking the GUI event loop.

        Returns:
            None: Starts the latest bounded local read with no network activity.
        """
        diagnostic = self._current_live_support_diagnostic(
            include_incident_history=False,
        )
        cached_incidents = format_support_incidents(self.profile)
        preview_diagnostic = '\n'.join((diagnostic, cached_incidents))
        runtime = self._support_runtime_snapshot()
        if self._support_status is not None:
            self._support_status.setText(gettext('Loading…'))
        if self._support_preview is not None:
            self._support_preview.setPlainText(
                build_support_report(preview_diagnostic, {}, runtime),
            )

        def collect(cancelled: Event, publish: Callable[[str], None]) -> None:
            """Publish a redacted snapshot from the shared local report builder.

            Args:
                cancelled (Event): This report read's current lifetime fence.
                publish (Callable[[str], None]): Queued safe report receiver.
            Returns:
                None: Returns one text report while its request remains active.
            """
            if cancelled.is_set():
                return
            values = self._runtime_settings.load() if self._runtime_settings is not None else {}
            incidents = format_support_incidents(
                self.profile, include_disk=True,
            )
            report = build_support_report(
                '\n'.join((diagnostic, incidents)),
                values, runtime, self.profile / 'watcher.log',
                secrets=(str(values.get('api_key', '')),),
            )
            if not cancelled.is_set():
                publish(report)

        self._support_lane.submit(collect)

    def _show_support_report(self, report: str) -> None:
        """Publish only the current redacted local report.

        Args:
            report (str): Complete bounded text from the privacy-filtering owner.
        Returns:
            None: Updates the visible report; copying remains an explicit action.
        """
        if self._support_preview is not None and self._support_status is not None:
            self._support_preview.setPlainText(report)
            self._support_status.setText(gettext(
                'Report ready · {report_count:,} characters · collected locally'
            ).format(report_count=len(report)))

    def _finish_support_report(self, failure: str) -> None:
        """Show a redacted failure outcome for the current collection only.

        Args:
            failure (str): Exception category from the read lane, or empty.
        Returns:
            None: Leaves the previous report usable after a read failure.
        """
        if failure:
            message = gettext('Report collection failed: ') + failure
            if self._support_status is not None:
                self._support_status.setText(message)
            self.statusBar().showMessage(message)

    def _copy_displayed_support(self) -> None:
        """Copy the report currently visible to the user.

        Returns:
            None: Leaves the clipboard untouched until a report is available.
        """
        if self._support_preview is not None and self._support_status is not None:
            report = self._support_preview.toPlainText()
            if report:
                QApplication.clipboard().setText(report)
                self._support_status.setText(gettext('Displayed report copied to clipboard.'))

    def _save_displayed_support(self) -> None:
        """Save exactly the currently displayed report with the shared owner.

        Returns:
            None: Saves only to a destination explicitly chosen in the local picker.
        """
        if self._support_preview is None or self._support_status is None:
            return
        report = self._support_preview.toPlainText()
        if not report:
            return
        selected, _filter = QFileDialog.getSaveFileName(
            self._support_dialog, gettext('Save support report'),
            str(self.profile / 'PHP-Gallery-support.txt'),
            f"{gettext('Text files')} (*.txt);;{gettext('All files')} (*)",
        )
        if not selected:
            return
        try:
            save_support_report(Path(selected), report)
        except OSError as exc:
            self._support_status.setText(gettext('Could not save report: ') + type(exc).__name__)
        else:
            self._support_status.setText(gettext('Displayed report saved locally. Nothing was sent.'))

    def _close_support_report(self, _result: int) -> None:
        """Withdraw the closed dialog and its passive pending reads.

        Args:
            _result (int): Modal close result, with no persistent transition.
        Returns:
            None: Releases the view references and retires the read lane request.
        """
        self._support_lane.cancel()
        self._support_dialog = None
        self._support_preview = None
        self._support_status = None

    def check_updates(self) -> None:
        """Open the shared verified update flow from the header.

        Returns:
            None: Shows the single update surface for this application.
        """
        if self.capture is not None:
            self.capture.cancel_pending_startup_finish()
        self.updater.present()

    def _update_offer(self, version: str) -> None:
        """Update the common header caption when a verified offer changes.

        Args:
            version (str): Available exact version, or empty if current.
        Returns:
            None: Keeps the same header action and shows the offered version.
        """
        self.updates_button.setIcon(qt_icon("upload" if version else "refresh"))
        hint = (gettext("Update {update_available_version} available").format(update_available_version=version)
                if version else gettext("Check for updates or open the available update"))
        self.updates_button.setToolTip(hint)
        self.updates_button.setAccessibleName(hint)
        self.update_label.setText(hint if version else "")
        self.update_banner.setVisible(not self._lightbox_active and bool(version))

    def restart(self) -> None:
        """Request normal exit followed by the existing launcher relaunch.

        Returns:
            None: The launcher retains its profile owner through Qt teardown.
        """
        self._cancel_waiting_close()
        if self.import_flow is not None:
            self.import_flow.cancel_startup_recovery()
        if self.capture is not None:
            self.capture.cancel_pending_startup_finish()
        self.photos.close_scope_link()
        link_owner = self.photos.link_write_owner()
        link_write_active = link_owner is not None and link_owner.active()
        if (self.capture is not None and self.capture.can_checkpoint()
                and not self.updater.busy() and not link_write_active):
            self.capture.checkpoint_restart()
            return
        finish = self._finish_retaining_close()
        if finish is not None or self.operator_busy():
            if not self._request_deferred_close(relaunch=True, finish=finish):
                logging.info('Desktop restart deferred; backend=pyside6; reason=owned_work')
                self.statusBar().showMessage(
                    gettext('Wait for the current operation to finish.'),
                )
        else:
            self._restart_ready()

    def _deferred_close_conflict(
        self, watcher_start: bool, waiting_for_finish: bool = False,
        waiting_for_utc: bool = False, waiting_for_link: bool = False,
    ) -> bool:
        """Check physical owners outside the command this close is waiting for.

        Args:
            watcher_start (bool): True while waiting for an exact startup command.
            waiting_for_finish (bool): The caller has verified the exact
                ordinary finalizer and will wait for capture ownership to end.
            waiting_for_utc (bool): The caller has verified that only the exact
                physical UTC owner remains active.
            waiting_for_link (bool): The caller has captured the exact active
                Photos link writer and will continue checking its token.
        Returns:
            bool: True if other work requires its own normal close admission.
        """
        return (
            self.updater.busy() or self.updater.gate.active or self.ai.has_work()
            or (not (watcher_start or waiting_for_finish or waiting_for_utc)
                and self.capture is not None and self.capture.busy())
            or ((watcher_start or waiting_for_finish or waiting_for_utc
                 or waiting_for_link) and (
                self.settings.writes_storage() or self.settings.writes_connection_test()
            ))
            or (self.import_flow is not None and self.import_flow.busy())
            or self.flight_reports.busy()
            or (self.photos.busy() and not waiting_for_link)
        )

    def _utc_release_state(
        self, *, expected_generation: int | None = None,
        expected_identity: int | None = None,
        expected_commands_identity: int | None = None,
    ) -> CaptureStatus | None:
        """Return a snapshot proving UTC is the sole current physical owner.

        Args:
            expected_generation (int | None): Captured manager generation while
                a close waits, or None when admitting a new wait.
            expected_identity (int | None): Captured reservation identity, or
                None when admitting a new wait.
            expected_commands_identity (int | None): Captured command-owner
                identity, or None when admitting a new wait.

        Returns:
            CaptureStatus | None: Exact UTC-only owner projection, or None when
                another lifecycle owner, command, or generation is present.
        """
        capture = self.capture
        close_wait_idle = getattr(capture, 'close_wait_idle', None)
        if capture is None or not callable(close_wait_idle) or not close_wait_idle():
            return None
        commands = getattr(capture, 'commands', None)
        if (commands is None or expected_commands_identity is not None
                and id(commands) != expected_commands_identity):
            return None
        snapshot = getattr(commands, 'snapshot', None)
        if not callable(snapshot):
            return None
        state = snapshot()
        if not isinstance(state, CaptureStatus):
            return None
        if (expected_generation is not None
                and state.utc_generation != expected_generation):
            return None
        if (expected_identity is not None
                and state.utc_owner_identity not in (0, expected_identity)):
            return None
        if (state.utc_generation <= 0 or state.utc_owner_identity <= 0
                and state.utc_owner_alive):
            return None
        if expected_identity is None:
            return state if state.utc_only_owner else None
        if state.utc_owner_alive:
            return (
                state if state.utc_only_owner
                and state.utc_owner_identity == expected_identity
                else None
            )
        return (
            state if not state.alive and state.utc_close_uncontested
            else None
        )

    def _finish_retaining_close(self) -> CaptureStatus | None:
        """Capture the ordinary Finish that still owns work or temporary access.

        Returns:
            CaptureStatus | None: Exact finish projection eligible to defer
                close, including its pending contextual key after completion.
        """
        commands = getattr(self.capture, 'commands', None)
        if commands is None:
            return None
        state = commands.snapshot()
        if (isinstance(state, CaptureStatus) and state.ordinary_finish
                and state.finalizer_identity > 0
                and (state.finishing or (state.phase == 'completed'
                                         and state.contextual_target_identity))):
            return state
        return None

    def _request_deferred_close(
        self, *, relaunch: bool, finish: CaptureStatus | None = None,
    ) -> bool:
        """Keep one explicit close while a supported operation drains.

        Args:
            relaunch (bool): Whether the operator requested Restart or Exit.
            finish (CaptureStatus | None): Exact eligible Finish projected at
                this close command's admission, when present.
        Returns:
            bool: True when the current command generation owns this wait.
        """
        capture = self.capture
        settings_wait = (
            self.settings.writes_storage() or self.settings.writes_connection_test()
        )
        finish_identity = finish.finalizer_identity if finish is not None else None
        contextual_target_identity = finish.contextual_target_identity if finish is not None else 0
        utc_state = (
            self._utc_release_state()
            if not settings_wait and finish_identity is None else None
        )
        waiting_for_utc = utc_state is not None
        link_owner = self.photos.link_write_owner()
        waiting_for_link = bool(
            not settings_wait and finish_identity is None and not waiting_for_utc
            and link_owner is not None and link_owner.active()
        )
        watcher_start = (
            not settings_wait and finish_identity is None and not waiting_for_utc
            and not waiting_for_link
        )
        if self._deferred_close_conflict(
                watcher_start, finish_identity is not None, waiting_for_utc,
                waiting_for_link):
            return False
        if watcher_start:
            if capture is None:
                return False
            generation, running = capture.watcher_start_work()
            if not running:
                return False
            capture.cancel_start()
            notice = gettext(
                'Cancellation requested. Waiting for the current local operation to finish.',
            )
        elif finish_identity is not None:
            generation = finish_identity
            notice = (
                gettext('WinApp will restart when the current work is complete.')
                if relaunch else
                gettext('WinApp will exit when the current work is complete.')
            )
        elif waiting_for_utc:
            assert utc_state is not None
            generation = utc_state.utc_owner_identity
            notice = (
                gettext('WinApp will restart when the current work is complete.')
                if relaunch else
                gettext('WinApp will exit when the current work is complete.')
            )
        elif waiting_for_link:
            assert link_owner is not None
            generation = id(link_owner)
            notice = (
                gettext('WinApp will restart when the current work is complete.')
                if relaunch else
                gettext('WinApp will exit when the current work is complete.')
            )
        else:
            generation, failed = self.settings.close_work()
            if failed:
                return False
            notice = (
                gettext('WinApp will restart after Settings finishes.')
                if relaunch else gettext('WinApp will exit after Settings finishes.')
            )
        self._deferred_close = _DeferredClose(
            generation, relaunch, notice, watcher_start, finish_identity,
            contextual_target_identity,
            utc_state.utc_generation if waiting_for_utc else 0,
            utc_state.utc_owner_identity if waiting_for_utc else 0,
            id(capture.commands) if waiting_for_utc and capture is not None else 0,
            link_owner if waiting_for_link else None,
        )
        self.statusBar().showMessage(notice)
        self._deferred_close_timer.start()
        return True

    def _continue_waiting_close(self) -> None:
        """Re-enter ordinary close only after the retained command settles.

        Returns:
            None: Keeps waiting while that owner is live, or performs the
                original action once after verified completion.
        """
        pending = self._deferred_close
        if pending is None:
            return
        if self._exiting or self._shutdown_done:
            self._cancel_waiting_close()
            return
        capture = self.capture
        if pending.watcher_start:
            if capture is None:
                self._cancel_waiting_close()
                return
            generation, running = capture.watcher_start_work()
            failed = False
        elif pending.finish_identity is not None:
            if capture is None:
                self._cancel_waiting_close()
                return
            state = capture.commands.snapshot()
            generation = state.finalizer_identity
            if (state.contextual_target_identity
                    and state.contextual_target_identity
                    != pending.contextual_target_identity):
                self._cancel_waiting_close()
                return
            failed = (not state.ordinary_finish or state.phase in {'error', 'cancelled'}
                      or (not state.finishing and state.phase != 'completed'))
            # The capture poll starts key cleanup. A retained target keeps the
            # intent pending before a worker starts and after an uncertain reply.
            running = bool(state.finishing or state.alive
                           or state.contextual_target_identity or capture.busy())
        elif pending.utc_owner_identity:
            state = self._utc_release_state(
                expected_generation=pending.utc_generation,
                expected_identity=pending.utc_owner_identity,
                expected_commands_identity=pending.capture_commands_identity,
            )
            if state is None:
                self._cancel_waiting_close()
                self.statusBar().showMessage(
                    gettext('Wait for the current operation to finish.'),
                )
                return
            generation = pending.utc_owner_identity
            failed = False
            running = state.utc_owner_alive
        elif pending.link_write_owner is not None:
            current_owner = self.photos.link_write_owner()
            if current_owner is not pending.link_write_owner:
                self._cancel_waiting_close()
                self.statusBar().showMessage(
                    gettext('Wait for the current operation to finish.'),
                )
                return
            generation = id(current_owner)
            failed = False
            running = current_owner.active()
        else:
            generation, failed = self.settings.close_work()
            running = self.settings.writes_storage() or self.settings.writes_connection_test()
        if failed or generation != pending.generation:
            self._cancel_waiting_close()
            return
        if self._deferred_close_conflict(
                pending.watcher_start, pending.finish_identity is not None,
                bool(pending.utc_owner_identity),
                bool(pending.link_write_owner is not None
                     and pending.link_write_owner.active())):
            self._cancel_waiting_close()
            self.statusBar().showMessage(
                gettext('Wait for the current operation to finish.'),
            )
            return
        if running:
            if pending.watcher_start and capture is not None:
                capture.cancel_start()
            self._deferred_close_timer.start()
            return
        self._cancel_waiting_close()
        if pending.relaunch:
            self.restart()
        else:
            self.exit_window()

    def _cancel_waiting_close(self) -> None:
        """Withdraw the pending close and its own status text.

        Returns:
            None: Preserves any newer status published by another operation.
        """
        pending = self._deferred_close
        self._deferred_close = None
        self._deferred_close_timer.stop()
        if pending is not None and self.statusBar().currentMessage() == pending.notice:
            self.statusBar().clearMessage()

    def _restart_ready(self, relaunch: bool = True) -> None:
        """Exit only after the live capture releases its workspace.

        Args:
            relaunch (bool): Preserve the shell's explicit restart intent.
        Returns:
            None: The launcher applies the saved backend if a restart is requested.
        """
        self._cancel_waiting_close()
        if self.import_flow is not None:
            self.import_flow.cancel_startup_recovery()
        self.restart_requested = relaunch
        self._exiting = True
        self.close()

    def exit_window(self) -> None:
        """Exit explicitly even when ordinary close would hide to tray.

        Returns:
            None: Runs the same final close path used by a visible window.
        """
        self._restart_ready(relaunch=False)

    def operator_busy(self) -> bool:
        """Check each active desktop writer before exiting or restarting.

        Returns:
            bool: True while an operation could still own accepted work or files.
        """
        return (self.other_writer_busy() or self.updater.busy()
                or (self.capture is not None and self.capture.busy()))

    def other_writer_busy(self) -> bool:
        """Check the Import and saved Flight writers outside live capture.

        Returns:
            bool: True while a competing command can still own local work.
        """
        settings = getattr(self, 'settings', None)
        return ((self.import_flow is not None and self.import_flow.busy())
                or (settings is not None and (settings.writes_storage() or settings.writes_connection_test()))
                or self.flight_reports.busy() or self.photos.busy() or self.updater.gate.active)

    def capture_start_busy(self) -> bool:
        """Guard capture Start against a writer or a retiring credential.

        Returns:
            bool: True while shared upload admission or updater ownership is held.
        """
        return ((self.import_flow is not None and self.import_flow.blocks_capture())
                or self.photos.removing_link()
                or self.updater.gate.active)

    def capture_command_busy(self) -> bool:
        """Guard capture mutations against owners of shared writes.

        Returns:
            bool: True while Import uploads, target mutations, Flight report
                work, settings persistence or update owns a conflicting resource.
                Import preflight, connection tests and independent AI work do
                not own the Watcher upload or flight workspace writers.
        """
        settings = getattr(self, 'settings', None)
        return (
            (self.import_flow is not None and self.import_flow.blocks_capture())
            or (settings is not None and settings.writes_storage())
            or self.flight_reports.busy()
            or self.photos.busy()
            or self.updater.gate.active
        )

    def capture_command_block_reason(self) -> str | None:
        """Name the live writer that currently blocks Watcher mutations.

        Returns:
            str | None: Localized next action for the exact active owner, or
                None when no shared mutation fence is held.
        """
        if self.import_flow is not None and self.import_flow.blocks_capture():
            return gettext(
                'An Import upload is active. Wait for it to finish before retrying this Watcher action.',
            )
        settings = getattr(self, 'settings', None)
        if settings is not None and settings.writes_storage():
            return gettext(
                'Settings are saving changes. Wait for storage to finish before retrying this Watcher action.',
            )
        if self.flight_reports.busy():
            return gettext(
                'A Flight report is being generated. Wait for it to finish before retrying this Watcher action.',
            )
        if self.photos.busy():
            return gettext(
                'A Photos operation is active. Wait for it to finish before retrying this Watcher action.',
            )
        if self.updater.gate.active:
            return gettext(
                'An update is in progress. Wait for it to finish before retrying this Watcher action.',
            )
        return None

    def capture_start_blocker(self) -> str | None:
        """Name the exact owner that currently blocks new capture admission.

        Returns:
            str | None: Localized Import or updater reason, or None when no
                shared admission blocker remains.
        """
        if self.import_flow is not None and self.import_flow.blocks_capture():
            return gettext(
                'Wait for the active Import upload to finish before starting capture.',
            )
        if self.updater.gate.active:
            return gettext(
                'Wait for the update operation to finish before starting capture.',
            )
        return None

    def closeEvent(self, event: QCloseEvent) -> None:
        """Release read activity and native objects during actual shutdown.

        Args:
            event (QCloseEvent): Window close request from Qt or explicit exit.
        Returns:
            None: Hides a tray-enabled window or accepts coordinated exit.
        """
        self._cancel_waiting_close()
        self.photos.close_scope_link()
        link_owner = self.photos.link_write_owner()
        link_write_active = link_owner is not None and link_owner.active()
        if not self._exiting and self.close_to_tray and self._tray is not None and self._tray.isVisible():
            self._layout_close_timer.stop()
            self._layout_close_deadline = None
            self.hide_to_tray()
            event.ignore()
            return
        if self.import_flow is not None:
            self.import_flow.cancel_startup_recovery()
        if self.capture is not None:
            self.capture.cancel_pending_startup_finish()
        if (self.capture is not None and self.capture.can_checkpoint()
                and not self.updater.busy() and not link_write_active):
            self.capture.checkpoint_restart(relaunch=False)
            event.ignore()
            return
        finish = self._finish_retaining_close()
        if finish is not None or self.operator_busy():
            self._cancel_activity_close_wait()
            self._layout_close_deadline = None
            relaunch = self._exiting and self.restart_requested
            self._exiting = False
            self.restart_requested = False
            if not self._request_deferred_close(relaunch=relaunch, finish=finish):
                self.statusBar().showMessage(gettext('Wait for the current operation to finish.'))
            event.ignore()
            return
        self.ai.stop()
        if self.ai.has_work():
            self._exit_after_ai = True
            self.statusBar().showMessage(gettext("Wait for the current operation to finish."))
            event.ignore()
            return
        if self._profile_recovery is not None:
            # An optional flush cannot admit startup work after an accepted Exit.
            self._profile_recovery.close()
            self._profile_recovery = None
        if self._activity_writer is not None and not self._activity_close_ready:
            flushed = self._activity_writer.poll_flush()
            if flushed is None:
                if self._activity_close_deadline is None:
                    self._activity_close_deadline = (
                        time.monotonic() + QT_ACTIVITY_FLUSH_SECONDS
                    )
                if time.monotonic() < self._activity_close_deadline:
                    self._schedule_activity_close_poll()
                    event.ignore()
                    return
            closed = self._activity_writer.poll_close()
            self._activity_close_ready = True
            self._cancel_activity_close_wait()
            if flushed is not True or closed is False:
                self._log_activity_close_timeout()
        # Optional placement has a separate owner. The final captured sample
        # gets a bounded event-loop observation before the outgoing writer seals.
        self._save_layout()
        if self._layout_writer.poll(self._layout_generation) is None:
            if self._layout_close_deadline is None:
                self._layout_close_deadline = time.monotonic() + UI_LAYOUT_CLOSE_FLUSH_SECONDS
            if time.monotonic() < self._layout_close_deadline:
                self._layout_close_timer.start()
                event.ignore()
                return
        if not self._flight_telemetry.close(0.0):
            self._exiting = True
            self.statusBar().showMessage(gettext('Waiting for SimConnect to release the flight recorder.'))
            self._layout_close_timer.start()
            event.ignore()
            return
        self.shutdown()
        event.accept()

    def _schedule_activity_close_poll(self) -> None:
        """Start the optional close timer only when Activity needs a wait.

        Returns:
            None: One Qt timer observes the pending close without joining.
        """
        timer = self._activity_close_timer
        if timer is None:
            timer = QTimer(self)
            timer.setInterval(QT_ACTIVITY_CLOSE_POLL_MS)
            timer.timeout.connect(self._poll_activity_close)
            self._activity_close_timer = timer
        if not timer.isActive():
            timer.start()

    def _poll_activity_close(self) -> None:
        """Retain Qt close while the optional Activity writer flushes.

        Returns:
            None: Rechecks the writer on the Qt event loop and resumes the same
                latest close choice after completion or the existing deadline.
        """
        timer = self._activity_close_timer
        if timer is None:
            return
        writer = self._activity_writer
        if writer is None or self._shutdown_done:
            timer.stop()
            return
        flushed = writer.poll_flush()
        if (flushed is None and self._activity_close_deadline is not None
                and time.monotonic() < self._activity_close_deadline):
            return
        timer.stop()
        # _exiting and restart_requested remain owned by the latest explicit
        # close choice while the window observes the nonterminal flush.
        self.close()

    def _cancel_activity_close_wait(self) -> None:
        """Withdraw only the optional flush observation after owner conflict.

        Returns:
            None: Leaves the shared writer open for work admitted after this
                close was deferred and resets the close's optional deadline.
        """
        if self._activity_close_timer is not None:
            self._activity_close_timer.stop()
        self._activity_close_deadline = None

    def _log_activity_close_timeout(self) -> None:
        """Record an optional Activity flush that did not finish in time.

        Returns:
            None: Emits the existing bounded shutdown warning once.
        """
        if self._activity_close_reported:
            return
        self._activity_close_reported = True
        logging.warning('Recent Activity history did not finish flushing before exit.')

    def shutdown(self) -> None:
        """Withdraw view ownership before the Qt event loop returns.

        Returns:
            None: Stops scheduled GUI callbacks and retires read-only sessions.
        """
        if self._shutdown_done:
            return
        self._shutdown_done = True
        if self._profile_recovery is not None:
            self._profile_recovery.close()
            self._profile_recovery = None
        self._cancel_waiting_close()
        self._deferred_close_timer.timeout.disconnect(self._continue_waiting_close)
        self._cancel_activity_close_wait()
        timer = self._activity_close_timer
        if timer is not None:
            timer.timeout.disconnect(self._poll_activity_close)
        self._layout_timer.stop()
        self._layout_close_timer.stop()
        self._layout_writer.seal()
        self._activity_timer.stop()
        self.photos.shutdown()
        self._support_lane.close()
        self._capture_presentation_lane.close()
        if self._overlay_restore_lane is not None:
            self._overlay_restore_lane.close()
        self._overlay_dispatch_lane.close()
        if self._overlay_guide is not None:
            self._overlay_guide.shutdown()
        if self._overlay_designer is not None:
            self._overlay_designer.shutdown()
        self._overlay.close()
        self._flight_telemetry.close(0.0)
        self.operator.close()
        if self.capture is not None:
            self.capture.close_view()
        if self._game_presence is not None:
            self._game_presence.stop()
        if self._saved_reports_dialog is not None:
            self._saved_reports_dialog.hide()
        self.flight_reports.close_view()
        if self.import_flow is not None:
            self.import_flow.close_view()
        self.ai.close_view()
        self.settings.close_view()
        self.updater.shutdown()
        if self._activity_writer is not None and not self._activity_close_ready:
            flushed = self._activity_writer.poll_flush()
            closed = self._activity_writer.poll_close()
            self._activity_close_ready = closed is not None
            if flushed is not True or closed is False:
                self._log_activity_close_timeout()
        if self._tray is not None:
            self._tray.hide()


def _recover_startup_work(
    recovery: QtProfileRecovery,
) -> RecoveredQtStartupWork | None:
    """Observe an exact startup recheck while Qt remains able to process events.

    Args:
        recovery (QtProfileRecovery): The same owner that can continue with an
            open window if its current inspection does not finish in time.
    Returns:
        RecoveredQtStartupWork | None: Verified commands within the startup
            budget, or None to open the existing restricted workspace.
    """
    loop = QEventLoop()
    timer = QTimer(loop)
    timer.setInterval(QT_PROFILE_RECHECK_MS)
    deadline = QTimer(loop)
    deadline.setSingleShot(True)
    recovered: RecoveredQtStartupWork | None = None

    def poll() -> None:
        """Observe an exact decision before the first-frame budget yields.

        Returns:
            None: Delivers a current result or leaves the same read to the shell.
        """
        nonlocal recovered
        if deadline.isActive():
            recovered = recovery.poll()
            if recovered is not None or not recovery.pending():
                loop.quit()

    timer.timeout.connect(poll)
    deadline.timeout.connect(loop.quit)
    # Convert the shared Finish retry interval in seconds to Qt milliseconds.
    deadline.start(int(FINISH_INSPECTION_RETRY_SECONDS * 1000))
    timer.start()
    try:
        loop.exec()
    finally:
        timer.stop()
        deadline.stop()
        timer.timeout.disconnect(poll)
        deadline.timeout.disconnect(loop.quit)
    return recovered


@_qt_log_capture()
def run_qt(
    *, profile: Path, version: str, gallery_address: str, history_limit: int,
    close_to_tray: bool, start_minimized: bool,
    activation_requested: Callable[[], bool], ready: Callable[[], None],
    ai_factory: AiWorkerFactory | None = None, redact_ai: Callable[[str], str] | None = None,
    import_actions: ImportActions | None = None,
    recoverable_imports: tuple[str, ...] = (),
    running_imports: tuple[str, ...] = (),
    capture: CaptureCommands | None = None, recoverable_capture: bool = False,
    runtime_settings: RuntimeSettings | None = None, connections: ConnectionActions | None = None,
    resume_capture: bool = False,
    reset_watcher: bool = False,
    dependencies: DependencyActions | None = None,
    import_state_unverified: bool = False,
    retry_startup_work: QtStartupWorkProbe | None = None,
    flight_telemetry: FlightTelemetry | None = None,
) -> bool:
    """Start a single Qt event loop and confirm the first retained scene frame.

    Args:
        profile (Path): Already admitted WinApp profile.
        version (str): Application version for shell and update discovery.
        gallery_address (str): Non-secret current address suggested for Photos.
        history_limit (int): Shared bound for Activity rows.
        close_to_tray (bool): Existing profile close-to-tray setting.
        start_minimized (bool): Hide after readiness when a tray is available.
        activation_requested (Callable[[], bool]): Consume native single-owner activation.
        ready (Callable[[], None]): Publish this child's exact startup response.
        ai_factory (AiWorkerFactory | None): Optional saved-config AI factory
            admitted by the existing Windows profile owner.
        redact_ai (Callable[[str], str] | None): Existing redactor for AI status.
        import_actions (ImportActions | None): Explicit native import commands
            when the saved mode and profile support them.
        recoverable_imports (tuple[str, ...]): Newest-first legacy recovery
            rows verified against the saved profile before application startup.
        running_imports (tuple[str, ...]): Exact unpaused and deliberately
            armed Import jobs safe for one unattended startup recovery.
        capture (CaptureCommands | None): Shared Watcher owner for the saved mode.
        recoverable_capture (bool): An exact pending capture is available.
        runtime_settings (RuntimeSettings | None): Current application config owner.
        connections (ConnectionActions | None): Explicit upload mode selection.
        resume_capture (bool): Resume an admitted ordinary or installer checkpoint.
        reset_watcher (bool): Continue a previously confirmed durable factory reset.
        dependencies (DependencyActions | None): Shared runtime diagnostics and repair commands.
        import_state_unverified (bool): Import verification withheld the upload
            commands on the current profile.
        retry_startup_work (QtStartupWorkProbe | None): Optional exact profile
            recheck that remains eligible after an unavailable first frame.
        flight_telemetry (FlightTelemetry | None): Profile acquisition owner shared
            with Watcher regardless of upload or retained-work admission.
    Returns:
        bool: True if a Settings or menu action requested an ordinary relaunch.
    Raises:
        RuntimeError: Qt exited before a validated scene frame or failed its event loop.
    """
    configure_language(load_ui_language(profile))
    app = QApplication([])
    app.setApplicationName("PHP Gallery uploader")
    app.setApplicationVersion(version)
    apply_qt_theme(app)
    capture_queue_unavailable = False
    recovery = None
    recovered = None
    if retry_startup_work is not None:
        recovery = QtProfileRecovery(retry_startup_work)
        recovered = _recover_startup_work(recovery)
        if recovered is None:
            capture_queue_unavailable = not import_state_unverified
        elif recovered.recovery_kind == 'import_review':
            capture = None
            import_actions = recovered.import_actions
            recoverable_capture = False
            recoverable_imports = recovered.work.recoverable_imports
            running_imports = recovered.work.running_imports
            import_state_unverified = False
            logging.info('Qt verified saved Import rows during startup.')
        else:
            capture = recovered.capture
            import_actions = recovered.import_actions
            runtime_settings = recovered.runtime_settings
            recoverable_capture = recovered.work.recoverable_capture
            recoverable_imports = recovered.work.recoverable_imports
            running_imports = recovered.work.running_imports
            logging.info('Qt verified the saved Watcher journal during startup.')
    window = QtWindow(
        profile, version, gallery_address, history_limit, close_to_tray,
        ai_factory=ai_factory, redact_ai=redact_ai, import_actions=import_actions,
        capture=capture, recoverable_capture=recoverable_capture,
        runtime_settings=runtime_settings, connections=connections,
        dependencies=dependencies, import_state_unverified=import_state_unverified,
        capture_queue_unavailable=capture_queue_unavailable,
        flight_telemetry=flight_telemetry,
    )
    if recovery is not None:
        window.continue_profile_recovery(
            recovery, import_review=import_state_unverified,
        )
    window.photos.prepare_graphics_readiness()
    startup_opacity = window.windowOpacity()
    window.setWindowOpacity(0.0)
    app.aboutToQuit.connect(window.shutdown)
    quick_window = window.photos.quick.quickWindow()
    live = False

    def present() -> None:
        """Confirm readiness after native scene rendering and the main loop start.

        Returns:
            None: Acknowledges the startup once and applies requested tray state.
        """
        nonlocal live
        if live:
            return
        quick_window.afterRendering.disconnect(first_frame.publish)
        window.photos.finish_graphics_readiness()
        window.setWindowOpacity(startup_opacity)
        logging.info(
            "Desktop backend ready: pyside6; pid=%d", os.getpid(),
        )
        try:
            ready()
        except OSError:
            app.exit(1)
            return
        live = True
        logging.info("Qt ready: version=%s platform=%s graphics=%s", qVersion(), app.platformName(), window.graphics_api())
        if reset_watcher and window.capture is not None:
            window.show_page("watcher")
            window.capture.resume_reset()
        elif recoverable_capture and window.capture is not None:
            window.show_page("watcher")
            if resume_capture:
                window.capture.resume_checkpoint()
            else:
                window.capture.resume_pending_finish(
                    recovered.work.retry_finish if recovered is not None else None,
                )
        elif (len(running_imports) == 1 and window.import_flow is not None
              and callable(getattr(import_actions, 'recover', None))):
            window.import_flow.recover_running(running_imports[0])
        elif recoverable_imports and window.import_flow is not None:
            window.tabs.setCurrentWidget(window.operator.imports)
            if (recovered is None or recovered.recovery_kind != 'import_review'
                    or len(recoverable_imports) == 1):
                window.operator.review_startup_import(recoverable_imports[0])
                window.import_flow.status.setText(gettext('Recover unfinished import'))
        if start_minimized:
            window.hide_to_tray()
        window.photos.resume_saved_browse()

    def activate() -> None:
        """Consume an activation request without creating a new profile owner.

        Returns:
            None: Observes only local activation and existing link lifetime.
        """
        try:
            if activation_requested():
                window.restore_window()
        except OSError:
            logging.warning("Qt instance activation could not be observed.")
        window.photos.check_link()
        window._capture_presentation_lane.observe()
        if live:
            window.observe_profile_recovery()

    def scene_error(_error: QQuickWindow.SceneGraphError, _message: str) -> None:
        """Exit correctly if rendering fails before or after startup.

        Args:
            _error (QQuickWindow.SceneGraphError): Qt's sanitized error category.
            _message (str): Qt diagnostic text, kept outside user/profile logs.
        Returns:
            None: Refuses readiness or closes after any admitted worker finishes.
        """
        if live:
            window.exit_window()
        else:
            app.exit(1)

    first_frame = FirstFrame(present, window)
    quick_window.afterRendering.connect(first_frame.publish, Qt.ConnectionType.QueuedConnection)
    window.photos.quick.sceneGraphError.connect(scene_error)
    poll = QTimer(window)
    poll.setInterval(ACTIVATION_POLL_MS)
    poll.timeout.connect(activate)
    poll.start()
    window.show()
    result = app.exec()
    if result != 0 or not live:
        raise RuntimeError("Qt did not complete a ready application loop.")
    return window.restart_requested


class FirstFrame(QObject):
    """Deliver the first Qt Quick frame callback on the owning GUI thread."""

    def __init__(self, receive: Callable[[], None], owner: QWidget) -> None:
        """Bind the native scene event to the application's startup callback.

        Args:
            receive (Callable[[], None]): Ready callback running on the GUI thread.
            owner (QWidget): Visible shell owning this queued receiver.
        Returns:
            None: QObject lifetime follows the top-level window.
        """
        super().__init__(owner)
        self.receive = receive

    @Slot()
    def publish(self) -> None:
        """Acknowledge a rendered scene without modifying it on the render thread.

        Returns:
            None: The main event loop admits startup exactly once.
        """
        self.receive()
