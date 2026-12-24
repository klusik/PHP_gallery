# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_capture.py
# Module Type: Qt Watcher and Flight presentation
# Purpose: Present native capture controls and explicit FIFO recovery.
# Responsibilities: Display immutable state, serialize operator commands and
#   carry the exact reviewed queue generation back to the capture owner.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Present Watcher and Flight without owning credentials or transfer state."""

from dataclasses import dataclass, replace
from math import ceil
from pathlib import Path
from queue import Empty
import re
from threading import Event
import time
from typing import Callable, Literal

from PySide6.QtCore import QEvent, QPoint, QObject, QSignalBlocker, Qt, QTimer, Signal
from PySide6.QtGui import QImage, QKeySequence, QPixmap, QShortcut
from PySide6.QtWidgets import (
    QApplication, QCheckBox, QDialog, QFileDialog, QFrame, QGridLayout, QHBoxLayout,
    QInputDialog, QLabel, QMainWindow,
    QLineEdit, QMessageBox, QProgressBar, QScrollArea, QTableWidget, QTableWidgetItem, QToolTip,
    QSizePolicy, QVBoxLayout, QWidget,
)

from .watcher.capture_session import (
    CaptureCommands, CaptureDecision, CaptureReview, CaptureStatus,
    RetainedQueueSummary, StartupFinishAttempt, StartupFinishCandidate,
    StartupFinishIntent,
    WatchFolderInspection,
)
from .watcher.utc_preference import UTC_PREFERENCE_RETRY_MESSAGE, UtcPreference
from .watcher.update_policy import (
    FINISH_INSPECTION_RETRY_SECONDS,
    FINISH_INSPECTION_WINDOW_SECONDS,
)
from .diagnostics import format_watch_recovery_diagnostic
from .simconnect_flight import (
    METRES_PER_FOOT, METRES_PER_SECOND_PER_FPM, METRES_PER_SECOND_PER_KNOT,
)
from .flight_jobs import FlightPreferences, REPORT_LANGUAGES
from .flight_report_translations import recovery_text, tr
from .flight_simbrief import identity_query
from .flight_workflow import FinalizationWorker
from .game_presence import GamePresence
from .localization import current_language, gettext
from .qt_photo_source import decode_photo
from .qt_read_lane import QtReadLane
from .qt_theme import ActionButton, RaisedSurface, ToggleSwitch
from .simconnect_time import utc_status_caption
from .state_store import is_transient_local_read_error
from .ui_layout import (
    OVERLAY_ACTION_COLUMNS, OVERLAY_HEIGHT_PX, OVERLAY_MARGIN_PX, OVERLAY_WIDTH_PX,
    WORKSPACE_ACTION_HEIGHT, WORKSPACE_CARD_INSETS, WORKSPACE_COMPACT_ACTION_HEIGHT,
)
from .watcher.recovery import (
    RECOVERY_DIGEST_PREFIX_CHARS,
    WatchRecoveryCoordinator,
    sanitize_recovery_label,
)
from .watcher.health import WatchHealthSnapshot
from .translation_catalog.watcher_translation_catalog import (
    format_watch_health_detail,
)


# Purpose: Poll the bounded command mailbox and scalar flight instruments.
# Type: int. Units: milliseconds. Scope: visible or tray-resident capture.
# Consumers: QtCapture. Rationale: 200 ms keeps status responsive without
#   polling the worker more often than needed.
CAPTURE_UI_POLL_MS = 200
# Purpose: Wait briefly before one retry of a known transient local preference read.
# Type: float. Units: seconds. Scope: one initial Qt Flight preference read.
# Consumers: QtCapture._load_preferences. Rationale: A short sharing or
#   interruption window can clear without turning startup into repeated polling.
CAPTURE_PREFERENCES_RETRY_DELAY_SECONDS = 0.1
# Purpose: Match the narrow gutter around the reference Watcher cards.
# Type: tuple[int, int, int, int]. Units: logical pixels per side.
# Scope: the two Watcher workspace cards. Consumers: QtCapture.__init__.
# Rationale: Six horizontal and four vertical pixels keep card content aligned.
CAPTURE_WORKSPACE_INSETS = (6, 4, 6, 4)
# Purpose: Keep Watcher cards practical on ultrawide desktops.
# Type: int. Units: logical pixels. Scope: Qt Watcher page content.
# Consumers: QtCapture's current, queue, flight and maintenance cards.
# Rationale: 880 px keeps related actions close while leaving room for the
#   localized labels at the supported 840 px main-window minimum.
CAPTURE_WORKSPACE_MAX_WIDTH_PX = 880
# Purpose: Return to paint and input events between worker mailbox batches.
# Type: int. Units: events. Scope: one UI polling cycle.
# Consumers: QtCapture._poll. Rationale: 64 matches the existing desktop budget.
CAPTURE_UI_EVENT_BATCH = 64
# Purpose: Keep a successful progress result visible long enough to acknowledge.
# Type: int. Units: seconds. Scope: one visible completed finalizer.
# Consumers: QtCapture._refresh_progress_autoclose.
# Rationale: Three seconds leaves enough time to acknowledge completed work.
SUCCESS_AUTOCLOSE_SECONDS = 3
# Purpose: Keep the startup bar indeterminate until Watcher reports its first scan.
# Type: tuple[int, int]. Units: Qt progress values. Scope: Watcher startup only.
# Consumers: QtCapture. Rationale: Qt's 0..0 range paints a native busy indicator.
WATCHER_START_PROGRESS_RANGE = (0, 0)
# Purpose: Give Qt wrap opportunities inside unbroken recovery metadata.
# Type: int. Units: characters. Scope: rendered recovery labels only.
# Consumers: QtCapture._show_review. Rationale: Sixteen characters keep hashes
# recognizable while preventing them from setting a wider scroll-area minimum.
RECOVERY_LABEL_BREAK_CHARS = 16
ReviewResult = tuple[CaptureReview, QImage | None]
ReviewReadResult = str | ReviewResult
RemoteReviewResult = tuple[QImage | None, str]


def _is_transient_preference_read(error: BaseException) -> bool:
    """Find a recognized transient OS read error wrapped by JSON validation.

    Args:
        error (BaseException): Read failure returned by FlightPreferences.load.

    Returns:
        bool: True only when an explicit cause is a shared transient local-read
            error; malformed data and permanent access denials remain terminal.
    """
    cause: BaseException | None = error
    while cause is not None:
        if isinstance(cause, OSError) and is_transient_local_read_error(cause):
            return True
        cause = cause.__cause__
    return False


def wrap_recovery_display_text(value: str) -> str:
    """Add invisible break opportunities inside long rendered tokens.

    Args:
        value (str): Sanitized recovery text prepared for native display.

    Returns:
        str: Same visible text with wrap opportunities in long tokens.
    """
    return re.sub(
        rf"(\S{{{RECOVERY_LABEL_BREAK_CHARS}}})(?=\S)",
        r"\1" + "\u200b",
        value,
    )


def capture_progress_indeterminate(state: CaptureStatus, busy: bool) -> bool:
    """Show the unknown-duration bar while an operation still owns the session.

    Args:
        state (CaptureStatus): Current immutable Watcher/Flight snapshot.
        busy (bool): Qt command lane currently owns an admitted operation.
    Returns:
        bool: True for a live owner or admitted command, false after terminal exit.
    """
    return bool(
        busy or state.alive or state.capturing or state.recording or state.finishing
        or state.revocation_cleanup_pending or state.abandon_cleanup_pending
    )


def capture_blocks_import_admission(
    state: CaptureStatus, command_busy: bool,
) -> bool:
    """Gate Import while a photo writer or capture mutation owns the profile.

    Args:
        state (CaptureStatus): Current immutable Watcher and cleanup projection.
        command_busy (bool): Whether QtCapture has an admitted mutation in flight.
    Returns:
        bool: True while a Watcher worker, finalizer or credential cleanup can
            conflict with Import; a recorder or UTC reader alone does not block.
    """
    return bool(
        command_busy or state.watcher_worker_active or state.finishing
        or state.revocation_cleanup_pending or state.abandon_cleanup_pending
        or state.context_cleanup_failed
    )


def capture_progress_timing(state: CaptureStatus, now: float) -> str:
    """Format elapsed and measured ETA values from the finalizer snapshot.

    Args:
        state (CaptureStatus): Current immutable progress projection.
        now (float): Current monotonic time for a nonterminal operation.
    Returns:
        str: Localized elapsed/phase timing, or empty without a real operation.
    """
    if state.progress_started <= 0 or state.progress_phase_started <= 0:
        return ''
    terminal = state.phase in {'completed', 'error', 'cancelled'}
    observed_at = state.progress_phase_started if terminal else now
    elapsed = max(0, int(observed_at - state.progress_started))
    phase_elapsed = max(0, int(observed_at - state.progress_phase_started))
    timing = (
        f"{tr(current_language(), 'elapsed')}: {elapsed}s  ·  "
        f"{tr(current_language(), 'phase_elapsed')}: {phase_elapsed}s"
    )
    if state.eta_seconds is None and not terminal:
        timing += '  ·  ' + tr(current_language(), 'estimating')
    elif state.eta_seconds is not None and not terminal:
        timing += (
            '  ·  ' + tr(current_language(), 'transfer_remaining') + ': '
            + str(int(max(0.0, state.eta_seconds))) + 's'
        )
    return timing


@dataclass(frozen=True)
class DispatchResult:
    """Carry an accepted SimBrief route and its saved-flight context."""

    caption: str
    saved: bool = False


@dataclass(frozen=True)
class PreferenceMutationResult:
    """Carry exact post-mutation preferences across the command lane."""

    preferences: FlightPreferences | None
    command_failure: str = ''


CaptureResult = (
    str | bool | ReviewResult | DispatchResult
    | StartupFinishAttempt | PreferenceMutationResult
)


def capture_presence_demanded(
    capture_visible: bool, window_visible: bool, minimized: bool,
    interactive: bool,
) -> bool:
    """Admit observer polling only for a visible active Watcher surface.

    Args:
        capture_visible (bool): Whether the Watcher page is the visible tab.
        window_visible (bool): Whether its owning desktop window is shown.
        minimized (bool): Whether the owner is minimized to the taskbar or tray.
        interactive (bool): Whether the owner or a child dialog is active.
    Returns:
        bool: True only while the Qt Watcher is visible and interactive.
    """
    return capture_visible and window_visible and not minimized and interactive


def capture_start_action_visible(state: CaptureStatus) -> bool:
    """Show Start only when no live Watcher owner or verified resume is present.

    Args:
        state (CaptureStatus): Current immutable Watcher lifecycle projection.
    Returns:
        bool: True when a new Watcher session can be the visible primary action.
    """
    return not state.alive and not state.watcher_starting and not state.resume_available


def capture_idle_connection_action(
    state: CaptureStatus, command_busy: bool, retained_pending: bool,
    protected: bool, linked_selected: bool,
) -> Literal['begin', 'reconnect'] | None:
    """Select the idle connection action from existing owner state only.

    Args:
        state (CaptureStatus): Current immutable capture and cleanup projection.
        command_busy (bool): Whether QtCapture has an admitted command in flight.
        retained_pending (bool): Whether local recovery requires operator review.
        protected (bool): Whether another writer or profile operation owns admission.
        linked_selected (bool): Whether the explicit linked upload mode is selected.
    Returns:
        Literal['begin', 'reconnect'] | None: Setup action for an idle owner, or
            None while work/recovery or another exclusive owner remains active.
    """
    unavailable = bool(
        command_busy or retained_pending or protected or state.alive
        or state.capturing or state.recording or state.finishing
        or state.phase in {'error', 'cancelled'} or state.more_retained
        or state.resume_available or state.error or state.context_cleanup_failed
        or state.revocation_cleanup_pending or state.abandon_cleanup_pending
    )
    if unavailable:
        return None
    return 'reconnect' if linked_selected else 'begin'


def capture_context_text(key: str, flight_detected: bool, language: str) -> str:
    """Match flight captions while keeping non-flight wording neutral.

    Args:
        key (str): Flight recording, settings or progress label identity.
        flight_detected (bool): Cached context, never a native probe.
        language (str): Existing UI language code.
    Returns:
        str: Localized flight label or its capture-neutral counterpart.
    """
    if not flight_detected:
        key = {
            'begin_flight': 'begin_game',
            'record_flight': 'record_session',
            'flight_progress': 'session_progress',
            'flight_settings': 'session_settings',
        }.get(key, key)
    return tr(language, key)


class QtCapture(QWidget):
    """Render the real worker commands and their accepted-work barriers."""

    activity = Signal(str, str)
    busy_changed = Signal(bool)
    import_admission_changed = Signal(bool)
    watcher_activity_changed = Signal(bool)
    finished = Signal()
    restart_ready = Signal(bool)
    reset_finished = Signal()
    credentials_changed = Signal()
    queue_waiting = Signal(bool)
    header_changed = Signal(str, str, str, bool)
    progress_requested = Signal()
    reports_requested = Signal()
    saved_dispatch_attached = Signal()
    simbrief_context_changed = Signal(bool)
    overlay_requested = Signal()
    simbrief_route_changed = Signal(str)
    capture_target_changed = Signal(object)
    dispatch_status_changed = Signal(str)
    capture_actions_changed = Signal()
    folder_settings_requested = Signal()
    choose_folder_requested = Signal()
    connection_settings_requested = Signal()
    begin_connection_requested = Signal()
    reconnect_gallery_requested = Signal()
    start_requested = Signal()
    reset_requested = Signal()

    def __init__(
        self, commands: CaptureCommands, root: Path, protected: Callable[[], bool],
        sanitize: Callable[[str], str], selected_flight: Callable[[], Path | None],
        pending: bool = False, presence: GamePresence | None = None,
        start_blocked: Callable[[], bool] | None = None,
        start_block_reason: Callable[[], str | None] | None = None,
        command_block_reason: Callable[[], str | None] | None = None,
        *, preferences: FlightPreferences | None = None,
    ) -> None:
        """Create Watcher and Flight controls sharing one serial command lane.

        Args:
            commands (CaptureCommands): Existing profile-bound worker owner.
            root (Path): Flight workspace for saved display preferences.
            protected (Callable[[], bool]): Other active local writers.
            sanitize (Callable[[str], str]): Redacts profile credentials in status.
            selected_flight (Callable[[], Path | None]): Current saved Flight row.
            pending (bool): An unfinished exact Watcher plan was verified at launch.
            presence (GamePresence | None): Existing Windows observer, demanded only
                while the Watcher surface is visible and interactive.
            start_blocked (Callable[[], bool] | None): Exact Import and updater
                admission fence for starting Photos capture.
            start_block_reason (Callable[[], str | None] | None): Current
                localized owner of a closed Start admission fence.
            command_block_reason (Callable[[], str | None] | None): Current
                localized owner of a closed mutation admission fence.
            preferences (FlightPreferences | None): Previously read settings
                for late recovery attachment, or None for normal startup loading.
        Returns:
            None: Starts state observation without resuming or transmitting work.
        """
        super().__init__()
        self.commands = commands
        self.root = root
        self.protected = protected
        self.start_blocked = start_blocked or protected
        self.start_block_reason = start_block_reason
        self.command_block_reason = command_block_reason
        self.sanitize = sanitize
        self.selected_flight = selected_flight
        self._presence = presence
        self._photos_context_visible = False
        self._flight_context: bool | None = None
        self.language = current_language()
        self._busy = False
        self._queued_start = False
        self._queued_reset = False
        self._watch_start_requested = False
        self._watch_start_generation = 0
        self._watch_start_cancel_requested = False
        self._dispatch_feedback = False
        self._was_alive = False
        self._reported_busy = False
        self._reported_import_admission: bool | None = None
        self._reported_watcher_activity = False
        self._queue_backpressure = False
        self._queue_review_state = ''
        self._queue_head_reason = ''
        self._queue_dispatch_active = False
        self._watcher_health: WatchHealthSnapshot | None = None
        self._latest_queue_event_applied: dict[str, object] | None = None
        self._reported_queue_waiting = False
        self._pending = pending
        self._startup_finish_intent: StartupFinishIntent | None = None
        self._startup_retry_deadline: float | None = None
        self._startup_retry_at: float | None = None
        self._startup_resume_binding: str | None = None
        self._startup_resume_candidate: StartupFinishCandidate | None = None
        self._linked_upload_selected = False
        self._linked_upload_selection_known = False
        self._legacy_revocation: FinalizationWorker | None = None
        self._awaiting_revocation_cleanup = False
        self._review_after_queue = False
        self._queue_available = False
        self._reset_requested = False
        self._checkpoint_relaunch: bool | None = None
        self._header_count = "–"
        self._header_scan = "–:–"
        self._ignored_startup = "-"
        self._utc_sync_enabled = bool(commands.snapshot().utc_enabled)
        self._header_state: tuple[str, str, str, bool] | None = None
        self._capture_target: tuple[str, int, int] | None = None
        self._reported_dispatch_route: str | None = None
        self._rendered_controls: tuple[object, ...] | None = None
        self._import_action_state: tuple[object, ...] | None = None
        self._review_dialog: QDialog | None = None
        self._review_remote_view: tuple[QLabel, QLabel] | None = None
        self._progress_dialog: RaisedSurface | None = None
        self._progress_container: QWidget | None = None
        self._progress_previous_focus: QWidget | None = None
        self._progress_hide_button: ActionButton | None = None
        self._progress_content_layout: QVBoxLayout | None = None
        self._progress_actions_layout: QGridLayout | None = None
        self._progress_action_buttons: tuple[ActionButton, ...] = ()
        self._visible_progress_actions: tuple[ActionButton, ...] = ()
        self._retained_summary: RetainedQueueSummary | None = None
        self._retained_summary_requested = False
        self._retained_summary_failure = False
        self._progress_retained_layout: bool | None = None
        self._progress_autoclose_identity: tuple[int, float] | None = None
        self._progress_autoclose_deadline: float | None = None
        self._progress_autoclose_cancelled = False
        self._progress_autoclose_caption = ''
        self._preferences_verified = preferences is not None
        self._preferences = preferences if preferences is not None else FlightPreferences()
        self._preferences_lane = QtReadLane[FlightPreferences](
            self._accept_loaded_preferences,
            self._finish_preferences_load,
            self,
        )
        self._lane = QtReadLane[CaptureResult](self._receive, self._finished, self)
        self._folder_inspection_lane = QtReadLane[WatchFolderInspection](
            self._show_folder_inspection, self._folder_inspection_finished, self,
        )
        self._retained_summary_lane = QtReadLane[RetainedQueueSummary](
            self._show_retained_summary, self._retained_summary_finished, self,
        )
        self._review_preview_lane = QtReadLane[RemoteReviewResult](
            self._show_review_remote, self._finish_review_preview, self,
        )
        self._review_read_lane = QtReadLane[ReviewReadResult](
            self._show_review_result, self._finish_review_read, self,
        )
        layout = QVBoxLayout(self)
        layout.setContentsMargins(*CAPTURE_WORKSPACE_INSETS)
        workspace_column = QWidget(self)
        workspace_column.setObjectName('watcherWorkspaceColumn')
        workspace_column.setMaximumWidth(CAPTURE_WORKSPACE_MAX_WIDTH_PX)
        workspace_layout = QVBoxLayout(workspace_column)
        workspace_layout.setContentsMargins(0, 0, 0, 0)
        layout.addWidget(workspace_column, alignment=Qt.AlignmentFlag.AlignLeft)
        current_card = QFrame()
        current_card.setObjectName('watcherCurrentCard')
        current_card.setProperty('workspaceCard', True)
        current_layout = QVBoxLayout(current_card)
        current_layout.setContentsMargins(*WORKSPACE_CARD_INSETS)
        self.watcher_state = QLabel(gettext('Watcher stopped'))
        self.watcher_state.setObjectName('heading')
        self.watcher_state.setTextFormat(Qt.TextFormat.PlainText)
        current_layout.addWidget(self.watcher_state)
        self.watcher_start_progress = QProgressBar()
        self.watcher_start_progress.setObjectName('watcherStartProgress')
        self.watcher_start_progress.setAccessibleName(gettext('Starting Watcher…'))
        self.watcher_start_progress.setProperty('captureProgress', True)
        self.watcher_start_progress.setRange(*WATCHER_START_PROGRESS_RANGE)
        self.watcher_start_progress.setTextVisible(False)
        self.watcher_start_progress.hide()
        current_layout.addWidget(self.watcher_start_progress)
        self.status = QLabel()
        self.status.setObjectName('status')
        self.head = QLabel()
        for label in (self.status, self.head):
            label.setTextFormat(Qt.TextFormat.PlainText)
            label.setWordWrap(True)
            label.hide()
        current_layout.addWidget(self.status)
        self.target_display = QLabel(gettext('Upload gallery: not set'))
        self.target_display.setObjectName('heading')
        self.target_display.setTextFormat(Qt.TextFormat.PlainText)
        self.target_display.setWordWrap(True)
        current_layout.addWidget(self.target_display)
        folder_title = QLabel(gettext('WATCH FOLDER'))
        folder_title.setProperty('eyebrow', True)
        current_layout.addWidget(folder_title)
        self.folder_display = QLabel(gettext('No watched folder selected.'))
        self.folder_display.setTextFormat(Qt.TextFormat.PlainText)
        self.folder_display.setWordWrap(True)
        current_layout.addWidget(self.folder_display)
        folder_actions = QHBoxLayout()
        self.choose_folder_button = ActionButton(
            gettext('Choose folder…'), self.choose_folder_requested.emit,
        )
        folder_actions.addWidget(self.choose_folder_button)
        self.inspect_folder_button = ActionButton(
            recovery_text(self.language, 'watch_inspection_title'),
            self.inspect_watch_folder,
        )
        self.inspect_folder_button.setObjectName('watchFolderInspectionButton')
        folder_actions.addWidget(self.inspect_folder_button)
        folder_actions.addStretch()
        current_layout.addLayout(folder_actions)
        self.folder_inspection_status = QLabel()
        self.folder_inspection_status.setObjectName('watchFolderInspectionStatus')
        self.folder_inspection_status.setWordWrap(True)
        self.folder_inspection_status.setTextFormat(Qt.TextFormat.PlainText)
        self.folder_inspection_status.hide()
        current_layout.addWidget(self.folder_inspection_status)
        self.review_button = ActionButton(
            tr(self.language, 'review_pending_uploads'), self.review,
        )
        self.review_button.hide()
        self.finish_button = ActionButton(
            tr(self.language, 'finish_flight'), self.finish, icon='check',
        )
        self.abandon_button = ActionButton(
            tr(self.language, 'abandon'), self.abandon_capture, icon='close',
        )
        self.abandon_button.setObjectName('watcherAbandonFlight')
        self.connection_action_button = ActionButton(
            '', self._perform_idle_connection_action,
        )
        self.connection_action_button.setObjectName('watcherConnectionAction')
        self.connection_action_button.hide()
        current_layout.addWidget(
            self.connection_action_button, alignment=Qt.AlignmentFlag.AlignLeft,
        )
        actions = QHBoxLayout()
        self.start_button = ActionButton(
            gettext('Start Watcher'), self.start, primary=True, icon='play',
        )
        self.cancel_start_button = ActionButton(
            gettext('Cancel Watcher preparation'), self.cancel_start,
            icon='close',
        )
        self.cancel_start_button.setAccessibleName(
            gettext('Cancel Watcher preparation'),
        )
        self.cancel_start_button.hide()
        self.resume_button = ActionButton(
            gettext('Continue'), self.resume_checkpoint, primary=True, icon='play',
        )
        self.resume_button.setAccessibleName(gettext('Resume Watcher'))
        self.resume_button.setToolTip(gettext('Resume Watcher'))
        actions.addWidget(self.start_button)
        actions.addWidget(self.cancel_start_button)
        actions.addWidget(self.resume_button)
        actions.addStretch()
        current_layout.addLayout(actions)
        workspace_layout.addWidget(current_card)

        queue_card = QFrame()
        queue_card.setObjectName('watcherQueueCard')
        queue_card.setProperty('workspaceCard', True)
        queue_layout = QVBoxLayout(queue_card)
        queue_layout.setContentsMargins(*WORKSPACE_CARD_INSETS)
        queue_title = QLabel(gettext('Upload queue'))
        queue_title.setProperty('eyebrow', True)
        queue_layout.addWidget(queue_title)
        self.queue_count = QLabel()
        self.queue_count.setObjectName('status')
        self.queue_count.setTextFormat(Qt.TextFormat.PlainText)
        self.queue_count.setWordWrap(True)
        queue_layout.addWidget(self.queue_count)
        self.queue_reason = QLabel()
        self.queue_reason.setObjectName('watchQueueReason')
        self.queue_reason.setTextFormat(Qt.TextFormat.PlainText)
        self.queue_reason.setWordWrap(True)
        self.queue_reason.hide()
        queue_layout.addWidget(self.queue_reason)
        queue_layout.addWidget(self.head)
        self.delete_warning = QLabel(gettext('Uploaded photos will be deleted from this PC.'))
        self.delete_warning.setObjectName('status')
        self.delete_warning.setWordWrap(True)
        self.delete_warning.hide()
        queue_layout.addWidget(self.delete_warning)
        self.watch_details = QLabel(
            gettext('Ignored at startup: -') + '   ' + gettext('Last scan: -'),
        )
        self.watch_details.setTextFormat(Qt.TextFormat.PlainText)
        self.watch_details.setObjectName('status')
        self.watch_details.setWordWrap(True)
        self._watch_details_base = self.watch_details.text()
        queue_layout.addWidget(self.watch_details)
        queue_actions = QHBoxLayout()
        queue_actions.addWidget(self.review_button)
        self.refresh_button = ActionButton(
            gettext('Refresh upload queue'), self.refresh,
            icon='refresh',
        )
        queue_actions.addWidget(self.refresh_button)
        self.interrupt_button = ActionButton(
            gettext('Interrupt and keep queue'), self.interrupt, icon='stop',
        )
        queue_actions.addWidget(self.interrupt_button)
        queue_actions.addStretch()
        queue_layout.addLayout(queue_actions)
        recovery = QVBoxLayout()
        self.close_button = ActionButton(
            recovery_text(self.language, 'watch_recovery_close'), self.close_retained,
        )
        self.retry_access_button = ActionButton(gettext('Retry'), self.retry_context_cleanup)
        self.retry_access_button.setAccessibleName(gettext('Watcher access could not be closed. Retry.'))
        recovery.addWidget(self.close_button, alignment=Qt.AlignmentFlag.AlignLeft)
        recovery.addWidget(self.retry_access_button, alignment=Qt.AlignmentFlag.AlignLeft)
        self.retry_access_button.hide()
        self.retry_revocation_button = ActionButton(
            gettext('Retry'), self.retry_legacy_revocation_cleanup, icon='refresh',
        )
        self.retry_revocation_button.setAccessibleName(gettext(
            'Server revocation confirmed; local key cleanup needs review.',
        ))
        self.retry_revocation_button.hide()
        recovery.addWidget(self.retry_revocation_button, alignment=Qt.AlignmentFlag.AlignLeft)
        self._recovery_row = QWidget()
        self._recovery_row.setLayout(recovery)
        self._recovery_row.hide()
        queue_layout.addWidget(self._recovery_row)
        workspace_layout.addWidget(queue_card)

        flight_card = QFrame()
        flight_card.setObjectName('watcherFlightCard')
        flight_card.setProperty('workspaceCard', True)
        flight_layout = QVBoxLayout(flight_card)
        flight_layout.setContentsMargins(*WORKSPACE_CARD_INSETS)
        flight_title = QLabel(gettext('Flight'))
        flight_title.setProperty('eyebrow', True)
        flight_layout.addWidget(flight_title)
        flight_actions = QHBoxLayout()
        self.record = ToggleSwitch(tr(self.language, 'record_session'))
        self.record.setObjectName('flightRecordActivity')
        self.flight_settings_button = ActionButton(
            tr(self.language, 'flight_settings'), self.show_flight_settings,
            icon='settings',
        )
        self.flight_settings_button.setObjectName('flightSettingsButton')
        flight_actions.addWidget(self.record)
        flight_actions.addWidget(self.flight_settings_button)
        flight_actions.addStretch()
        flight_layout.addLayout(flight_actions)
        self.flight_preview = QLabel(self._telemetry_caption(None))
        self.flight_preview.setTextFormat(Qt.TextFormat.PlainText)
        self.flight_preview.setObjectName('status')
        self.flight_preview.setWordWrap(True)
        self.instrument = self.flight_preview
        flight_layout.addWidget(self.flight_preview)
        flight_tools = QHBoxLayout()
        self.watcher_simbrief_button = ActionButton(
            tr(self.language, 'simbrief_load_quick'), self.load_simbrief,
            icon='cloud',
        )
        self.watcher_simbrief_button.setObjectName('watcherSimbriefLoad')
        self.watcher_simbrief_button.setProperty('workspaceAction', True)
        self.watcher_simbrief_button.setMinimumHeight(WORKSPACE_COMPACT_ACTION_HEIGHT)
        self.watcher_simbrief_button.hide()
        flight_tools.addWidget(self.watcher_simbrief_button)
        self.overlay_button = ActionButton(
            gettext("Overlay"), self.overlay_requested.emit, icon="eye",
        )
        self.overlay_button.setObjectName("watcherOverlay")
        self.overlay_button.setProperty("workspaceAction", True)
        self.overlay_button.setMinimumHeight(WORKSPACE_COMPACT_ACTION_HEIGHT)
        self.overlay_button.hide()
        flight_tools.addWidget(self.overlay_button)
        self.saved_reports_button = ActionButton(
            tr(self.language, 'saved_reports'), self.reports_requested.emit,
        )
        self.saved_reports_button.setAccessibleName(tr(self.language, 'saved_reports'))
        self.saved_reports_button.setToolTip(tr(self.language, 'saved_reports'))
        flight_tools.addWidget(self.saved_reports_button)
        self.progress_button = ActionButton(
            tr(self.language, 'flight_progress'), self.progress_requested.emit,
            icon='list',
        )
        flight_tools.addWidget(self.progress_button)
        flight_tools.addStretch()
        flight_layout.addLayout(flight_tools)
        self.utc_row = QWidget()
        utc_layout = QHBoxLayout(self.utc_row)
        utc_layout.setContentsMargins(0, 0, 0, 0)
        self.utc_toggle = ToggleSwitch(gettext('Sync UTC time'))
        self.utc_toggle.setObjectName('flightUtcSync')
        self.utc_toggle.setToolTip(gettext(
            'Keeps Flight Simulator in sync with real-world UTC while the watcher runs. '
            'Off by default. Your choice is remembered.',
        ))
        self.utc_toggle.toggled.connect(self._change_utc_sync)
        utc_layout.addWidget(self.utc_toggle)
        self.utc_status = QLabel()
        self._utc_status_active = False
        self.utc_status.setObjectName('status')
        self.utc_status.setTextFormat(Qt.TextFormat.PlainText)
        self.utc_status.setWordWrap(True)
        self.utc_status.hide()
        utc_layout.addWidget(self.utc_status, stretch=1)
        self.utc_row.hide()
        flight_layout.addWidget(self.utc_row)
        flight_finish = QHBoxLayout()
        flight_finish.addWidget(self.finish_button)
        flight_finish.addWidget(self.abandon_button)
        flight_finish.addStretch()
        flight_layout.addLayout(flight_finish)
        workspace_layout.addWidget(flight_card)

        maintenance_card = QFrame()
        maintenance_card.setObjectName('watcherMaintenanceCard')
        maintenance_card.setProperty('workspaceCard', True)
        maintenance_layout = QVBoxLayout(maintenance_card)
        maintenance_layout.setContentsMargins(*WORKSPACE_CARD_INSETS)
        maintenance_title = QLabel(gettext('More Watcher options'))
        maintenance_title.setProperty('eyebrow', True)
        maintenance_layout.addWidget(maintenance_title)
        maintenance_actions = QGridLayout()
        self.connection_settings_button = ActionButton(
            gettext('API-key connection…'), self.connection_settings_requested.emit,
            icon='settings',
        )
        self.folder_settings_button = ActionButton(
            gettext('Watcher settings'), self.folder_settings_requested.emit,
            icon='settings',
        )
        maintenance_actions.addWidget(
            self.folder_settings_button, 0, 0,
            alignment=Qt.AlignmentFlag.AlignLeft,
        )
        maintenance_actions.addWidget(
            self.connection_settings_button, 0, 1,
            alignment=Qt.AlignmentFlag.AlignLeft,
        )
        self.reset_button = ActionButton(
            gettext('Watcher factory reset…'), self.reset_watcher,
            icon='refresh',
        )
        self.watcher_help_button = ActionButton(
            gettext('Watcher behavior'), self._show_watcher_behavior_help,
            icon='help',
        )
        self.watcher_help_button.setObjectName('watcherBehaviorHelp')
        maintenance_actions.addWidget(
            self.reset_button, 1, 0, alignment=Qt.AlignmentFlag.AlignLeft,
        )
        maintenance_actions.addWidget(
            self.watcher_help_button, 1, 1,
            alignment=Qt.AlignmentFlag.AlignLeft,
        )
        maintenance_layout.addLayout(maintenance_actions)
        workspace_layout.addWidget(maintenance_card)
        for button in (
            self.connection_action_button, self.review_button, self.finish_button,
            self.start_button, self.resume_button, self.inspect_folder_button,
            self.refresh_button, self.interrupt_button, self.saved_reports_button,
            self.flight_settings_button, self.progress_button,
        ):
            button.setMinimumHeight(WORKSPACE_ACTION_HEIGHT)
            button.setProperty('workspaceAction', True)
        for button in (self.choose_folder_button, self.reset_button):
            button.setMinimumHeight(WORKSPACE_COMPACT_ACTION_HEIGHT)
        self.progress_requested.connect(self.show_progress)
        self.flight = QDialog(self, Qt.WindowType.Dialog)
        self.flight.setObjectName('qtFlightSettingsDialog')
        self.flight.setWindowTitle(self._capture_text('flight_settings'))
        self.flight.setModal(False)
        self.flight.setWindowModality(Qt.WindowModality.NonModal)
        self.flight.setProperty('shellCard', True)
        flight_layout = QVBoxLayout(self.flight)
        flight_header = QHBoxLayout()
        self.flight_heading = QLabel(self.flight.windowTitle())
        self.flight_heading.setObjectName('heading')
        flight_header.addWidget(self.flight_heading, stretch=1)
        flight_header.addWidget(ActionButton(
            tr(self.language, 'hide'), self.flight.hide,
            icon='close', icon_only=True,
        ))
        flight_layout.addLayout(flight_header)
        options = QHBoxLayout()
        self.reports = QCheckBox(gettext('Reports'))
        options.addWidget(self.reports)
        self.editions = {code: QCheckBox(code.upper()) for code in REPORT_LANGUAGES}
        for choice in self.editions.values():
            options.addWidget(choice)
        options.addStretch()
        flight_layout.addLayout(options)
        dispatch_controls = QHBoxLayout()
        self.simbrief_button = ActionButton(
            tr(self.language, 'simbrief_load'), self.toggle_dispatch, icon='cloud',
        )
        self.simbrief_identity_button = ActionButton(
            tr(self.language, 'simbrief_identity'), self.change_dispatch_identity,
            icon='settings', icon_only=True,
        )
        self.simbrief_identity_button.setObjectName('simbriefIdentityButton')
        self.simbrief_identity_button.setAccessibleName(
            tr(self.language, 'simbrief_identity'),
        )
        self.simbrief_identity_button.setToolTip(
            tr(self.language, 'simbrief_identity'),
        )
        self.attach_dispatch_button = ActionButton(
            tr(self.language, 'simbrief_file'), self.attach_dispatch, icon='add',
        )
        for button in (
            self.simbrief_button, self.simbrief_identity_button,
            self.attach_dispatch_button,
        ):
            dispatch_controls.addWidget(button)
        dispatch_controls.addStretch()
        flight_layout.addLayout(dispatch_controls)
        self.dispatch_status = QLabel()
        self.dispatch_status.setTextFormat(Qt.TextFormat.PlainText)
        self.dispatch_status.setWordWrap(True)
        flight_layout.addWidget(self.dispatch_status)
        focus_order = (
            self.choose_folder_button, self.inspect_folder_button,
            self.connection_action_button, self.start_button,
            self.cancel_start_button, self.resume_button, self.review_button,
            self.refresh_button, self.interrupt_button, self.close_button,
            self.retry_access_button, self.retry_revocation_button,
            self.record, self.flight_settings_button, self.watcher_simbrief_button,
            self.overlay_button,
            self.saved_reports_button, self.progress_button, self.utc_toggle,
            self.finish_button, self.abandon_button, self.folder_settings_button,
            self.connection_settings_button, self.reset_button,
            self.watcher_help_button,
        )
        for current, following in zip(focus_order, focus_order[1:]):
            QWidget.setTabOrder(current, following)
        layout.addStretch()
        self._restore_preferences()
        self._sync_contextual_labels()
        for choice in (self.record, self.reports, *self.editions.values()):
            choice.toggled.connect(self._save_preferences)
        self._timer = QTimer(self)
        self._timer.setInterval(CAPTURE_UI_POLL_MS)
        self._timer.timeout.connect(self._poll)
        self._poll()
        self._timer.start()
        if not self._preferences_verified:
            self.status.setText(gettext('Loading Flight preferences…'))
            self.status.show()
            self._preferences_lane.submit(self._load_preferences)

    def _show_watcher_behavior_help(self) -> None:
        """Show the existing Watcher behavior explanation beside its trigger.

        Returns:
            None: Opens an anchored native tooltip and starts no Watcher work.
        """
        explanation = gettext(
            'A new capture skips files that are already in the folder. '
            'Resuming a saved capture keeps its upload queue. New files wait '
            'until their size and modified time remain unchanged. Subfolders '
            'are excluded unless enabled in Watcher settings.',
        )
        anchor = self.watcher_help_button
        QToolTip.showText(
            anchor.mapToGlobal(QPoint(0, anchor.height())), explanation, anchor,
        )

    def _telemetry_caption(
        self, telemetry: tuple[float | None, float | None, float | None] | None,
    ) -> str:
        """Format the cached recorder sample in compact readable units.

        Args:
            telemetry (tuple[float | None, float | None, float | None] | None):
                IAS, altitude and vertical speed in SI units, or no live sample.
        Returns:
            str: IAS knots, altitude feet and vertical feet/minute, using dashes
                for unavailable values without making a simulator request.
        """
        speed, altitude, vertical = telemetry or (None, None, None)
        speed_text = (
            f'{speed / METRES_PER_SECOND_PER_KNOT:.0f}'
            if speed is not None else '—'
        )
        altitude_text = (
            f'{altitude / METRES_PER_FOOT:,.0f}'
            if altitude is not None else '—'
        )
        vertical_text = (
            f'{vertical / METRES_PER_SECOND_PER_FPM:+,.0f}'
            if vertical is not None else '—'
        )
        return f'IAS {speed_text} kt · ALT {altitude_text} ft · V/S {vertical_text} fpm'

    def show_flight_settings(self) -> None:
        """Show the reusable nonmodal Flight settings sheet.

        Returns:
            None: Exposes existing report preferences and SimBrief actions.
        """
        self.flight.show()
        self.flight.raise_()
        self.flight.activateWindow()

    def inspect_watch_folder(self) -> None:
        """Request a cancellable read-only count of current Watcher sources.

        Returns:
            None: Keeps discovery off the UI lane and never admits queue work.
        """
        self.folder_inspection_status.setText(gettext('Loading…'))
        self.folder_inspection_status.show()
        self._folder_inspection_lane.submit(self._read_watch_folder)

    def _read_watch_folder(
        self, cancelled: Event, publish: Callable[[WatchFolderInspection], None],
    ) -> None:
        """Read current persisted Watcher folder options off Qt.

        Args:
            cancelled (Event): Current inspection generation fence.
            publish (Callable[[WatchFolderInspection], None]): GUI result sink.
        Returns:
            None: Publishes only one current count summary.
        """
        result = self.commands.inspect_watch_folder(cancelled)
        if result is not None and not cancelled.is_set():
            publish(result)

    def _show_folder_inspection(self, result: WatchFolderInspection) -> None:
        """Present localized count or failure wording in the Watcher card.

        Args:
            result (WatchFolderInspection): Current read-only discovery summary.
        Returns:
            None: Shows no queue IDs or source filenames.
        """
        if result.error == 'missing':
            caption = recovery_text(self.language, 'watch_inspection_missing').format(
                folder=result.folder,
            )
        elif result.error:
            caption = recovery_text(self.language, 'watch_inspection_failed').format(
                reason=recovery_text(self.language, 'watch_inspection_failure_reason'),
            )
        else:
            caption = recovery_text(self.language, 'watch_inspection_result').format(
                folder=result.folder, supported=result.supported,
                unsupported=result.unsupported,
            )
        self.folder_inspection_status.setText(caption)
        self.folder_inspection_status.show()

    def _folder_inspection_finished(self, failure: str) -> None:
        """Show one fixed failure if shared discovery unexpectedly escaped.

        Args:
            failure (str): Safe read-lane exception category or empty success.
        Returns:
            None: Keeps the Watcher queue and all controls unchanged.
        """
        if failure:
            self.folder_inspection_status.setText(
                recovery_text(self.language, 'watch_inspection_failed').format(
                    reason=recovery_text(
                        self.language, 'watch_inspection_failure_reason',
                    ),
                ),
            )
            self.folder_inspection_status.show()

    def show_progress(self) -> None:
        """Show the reusable nonmodal snapshot and recovery panel.

        Returns:
            None: Displays current state and delegates all decisions to existing
                Capture methods without changing worker intent.
        """
        dialog = self._progress_dialog
        was_visible = dialog is not None and dialog.isVisible()
        state = self.commands.snapshot()
        if not was_visible and state.phase == 'completed':
            self._progress_autoclose_identity = state.finalizer_identity, state.progress_started
            self.keep_progress_open()
        if dialog is None:
            owner = self.window()
            container = owner
            if isinstance(owner, QMainWindow):
                central = owner.centralWidget()
                if central is not None:
                    container = central
            self._progress_container = container
            container.installEventFilter(self)
            dialog = RaisedSurface(container, 'qtCaptureProgressSurface')
            layout = QVBoxLayout(dialog)
            self._progress_content_layout = layout
            header = QHBoxLayout()
            progress_title = tr(self.language, 'session_progress')
            self._progress_title = QLabel(progress_title)
            self._progress_title.setObjectName('heading')
            header.addWidget(self._progress_title, stretch=1)
            self._progress_hide_button = ActionButton(
                tr(self.language, 'hide'), self.hide_progress, icon='close', icon_only=True,
            )
            header.addWidget(self._progress_hide_button)
            layout.addLayout(header)
            self._progress_phase = QLabel()
            self._progress_phase.setObjectName('heading')
            self._progress_phase.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_phase.setWordWrap(True)
            self._progress_timing = QLabel()
            self._progress_timing.setObjectName('qtCaptureProgressTiming')
            self._progress_timing.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_gauge = QProgressBar()
            self._progress_gauge.setAccessibleName(progress_title)
            self._progress_gauge.setProperty('captureProgress', True)
            self._progress_gauge.setTextVisible(False)
            self._progress_activity = QProgressBar()
            self._progress_activity.setObjectName('qtCaptureProgressActivity')
            self._progress_activity.setAccessibleName(progress_title)
            self._progress_activity.setProperty('captureProgress', True)
            self._progress_activity.setTextVisible(False)
            self._progress_activity.hide()
            layout.addWidget(self._progress_phase)
            layout.addWidget(self._progress_timing)
            layout.addWidget(self._progress_gauge)
            layout.addWidget(self._progress_activity)
            self._progress_details = QLabel()
            self._progress_details.setObjectName('qtCaptureProgressDetails')
            self._progress_details.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_details.setWordWrap(True)
            self._progress_head = QLabel()
            self._progress_head.setObjectName('qtCaptureProgressHead')
            self._progress_head.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_head.setWordWrap(True)
            self._progress_flight = QLabel()
            self._progress_flight.setObjectName('qtCaptureProgressFlight')
            self._progress_flight.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_flight.setWordWrap(True)
            self._progress_samples = QLabel()
            self._progress_samples.setObjectName('qtCaptureProgressSamples')
            self._progress_samples.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_editions = QTableWidget(0, 2, dialog)
            self._progress_editions.setObjectName('qtCaptureProgressEditions')
            self._progress_editions.setHorizontalHeaderLabels((
                tr(self.language, 'report_languages'), gettext('Status'),
            ))
            self._progress_editions.horizontalHeader().setStretchLastSection(True)
            self._progress_editions.verticalHeader().hide()
            self._progress_editions.setEditTriggers(
                QTableWidget.EditTrigger.NoEditTriggers,
            )
            self._progress_editions.setSelectionMode(
                QTableWidget.SelectionMode.NoSelection,
            )
            self._progress_editions.hide()
            self._progress_status = QLabel()
            self._progress_status.setObjectName('qtCaptureProgressStatus')
            self._progress_status.setTextFormat(Qt.TextFormat.PlainText)
            self._progress_status.setWordWrap(True)
            self._progress_autoclose_row = QWidget(dialog)
            auto_layout = QHBoxLayout(self._progress_autoclose_row)
            auto_layout.setContentsMargins(0, 0, 0, 0)
            self._progress_autoclose_label = QLabel()
            self._progress_autoclose_label.setObjectName('qtCaptureProgressAutoclose')
            self._progress_autoclose_label.setTextFormat(Qt.TextFormat.PlainText)
            auto_layout.addWidget(self._progress_autoclose_label, stretch=1)
            auto_layout.addWidget(ActionButton(
                tr(self.language, 'keep_open'), self.keep_progress_open,
            ))
            self._progress_autoclose_row.hide()
            for label in (
                self._progress_details, self._progress_head,
                self._progress_flight, self._progress_samples,
            ):
                layout.addWidget(label)
            layout.addWidget(self._progress_editions)
            layout.addWidget(self._progress_status)
            layout.addWidget(self._progress_autoclose_row)
            layout.addStretch()
            actions = QGridLayout()
            self._progress_continue = ActionButton(
                self.resume_button.text(), self._continue_progress, icon='play',
            )
            self._progress_continue.setObjectName('qtCaptureProgressContinue')
            self._progress_close = ActionButton(
                self.close_button.text(), self.close_retained, icon='close',
            )
            self._progress_stop = ActionButton(
                self.interrupt_button.text(), self.interrupt, icon='stop',
            )
            self._progress_abandon = ActionButton(
                tr(self.language, 'abandon'), self.abandon_capture, icon='close',
            )
            self._progress_force_finish = ActionButton(
                recovery_text(self.language, 'force_finish'), self.force_finish,
                icon='check',
            )
            self._progress_action_buttons = (
                self._progress_continue, self._progress_close,
                self._progress_stop, self._progress_abandon,
                self._progress_force_finish,
            )
            self._progress_actions_layout = actions
            for index, button in enumerate(self._progress_action_buttons):
                row, column = divmod(index, OVERLAY_ACTION_COLUMNS)
                actions.addWidget(button, row, column, alignment=Qt.AlignmentFlag.AlignLeft)
            self._visible_progress_actions = self._progress_action_buttons
            layout.addLayout(actions)
            self._progress_dialog = dialog
            self._progress_retained_layout = None
            escape = QShortcut(QKeySequence('Escape'), dialog)
            escape.setContext(Qt.ShortcutContext.WidgetWithChildrenShortcut)
            escape.activated.connect(self.hide_progress)
        if not was_visible:
            self._progress_previous_focus = QApplication.focusWidget()
        self._position_progress_overlay()
        dialog.show()
        dialog.raise_()
        self._refresh_progress_dialog(state)
        dialog.layout().activate()
        if self._progress_hide_button is not None:
            self._progress_hide_button.setFocus(Qt.FocusReason.OtherFocusReason)
        if not was_visible:
            self._retained_summary_requested = False
            self._request_retained_summary(state)

    def _position_progress_overlay(self) -> None:
        """Center the nonmodal progress surface inside its owning shell.

        Returns:
            None: Keeps the raised child panel inside the current central surface.
        """
        panel = self._progress_dialog
        container = self._progress_container
        if panel is None or container is None:
            return
        width = max(1, min(
            OVERLAY_WIDTH_PX, container.width() - 2 * OVERLAY_MARGIN_PX,
        ))
        height = max(1, min(
            OVERLAY_HEIGHT_PX, container.height() - 2 * OVERLAY_MARGIN_PX,
        ))
        panel.setGeometry(
            (container.width() - width) // 2,
            (container.height() - height) // 2,
            width, height,
        )

    def eventFilter(self, watched: QObject, event: QEvent) -> bool:
        """Recenter the visible overlay when the main shell is resized.

        Args:
            watched (QObject): Object whose event is being observed.
            event (QEvent): Resize or other native event delivered by Qt.
        Returns:
            bool: False so the owning shell receives its original event.
        """
        if (watched is self._progress_container
                and event.type() == QEvent.Type.Resize
                and self._progress_dialog is not None
                and self._progress_dialog.isVisible()):
            self._position_progress_overlay()
        return super().eventFilter(watched, event)

    def hide_progress(self) -> None:
        """Hide the progress panel and withdraw its passive queue read.

        Returns:
            None: No retained metadata read continues solely for a hidden panel.
        """
        self._withdraw_retained_summary()
        self._retained_summary = None
        self._retained_summary_failure = False
        panel = self._progress_dialog
        if panel is not None:
            was_visible = panel.isVisible()
            panel.hide()
            previous_focus, self._progress_previous_focus = (
                self._progress_previous_focus, None,
            )
            if was_visible and previous_focus is not None:
                try:
                    if previous_focus.isVisible() and previous_focus.isEnabled():
                        previous_focus.setFocus(Qt.FocusReason.OtherFocusReason)
                except RuntimeError:
                    # A temporary menu or action may have been deleted while open.
                    pass

    def _withdraw_retained_summary(self) -> None:
        """Cancel a retained metadata read after the panel is dismissed.

        Returns:
            None: The next explicit opening may request a fresh summary.
        """
        self._retained_summary_lane.cancel()
        self._retained_summary_requested = False

    def _retained_only(self, state: CaptureStatus) -> bool:
        """Identify a stopped pending queue without another active owner.

        Args:
            state (CaptureStatus): Current scalar Watcher and Flight snapshot.
        Returns:
            bool: True only while all capture/transport workers are stopped.
        """
        return bool(
            (self._pending or state.more_retained) and not self._busy
            and not state.alive and not state.watcher_worker_active
            and not state.capturing and not state.recording and not state.finishing
        )

    def _request_retained_summary(self, state: CaptureStatus) -> None:
        """Read retained counts only while the native progress panel is visible.

        Args:
            state (CaptureStatus): Current scalar recovery and worker state.
        Returns:
            None: Starts one cancellable summary read for the exact saved mode.
        """
        dialog = self._progress_dialog
        if (dialog is None or not dialog.isVisible() or not self._retained_only(state)
                or self._retained_summary_requested):
            return
        self._retained_summary_requested = True
        self._retained_summary = None
        self._retained_summary_failure = False

        def inspect(cancelled: Event, publish: Callable[[RetainedQueueSummary], None]) -> None:
            """Publish bounded count-only metadata from the capture owner.

            Args:
                cancelled (Event): Current panel visibility and generation fence.
                publish (Callable[[RetainedQueueSummary], None]): Qt result sink.
            Returns:
                None: Does not mutate a queue, session plan or recovery marker.
            """
            summary = self.commands.inspect_retained_queue(cancelled)
            if summary is not None and not cancelled.is_set():
                publish(summary)

        self._retained_summary_lane.submit(inspect)

    def _show_retained_summary(self, summary: RetainedQueueSummary) -> None:
        """Project exact retained counts and basename into Watcher recovery.

        Args:
            summary (RetainedQueueSummary): Read-only summary for the saved mode.
        Returns:
            None: Exposes counts only while the same stopped queue is still shown.
        """
        state = self.commands.snapshot()
        if (self._progress_dialog is None or not self._progress_dialog.isVisible()
                or not self._retained_only(state)):
            return
        self._retained_summary = summary
        self._retained_summary_failure = False
        self._refresh_progress_dialog(state)
        reason = (
            'no_pending_plan' if summary.session_count == 0 else
            'completion_plan_without_photo_journal'
            if summary.photo_count is None else 'retained_queue_read'
        )
        self.activity.emit('info', format_watch_recovery_diagnostic(
            'inspect', reason, sessions=summary.session_count,
            pending=(
                summary.photo_count if summary.session_count > 0 else None
            ),
        ))

    def _retained_summary_finished(self, failure: str) -> None:
        """Show a fixed local-unavailable status for unreadable retained state.

        Args:
            failure (str): Sanitized exception class or empty completion.
        Returns:
            None: Does not expose journal data or change recovery ownership.
        """
        if not failure:
            return
        state = self.commands.snapshot()
        if (self._progress_dialog is None or not self._progress_dialog.isVisible()
                or not self._retained_only(state)):
            return
        self._retained_summary_failure = True
        self._refresh_progress_dialog(state)

    def keep_progress_open(self) -> None:
        """Cancel the success countdown without changing capture state.

        Returns:
            None: Keeps the current native progress panel open for inspection.
        """
        self._progress_autoclose_cancelled = True
        self._progress_autoclose_deadline = None
        self._progress_autoclose_caption = ''
        if (self._progress_dialog is not None
                and not self._progress_autoclose_row.isHidden()):
            self._progress_autoclose_row.hide()

    def _refresh_progress_autoclose(self, state: CaptureStatus) -> None:
        """Close only the same visible successful operation after three seconds.

        Args:
            state (CaptureStatus): Current scalar operation snapshot.
        Returns:
            None: Updates the acknowledgement row and may hide its dialog.
        """
        dialog = self._progress_dialog
        if dialog is None or not dialog.isVisible():
            return
        identity = state.finalizer_identity, state.progress_started
        if identity != self._progress_autoclose_identity:
            self._progress_autoclose_identity = identity
            self._progress_autoclose_deadline = None
            self._progress_autoclose_cancelled = False
            self._progress_autoclose_caption = ''
        if state.phase != 'completed' or not all(identity):
            self._progress_autoclose_deadline = None
            self._progress_autoclose_caption = ''
            if not self._progress_autoclose_row.isHidden():
                self._progress_autoclose_row.hide()
            return
        if self._progress_autoclose_cancelled:
            if not self._progress_autoclose_row.isHidden():
                self._progress_autoclose_row.hide()
            return
        if self._progress_autoclose_deadline is None:
            self._progress_autoclose_deadline = (
                time.monotonic() + SUCCESS_AUTOCLOSE_SECONDS
            )
        # Clamp the caption to the acknowledgement interval when a rounded
        # monotonic deadline falls fractionally beyond its nominal duration.
        remaining = min(
            SUCCESS_AUTOCLOSE_SECONDS,
            max(0, ceil(self._progress_autoclose_deadline - time.monotonic())),
        )
        caption = tr(self.language, 'progress_autoclose').format(
            seconds=remaining,
        )
        if caption != self._progress_autoclose_caption:
            self._progress_autoclose_caption = caption
            self._progress_autoclose_label.setText(caption)
        if self._progress_autoclose_row.isHidden():
            self._progress_autoclose_row.show()
        if remaining == 0:
            self._progress_autoclose_cancelled = True
            self._progress_autoclose_row.hide()
            self.hide_progress()

    def _health_tooltip(self) -> str:
        """Format cached liveness and confirmation for on-demand inspection.

        Returns:
            str: Localized status, pending count and last confirmed upload time.
        """
        health = self._watcher_health
        if health is None:
            return (
                recovery_text(self.language, 'watch_recovery_transport_active')
                if self._queue_dispatch_active else ''
            )
        status = recovery_text(self.language, 'watch_health_' + health.status)
        reason = recovery_text(
            self.language, 'watch_health_reason_' + health.reason_id,
        )
        confirmed = (
            time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(
                health.last_confirmed_upload_wall,
            )) if health.last_confirmed_upload_wall is not None
            else recovery_text(self.language, 'watch_recovery_none')
        )
        caption = recovery_text(self.language, 'watch_health_caption').format(
            status=status, reason=reason, pending=health.pending_count,
            confirmed=confirmed,
        )
        detail = format_watch_health_detail(health, self.language)
        return caption + ('\n' + detail if detail else '')

    def _refresh_progress_dialog(self, state: CaptureStatus) -> None:
        """Mirror current capture labels and existing safe action state.

        Args:
            state (CaptureStatus): Current immutable worker-owned state snapshot.
        Returns:
            None: Updates presentation only; all button handlers remain the
                existing guarded Capture methods.
        """
        dialog = self._progress_dialog
        if dialog is None or not dialog.isVisible():
            return
        title = self._capture_text('flight_progress')
        if self._progress_title.text() != title:
            self._progress_title.setText(title)
            self._progress_gauge.setAccessibleName(title)
            self._progress_activity.setAccessibleName(title)
        retained_only = self._retained_only(state)
        needs_review = state.watcher_worker_active and bool(self._queue_review_state)
        running = capture_progress_indeterminate(state, self._busy) and not needs_review
        idle_review = state.phase == 'idle' and not running and not state.progress_total
        review_only = retained_only or idle_review
        if needs_review:
            phase = (
                recovery_text(self.language, 'watch_needs_attention')
                if self._queue_review_state == 'uncertain'
                else tr(self.language, 'phase_error')
            )
        elif state.progress_total:
            phase = tr(self.language, 'phase_' + state.phase)
        elif review_only or state.phase == 'idle':
            phase = tr(self.language, 'review_pending_uploads')
        else:
            phase = self.watcher_state.text()
        self._progress_phase.setText(phase)
        timing = '' if needs_review else capture_progress_timing(state, time.monotonic())
        if self._progress_timing.text() != timing:
            self._progress_timing.setText(timing)
        self._progress_timing.setVisible(bool(timing))
        maximum = max(1, state.progress_total)
        if self._progress_gauge.maximum() != maximum:
            self._progress_gauge.setRange(0, maximum)
        if self._progress_gauge.value() != state.progress_done:
            self._progress_gauge.setValue(state.progress_done)
        # Qt uses range 0..0 only for active indeterminate painting. Keep the
        # reference's second trough present in review without animating it.
        activity_maximum = 0 if running else 1
        if self._progress_activity.maximum() != activity_maximum:
            self._progress_activity.setRange(0, activity_maximum)
            if not running:
                self._progress_activity.setValue(0)
        self._progress_activity.setVisible(running or review_only)
        self._place_progress_summary(review_only)
        detail = self.sanitize(state.progress_detail)
        head = self.head.text()
        if idle_review and not retained_only:
            detail = ''
            head = ''
        elif retained_only:
            head = ''
            summary = self._retained_summary
            if self._retained_summary_failure:
                detail = recovery_text(self.language, 'watch_recovery_local_unavailable')
            elif summary is None and self._retained_summary_requested:
                detail = recovery_text(self.language, 'watch_recovery_inspecting')
            elif summary is not None and summary.session_count == 0:
                detail = recovery_text(self.language, 'watch_recovery_no_session')
            elif summary is not None and summary.photo_count is None:
                detail = recovery_text(self.language, 'watch_recovery_no_journal').format(
                    sessions=summary.session_count,
                )
            elif summary is not None:
                detail = recovery_text(self.language, 'watch_recovery_counts').format(
                    sessions=summary.session_count, photos=summary.photo_count,
                )
                head = summary.head_name
            else:
                detail = self.watch_details.text()
            if head:
                head = recovery_text(self.language, 'watch_recovery_first').format(
                    filename=self.sanitize(head),
                )
        self._progress_details.setText(detail if review_only else detail or self.watch_details.text())
        self._progress_details.setVisible(bool(self._progress_details.text()))
        self._progress_head.setText(head)
        self._progress_head.setVisible(bool(head))
        self._progress_flight.setText(self.instrument.text())
        self._progress_flight.setVisible(
            bool(self.instrument.text()) and not review_only,
        )
        self._progress_samples.setText(
            f"{tr(self.language, 'samples')}: {state.samples}"
        )
        self._progress_samples.setVisible(state.samples > 0 or state.recording)
        edition_languages = tuple(dict.fromkeys((
            *state.rendered_languages, *state.rendering_languages,
        )))
        self._progress_editions.setRowCount(len(edition_languages))
        for row, code in enumerate(edition_languages):
            status = (
                tr(self.language, 'report_state_local')
                if code in state.rendered_languages
                else tr(self.language, 'phase_generating')
            )
            for column, value in enumerate((code.upper(), status)):
                item = self._progress_editions.item(row, column)
                if item is None:
                    item = QTableWidgetItem()
                    self._progress_editions.setItem(row, column, item)
                if item.text() != value:
                    item.setText(value)
        self._progress_editions.setVisible(bool(edition_languages))
        progress_status = (
            recovery_text(self.language, 'capture_recovery_paused')
            if review_only else self.status.text()
        )
        self._progress_status.setText(progress_status)
        self._progress_status.setVisible(bool(progress_status))
        continue_available = bool(
            state.resume_available or self._pending or state.more_retained
            or state.context_cleanup_failed or needs_review
        )
        self._progress_continue.setText(
            recovery_text(self.language, 'force_continue_watch') if needs_review
            else self.resume_button.text(),
        )
        self._progress_continue.setToolTip(self.review_button.toolTip() if needs_review else '')
        self._progress_continue.setVisible(continue_available)
        self._progress_continue.setEnabled(
            self.resume_button.isEnabled() if state.resume_available and not needs_review
            else self.review_button.isEnabled(),
        )
        self._progress_close.setVisible(self._pending and not state.alive)
        self._progress_close.setEnabled(self.close_button.isEnabled())
        self._progress_stop.setVisible(state.interrupt_available)
        self._progress_stop.setEnabled(
            state.interrupt_available and not self._busy and not self.protected(),
        )
        abandon_available = bool(
            state.abandon_cleanup_pending
            or (state.legacy_mode or state.linked_mode) and not state.finishing
            and (state.capturing or self._pending or state.more_retained)
        )
        if self._retained_only(state) and not state.abandon_cleanup_pending:
            abandon_available = False
        self._progress_abandon.setVisible(abandon_available)
        self._progress_abandon.setEnabled(
            not self._busy and not self.protected()
            and not state.revocation_cleanup_pending and not state.finishing,
        )
        if state.abandon_cleanup_pending:
            abandon_caption = gettext('Retry')
        else:
            abandon_key = 'keep_watched_files' if state.linked_mode else 'abandon'
            abandon_caption = (
                self._presence.text(abandon_key, self.language)
                if self._presence is not None else tr(self.language, abandon_key)
            )
        self._progress_abandon.setText(abandon_caption)
        self._progress_force_finish.setVisible(state.force_finish_available)
        self._progress_force_finish.setEnabled(
            not self._busy and not self.protected() and state.force_finish_available,
        )
        self._layout_visible_progress_actions()
        self._refresh_progress_autoclose(state)

    def _layout_visible_progress_actions(self) -> None:
        """Pack visible progress commands without gaps from hidden actions.

        Returns:
            None: Visible actions stay grouped in their established display order.
        """
        layout = self._progress_actions_layout
        if layout is None:
            return
        visible = tuple(
            button for button in self._progress_action_buttons
            if not button.isHidden()
        )
        if visible == self._visible_progress_actions:
            return
        for button in self._visible_progress_actions:
            layout.removeWidget(button)
        for index, button in enumerate(visible):
            row, column = divmod(index, OVERLAY_ACTION_COLUMNS)
            layout.addWidget(button, row, column, alignment=Qt.AlignmentFlag.AlignLeft)
        self._visible_progress_actions = visible

    def _place_progress_summary(self, review_only: bool) -> None:
        """Order the paused review caption, count and head consistently.

        Args:
            review_only (bool): Whether the dialog shows a paused queue review.
        Returns:
            None: Moves only the existing labels; active progress order is restored.
        """
        if (self._progress_dialog is None
                or self._progress_retained_layout is review_only):
            return
        layout = self._progress_content_layout
        if layout is None:
            return
        spacer_index = next((
            index for index in range(layout.count())
            if layout.itemAt(index) is not None
            and layout.itemAt(index).spacerItem() is not None
        ), None)
        if spacer_index is None:
            return
        spacer = layout.takeAt(spacer_index)
        for label in (self._progress_details, self._progress_head, self._progress_status):
            layout.removeWidget(label)
        if review_only:
            layout.insertItem(layout.indexOf(self._progress_autoclose_row), spacer)
            index = layout.indexOf(self._progress_autoclose_row)
            for label in (self._progress_status, self._progress_details, self._progress_head):
                layout.insertWidget(index, label)
                index += 1
        else:
            layout.insertItem(
                layout.indexOf(self._progress_autoclose_row) + 1, spacer,
            )
            index = layout.indexOf(self._progress_flight)
            layout.insertWidget(index, self._progress_details)
            layout.insertWidget(index + 1, self._progress_head)
            layout.insertWidget(layout.indexOf(self._progress_autoclose_row), self._progress_status)
        self._progress_retained_layout = review_only

    def _continue_progress(self) -> None:
        """Continue a saved checkpoint or open review for retained uploads.

        Returns:
            None: Delegates to the exact existing owner without bypassing review.
        """
        state = self.commands.snapshot()
        if state.watcher_worker_active and self._queue_review_state:
            self.review()
        elif state.resume_available:
            self.resume_checkpoint()
        elif (self._pending or state.more_retained
              or state.context_cleanup_failed or state.error):
            self.review()

    def set_context(self, target: str, folder: str) -> None:
        """Update safe target and folder labels supplied by the window owner.

        Args:
            target (str): Sanitized gallery/connection label, or empty when none.
            folder (str): Runtime watched-folder path, or empty when unset.
        Returns:
            None: Updates presentation without reading profile state or doing I/O.
        """
        self.target_display.setText(
            gettext('Upload gallery: ') + target if target
            else gettext('Upload gallery: not set'),
        )
        self.set_watched_folder(folder)

    def set_watched_folder(self, folder: str) -> None:
        """Apply the verified folder without reloading gallery authority.

        Args:
            folder (str): Read-back watched-folder path, or empty when unset.
        Returns:
            None: Withdraws stale inspection and updates the folder label.
        """
        normalized_folder = folder or gettext('No watched folder selected.')
        if self.folder_display.text() != normalized_folder:
            self._folder_inspection_lane.cancel()
            self.folder_inspection_status.clear()
            self.folder_inspection_status.hide()
        self.folder_display.setText(normalized_folder)

    def replay_capture_target(self) -> None:
        """Send the cached target once after the shell connects its listener.

        Returns:
            None: Replays the last projected value without reading worker state.
        """
        self.capture_target_changed.emit(self._capture_target)

    def replay_simbrief_route(self) -> None:
        """Replay the current capture-owned SimBrief route after subscription.

        Returns:
            None: Sends only the latest route observed from CaptureStatus.
        """
        self.simbrief_route_changed.emit(self._reported_dispatch_route or '')

    def replay_watcher_activity(self) -> None:
        """Send the cached Watcher thread state after the shell subscribes.

        Returns:
            None: Replays presentation state without querying the worker owner.
        """
        self.watcher_activity_changed.emit(self._reported_watcher_activity)

    def set_source_disposition(self, delete_uploaded_files: bool | None) -> None:
        """Show the currently verified Watcher source-deletion policy.

        Args:
            delete_uploaded_files (bool | None): Effective preference, or None
                when the owner could not verify its current value.
        Returns:
            None: Shows the warning only for confirmed deletion.
        """
        self.delete_warning.setVisible(delete_uploaded_files is True)

    def _sync_presence_demand(self) -> None:
        """Demand game probes only for the visible active Qt Watcher surface.

        Returns:
            None: Updates thread-safe demand without querying Qt off-thread.
        """
        if self._presence is None:
            return
        owner = self.window()
        active_window = QApplication.activeWindow()
        interactive = bool(
            active_window is not None
            and (active_window is owner or owner.isAncestorOf(active_window))
        )
        demanded = capture_presence_demanded(
            self.isVisible() or self._photos_context_visible,
            owner.isVisible(), owner.isMinimized(), interactive,
        )
        self._presence.set_active(demanded)
        self._sync_contextual_labels()

    def _capture_text(self, key: str) -> str:
        """Choose flight wording from cached presence only.

        Args:
            key (str): Flight settings, progress or recording caption key.
        Returns:
            str: Flight-specific text or neutral capture wording outside flight.
        """
        flight = self._presence is not None and self._presence.flight_detected
        return capture_context_text(key, flight, self.language)

    def _sync_contextual_labels(self) -> None:
        """Apply cached simulator context to capture controls and UTC visibility.

        Returns:
            None: Changes captions and presence-gated control visibility only.
        """
        flight = self._presence is not None and self._presence.flight_detected
        if self._flight_context is flight:
            return
        self._flight_context = flight
        self._rendered_controls = None
        self.simbrief_context_changed.emit(flight)
        self.watcher_simbrief_button.setVisible(flight)
        self.overlay_button.setVisible(flight)
        self.record.setText(self._capture_text('record_flight'))
        progress_caption = self._capture_text('flight_progress')
        self.progress_button.setAccessibleName(progress_caption)
        self.progress_button.setToolTip(progress_caption)
        settings_caption = self._capture_text('flight_settings')
        self.flight_settings_button.setAccessibleName(settings_caption)
        self.flight_settings_button.setToolTip(settings_caption)
        self.flight.setWindowTitle(settings_caption)
        self.flight_heading.setText(settings_caption)
        self.utc_status.setVisible(flight and self._utc_status_active)
        self.utc_row.setVisible(flight)
        self._set_utc_toggle(self._utc_sync_enabled)
        if self._presence is not None:
            self.finish_button.setText(
                self._presence.action_label('finish', self.language),
            )
        else:
            self.finish_button.setText(tr(self.language, 'finish_game'))

    def set_photos_context_visible(self, visible: bool) -> None:
        """Demand cached simulator detection while linked Photos is presented.

        Args:
            visible (bool): Whether the linked Photos workspace is visible.
        Returns:
            None: Starts or suspends the shared observer under existing visibility guards.
        """
        self._photos_context_visible = visible
        self._sync_presence_demand()

    def simbrief_available(self) -> bool:
        """Read cached SimBrief context without starting a native probe.

        Returns:
            bool: True only for the current cached Flight Simulator context.
        """
        return self._presence is not None and self._presence.flight_detected

    def set_linked_upload_selected(self, selected: bool) -> None:
        """Update explicit linked-mode selection from the connection owner.

        Args:
            selected (bool): True when a live target or saved linked mode is selected.
        Returns:
            None: Refreshes lifecycle actions without polling saved state from the UI timer.
        """
        if (self._linked_upload_selection_known
                and self._linked_upload_selected == selected):
            return
        self._linked_upload_selection_known = True
        self._linked_upload_selected = selected
        self._rendered_controls = None
        self._notify_import_actions(self.commands.snapshot(), not self.protected())
        self._refresh_action_visibility(self.commands.snapshot())

    def _perform_idle_connection_action(self) -> None:
        """Recheck existing admission before opening connection setup or reconnect.

        Returns:
            None: Emits only the action authorized by the current cached mode.
        """
        if not self._linked_upload_selection_known:
            return
        action = capture_idle_connection_action(
            self.commands.snapshot(), self._busy, self._pending,
            self.protected(), self._linked_upload_selected,
        )
        if action == 'begin':
            self.begin_connection_requested.emit()
        elif action == 'reconnect':
            self.reconnect_gallery_requested.emit()

    def _refresh_action_visibility(self, state: CaptureStatus) -> None:
        """Refresh the one idle connection action alongside recovery controls.

        Args:
            state (CaptureStatus): Immutable state currently rendered by the panel.
        Returns:
            None: Shows Begin/Reconnect only while the current owners are idle.
        """
        action = capture_idle_connection_action(
            state, self._busy, self._pending, self.protected(),
            self._linked_upload_selected,
        ) if self._linked_upload_selection_known else None
        if action == 'begin':
            caption = (
                self._presence.action_label('begin', self.language)
                if self._presence is not None
                else tr(self.language, 'begin_game')
            )
        elif action == 'reconnect':
            caption = tr(self.language, 'reconnect_upload_gallery')
        else:
            caption = ''
        if self.connection_action_button.text() != caption:
            self.connection_action_button.setText(caption)
            self.connection_action_button.setAccessibleName(caption)
        self.connection_action_button.setVisible(bool(caption))
        self.connection_action_button.setEnabled(
            bool(caption) and not self._busy and not self.protected(),
        )

    def photos_simbrief_action(self) -> None:
        """Open the shared SimBrief prompt from the linked Photos context.

        Returns:
            None: Loads or detaches only through the existing capture owner.
        """
        if not self.simbrief_available():
            return
        state = self.commands.snapshot()
        if self._busy or self.protected() or state.finishing:
            self.dispatch_status_changed.emit(gettext('Wait for the current operation to finish.'))
            return
        self.toggle_dispatch(parent=self.window())

    def load_simbrief(self) -> None:
        """Load the latest plan from the Photos or Watcher flight context.

        Returns:
            None: Loads the plan for the current recording or next capture.
        """
        if not self.simbrief_available():
            return
        state = self.commands.snapshot()
        if self._busy or self.protected() or state.finishing:
            self.dispatch_status_changed.emit(
                gettext('Wait for the current operation to finish.'),
            )
            return
        self._prompt_dispatch(self.window())

    def busy(self) -> bool:
        """Return whether the view or its owner still guards accepted work.

        Returns:
            bool: True while a command, recorder, finalizer or transport is active.
        """
        return self._busy or self.commands.snapshot().alive

    def close_wait_idle(self) -> bool:
        """Check view and shared mutation fences before retaining shell close.

        Returns:
            bool: True when no Qt capture command or competing writer is active.
        """
        return not self._busy and not self.protected()

    def blocks_import_admission(self) -> bool:
        """Return whether capture currently owns Import's shared writer gate.

        Returns:
            bool: True for an active photo worker, mutation, finalizer or
                credential cleanup; independent recorder/UTC work remains open.
        """
        return capture_blocks_import_admission(
            self.commands.snapshot(), self._busy,
        )

    def blocks_connection_action(
        self, *, allow_linked_rename: bool, allow_failed_cleanup: bool = False,
    ) -> bool:
        """Protect capture authority while an action uses its linked connection.

        Args:
            allow_linked_rename (bool): Whether the action is a title edit that
                keeps the capture target and uses the serialized linked transport.
            allow_failed_cleanup (bool): Whether an existing grant can create a
                gallery while the stopped capture retains its exact key for retry.
        Returns:
            bool: True while capture or cleanup must block this gallery action.
        """
        if self._busy:
            return True
        state = self.commands.snapshot()
        # A healthy linked Watcher addresses uploads by gallery ID. Its requests
        # share the linked transport slot, and both server writes use the same lease.
        linked_rename = (
            allow_linked_rename and state.can_checkpoint
            and state.capture_target is not None
        )
        return (
            (state.alive and not linked_rename)
            or (state.context_cleanup_failed and not allow_failed_cleanup)
        )

    def import_capture_actions(
        self,
    ) -> tuple[str, Callable[[], None] | None, str, Callable[[], None] | None]:
        """Project the live lifecycle and legacy abandon actions into Import.

        Returns:
            tuple[str, Callable[[], None] | None, str, Callable[[], None] | None]:
                Primary caption/command and optional secondary cleanup action.
        """
        state = self.commands.snapshot()
        if self._watch_start_requested or state.watcher_starting:
            primary = (gettext('Starting Watcher…'), None)
        elif self._busy or state.finishing or state.alive and not state.capturing:
            primary = (self.progress_button.toolTip(), self.show_progress)
        elif state.capturing:
            primary = (self.finish_button.text(), self.finish)
        elif (self._pending or state.more_retained or state.resume_available
              or state.error or state.context_cleanup_failed):
            primary = (self.review_button.text(), self.review)
        elif self._linked_upload_selection_known:
            idle_action = capture_idle_connection_action(
                state, self._busy, self._pending, self.protected(),
                self._linked_upload_selected,
            )
            if idle_action == 'begin':
                primary = (
                    self._capture_text('begin_flight'),
                    self._perform_idle_connection_action,
                )
            elif idle_action == 'reconnect':
                primary = (
                    tr(self.language, 'reconnect_upload_gallery'),
                    self._perform_idle_connection_action,
                )
            else:
                primary = ('', None)
        else:
            primary = ('', None)
        can_abandon = bool(
            not state.finishing and not self._busy
            and not (state.alive and not state.capturing)
            and state.legacy_mode
            and (state.capturing or self._pending or state.more_retained)
        )
        secondary = (
            (self._presence.text('abandon', self.language) if self._presence is not None
             else tr(self.language, 'abandon'), self.abandon_capture)
            if can_abandon else ('', None)
        )
        return primary[0], primary[1], secondary[0], secondary[1]

    def _notify_import_actions(self, state: CaptureStatus, permitted: bool) -> None:
        """Publish only lifecycle changes that can alter Import actions.

        Args:
            state (CaptureStatus): Current immutable capture projection.
            permitted (bool): Whether the existing command lane is open.
        Returns:
            None: Avoids repainting Import controls for telemetry-only samples.
        """
        signature = (
            self._busy, permitted, self._pending, self._flight_context,
            self._linked_upload_selection_known, self._linked_upload_selected,
            state.watcher_starting, state.capturing, state.finishing,
            state.alive, bool(state.error),
            state.more_retained, state.resume_available,
            state.context_cleanup_failed, state.legacy_mode,
        )
        if signature != self._import_action_state:
            self._import_action_state = signature
            self.capture_actions_changed.emit()

    def _set_utc_toggle(self, enabled: bool) -> None:
        """Reflect the latest runtime UTC choice without recursion.

        Args:
            enabled (bool): Current runtime state returned by the capture owner.
        Returns:
            None: Updates only the Qt switch presentation.
        """
        if self.utc_toggle.isChecked() == enabled:
            return
        blocker = QSignalBlocker(self.utc_toggle)
        self.utc_toggle.setChecked(enabled)
        del blocker

    def _change_utc_sync(self, enabled: bool) -> None:
        """Publish UTC runtime intent directly through the capture owner.

        Args:
            enabled (bool): User-selected UTC correction opt-in.
        Returns:
            None: Applies OFF synchronously or admits a guarded ON immediately.
        """
        if enabled:
            state = self.commands.snapshot()
            if self._busy or self.protected() or state.finishing:
                self._set_utc_toggle(self._utc_sync_enabled)
                self.status.setText(gettext('Wait for the current operation to finish.'))
                return
        try:
            accepted = self.commands.set_utc_sync(enabled)
        except (RuntimeError, ValueError):
            if not enabled:
                raise
            self._utc_sync_enabled = bool(self.commands.snapshot().utc_enabled)
            self._set_utc_toggle(self._utc_sync_enabled)
            self.status.setText(gettext('Wait for the current operation to finish.'))
            return
        self._utc_sync_enabled = accepted
        self._set_utc_toggle(accepted)

    def start(self) -> None:
        """Admit a new capture only through the current profile owner.

        Returns:
            None: Schedules an explicitly requested Start.
        """
        state = self.commands.snapshot()
        if not capture_start_action_visible(state):
            message = (
                recovery_text(self.language, 'capture_recovery_paused')
                if state.resume_available and not state.alive
                else gettext('Wait for the current Watcher operation to finish.')
            )
            self.status.setText(message)
            self.status.show()
            self._poll()
            return
        self.start_requested.emit()
        self.cancel_pending_startup_finish()
        if self._watch_start_requested and self._busy:
            self.status.setText(gettext('Watcher startup is already in progress.'))
            self.status.show()
            return
        protected = self.protected()
        start_blocked = self.start_blocked()
        if self._busy or protected or start_blocked or self._queued_reset:
            if not self._queued_start:
                self._watch_start_generation += 1
            self._queued_start = True
            reason = (
                self.start_block_reason()
                if start_blocked and self.start_block_reason is not None
                else self.command_block_reason()
                if protected and self.command_block_reason is not None
                else None
            )
            caption = reason or gettext('The current Watcher operation is finishing.')
            self.status.setText(gettext(
                'Watcher start accepted. {reason} It will continue automatically.',
            ).format(reason=caption))
            self.status.show()
            return
        if self._queued_start:
            return
        self._watch_start_generation += 1
        self._watch_start_requested = True
        self.status.setText(gettext('Starting Watcher…'))
        self.status.show()
        self._submit(self.commands.start, allow_protected=True)
        if not self._busy:
            self._watch_start_requested = False
            self._poll()

    def watcher_start_work(self) -> tuple[int, bool]:
        """Expose the exact native startup command to ordinary shell close.

        Returns:
            tuple[int, bool]: Command generation and whether its lane still owns it.
        """
        return self._watch_start_generation, bool(
            self._queued_start or self._watch_start_requested and self._busy
        )

    def cancel_start(self) -> None:
        """Request cancellation before Qt's durable Watcher start boundary.

        Returns:
            None: Keeps the current command owner until its physical preparation
                returns and reports whether cancellation was accepted.
        """
        if self._queued_start:
            self._queued_start = False
            self._watch_start_requested = False
            self._watch_start_cancel_requested = False
            self.status.setText(gettext('Watcher start cancelled.'))
            self.status.show()
            return
        if (not self._watch_start_requested or not self._busy
                or self._watch_start_cancel_requested):
            return
        result = self.commands.cancel_start()
        if result == 'accepted':
            self._watch_start_cancel_requested = True
            self.cancel_start_button.setEnabled(False)
            self.status.setText(gettext(
                'Wait for the current Watcher operation to finish.',
            ))
        elif result == 'too_late':
            self._watch_start_cancel_requested = True
            self.cancel_start_button.setEnabled(False)
            self.status.setText(gettext(
                'Watcher startup is being published. Cancellation is too late; its owner remains active.',
            ))
        else:
            self.status.setText(gettext('Starting Watcher…'))

    def finish(self) -> None:
        """Give the user control over the original Finish cutoff.

        Returns:
            None: Starts graceful finalization after confirmation.
        """
        if self._confirm(self.finish_button.text(), tr(self.language, 'finish_preparing_detail')):
            self.cancel_pending_startup_finish()
            self._submit(self.commands.finish, allow_protected=True)
            if self._busy:
                self.show_progress()

    def revoke_legacy(self, protected: Callable[[], bool]) -> bool:
        """Request the existing destructive key action only after confirmation.

        Args:
            protected (Callable[[], bool]): Extra shell update and AI admission fence.
        Returns:
            bool: True when the operator confirmed and the exact command was accepted.
        """
        state = self.commands.snapshot()
        if (self._busy or self.protected() or protected()
                or state.finishing or state.revocation_cleanup_pending):
            self.status.setText(gettext('Wait for the current operation to finish.'))
            return False
        if not self._confirm(tr(self.language, 'finish_revoke'), tr(self.language, 'confirm_revoke')):
            return False
        if self._busy or self.protected() or protected() or self.commands.snapshot().finishing:
            self.status.setText(gettext('Wait for the current operation to finish.'))
            return False
        self._submit(self.commands.revoke_legacy)
        return True

    def retry_legacy_revocation_cleanup(self) -> None:
        """Complete only the original server-confirmed local persistence handoff.

        Returns:
            None: Refreshes both workspaces after the saved key was actually cleared.
        """
        if (self._busy or self.protected() or self._legacy_revocation is None
                or self.commands.snapshot().finishing):
            return
        operation = self._legacy_revocation
        self._awaiting_revocation_cleanup = False
        self._submit(lambda: self.commands.complete_legacy_revocation(operation))

    def abandon_capture(self) -> None:
        """Confirm local retention or retry the exact pending closure.

        Returns:
            None: Leaves original files and closes the selected capture cohort.
        """
        self.cancel_pending_startup_finish()
        state = self.commands.snapshot()
        if (self._busy or self.protected() or state.finishing
                or state.revocation_cleanup_pending):
            self.status.setText(gettext('Wait for the current operation to finish.'))
            return
        if state.abandon_cleanup_pending:
            self._submit(self.commands.abandon_capture)
            return
        if (not (state.legacy_mode or state.linked_mode)
                or not (state.capturing or self._pending or state.more_retained)):
            self.status.setText(recovery_text(self.language, 'watch_recovery_close_failed'))
            return
        if not self._confirm(
            tr(self.language, 'keep_watched_files' if state.linked_mode else 'abandon'),
            tr(self.language, 'confirm_keep_watched_files' if state.linked_mode else 'confirm_abandon'),
        ):
            return
        self._submit(self.commands.abandon_capture)

    def interrupt(self) -> None:
        """Ask before retaining the original queue and ending active acquisition.

        Returns:
            None: Schedules an explicit retained Stop.
        """
        if self._confirm(self.interrupt_button.text(), recovery_text(self.language, 'watch_stop_stopping')):
            self.cancel_pending_startup_finish()
            self._pending = True
            self._submit(self.commands.interrupt, allow_protected=True)

    def force_finish(self) -> None:
        """Release a captured Finish only after terminal markers are verified.

        Returns:
            None: Preserves every original source and keeps active writers fenced.
        """
        state = self.commands.snapshot()
        if (self._busy or self.protected() or not state.force_finish_available
                or state.revocation_cleanup_pending or state.abandon_cleanup_pending):
            return
        self._submit(self.commands.force_finish)

    def refresh(self) -> None:
        """Coalesce discovery while preserving existing retry deadlines.

        Returns:
            None: Requests a rescan through the live worker.
        """
        self._submit(self.commands.refresh)

    def load_dispatch(self) -> None:
        """Toggle the staged or active OFP using the remembered identity.

        Returns:
            None: Reuses saved identity or asks once when no identity is stored.
        """
        self.toggle_dispatch(parent=self)

    def toggle_dispatch(self, parent: QWidget | None = None) -> None:
        """Load or detach SimBrief through the current capture owner.

        Args:
            parent (QWidget | None): Visible native owner for an initial prompt.
        Returns:
            None: Keeps saved identity and plan changes in the existing service.
        """
        if self._busy or self.protected():
            return
        state = self.commands.snapshot()
        if state.finishing:
            self.dispatch_status.setText(gettext('Wait for the current operation to finish.'))
            return
        if state.dispatch_route:
            self.clear_dispatch()
            return
        self._prompt_dispatch(parent or self)

    def change_dispatch_identity(self) -> None:
        """Replace the remembered identity and fetch its explicit OFP.

        Returns:
            None: The saved identity changes only after the provider load succeeds.
        """
        state = self.commands.snapshot()
        if self._busy or self.protected() or state.finishing:
            self.dispatch_status.setText(gettext('Wait for the current operation to finish.'))
            return
        self._prompt_dispatch(self, replace_existing=True)

    def _dispatch_identity(
        self, parent: QWidget, *, replace_existing: bool = False,
    ) -> str | None:
        """Reuse the successful identity or request one validated replacement.

        Args:
            parent (QWidget): Visible native parent for the prompt.
            replace_existing (bool): Prompt even when a successful identity exists.
        Returns:
            str | None: Validated identity, or None after cancellation/invalid input.
        """
        saved = self.commands.dispatch_identity().strip()
        if saved and not replace_existing:
            return saved
        identity, accepted = QInputDialog.getText(
            parent, 'SimBrief', tr(self.language, 'simbrief_identity'),
            QLineEdit.EchoMode.Normal, saved,
        )
        if not accepted:
            return None
        identity = identity.strip()
        try:
            identity_query(identity)
        except ValueError:
            QMessageBox.warning(
                parent, 'SimBrief', tr(self.language, 'simbrief_identity_invalid'),
            )
            return None
        return identity

    def _prompt_dispatch(self, parent: QWidget, *, replace_existing: bool = False) -> None:
        """Request the remembered identity or prompt before shared-client fetch.

        Args:
            parent (QWidget): Visible native window that owns the prompt.
            replace_existing (bool): Prompt for a new identity even when one is saved.
        Returns:
            None: Schedules the same guarded DesktopCapture command as Flight UI.
        """
        identity = self._dispatch_identity(parent, replace_existing=replace_existing)
        if identity is not None:
            self._submit(
                lambda: DispatchResult(self.commands.load_dispatch(identity)),
                dispatch=True,
            )

    def clear_dispatch(self) -> None:
        """Detach the staged or actively recorded flight plan explicitly.

        Returns:
            None: Updates current route presentation after service confirmation.
        """
        self._submit(self.commands.clear_dispatch, dispatch=True)
        self.dispatch_status.clear()

    def attach_dispatch(self) -> None:
        """Choose one archived OFP for the exact selected saved flight.

        Returns:
            None: Schedules bounded local parsing or describes missing selection.
        """
        flight = self.selected_flight()
        if flight is None:
            self.dispatch_status.setText(tr(self.language, 'select_saved_flight'))
            return
        path, _filter = QFileDialog.getOpenFileName(
            self, tr(self.language, 'simbrief_file'), '', 'SimBrief OFP (*.json *.xml)',
        )
        if path:
            self._submit(lambda: self.commands.attach_dispatch(flight, Path(path)), dispatch=True)

    def load_saved_dispatch(
        self, flight: Path | None = None, *, parent: QWidget | None = None,
    ) -> None:
        """Fetch SimBrief and attach it to the exact saved-flight selection.

        Args:
            flight (Path | None): Captured selection, or the current saved row.
            parent (QWidget | None): Saved Reports owner for confirmation dialogs.
        Returns:
            None: Confirms the exact target before bounded provider and disk work.
        """
        selected = flight or self.selected_flight()
        if selected is None:
            self.dispatch_status.setText(tr(self.language, 'select_saved_flight'))
            return
        if self._busy or self.protected():
            message = gettext('Wait for the current operation to finish.')
            self.dispatch_status.setText(message)
            self.dispatch_status_changed.emit(message)
            return
        dialog_parent = parent or self.window()
        if QMessageBox.question(
            dialog_parent, 'SimBrief', tr(self.language, 'simbrief_confirm'),
            QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.No,
            QMessageBox.StandardButton.No,
        ) != QMessageBox.StandardButton.Yes:
            return
        identity = self._dispatch_identity(dialog_parent)
        if identity is None:
            return
        message = tr(self.language, 'simbrief_loading')
        self.dispatch_status.setText(message)
        self.dispatch_status_changed.emit(message)
        self._submit(
            lambda: DispatchResult(
                self.commands.load_saved_dispatch(selected, identity), saved=True,
            ),
            dispatch=True,
        )

    def close_retained(self) -> None:
        """Confirm and close the existing retained capture locally.

        Returns:
            None: Original photos, reports and history remain available on disk.
        """
        if self._confirm(
            self.close_button.text(), recovery_text(self.language, 'watch_recovery_confirm_close'),
        ):
            self.cancel_pending_startup_finish()
            self._submit(self.commands.close_retained)

    def reset_watcher(self) -> None:
        """Ask before discarding Watcher-only selection and queue journals.

        Returns:
            None: Confirmation owns the same durable reset and originals policy.
        """
        if self._confirm(gettext('Watcher factory reset'), gettext(
            "Stop Watcher and permanently forget its upload gallery, watched "
            "folder, queued work, and restart history? Watcher preferences "
            "will return to their defaults.\n\n"
            "You will keep your screenshots, local reports, logs, and other "
            "tabs' settings. An upload already sent may still reach the gallery.",
        )):
            self.resume_reset()

    def resume_reset(self, *, preserve_queued_start: bool = False) -> None:
        """Finish a newly confirmed or previously persisted Watcher reset.

        Args:
            preserve_queued_start (bool): Keep a newer Start intent while a
                previously accepted Reset reaches its owner lane.
        Returns:
            None: Waits for the original pipeline and retains unrelated state.
        """
        if not self._preferences_verified:
            return
        if self._queued_reset and not preserve_queued_start:
            self.status.setText(gettext('Watcher reset is already queued.'))
            self.status.show()
            return
        if not preserve_queued_start:
            self._queued_start = False
            self._watch_start_requested = False
        self.reset_requested.emit()
        self.cancel_pending_startup_finish()
        if self._busy or self.protected():
            self._queued_reset = True
            self.status.setText(gettext(
                'Watcher reset accepted. It will continue when the active operation finishes.',
            ))
            self.status.show()
            return
        self._reset_requested = True
        self._submit(self.commands.reset_watcher, refresh_preferences=True)

    def can_checkpoint(self) -> bool:
        """Check whether this capture can safely pause for an ordinary restart.

        Returns:
            bool: The current photo and recorder owner supports a restart checkpoint.
        """
        return not self._busy and not self.protected() and self.commands.snapshot().can_checkpoint

    def checkpoint_restart(self, *, relaunch: bool = True) -> None:
        """Honor a shell exit or restart after checkpointing accepted work.

        Args:
            relaunch (bool): Start the selected desktop after a confirmed restart.
        Returns:
            None: Dispatch remains with the original worker until its safe pause.
        """
        self.cancel_pending_startup_finish()
        if self.can_checkpoint():
            self._submit(self.commands.checkpoint_restart)
            if self._busy:
                self._checkpoint_relaunch = relaunch

    def resume_checkpoint(self) -> None:
        """Start the exact paused recording once its persisted consent verifies.

        Returns:
            None: Retains the original workspace when authority is unavailable.
        """
        self.cancel_pending_startup_finish()
        self._submit(self.commands.resume_checkpoint)

    def resume_pending_finish(
        self, expected: StartupFinishCandidate | None = None,
    ) -> None:
        """Try the single exact ordinary persisted Finish on the command lane.

        Args:
            expected (StartupFinishCandidate | None): Exact profile-admitted
                binding, session and cutoff to preserve across I/O retries.

        Returns:
            None: Leaves ambiguous or retained work available to explicit Review.
        """
        if expected is not None:
            if (self._startup_resume_candidate is not None
                    and self._startup_resume_candidate != expected):
                return
            if (self._startup_resume_binding is not None
                    and self._startup_resume_binding != expected.binding):
                return
            self._startup_resume_candidate = expected
            self._startup_resume_binding = expected.binding
        if self.busy() or self.protected() or self.start_blocked():
            return
        if self._startup_retry_deadline is None:
            self._startup_retry_deadline = (
                time.monotonic() + FINISH_INSPECTION_WINDOW_SECONDS
            )
        intent = StartupFinishIntent(self._startup_resume_candidate)
        self._startup_finish_intent = intent
        expected_binding = self._startup_resume_binding

        def resume() -> StartupFinishAttempt:
            """Read startup state and preserve the command's admission result.

            Returns:
                StartupFinishAttempt: Exact binding and honest admission outcome.
            """
            try:
                attempt = self.commands.resume_pending_finish(
                    intent, expected_binding,
                )
            except OSError:
                return StartupFinishAttempt(expected_binding, False)
            except (RuntimeError, ValueError):
                return StartupFinishAttempt(expected_binding, False)
            if not isinstance(attempt, StartupFinishAttempt):
                return StartupFinishAttempt(expected_binding, False)
            return attempt

        self._submit(resume)

    def cancel_pending_startup_finish(self) -> None:
        """Withdraw automatic retry before an explicit capture transition.

        Returns:
            None: Fences unclaimed inspection and keeps any already admitted
                command observable until its real completion.
        """
        intent = self._startup_finish_intent
        if intent is not None and not intent.cancel():
            # Admission already belongs to this command. Observe its result,
            # but withdraw every later automatic retry.
            self._startup_retry_deadline = None
            self._startup_retry_at = None
            return
        self._startup_finish_intent = None
        self._startup_retry_deadline = None
        self._startup_retry_at = None
        self._startup_resume_binding = None
        self._startup_resume_candidate = None

    def accept_photos_start_intent(self) -> None:
        """Give the Photos Start priority over queued Watcher commands.

        Returns:
            None: Withdraws older unentered commands and any cancellable startup.
        """
        self.cancel_pending_startup_finish()
        self._queued_start = False
        self._queued_reset = False
        if self._watch_start_requested and self._busy:
            self.cancel_start()

    def defers_photos_start(self) -> bool:
        """Check whether a mutation already started on the Watcher command lane.

        Returns:
            bool: True while an entered reset or workspace mutation must settle.
        """
        return self._busy and not self._watch_start_requested

    def retry_context_cleanup(self) -> None:
        """Retry the existing temporary key closure after the capture stopped.

        Returns:
            None: Keeps the original server access owner through verification.
        """
        if not self.protected() and not self.busy():
            self._submit(self.commands.retry_context_cleanup)

    def review(self) -> None:
        """Open explicit review using the original queue and current target.

        Returns:
            None: Reads the live owner's committed evidence independently of
                the serialized mutation command lane.
        """
        self.cancel_pending_startup_finish()
        if self.commands.snapshot().alive:
            self._review_read_lane.submit(self._run_review_read)
        else:
            self._queue_available = False
            self._review_after_queue = True
            self._submit(self.commands.recover)

    def _run_review_read(
        self, cancelled: Event, publish: Callable[[ReviewReadResult], None],
    ) -> None:
        """Read the current passive review away from the serialized command lane.

        Args:
            cancelled (Event): Generation fence owned by the read lane.
            publish (Callable[[ReviewReadResult], None]): Current GUI result.
        Returns:
            None: Publishes only exact current review evidence or a safe status.
        """
        if cancelled.is_set():
            return
        result = self._read_review()
        if result is not None and not cancelled.is_set():
            publish(result)

    def _read_review(self) -> ReviewReadResult | None:
        """Decode a bounded local preview away from the event loop.

        Returns:
            ReviewReadResult | None: The immutable queue generation and owned pixels,
                a safe status caption, or None while the worker is starting.
        """
        review = self.commands.review()
        if review is None:
            return recovery_text(self.language, 'watch_recovery_clear')
        image = None
        if review.preview is not None:
            try:
                image, _geometry = decode_photo(review.preview, thumbnail=True)
            except ValueError:
                pass
        return replace(review, preview=None), image

    def _show_review_result(self, result: ReviewReadResult) -> None:
        """Present a passive review result without changing command ownership.

        Args:
            result (ReviewReadResult): Current exact review or safe status.
        Returns:
            None: Opens the dialog or updates its non-mutating status caption.
        """
        if isinstance(result, str):
            self.status.setText(gettext(result))
        else:
            self._show_review(*result)

    def _finish_review_read(self, failure: str) -> None:
        """Report review-read failure without releasing a command lane owner.

        Args:
            failure (str): Safe exception class or empty success.
        Returns:
            None: Shows an actionable review-read failure when needed.
        """
        if failure:
            self.status.setText(
                recovery_text(self.language, 'watch_recovery_snapshot_failed'),
            )

    def _apply_current_queue_detail(
        self, detail: dict[str, object], event: dict[str, object] | None = None,
    ) -> None:
        """Reject queued presentation from a retired Watcher generation.

        Args:
            detail (dict[str, object]): One replaceable queue presentation.
            event (dict[str, object] | None): Source mailbox event when known.
        Returns:
            None: Applies only current-worker status and avoids polling the
                same cached projection repeatedly.
        """
        worker = detail.get('worker')
        identity_reader = getattr(self.commands, 'watcher_worker_identity', None)
        if (worker is not None and callable(identity_reader)
                and identity_reader() != id(worker)):
            self._latest_queue_event_applied = event
            return
        self._apply_queue_detail(detail)
        self._latest_queue_event_applied = event

    def _apply_queue_detail(self, detail: dict[str, object]) -> None:
        """Update Watcher labels from a current owner or test projection.

        Args:
            detail (dict[str, object]): Current queue fields only.
        Returns:
            None: Updates queue status, passive review state and scan caption.
        """
        self._queue_available = True
        count = detail.get('queued_count')
        if type(count) is int:
            self._header_count = str(count)
        ignored = detail.get('ignored_at_startup', detail.get('ignored'))
        if type(ignored) is int and ignored >= 0:
            self._ignored_startup = str(ignored)
        scanned = detail.get('last_scan')
        if type(scanned) in (int, float) and scanned > 0:
            self._header_scan = time.strftime('%H:%M', time.localtime(scanned))
        self._queue_backpressure = (
            (type(count) is int and count > 0)
            or detail.get('state') in ('retry_wait', 'uncertain', 'auth_required', 'blocked')
            or bool(detail.get('reason'))
        )
        queue_state = detail.get('state')
        head_phase = detail.get('head_phase')
        self._queue_review_state = (
            queue_state
            if queue_state in (
                'uncertain', 'blocked', 'auth_required', 'missing',
            ) or queue_state == 'retry_wait' and head_phase in (
                'source', 'stability', 'preparation',
            ) or queue_state == 'stabilizing' and head_phase == 'stability'
            else ''
        )
        self._queue_dispatch_active = detail.get('dispatch_active') is True
        if detail.get('head_id'):
            if detail.get('photo_operation_retry') is True and queue_state == 'retry_wait':
                key = 'watch_photo_receipt_wait' if head_phase == 'photo_receipt' else 'watch_photo_will_resume'
                self._queue_head_reason = recovery_text(self.language, key)
            else:
                self._queue_head_reason = gettext(self.sanitize(str(detail.get('reason') or '')))
            self.head.setText(
                recovery_text(self.language, 'watch_queue_head').format(
                    sequence=detail.get('head_sequence'),
                    name=detail.get('head_file'),
                ),
            )
        else:
            self._queue_head_reason = ''
            self.head.clear()
        self._watch_details_base = (
            gettext('Ignored at startup: {value}').format(
                value=self._ignored_startup,
            ) + '   ' + gettext('Last scan: ') + self._header_scan
        )

    def _confirm(self, caption: str, detail: str) -> bool:
        """Require an explicit affirmative choice for a state-changing command.

        Args:
            caption (str): Localized action title.
            detail (str): Localized information about the exact effect.
        Returns:
            bool: The operator explicitly chose Yes.
        """
        return QMessageBox.question(
            self, caption, detail, QMessageBox.StandardButton.Yes | QMessageBox.StandardButton.No,
            QMessageBox.StandardButton.No,
        ) == QMessageBox.StandardButton.Yes

    def _submit(
        self, command: Callable[[], CaptureResult | None], *,
        dispatch: bool = False, allow_protected: bool = False,
        refresh_preferences: bool = False,
    ) -> None:
        """Run the next admitted operator command on one lane.

        Args:
            command (Callable[[], CaptureResult | None]): Profile-bound command.
            dispatch (bool): Present the result with the Flight OFP controls.
            allow_protected (bool): Allow exact current-worker Finish, Stop or
                passive review through unrelated shell activity.
            refresh_preferences (bool): Read the saved Flight preferences on
                this lane after a preference mutation, including a failure.
        Returns:
            None: The command runs off the UI thread, with no queued duplicate.
        """
        if self._busy:
            if self.isVisible():
                self.status.setText(gettext(
                    'Wait for the current Watcher operation to finish.',
                ))
            return
        if self.protected() and not allow_protected:
            if self.isVisible():
                reason = (
                    self.command_block_reason()
                    if self.command_block_reason is not None else None
                )
                self.status.setText(reason or gettext(
                    'Wait for the current operation to finish.',
                ))
            return
        self._busy = True
        self._dispatch_feedback = dispatch
        self._poll()

        def run(_cancelled: Event, publish: Callable[[CaptureResult], None]) -> None:
            """Deliver sanitized command results on the GUI thread.

            Args:
                _cancelled (Event): Lane lifetime fence.
                publish (Callable[[CaptureResult], None]): Queue one result.
            Returns:
                None: Publishes a result when available after command completion.
            """
            command_failure = ''
            try:
                result = command()
            except (OSError, RuntimeError, ValueError) as error:
                result = self.sanitize(str(error))
                command_failure = result
            if refresh_preferences:
                try:
                    preferences = FlightPreferences.load(self.root)
                except (OSError, RuntimeError, ValueError):
                    preferences = None
                publish(PreferenceMutationResult(preferences, command_failure))
                return
            if result is not None:
                publish(result)

        self._lane.submit(run)

    def _receive(self, result: CaptureResult) -> None:
        """Present a command result on the current GUI thread.

        Args:
            result (CaptureResult): Sanitized status, key-cleanup result, or exact recovery evidence.
        Returns:
            None: Updates status or opens one native review dialog.
        """
        if isinstance(result, PreferenceMutationResult):
            if result.preferences is not None:
                self._preferences = result.preferences
            self._restore_preferences()
            if result.command_failure:
                self.status.setText(gettext(result.command_failure))
            elif result.preferences is None:
                self.status.setText(recovery_text(self.language, 'watch_preferences_unverified'))
            return
        if isinstance(result, StartupFinishAttempt):
            if self._startup_finish_intent is None:
                return
            self._startup_finish_intent = None
            if result.binding is not None:
                self._startup_resume_binding = result.binding
            if (result.retry_io and not result.admitted
                    and self._startup_retry_deadline is not None):
                now = time.monotonic()
                if now < self._startup_retry_deadline:
                    self._startup_retry_at = min(
                        self._startup_retry_deadline,
                        now + FINISH_INSPECTION_RETRY_SECONDS,
                    )
                    self.status.setText(gettext(
                        'Will retry reading the saved Finish request.',
                    ))
                else:
                    self._startup_retry_deadline = None
                    self._startup_retry_at = None
                    self._startup_resume_binding = None
                    self._startup_resume_candidate = None
            else:
                self._startup_retry_deadline = None
                self._startup_retry_at = None
                self._startup_resume_binding = None
                self._startup_resume_candidate = None
        elif type(result) is bool:
            if result:
                self._legacy_revocation = None
                self.credentials_changed.emit()
        elif isinstance(result, str):
            if self._startup_finish_intent is not None:
                self._startup_finish_intent = None
                self._startup_retry_deadline = None
                self._startup_retry_at = None
                self._startup_resume_binding = None
                self._startup_resume_candidate = None
            self._review_after_queue = False
            label = self.dispatch_status if self._dispatch_feedback else self.status
            label.setText(gettext(result))
            if label is self.status:
                label.show()
            if self._dispatch_feedback:
                self.dispatch_status_changed.emit(gettext(result))
        elif isinstance(result, DispatchResult):
            key = 'simbrief_loaded' if result.saved else 'simbrief_ready'
            status_text = (
                tr(self.language, key) + ' · ' + gettext(result.caption)
            )
            self.dispatch_status.setText(status_text)
            self.dispatch_status_changed.emit(status_text)
            if result.saved:
                self.saved_dispatch_attached.emit()
        else:
            self._show_review(*result)

    def _show_review(self, review: CaptureReview, image: QImage | None) -> None:
        """Show only the decisions applicable to this exact generation.

        Args:
            review (CaptureReview): Pinned head identity and proven options.
            image (QImage | None): Bounded local preview of the pinned source.
        Returns:
            None: Opens a modal native dialog with explicit decision buttons.
        """
        if self._review_dialog is not None:
            self._review_dialog.raise_()
            return
        language = self.language
        title = recovery_text(language, 'watch_recovery_title')
        head = review.snapshot
        dialog = QDialog(self)
        dialog.setAttribute(Qt.WidgetAttribute.WA_DeleteOnClose)
        dialog.setObjectName('watchRecoveryReview')
        dialog.setWindowTitle(title)
        layout = QVBoxLayout(dialog)
        if head.review_blocked_by_earlier_upload:
            blocker = RaisedSurface(dialog, 'watchRecoveryPriorBlocker')
            blocker_layout = QVBoxLayout(blocker)
            blocker_label = QLabel(wrap_recovery_display_text(
                self.sanitize(sanitize_recovery_label(head.error)),
            ), blocker)
            blocker_label.setObjectName('watchRecoveryPriorBlockerText')
            blocker_label.setTextFormat(Qt.TextFormat.PlainText)
            blocker_label.setWordWrap(True)
            blocker_label.setMinimumWidth(0)
            blocker_label.setMinimumHeight(blocker_label.sizeHint().height())
            blocker_layout.addWidget(blocker_label)
            layout.addWidget(blocker)
        scroll = QScrollArea(dialog)
        scroll.setWidgetResizable(True)
        body = QWidget(scroll)
        evidence = QVBoxLayout(body)
        scroll.setWidget(body)
        layout.addWidget(scroll, stretch=1)
        text = recovery_text(language, 'watch_recovery_local').format(
            sequence=head.sequence, name=sanitize_recovery_label(Path(head.source_path).name),
            count=head.pending_count,
            target=sanitize_recovery_label(review.target_label or head.target_binding),
        )
        if not head.review_blocked_by_earlier_upload:
            text += '\n' + self.sanitize(sanitize_recovery_label(head.error))
        else:
            text += '\n' + recovery_text(
                language, 'watch_recovery_prior_identity',
            ).format(
                marker=head.prior_blocker_marker,
                name=sanitize_recovery_label(Path(head.prior_blocker_path).name),
                digest=head.prior_blocker_sha256,
                target=sanitize_recovery_label(head.prior_blocker_target_binding),
            )
        detail = QLabel(wrap_recovery_display_text(text))
        # Keep the complete prior item identity with the scrollable evidence;
        # the pinned blocker retains only the actionable reason.
        if head.review_blocked_by_earlier_upload:
            detail.setObjectName('watchRecoveryPriorIdentityText')
        detail.setTextFormat(Qt.TextFormat.PlainText)
        detail.setWordWrap(True)
        detail.setMinimumWidth(0)
        evidence.addWidget(detail)
        absent = recovery_text(language, 'watch_recovery_none')
        timestamp = lambda epoch: time.strftime(
            '%Y-%m-%d %H:%M:%S', time.localtime(epoch),
        ) if epoch else absent
        facts = QLabel(wrap_recovery_display_text(
            recovery_text(language, 'watch_recovery_file_details').format(
                modified=timestamp(head.captured_at), size=head.source_size,
                digest=head.sha256[:RECOVERY_DIGEST_PREFIX_CHARS],
                binding=sanitize_recovery_label(head.target_binding),
                confirmed=head.last_confirmed_sequence or absent,
                confirmed_at=timestamp(head.last_confirmed_at),
                progress=self.sanitize(sanitize_recovery_label(head.progress)) or absent,
                progress_at=timestamp(head.progress_at), phase=head.phase or head.state,
                http_status=head.http_status or absent,
                attempts=head.attempts,
                retry_at=timestamp(head.next_retry_at),
            ),
        ))
        facts.setTextFormat(Qt.TextFormat.PlainText)
        facts.setWordWrap(True)
        facts.setMinimumWidth(0)
        evidence.addWidget(facts)
        transport_active = getattr(head, 'transport_active', False)
        previews = QGridLayout()
        previews.setColumnStretch(0, 1)
        previews.setColumnStretch(1, 1)
        remote_caption = QLabel(recovery_text(
            language, 'watch_review_remote_wait'
            if transport_active else 'watch_recovery_loading',
        ))
        remote_caption.setObjectName('watchRecoveryRemoteCaption')
        local_caption = QLabel(recovery_text(
            language, 'watch_recovery_local_loaded' if image is not None
            else 'watch_recovery_local_unavailable',
        ))
        for column, label in enumerate((remote_caption, local_caption)):
            label.setWordWrap(True)
            label.setTextFormat(Qt.TextFormat.PlainText)
            label.setMinimumWidth(0)
            label.setSizePolicy(
                QSizePolicy.Policy.Preferred, QSizePolicy.Policy.Minimum,
            )
            label.setMinimumHeight(max(1, label.sizeHint().height()))
            previews.addWidget(label, 0, column)
        remote_image = QLabel()
        remote_image.setObjectName('watchRecoveryRemoteImage')
        remote_image.setAlignment(Qt.AlignmentFlag.AlignCenter)
        preview = QLabel()
        preview.setObjectName('watchRecoveryLocalImage')
        preview.setAlignment(Qt.AlignmentFlag.AlignCenter)
        if image is not None:
            preview.setPixmap(QPixmap.fromImage(image))
        previews.addWidget(remote_image, 1, 0)
        previews.addWidget(preview, 1, 1)
        evidence.addLayout(previews)
        evidence.addStretch()

        def decide(decision: CaptureDecision, caption: str) -> None:
            """Return the chosen decision together with the displayed evidence.

            Args:
                decision (CaptureDecision): Exact requested disposition.
                caption (str): Localized selected action.
            Returns:
                None: The coordinator revalidates source, context and generation.
            """
            warning = recovery_text(language, 'watch_recovery_approve_hint')
            if self._confirm(caption, warning if decision == 'approve' else caption):
                dialog.accept()
                self._submit(lambda: self.commands.decide(review, decision))

        recovery_intent_pending = getattr(
            head, 'recovery_intent_pending', False,
        )
        mutation_blocked = transport_active or self._busy
        if transport_active:
            detail.setText(detail.text() + '\n' + recovery_text(
                language, 'watch_recovery_transport_active',
            ))
        if recovery_intent_pending:
            detail.setText(detail.text() + '\n' + recovery_text(
                language, 'watch_recovery_auto_repair'
                if review.repairing else 'watch_recovery_intent_pending',
            ))
        elif self._busy:
            detail.setText(detail.text() + '\n' + recovery_text(
                language, 'watch_recovery_command_busy',
            ))
        options: tuple[tuple[CaptureDecision, str, bool], ...] = (
            ('repair', 'watch_recovery_retry_saved_decision',
             recovery_intent_pending and getattr(review, 'can_repair', False)
             and not mutation_blocked),
            ('receipt', 'watch_recovery_confirm', review.can_receipt and not mutation_blocked and not recovery_intent_pending),
            ('approve', 'watch_recovery_approve_upload', review.can_approve and image is not None and not mutation_blocked and not recovery_intent_pending),
            ('earlier', 'watch_recovery_review_earlier', head.review_blocked_by_earlier_upload and not mutation_blocked and not recovery_intent_pending),
            ('continue', 'watch_recovery_resume_pending', not mutation_blocked and not recovery_intent_pending and head.retained_stop and
             not head.review_blocked_by_earlier_upload and not (head.state == 'retry_wait'
             and head.phase == 'source') and head.state in (
                 'observed', 'stabilizing', 'preparing', 'inventory', 'retry_wait',
             )),
            ('skip', 'watch_recovery_skip',
             WatchRecoveryCoordinator.can_skip_head(head)
             and not mutation_blocked and not recovery_intent_pending),
        )
        for decision, key, enabled in options:
            if enabled:
                caption = recovery_text(language, key)
                button = ActionButton(caption, lambda d=decision, s=caption: decide(d, s))
                button.setObjectName(f'watchRecovery-{decision}')
                button.setAutoDefault(False)
                layout.addWidget(button)
        cancel = ActionButton(recovery_text(language, 'watch_recovery_cancel'), dialog.reject)
        cancel.setDefault(True)
        layout.addWidget(cancel)
        self._review_dialog = dialog
        self._review_remote_view = (remote_image, remote_caption)
        dialog.finished.connect(self._close_review)
        dialog.resize(OVERLAY_WIDTH_PX, OVERLAY_HEIGHT_PX)
        dialog.open()

        def load_remote(
            cancelled: Event, publish: Callable[[RemoteReviewResult], None],
        ) -> None:
            """Read and decode optional evidence without holding the decision lane.

            Args:
                cancelled (Event): Current dialog read lifetime.
                publish (Callable[[RemoteReviewResult], None]): Delivers bounded
                    image pixels and one localized evidence key.

            Returns:
                None: Releases the transport outcome independently of decisions.
            """
            try:
                remote = self.commands.review_remote(review, cancelled)
            except PermissionError:
                publish((None, 'watch_recovery_remote_auth'))
                return
            except FileNotFoundError:
                publish((None, 'watch_recovery_remote_missing'))
                return
            if cancelled.is_set():
                return
            if remote is None:
                publish((None, 'watch_recovery_remote_unavailable'))
                return
            body_bytes, kind = remote
            try:
                pixels, _geometry = decode_photo(body_bytes, thumbnail=True)
            except ValueError:
                publish((None, 'watch_recovery_remote_decode'))
                return
            publish((pixels, f'watch_recovery_remote_{kind}'))

        if not getattr(review.snapshot, 'transport_active', False):
            self._review_preview_lane.submit(load_remote)

    def _show_review_remote(self, result: RemoteReviewResult) -> None:
        """Present the current authorized comparison without changing actions.

        Args:
            result (RemoteReviewResult): Optional worker-decoded image and a
                fixed locale key that describes its evidence class.

        Returns:
            None: Updates the optional comparison side of the open dialog.
        """
        if self._review_remote_view is None:
            return
        target, caption = self._review_remote_view
        pixels, key = result
        caption.setText(recovery_text(self.language, key))
        if pixels is not None:
            target.setPixmap(QPixmap.fromImage(pixels))

    def _finish_review_preview(self, failure: str) -> None:
        """Offer a terminal caption if the optional remote read fails.

        Args:
            failure (str): Empty success or a bounded worker error class.

        Returns:
            None: Leaves the local preview and decision availability intact.
        """
        if failure:
            self._show_review_remote((None, 'watch_recovery_remote_transport'))

    def _close_review(self, _result: int) -> None:
        """Retire the matched review and its optional worker read.

        Args:
            _result (int): Qt dialog result already handled by its owner.

        Returns:
            None: Prevents late remote evidence from reaching another review.
        """
        self._review_preview_lane.cancel()
        self._review_remote_view = None
        self._review_dialog = None

    def _restore_preferences(self) -> None:
        """Reflect committed preferences without resubmitting them.

        Returns:
            None: Rechecks all current Flight switches.
        """
        pairs = ((self.record, self._preferences.recording),
                 (self.reports, self._preferences.reports),
                 *((button, code in self._preferences.languages) for code, button in self.editions.items()))
        for control, enabled in pairs:
            with QSignalBlocker(control):
                control.setChecked(enabled)

    def _load_preferences(
        self, cancelled: Event, publish: Callable[[FlightPreferences], None],
    ) -> None:
        """Read the exact saved choice without blocking the Qt owner.

        Args:
            cancelled (Event): Read-lane generation fence for this view.
            publish (Callable[[FlightPreferences], None]): Current-generation
                receiver for the immutable saved settings value.
        Returns:
            None: Publishes one verified snapshot unless the view was withdrawn.
        """
        if cancelled.is_set():
            return
        try:
            preferences = FlightPreferences.load(self.root)
        except (OSError, ValueError) as error:
            if not _is_transient_preference_read(error):
                raise
            if cancelled.wait(CAPTURE_PREFERENCES_RETRY_DELAY_SECONDS):
                return
            preferences = FlightPreferences.load(self.root)
            if preferences == FlightPreferences():
                try:
                    (self.root / 'preferences.json').lstat()
                except FileNotFoundError as missing:
                    raise ValueError(
                        'Flight preferences disappeared during verification.',
                    ) from missing
                except OSError as unavailable:
                    raise ValueError(
                        'Flight preferences need verification.',
                    ) from unavailable
        if not cancelled.is_set():
            publish(preferences)

    def _accept_loaded_preferences(self, preferences: FlightPreferences) -> None:
        """Adopt a read result only while this capture view still owns it.

        Args:
            preferences (FlightPreferences): Exact saved snapshot read for this
                capture view's workspace.
        Returns:
            None: Enables preference actions only after applying that snapshot.
        """
        if self._preferences_verified:
            return
        self._preferences = preferences
        self._preferences_verified = True
        self._restore_preferences()
        if self.status.text() == gettext('Loading Flight preferences…'):
            self.status.clear()
        self._poll()

    def _finish_preferences_load(self, failure: str) -> None:
        """Keep edits disabled when the saved choice cannot be verified.

        Args:
            failure (str): Read error category supplied by the bounded lane.
        Returns:
            None: Retains the provisional display and reports unavailable state.
        """
        if failure and not self._preferences_verified:
            self.status.setText(recovery_text(
                self.language, 'watch_preferences_unverified',
            ))
            self._poll()

    def _save_preferences(self, _checked: bool) -> None:
        """Publish the whole Flight choice through its current workspace owner.

        Args:
            _checked (bool): Native toggle signal for an individual choice.
        Returns:
            None: Commits accepted controls and current live acquisition gating.
        """
        if not self._preferences_verified:
            self._restore_preferences()
            return
        preferences = replace(
            self._preferences, recording=self.record.isChecked(), reports=self.reports.isChecked(),
            languages=tuple(code for code, choice in self.editions.items() if choice.isChecked()),
        )
        self._submit(
            lambda: self.commands.set_preferences(preferences),
            refresh_preferences=True,
        )

    def _finished(self, failure: str) -> None:
        """Release the command gate and refresh the accepted profile controls.

        Args:
            failure (str): Sanitized exception category or empty completion.
        Returns:
            None: Allows the next independent user operation.
        """
        relaunch, self._checkpoint_relaunch = self._checkpoint_relaunch, None
        if failure and self._startup_finish_intent is not None:
            self._startup_finish_intent = None
            self._startup_retry_deadline = None
            self._startup_retry_at = None
            self._startup_resume_binding = None
            self._startup_resume_candidate = None
        self._busy = False
        self._watch_start_requested = False
        self._watch_start_cancel_requested = False
        if failure:
            label = self.dispatch_status if self._dispatch_feedback else self.status
            message = recovery_text(self.language, 'watch_recovery_decision_unexpected')
            label.setText(message)
            if self._dispatch_feedback:
                self.dispatch_status_changed.emit(message)
        self._dispatch_feedback = False
        state = self.commands.snapshot()
        if (self._progress_dialog is not None and self._progress_dialog.isVisible()
                and self._retained_only(state)):
            self._withdraw_retained_summary()
            self._retained_summary = None
            self._retained_summary_failure = False
        if not state.alive and not self.protected():
            self.commands.close()
        self._poll()
        if relaunch is not None and state.restart_saved and not state.alive:
            self.restart_ready.emit(relaunch)
        if self._reset_requested:
            self._reset_requested = False
            if state.phase == 'reset':
                self.reset_finished.emit()

    def _poll(self) -> None:
        """Render ordered events and scalar live state without network I/O.

        Returns:
            None: Updates responsive buttons, phase, queue and Flight controls.
        """
        self._sync_presence_demand()
        preference = getattr(self.commands, 'utc_preference', None)
        if isinstance(preference, UtcPreference):
            preference.poll()
        for lane in (
            self._lane, self._folder_inspection_lane,
            self._retained_summary_lane, self._review_preview_lane,
            self._review_read_lane,
        ):
            lane.observe()
        health_provider = getattr(self.commands, 'watcher_health', None)
        if callable(health_provider):
            health = health_provider()
            self._watcher_health = (
                health if isinstance(health, WatchHealthSnapshot) else None
            )
        for _ in range(CAPTURE_UI_EVENT_BATCH):
            try:
                event = self.commands.events.get_nowait()
            except Empty:
                break
            if isinstance(event, tuple):
                level, message = event
                safe = self.sanitize(message)
                if message != UTC_PREFERENCE_RETRY_MESSAGE:
                    self.status.setText(gettext(safe))
                    self.status.show()
                self.activity.emit(level, safe)
            elif event.get('kind') == 'api_key_revoked':
                payload = event.get('payload')
                operation = payload.get('operation') if isinstance(payload, dict) else None
                if isinstance(operation, FinalizationWorker):
                    self._legacy_revocation = operation
                    self._awaiting_revocation_cleanup = True
            elif event.get('kind') == 'watch_queue':
                detail = event.get('payload')
                if isinstance(detail, dict):
                    self._apply_current_queue_detail(detail, event)
            elif event.get('kind') == 'watch_stop_retained':
                payload = event.get('payload')
                if isinstance(payload, dict) and payload.get('worker') is getattr(
                    self.commands, 'worker', None,
                ):
                    failed = bool(payload.get('error'))
                    message = gettext(
                        'Pending uploads could not be retained safely.'
                        if failed else
                        'Watcher stop saved; pending uploads were retained.',
                    )
                    self.status.setText(message)
                    self.activity.emit('warning' if failed else 'success', message)
        latest = getattr(self.commands.events, 'latest_watch_queue_event', None)
        if (isinstance(latest, dict)
                and latest is not self._latest_queue_event_applied):
            detail = latest.get('payload')
            if isinstance(detail, dict):
                self._apply_current_queue_detail(detail, latest)
        if not self._busy:
            if self._awaiting_revocation_cleanup:
                self.retry_legacy_revocation_cleanup()
            unprotected = not self.protected()
            self.commands.reconcile_workers(
                retire_context=unprotected, start_utc=unprotected,
            )
        startup_now = time.monotonic()
        if (self._startup_retry_deadline is not None
                and startup_now >= self._startup_retry_deadline):
            self.cancel_pending_startup_finish()
        elif (self._startup_retry_at is not None
                and startup_now >= self._startup_retry_at
                and not self._busy and not self.protected()
                and not self.start_blocked()):
            self._startup_retry_at = None
            self.resume_pending_finish()
        if self._queued_reset and not self._busy and not self.protected():
            self._queued_reset = False
            self.resume_reset(preserve_queued_start=True)
            return
        state = self.commands.snapshot()
        if (self._queued_start and not self._busy
                and not self.protected() and not self.start_blocked()
                and capture_start_action_visible(state)):
            self._queued_start = False
            self.start()
            return
        lifecycle_provider = getattr(self.commands, 'lifecycle_snapshot', None)
        lifecycle = lifecycle_provider() if callable(lifecycle_provider) else None
        retained_stop_pending = bool(
            lifecycle is not None
            and getattr(lifecycle, 'retained_stop_requested', False) is True
            and getattr(lifecycle, 'retained_stop_durable', False) is not True
            and not getattr(lifecycle, 'retained_stop_error', '')
        )
        health = self._watcher_health
        recovery_state = health.recovery_state if health is not None else None
        recovery_label = ''
        if health is not None and recovery_state:
            recovering_discovery = health.recovery_owner == 'producer'
            prefix = 'watch_recovery_' if recovering_discovery else 'watch_queue_recovery_'
            recovery_label = prefix + recovery_state
        queue_count = gettext('Pending uploads: {count}').format(
            count=self._header_count,
        )
        if self.queue_count.text() != queue_count:
            self.queue_count.setText(queue_count)
        queue_reason = ''
        if health is not None and health.status in {'waiting', 'stalled', 'blocked'}:
            if recovery_label and health.reason_id in {
                'producer_failed', 'producer_no_progress',
                'journal_unavailable', 'consumer_no_progress',
            }:
                queue_reason = recovery_text(
                    self.language,
                    'watch_recovery_retrying_detail' if recovery_state == 'retrying'
                    else recovery_label + '_detail',
                )
            else:
                queue_reason = recovery_text(
                    self.language, 'watch_health_reason_' + health.reason_id,
                )
        elif self._queue_review_state == 'uncertain':
            queue_reason = recovery_text(self.language, 'watch_needs_attention')
        elif self._queue_review_state:
            queue_reason = self._queue_head_reason or tr(self.language, 'phase_error')
        elif state.error:
            queue_reason = tr(self.language, 'phase_error')
        if self.queue_reason.text() != queue_reason:
            self.queue_reason.setText(queue_reason)
        self.queue_reason.setVisible(bool(queue_reason))
        watch_details = self._watch_details_base
        if self.watch_details.text() != watch_details:
            self.watch_details.setText(watch_details)
        watcher_starting = self._watch_start_requested or state.watcher_starting
        start_available = (
            capture_start_action_visible(state) and not self._watch_start_requested
        )
        if state.dispatch_route != self._reported_dispatch_route:
            self._reported_dispatch_route = state.dispatch_route
            self.simbrief_route_changed.emit(state.dispatch_route)
        start_caption = (
            gettext('Starting Watcher…') if watcher_starting
            else gettext('Start Watcher')
        )
        if self.start_button.text() != start_caption:
            self.start_button.setText(start_caption)
            self.start_button.setAccessibleName(start_caption)
        self.watcher_start_progress.setVisible(watcher_starting)
        self.cancel_start_button.setVisible(watcher_starting)
        if not self._watch_start_cancel_requested:
            self.cancel_start_button.setEnabled(watcher_starting)
        if state.watcher_worker_active != self._reported_watcher_activity:
            self._reported_watcher_activity = state.watcher_worker_active
            self.watcher_activity_changed.emit(self._reported_watcher_activity)
        if state.capture_target != self._capture_target:
            self._capture_target = state.capture_target
            self.capture_target_changed.emit(self._capture_target)
        if state.phase in ('completed', 'closed', 'reset'):
            self._pending = state.more_retained
            if state.phase in ('closed', 'reset'):
                self.head.clear()
        elif state.error or state.more_retained or state.resume_available:
            self._pending = True
        if state.alive:
            self._was_alive = True
        elif self._was_alive and not self._busy and not self.protected():
            self._was_alive = False
            self.commands.close()
            self.finished.emit()
        if self._review_after_queue and not self._busy and (self._queue_available or not state.alive):
            self._review_after_queue = False
            if state.alive:
                self._review_read_lane.submit(self._run_review_read)
            else:
                self._submit(self.commands.recover)
        busy = self._busy or state.alive
        if not state.alive:
            self._queue_backpressure = False
            self._queue_review_state = ''
            self._queue_head_reason = ''
            self._queue_dispatch_active = False
        if self._reported_queue_waiting != self._queue_backpressure:
            self._reported_queue_waiting = self._queue_backpressure
            self.queue_waiting.emit(self._queue_backpressure)
        if self._reported_busy != busy:
            self._reported_busy = busy
            self.busy_changed.emit(busy)
        import_admission = capture_blocks_import_admission(state, self._busy)
        if self._reported_import_admission != import_admission:
            self._reported_import_admission = import_admission
            self.import_admission_changed.emit(import_admission)
        permitted = not self._busy and not self.protected()
        utc_save_pending = (
            isinstance(preference, UtcPreference) and preference.pending
        )
        worker_permitted = not self._busy
        stage = ('finishing' if state.finishing else 'running' if state.capturing
                 else 'starting' if self._busy else 'pending' if self._pending else 'stopped')
        header = (self._header_count, self._header_scan, stage, permitted and state.capturing)
        if self._header_state != header:
            self._header_state = header
            self.header_changed.emit(*header)
        review_visible = self._pending or (
            state.alive and (health is None or health.pending_count > 0
                             or retained_stop_pending)
        )
        controls = (
            state, permitted, self._pending, utc_save_pending,
            self._preferences_verified,
            self._linked_upload_selection_known, self._linked_upload_selected,
            self._queue_review_state, self._queue_dispatch_active,
            retained_stop_pending, recovery_label, review_visible,
            getattr(lifecycle, 'retained_stop_durable', False),
            getattr(lifecycle, 'retained_stop_error', ''),
            getattr(lifecycle, 'physical_transport_active', None),
        )
        self._notify_import_actions(state, permitted)
        if self._rendered_controls == controls:
            self._refresh_progress_dialog(state)
            return
        self._rendered_controls = controls
        if self._utc_sync_enabled != state.utc_enabled:
            self._utc_sync_enabled = state.utc_enabled
            self._set_utc_toggle(state.utc_enabled)
        self.utc_toggle.setEnabled(
            (permitted and not state.finishing) or self._utc_sync_enabled,
        )
        telemetry_caption = self._telemetry_caption(state.telemetry)
        if self.flight_preview.text() != telemetry_caption:
            self.flight_preview.setText(telemetry_caption)
        utc_caption = (
            gettext('UTC preference save pending') if utc_save_pending
            else utc_status_caption(state.utc)
        )
        if self.utc_status.text() != utc_caption:
            self.utc_status.setText(utc_caption)
        self._utc_status_active = utc_save_pending or (
            bool(state.utc) and state.utc != 'UTC sync stopped'
        )
        self.utc_status.setVisible(
            bool(self._flight_context) and self._utc_status_active,
        )
        if watcher_starting:
            watcher_status = gettext('Starting Watcher…')
        elif state.capturing:
            watcher_status = recovery_text(self.language, recovery_label or 'watch_active')
            if state.recording:
                watcher_status += ' · ' + gettext('● REC')
        elif state.finishing:
            watcher_status = tr(self.language, 'phase_' + state.phase)
        elif state.recording:
            watcher_status = gettext('● REC')
        elif state.phase == 'closed':
            watcher_status = recovery_text(self.language, 'watch_recovery_closed')
        elif state.phase == 'reset':
            watcher_status = gettext('Watcher reset complete. Choose a connection and folder to start.')
        elif self._pending:
            watcher_status = recovery_text(self.language, 'capture_recovery_paused')
        else:
            watcher_status = gettext('Watcher stopped')
        if lifecycle is not None and getattr(
            lifecycle, 'retained_stop_requested', False,
        ) is True:
            retained_error = getattr(lifecycle, 'retained_stop_error', '')
            if retained_error:
                watcher_status = gettext(
                    'Pending uploads could not be retained safely.',
                )
            elif getattr(lifecycle, 'retained_stop_durable', False) is True:
                if getattr(lifecycle, 'physical_transport_active', None) is True:
                    watcher_status = gettext(
                        'Watcher stop saved; an in-flight upload is still finishing.',
                    )
                else:
                    watcher_status = gettext(
                        'Watcher stop saved; pending uploads were retained.',
                    )
            elif getattr(lifecycle, 'retained_stop_publishing', False) is True:
                watcher_status = gettext(
                    'Saving the Watcher stop; pending uploads remain protected.',
                )
        if self.watcher_state.text() != watcher_status:
            self.watcher_state.setText(watcher_status)
        retained_only = self._retained_only(state)
        self.flight_preview.setVisible(not retained_only)
        self.start_button.setEnabled(start_available)
        self.retry_access_button.setVisible(state.context_cleanup_failed)
        self.retry_access_button.setEnabled(permitted and not state.alive)
        self.retry_revocation_button.setVisible(state.revocation_cleanup_pending)
        self.retry_revocation_button.setEnabled(
            permitted and not state.finishing and self._legacy_revocation is not None,
        )
        self.finish_button.setEnabled(worker_permitted and not state.finishing and (state.alive or self._pending))
        abandon_visible = bool(
            state.abandon_cleanup_pending
            or (state.legacy_mode or state.linked_mode)
            and (state.capturing or state.watcher_starting)
            and not state.finishing
        )
        self.abandon_button.setVisible(abandon_visible)
        self.abandon_button.setEnabled(
            permitted and not state.watcher_starting and not state.finishing
            and (state.capturing or state.abandon_cleanup_pending),
        )
        self.abandon_button.setText(
            gettext('Retry') if state.abandon_cleanup_pending
            else tr(self.language, 'abandon'),
        )
        self.interrupt_button.setEnabled(
            worker_permitted and state.interrupt_available
            and not retained_stop_pending,
        )
        self.finish_button.setVisible(state.alive or self._pending)
        self.interrupt_button.setVisible(state.interrupt_available)
        self.refresh_button.setEnabled(permitted and state.capturing)
        self.review_button.setEnabled(
            review_visible and (state.alive or worker_permitted),
        )
        self.review_button.setToolTip(self._health_tooltip())
        self.status.setToolTip(self._health_tooltip())
        self.review_button.setVisible(review_visible)
        self._refresh_action_visibility(state)
        self.close_button.setVisible(self._pending)
        self.close_button.setEnabled(permitted and not state.alive)
        self._recovery_row.setVisible(
            self._pending or state.context_cleanup_failed
            or state.revocation_cleanup_pending,
        )
        self.reset_button.setEnabled(self._preferences_verified)
        self.start_button.setVisible(start_available)
        self.resume_button.setVisible(state.resume_available)
        self.resume_button.setEnabled(permitted and not state.alive)
        if state.resume_available:
            self.review_button.setEnabled(False)
            self.finish_button.setEnabled(False)
        for choice in (self.record, self.reports, *self.editions.values()):
            choice.setEnabled(
                self._preferences_verified and permitted and not state.finishing,
            )
        simbrief_caption = (
            tr(self.language, 'simbrief_loading_short')
            if self._dispatch_feedback and self._busy
            else tr(self.language, 'simbrief_unload')
            if state.dispatch_route
            else tr(self.language, 'simbrief_load')
        )
        if self.simbrief_button.text() != simbrief_caption:
            self.simbrief_button.setText(simbrief_caption)
        watcher_simbrief_caption = (
            tr(self.language, 'simbrief_loading_short')
            if self._dispatch_feedback and self._busy
            else tr(self.language, 'simbrief_load_quick')
        )
        if self.watcher_simbrief_button.text() != watcher_simbrief_caption:
            self.watcher_simbrief_button.setText(watcher_simbrief_caption)
        self.watcher_simbrief_button.setEnabled(
            permitted and not state.finishing,
        )
        self.simbrief_button.setEnabled(permitted and not state.finishing)
        self.simbrief_identity_button.setEnabled(permitted and not state.finishing)
        self.attach_dispatch_button.setEnabled(permitted and not state.finishing)
        details: list[str] = []
        if state.error:
            details.append(gettext(self.sanitize(state.error)))
        if state.dispatch_route:
            details.append(state.dispatch_route)
        if details:
            self.status.setText(' · '.join(details))
        # Empty notices leave room for the recording controls and deletion warning.
        for label in (self.status, self.head):
            label.setVisible(bool(label.text()))
        self.instrument.setText(telemetry_caption)
        self._refresh_progress_dialog(state)
        if self._progress_dialog is not None and self._progress_dialog.isVisible():
            if retained_only:
                self._request_retained_summary(state)
            else:
                self._retained_summary_lane.cancel()
                self._retained_summary_requested = False

    def close_view(self) -> None:
        """Stop UI work and release the idle Flight workspace lease.

        Returns:
            None: Retires the capture view before the application exits.
        """
        self.cancel_pending_startup_finish()
        self._timer.stop()
        if self._presence is not None:
            self._presence.set_active(False)
        self.flight.hide()
        if self._review_dialog is not None:
            self._review_dialog.reject()
        if self._progress_dialog is not None:
            self._progress_dialog.hide()
        self._progress_previous_focus = None
        if self._progress_container is not None:
            self._progress_container.removeEventFilter(self)
            self._progress_container = None
        self._folder_inspection_lane.close()
        self._retained_summary_lane.close()
        self._review_preview_lane.close()
        self._review_read_lane.close()
        self._preferences_lane.close()
        self._lane.close()
        if not self.busy():
            self.commands.close()
