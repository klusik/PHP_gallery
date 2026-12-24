# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_backend.py
# Module Type: Hosted Qt widget regressions
# Purpose: Verify native Qt scenes, Settings, Watcher recovery and startup readiness.
# Responsibilities: Exercise async Settings commits and isolated persistence;
#   hold the real Qt loop through Watcher/FlightRecorder recovery; measure
#   repeated Photos retry and view lifecycle ownership.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Exercise the supported Qt paths through canonical WinApp discovery."""

import base64
import ctypes
import faulthandler
import gc
import http.server
import json
from contextlib import ExitStack
from dataclasses import replace
from hashlib import sha256
from io import BytesIO
from math import ceil, floor
import os
from pathlib import Path
from queue import Empty, Queue
import socket
import subprocess
import sys
import tempfile
import threading
import traceback
from threading import Event
import time
from types import SimpleNamespace
from typing import Callable, Literal
import unittest
from unittest import mock
from urllib.parse import parse_qs
from datetime import datetime, timedelta, timezone

from PIL import Image, ImageDraw

from native_qt_fixture import NativeQtTestCase, linux_qt_case_isolation_enabled
from qualify_loopback_authority import (
    FIXTURE_ACCESS_LIFETIME_SECONDS, FIXTURE_ADMIN_ID,
    FIXTURE_CALLBACK_WAIT_SECONDS, FIXTURE_GALLERY_ID,
    FIXTURE_OPERATION_TIMEOUT_SECONDS, FIXTURE_REFRESH_LIFETIME_SECONDS,
    LoopbackLinkingAuthority,
)
from test_loopback_linked_switch_fixture import _MemoryCredentialStore
from uploader import (
    diagnostics as diagnostics_module,
    discovery as watch_discovery, linking as app_linking,
    flight_workflow, simconnect_location as SIM,
)
from uploader import launcher as launcher_module
from uploader.watcher import desktop as watcher_desktop
from uploader.watcher import state as watcher_state
from uploader.watcher import runtime as watcher_runtime
from uploader.watcher import utc_preference as watcher_utc_preference
from uploader.watcher.workers import watcher as watcher_worker
from uploader.linking import LinkedMediaDetails
from uploader.watcher.capture_session import (
    CaptureEvent, CaptureReview, CaptureStatus, StartupFinishAttempt, StartupFinishCandidate,
)
from uploader.config import BYTES_PER_GIB, save_ui_language
from uploader.credential_store import CredentialStoreUnavailable, NativeCredentialStore
from uploader.desktop_connection import (
    ConnectionActions, ConnectionTestResult, DependencyActions, DesktopLinkedSite,
    LinkedRecoveryActions,
    RuntimeSettings, RuntimeValues, StartupRegistrationFailure,
)
from uploader.flight_data import FlightAnalysis, FlightSample
from uploader.flight_jobs import FlightPreferences, ImportBindings, REPORT_LANGUAGES, SessionPlan, WatcherContinuation, WorkspaceLease
from uploader.flight_render import ReportMaps, ReportRenderer
from uploader.flight_report_translations import recovery_text, tr
from uploader import flight_recorder as flight_recorder_module
from uploader.flight_recorder import FlightRecorder
from uploader.flight_simbrief import DispatchPlan, load_dispatch
from uploader.flight_workflow import FinalizationWorker
from uploader.gallery_image_policy import (
    MEDIA_HTTP_BATCH_INITIAL_SIZE, MEDIA_SLIDESHOW_DEFAULT_SECONDS,
    MEDIA_THUMBNAIL_MEMORY_FRESH_SECONDS, MEDIA_THUMBNAIL_SIZE,
)
from uploader.gallery_preload import GalleryPreloadWorker, probe_gallery_cache_status
from uploader.gallery_view_preferences import (
    load_gallery_card_format, load_gallery_folder_split, load_gallery_photo_order,
    load_photos_tree_preferences, photos_account_tree_path, save_gallery_card_format,
    save_gallery_photo_order,
    save_photos_tree_preferences,
)
from uploader.gui_backend_profile import GuiProfileWork, inspect_gui_profile_work
from uploader.import_commands import ImportActions, ImportCompletion, ImportSource
from uploader.import_ui_snapshot import (
    ImportHistorySummary, ImportItemView, ImportProgressCounts,
    ImportProgressSnapshot, new_worker_generation,
)
from uploader.linked_create import BoundCreateReceipt
from uploader.linked_upload import LinkedUploadTarget, UploadPipelineLease
from uploader.localization import configure_language, current_language, gettext
from uploader.media import MediaCapability
from uploader.models import ActivityEvent, ImportItem, ImportJob, ImportPlan, JsonValue
from uploader.offline_linking import (
    OfflineBinding, OfflineRefreshPending, load_offline_binding, offline_binding_path,
    save_offline_binding, store_approved_refresh,
)
from uploader.self_update import ReleaseAsset
from uploader.state_store import (
    ActivityWriter, JobStateStore, atomic_write_json, load_recent_gallery_addresses,
    save_recent_gallery_addresses,
)
from uploader.ui_icons import render_smooth_icon, render_toggle_switch
from uploader.ui_layout import (
    LINKING_ADDRESS_PANEL_WIDTH, OVERLAY_HEIGHT_PX, OVERLAY_WIDTH_PX,
    PHOTOS_TREE_WIDTH, SHELL_RAIL_GAP,
    UI_LAYOUT_INFO_WIDTH_BOUNDS, UI_LAYOUT_VIEWER_MINIMUM_WIDTH,
)
from uploader.upload_mode import ModeRecord
from uploader.watcher.recovery import WatchRecoverySnapshot
from uploader.watcher.health import (
    WatchHealthFacts, WatchHealthSnapshot, project_watch_health,
)
from uploader.watcher.profile import WatcherProfile
from uploader.watcher.queue import WatchQueueStore, observe_watch_source
from uploader.imports.manual_upload import ManualUploadThread
from uploader.mode_coordinator import GuiModeOwner
from uploader.watcher.state import MAX_UPLOAD_WORKERS
from test_simconnect import FakeSimConnectDLL, NativeFunction, packet_header
from uploader import simconnect_time as UTC

MAIN = SimpleNamespace(
    APP_VERSION=watcher_runtime.APP_VERSION,
    ConfigStore=watcher_state.ConfigStore,
    DesktopCapture=watcher_desktop.DesktopCapture,
    GuiModeOwner=GuiModeOwner,
    JobStateStore=JobStateStore,
    MIN_STABLE_SECONDS=watcher_state.MIN_STABLE_SECONDS,
    ManualUploadThread=ManualUploadThread,
    WatchQueueStore=WatchQueueStore,
    WatcherConfig=watcher_state.WatcherConfig,
    WatcherProfile=WatcherProfile,
    WatcherThread=watcher_worker.WatcherThread,
    atomic_write_json=atomic_write_json,
    desktop_import_actions=launcher_module.desktop_import_actions,
)


class FakeTimeDLL(FakeSimConnectDLL):
    """Provide the UTC native packets needed by Qt capture regressions.

    Returns:
        None: Extends the Tk-free SimConnect double with UTC state and events.
    """

    def __init__(self, generation: int = 2024, apply: bool = True) -> None:
        """Choose an SDK identity and whether setters apply their changes.

        Args:
            generation (int): Supported simulator identity.
            apply (bool): Whether the final ordered date/time setter applies.
        Returns:
            None: Creates deterministic state and native export callbacks.
        """
        super().__init__(generation=generation, camera_exports=False)
        self.host = datetime(2026, 10, 16, 20, 40, tzinfo=timezone.utc)
        self.utc = self.host + timedelta(hours=4)
        self.apply = apply
        self.rate = 1.0
        self.view = 2.0
        self.sent_values: list[tuple[int, int]] = []
        self.parts = list(UTC.utc_event_values(self.utc))
        self.setter_exception = False
        self.mapping_exception = False
        self.foreign_reply = False
        self.truncated = False
        self.abs_override: float | None = None
        self.read_count = 0
        for name, function in {
            'SubscribeToSystemEvent': self.subscribe,
            'RequestSystemState': self.system_state,
            'MapClientEventToSimEvent': self.map_event,
            'TransmitClientEvent': self.transmit,
        }.items():
            setattr(self, 'SimConnect_' + name, NativeFunction(function))

    def event(self, event_id: int, value: int) -> None:
        """Queue one complete Sim or Pause_EX1 packet.

        Args:
            event_id (int): UTC client's subscribed event identifier.
            value (int): Running bit or pause flags.
        Returns:
            None: Appends one complete native response.
        """
        packet = packet_header(UTC._SystemEvent(), UTC.RECV_EVENT)
        packet.uEventID = event_id
        packet.dwData = value
        self.packets.append((packet, ctypes.sizeof(packet)))

    def subscribe(self, _handle: ctypes.c_void_p, event_id: int, name: bytes) -> int:
        """Supply the SDK's immediate Sim and Pause_EX1 state notifications.

        Args:
            _handle (ctypes.c_void_p): Unused synthetic handle.
            event_id (int): Client's requested event identifier.
            name (bytes): Requested system event name.
        Returns:
            int: Successful result with its state packet queued.
        """
        self.send('subscribe', (event_id, name))
        if name in (b'Sim', b'Pause_EX1'):
            self.event(event_id, int(name == b'Sim'))
        return 0

    def system_state(self, _handle: ctypes.c_void_p, request_id: int, name: bytes) -> int:
        """Queue a correlated initial FlightLoaded state response.

        Args:
            _handle (ctypes.c_void_p): Unused synthetic handle.
            request_id (int): Correlated state request identifier.
            name (bytes): Requested simulator state name.
        Returns:
            int: Successful result with a full state packet queued.
        """
        self.send('system_state', (request_id, name))
        packet = packet_header(UTC._SystemState(), UTC.RECV_SYSTEM_STATE)
        packet.dwRequestID = request_id
        packet.szString = b'synthetic-flight.FLT'
        self.packets.append((packet, ctypes.sizeof(packet)))
        return 0

    def map_event(self, _handle: ctypes.c_void_p, event_id: int, name: bytes) -> int:
        """Record setter mapping and queue a modeled async rejection if selected.

        Args:
            _handle (ctypes.c_void_p): Unused synthetic handle.
            event_id (int): Client's mapped setter identifier.
            name (bytes): Requested event name.
        Returns:
            int: Successful mapping HRESULT.
        """
        self.send('map', (event_id, name))
        if self.mapping_exception:
            packet = self.exception_packet(self.last_send, exception=3)
            self.packets.append((packet, ctypes.sizeof(packet)))
        return 0

    def transmit(self, *arguments: int | ctypes.c_void_p) -> int:
        """Apply the four ordered date/time setter values to synthetic state.

        Args:
            *arguments (int | ctypes.c_void_p): Native transmit arguments.
        Returns:
            int: Successful result; configured ignored/rejected writes stay visible.
        """
        self.send('transmit', arguments)
        event_id, value = int(arguments[2]), int(arguments[3])
        self.sent_values.append((event_id, value))
        if self.setter_exception:
            packet = self.exception_packet(self.last_send, exception=3)
            self.packets.append((packet, ctypes.sizeof(packet)))
            return 0
        index = event_id - UTC.UTC_FIRST_SET_EVENT
        self.parts[index] = value
        if index == len(UTC.UTC_SET_EVENTS) - 1 and self.apply:
            year, ordinal, hour, minute = self.parts
            self.utc = datetime(year, 1, 1, tzinfo=timezone.utc) + timedelta(
                days=ordinal - 1, hours=hour, minutes=minute,
            )
        return 0

    def request_aircraft(self, *arguments: int | ctypes.c_void_p) -> int:
        """Return three clock/state FLOAT64s in a correlated wire packet.

        Args:
            *arguments (int | ctypes.c_void_p): Native request parameters.
        Returns:
            int: Successful result with an independent packet queued.
        """
        self.send('time_read', arguments)
        self.read_count += 1
        packet = packet_header(UTC._TimeData(), SIM.SIMCONNECT_RECV_ID_SIMOBJECT_DATA)
        packet.dwRequestID = int(arguments[1]) + int(self.foreign_reply)
        packet.dwDefineID = int(arguments[2])
        packet.dwObjectID = 7
        packet.dwentrynumber = 1
        packet.dwoutof = 1
        packet.dwDefineCount = 3
        packet.absolute = (
            (self.utc - UTC.UTC_EPOCH).total_seconds()
            if self.abs_override is None else self.abs_override
        )
        packet.rate = self.rate
        packet.camera = self.view
        self.packets.append((packet, ctypes.sizeof(packet) - int(self.truncated)))
        return 0

QT_LOAD_ERROR: ImportError | OSError | None = None
try:
    from PySide6.QtCore import (
        QEvent, QEventLoop, QModelIndex, QObject, QPoint, QPointF, QRect, QSize, Qt, QTimer,
    )
    from PySide6.QtGui import (
        QAccessible, QColor, QContextMenuEvent, QHelpEvent, QIcon, QImage, QPainter,
        QWheelEvent,
    )
    from PySide6.QtQml import QQmlError
    from PySide6.QtTest import QSignalSpy, QTest
    from PySide6.QtWidgets import (
        QApplication, QCheckBox, QComboBox, QDialog, QFileDialog, QFrame, QInputDialog, QLabel, QScrollArea,
        QLineEdit, QMessageBox, QPushButton, QTreeView, QTreeWidget, QTreeWidgetItem,
        QSplitter, QSystemTrayIcon, QToolTip, QWidget,
    )
    from PySide6.QtQuick import QQuickItem
    from shiboken6 import Shiboken, isValid
    from uploader.qt_application import (
        QT_WINDOW_MINIMUM, QtProfileRecovery, QtWindow, RecoveredQtStartupWork,
        _recover_startup_work, run_qt,
    )
    from uploader.qt_gallery_playback import GalleryPlayback
    from uploader.qt_capture import (
        CAPTURE_WORKSPACE_MAX_WIDTH_PX, QtCapture, WATCHER_START_PROGRESS_RANGE,
        capture_blocks_import_admission, capture_start_action_visible,
    )
    from uploader.qt_ai import (
        AI_ACTION_MIN_HEIGHT_PX, LinkedAiModeRefusal, QtAiWorker,
    )
    from uploader.linking import (
        CALLBACK_LIFETIME_SECONDS, GALLERIES_SCOPE,
        ROLLING_GALLERIES_SCOPE, ROLLING_UPLOAD_SCOPE, UPLOAD_SCOPE,
        LinkedGallery, LinkedGalleryEditSnapshot, LinkedIdentity, LinkedMediaPage,
        LinkedPhoto, LinkedPresentation, LinkedTrack, LinkingError, LinkingResponseError,
        LinkingSession,
        LinkingThumbnailProofChanged, MediaReadTimings,
        ThumbnailBatchWitness, ThumbnailPublication,
    )
    from uploader.qt_photos import (
        LinkedPhotos, PHOTO_TREE_MARKER_SIZE, QtGalleryCacheProbe,
    )
    from uploader.qt_import import PreparedImport, QtImport
    from uploader.qt_read_lane import QtReadLane, ReadCancelled, _ReadEvent
    from uploader.qt_operator_views import (
        ACTIVITY_EVENT_COLUMN_WIDTHS, ActivityPage, OperatorPage, OperatorTable,
    )
    from uploader.qt_photo_model import PhotoListModel
    from uploader.qt_photo_source import (
        PhotoFrame, PhotoRow, ThumbnailActivity, ThumbnailGroup, decode_photo, stream_thumbnails,
    )
    from uploader.qt_theme import (
        ACTION_ICON_SIZE, ICON_DENSITIES, _switch_pixmap, apply_qt_theme, qt_icon,
    )
    from uploader import qt_update
except (ImportError, OSError) as error:
    QT_LOAD_ERROR = error
    QApplication = None

# Purpose: Bound GUI acceptance waits while tolerating cold hosted graphics.
# Type: int. Units: milliseconds. Scope: each native scene acceptance step.
# Consumers: QtBackendTests.wait_for.
# Rationale: Ten seconds permits initial native scene and codec setup per step.
SCENE_WAIT_MS = 10_000
# Purpose: Yield to queued native scene frames while waiting for an assertion.
# Type: int. Units: milliseconds. Scope: one GUI observation interval.
# Consumers: QtBackendTests.wait_for.
# Rationale: 25 ms avoids a busy probe and keeps short read tests responsive.
OBSERVATION_MS = 25
# Purpose: Bound the held UTC native call and every owner in its Qt lifecycle fixture.
# Type: float. Units: seconds. Scope: one Qt UTC lifecycle test.
# Consumers: QtBackendTests.test_capture_utc_stop_stays_responsive_during_native_write,
#   QtBackendTests.test_restart_and_exit_wait_for_exact_draining_utc_owner.
# Rationale: deterministic barriers fail promptly without delaying normal runs.
CAPTURE_UTC_NATIVE_WAIT_SECONDS = 5.0
# Purpose: Bound the independent actual Qt event-loop lifecycle fixture.
# Type: int. Units: seconds. Scope: one child Qt process.
# Consumers: QtBackendTests.test_ready_child_runs_to_normal_close.
# Rationale: 20 allows cold Qt startup and stays under the partition budget.
QT_CHILD_SECONDS = 20
# Purpose: Use one positive synthetic original size in linked recovery UI tests.
# Type: int. Units: bytes. Scope: isolated Qt recovery fixture.
# Consumers: gallery-picker recovery prompt and its accepted observation.
# Rationale: 173 exercises the bounded native size field without any source file.
RECOVERY_FIXTURE_FILE_SIZE_BYTES = 173
# Purpose: Reproduce thirteen image-only 21:9 columns and ten visible rows.
# Type: tuple[int, int]. Units: logical pixels. Scope: one native Quick viewport.
# Consumers: QtWidePhotosViewportTests.test_wide_21_9_viewport_fills_all_visible_cards.
# Rationale: 2070 by 790 matches the usable area of the reported wide window.
WIDE_21_9_VIEWPORT = (2070, 790)
# Purpose: Check the same column count as the reported wide grid.
# Type: int. Units: columns. Scope: native wide gallery fixture.
# Consumers: QtWidePhotosViewportTests.test_wide_21_9_viewport_fills_all_visible_cards.
# Rationale: The viewport fits thirteen 158-pixel columns at this aspect ratio.
WIDE_21_9_COLUMNS = 13
# Purpose: Leave disjoint top, middle and bottom windows for texture release.
# Type: int. Units: photos. Scope: same hosted native viewport fixture.
# Consumers: QtWidePhotosViewportTests.test_wide_21_9_viewport_fills_all_visible_cards.
# Rationale: 460 spans the three sample positions with a partially filled end row.
WIDE_21_9_PHOTO_COUNT = 460
# Purpose: Exercise the compact recovery dialog's two preview columns.
# Type: tuple[int, int]. Units: logical pixels. Scope: native review fixture.
# Consumers: test_watcher_progress_opens_review_before_optional_remote_preview.
# Rationale: 420x390 checks both preview columns in the scrolled evidence while
# decision buttons remain outside the scrollable content.
RECOVERY_REVIEW_NARROW_SIZE = (420, 390)
# Purpose: Capture the Watcher workspace at ultrawide and minimum window widths.
# Type: tuple[int, int]. Units: logical pixels. Scope: Qt Watcher layout fixture.
# Consumers: test_watcher_progress_opens_review_before_optional_remote_preview.
# Rationale: 1920 px exposes unwanted stretch; 900 px fits common host height.
WATCHER_WORKSPACE_ULTRAWIDE_SIZE = (1920, 900)
# Purpose: Check the Watcher page at the supported minimum window width.
# Type: tuple[int, int]. Units: logical pixels. Scope: Qt Watcher layout fixture.
# Consumers: test_watcher_progress_opens_review_before_optional_remote_preview.
# Rationale: 840 px matches the minimum main window; 620 px leaves the page scrollable.
WATCHER_WORKSPACE_NARROW_SIZE = (840, 620)
# Purpose: Bound one saturated UI mailbox producer-progress regression.
# Type: float. Units: seconds. Scope: one Watcher terminal acknowledgement.
# Consumers: QtBackendTests.test_full_event_mailbox_does_not_hold_receipt_progress.
# Rationale: A second exposes the blocking Queue.put path without a long red run.
EVENT_BACKPRESSURE_WAIT_SECONDS = 1.0
# Purpose: Keep full Qt event pressure active across virtual daily waves.
# Type: int. Units: virtual days. Scope: one bounded native capture mailbox.
# Consumers: QtBackendTests.test_full_event_mailbox_does_not_hold_receipt_progress.
# Rationale: Three waves exercise repeat overflow after reaching the reserve.
CAPTURE_PRESSURE_VIRTUAL_DAYS = 3
# Purpose: Advance the relative event age without delaying the native runner.
# Type: int. Units: seconds per virtual day. Scope: the same pressure fixture.
# Consumers: QtBackendTests.test_full_event_mailbox_does_not_hold_receipt_progress.
# Rationale: Separate virtual elapsed time from real Qt callback cadence.
CAPTURE_PRESSURE_DAY_SECONDS = 24 * 60 * 60
# Purpose: Bound native Qt Activity close lifecycle observations.
# Type: float. Units: seconds. Scope: one responsive Qt close fixture.
# Consumers: QtBackendTests.test_activity_close_flush_stays_responsive_and_keeps_latest_choice.
# Rationale: Three seconds covers the existing one-second flush ceiling and event turns.
ACTIVITY_CLOSE_WAIT_SECONDS = 3.0

# Purpose: Repeat native Photos recovery across view and gallery generations.
# Type: int. Units: retry/reopen cycles. Scope: Qt Photos endurance regression.
# Consumers: QtBackendTests.test_photos_retries_missing_thumbnails_after_physical_release.
# Rationale: Three retirements expose accumulating lane, timer or texture owners.
QT_PHOTOS_RETRY_ENDURANCE_CYCLES = 3

# Purpose: Model the reported outbreak size with eligible synthetic photographs.
# Type: int. Units: photographs. Scope: one native Watcher recovery generation.
# Consumers: QtBackendTests.test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo.
# Rationale: The report named 37 photos; this fixture independently verifies their eligibility.
WATCHER_QT_ENDURANCE_PHOTO_COUNT = 37
# Purpose: Keep test-only producer, consumer and supervisor polling fast.
# Type: float. Units: seconds. Scope: one deterministic native Watcher fixture.
# Consumers: QtBackendTests.test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo.
# Rationale: Barriers control transitions; this interval only bounds responsive fixture polling.
WATCHER_QT_ENDURANCE_POLL_SECONDS = 0.01
# Purpose: Shorten only the test's bounded local producer restart backoff.
# Type: float. Units: seconds. Scope: one deterministic native Watcher fixture.
# Consumers: QtBackendTests.test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo.
# Rationale: The test controls the fault and recovery with events, not elapsed-time sleeps.
WATCHER_QT_ENDURANCE_RETRY_SECONDS = 0.01
# Purpose: Keep capture-time ordering deterministic on filesystems without birth-time precision.
# Type: int. Units: nanoseconds per photo. Scope: one outbreak photo cohort.
# Consumers: QtBackendTests.test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo.
# Rationale: Lexically ordered names and spaced fixture timestamps preserve the intended FIFO.
WATCHER_QT_ENDURANCE_CAPTURE_STEP_NS = 1_000_000
# Purpose: Observe continued Qt event-loop turns while native worker I/O is held.
# Type: int. Units: milliseconds. Scope: one native Watcher recovery fixture.
# Consumers: QtBackendTests.test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo.
# Rationale: A short timer proves the real event loop stays responsive during recovery.
WATCHER_QT_ENDURANCE_QT_PULSE_MS = 5


@unittest.skipIf(
    QApplication is None and os.environ.get("PHP_GALLERY_REQUIRE_QT") != "1",
    "Optional Qt source dependencies are absent.",
)
class _NativeQtAppFixture(NativeQtTestCase):
    """Own one native Qt application in an isolated audit child."""

    @classmethod
    def setUpClass(cls) -> None:
        """Prepare one Qt application on the test runner's GUI thread.

        Returns:
            None: Hosted Qt jobs require the dependencies and plugin initialization.
        """
        if QApplication is None:
            raise AssertionError("The hosted Qt dependency set could not be loaded.") from QT_LOAD_ERROR
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        # Each fixture owns its window. Closing it must not terminate the
        # subsequent fixture's nested native observation loop.
        cls.application.setQuitOnLastWindowClosed(False)
        apply_qt_theme(cls.application)

    def setUp(self) -> None:
        """Release native wrappers after each test's registered owners close.

        Returns:
            None: Adds final cleanup after per-test window, worker and view owners.
        """
        super().setUp()
        if self._native_report is None:
            self.addCleanup(self._release_native_test_widgets)

    def _release_native_test_widgets(self) -> None:
        """Close owned top-level widgets and collect their wrapper cycles.

        Returns:
            None: Dispatches deferred Qt deletion and reclaims this case's
                otherwise-retained Shiboken wrapper graph on the GUI thread.
        Raises:
            RuntimeError: An owned QtWindow refused its normal shutdown path.
        """
        if self._native_report is not None:
            return
        application = self.application
        # A parent-owned dialog is retired by its native owner. Keep the
        # independent roots alive in Python until Qt delivers their deletion.
        widgets = tuple(
            widget for widget in application.topLevelWidgets()
            if widget.parentWidget() is None and Shiboken.ownedByPython(widget)
        )
        widget = None
        for widget in widgets:
            if isinstance(widget, QtWindow):
                if not widget._shutdown_done:
                    widget.exit_window()
                activity_timer = widget._activity_close_timer
                if activity_timer is not None and activity_timer.isActive():
                    self.wait_for(
                        lambda: widget._shutdown_done
                        or not activity_timer.isActive(),
                        'Optional Activity shutdown did not finish in its window.',
                    )
                if widget._layout_close_timer.isActive():
                    self.wait_for(
                        lambda: widget._shutdown_done,
                        'The optional placement observation did not finish closing.',
                    )
                if not widget._shutdown_done:
                    raise RuntimeError(
                        'A native Qt test window remained busy after its cleanups.',
                    )
            else:
                widget.close()
            if isValid(widget):
                widget.deleteLater()
        application.sendPostedEvents(None, QEvent.Type.DeferredDelete.value)
        widget = None
        del widgets
        # The Apple sample found a finalization stall while traversing wrapper
        # cycles. An explicit Windows collection instead crashed at this point
        # in 46810258640. The Windows child still has to shut down normally.
        if sys.platform == 'darwin':
            gc.collect()

    @classmethod
    def tearDownClass(cls) -> None:
        """Release only the Qt application owned by the native fixture child.

        Returns:
            None: Releases native scenes and icon caches. Windows and isolated
                Linux children retain the application through interpreter shutdown.
        """
        if cls._native_report is not None:
            return
        application = cls.application
        application.closeAllWindows()
        application.sendPostedEvents(None, QEvent.Type.DeferredDelete.value)
        qt_icon.cache_clear()
        _switch_pixmap.cache_clear()
        if sys.platform == 'win32' or linux_qt_case_isolation_enabled():
            # One QApplication belongs to this process. Follow the production
            # quit lifecycle and keep it alive through wrapper cleanup instead
            # of explicitly destroying it for reuse inside this interpreter.
            application.quit()
            return
        application.shutdown()
        cls.application = None
        del application
        if sys.platform == 'darwin':
            gc.collect()

    def wait_for(
        self, condition: Callable[[], bool],
        message: str = 'Qt condition was not observed before the fixture deadline.',
    ) -> None:
        """Run native event turns until the scene state is observed.

        Args:
            condition (Callable[[], bool]): Current widget or model identity predicate.
            message (str): Failure detail identifying the awaited state.
        Returns:
            None: Fails after the bounded observation deadline.
        """
        if condition():
            return
        loop = QEventLoop()

        def observe() -> None:
            """Leave the observation loop when the current condition holds.

            Returns:
                None: Runs on the Qt timer and retains no later callback.
            """
            if condition():
                loop.quit()

        observer = QTimer()
        observer.setInterval(OBSERVATION_MS)
        observer.timeout.connect(observe)
        deadline = QTimer()
        deadline.setSingleShot(True)
        deadline.timeout.connect(loop.quit)
        deadline.start(SCENE_WAIT_MS)
        observer.start()
        try:
            loop.exec()
        finally:
            observer.stop()
            deadline.stop()
            observer.timeout.disconnect(observe)
            deadline.timeout.disconnect(loop.quit)
        if not condition():
            faulthandler.dump_traceback(file=sys.stderr, all_threads=True)
        self.assertTrue(condition(), message)

    def exit_window_and_drain_profile(self, window: QtWindow) -> None:
        """Finish native shutdown and profile writers before fixture removal.

        Args:
            window (QtWindow): Window whose profile is inside a temporary scope.
        Returns:
            None: Deferred close and owned layout/Activity writes are complete.
        """
        if not window._shutdown_done:
            window.exit_window()
        self.wait_for(
            lambda: window._shutdown_done,
            'The temporary-profile Qt window did not finish its deferred exit.',
        )
        layout_writer = window._layout_writer
        layout_thread = layout_writer._thread
        if layout_thread is not None:
            self.wait_for(
                lambda: layout_writer._thread is None or not layout_thread.is_alive(),
                'The temporary-profile layout writer still owns its file lease.',
            )
        activity_writer = window._activity_writer
        if activity_writer is not None:
            self.wait_for(
                lambda: activity_writer.poll_close() is not None,
                'The temporary-profile Activity writer still owns its file lease.',
            )


class QtBackendTests(_NativeQtAppFixture):
    """Qualify genuine Qt widgets when the optional dependency set is present."""

    def test_full_event_mailbox_does_not_hold_receipt_progress(self) -> None:
        """Keep durable receipt progress moving while Qt telemetry is saturated.

        Returns:
            None: The acknowledged journal record and producer wake complete
                while the bounded replaceable presentation mailbox stays full.
        """
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            profile = mock.patch.object(watcher_state, 'CONFIG_DIR', root / 'profile')
            profile.start()
            self.addCleanup(profile.stop)
            folder = root / 'screenshots'
            folder.mkdir()
            source_path = folder / 'receipt.png'
            source_path.write_bytes(b'original retained photo')
            config = MAIN.WatcherConfig(
                gallery_url='https://gallery.example.test', api_key='fixture-only-key',
                watched_folder=str(folder), stable_seconds=0.0,
            )
            events = watcher_desktop.create_capture_event_mailbox()
            observation_count = (
                watcher_desktop.CAPTURE_EVENT_CAPACITY
                - watcher_desktop.CAPTURE_EVENT_CONTROL_RESERVE
            )
            for event_index in range(observation_count):
                self.assertTrue(events.offer_observation(
                    ('info', str(event_index)),
                ))
            self.assertFalse(events.offer_observation(('info', 'overflow')))
            for event_index in range(watcher_desktop.CAPTURE_EVENT_CONTROL_RESERVE):
                events.put({
                    'kind': 'fixture_control_event', 'payload': event_index,
                })
            self.assertEqual(
                watcher_desktop.CAPTURE_EVENT_CAPACITY, events.qsize(),
            )
            with mock.patch.object(
                watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock(),
            ):
                worker = MAIN.WatcherThread(config, events)
            worker.configure_drain(root / 'session', [])
            self.assertEqual(1, worker._queue.reconcile([
                observe_watch_source(source_path, time.time()),
            ]))
            finished = Event()
            failures: list[BaseException] = []

            def acknowledge() -> None:
                """Apply positive upload evidence through the real durable owner.

                Returns:
                    None: Signals completion or retains the fixture exception.
                """
                try:
                    worker.acknowledge_photo(source_path)
                except BaseException as exc:
                    failures.append(exc)
                finally:
                    finished.set()

            thread = threading.Thread(target=acknowledge, daemon=True)
            thread.start()
            try:
                self.assertTrue(
                    worker._producer_wake.wait(EVENT_BACKPRESSURE_WAIT_SECONDS),
                    'A full UI event mailbox prevented the next queue wake.',
                )
                self.assertTrue(finished.wait(EVENT_BACKPRESSURE_WAIT_SECONDS))
                self.assertEqual([], failures)
                self.assertEqual(
                    watcher_desktop.CAPTURE_EVENT_CAPACITY, events.qsize(),
                )
                self.assertGreater(events.dropped_observations, 0)
                receipt = worker._queue.items()[0]
                self.assertEqual('acknowledged', receipt.state)
                self.assertEqual('uploaded', receipt.disposition)
                self.assertEqual(
                    receipt.sequence, worker._last_receipt_sequence,
                )
                latest = events.latest_watch_queue_event
                self.assertIsNotNone(latest)
                assert latest is not None
                latest_payload = latest.get('payload')
                assert isinstance(latest_payload, dict)
                self.assertEqual(
                    receipt.sequence, latest_payload.get('last_receipt_sequence'),
                )
                self.assertIsNotNone(
                    worker.health_snapshot().last_confirmed_upload_wall,
                )
                self.assertEqual(b'original retained photo', source_path.read_bytes())
                retained = [
                    events.get_nowait() for _ in range(
                        watcher_desktop.CAPTURE_EVENT_CAPACITY,
                    )
                ]
                self.assertEqual(
                    [str(index) for index in range(observation_count)],
                    [event[1] for event in retained[:observation_count]],
                )
                self.assertEqual(
                    list(range(watcher_desktop.CAPTURE_EVENT_CONTROL_RESERVE)),
                    [event['payload'] for event in retained[observation_count:]],
                )
                # Stage the unchanged FIFO across several virtual days of
                # backpressure. Record residence at real Qt mailbox consumption.
                virtual_elapsed = 0
                queued_at: dict[int, int] = {}
                observed_ages: list[int] = []
                for event in retained:
                    events.put_nowait(event)
                    queued_at[id(event)] = virtual_elapsed
                for _day in range(CAPTURE_PRESSURE_VIRTUAL_DAYS):
                    virtual_elapsed += CAPTURE_PRESSURE_DAY_SECONDS
                    for _index in range(observation_count):
                        self.assertFalse(events.offer_observation(('info', 'latest-telemetry')))
                    self.assertEqual(watcher_desktop.CAPTURE_EVENT_CAPACITY, events.qsize())
                receive = events.get_nowait

                def observe_event_age() -> CaptureEvent:
                    """Measure age at the actual Qt consumer without altering its event.

                    Returns:
                        CaptureEvent: The unchanged first event returned to the native view.
                    """
                    event = receive()
                    created = queued_at.pop(id(event), None)
                    if created is not None:
                        observed_ages.append(virtual_elapsed - created)
                    return event
                commands = mock.Mock()
                commands.events = events
                commands.snapshot.return_value = CaptureStatus(
                    alive=False, watcher_worker_active=False,
                )
                commands.watcher_worker_identity.return_value = id(worker)
                commands.watcher_health.return_value = None
                commands.report_target.return_value = None
                window_profile = root / 'qt-profile'
                window_profile.mkdir()
                with mock.patch.object(events, 'get_nowait', side_effect=observe_event_age):
                    window = QtWindow(
                        window_profile, MAIN.APP_VERSION, '', 100, False,
                        capture=commands,
                    )
                    capture = window.capture
                    assert capture is not None
                    try:
                        self.assertGreater(events.qsize(), 0)
                        self.assertLess(events.qsize(), watcher_desktop.CAPTURE_EVENT_CAPACITY)
                        self.assertEqual('0', capture._header_count)
                        self.assertFalse(capture._queue_backpressure)
                        self.assertEqual('', capture._queue_review_state)
                        self.assertFalse(capture.busy())
                        heartbeat = Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(lambda: heartbeat.is_set() and not queued_at)
                        self.assertEqual(watcher_desktop.CAPTURE_EVENT_CAPACITY, len(observed_ages))
                        self.assertEqual(virtual_elapsed, max(observed_ages))
                        self.assertTrue(events.empty())
                        artifacts = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                        if artifacts:
                            directory = Path(artifacts)
                            directory.mkdir(parents=True, exist_ok=True)
                            (directory / 'qt-capture-event-age.json').write_text(json.dumps({
                                'virtual_days_held': CAPTURE_PRESSURE_VIRTUAL_DAYS,
                                'peak_pending': watcher_desktop.CAPTURE_EVENT_CAPACITY,
                                'observations_refused': events.dropped_observations,
                                'native_events_consumed': len(observed_ages),
                                'oldest_event_age_virtual_seconds': max(observed_ages),
                                'heartbeat_delivered': heartbeat.is_set(),
                                'pending_after_drain': events.qsize(),
                            }), encoding='utf-8')
                    finally:
                        self.exit_window_and_drain_profile(window)
            finally:
                if thread.is_alive():
                    try:
                        events.get_nowait()
                    except Empty:
                        pass
                    thread.join(EVENT_BACKPRESSURE_WAIT_SECONDS)
                self.assertFalse(thread.is_alive(), 'Receipt worker did not retire.')
                while True:
                    try:
                        events.get_nowait()
                    except Empty:
                        break

    def test_capture_admission_ignores_independent_preparation_and_read_owners(self) -> None:
        """Keep capture available during unrelated preparation and reads.

        Returns:
            None: Local preflight, Photos reads and AI work do not block capture;
                active Import and credential removal retain their own admission.
                The queued Start assertion uses a verified idle owner snapshot.
        """
        window = mock.Mock()
        window.import_flow.blocks_capture.return_value = False
        window.updater.gate.active = False
        window.settings.writes_storage.return_value = True
        window.settings.writes_connection_test.return_value = True
        window.photos.busy.return_value = True
        window.photos.removing_link.return_value = False
        window.flight_reports.busy.return_value = True
        window.ai.has_work.return_value = True
        self.assertFalse(QtWindow.capture_start_busy(window))
        window.photos.removing_link.return_value = True
        self.assertTrue(QtWindow.capture_start_busy(window))
        window.photos.removing_link.return_value = False
        self.assertEqual(
            gettext(
                'Settings are saving changes. Wait for storage to finish before retrying this Watcher action.',
            ),
            QtWindow.capture_command_block_reason(window),
        )
        window.settings.writes_storage.return_value = False
        self.assertEqual(
            gettext(
                'A Flight report is being generated. Wait for it to finish before retrying this Watcher action.',
            ),
            QtWindow.capture_command_block_reason(window),
        )
        window.flight_reports.busy.return_value = False
        self.assertEqual(
            gettext(
                'A Photos operation is active. Wait for it to finish before retrying this Watcher action.',
            ),
            QtWindow.capture_command_block_reason(window),
        )
        window.photos.busy.return_value = False
        window.import_flow.blocks_capture.return_value = True
        self.assertTrue(QtWindow.capture_start_busy(window))
        self.assertEqual(
            gettext(
                'An Import upload is active. Wait for it to finish before retrying this Watcher action.',
            ),
            QtWindow.capture_command_block_reason(window),
        )
        window.import_flow.blocks_capture.return_value = False
        window.updater.gate.active = True
        self.assertTrue(QtWindow.capture_start_busy(window))
        self.assertEqual(
            gettext(
                'An update is in progress. Wait for it to finish before retrying this Watcher action.',
            ),
            QtWindow.capture_command_block_reason(window),
        )

        window.import_flow.blocks_capture.return_value = True
        window.updater.gate.active = False
        self.assertEqual(
            gettext('Wait for the active Import upload to finish before starting capture.'),
            QtWindow.capture_start_blocker(window),
        )
        window.import_flow.blocks_capture.return_value = False
        window.updater.gate.active = True
        self.assertEqual(
            gettext('Wait for the update operation to finish before starting capture.'),
            QtWindow.capture_start_blocker(window),
        )

        self.assertFalse(capture_blocks_import_admission(
            CaptureStatus(alive=True, recording=True), False,
        ))
        self.assertFalse(capture_blocks_import_admission(
            CaptureStatus(alive=True, utc='UTC sync retiring'), False,
        ))
        self.assertTrue(capture_blocks_import_admission(
            CaptureStatus(alive=True, watcher_worker_active=True), False,
        ))
        self.assertTrue(capture_blocks_import_admission(
            CaptureStatus(alive=True, finishing=True), False,
        ))
        self.assertTrue(capture_blocks_import_admission(
            CaptureStatus(alive=True), True,
        ))
        self.assertTrue(capture_blocks_import_admission(
            CaptureStatus(context_cleanup_failed=True), False,
        ))

        window.capture = mock.Mock()
        window.capture.busy.return_value = True
        window.capture.blocks_import_admission.return_value = False
        window.photos.busy.return_value = False
        window.updater.gate.active = False
        window.operator = mock.Mock()
        window.flight_reports = mock.Mock()
        QtWindow._capture_busy(window, False)
        window.import_flow.set_admission_locked.assert_called_once_with(False)
        window.flight_reports.set_capture_busy.assert_called_once_with(True)
        window.capture.blocks_import_admission.return_value = True
        QtWindow._capture_busy(window, True)
        self.assertEqual(
            [mock.call(False), mock.call(True)],
            window.import_flow.set_admission_locked.call_args_list,
        )

        capture = mock.Mock()
        capture._busy = False
        capture._queued_start = False
        capture._queued_reset = False
        capture._watch_start_requested = False
        capture._watch_start_generation = 0
        capture.commands.snapshot.return_value = CaptureStatus()
        self.assertFalse(capture.commands.snapshot.return_value.alive)
        capture.protected.return_value = False
        capture.start_blocked.return_value = True
        capture.start_block_reason.return_value = 'Import owns capture admission.'
        QtCapture.start(capture)
        self.assertTrue(capture._queued_start)
        self.assertEqual(1, capture._watch_start_generation)
        self.assertIn('Import owns capture admission.', capture.status.setText.call_args.args[0])
        capture.status.show.assert_called_once_with()
        capture._submit.assert_not_called()

    def test_retired_recorder_allows_independent_import_browse_and_activity(self) -> None:
        """Keep unrelated Qt work available while a retired recorder closes.

        Returns:
            None: Local Import preflight, gallery browsing
                and durable Activity finish while the exact recorder thread is
                held; live capture continues to block Import admission.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary).resolve()
            state_path = profile / 'upload_state.json'
            (profile / 'flights').mkdir()
            source_folder = profile / 'manual-input'
            source_folder.mkdir()
            source = source_folder / 'fixture.jpg'
            with Image.new('RGB', (144, 108), 'green') as fixture:
                fixture.save(source)

            store = MAIN.ConfigStore(str(profile / 'config.json'))
            config = store.load()
            config.gallery_url = 'https://gallery.example.test/'
            config.api_key = 'fixture-only-key'
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'

            sampling_entered = Event()
            close_entered = Event()
            release_close = Event()

            class HeldRecorderClient:
                """Represent the external SimConnect close boundary only."""

                handle = ctypes.c_void_p(1)
                last_error = ''
                running = True
                pause_flags = None

                def sample(self) -> None:
                    """Observe active acquisition before simulating retirement.

                    Returns:
                        None: No samples are needed to exercise the native close boundary.
                    """
                    sampling_entered.set()

                def stop(self) -> None:
                    """Hold native release until the integration actions finish.

                    Returns:
                        None: Releases when the fixture signals cleanup.
                    Raises:
                        TimeoutError: The fixture did not release this owner.
                    """
                    close_entered.set()
                    if not release_close.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS):
                        raise TimeoutError('Held recorder close was not released.')

            recorder = FlightRecorder(
                profile / 'flights', 'fixture gallery', '',
                lambda _level, _message: None,
            )
            live_capture_status = CaptureStatus(
                alive=True, watcher_worker_active=True,
            )
            retired_recorder_status = CaptureStatus(alive=True, recording=True)

            with mock.patch.multiple(
                watcher_state, CONFIG_DIR=profile, STATE_PATH=state_path,
            ), mock.patch.object(
                flight_recorder_module, 'SimConnectFlightClient',
                return_value=HeldRecorderClient(),
            ), mock.patch.object(
                flight_recorder_module, 'msfs_running', return_value=True,
            ):
                actions = MAIN.desktop_import_actions(
                    store, config, lambda: mode,
                )
                session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                issuer = 'https://gallery.example.test/Galerie'
                session.available.return_value = True
                session.matches_issuer.side_effect = lambda value: value == issuer
                session.can_create_gallery.return_value = True
                session.can_read_media.return_value = True
                session.can_read_admin_media.return_value = True
                session.can_edit_gallery_metadata.return_value = True
                session.can_change_gallery_visibility.return_value = True
                session.can_upload.return_value = True
                session.gallery_pinned.return_value = False
                connections = ConnectionActions(
                    mock.Mock(), mock.Mock(), lambda: None, lambda: None,
                )
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', config.activity_history_limit,
                    False, connections=connections, import_actions=actions,
                )
                view = window.import_flow
                self.assertIsNotNone(view)
                self.addCleanup(window.exit_window)
                window.show()
                self.application.processEvents()
                recorder.start()
                try:
                    self.assertTrue(sampling_entered.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS))
                    recorder.stop()
                    self.assertTrue(close_entered.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS))
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(recorder.completed)

                    # Keep a retired recorder physically held while unrelated
                    # Qt Import, Photos and Activity owners continue operating.
                    self.assertTrue(recorder.is_alive())
                    self.assertFalse(capture_blocks_import_admission(
                        retired_recorder_status, False,
                    ))
                    self.assertTrue(capture_blocks_import_admission(
                        live_capture_status, False,
                    ))

                    window.show_page('import')
                    assert view is not None
                    view.select_source(ImportSource(files=(source,)))
                    self.wait_for(
                        lambda: not view.busy(),
                        'Qt local Import preflight did not finish.',
                    )
                    self.assertTrue(view.start_button.isEnabled(), view.status.text())
                    self.assertIsNone(view._upload)
                    draft = JobStateStore(state_path, read_only=True).get_job(
                        view._plan.job.id,
                    )
                    assert draft is not None
                    self.assertEqual('queued', draft.items[0].state)
                    view.set_admission_locked(capture_blocks_import_admission(
                        live_capture_status, False,
                    ))
                    self.assertTrue(view.files.isEnabled(), 'Local preflight remains available.')
                    self.assertFalse(view.start_button.isEnabled(), 'Upload remains fenced.')
                    view.set_admission_locked(False)
                    self.assertTrue(view.start_button.isEnabled())
                    self.assertTrue(recorder.is_alive())

                    photos = window.photos
                    photos.start_contextual = mock.Mock()
                    tree_preferences = photos_account_tree_path(
                        profile, issuer, 1,
                    )
                    gallery = LinkedGallery(17, None, 'Held recorder fixture')
                    with mock.patch(
                        'uploader.photos.qt.media.read_gallery_photos',
                        return_value=(),
                    ), mock.patch(
                        'uploader.photos.qt.actions.webbrowser.open',
                        return_value=True,
                    ) as browser:
                        window.show_page('photos')
                        photos._receive_catalogue(LinkedPhotos(
                            session, issuer, 1, (gallery,),
                            load_photos_tree_preferences(tree_preferences),
                        ))
                        self.wait_for(
                            lambda: gallery.gallery_id in photos._gallery_items,
                            'Photos did not materialize the supplied gallery row.',
                        )
                        item = photos._gallery_items[gallery.gallery_id]
                        row = photos._gallery_tree.visualItemRect(item)
                        self.assertTrue(
                            row.isValid(),
                            'Photos gallery row has no visible context-menu anchor.',
                        )
                        photos._tree_context_menu(row.center())
                        menu = photos._active_gallery_menu
                        self.assertIsNotNone(
                            menu, 'Photos did not create the gallery context menu.',
                        )
                        assert menu is not None
                        self.wait_for(
                            menu.isVisible,
                            'Photos gallery context menu did not become visible.',
                        )
                        entries = [
                            action for action in menu.actions()
                            if not action.isSeparator()
                        ]
                        browse = next(
                            (action for action in entries
                             if action.text() == photos._text('view_online')),
                            None,
                        )
                        self.assertIsNotNone(
                            browse,
                            'Photos gallery context menu has no online browse action.',
                        )
                        assert browse is not None
                        browse.trigger()
                        self.assertEqual(1, browser.call_count)
                        self.assertIn('open_online=1', browser.call_args.args[0])
                    self.assertTrue(recorder.is_alive())

                    window.show_page('activity')
                    activity_message = 'A2.2 held recorder activity fixture.'
                    window._record_activity('system', 'info', activity_message, '')
                    activity_store = JobStateStore(state_path, read_only=True)
                    self.wait_for(
                        lambda: any(
                            event.message == activity_message
                            for event in activity_store.list_events()
                        ),
                        'Qt durable Activity writer did not persist the submitted event.',
                    )
                    window.operator.refresh()
                    self.wait_for(
                        lambda: any(
                            row.message == activity_message.lower()
                            for row in window.operator.activity._rows
                        ),
                        'Qt Activity page did not project the durable event.',
                    )
                    self.assertTrue(window.operator.activity.isVisible())
                    self.assertTrue(recorder.is_alive())
                finally:
                    recorder.stop()
                    release_close.set()
                    recorder.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                self.assertFalse(recorder.is_alive())
                self.assertTrue(recorder.completed)

    def test_capture_preferences_refresh_only_mutations_off_gui_thread(self) -> None:
        """Keep preference readback off Qt and retain accepted values on failure.

        Returns:
            None: Unrelated completion avoids disk access and a held failed
                mutation readback does not block the GUI or enable opt-in.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            root.mkdir(exist_ok=True)
            accepted = FlightPreferences(recording=False)
            commands = mock.MagicMock()
            commands.snapshot.return_value = CaptureStatus()
            commands.events = Queue()
            commands.report_target.return_value = None
            loaded = mock.Mock(return_value=accepted)
            capture = QtCapture(
                commands, root, lambda: False, lambda message: message,
                lambda: None, preferences=accepted,
            )
            capture._timer.stop()
            self.addCleanup(capture.deleteLater)
            self.addCleanup(capture.close_view)
            self.assertFalse(capture.record.isChecked())

            with mock.patch.object(FlightPreferences, 'load', side_effect=loaded):
                capture._submit(lambda: None)
                self.wait_for(lambda: not capture._busy)
            loaded.assert_not_called()

            read_entered = Event()
            release_read = Event()
            self.addCleanup(release_read.set)

            def hold_failed_read(_root: Path) -> FlightPreferences:
                """Block the exact preference readback, then report corruption.

                Args:
                    _root (Path): The capture's current flight workspace.

                Returns:
                    FlightPreferences: Never returns; the fixture raises after
                        the Qt heartbeat observes the held worker read.
                Raises:
                    ValueError: The fixture's saved preferences are unreadable.
                    AssertionError: The native test did not release its barrier.
                """
                read_entered.set()
                if not release_read.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS):
                    raise AssertionError('Preference readback release expired.')
                raise ValueError('synthetic unreadable preferences')

            commands.set_preferences.return_value = None
            capture.record.blockSignals(True)
            capture.record.setChecked(True)
            capture.record.blockSignals(False)
            heartbeat = Event()
            with mock.patch.object(
                FlightPreferences, 'load', side_effect=hold_failed_read,
            ):
                capture._save_preferences(False)
                self.wait_for(read_entered.is_set, 'Flight preference verification did not enter.')
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                self.assertTrue(capture.record.isChecked())
                release_read.set()
                self.wait_for(lambda: not capture._busy)

            self.assertFalse(capture.record.isChecked())
            self.assertFalse(capture._preferences.recording)
            self.assertEqual(
                recovery_text(capture.language, 'watch_preferences_unverified'),
                capture.status.text(),
            )
            commands.set_preferences.assert_called_once()

    def test_live_qt_utc_off_uses_shared_owner_and_survives_write_failure(self) -> None:
        """Keep OFF immediate through the actual Qt switch and desktop owner.

        Returns:
            None: A failed sidecar save leaves runtime OFF and live capture owners
                untouched while Qt presents the retry diagnostic inline.
        """
        with tempfile.TemporaryDirectory() as temporary, mock.patch.dict(os.environ):
            profile = Path(temporary)
            flights = profile / 'flights'
            flights.mkdir()
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                owner = watcher_desktop.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                owner.utc = mock.Mock()
                owner.utc.ownership_snapshot.return_value = (0, 0, False)
                owner.set_utc_sync(True)
                owner.utc_preference.poll()
                writer = owner.utc_preference._writer
                self.assertIsNotNone(writer)
                assert writer is not None
                writer.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                self.assertFalse(writer.is_alive())
                worker = SimpleNamespace(
                    config=SimpleNamespace(simconnect_dll_path='captured.dll'),
                    stop_event=threading.Event(), drain_event=threading.Event(),
                    is_alive=mock.Mock(return_value=True),
                    _update_pause_requested=mock.Mock(return_value=False),
                )
                retained_queue = mock.Mock()
                worker.queue = retained_queue
                recorder = object()
                owner.worker = worker
                owner.recorder = recorder
                owner.refresh_utc_sync()
                active = CaptureStatus(
                    phase='watching', alive=True, watcher_worker_active=True,
                    capturing=True, recording=True, utc_enabled=True,
                )
                owner.snapshot = mock.Mock(side_effect=lambda: replace(
                    active, utc_enabled=owner.utc_preference.enabled,
                ))
                owner.watcher_health = mock.Mock(return_value=None)
                owner.lifecycle_snapshot = mock.Mock(return_value=None)
                owner.reconcile_workers = mock.Mock()
                protected = mock.Mock(return_value=True)
                capture = QtCapture(
                    owner, flights, protected, lambda message: message,
                    lambda: None,
                )
                try:
                    capture.utc_row.show()
                    capture.show()
                    self.assertTrue(capture.utc_toggle.isEnabled())
                    self.assertTrue(capture.utc_toggle.isChecked())
                    with mock.patch.object(
                        watcher_utc_preference, '_write_preference',
                        side_effect=OSError('synthetic save refusal'),
                    ):
                        snapshot_calls = owner.snapshot.call_count
                        capture.utc_toggle.click()
                        self.assertFalse(capture.utc_toggle.isChecked())
                        self.assertEqual(snapshot_calls, owner.snapshot.call_count)
                        self.assertFalse(owner.utc_preference.enabled)
                        self.assertTrue(owner.utc_preference.pending_off)
                        self.assertIs(worker, owner.worker)
                        self.assertIs(recorder, owner.recorder)
                        self.assertEqual([], retained_queue.mock_calls)
                        self.assertTrue(owner.snapshot().capturing)
                        self.assertTrue(owner.snapshot().recording)
                        self.assertTrue(owner.utc.stop.called)
                        capture._poll()
                        failed_writer = owner.utc_preference._writer
                        self.assertIsNotNone(failed_writer)
                        assert failed_writer is not None
                        failed_writer.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                        self.assertFalse(failed_writer.is_alive())
                        capture._poll()
                        self.assertIn(
                            'UTC preference save pending', capture.utc_status.text(),
                        )
                        self.assertFalse(
                            capture.utc_toggle.isEnabled(),
                            'Protected transitions still fence a new opt-in.',
                        )
                        protected.return_value = False
                        capture._poll()
                        capture.utc_toggle.click()
                        self.assertTrue(
                            capture.utc_toggle.isChecked(),
                            'A new ON is explicit once the protected phase ends.',
                        )
                        capture.utc_toggle.click()
                        self.assertFalse(capture.utc_toggle.isChecked())
                        restarted = watcher_desktop.DesktopCapture(
                            store, lambda: config, mode, lambda: None,
                        )
                        self.assertFalse(restarted.utc_preference.enabled)
                        self.assertTrue(
                            restarted.utc_preference.pending_off,
                            'Restart must keep the latest OFF while stored state is ON.',
                        )
                        mode.save.assert_not_called()
                    capture._poll()
                    writer = owner.utc_preference._writer
                    self.assertIsNotNone(writer)
                    assert writer is not None
                    writer.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                    self.assertFalse(writer.is_alive())
                    capture._poll()
                    self.assertNotIn(
                        'UTC preference save pending', capture.utc_status.text(),
                    )
                finally:
                    capture.close_view()
                    capture.deleteLater()
                    if owner.lease is not None:
                        owner.lease.release()

    def test_capture_utc_stop_stays_responsive_during_native_write(self) -> None:
        """Keep the Qt capture event loop responsive while UTC Stop drains.

        Returns:
            None: The real Qt toggle and Interrupt controls complete around a
                held setter, and no later native setter enters after Stop.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            flights = root / 'flights'
            flights.mkdir()
            dll = FakeTimeDLL()
            native_entered = Event()
            release_native = Event()
            native_expired = Event()
            entered_values: list[int] = []
            original_transmit = dll.SimConnect_TransmitClientEvent

            def held_transmit(*arguments: int | ctypes.c_void_p) -> int:
                """Hold the first real UTC setter until the UI requests Stop.

                Args:
                    arguments (int | ctypes.c_void_p): Native handle and SDK
                        parameters in the export's existing call order.

                Returns:
                    int: The fake DLL HRESULT after the barrier is released.
                """
                entered_values.append(int(arguments[3]))
                native_entered.set()
                if not release_native.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS):
                    native_expired.set()
                return original_transmit(*arguments)

            dll.SimConnect_TransmitClientEvent = NativeFunction(held_transmit)
            commands = mock.Mock()
            commands.events = Queue()
            active = CaptureStatus(
                phase='watching', alive=True, watcher_worker_active=True,
                interrupt_available=True, capturing=True, utc_enabled=False,
            )
            status = [active]
            commands.snapshot.side_effect = lambda: status[0]
            commands.report_target.return_value = None
            commands.watcher_health.return_value = None
            commands.lifecycle_snapshot.return_value = None
            manager = UTC.UtcSyncManager(
                lambda level, message: commands.events.put((level, message)),
            )
            owner = threading.Thread(name='Qt UTC capture owner')
            enabled = Event()
            stopped = Event()

            def set_utc_sync(value: bool) -> bool:
                """Connect Qt preference requests to the shared UTC manager.

                Args:
                    value (bool): Exact UTC opt-in selected in the Qt form.

                Returns:
                    bool: The preference accepted by this fixture owner.
                """
                status[0] = replace(status[0], utc_enabled=value)
                if value:
                    manager.start(
                        str(root / 'SimConnect.dll'), lambda: True, owner=owner,
                    )
                    enabled.set()
                else:
                    manager.stop()
                    stopped.set()
                return value

            def interrupt() -> None:
                """Stop UTC at the same Qt capture Interrupt boundary.

                Returns:
                    None: Revokes future setter admission and returns promptly.
                """
                manager.stop()
                status[0] = CaptureStatus()
                stopped.set()

            commands.set_utc_sync.side_effect = set_utc_sync
            commands.interrupt.side_effect = interrupt
            commands.close = mock.Mock()
            commands.reconcile_workers.side_effect = (
                lambda **_kwargs: manager.reconcile()
            )
            capture: QtCapture | None = None
            patches = (
                mock.patch.object(UTC, 'os', SimpleNamespace(name='nt')),
                mock.patch.object(
                    UTC.SimConnectTimeClient, 'resolve_dll_path',
                    return_value=(root / 'SimConnect.dll', []),
                ),
                mock.patch.object(
                    UTC.ctypes, 'WinDLL', return_value=dll, create=True,
                ),
                mock.patch.object(UTC, 'msfs_running', return_value=True),
                mock.patch.object(UTC, 'UTC_SETTLE_SECONDS', 0.0),
                mock.patch.object(UTC, 'UTC_CHECK_INTERVAL_SECONDS', 0.01),
            )
            for patcher in patches:
                patcher.start()
            try:
                capture = QtCapture(
                    commands, flights, lambda: False, lambda message: message,
                    lambda: None,
                )
                capture.utc_row.show()
                capture.show()
                self.assertTrue(capture.utc_toggle.isVisible())
                capture.utc_toggle.click()
                self.wait_for(lambda: enabled.is_set() and native_entered.is_set())
                self.wait_for(lambda: not capture._busy)
                self.assertEqual(1, len(entered_values))

                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                capture._busy = True
                capture.utc_toggle.click()
                self.assertFalse(capture.utc_toggle.isChecked())
                self.assertTrue(stopped.is_set())
                self.assertTrue(manager.is_alive())
                self.assertEqual('UTC sync draining', manager.status())
                capture._busy = False
                capture._confirm = lambda _caption, _detail: True
                capture.interrupt_button.click()
                self.wait_for(lambda: stopped.is_set() and not capture._busy)
                self.assertTrue(manager.is_alive())
                self.assertEqual('UTC sync draining', manager.status())
                self.assertEqual(1, len(entered_values))
                self.assertFalse(native_expired.is_set())

                release_native.set()
                manager.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                manager.reconcile()
                self.assertFalse(manager.is_alive())
                self.assertEqual('UTC sync stopped', manager.status())
                self.assertEqual(
                    [UTC.UTC_FIRST_SET_EVENT],
                    [event_id for event_id, _value in dll.sent_values],
                )
                self.assertEqual(1, len(entered_values))
                self.assertFalse(native_expired.is_set())
            finally:
                manager.stop()
                release_native.set()
                manager.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                manager.reconcile()
                if capture is not None:
                    capture._timer.stop()
                    for lane in (
                        capture._lane, capture._folder_inspection_lane,
                        capture._retained_summary_lane,
                        capture._review_preview_lane, capture._review_read_lane,
                    ):
                        lane.close()
                    capture.close()
                for patcher in reversed(patches):
                    patcher.stop()

    def test_restart_and_exit_wait_for_exact_draining_utc_owner(self) -> None:
        """Retain the latest close choice through exact native UTC release.

        Returns:
            None: Restart is replaced by Exit while the real UTC setter is
                held, and the window shuts down only after that owner exits.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary).resolve()
            (profile / 'flights').mkdir()
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            dll = FakeTimeDLL()
            native_entered = Event()
            release_native = Event()
            native_expired = Event()
            original_transmit = dll.SimConnect_TransmitClientEvent

            def held_transmit(*arguments: int | ctypes.c_void_p) -> int:
                """Hold the first native setter until close admission exists.

                Args:
                    arguments (int | ctypes.c_void_p): Native SDK call values.

                Returns:
                    int: The fake DLL result after the physical barrier opens.
                """
                native_entered.set()
                if not release_native.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS):
                    native_expired.set()
                return original_transmit(*arguments)

            dll.SimConnect_TransmitClientEvent = NativeFunction(held_transmit)
            patches = (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(
                    QSystemTrayIcon, 'isSystemTrayAvailable', return_value=True,
                ),
                mock.patch.object(UTC, 'os', SimpleNamespace(name='nt')),
                mock.patch.object(
                    UTC.SimConnectTimeClient, 'resolve_dll_path',
                    return_value=(profile / 'SimConnect.dll', []),
                ),
                mock.patch.object(
                    UTC.ctypes, 'WinDLL', return_value=dll, create=True,
                ),
                mock.patch.object(UTC, 'msfs_running', return_value=True),
                mock.patch.object(UTC, 'UTC_SETTLE_SECONDS', 0.0),
                mock.patch.object(UTC, 'UTC_CHECK_INTERVAL_SECONDS', 0.01),
            )
            for patcher in patches:
                patcher.start()
            owner: MAIN.DesktopCapture | None = None
            window: QtWindow | None = None
            try:
                owner = MAIN.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', 100, False, capture=owner,
                )
                tray = window._tray
                self.assertIsNotNone(tray)
                assert tray is not None
                tray_menu = tray.contextMenu()
                self.assertIsNotNone(tray_menu)
                assert tray_menu is not None
                tray_exit_actions = [
                    action for action in tray_menu.actions()
                    if action.text() == gettext('Exit')
                ]
                self.assertEqual(1, len(tray_exit_actions))
                tray_exit = tray_exit_actions[0]
                tray_exit_spy = QSignalSpy(tray_exit.triggered)
                window.show()
                manager = owner.utc
                manager.start(
                    str(profile / 'SimConnect.dll'), lambda: True,
                    owner=threading.Thread(name='Qt retained-close UTC owner'),
                )
                self.wait_for(native_entered.is_set)
                manager.stop()
                physical = owner.snapshot()
                self.assertTrue(physical.utc_owner_alive)
                self.assertTrue(physical.alive)
                self.assertGreater(physical.utc_owner_identity, 0)
                self.assertTrue(physical.utc_only_owner)

                paused_recorder = SimpleNamespace(
                    is_alive=lambda: True,
                    pause_event=Event(), stop_event=Event(),
                    telemetry_snapshot=lambda: {
                        'indicated_airspeed_mps': None,
                        'altitude_m': None,
                        'vertical_speed_mps': None,
                    },
                    diagnostics_snapshot=lambda: {'sample_count': 1},
                )
                paused_recorder.pause_event.set()
                owner.recorder = paused_recorder
                paused = owner.snapshot()
                self.assertFalse(paused.recording)
                self.assertTrue(paused.alive)
                self.assertFalse(paused.utc_only_owner)
                owner.recorder = None

                window.restart()
                pending = window._deferred_close
                self.assertIsNotNone(pending)
                assert pending is not None
                self.assertTrue(pending.relaunch)
                exact_identity = pending.utc_owner_identity
                exact_generation = pending.utc_generation
                self.assertEqual(physical.utc_owner_identity, exact_identity)
                self.assertEqual(physical.utc_generation, exact_generation)

                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                tray_exit.trigger()
                self.assertEqual(1, tray_exit_spy.count())
                self.wait_for(heartbeat.is_set)
                pending = window._deferred_close
                self.assertIsNotNone(pending)
                assert pending is not None
                self.assertFalse(pending.relaunch)
                self.assertEqual(exact_identity, pending.utc_owner_identity)
                self.assertEqual(exact_generation, pending.utc_generation)
                manager.stop()
                repeated_stop = owner.snapshot()
                self.assertEqual(exact_generation, repeated_stop.utc_generation)
                self.assertEqual(exact_identity, repeated_stop.utc_owner_identity)
                self.assertTrue(repeated_stop.utc_owner_alive)
                self.wait_for(heartbeat.is_set)
                self.assertFalse(window._shutdown_done)
                self.assertTrue(manager.is_alive())
                self.assertFalse(native_expired.is_set())

                window._deferred_close_timer.stop()
                release_native.set()
                manager.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                manager.reconcile()
                self.assertFalse(manager.is_alive())
                self.assertFalse(window._shutdown_done)

                owner.contextual_target = LinkedUploadTarget(
                    mock.Mock(spec=LinkingSession),
                    'https://fixture.example.test/gallery', 1, 1, 'Gallery',
                )
                self.assertIsNone(window._utc_release_state(
                    expected_generation=exact_generation,
                    expected_identity=exact_identity,
                    expected_commands_identity=id(owner),
                ))
                owner.contextual_target = None
                window._deferred_close_timer.start()
                self.wait_for(lambda: window._shutdown_done)
                self.assertIsNone(window._deferred_close)
                self.assertFalse(window.restart_requested)
                self.assertFalse(native_expired.is_set())
            finally:
                release_native.set()
                if owner is not None:
                    owner.utc.stop()
                    owner.utc.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                    owner.utc.reconcile()
                if window is not None:
                    self.exit_window_and_drain_profile(window)
                for patcher in reversed(patches):
                    patcher.stop()

    def test_read_lane_start_failure_releases_foreground_admission(self) -> None:
        """A failed OS thread start must not leave the read lane permanently busy.

        Returns:
            None: Submission reports failure and returns the lane to an idle state.
        """
        failures: list[str] = []
        lane = QtReadLane(mock.Mock(), failures.append, self.application)
        self.addCleanup(lane.close)
        with mock.patch('uploader.qt_read_lane.Thread.start',
                        side_effect=RuntimeError('thread unavailable')):
            lane.submit(lambda _cancelled, _publish: None)

        self.assertFalse(lane.busy())
        self.assertEqual(['RuntimeError'], failures)

    def test_read_lane_construction_failure_recovers_admission(self) -> None:
        """Retire the foreground lane if no thread can even be constructed.

        Returns:
            None: The safe failure is delivered and a replacement read works.
        """
        received: list[str] = []
        failures: list[str] = []
        lane = QtReadLane(received.append, failures.append, self.application)
        self.addCleanup(lane.close)
        request = mock.Mock()
        with mock.patch('uploader.qt_read_lane.Thread',
                        side_effect=RuntimeError('construction refused')):
            lane.submit(request)
        request.assert_not_called()
        self.assertFalse(lane.busy())
        self.assertEqual(['RuntimeError'], failures)
        lane.submit(lambda _cancelled, publish: publish('replacement'))
        self.wait_for(lambda: not lane.busy())
        self.assertEqual(['replacement'], received)
        self.assertEqual(['RuntimeError', ''], failures)

    def test_read_lane_refused_start_fences_delayed_target(self) -> None:
        """Do not execute the old read after its failed admission was retired.

        Returns:
            None: A late entry cannot replace the next generation's result or
                manufacture a second terminal record.
        """
        received: list[str] = []
        failures: list[str] = []
        lane = QtReadLane(received.append, failures.append, self.application)
        self.addCleanup(lane.close)
        request = mock.Mock()
        factory = mock.Mock()
        factory.return_value.start.side_effect = RuntimeError('start refused')
        with mock.patch('uploader.qt_read_lane.Thread', factory):
            lane.submit(request)
        self.assertFalse(lane.busy())
        self.assertEqual(['RuntimeError'], failures)
        lane.submit(lambda _cancelled, publish: publish('replacement'))
        factory.call_args.kwargs['target']()
        request.assert_not_called()
        self.wait_for(lambda: not lane.busy())
        self.assertEqual(['replacement'], received)
        self.assertEqual(['RuntimeError', ''], failures)

    def test_read_lane_start_exception_keeps_admitted_result(self) -> None:
        """Keep the original terminal owner after an admitted start raises.

        Returns:
            None: A live read remains busy and an already finished read keeps
                its buffered values and exactly one successful terminal.
        """
        original_start = threading.Thread.start
        for completed_before_raise in (False, True):
            with self.subTest(completed=completed_before_raise):
                received: list[str] = []
                finished: list[str] = []
                entered = Event()
                release = Event()
                workers: list[threading.Thread] = []
                lane = QtReadLane(
                    received.append, finished.append, self.application,
                )
                self.addCleanup(lane.close)
                if completed_before_raise:
                    release.set()

                def task(_cancelled: Event,
                         publish: Callable[[str], None]) -> None:
                    """Hold a real read after it acquires its generation.

                    Args:
                        _cancelled (Event): This fixture's cancellation token.
                        publish (Callable[[str], None]): Current result sink.
                    Returns:
                        None: Publishes one exact value after fixture release.
                    """
                    entered.set()
                    if not release.wait(FIXTURE_CALLBACK_WAIT_SECONDS):
                        raise TimeoutError('Fixture release was not observed.')
                    publish('admitted')

                def start_then_raise(thread: threading.Thread) -> None:
                    """Inject a failure after the actual thread entered.

                    Args:
                        thread (threading.Thread): Lane's actual worker.
                    Returns:
                        None: Raises after entry or after physical completion.
                    """
                    workers.append(thread)
                    original_start(thread)
                    if not entered.wait(FIXTURE_CALLBACK_WAIT_SECONDS):
                        raise RuntimeError('Fixture entry was not observed.')
                    if completed_before_raise:
                        thread.join(FIXTURE_CALLBACK_WAIT_SECONDS)
                    raise RuntimeError('Fixture start wrapper failed.')

                try:
                    with mock.patch(
                        'uploader.qt_read_lane.Thread.start', start_then_raise,
                    ):
                        lane.submit(task)
                    self.assertTrue(entered.is_set())
                    self.assertTrue(lane.busy())
                    self.assertEqual([], finished)
                    if completed_before_raise:
                        self.assertFalse(workers[0].is_alive())
                finally:
                    release.set()
                    for worker in workers:
                        worker.join(FIXTURE_CALLBACK_WAIT_SECONDS)
                self.assertEqual(1, len(workers))
                self.assertFalse(workers[0].is_alive())
                self.wait_for(lambda: not lane.busy())
                self.assertEqual(['admitted'], received)
                self.assertEqual([''], finished)

    def test_read_lane_owner_poll_recovers_a_dropped_wake(self) -> None:
        """Recover buffered values and terminal delivery after a lost signal.

        Returns:
            None: The owner's existing Qt poll drains the ordered mailbox and
                does not release foreground admission before terminal delivery.
        """
        received: list[str] = []
        finished: list[str] = []
        completed = Event()
        lane = QtReadLane(received.append, finished.append, self.application)
        self.addCleanup(lane.close)

        def finish(failure: str) -> None:
            """Capture completion and wake the deterministic fixture.

            Args:
                failure (str): Safe current-lane failure class.
            Returns:
                None: Records the result and signals the fixture.
            """
            finished.append(failure)
            completed.set()

        lane._finish = finish
        def drop_wake(
            event: _ReadEvent[str], _cancelled: Event | None,
        ) -> None:
            """Buffer the exact event without scheduling its Qt signal.

            Args:
                event (_ReadEvent[str]): Immutable lane event normally passed to Qt.
                _cancelled (Event | None): Current data cancellation fence.
            Returns:
                None: Reproduces a signal that was lost after queue admission.
            """
            lane._events.put(event)

        with mock.patch.object(lane, '_publish', side_effect=drop_wake):
            lane.submit(lambda _cancelled, publish: publish('buffered'))
            self.wait_for(lambda: not lane._events.empty())
            while lane.busy():
                lane.observe()
                self.application.processEvents()

        self.assertEqual(['buffered'], received)
        self.assertEqual([''], finished)

    def test_read_lane_terminal_and_stale_disposal_survive_callback_failures(self) -> None:
        """Publish terminal evidence from finally and contain disposal errors.

        Returns:
            None: An unexpected task exit still retires its lane, and a stale
                payload cleanup failure cannot escape the Qt delivery callback.
        """
        failures: list[str] = []
        lane = QtReadLane(mock.Mock(), failures.append, self.application)
        self.addCleanup(lane.close)
        def abort_task(
            _cancelled: Event,
            _publish: Callable[[str], None],
        ) -> None:
            """Raise outside Exception handling to exercise the finally path.

            Args:
                _cancelled (Event): Unused read cancellation fence.
                _publish (Callable[[str], None]): Unused result publisher.
            Returns:
                None: Raises a synthetic process-level worker exit.
            """
            raise SystemExit('synthetic worker exit')

        lane._generation = 1
        lane._active = True
        with mock.patch.object(
                lane, '_emit_wake', side_effect=RuntimeError('Synthetic lost wake.'),
        ):
            lane._run(1, Event(), abort_task)
        with lane._terminal_lock:
            terminal = lane._terminal_event
        self.assertIsNotNone(terminal)
        assert terminal is not None
        self.assertTrue(terminal.terminal)
        self.assertEqual('SystemExit', terminal.failure)
        lane.observe()
        self.assertFalse(lane.busy())
        self.assertEqual(['SystemExit'], failures)

        dispose = mock.Mock(side_effect=RuntimeError('Synthetic disposal failure.'))
        stale_lane = QtReadLane(
            mock.Mock(), mock.Mock(), self.application, dispose=dispose,
        )
        self.addCleanup(stale_lane.close)
        stale_lane._generation = 2
        stale_lane._events.put(_ReadEvent(1, 'stale-value'))
        stale_lane._deliver()
        dispose.assert_called_once_with('stale-value')

    def test_read_lane_terminal_is_independent_of_full_data_mailbox(self) -> None:
        """Retire a completed worker without waiting for mailbox capacity.

        Returns:
            None: All queued data remains ordered before terminal completion even
                when the bounded result mailbox is full and its wake was lost.
        """
        delivered: list[str] = []
        finished: list[str] = []
        lane = QtReadLane(delivered.append, finished.append, self.application)
        self.addCleanup(lane.close)
        lane._generation = 1
        lane._active = True
        for value in ('one', 'two', 'three', 'four'):
            lane._events.put(_ReadEvent(1, value))
        with mock.patch.object(
                lane, '_emit_wake', side_effect=RuntimeError('Synthetic lost wake.'),
        ):
            lane._run(1, Event(), lambda _cancelled, _publish: None)
        self.assertTrue(lane._events.full())
        with lane._terminal_lock:
            self.assertIsNotNone(lane._terminal_event)
        while lane.busy():
            lane.observe()
        self.assertEqual(['one', 'two', 'three', 'four'], delivered)
        self.assertEqual([''], finished)

    def test_import_capture_guard_tracks_live_upload_not_stale_presentation(self) -> None:
        """Retain only the real writer and recover a start-after-raise owner.

        Returns:
            None: Dead presentation references release capture admission, while
                a physically live upload remains fenced through UI observation.
        """
        actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
        )
        widget = QtImport(
            actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock(),
        )
        self.addCleanup(widget.close_view)
        dead_worker = mock.Mock()
        dead_worker.is_alive.return_value = False
        widget._upload = dead_worker
        self.assertFalse(widget.blocks_capture())
        widget._preparing = 'upload'
        self.assertTrue(widget.blocks_capture())
        widget._preparing = ''

        live_worker = mock.Mock()
        live_worker.is_alive.return_value = True
        live_worker.start.side_effect = RuntimeError('Synthetic late start error.')
        widget._preparing = 'upload'
        widget._start_worker(PreparedImport(live_worker))
        self.assertIs(widget._worker, live_worker)
        self.assertIs(widget._upload, live_worker)
        self.assertTrue(widget.blocks_capture())
        self.assertTrue(widget._timer.isActive())
        live_worker.is_alive.return_value = False
        widget._prepared('')
        self.assertFalse(widget.blocks_capture())

    def test_startup_import_retries_only_the_exact_unstarted_worker(self) -> None:
        """Resume the prepared Import after a proven native start refusal.

        Returns:
            None: Uses one physical worker after the fake monotonic deadline,
                fences a temporarily disallowed start and honors cancellation.
        """
        actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
        )
        permitted = mock.Mock(return_value=True)
        widget = QtImport(
            actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock(),
            startup_recovery_allowed=permitted,
        )
        self.addCleanup(widget.close_view)
        entered = Event()
        worker = ManualUploadThread(
            MAIN.WatcherConfig(), [], False, 1, 1, Queue(),
        )
        start = worker.start
        with (
            mock.patch.object(worker, 'run', side_effect=entered.set),
            mock.patch.object(worker, 'start', side_effect=[RuntimeError('Refused'), None]) as launch,
            mock.patch('uploader.qt_import.monotonic', return_value=0.0) as clock,
        ):
            widget._preparing = 'recovery'
            widget._start_worker(PreparedImport(worker))
            widget._prepared('')
            self.assertTrue(widget.busy())
            self.assertFalse(widget.blocks_capture())
            self.assertIs(widget._worker, worker)
            self.assertIsNone(worker.ident)
            widget._observe()
            launch.assert_called_once_with()

            permitted.return_value = False
            clock.return_value = widget._startup_start_retry_at
            widget._observe()
            launch.assert_called_once_with()
            permitted.return_value = True
            clock.return_value = widget._startup_start_retry_at
            launch.side_effect = start
            widget._observe()
            worker.join(FIXTURE_CALLBACK_WAIT_SECONDS)
            self.assertEqual(2, launch.call_count)
            self.assertTrue(entered.is_set())
            self.assertIsNotNone(worker.ident)
            widget._observe()
            self.assertFalse(widget.busy())

            widget._preparing = 'recovery'
            refused = ManualUploadThread(MAIN.WatcherConfig(), [], False, 1, 1, Queue())
            with mock.patch.object(refused, 'start', side_effect=RuntimeError('Refused')) as refuse:
                widget._start_worker(PreparedImport(refused))
                widget._prepared('')
                widget.cancel_startup_recovery()
                widget._observe()
                refuse.assert_called_once_with()
            self.assertFalse(widget.busy())
            self.assertIsNone(refused.ident)

    def test_import_retry_status_tracks_live_fifo_on_native_timer(self) -> None:
        """Display and clear the current Import's retry on Qt's existing timer.

        Returns:
            None: The reason and time appear while the worker is live, then
                clear without a click and leave explicit cancellation visible.
        """
        actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
        )
        widget = QtImport(
            actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock(),
        )
        self.addCleanup(widget.close_view)
        upload = mock.Mock(spec=MAIN.ManualUploadThread)
        upload.is_alive.return_value = True
        upload.latest_import_projection.return_value = None
        # This fixed Unix timestamp is a display value, never a wait target.
        due = 2_000_000_000.0
        upload.latest_import_retry_health.return_value = WatchHealthFacts(
            head_state='retry_wait', head_phase='upload', pending_count=1,
            retry_at_wall=due, http_status=429,
        )
        widget._worker = upload
        widget._upload = upload
        widget._timer.start()
        self.wait_for(lambda: 'HTTP 429' in widget.status.text())
        self.assertIn(time.strftime('%H:%M:%S', time.localtime(due)), widget.status.text())
        upload.latest_import_retry_health.return_value = None
        self.wait_for(lambda: widget.status.text() == gettext('Import running'))
        widget.cancel()
        widget._observe()
        self.assertEqual(gettext('Cancelling after in-flight requests'), widget.status.text())
        upload.stop.assert_called_once_with()
        upload.is_alive.return_value = False

    def test_import_recovers_terminal_outcome_without_completion_event(self) -> None:
        """Recover the exact Import presentation after actual worker exit.

        Returns:
            None: Uses saved terminal evidence for completion and Pause, while
                a live owner or stale generation cannot settle the active view.
        """
        for paused, stale in ((False, False), (True, False), (False, True)):
            with self.subTest(paused=paused, stale=stale):
                actions = ImportActions(
                    mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
                )
                widget = QtImport(actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock())
                self.addCleanup(widget.close_view)
                upload = mock.Mock(spec=MAIN.ManualUploadThread)
                generation = new_worker_generation()
                upload.import_job_id = 'accepted-job'
                upload.import_generation = generation
                upload.latest_import_projection.return_value = None
                upload.latest_import_retry_health.return_value = None
                upload.latest_import_completion.return_value = ImportCompletion(
                    upload.import_job_id,
                    new_worker_generation() if stale else generation,
                    False, paused, False,
                )
                upload.is_alive.return_value = True
                widget._worker = upload
                widget._upload = upload
                widget._observe()
                self.assertIs(widget._worker, upload)
                upload.latest_import_completion.assert_not_called()

                upload.is_alive.return_value = False
                widget._observe()
                self.assertIsNone(widget._worker)
                self.assertEqual(gettext(
                    'Import needs review' if stale else ('Import paused' if paused else 'Import finished'),
                ), widget.status.text())
                self.assertEqual(upload.import_job_id if paused else None, widget._paused_job_id)

    def test_import_options_expand_to_native_mode_choices_and_snapshot_rows(self) -> None:
        """Expose the Tk review options and stable bounded item projection.

        Returns:
            None: Native choices, headings, formatted values, identity updates
                and the clear lifecycle are visible in the actual Qt widgets.
        """
        actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), False,
            local_thumbnail_available=True,
        )
        widget = QtImport(
            actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock(),
        )
        self.addCleanup(widget.close_view)
        widget.show()
        QTest.mouseClick(widget.details_toggle, Qt.MouseButton.LeftButton)
        self.assertTrue(widget.details_panel.isVisible())
        self.assertTrue(widget.server_thumbnails.isChecked())
        self.assertFalse(widget.local_thumbnails.isChecked())
        QTest.mouseClick(widget.local_thumbnails, Qt.MouseButton.LeftButton)
        self.assertTrue(widget.local_thumbnails.isChecked())
        self.assertFalse(widget.server_thumbnails.isChecked())

        item = ImportItemView(
            0, 'item-1', 'sample.jpg', 1024, 'local', 'staged', 'Ready', 0, '',
        )
        snapshot = ImportProgressSnapshot(
            generation=new_worker_generation(), revision=0, source_kind='files',
            counts=ImportProgressCounts(0, 0, 0, 0, 1, 0),
            bytes_total=1024, bytes_sent=0, started_at=0.0, finished_at=0.0,
            item_total=1, skipped_total=0, item_row_limit=1, items=(item,),
            complete_rows=True, retry_available=True,
            history=ImportHistorySummary(
                'job-1', 'files', 0.0, 'sample.jpg', 'Gallery',
                'active 1',
            ),
        )
        widget._update_review_snapshot(snapshot)
        self.assertTrue(widget.review_table.isVisible())
        self.assertEqual(1, widget.review_model.rowCount())
        self.assertEqual(
            [gettext(label) for label in ('File', 'Size', 'Media', 'Review', 'Detail')],
            [
                widget.review_model.headerData(
                    column, Qt.Orientation.Horizontal, Qt.ItemDataRole.DisplayRole,
                )
                for column in range(widget.review_model.columnCount())
            ],
        )
        self.assertEqual(
            ('sample.jpg', '1.0 KiB'),
            tuple(
                widget.review_model.data(
                    widget.review_model.index(0, column), Qt.ItemDataRole.DisplayRole,
                )
                for column in range(2)
            ),
        )
        widget.review_table.selectRow(0)
        changed_item = replace(item, state='uploading', attempt_count=1)
        changed = replace(snapshot, revision=1, complete_rows=False, items=(changed_item,))
        widget._update_review_snapshot(changed)
        self.assertEqual(1, widget.review_model.rowCount())
        self.assertEqual(
            gettext('uploading'),
            widget.review_model.data(
                widget.review_model.index(0, 3), Qt.ItemDataRole.DisplayRole,
            ),
        )
        self.assertEqual('item-1', widget.review_model.data(
            widget.review_model.index(0, 0), Qt.ItemDataRole.UserRole,
        ))
        widget._update_review_snapshot(snapshot)
        self.assertEqual(
            gettext('uploading'),
            widget.review_model.data(
                widget.review_model.index(0, 3), Qt.ItemDataRole.DisplayRole,
            ),
        )
        widget._clear_review_snapshot()
        self.assertEqual(0, widget.review_model.rowCount())

    def test_import_preflight_summary_keeps_shared_detail_and_preview_limits(self) -> None:
        """Show exact shared preflight totals, capability and bounded evidence.

        Returns:
            None: Qt displays Tk-equivalent accepted bytes, thumbnail mode,
                media notes, unsupported groups and bounded archive warnings.
        """
        capabilities = {
            '.heic': MediaCapability('.heic', True, True, True, 'decoder available'),
            '.heif': MediaCapability('.heif', True, False, False, 'server only'),
            '.dng': MediaCapability('.dng', True, True, True, 'decoder available'),
        }
        actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), True,
            local_thumbnail_available=True, media_capabilities=capabilities,
        )
        widget = QtImport(
            actions, mock.Mock(), lambda: None, lambda value: value, mock.Mock(),
        )
        self.addCleanup(widget.close_view)
        item = ImportItem(
            'item-1', 'image.jpg', 'image.jpg', size=1536, state='staged',
            local_decode='server_only',
        )
        job = ImportJob(
            'job-1', 'zip', 'photos.zip', 'Fixture gallery', items=[item],
            bytes_total=1536,
        )
        plan = ImportPlan(
            job, unsupported={'txt': 2, 'exe': 1},
            unsafe_entries=[
                'unsafe-a', 'unsafe-b', 'unsafe-c', 'unsafe-d',
            ],
            duplicate_local=1, duplicate_remote=2,
            warnings=['Warning A', 'Warning B', 'Warning C', 'Warning D'],
        )

        widget._show_plan(plan)

        expected = '\n'.join((
            gettext('Target: {gallery}').format(gallery='Fixture gallery'),
            gettext(
                'Supported files found: {found}  |  Ready to upload: {ready}  |  '
                'Duplicate candidates: {duplicates}'
            ).format(found=1, ready=1, duplicates=3),
            gettext(
                'Estimated accepted bytes: {size}  |  Unsupported skipped: {unsupported}  |  '
                'Unsafe ZIP entries rejected: {rejected}'
            ).format(size='1.5 KiB', unsupported=3, rejected=4),
            gettext('Thumbnail mode: {mode}').format(mode=gettext(
                'This PC creates derivatives with server fallback.',
            )),
            gettext(
                'Source deletion: Original files and ZIP archives are kept for manual verification.',
            ),
            gettext('Local HEIC/DNG capability: ')
            + '.heic: ' + gettext('local decoder available')
            + '; .heif: ' + gettext('server upload only on this PC')
            + '; .dng: ' + gettext('local decoder available'),
            gettext('Unsupported: {types}').format(types='exe: 1, txt: 2'),
            gettext('Rejected archive entries: ')
            + 'unsafe-a; unsafe-b; unsafe-c ...',
            gettext('Warnings: {details}').format(
                details=' | '.join(gettext(item) for item in (
                    'Warning A', 'Warning B', 'Warning C',
                )),
            ),
        ))
        self.assertEqual(expected, widget.summary.text())
        self.assertNotIn('unsafe-d', widget.summary.text())
        self.assertNotIn('Warning D', widget.summary.text())
        unavailable_actions = ImportActions(
            mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock(), True,
            local_thumbnail_available=False, media_capabilities=capabilities,
        )
        unavailable = QtImport(
            unavailable_actions, mock.Mock(), lambda: None,
            lambda value: value, mock.Mock(),
        )
        self.addCleanup(unavailable.close_view)
        unavailable._show_plan(plan)
        self.assertFalse(unavailable.local_thumbnails.isEnabled())
        self.assertTrue(unavailable.server_thumbnails.isChecked())
        self.assertIn(
            gettext('Thumbnail mode: {mode}').format(
                mode=gettext('Server creates thumbnails.'),
            ),
            unavailable.summary.text(),
        )

    def test_activity_event_table_keeps_reference_labels_and_column_bases(self) -> None:
        """Keep the Recent events table readable like the Tk reference.

        Returns:
            None: Labels and fixed widths match Tk while File and Event share surplus.
        """
        jobs = OperatorPage(
            (
                gettext("Created"), gettext("Source"),
                gettext("Target"), gettext("Result"),
            ),
            gettext("Select a gallery connection to start an import."),
            lambda: None,
        )
        items = OperatorTable((
            gettext("File"), gettext("State"),
            gettext("Tries"), gettext("Result / error"),
        ))
        activity = ActivityPage(
            jobs, items, lambda: None, lambda: None, lambda: None,
            lambda: None, lambda: None, lambda: None,
        )
        self.addCleanup(activity.close)
        self.addCleanup(jobs.close)
        activity.show()
        QApplication.processEvents()
        event_model = activity.table.model()
        labels = [
            event_model.headerData(
                index, Qt.Orientation.Horizontal, Qt.ItemDataRole.DisplayRole,
            )
            for index in range(event_model.columnCount())
        ]
        self.assertEqual(
            labels,
            [
                gettext("Time"), gettext("Status"),
                gettext("File"), gettext("Type"),
                gettext("Event"),
            ],
        )
        header = activity.table.horizontalHeader()
        self.assertEqual(
            [header.sectionSize(index) for index in (0, 1, 3)],
            [
                ACTIVITY_EVENT_COLUMN_WIDTHS[0],
                ACTIVITY_EVENT_COLUMN_WIDTHS[1],
                ACTIVITY_EVENT_COLUMN_WIDTHS[3],
            ],
        )
        surplus = max(0, activity.table.viewport().width() - sum(ACTIVITY_EVENT_COLUMN_WIDTHS))
        file_extra = header.sectionSize(2) - ACTIVITY_EVENT_COLUMN_WIDTHS[2]
        event_extra = header.sectionSize(4) - ACTIVITY_EVENT_COLUMN_WIDTHS[4]
        self.assertEqual(surplus, file_extra + event_extra)
        self.assertLessEqual(abs(file_extra - event_extra), 1)
        self.assertFalse(header.stretchLastSection())

    def test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo(self) -> None:
        """Keep Qt and FlightRecorder moving while one producer is recovered.

        Returns:
            None: One real session and producer generation admit and upload the
                exact 37-photo FIFO after recovery, with the original exclusion,
                verified receipts, recorder progress, and responsive Qt controls.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary).resolve()
            photographs = profile / 'screenshots'
            photographs.mkdir()
            baseline = photographs / 'before-session.png'
            with Image.new('RGB', (4, 4), 'gray') as pixels:
                pixels.save(baseline, format='PNG')

            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://watcher-endurance.example.test/index.php'
            config.api_key = 'isolated endurance credential'
            config.watched_folder = str(photographs)
            config.delete_uploaded_files = True
            config.attach_sim_camera_metadata = False
            store.save(config)
            flights = profile / 'flights'
            flights.mkdir()
            FlightPreferences(recording=True, reports=False).save(flights)

            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            fault_pending = Event()
            producer_faulted = Event()
            recovery_scan_entered = Event()
            recovery_scan_thread_ids: Queue[int] = Queue()
            release_recovery_scan = Event()
            first_upload_entered = Event()
            release_first_receipt = Event()
            incident_captured = Event()
            incident_ids: Queue[tuple[str, str]] = Queue()
            supervisor_failures: list[
                tuple[str, tuple[tuple[str, int], ...]]
            ] = []
            event_loop_ticks: list[float] = []
            uploaded_names: list[str] = []
            upload_lock = threading.Lock()
            expected_names = tuple(
                f'outbreak-{index:02d}.png'
                for index in range(WATCHER_QT_ENDURANCE_PHOTO_COUNT)
            )
            original_discovery = watcher_worker.discover_watch_sources_partial
            original_capture_incident = watcher_worker.capture_watch_incident
            original_supervisor_error_category = (
                watcher_worker._safe_supervisor_error_category
            )

            def record_supervisor_failure(failure: BaseException) -> str:
                """Record safe traceback coordinates and preserve error labeling.

                Args:
                    failure (BaseException): Exception caught by the real Watcher supervisor.
                Returns:
                    str: Original safe category label, without changing production behavior.
                """
                frames = traceback.extract_tb(failure.__traceback__)
                supervisor_failures.append((
                    type(failure).__name__,
                    tuple((frame.name, frame.lineno) for frame in frames[-3:]),
                ))
                return original_supervisor_error_category(failure)

            def controlled_discovery(
                folder: Path, suffixes: set[str], recursive: bool,
            ) -> watch_discovery.WatchDiscoveryResult:
                """Fail one live producer, then hold its recovered scan on a barrier.

                Args:
                    folder (Path): Original session folder passed by the Watcher.
                    suffixes (set[str]): Production image extensions admitted by discovery.
                    recursive (bool): Exact recursion preference captured at Start.
                Returns:
                    WatchDiscoveryResult: Real filesystem observations after release.
                Raises:
                    SystemExit: Simulates one unexpected physical producer exit.
                """
                if fault_pending.is_set():
                    fault_pending.clear()
                    producer_faulted.set()
                    raise SystemExit('Controlled producer termination.')
                if (producer_faulted.is_set()
                        and not recovery_scan_entered.is_set()):
                    recovery_scan_thread_ids.put(threading.get_ident())
                    recovery_scan_entered.set()
                    release_recovery_scan.wait()
                return original_discovery(folder, suffixes, recursive)

            def capture_incident(
                incident_profile: Path,
                session_id: str,
                worker_generation: str,
                producer_generation: int,
                health: WatchHealthSnapshot,
                strategy: str,
                event_state: str,
                *,
                producer_ident: int | None = None,
                consumer_ident: int | None = None,
                admitted_count: int | None = None,
                acknowledged_count: int | None = None,
                unresolved_count: int | None = None,
            ) -> str:
                """Cache real diagnostics before the fixture releases recovery.

                Args:
                    incident_profile (Path): Isolated profile for local incident history.
                    session_id (str): Original capture session identity.
                    worker_generation (str): Stable owning Watcher generation.
                    producer_generation (int): Physical producer generation at failure.
                    health (WatchHealthSnapshot): Cached health before recovery.
                    strategy (str): Selected fixed local recovery strategy.
                    event_state (str): Safe wake, stop and lock-state projection.
                    producer_ident (int | None): Captured producer thread identity.
                    consumer_ident (int | None): Captured consumer thread identity.
                    admitted_count (int | None): Durable admitted queue count.
                    acknowledged_count (int | None): Durable receipt count.
                    unresolved_count (int | None): Unresolved queue count.
                Returns:
                    str: Real bounded incident identifier retained for recovery.
                """
                incident_id = original_capture_incident(
                    incident_profile, session_id, worker_generation,
                    producer_generation, health, strategy, event_state,
                    producer_ident=producer_ident,
                    consumer_ident=consumer_ident,
                    admitted_count=admitted_count,
                    acknowledged_count=acknowledged_count,
                    unresolved_count=unresolved_count,
                )
                incident_ids.put((incident_id, strategy))
                incident_captured.set()
                return incident_id

            flight_client = mock.Mock()
            flight_client.handle = SimpleNamespace(value=1)
            flight_client.last_error = None
            flight_client.running = True
            flight_client.pause_flags = 0
            flight_samples = [0]

            def next_flight_sample() -> tuple[FlightSample, dict[str, str | None]]:
                """Supply genuine recorder samples without a simulator DLL.

                Returns:
                    tuple[FlightSample, dict[str, str | None]]: One synthetic
                        near-surface frame and its non-secret simulator identity.
                """
                flight_samples[0] += 1
                sample = FlightSample(
                    session_elapsed_seconds=0.0,
                    recorded_utc=datetime.now(timezone.utc).isoformat(),
                    simulator_elapsed_seconds=(
                        flight_samples[0] * WATCHER_QT_ENDURANCE_POLL_SECONDS
                    ),
                    agl_m=50.0,
                    vertical_speed_mps=-2.0,
                    on_ground=False,
                )
                return sample, {'simulator': 'Synthetic simulator'}

            flight_client.sample.side_effect = next_flight_sample
            flight_client.stop.side_effect = lambda: setattr(
                flight_client.handle, 'value', 0,
            )
            fake_signal = mock.Mock()
            fake_signal.changed.return_value = False
            fake_signal.failed = False

            def simulated_upload(
                upload_url: str,
                path: Path,
                metadata_fields: dict[str, str],
                file_hash: str = '',
                expected_size: int | None = None,
            ) -> dict[str, object]:
                """Hold the first exact source until its simulated receipt arrives.

                Args:
                    upload_url (str): Original gallery endpoint retained by the session.
                    path (Path): Exact source generation at the FIFO head.
                    metadata_fields (dict[str, str]): Optional captured Flight metadata.
                    file_hash (str): Verified source digest prepared by the Watcher.
                    expected_size (int | None): Exact source size prepared by the Watcher.
                Returns:
                    dict[str, object]: One positive simulated gallery receipt.
                """
                if path.name == expected_names[0]:
                    first_upload_entered.set()
                    release_first_receipt.wait()
                with upload_lock:
                    uploaded_names.append(path.name)
                return {'ok': True, 'uploaded': 1, 'scanned': 1}

            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_state, 'STATE_PATH', profile / 'upload_state.json'),
                mock.patch.object(
                    watcher_worker, 'discover_watch_sources_partial',
                    side_effect=controlled_discovery,
                ),
                mock.patch.object(
                    watcher_worker, 'capture_watch_incident',
                    side_effect=capture_incident,
                ),
                mock.patch.object(
                    watcher_worker, '_safe_supervisor_error_category',
                    side_effect=record_supervisor_failure,
                ),
                mock.patch.object(
                    watcher_worker, 'WATCH_QUEUE_RECONCILE_SECONDS',
                    WATCHER_QT_ENDURANCE_POLL_SECONDS,
                ),
                mock.patch.object(
                    watcher_worker, 'WATCHER_UPDATE_PAUSE_POLL_SECONDS',
                    WATCHER_QT_ENDURANCE_POLL_SECONDS,
                ),
                mock.patch.object(
                    watcher_worker, 'WATCHER_PRODUCER_SUPERVISION_POLL_SECONDS',
                    WATCHER_QT_ENDURANCE_POLL_SECONDS,
                ),
                mock.patch.object(
                    diagnostics_module, '_queue_watch_incident_command',
                ),
                mock.patch.object(
                    watcher_worker.WatcherThread, '_producer_retry_delay',
                    return_value=WATCHER_QT_ENDURANCE_RETRY_SECONDS,
                ),
                mock.patch.object(
                    watcher_worker, 'WatchDirectorySignal',
                    return_value=fake_signal,
                ),
                mock.patch.object(
                    watcher_worker, 'SimConnectCameraClient',
                    return_value=mock.Mock(),
                ),
                mock.patch.object(
                    flight_recorder_module, 'SimConnectFlightClient',
                    return_value=flight_client,
                ),
                ExitStack() as owner_cleanup,
            ):
                owner = MAIN.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
                selected_mode = SimpleNamespace(mode='legacy')
                connections = ConnectionActions(
                    mock.Mock(), mock.Mock(), lambda: selected_mode, lambda: None,
                )
                runtime_settings = RuntimeSettings(
                    config.to_dict,
                    lambda draft: config.to_dict() | draft,
                )
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', config.activity_history_limit,
                    False, capture=owner, runtime_settings=runtime_settings,
                    connections=connections,
                )

                pulse: QTimer | None = None

                def stop_fixture_owners() -> None:
                    """Release fixture barriers and stop owners before teardown.

                    Returns:
                        None: Best-effort bounded cleanup completes while the
                            fake external-I/O providers and temporary profile exist.
                    """
                    release_recovery_scan.set()
                    release_first_receipt.set()
                    if pulse is not None:
                        pulse.stop()
                    worker_owner = owner.worker
                    recorder_owner = owner.recorder
                    if ((worker_owner is not None and worker_owner.is_alive())
                            or (recorder_owner is not None and recorder_owner.is_alive())):
                        try:
                            owner.interrupt()
                        except RuntimeError:
                            # The normal window exit path retains startup work.
                            pass
                    window.exit_window()
                    deadline = time.monotonic() + SCENE_WAIT_MS / 1000
                    while time.monotonic() < deadline:
                        QApplication.processEvents()
                        worker_owner = owner.worker
                        recorder_owner = owner.recorder
                        owners_stopped = (
                            (worker_owner is None or not worker_owner.is_alive())
                            and (recorder_owner is None or not recorder_owner.is_alive())
                        )
                        if owners_stopped and window._shutdown_done:
                            return
                        QTest.qWait(OBSERVATION_MS)

                owner_cleanup.callback(stop_fixture_owners)
                capture = window.capture
                assert capture is not None
                window.show()
                window.show_page('watcher')
                self.wait_for(
                    lambda: capture.target_display.text()
                    == gettext('Upload gallery: ') + gettext('API key')
                    and capture.folder_display.text() == str(photographs),
                    'The native Watcher page lost its saved connection or folder context.',
                )
                pulse = QTimer(window)
                pulse.setInterval(WATCHER_QT_ENDURANCE_QT_PULSE_MS)
                pulse.timeout.connect(lambda: event_loop_ticks.append(time.monotonic()))
                pulse.start()
                self.wait_for(
                    lambda: capture.start_button.isVisible()
                    and capture.start_button.isEnabled() and not capture.busy(),
                    'The native Watcher Start control did not become ready.',
                )
                capture.start_button.click()
                self.wait_for(
                    lambda: owner.worker is not None
                    and owner.recorder is not None
                    and owner.worker.is_alive()
                    and owner.worker.initial_captured
                    and owner.worker._producer_thread is not None
                    and owner.worker._producer_thread.is_alive()
                    and not capture._busy,
                    'The original capture did not complete its verified startup scan.',
                )
                worker = owner.worker
                recorder = owner.recorder
                assert worker is not None and recorder is not None
                assert worker._queue is not None
                self.assertFalse(capture._watch_start_requested)
                self.assertFalse(capture._queued_start)
                self.assertFalse(capture._queued_reset)
                original_producer = worker._producer_thread
                assert original_producer is not None
                self.assertEqual((baseline.resolve(),), tuple(sorted(worker.initial_paths)))
                self.assertEqual(
                    (str(baseline.resolve()),), tuple(worker._queue.data['initial']),
                )
                session_directory = recorder.directory.resolve()
                session_id = str(worker._queue.data['session_id'])
                target_binding = worker._queue.binding
                capture_generation = worker._worker_generation_id
                original_producer_generation = worker._producer_generation
                original_initial_boundary = tuple(worker._queue.data['initial'])
                utc_preference = owner.utc_preference
                utc_enabled = utc_preference.enabled
                worker.stability = mock.Mock()
                worker.stability.stable.return_value = True
                worker.remote_inventory.refresh = mock.Mock(return_value=True)
                worker.remote_inventory.has_hash = mock.Mock(return_value=False)
                worker.remote_inventory.last_error = None
                worker.upload_watched_file = mock.Mock(side_effect=simulated_upload)
                self.wait_for(
                    lambda: recorder._sample_count > 0 and bool(event_loop_ticks),
                    'FlightRecorder or the Qt event loop did not advance before recovery.',
                )
                sample_count_before_outage = recorder._sample_count
                ticks_before_outage = len(event_loop_ticks)
                fault_pending.set()
                owner.refresh()
                self.wait_for(
                    lambda: producer_faulted.is_set()
                    and not original_producer.is_alive()
                    and incident_captured.is_set(),
                    'The producer fault was not captured before recovery.',
                )
                incident_id, incident_strategy = incident_ids.get_nowait()
                self.assertEqual('restart_producer', incident_strategy)
                self.wait_for(
                    lambda: recovery_scan_entered.is_set()
                    and worker._producer_generation
                    == original_producer_generation + 1,
                    'The supervisor did not start one recovered producer generation.',
                )
                replacement_producer_ident = recovery_scan_thread_ids.get_nowait()
                self.assertFalse(original_producer.is_alive())
                self.assertEqual(capture_generation, worker._worker_generation_id)
                self.assertEqual(session_id, str(worker._queue.data['session_id']))
                self.assertEqual(target_binding, worker._queue.binding)
                self.assertEqual(session_directory, worker._queue.path.parent.resolve())
                self.assertEqual(original_initial_boundary, tuple(worker._queue.data['initial']))
                try:
                    self.wait_for(
                        lambda: (
                            worker.health_snapshot().recovery_state == 'retrying'
                            and worker._producer_generation
                            == original_producer_generation + 1
                            and worker._producer_thread is not None
                            and worker._producer_thread.ident
                            == replacement_producer_ident
                            and worker._producer_thread.is_alive()
                        ),
                        'The replacement producer did not enter the retrying state.',
                    )
                except AssertionError as error:
                    facts = worker.health_snapshot()
                    health = owner.watcher_health()
                    producer = worker._producer_thread
                    health_state = (
                        f'status={health.status!r}; reason={health.reason_id!r}; '
                        f'recovery_owner={health.recovery_owner!r}; '
                        f'recovery_state={health.recovery_state!r}; '
                        f'producer_phase_age='
                        f'{health.producer_phase_age_seconds!r}'
                        if health is not None else 'projected health unavailable'
                    )
                    self.fail(
                        f'{error} Health {health_state}; '
                        f'producer_phase={facts.producer_phase!r}; '
                        f'expected_incident={incident_id!r}; '
                        f'incident_strategy={incident_strategy!r}; '
                        f'producer_generation={worker._producer_generation}; '
                        f'producer_ident={producer.ident if producer else None!r}; '
                        f'expected_producer_ident={replacement_producer_ident!r}; '
                        f'producer_alive={producer.is_alive() if producer else False!r}; '
                        f'supervisor_exception={worker._producer_supervisor_error_reported!r}; '
                        f'consumer_supervisor_exception='
                        f'{worker._consumer_supervisor_error_reported!r}; '
                        f'supervisor_failures={supervisor_failures!r}; '
                        f'stop={worker.stop_event.is_set()!r}; '
                        f'drain={worker.drain_event.is_set()!r}; '
                        f'update_pause={worker.update_pause_event.is_set()!r}.'
                    )
                try:
                    self.wait_for(
                        lambda: capture.watcher_state.text().startswith(
                            recovery_text(capture.language, 'watch_recovery_retrying'),
                        ),
                        'The Qt Watcher page did not show automatic recovery.',
                    )
                except AssertionError as error:
                    health = capture._watcher_health
                    state = owner.snapshot()
                    health_state = (
                        f'recovery_owner={health.recovery_owner!r}; '
                        f'recovery_state={health.recovery_state!r}'
                        if health is not None else 'watcher health unavailable'
                    )
                    self.fail(
                        f'{error} Actual Watcher caption='
                        f'{capture.watcher_state.text()!r}; '
                        f'{health_state}; '
                        f'watch_start_requested={capture._watch_start_requested!r}; '
                        f'watcher_starting={state.watcher_starting!r}; '
                        f'capturing={state.capturing!r}; '
                        f'supervisor_failures={supervisor_failures!r}; '
                        f'Qt pulse count={len(event_loop_ticks)}.'
                    )
                self.assertFalse(release_recovery_scan.is_set())
                self.assertTrue(capture.refresh_button.isEnabled())
                capture.refresh_button.click()
                self.wait_for(
                    lambda: worker._producer_wake.is_set() and not capture._busy,
                    'Refresh did not queue a rescan while the original recovery was held.',
                )
                self.assertIs(owner.worker, worker)
                self.assertEqual(original_producer_generation + 1, worker._producer_generation)
                output = (
                    os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                    or os.environ.get('PHP_GALLERY_WATCH_RECOVERY_QA_DIR')
                )
                if output:
                    artifacts = Path(output)
                    artifacts.mkdir(parents=True, exist_ok=True)
                    self.assertTrue(
                        window.grab().save(
                            str(artifacts / 'watcher-producer-recovery.png'),
                        ),
                    )

                outbreak_time_ns = time.time_ns()
                for index, name in enumerate(expected_names):
                    path = photographs / name
                    with Image.new('RGB', (4, 4), (index, 40, 80)) as pixels:
                        pixels.save(path, format='PNG')
                    captured_ns = (
                        outbreak_time_ns
                        + index * WATCHER_QT_ENDURANCE_CAPTURE_STEP_NS
                    )
                    os.utime(path, ns=(captured_ns, captured_ns))
                release_recovery_scan.set()
                self.wait_for(
                    lambda: len(worker._queue.items())
                    == WATCHER_QT_ENDURANCE_PHOTO_COUNT
                    and first_upload_entered.is_set(),
                    'The recovered scan did not durably admit the complete photo cohort.',
                )
                admitted = worker._queue.items()
                admitted_identities = tuple(
                    (item.item_id, item.sequence, item.source.signature, item.source.identity)
                    for item in admitted
                )
                self.assertEqual(
                    expected_names,
                    tuple(Path(item.source.path).name for item in admitted),
                )
                self.assertEqual(
                    tuple(range(1, WATCHER_QT_ENDURANCE_PHOTO_COUNT + 1)),
                    tuple(item.sequence for item in admitted),
                )
                self.assertEqual(len(admitted), len({item.item_id for item in admitted}))
                first_source = Path(admitted[0].source.path)
                self.assertTrue(first_source.is_file())
                self.assertNotEqual('acknowledged', worker._queue.head().state)
                self.wait_for(
                    lambda: recorder._sample_count >= sample_count_before_outage + 2
                    and len(event_loop_ticks) >= ticks_before_outage + 2,
                    'FlightRecorder or the Qt event loop stopped during the receipt hold.',
                )
                self.assertTrue(owner.snapshot().recording)
                self.assertIs(owner.worker, worker)
                self.assertIs(owner.recorder, recorder)
                self.assertIs(owner.utc_preference, utc_preference)
                self.assertEqual(utc_enabled, owner.utc_preference.enabled)
                self.assertTrue(first_source.is_file())
                ticks_before_clear = len(event_loop_ticks)
                self.wait_for(
                    lambda: worker.health_snapshot().recovery_state is None,
                    'Recovery did not clear after the verified scan while receipt was held.',
                )
                self.wait_for(
                    lambda: any(
                        'incident=' + incident_id + ';' in line
                        and '; result=recovered;' in line
                        for line in window._current_live_support_report().splitlines()
                    ),
                    'The captured producer incident did not record its recovery result.',
                )
                self.wait_for(
                    lambda: len(event_loop_ticks) >= ticks_before_clear + 2,
                    'Qt stopped advancing after verified recovery during the receipt hold.',
                )
                self.assertTrue(first_source.is_file())
                self.assertNotEqual('acknowledged', worker._queue.head().state)
                support_snapshot = window._current_live_support_report()
                self.assertIn('incident=' + incident_id, support_snapshot)
                self.assertIn(
                    'producer_generation=' + str(original_producer_generation),
                    support_snapshot,
                )
                self.assertIn('result=recovered', support_snapshot)
                release_first_receipt.set()
                self.wait_for(
                    lambda: all(
                        item.state == 'acknowledged'
                        and item.disposition == 'uploaded'
                        for item in worker._queue.items()
                    ) and len(worker._queue.items()) == WATCHER_QT_ENDURANCE_PHOTO_COUNT,
                    'The original FIFO did not reach one terminal receipt per photo.',
                )
                self.wait_for(
                    lambda: worker.health_snapshot().recovery_state is None,
                    'A complete verified scan did not clear the recovery presentation.',
                )
                completed = worker._queue.items()
                self.assertEqual(
                    admitted_identities,
                    tuple(
                        (item.item_id, item.sequence, item.source.signature, item.source.identity)
                        for item in completed
                    ),
                )
                self.assertEqual(expected_names, tuple(uploaded_names))
                self.assertEqual(len(uploaded_names), len(set(uploaded_names)))
                self.assertNotIn(baseline.name, uploaded_names)
                self.assertTrue(baseline.is_file())
                self.assertEqual(capture_generation, worker._worker_generation_id)
                self.assertEqual(session_id, str(worker._queue.data['session_id']))
                self.assertEqual(target_binding, worker._queue.binding)
                self.assertGreaterEqual(worker._last_receipt_sequence, len(expected_names))
                self.assertEqual(32, len(incident_id))
                owner.interrupt()
                self.wait_for(
                    lambda: not worker.is_alive() and not recorder.is_alive(),
                    'The qualified capture owners did not stop through their normal path.',
                )
                window.exit_window()
                self.wait_for(
                    lambda: window._shutdown_done,
                    'The native Watcher workspace did not close normally.',
                )

    def test_watcher_controls_keep_the_capture_owner_through_interrupt(self) -> None:
        """Exercise native start, re-entry denial, and explicit retained Stop.

        Returns:
            None: Flight and the header reflect the worker, Stop observes the
                request fence, and the window exits after the worker stops.
        """
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        watching = CaptureStatus(
            phase='watching', alive=True, watcher_worker_active=True,
            interrupt_available=True, capturing=True, telemetry=(63.0, 1800.0, 2.0),
        )
        starting = replace(watching, watcher_starting=True)
        for state in (
            watching,
            replace(watching, phase='stalled'),
            replace(watching, phase='draining', capturing=False, finishing=True),
            starting,
            CaptureStatus(resume_available=True),
        ):
            self.assertFalse(capture_start_action_visible(state))
        start_entered = Event()
        release_start = Event()

        def hold_start_until_released() -> None:
            """Hold Watcher startup while the native busy state is observed.

            Returns:
                None: Publishes an active worker still scanning its initial folder.
            """
            start_entered.set()
            # Event.wait takes seconds; SCENE_WAIT_MS remains the shared bound.
            if not release_start.wait(SCENE_WAIT_MS / 1000):
                raise RuntimeError('Synthetic Watcher start was not released.')
            commands.snapshot.return_value = starting

        commands.start.side_effect = hold_start_until_released
        commands.interrupt.side_effect = lambda: setattr(
            commands.snapshot, 'return_value', CaptureStatus(phase='idle'),
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 100, False, capture=commands)
            self.addCleanup(window.shutdown)
            self.addCleanup(release_start.set)
            capture = window.capture
            assert capture is not None
            window.show()
            window.show_page('watcher')
            capture.start_button.click()
            self.wait_for(lambda: start_entered.is_set()
                          and capture.watcher_start_progress.isVisible())
            self.assertEqual(gettext('Starting Watcher…'), capture.start_button.text())
            self.assertEqual(gettext('Starting Watcher…'), capture.watcher_state.text())
            capture_action = capture.import_capture_actions()
            self.assertEqual(gettext('Starting Watcher…'), capture_action[0])
            self.assertIsNone(capture_action[1])
            self.assertEqual(
                WATCHER_START_PROGRESS_RANGE[0],
                capture.watcher_start_progress.minimum(),
            )
            self.assertEqual(
                WATCHER_START_PROGRESS_RANGE[1],
                capture.watcher_start_progress.maximum(),
            )
            self.assertFalse(capture.start_button.isVisible())
            capture.start()
            self.assertEqual(1, commands.start.call_count)
            release_start.set()
            self.wait_for(lambda: not capture._busy)
            self.assertTrue(capture.watcher_start_progress.isVisible())
            self.assertEqual(gettext('Starting Watcher…'), capture.watcher_state.text())
            commands.snapshot.return_value = watching
            capture._poll()
            self.wait_for(lambda: capture.interrupt_button.isEnabled())
            self.assertFalse(capture.watcher_start_progress.isVisible())
            self.assertEqual(
                recovery_text(capture.language, 'watch_active'),
                capture.watcher_state.text(),
            )
            self.assertFalse(capture.start_button.isVisible())
            capture._queued_start = True
            capture._poll()
            self.assertTrue(capture._queued_start)
            capture._queued_start = False
            capture.start()
            self.assertEqual(1, commands.start.call_count)
            self.assertEqual(
                capture.finish_button.text(), capture.import_capture_actions()[0],
            )
            self.assertTrue(window.operator_busy())
            self.assertTrue(window._monitor_active)
            self.assertEqual('IAS 122 kt · ALT 5,906 ft · V/S +394 fpm', capture.instrument.text())
            self.assertFalse(capture.start_button.isEnabled())
            self.assertFalse(capture.start_button.isVisible())
            window.restart()
            self.assertFalse(window.restart_requested)
            commands.snapshot.return_value = CaptureStatus(
                phase='finishing', alive=True, watcher_worker_active=True, finishing=True,
            )
            capture._poll()
            self.assertTrue(capture.interrupt_button.isHidden())
            commands.interrupt.assert_not_called()
            commands.snapshot.return_value = watching
            capture._poll()
            with mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes):
                capture.interrupt_button.click()
            self.wait_for(lambda: capture.review_button.isEnabled() and not capture.busy())
            self.assertFalse(window._monitor_active)
            commands.start.assert_called_once_with()
            commands.interrupt.assert_called_once_with()
            commands.recover.assert_not_called()
            commands.snapshot.return_value = CaptureStatus(resume_available=True)
            capture._poll()
            self.assertFalse(capture.start_button.isVisible())
            self.assertTrue(capture.resume_button.isVisible())
            capture.start()
            self.assertEqual(1, commands.start.call_count)

            language = current_language()
            try:
                configure_language('cs')
                stopped_message = 'Watcher stopped; pending photographs are retained.'
                translated = gettext(stopped_message)
                self.assertNotEqual(stopped_message, translated)
                commands.events.put(('info', stopped_message))
                window.statusBar().clearMessage()
                capture._poll()
                self.assertEqual(translated, window.latest_activity.text())
            finally:
                configure_language(language)
            self.exit_window_and_drain_profile(window)
            self.wait_for(lambda: not window.isVisible())

        lower_owner = object.__new__(watcher_desktop.DesktopCapture)
        lower_owner.worker = mock.Mock(is_alive=mock.Mock(return_value=True))
        lower_owner.recorder = None
        lower_owner.finalizer = None
        lower_owner._revocation_operation = None
        lower_owner._context_cleanup = None
        retained_target = object()
        lower_owner.contextual_target = retained_target
        lower_owner._start_cancel_lock = threading.Condition()
        with self.assertRaisesRegex(
            RuntimeError,
            gettext('Wait for the current Watcher operation to finish.'),
        ):
            lower_owner._start_command()
        self.assertIs(retained_target, lower_owner.contextual_target)

    def test_watcher_progress_opens_review_before_optional_remote_preview(self) -> None:
        """Verify live uncertain Finish and side-by-side authorized evidence.

        Returns:
            None: Issue 381's decision controls stay usable before media
                arrives, and an observation cannot enable receipt confirmation.
        """
        # Exceed the recovery label's 160-character display cap with one token.
        snapshot = WatchRecoverySnapshot(
            item_id='exact-head', sequence=444,
            source_path=('f' * 164) + '.png',
            source_signature='source-generation', source_size=174,
            source_mtime_ns=1, sha256='a' * 64, state='uncertain',
            target_binding='b' * 64, session_id='capture-session',
            pending_count=81, acknowledged_count=443, skipped_count=0,
            last_confirmed='443', last_confirmed_sequence=443,
            last_confirmed_at=1.0, progress='443 acknowledged', progress_at=1.0,
            phase='upload', http_status=503, captured_at=1.0, expected_mode='linked',
            scope='upload', review_blocked_by_earlier_upload=False,
            retained_stop=False, prior_blocker_marker='', prior_blocker_path='',
            prior_blocker_sha256='', prior_blocker_target_binding='b' * 64,
            error='Upload result unknown.',
        )
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        previews: list[bytes] = []
        for color in ('green', 'blue'):
            with BytesIO() as encoded, Image.new('RGB', MEDIA_THUMBNAIL_SIZE, color) as pixels:
                pixels.save(encoded, format='PNG')
                previews.append(encoded.getvalue())
        local_body, remote_body = previews
        commands.review.return_value = CaptureReview(
            snapshot, False, True, local_body, 'Gallery',
        )
        remote_started = Event()
        release_remote = Event()

        def hold_remote(review: CaptureReview, cancel: Event) -> tuple[bytes, str] | None:
            """Hold authorized comparison data after the local dialog is ready.

            Args:
                review (CaptureReview): Immutable displayed decision witness.
                cancel (Event): Current dialog cancellation fence.

            Returns:
                tuple[bytes, str] | None: Synthetic observation or cancelled read.
            """
            if review.snapshot != snapshot:
                raise AssertionError('Unexpected reviewed head.')
            remote_started.set()
            if not release_remote.wait(SCENE_WAIT_MS / 1000) or cancel.is_set():
                return None
            return remote_body, 'observation'

        commands.review_remote.side_effect = hold_remote
        language = current_language()
        configure_language('cs')
        self.addCleanup(configure_language, language)
        with tempfile.TemporaryDirectory() as folder:
            save_ui_language(Path(folder), 'cs')
            target_label = 'Bergen coast gallery'
            source_folder = r'C:\Users\QtFixture\Pictures\Flights\2026-12-09'
            runtime_values = vars(MAIN.WatcherConfig(watched_folder=source_folder))
            runtime_settings = RuntimeSettings(
                load=lambda: dict(runtime_values),
                save=lambda values: dict(values),
            )
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), lambda: None,
                lambda: SimpleNamespace(title=target_label),
            )
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 100, False,
                capture=commands, runtime_settings=runtime_settings,
                connections=connections,
            )
            capture = window.capture
            assert capture is not None
            try:
                window.show()
                window.show_page('watcher')
                self.wait_for(
                    lambda: capture.target_display.text()
                    == gettext('Upload gallery: ') + target_label
                    and capture.folder_display.text() == source_folder,
                    'The Watcher workspace did not read its synthetic saved context.',
                )
                commands.snapshot.return_value = CaptureStatus(
                    phase='draining', alive=True, watcher_worker_active=True,
                    finishing=True, interrupt_available=True,
                )
                commands.review.return_value = CaptureReview(
                    replace(snapshot, transport_active=True), False, True,
                    local_body, 'Gallery',
                )
                commands.events.put({'kind': 'watch_queue', 'payload': {
                    'head_id': snapshot.item_id, 'head_sequence': snapshot.sequence,
                    'head_file': 'Bergen taxi at sunrise.png',
                    'queued_count': snapshot.pending_count,
                    'state': 'uncertain', 'head_phase': 'upload',
                    'dispatch_active': True,
                }})
                capture._poll()
                retired_worker = object()
                current_worker = object()
                commands.watcher_worker_identity.return_value = id(current_worker)
                commands.events.put({'kind': 'watch_queue', 'payload': {
                    'worker': retired_worker, 'head_id': 'retired-head',
                    'head_sequence': 1, 'head_file': 'retired.png',
                    'queued_count': 999, 'state': 'blocked',
                }})
                capture._poll()
                self.assertEqual(str(snapshot.pending_count), capture._header_count)
                self.assertIn(str(snapshot.pending_count), capture.queue_count.text())
                self.assertTrue(capture.queue_reason.isVisible())
                self.assertTrue(capture.head.isVisible())
                self.assertIn('Bergen taxi at sunrise.png', capture.head.text())
                self.assertEqual(
                    gettext('Refresh upload queue'), capture.refresh_button.text(),
                )
                self.assertEqual(
                    gettext('Interrupt and keep queue'), capture.interrupt_button.text(),
                )
                output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                if output:
                    artifacts = Path(output)
                    artifacts.mkdir(parents=True, exist_ok=True)
                for size, image_name in (
                    (WATCHER_WORKSPACE_NARROW_SIZE, 'watcher-workspace-narrow.png'),
                    (WATCHER_WORKSPACE_ULTRAWIDE_SIZE, 'watcher-workspace-ultrawide.png'),
                ):
                    window.resize(*size)
                    self.application.processEvents()
                    if size == WATCHER_WORKSPACE_ULTRAWIDE_SIZE:
                        # The physical desktop clamps top-level windows. Give
                        # the real scroll area a fixed virtual viewport instead
                        # of scaling a smaller screenshot after capture.
                        window._watcher_scroll.setFixedSize(*size)
                        self.application.processEvents()
                    self.application.processEvents()
                    self.assertEqual(
                        gettext('Upload gallery: ') + target_label,
                        capture.target_display.text(),
                    )
                    self.assertEqual(
                        source_folder,
                        capture.folder_display.text(),
                    )
                    self.assertEqual(
                        0, window._watcher_scroll.horizontalScrollBar().maximum(),
                    )
                    card_positions: list[int] = []
                    card_widths: list[int] = []
                    for object_name in (
                        'watcherCurrentCard', 'watcherQueueCard',
                        'watcherFlightCard', 'watcherMaintenanceCard',
                    ):
                        card = capture.findChild(QFrame, object_name)
                        self.assertIsNotNone(card, object_name)
                        assert card is not None
                        self.assertLessEqual(
                            card.width(), CAPTURE_WORKSPACE_MAX_WIDTH_PX, object_name,
                        )
                        self.assertLessEqual(card.geometry().right(), capture.width())
                        card_positions.append(card.y())
                        card_widths.append(card.width())
                    self.assertEqual(sorted(card_positions), card_positions)
                    self.assertEqual(1, len(set(card_widths)))
                    screenshot = (
                        window._watcher_scroll.grab()
                        if size == WATCHER_WORKSPACE_ULTRAWIDE_SIZE
                        else window.grab()
                    )
                    self.assertEqual(size[0], screenshot.width())
                    self.assertEqual(size[1], screenshot.height())
                    if output:
                        self.assertTrue(screenshot.save(str(artifacts / image_name)))
                capture.start()
                window._start_watcher_from_tray()
                commands.start.assert_not_called()
                self.assertFalse(capture.start_button.isVisible())
                if window._tray_start_watcher_action is not None:
                    window._refresh_tray_capture_actions()
                    self.assertFalse(window._tray_start_watcher_action.isVisible())
                    self.assertFalse(window._tray_start_watcher_action.isEnabled())
                capture.show_progress()
                self.assertTrue(capture.review_button.isEnabled())
                self.assertTrue(capture._progress_continue.isEnabled())
                self.assertEqual(
                    recovery_text(capture.language, 'watch_needs_attention'),
                    capture._progress_phase.text(),
                )
                capture._busy = True
                capture._progress_continue.click()
                self.wait_for(lambda: capture._review_dialog is not None)
                active_dialog = capture._review_dialog
                assert active_dialog is not None
                self.assertIsNone(active_dialog.findChild(
                    QPushButton, 'watchRecovery-skip',
                ))
                for decision in ('receipt', 'approve', 'earlier', 'continue'):
                    self.assertIsNone(active_dialog.findChild(
                        QPushButton, f'watchRecovery-{decision}',
                    ))
                self.assertFalse(remote_started.is_set())
                remote_caption = active_dialog.findChild(
                    QLabel, 'watchRecoveryRemoteCaption',
                )
                assert remote_caption is not None
                self.assertEqual(
                    recovery_text(capture.language, 'watch_review_remote_wait'),
                    remote_caption.text(),
                )
                self.assertNotEqual(
                    recovery_text(capture.language, 'watch_recovery_transport_active'),
                    remote_caption.text(),
                )
                primary_reason = recovery_text(
                    capture.language, 'watch_recovery_transport_active',
                )
                self.assertTrue(any(
                    label is not remote_caption and primary_reason in label.text()
                    for label in active_dialog.findChildren(QLabel)
                ))
                self.assertGreaterEqual(
                    remote_caption.height(),
                    remote_caption.heightForWidth(remote_caption.width()),
                )
                output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                if output:
                    artifacts = Path(output)
                    artifacts.mkdir(parents=True, exist_ok=True)
                    self.assertTrue(active_dialog.grab().save(
                        str(artifacts / 'watcher-review-active.png'),
                    ))
                active_dialog.resize(*RECOVERY_REVIEW_NARROW_SIZE)
                self.application.processEvents()
                self.assertGreaterEqual(
                    remote_caption.height(),
                    remote_caption.heightForWidth(remote_caption.width()),
                )
                active_scroll = active_dialog.findChild(QScrollArea)
                assert active_scroll is not None
                self.assertEqual(0, active_scroll.horizontalScrollBar().maximum())
                if output:
                    self.assertTrue(active_dialog.grab().save(
                        str(artifacts / 'watcher-review-active-narrow.png'),
                    ))
                active_dialog.reject()
                capture._busy = False
                stabilizing = replace(
                    snapshot, state='stabilizing', phase='stability',
                    http_status=None,
                )
                commands.review.return_value = CaptureReview(
                    stabilizing, False, False, None, 'Gallery',
                )
                capture.review()
                self.wait_for(lambda: capture._review_dialog is not None)
                stable_dialog = capture._review_dialog
                assert stable_dialog is not None
                stable_skip = stable_dialog.findChild(
                    QPushButton, 'watchRecovery-skip',
                )
                self.assertIsNotNone(stable_skip)
                assert stable_skip is not None
                self.assertTrue(stable_skip.isEnabled())
                stable_dialog.reject()
                commands.events.put({'kind': 'watch_queue', 'payload': {
                    'head_id': snapshot.item_id,
                    'head_sequence': snapshot.sequence,
                    'head_file': snapshot.source_path,
                    'queued_count': snapshot.pending_count,
                    'state': 'retry_wait', 'head_phase': 'upload',
                    'dispatch_active': False,
                }})
                capture._poll()
                self.assertEqual('', capture._queue_review_state)
                commands.review.return_value = CaptureReview(
                    replace(snapshot, transport_active=False), False, True,
                    local_body, 'Gallery',
                )
                commands.watcher_health.return_value = project_watch_health(
                    WatchHealthFacts(
                        pending_count=1, first_pending_monotonic=0.0,
                        physical_transport_active=False,
                    ), now_monotonic=200.0, now_wall=10_000.0,
                )
                commands.events.put({'kind': 'watch_queue', 'payload': {
                    'head_id': snapshot.item_id, 'head_sequence': snapshot.sequence,
                    'head_file': snapshot.source_path, 'queued_count': snapshot.pending_count,
                    'state': 'uncertain', 'head_phase': 'upload',
                    'dispatch_active': False,
                }})
                capture._poll()
                self.assertTrue(capture._progress_continue.isEnabled())
                self.assertTrue(capture.queue_reason.isVisible())
                self.assertEqual(
                    recovery_text(
                        capture.language,
                        'watch_health_reason_consumer_no_progress',
                    ), capture.queue_reason.text(),
                )
                self.assertIn(
                    recovery_text(capture.language, 'watch_health_stalled'),
                    capture.review_button.toolTip(),
                )
                capture._watcher_health = project_watch_health(
                    WatchHealthFacts(
                        pending_count=1, first_pending_monotonic=0.0,
                        physical_transport_active=True,
                        lifecycle_wait=True,
                        lifecycle_phase='physical_transport_exit',
                        lifecycle_started_monotonic=190.0,
                        retry_at_wall=10_123.0,
                    ), now_monotonic=200.0, now_wall=10_000.0,
                )
                health_detail = capture._health_tooltip()
                self.assertIn(
                    recovery_text(
                        capture.language,
                        'watch_health_phase_physical_transport_exit',
                    ), health_detail,
                )
                self.assertIn(
                    recovery_text(
                        capture.language, 'watch_health_owner_transport',
                    ), health_detail,
                )
                self.assertIn(
                    recovery_text(capture.language, 'watch_health_waiting'),
                    health_detail,
                )
                self.assertIn(
                    recovery_text(capture.language, 'watch_health_deadline_at').format(
                        timestamp=time.strftime('%H:%M:%S', time.localtime(10_123.0)),
                    ), health_detail,
                )
                assert capture._watcher_health is not None
                capture._watcher_health = replace(
                    capture._watcher_health, retry_at_wall=1e300,
                )
                self.assertIn(
                    recovery_text(
                        capture.language, 'watch_health_deadline_unavailable',
                    ), capture._health_tooltip(),
                )
                capture._progress_continue.click()
                self.wait_for(lambda: remote_started.is_set() and capture._review_dialog is not None)
                dialog = capture._review_dialog
                assert dialog is not None
                local = dialog.findChild(QLabel, 'watchRecoveryLocalImage')
                remote = dialog.findChild(QLabel, 'watchRecoveryRemoteImage')
                caption = dialog.findChild(QLabel, 'watchRecoveryRemoteCaption')
                skip = dialog.findChild(QPushButton, 'watchRecovery-skip')
                self.assertTrue(skip.isEnabled())
                self.assertFalse(local.pixmap().isNull())
                unloaded = remote.pixmap()
                self.assertTrue(unloaded is None or unloaded.isNull())
                release_remote.set()
                self.wait_for(lambda: not remote.pixmap().isNull())
                self.assertLess(remote.x(), local.x())
                # Top-left source pixel distinguishes the two synthetic previews.
                self.assertEqual(QColor('green'), local.pixmap().toImage().pixelColor(0, 0))
                self.assertEqual(QColor('blue'), remote.pixmap().toImage().pixelColor(0, 0))
                self.assertEqual(
                    recovery_text(capture.language, 'watch_recovery_remote_observation'),
                    caption.text(),
                )
                self.assertIsNone(dialog.findChild(QPushButton, 'watchRecovery-receipt'))
                scroll = dialog.findChild(QScrollArea)
                assert scroll is not None
                output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                if output:
                    artifacts = Path(output)
                    artifacts.mkdir(parents=True, exist_ok=True)
                    self.assertTrue(dialog.grab().save(str(artifacts / 'watcher-review.png')))
                dialog.resize(*RECOVERY_REVIEW_NARROW_SIZE)
                self.application.processEvents()
                self.assertEqual(0, scroll.horizontalScrollBar().maximum())
                scroll.ensureWidgetVisible(remote)
                self.application.processEvents()
                viewport = scroll.viewport().rect()
                for preview in (remote, local):
                    top_left = preview.mapTo(scroll.viewport(), QPoint(0, 0))
                    bottom_right = preview.mapTo(
                        scroll.viewport(), QPoint(preview.width() - 1, preview.height() - 1),
                    )
                    self.assertTrue(viewport.contains(top_left))
                    self.assertTrue(viewport.contains(bottom_right))
                self.assertTrue(skip.isVisibleTo(dialog))
                self.assertTrue(dialog.rect().contains(skip.geometry()))
                if output:
                    self.assertTrue(dialog.grab().save(
                        str(artifacts / 'watcher-review-narrow.png'),
                    ))
                dialog.reject()
                commands.decide.assert_not_called()
                head_payload = {
                    'head_id': snapshot.item_id,
                    'head_sequence': snapshot.sequence,
                    'head_file': snapshot.source_path,
                    'queued_count': snapshot.pending_count,
                }
                for queue_state in ('blocked', 'auth_required', 'missing'):
                    commands.events.put({'kind': 'watch_queue', 'payload': {
                        **head_payload, 'state': queue_state, 'head_phase': 'upload',
                        'reason': 'Gallery access requires review.',
                        'dispatch_active': False,
                    }})
                    capture._poll()
                    self.assertEqual(
                        tr(capture.language, 'phase_error'),
                        capture._progress_phase.text(),
                    )
                    self.assertNotEqual(
                        recovery_text(capture.language, 'watch_needs_attention'),
                        capture._progress_phase.text(),
                    )
                    self.assertEqual(
                        recovery_text(capture.language, 'force_continue_watch'),
                        capture._progress_continue.text(),
                    )
                    self.assertTrue(capture._progress_continue.isEnabled())
                    if queue_state == 'blocked':
                        review_calls = commands.review.call_count
                        previous_dialog = capture._review_dialog
                        capture._progress_continue.click()
                        self.wait_for(lambda: (
                            commands.review.call_count == review_calls + 1
                            and capture._review_dialog is not None
                            and capture._review_dialog is not previous_dialog
                            and capture._review_dialog.isVisible()
                        ))
                        assert capture._review_dialog is not None
                        capture._review_dialog.reject()
                    commands.events.put({'kind': 'watch_queue', 'payload': {
                        **head_payload, 'state': queue_state, 'head_phase': 'upload',
                        'reason': 'Gallery access requires review.',
                        'dispatch_active': True,
                    }})
                    capture._poll()
                    self.assertTrue(capture._progress_continue.isEnabled())
                for head_phase, actionable in (('upload', False), ('source', True)):
                    commands.events.put({'kind': 'watch_queue', 'payload': {
                        **head_payload, 'state': 'retry_wait', 'head_phase': head_phase,
                        'reason': 'Retry is scheduled.', 'dispatch_active': False,
                    }})
                    capture._poll()
                    self.assertEqual(
                        actionable, capture._progress_continue.isVisible(),
                    )
                    if actionable:
                        self.assertEqual(
                            tr(capture.language, 'phase_error'),
                            capture._progress_phase.text(),
                        )
                    else:
                        self.assertNotEqual(
                            recovery_text(capture.language, 'force_continue_watch'),
                            capture._progress_continue.text(),
                        )
            finally:
                release_remote.set()
                commands.snapshot.return_value = CaptureStatus()
                capture._poll()
                self.exit_window_and_drain_profile(window)

    def test_qt_review_pins_the_secondary_upload_blocker(self) -> None:
        """Keep earlier-upload identity visible above scrollable evidence.

        Returns:
            None: The blocker remains fully inside the dialog at desktop and
                narrow widths, with screenshots emitted for native hosted review.
        """
        snapshot = WatchRecoverySnapshot(
            item_id='current-head', sequence=12,
            source_path='current.png', source_signature='current-generation',
            source_size=128, source_mtime_ns=1, sha256='a' * 64,
            state='blocked', target_binding='b' * 64, session_id='capture-12',
            pending_count=2, acknowledged_count=10, skipped_count=0,
            last_confirmed='10', last_confirmed_sequence=10,
            last_confirmed_at=1.0, progress='10 acknowledged', progress_at=1.0,
            phase='review', http_status=None, captured_at=1.0,
            expected_mode='linked', scope='upload',
            review_blocked_by_earlier_upload=True, retained_stop=False,
            prior_blocker_marker='prior-marker-7',
            prior_blocker_path='older-upload.png',
            prior_blocker_sha256='c' * 64,
            prior_blocker_target_binding='d' * 64,
            error='Earlier linked upload has an unknown result; review required.',
            transport_active=True,
        )
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        review = CaptureReview(snapshot, False, False, None, 'Gallery')
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 100, False, capture=commands,
            )
            capture = window.capture
            assert capture is not None
            try:
                window.show()
                window.show_page('watcher')
                capture._show_review(review, None)
                self.application.processEvents()
                dialog = capture._review_dialog
                assert dialog is not None
                blocker = dialog.findChild(QFrame, 'watchRecoveryPriorBlocker')
                label = dialog.findChild(QLabel, 'watchRecoveryPriorBlockerText')
                identity = dialog.findChild(QLabel, 'watchRecoveryPriorIdentityText')
                scroll = dialog.findChild(QScrollArea)
                assert (blocker is not None and label is not None
                        and identity is not None and scroll is not None)
                self.assertIn('unknown result', label.text())
                self.assertIn('prior-marker-7', identity.text())
                identity_text = identity.text().replace('\u200b', '')
                self.assertIn('c' * 64, identity_text)
                self.assertGreaterEqual(label.height(), label.sizeHint().height())
                self.assertIn('older-upload.png', identity.text())
                output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                if output:
                    artifacts = Path(output)
                    artifacts.mkdir(parents=True, exist_ok=True)
                    self.assertTrue(dialog.grab().save(str(
                        artifacts / 'watcher-review-prior-blocker.png',
                    )))
                for width, height, screenshot in (
                    (*RECOVERY_REVIEW_NARROW_SIZE,
                     'watcher-review-prior-blocker-narrow.png'),
                    (OVERLAY_WIDTH_PX, OVERLAY_HEIGHT_PX,
                     'watcher-review-prior-blocker-desktop.png'),
                ):
                    dialog.resize(width, height)
                    self.application.processEvents()
                    dialog_rect = dialog.rect()
                    blocker_top = blocker.mapTo(dialog, QPoint(0, 0))
                    blocker_bottom = blocker.mapTo(
                        dialog, QPoint(blocker.width() - 1, blocker.height() - 1),
                    )
                    identity_top = identity.mapTo(dialog, QPoint(0, 0))
                    identity_bottom = identity.mapTo(
                        dialog,
                        QPoint(identity.width() - 1, identity.height() - 1),
                    )
                    scroll_top = scroll.mapTo(dialog, QPoint(0, 0))
                    self.assertTrue(dialog_rect.contains(blocker_top))
                    self.assertTrue(dialog_rect.contains(blocker_bottom))
                    self.assertTrue(label.isVisibleTo(dialog))
                    self.assertTrue(identity.isVisibleTo(dialog))
                    self.assertTrue(dialog_rect.contains(identity_top))
                    self.assertTrue(dialog_rect.contains(identity_bottom))
                    self.assertGreaterEqual(
                        label.height(), label.sizeHint().height(),
                    )
                    self.assertGreater(scroll_top.y(), blocker_bottom.y())
                    self.assertEqual(0, scroll.horizontalScrollBar().maximum())
                    if output:
                        self.assertTrue(dialog.grab().save(
                            str(artifacts / screenshot),
                        ))
            finally:
                self.exit_window_and_drain_profile(window)

    def test_retained_stop_projection_keeps_live_review_available(self) -> None:
        """Keep passive Review open while retained cutoff publication is pending.

        Returns:
            None: Stop cannot be repeated during publication, while the live
                Watcher remains available to the separate read-only review lane.
        """
        snapshot = WatchRecoverySnapshot(
            item_id='review-head', sequence=4, source_path='pending.png',
            source_signature='source-generation', source_size=128,
            source_mtime_ns=1, sha256='a' * 64, state='blocked',
            target_binding='b' * 64, session_id='capture-4', pending_count=1,
            acknowledged_count=3, skipped_count=0, last_confirmed='3',
            last_confirmed_sequence=3, last_confirmed_at=1.0,
            progress='3 acknowledged', progress_at=1.0, phase='upload',
            http_status=503, captured_at=1.0, expected_mode='linked',
            scope='upload', review_blocked_by_earlier_upload=False,
            retained_stop=True, prior_blocker_marker='', prior_blocker_path='',
            prior_blocker_sha256='', prior_blocker_target_binding='b' * 64,
            error='Upload result unknown.', transport_active=True,
        )
        state = CaptureStatus(
            phase='draining', alive=True, watcher_worker_active=True,
            interrupt_available=True,
        )
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = state
        commands.report_target.return_value = None
        commands.watcher_health.return_value = None
        commands.lifecycle_snapshot.return_value = SimpleNamespace(
            retained_stop_requested=True, retained_stop_publishing=True,
            retained_stop_durable=False, retained_stop_error='',
            physical_transport_active=True,
        )
        commands.review.return_value = CaptureReview(
            snapshot, False, False, None, 'Gallery',
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 100, False, capture=commands,
            )
            capture = window.capture
            assert capture is not None
            try:
                window.show()
                window.show_page('watcher')
                capture._poll()
                self.assertTrue(capture.review_button.isEnabled())
                self.assertFalse(capture.interrupt_button.isEnabled())
                self.assertEqual(
                    gettext('Saving the Watcher stop; pending uploads remain protected.'),
                    capture.watcher_state.text(),
                )
                capture.review()
                self.wait_for(lambda: capture._review_dialog is not None)
                assert capture._review_dialog is not None
                self.assertTrue(capture._review_dialog.isVisible())
                commands.review.assert_called_once_with()
                commands.events.put({
                    'kind': 'watch_stop_retained',
                    'payload': {'worker': commands.worker, 'error': ''},
                })
                capture._poll()
                self.assertEqual(
                    gettext('Watcher stop saved; pending uploads were retained.'),
                    capture.status.text(),
                )
            finally:
                commands.snapshot.return_value = CaptureStatus()
                commands.lifecycle_snapshot.return_value = None
                if capture._review_dialog is not None:
                    capture._review_dialog.reject()
                self.exit_window_and_drain_profile(window)

    def test_recovery_intent_pending_blocks_qt_review_decisions(self) -> None:
        """Keep committed recovery intent inspectable without stale actions.

        Returns:
            None: Qt shows the fixed retained/retry guidance and only allows
                closing the passive dialog while intent awaits repair.
        """
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        commands.watcher_health.return_value = None
        commands.lifecycle_snapshot.return_value = None
        commands.review_remote.return_value = None
        snapshot = WatchRecoverySnapshot(
            item_id='intent-head', sequence=4, source_path='pending.png',
            source_signature='source-generation', source_size=128,
            source_mtime_ns=1, sha256='a' * 64, state='uncertain',
            target_binding='b' * 64, session_id='capture-4', pending_count=1,
            acknowledged_count=3, skipped_count=0, last_confirmed='3',
            last_confirmed_sequence=3, last_confirmed_at=1.0,
            progress='3 acknowledged', progress_at=1.0, phase='upload',
            http_status=None, captured_at=1.0, expected_mode='linked',
            scope='upload', review_blocked_by_earlier_upload=False,
            retained_stop=True, prior_blocker_marker='', prior_blocker_path='',
            prior_blocker_sha256='', prior_blocker_target_binding='',
            error='Recovery decision needs repair.', recovery_intent_pending=True,
        )
        commands.review.return_value = CaptureReview(
            snapshot, True, True, None, 'Gallery', repairing=True,
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 100, False, capture=commands,
            )
            capture = window.capture
            assert capture is not None
            repair_window = None
            try:
                capture._show_review(commands.review.return_value, None)
                dialog = capture._review_dialog
                assert dialog is not None
                close_button = next((button for button in dialog.findChildren(
                    QPushButton,
                ) if button.text() == recovery_text(
                    capture.language, 'watch_recovery_cancel',
                )), None)
                self.assertIsNotNone(
                    close_button,
                    'Passive Review must expose its existing localized Close action.',
                )
                for decision in ('receipt', 'approve', 'earlier', 'continue', 'skip'):
                    self.assertIsNone(dialog.findChild(
                        QPushButton, f'watchRecovery-{decision}',
                    ))
                self.assertIsNone(dialog.findChild(
                    QPushButton, 'watchRecovery-repair',
                ))
                self.assertTrue(any(
                    recovery_text('en', 'watch_recovery_auto_repair')
                    in label.text()
                    for label in dialog.findChildren(QLabel)
                ))
                self.assertTrue(snapshot.retained_stop)
                self.assertTrue(snapshot.recovery_intent_pending)
                assert close_button is not None
                close_button.click()
                QApplication.processEvents()
                self.assertIsNone(capture._review_dialog)
                self.exit_window_and_drain_profile(window)

                repair_review = CaptureReview(
                    snapshot, False, False, None, 'Gallery', True,
                )
                repair_window = QtWindow(
                    Path(folder), MAIN.APP_VERSION, '', 100, False,
                    capture=commands,
                )
                repair_capture = repair_window.capture
                assert repair_capture is not None
                repair_capture._show_review(repair_review, None)
                dialog = repair_capture._review_dialog
                assert dialog is not None
                repair_button = dialog.findChild(
                    QPushButton, 'watchRecovery-repair',
                )
                self.assertIsNotNone(
                    repair_button, 'Verified saved intent must expose exact Retry.',
                )
                repair_capture._confirm = mock.Mock(return_value=True)
                repair_capture._submit = mock.Mock(side_effect=lambda command: command())
                assert repair_button is not None
                repair_button.click()
                commands.decide.assert_called_once_with(repair_review, 'repair')
            finally:
                commands.snapshot.return_value = CaptureStatus()
                commands.lifecycle_snapshot.return_value = None
                if capture._review_dialog is not None:
                    capture._review_dialog.reject()
                if repair_window is not None:
                    repair_capture = repair_window.capture
                    if (repair_capture is not None
                            and repair_capture._review_dialog is not None):
                        repair_capture._review_dialog.reject()
                    self.exit_window_and_drain_profile(repair_window)
                self.exit_window_and_drain_profile(window)

    def test_real_transport_keeps_qt_activity_review_and_retained_source(self) -> None:
        """Keep the real Watcher owner visible through a held linked request.

        Returns:
            None: Activity and passive Review remain available while retained
                Stop is read back, a second writer is refused, and one exact
                late response is acknowledged without deleting its original.
        """
        request_entered = Event()
        response_release = Event()
        received_bodies: list[bytes] = []
        response_body = json.dumps({
            'ok': True, 'gallery_id': 42, 'uploaded': 1, 'scanned': 0,
            'image_ids': [73], 'filenames': ['held-original.png'],
            'upload_evidence': 'fresh_insert_v1',
        }).encode('utf-8')

        class HeldUploadHandler(http.server.BaseHTTPRequestHandler):
            """Hold the real linked upload response after its body is received."""

            def do_POST(self) -> None:
                """Record one complete request and release its exact receipt later.

                Returns:
                    None: Writes one validated positive response after release.
                """
                length = int(self.headers.get('Content-Length', '0'))
                received_bodies.append(self.rfile.read(length))
                request_entered.set()
                # The test releases the response after retained Stop or in
                # cleanup. The individual Qt steps have their own watchdogs.
                response_release.wait()
                self.send_response(200)
                self.send_header('Content-Type', 'application/json')
                self.send_header('Cache-Control', 'no-store')
                self.send_header('Content-Length', str(len(response_body)))
                self.end_headers()
                self.wfile.write(response_body)

            def log_message(
                self, format: str,
                *_args: str | int | float | bytes | None,
            ) -> None:
                """Keep request paths and headers out of fixture output.

                Args:
                    format (str): Standard library access-log format.
                    *_args (str | int | float | bytes | None): Values formatted
                        into the standard-library access log.
                Returns:
                    None: Suppresses standard-library access logging.
                """
                return

        server = http.server.ThreadingHTTPServer(
            ('127.0.0.1', 0), HeldUploadHandler,
        )
        server.daemon_threads = True
        server_thread = threading.Thread(
            target=server.serve_forever, name='QtHeldWatcherUploadFixture',
            daemon=True,
        )
        server_thread.start()
        temporary = tempfile.TemporaryDirectory(prefix='qt-held-watcher-')
        profile = Path(temporary.name)
        folder = profile / 'screenshots'
        folder.mkdir()
        source = folder / 'held-original.png'
        Image.new('RGB', (2, 2), '#2288aa').save(source, format='PNG')
        store = MAIN.ConfigStore(profile / 'config.json')
        config = store.load()
        issuer = f'http://localhost:{server.server_port}/Galerie'
        token = app_linking.TOKEN_PREFIX + base64.urlsafe_b64encode(
            b'A' * 32,
        ).rstrip(b'=').decode('ascii')

        native_getaddrinfo = socket.getaddrinfo

        def resolve_fixture_host(
            host: str | bytes, port: str | int | None,
            family: int = 0, type: int = 0, proto: int = 0, flags: int = 0,
        ) -> list[tuple[int, int, int, str, tuple[str, int]]]:
            """Resolve only the named fixture issuer to its IPv4 listener.

            Args:
                host (str | bytes): Requested issuer host.
                port (str | int | None): Requested fixture port.
                family (int): Requested address family.
                type (int): Requested socket type.
                proto (int): Requested protocol number.
                flags (int): Native resolver flags.
            Returns:
                list[tuple[int, int, int, str, tuple[str, int]]]: The exact
                    fixture listener address.
            Raises:
                AssertionError: A request targets another host or port.
            """
            if host != 'localhost' or port != server.server_port:
                raise AssertionError('Unexpected loopback fixture resolver target.')
            return native_getaddrinfo(
                '127.0.0.1', port, family, type, proto, flags,
            )

        config.gallery_url = issuer
        config.api_key = ''
        config.watched_folder = str(folder)
        config.delete_uploaded_files = True
        config.create_thumbnails = False
        config.attach_sim_camera_metadata = False
        config.stable_seconds = 0.0
        store.save(config)
        session = app_linking.LinkingSession(
            issuer, token,
            time.monotonic() + 120, app_linking.UPLOAD_SCOPE,
        )
        target = LinkedUploadTarget(
            session, issuer, FIXTURE_ADMIN_ID, 42, 'Held gallery',
        )
        mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
        mode.view.return_value.state = 'linked'
        owner = None
        worker = None
        window = None
        pipeline_contender = UploadPipelineLease(profile)
        resolver_patch = mock.patch.object(
            socket, 'getaddrinfo', side_effect=resolve_fixture_host,
        )
        try:
            resolver_patch.start()
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile), mock.patch.object(
                watcher_worker, 'SimConnectCameraClient', return_value=mock.Mock(),
            ):
                owner = MAIN.DesktopCapture(
                    store, lambda: config, mode, lambda: target,
                )
                worker = MAIN.WatcherThread(
                    config, owner.events, linked_target=target,
                )
                worker.configure_drain(profile / 'capture-session', [])
                worker._queue.reconcile([
                    observe_watch_source(source, time.time()),
                ])
                worker.stability = mock.Mock()
                worker.stability.stable.return_value = True
                worker.remote_inventory = mock.Mock()
                worker.remote_inventory.refresh.return_value = True
                worker.remote_inventory.has_hash.return_value = False
                worker.remote_inventory.last_error = None
                owner.worker = worker
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', 100, False, capture=owner,
                )
                capture = window.capture
                assert capture is not None
                window.show()
                window.show_page('watcher')
                worker.start()
                self.wait_for(request_entered.is_set)
                self.assertEqual(1, len(received_bodies))
                self.assertTrue(source.exists())
                # Exercise the real shell lifecycle while only the native
                # tray-icon availability boundary is synthetic.
                tray = mock.Mock()
                tray.isVisible.return_value = True
                window._tray = tray
                window.hide_to_tray()
                self.assertFalse(window.isVisible())
                self.assertTrue(worker.is_alive())
                self.assertTrue(source.exists())
                self.assertEqual(1, len(received_bodies))
                window.restore_window()
                self.assertTrue(window.isVisible())
                self.assertIs(owner.worker, worker)
                self.assertTrue(worker.is_alive())
                self.assertEqual(1, len(received_bodies))
                health = owner.watcher_health()
                self.assertIsNotNone(health)
                assert health is not None
                self.assertEqual('active', health.transport_state)
                self.assertTrue(health.transport_request_started)

                capture._poll()
                self.assertTrue(capture.review_button.isEnabled())
                capture.review()
                self.wait_for(lambda: capture._review_dialog is not None)
                assert capture._review_dialog is not None
                self.assertTrue(capture._review_dialog.isVisible())
                for decision in ('receipt', 'approve', 'earlier', 'continue', 'skip'):
                    self.assertIsNone(capture._review_dialog.findChild(
                        QPushButton, f'watchRecovery-{decision}',
                    ))
                review_close = next((button for button in capture._review_dialog.findChildren(
                    QPushButton,
                ) if button.text() == recovery_text(
                    capture.language, 'watch_recovery_cancel',
                )), None)
                self.assertIsNotNone(review_close)
                assert review_close is not None
                review_close.click()
                self.wait_for(lambda: capture._review_dialog is None)
                window.show_page('activity')
                self.assertIs(window.tabs.currentWidget(), window._pages['activity'])
                window.show_page('watcher')
                self.assertTrue(capture.interrupt_button.isVisible())
                self.assertTrue(capture.interrupt_button.isEnabled())

                with mock.patch.object(
                    QMessageBox, 'question',
                    return_value=QMessageBox.StandardButton.Yes,
                ):
                    capture.interrupt_button.click()
                self.wait_for(
                    lambda: worker.lifecycle_snapshot().retained_stop_durable,
                )
                self.assertTrue(worker.is_alive())
                self.assertTrue(worker._queue.data['retained_stop'])
                self.assertTrue(source.exists())
                self.assertEqual(1, len(received_bodies))
                with self.assertRaises(LinkingError):
                    pipeline_contender.acquire()

                response_release.set()
                self.wait_for(lambda: not worker.is_alive())
                item = worker._queue.items()[0]
                self.assertEqual('acknowledged', item.state)
                self.assertTrue(worker._has_exact_saved_watch_receipt(item))
                self.assertTrue(source.exists())
                self.assertEqual(1, len(received_bodies))
                observation = worker._linking_transport_observation[1]
                self.assertTrue(observation.operation_finished.is_set())
        finally:
            response_release.set()
            if worker is not None and worker.is_alive():
                worker.stop()
                worker.join(SCENE_WAIT_MS / 1000)
            if window is not None:
                capture = window.capture
                if capture is not None and capture._review_dialog is not None:
                    capture._review_dialog.reject()
                self.exit_window_and_drain_profile(window)
            pipeline_contender.release()
            resolver_patch.stop()
            server.shutdown()
            server.server_close()
            server_thread.join(SCENE_WAIT_MS / 1000)
            temporary.cleanup()

    def test_profile_settings_save_only_changes_to_the_existing_owner(self) -> None:
        """Exercise the native form without replacing the current profile generation.

        Returns:
            None: Only changed fields are saved, including when older worker
                settings contain a valid count outside the offered presets.
                Native Settings keeps the visual and keyboard focus order,
                and the Watcher sheet saves independently and respects Escape.
        """
        config = MAIN.WatcherConfig()
        config.close_to_tray = False
        config.manual_thumbnail_workers = 3  # Valid existing count outside the preset list.
        changes: list[RuntimeValues] = []
        stored = config.to_dict()

        def save(values: RuntimeValues) -> RuntimeValues:
            """Record which fields the native draft actually edited.

            Args:
                values (RuntimeValues): Changed configuration values only.
            Returns:
                RuntimeValues: Complete accepted settings for form readback.
            """
            changes.append(values)
            stored.update(values)
            return dict(stored)

        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', config.activity_history_limit, False,
                runtime_settings=RuntimeSettings(lambda: dict(stored), save),
            )
            self.addCleanup(window.shutdown)
            fields = window.settings.fields
            thumbnails = fields['manual_thumbnail_workers']
            uploads = fields['manual_upload_workers']
            assert isinstance(thumbnails, QComboBox) and isinstance(uploads, QComboBox)
            self.assertEqual(config.manual_thumbnail_workers, thumbnails.currentData())
            self.assertEqual(-1, uploads.findData(MAX_UPLOAD_WORKERS + 1))
            gallery_url = fields['gallery_url']
            api_key = fields['api_key']
            assert isinstance(gallery_url, QLineEdit) and isinstance(api_key, QLineEdit)
            self.assertEqual('Gallery URL', gallery_url.accessibleName())
            self.assertEqual('API key', api_key.accessibleName())
            self.assertEqual('Language', window.settings.language.accessibleName())
            self.assertEqual(
                'Server thumbnails per request', window.settings.batch_size.accessibleName(),
            )
            restart_accessible = QAccessible.queryAccessibleInterface(
                window.settings.restart_button,
            )
            self.assertIsNotNone(restart_accessible)
            self.assertEqual(
                'Restart WinApp', restart_accessible.text(QAccessible.Text.Name),
            )
            self.assertTrue(window.settings.restart_button.isHidden())
            fields['gallery_url'].setText('https://fixture.example.test/')
            fields['close_to_tray'].setChecked(True)
            window.settings._save_runtime()
            self.wait_for(lambda: not window.settings.writes_storage())
            self.assertEqual([{
                'gallery_url': 'https://fixture.example.test/', 'close_to_tray': True,
            }], changes)
            self.assertEqual(config.manual_thumbnail_workers, thumbnails.currentData())
            self.assertTrue(window.close_to_tray)
            self.assertEqual('https://fixture.example.test/', window.photos.gallery_address)
            window.show()
            window.show_page('settings')
            window.raise_()
            window.activateWindow()
            self.assertTrue(
                QTest.qWaitForWindowActive(window, SCENE_WAIT_MS),
                'The visible Settings window did not become the active Qt window.',
            )
            self.wait_for(lambda: window.settings.isVisible() and gallery_url.isVisible())
            expected_focus_order = (
                gallery_url, api_key, window.settings.batch_size,
                window.settings.language,
            )
            focus_order = []
            visited: set[QWidget] = set()
            focus_widget: QWidget = gallery_url
            while focus_widget not in visited:
                visited.add(focus_widget)
                if focus_widget in expected_focus_order and focus_widget.isEnabled():
                    focus_order.append(focus_widget)
                focus_widget = focus_widget.nextInFocusChain()
            self.assertEqual(expected_focus_order, tuple(focus_order))
            tab_behavior = QApplication.styleHints().tabFocusBehavior()
            all_controls_tab = (
                tab_behavior == Qt.TabFocusBehavior.TabFocusAllControls
            )
            tab_policy = (
                Qt.FocusPolicy.TabFocus if all_controls_tab
                else Qt.FocusPolicy.StrongFocus
            )

            def next_native_tab_target(start: QWidget, forward: bool) -> QWidget:
                """Find the next visible native Tab target under Qt's platform hint.

                Args:
                    start (QWidget): Current widget in the full focus chain.
                    forward (bool): Whether to follow Tab or Shift+Tab order.
                Returns:
                    QWidget: Next enabled visible widget admitted by Qt's Tab policy.
                Raises:
                    AssertionError: The active window has no eligible next target.
                """
                candidate = (
                    start.nextInFocusChain() if forward
                    else start.previousInFocusChain()
                )
                while candidate is not start:
                    if (candidate.isVisibleTo(window) and candidate.isEnabled()
                            and (candidate.focusPolicy() & tab_policy) == tab_policy):
                        return candidate
                    candidate = (
                        candidate.nextInFocusChain() if forward
                        else candidate.previousInFocusChain()
                    )
                raise AssertionError('The native Qt window has no eligible Tab target.')

            # Qt 6.10 Cocoa reads Full Keyboard Access from macOS and exposes it
            # as a read-only hint; without it, Qt traverses StrongFocus widgets.
            # Keep the full chain assertion above, and compare key events with
            # the platform-eligible target. See QCocoaTheme and QApplication:
            # https://github.com/qt/qtbase/blob/v6.10.3/src/plugins/platforms/cocoa/qcocoatheme.mm#L603
            # https://github.com/qt/qtbase/blob/v6.10.3/src/widgets/kernel/qapplication.cpp#L1980
            prior_focus = QApplication.focusWidget()
            try:
                gallery_url.setFocus(Qt.FocusReason.TabFocusReason)
                self.wait_for(gallery_url.hasFocus)
                gallery_tab_target = next_native_tab_target(gallery_url, True)
                if all_controls_tab:
                    self.assertIs(gallery_tab_target, api_key)
                QTest.keyClick(gallery_url, Qt.Key.Key_Tab)
                self.assertIs(QApplication.focusWidget(), gallery_tab_target)
                gallery_reverse_target = next_native_tab_target(gallery_tab_target, False)
                if all_controls_tab:
                    self.assertIs(gallery_reverse_target, gallery_url)
                QTest.keyClick(
                    gallery_tab_target, Qt.Key.Key_Tab,
                    Qt.KeyboardModifier.ShiftModifier,
                )
                self.assertIs(QApplication.focusWidget(), gallery_reverse_target)
                window.settings.batch_size.setFocus(Qt.FocusReason.TabFocusReason)
                self.wait_for(window.settings.batch_size.hasFocus)
                batch_tab_target = next_native_tab_target(window.settings.batch_size, True)
                QTest.keyClick(window.settings.batch_size, Qt.Key.Key_Tab)
                self.assertIs(QApplication.focusWidget(), batch_tab_target)
                batch_reverse_target = next_native_tab_target(
                    batch_tab_target, False,
                )
                QTest.keyClick(
                    batch_tab_target, Qt.Key.Key_Tab,
                    Qt.KeyboardModifier.ShiftModifier,
                )
                self.assertIs(QApplication.focusWidget(), batch_reverse_target)
            finally:
                if prior_focus is not None and prior_focus.isVisible():
                    prior_focus.setFocus(Qt.FocusReason.OtherFocusReason)
            window.show_page('watcher')
            fields['gallery_url'].setText('https://unsaved.fixture.example.test/')
            window._open_watcher_settings()
            dialog = window.settings._watcher_dialog
            assert dialog is not None
            self.assertTrue(dialog.isVisible())
            recursion = fields['watch_recursive']
            assert isinstance(recursion, QCheckBox)
            recursion.setChecked(not config.watch_recursive)
            QTest.keyClick(dialog, Qt.Key.Key_Escape)
            self.assertFalse(dialog.isVisible())
            self.assertEqual(1, len(changes))
            window._open_watcher_settings()
            self.assertEqual(config.watch_recursive, recursion.isChecked())
            recursion.setChecked(not config.watch_recursive)
            save_watcher = dialog.findChild(QPushButton, 'saveWatcherSettings')
            assert save_watcher is not None
            save_watcher.click()
            self.assertTrue(dialog.isVisible())
            self.wait_for(lambda: not window.settings.writes_storage())
            self.assertEqual({'watch_recursive': not config.watch_recursive}, changes[-1])
            self.assertFalse(dialog.isVisible())
            self.assertEqual('workspace-watcher', window.tabs.currentWidget().objectName())
            self.assertEqual('https://unsaved.fixture.example.test/', fields['gallery_url'].text())

    def test_begin_game_edits_only_saved_connection_from_the_current_workspace(self) -> None:
        """Drive the native idle Watcher action through its scoped credential editor.

        Returns:
            None: Escape writes nothing. Explicit Save writes only the temporary
                credentials, preserving the unrelated Settings draft and page.
        """
        config = MAIN.WatcherConfig()
        config.gallery_url = 'https://saved.gallery.example'
        config.api_key = 'saved fixture key'
        config.close_to_tray = False
        values = config.to_dict()
        save = mock.Mock(side_effect=lambda draft: {**values, **draft})
        runtime = RuntimeSettings(lambda: dict(values), save)
        select = mock.Mock()
        connections = ConnectionActions(select, mock.Mock(), lambda: None, lambda: None)
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        observed: list[tuple[str, str, QLineEdit.EchoMode]] = []

        def edit_dialog(accept: bool) -> None:
            """Edit the real modal and take its requested native action.

            Args:
                accept (bool): Click Save when true, otherwise send Escape.
            Returns:
                None: Retains the original visible field state for assertions.
            """
            dialog = QApplication.activeModalWidget()
            if not isinstance(dialog, QDialog):
                return
            fields = {
                editor.accessibleName(): editor for editor in dialog.findChildren(QLineEdit)
            }
            address, key = fields.get('Gallery URL'), fields.get('API key')
            save_button = dialog.findChild(QPushButton, 'saveScopedConnection')
            if (dialog.objectName() != 'scopedConnectionEditor'
                    or address is None or key is None or save_button is None):
                dialog.reject()
                return
            observed.append((address.text(), key.text(), key.echoMode()))
            address.setText('https://new.gallery.example')
            key.setText('new fixture key')
            if accept:
                save_button.click()
            else:
                QTest.keyClick(dialog, Qt.Key.Key_Escape)

        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, config.gallery_url, config.activity_history_limit,
                False, runtime_settings=runtime, connections=connections, capture=commands,
            )
            capture = window.capture
            assert capture is not None
            try:
                window.show()
                window.show_page('watcher')
                capture.set_linked_upload_selected(False)
                close_setting = window.settings.fields['close_to_tray']
                assert isinstance(close_setting, QCheckBox)
                close_setting.setChecked(True)
                self.assertTrue(capture.connection_action_button.isVisible())
                QTimer.singleShot(0, lambda: edit_dialog(False))
                capture.connection_action_button.click()
                save.assert_not_called()
                QTimer.singleShot(0, lambda: edit_dialog(True))
                capture.connection_action_button.click()
                self.assertEqual([(config.gallery_url, config.api_key, QLineEdit.EchoMode.Password)] * 2,
                                 observed)
                save.assert_called_once_with({
                    'gallery_url': 'https://new.gallery.example', 'api_key': 'new fixture key',
                })
                self.assertTrue(close_setting.isChecked())
                self.assertFalse(window.close_to_tray)
                self.assertEqual('workspace-watcher', window.tabs.currentWidget().objectName())
                select.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_runtime_settings_save_keeps_qt_responsive_and_guards_storage(self) -> None:
        """Hold authoritative save while Qt heartbeats and safe navigation advance.

        Returns:
            None: Save runs off-thread and clears the storage guard after readback.
        """
        config = MAIN.WatcherConfig()
        save_entered, release_save = Event(), Event()
        save_threads: list[int] = []

        def held_save(draft: RuntimeValues) -> RuntimeValues:
            """Hold the authoritative owner until the GUI fixture releases it.

            Args:
                draft (RuntimeValues): Exact typed settings requested by the form.
            Returns:
                RuntimeValues: The fixture's complete verified persisted values.
            Raises:
                RuntimeError: The bounded test did not release its barrier.
            """
            save_threads.append(threading.get_ident())
            save_entered.set()
            if not release_save.wait(SCENE_WAIT_MS / 1000):
                raise RuntimeError('Settings save barrier was not released.')
            return {**config.to_dict(), **draft}

        runtime_save = mock.Mock(side_effect=held_save)
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit,
                False, runtime_settings=RuntimeSettings(config.to_dict, runtime_save),
            )
            settings = window.settings
            gallery_url = settings.fields['gallery_url']
            assert isinstance(gallery_url, QLineEdit)
            gallery_url.setText('https://saved-off-thread.example.test')
            save_button = settings.findChild(QPushButton, 'saveSettings')
            assert save_button is not None
            try:
                window.show_page('settings')
                self.assertIs(settings, window.tabs.currentWidget())
                save_button.click()
                self.wait_for(save_entered.is_set)
                self.assertNotEqual(threading.get_ident(), save_threads[0])
                self.assertTrue(settings.writes_storage())
                self.assertTrue(window.operator_busy())
                self.assertFalse(gallery_url.isEnabled())
                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                window.show_page('photos')
                self.assertIs(window.photos, window.tabs.currentWidget())
                self.assertTrue(settings.writes_storage())
                release_save.set()
                self.wait_for(lambda: not settings.writes_storage())
                self.assertEqual(
                    'https://saved-off-thread.example.test', gallery_url.text(),
                )
            finally:
                release_save.set()
                if settings.writes_storage():
                    self.wait_for(lambda: not settings.writes_storage())
                window.shutdown()
            runtime_save.assert_called_once()

    def test_runtime_settings_save_failure_keeps_editable_draft(self) -> None:
        """A failed asynchronous save leaves the user's form values available.

        Returns:
            None: Reports the existing safe error and re-enables the editor.
        """
        config = MAIN.WatcherConfig()
        runtime_save = mock.Mock(side_effect=OSError('synthetic persistence failure'))
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit,
                False, runtime_settings=RuntimeSettings(config.to_dict, runtime_save),
            )
            settings = window.settings
            gallery_url = settings.fields['gallery_url']
            assert isinstance(gallery_url, QLineEdit)
            draft_url = 'https://retain-draft.example.test'
            gallery_url.setText(draft_url)
            save_button = settings.findChild(QPushButton, 'saveSettings')
            assert save_button is not None
            try:
                save_button.click()
                self.wait_for(lambda: settings.runtime_status.text() == gettext('Configuration error'))
                self.assertEqual(draft_url, gallery_url.text())
                self.assertTrue(gallery_url.isEnabled())
                self.assertFalse(settings.writes_storage())
                runtime_save.assert_called_once()
            finally:
                window.shutdown()

    def test_windows_startup_setting_runs_off_qt_and_retains_verified_choice(self) -> None:
        """Use the startup switch while the authoritative Settings writer is held.

        Returns:
            None: The GUI remains responsive. A refused save restores the
                switch and a Windows error preserves the verified choice.
        """
        config = MAIN.WatcherConfig()
        desired = not config.start_with_windows
        draft_url = 'https://unsaved-startup-test.example.test'
        for refusal in ('configuration', 'registration'):
            with (
                self.subTest(refusal=refusal),
                tempfile.TemporaryDirectory() as folder,
                mock.patch('uploader.qt_settings.startup_supported', return_value=True),
            ):
                entered, release = Event(), Event()
                threads: list[int] = []

                def save(draft: RuntimeValues) -> RuntimeValues:
                    """Simulate a refused setting or refused Windows registration.

                    Args:
                        draft (RuntimeValues): The startup switch's field delta.
                    Returns:
                        RuntimeValues: No value because each case fails a stage.
                    Raises:
                        RuntimeError: The fixture did not release its writer.
                        OSError: The local setting was refused.
                        StartupRegistrationFailure: Windows refused after readback.
                    """
                    threads.append(threading.get_ident())
                    entered.set()
                    if not release.wait(SCENE_WAIT_MS / 1000):
                        raise RuntimeError('Startup settings writer was not released.')
                    if refusal == 'configuration':
                        raise OSError('Synthetic configuration refusal.')
                    raise StartupRegistrationFailure({**config.to_dict(), **draft})

                publish = mock.Mock(side_effect=save)
                window = QtWindow(
                    Path(folder), MAIN.APP_VERSION, '',
                    config.activity_history_limit, False,
                    runtime_settings=RuntimeSettings(config.to_dict, publish),
                )
                settings = window.settings
                switch = settings.fields['start_with_windows']
                gallery_url = settings.fields['gallery_url']
                assert isinstance(switch, QCheckBox)
                assert isinstance(gallery_url, QLineEdit)
                try:
                    gallery_url.setText(draft_url)
                    switch.click()
                    self.wait_for(entered.is_set)
                    self.assertNotEqual(threading.get_ident(), threads[0])
                    self.assertTrue(settings.writes_storage())
                    self.assertFalse(switch.isEnabled())
                    heartbeat = Event()
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(heartbeat.is_set)
                    release.set()
                    self.wait_for(lambda: not settings.writes_storage())
                    publish.assert_called_once_with({'start_with_windows': desired})
                    self.assertEqual(draft_url, gallery_url.text())
                    self.assertTrue(switch.isEnabled())
                    if refusal == 'configuration':
                        self.assertEqual(config.start_with_windows, switch.isChecked())
                        self.assertEqual(
                            gettext('Configuration error'), settings.runtime_status.text(),
                        )
                    else:
                        self.assertEqual(desired, switch.isChecked())
                        self.assertEqual(
                            gettext('The setting was saved. Windows startup could not be updated.'),
                            settings.runtime_status.text(),
                        )
                finally:
                    release.set()
                    if settings.writes_storage():
                        self.wait_for(lambda: not settings.writes_storage())
                    window.shutdown()

    def test_select_watcher_folder_keeps_qt_responsive_and_applies_verified_value(self) -> None:
        """Use the Watcher folder entry point with held Settings publication.

        Returns:
            None: One field is saved off-thread, then applied from readback.
                Refusal preserves the path and unrelated unsaved fields.
        """
        for fail in (False, True):
            with self.subTest(fail=fail), tempfile.TemporaryDirectory() as folder:
                profile = Path(folder)
                old_path = str(profile / 'current')
                chosen_path = str(profile / 'chosen')
                saved_path = str(profile / 'verified')
                config = MAIN.WatcherConfig(watched_folder=old_path)
                load = mock.Mock(side_effect=config.to_dict)
                entered, release = Event(), Event()
                writers: list[int] = []

                def save(draft: RuntimeValues) -> RuntimeValues:
                    """Return the owner's verified, normalized path after release.

                    Args:
                        draft (RuntimeValues): Exact field from the Watcher picker.
                    Returns:
                        RuntimeValues: Full verified settings with normalized path.
                    Raises:
                        OSError: The fixture refuses to save this selection.
                        RuntimeError: The fixture writer was not released.
                    """
                    writers.append(threading.get_ident())
                    entered.set()
                    if not release.wait(SCENE_WAIT_MS / 1000):
                        raise RuntimeError('Watcher folder writer was not released.')
                    if fail:
                        raise OSError('Synthetic watched-folder save refusal.')
                    return {**config.to_dict(), **draft, 'watched_folder': saved_path}

                publish = mock.Mock(side_effect=save)
                commands = mock.Mock()
                commands.events = Queue()
                commands.snapshot.return_value = CaptureStatus()
                commands.report_target.return_value = None
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', config.activity_history_limit,
                    False, runtime_settings=RuntimeSettings(load, publish), capture=commands,
                )
                capture = window.capture
                assert capture is not None
                draft_url = 'https://unsaved-watcher-folder.example.test'
                editor = window.settings.fields['gallery_url']
                assert isinstance(editor, QLineEdit)
                try:
                    window.show_page('watcher')
                    editor.setText(draft_url)
                    load.reset_mock()
                    with mock.patch.object(
                        QFileDialog, 'getExistingDirectory', return_value=chosen_path,
                    ) as picker:
                        capture.choose_folder_requested.emit()
                    picker.assert_called_once_with(window, gettext('Choose folder…'), old_path)
                    self.wait_for(entered.is_set)
                    self.assertNotEqual(threading.get_ident(), writers[0])
                    self.assertTrue(window.settings.writes_storage())
                    self.assertEqual(old_path, capture.folder_display.text())
                    heartbeat = Event()
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(heartbeat.is_set)
                    release.set()
                    self.wait_for(lambda: not window.settings.writes_storage())
                    load.assert_not_called()
                    publish.assert_called_once_with({'watched_folder': chosen_path})
                    self.assertEqual(draft_url, editor.text())
                    self.assertEqual(old_path if fail else saved_path, capture.folder_display.text())
                    expected = gettext('Configuration error') if fail else gettext('Configuration saved.')
                    self.assertEqual(expected, window.statusBar().currentMessage())
                finally:
                    release.set()
                    if window.settings.writes_storage():
                        self.wait_for(lambda: not window.settings.writes_storage())
                    window.shutdown()

    def test_save_and_test_requires_legacy_selection_and_fences_edits(self) -> None:
        """Exercise verified Settings consent and mutation fencing in real Qt widgets.

        Returns:
            None: Linked mode is retained, and an admitted read owns edits until terminal.
        """
        config = MAIN.WatcherConfig()
        saved_mode = mock.Mock(return_value=mock.Mock(mode='linked'))
        ready, release = Event(), Event()

        def verify(cancelled: Event) -> ConnectionTestResult:
            """Keep the authenticated synthetic read active for the GUI assertions.

            Args:
                cancelled (Event): Lifetime controlled by the native Settings lane.
            Returns:
                ConnectionTestResult: Public gallery labels for the same admitted request.
            Raises:
                RuntimeError: The fixture lost its request or never released it.
            """
            ready.set()
            if not release.wait(SCENE_WAIT_MS / 1000) or cancelled.is_set():
                raise RuntimeError('Settings fixture did not complete its approved read.')
            return ConnectionTestResult('fixture', 'Hosted fixture')

        verify_request = mock.Mock(side_effect=verify)
        select_linked, select_legacy = mock.Mock(), mock.Mock()
        connections = ConnectionActions(select_linked, select_legacy, saved_mode, lambda: None, verify_request)
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit, False,
                runtime_settings=RuntimeSettings(config.to_dict, lambda edits: {**config.to_dict(), **edits}),
                connections=connections,
            )
            try:
                self.assertEqual(gettext('API key not configured'), window.settings.key_status.text())
                key_field = window.settings.fields['api_key']
                key_field.setText('unsaved native fixture key')
                self.assertEqual(
                    gettext('API key or gallery URL changed, not saved'),
                    window.settings.key_status.text(),
                )
                self.assertFalse(window.settings.revoke_button.isEnabled())
                key_field.clear()
                with mock.patch.object(QMessageBox, 'information') as explanation:
                    window.settings._save_and_test_connection()
                    self.wait_for(lambda: explanation.called)
                    self.wait_for(lambda: not window.settings.writes_storage())
                explanation.assert_called_once()
                verify_request.assert_not_called()
                select_legacy.assert_not_called()
                saved_mode.return_value = mock.Mock(mode='legacy')
                window.settings._save_and_test_connection()
                self.wait_for(ready.is_set)
                self.assertTrue(window.settings_protected())
                self.assertFalse(window.settings.fields['gallery_url'].isEnabled())
                release.set()
                self.wait_for(lambda: not window.settings_protected())
                self.assertTrue(window.settings.fields['gallery_url'].isEnabled())
                self.assertIn('Hosted fixture', window.settings.runtime_status.text())
                select_linked.assert_not_called()
                select_legacy.assert_not_called()
            finally:
                release.set()
                window.shutdown()

    def test_connection_settings_mode_read_does_not_block_qt(self) -> None:
        """Hold authoritative mode while cached connection labels stay responsive.

        Returns:
            None: One background mode check receives the real linked selection.
                A stale legacy label cannot admit the API-key request.
        """
        config = MAIN.WatcherConfig()
        entered, release = Event(), Event()
        readers: list[int] = []

        def held_mode() -> ModeRecord:
            """Return the fresh mode after the GUI fixture releases it.

            Returns:
                ModeRecord: Current linked mode despite the stale UI label.
            Raises:
                TimeoutError: The fixture did not release its barrier.
            """
            readers.append(threading.get_ident())
            entered.set()
            if not release.wait(SCENE_WAIT_MS / 1000):
                raise TimeoutError('Connection mode read was not released.')
            return mock.Mock(spec=ModeRecord, mode='linked')

        read_mode = mock.Mock(return_value=None)
        verify_request = mock.Mock()
        cached_mode = mock.Mock(return_value=mock.Mock(spec=ModeRecord, mode='legacy'))
        connections = ConnectionActions(
            mock.Mock(), mock.Mock(), read_mode, lambda: None,
            verify_request, present_mode=cached_mode,
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit,
                False, runtime_settings=RuntimeSettings(config.to_dict, mock.Mock()),
                connections=connections,
            )
            settings = window.settings
            try:
                read_mode.reset_mock()
                read_mode.side_effect = held_mode
                settings.refresh()
                self.assertEqual(
                    gettext('The saved API-key connection is selected.'),
                    settings.connection_status.text(),
                )
                read_mode.assert_not_called()
                with mock.patch.object(QMessageBox, 'information') as explanation:
                    settings._test_saved_connection()
                    self.wait_for(entered.is_set)
                    self.assertNotEqual(threading.get_ident(), readers[0])
                    self.assertTrue(settings.writes_connection_test())
                    heartbeat = Event()
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(heartbeat.is_set)
                    verify_request.assert_not_called()
                    release.set()
                    self.wait_for(lambda: not settings.writes_connection_test())
                    explanation.assert_called_once()
                read_mode.assert_called_once_with()
                verify_request.assert_not_called()
            finally:
                release.set()
                if settings.writes_connection_test():
                    self.wait_for(lambda: not settings.writes_connection_test())
                window.shutdown()

    def test_saved_api_key_mode_publication_keeps_qt_responsive(self) -> None:
        """Publish the saved mode off-thread while preserving writer admission.

        Returns:
            None: One held mode transaction leaves Qt responsive and protects
                competing writers until exact legacy readback settles.
        """
        config = MAIN.WatcherConfig()
        entered, release = Event(), Event()
        calls: list[int] = []

        def publish_legacy() -> None:
            """Hold the real Settings callback's mode owner until released.

            Returns:
                None: Records the worker thread and models one durable publish.
            Raises:
                TimeoutError: The fixture did not release its writer barrier.
            """
            calls.append(threading.get_ident())
            entered.set()
            if not release.wait(SCENE_WAIT_MS / 1000):
                raise TimeoutError('Saved mode publication was not released.')
            saved_mode.return_value = mock.Mock(spec=ModeRecord, mode='legacy')

        saved_mode = mock.Mock(return_value=mock.Mock(spec=ModeRecord, mode='linked'))
        publish = mock.Mock(side_effect=publish_legacy)
        connections = ConnectionActions(
            mock.Mock(), publish, saved_mode, lambda: None,
            present_mode=saved_mode,
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit,
                False, runtime_settings=RuntimeSettings(config.to_dict, mock.Mock()),
                connections=connections,
            )
            try:
                settings = window.settings
                settings._values['api_key'] = 'fixture-saved-key'
                settings.refresh()
                self.assertTrue(settings.can_select_saved_api_key())
                settings.select_saved_api_key()
                self.wait_for(entered.is_set)
                self.assertNotEqual(threading.get_ident(), calls[0])
                self.assertEqual(1, len(calls))
                self.assertTrue(settings.writes_storage())
                self.assertTrue(window.operator_busy())
                self.assertTrue(window.update_protected())
                self.assertTrue(window.capture_command_busy())
                self.assertEqual(gettext('Changing gallery connection…'),
                                 settings.connection_status.text())
                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                window.show_page('activity')
                self.assertIs(window.tabs.currentWidget(), window._pages['activity'])
                self.assertTrue(settings.writes_storage())
                settings.select_saved_api_key()
                self.assertEqual(1, len(calls))
                release.set()
                self.wait_for(lambda: not settings.writes_storage())
                self.assertEqual(gettext('The saved API-key connection is selected.'),
                                 settings.connection_status.text())
                self.assertFalse(window.operator_busy())
                publish.assert_called_once_with()
            finally:
                release.set()
                if window.settings.writes_storage():
                    self.wait_for(lambda: not window.settings.writes_storage())
                window.shutdown()

    def test_manage_link_mode_and_vault_reads_keep_qt_responsive(self) -> None:
        """Keep the scoped-link click responsive during local authority reads.

        Returns:
            None: One held vault observation leaves Qt responsive and opens the
                same scoped dialog only after its exact mode snapshot completes.
        """
        issuer = 'https://gallery.example.test'
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, FIXTURE_ADMIN_ID, GALLERIES_SCOPE, FIXTURE_GALLERY_ID,
        )
        entered, release = Event(), Event()
        readers: list[int] = []
        mode_readers: list[int] = []
        active_readers: list[int] = []
        binding_readers: list[int] = []
        presentation_readers: list[int] = []
        vault = mock.create_autospec(NativeCredentialStore, instance=True, spec_set=True)

        def held_vault(_profile: Path) -> NativeCredentialStore:
            """Hold the local vault open on its owning read worker.

            Args:
                _profile (Path): Temporary Qt profile path.
            Returns:
                NativeCredentialStore: Fixture credential owner after release.
            Raises:
                TimeoutError: The fixture did not release its barrier.
            """
            readers.append(threading.get_ident())
            entered.set()
            if not release.wait(SCENE_WAIT_MS / 1000):
                raise TimeoutError('Scoped-link vault read was not released.')
            return vault

        def read_mode() -> ModeRecord:
            """Return the exact saved mode on the background observer.

            Returns:
                ModeRecord: The unchanged linked mode for the fixture.
            """
            mode_readers.append(threading.get_ident())
            return saved

        def read_active() -> None:
            """Return no active target and record its owner thread.

            Returns:
                None: No live target is selected in this fixture.
            """
            active_readers.append(threading.get_ident())
            return None

        def read_binding(_path: Path, _issuer: str) -> None:
            """Return confirmed absence of the optional offline link hint.

            Args:
                _path (Path): Exact local hint file path.
                _issuer (str): Exact canonical installation.
            Returns:
                None: This profile has no saved offline binding.
            """
            binding_readers.append(threading.get_ident())
            return None

        saved_mode = mock.Mock(side_effect=read_mode)
        active_target = mock.Mock(side_effect=read_active)

        def present_mode() -> ModeRecord:
            """Return the immutable mode projection without storage reads.

            Returns:
                ModeRecord: Existing presentation snapshot.
            """
            presentation_readers.append(threading.get_ident())
            return saved

        presented_mode = mock.Mock(side_effect=present_mode)
        connections = ConnectionActions(
            mock.Mock(), mock.Mock(), saved_mode, active_target,
            present_mode=presented_mode,
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 500, False,
                connections=connections,
            )
            try:
                window.show()
                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.desktop_upload_vault',
                        side_effect=held_vault,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                        side_effect=read_binding,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.discover_linking_capabilities',
                        return_value=frozenset({'galleries:list'}),
                    ),
                ):
                    window.photos.manage_link()
                    self.wait_for(entered.is_set)
                    self.assertNotEqual(threading.get_ident(), readers[0])
                    window.photos.manage_link()
                    self.assertIsNone(window.photos._scope_dialog)
                    heartbeat = Event()
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(heartbeat.is_set)
                    self.assertEqual(1, saved_mode.call_count)
                    self.assertEqual(1, active_target.call_count)
                    release.set()
                    self.wait_for(
                        lambda: window.photos._scope_dialog is not None,
                    )
                    self.assertEqual(2, saved_mode.call_count)
                    self.assertEqual(2, active_target.call_count)
                    self.assertEqual(issuer, window.photos._scope_issuer)
                    self.assertEqual(saved, window.photos._scope_saved_mode)
                    self.wait_for(lambda: not window.photos._scope_discovery.busy())
                    main_thread = threading.get_ident()
                    self.assertEqual([readers[0], readers[0]], mode_readers)
                    self.assertEqual([readers[0], readers[0]], active_readers)
                    self.assertEqual([readers[0]], binding_readers)
                    self.assertNotIn(main_thread, mode_readers)
                    self.assertNotIn(main_thread, active_readers)
                    self.assertNotIn(main_thread, binding_readers)
                    self.assertTrue(presented_mode.called)
                    self.assertTrue(presentation_readers)
                    self.assertEqual({main_thread}, set(presentation_readers))
            finally:
                release.set()
                window.shutdown()

    def test_manage_link_discards_stale_mode_snapshot(self) -> None:
        """Withdraw Manage when its saved mode changes during the held read.

        Returns:
            None: No scoped dialog or follow-up action uses the stale observation.
        """
        issuer = 'https://gallery.example.test'
        saved = ModeRecord(
            'a' * 32, 'b' * 32, 'linked', 'c' * 64,
            issuer, FIXTURE_ADMIN_ID, GALLERIES_SCOPE, FIXTURE_GALLERY_ID,
        )
        changed = replace(saved, generation='d' * 32)
        entered, release = Event(), Event()
        mode_readers: list[int] = []
        mode_reads = 0
        vault = mock.create_autospec(NativeCredentialStore, instance=True, spec_set=True)

        def read_mode() -> ModeRecord:
            """Change the observed generation after the held vault read.

            Returns:
                ModeRecord: Original then changed mode for the stale-result case.
            """
            nonlocal mode_reads
            mode_reads += 1
            mode_readers.append(threading.get_ident())
            return saved if mode_reads == 1 else changed

        def held_vault(_profile: Path) -> NativeCredentialStore:
            """Hold setup while a newer saved generation becomes current.

            Args:
                _profile (Path): Temporary Qt profile path.
            Returns:
                NativeCredentialStore: Fixture credential owner after release.
            Raises:
                TimeoutError: The fixture did not release its barrier.
            """
            entered.set()
            if not release.wait(SCENE_WAIT_MS / 1000):
                raise TimeoutError('Stale Manage read was not released.')
            return vault

        connections = ConnectionActions(
            mock.Mock(), mock.Mock(), mock.Mock(side_effect=read_mode),
            mock.Mock(return_value=None),
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', 500, False,
                connections=connections,
            )
            try:
                window.show()
                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.desktop_upload_vault',
                        side_effect=held_vault,
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.saved_desktop_gallery_binding',
                        return_value=None,
                    ),
                    mock.patch.object(window.photos, 'link') as link,
                ):
                    window.photos.manage_link()
                    self.wait_for(entered.is_set)
                    release.set()
                    self.wait_for(
                        lambda: not window.photos._scope_discovery.busy()
                        and not window.photos._scope_setup_pending,
                    )
                    self.assertIsNone(window.photos._scope_dialog)
                    link.assert_not_called()
                    self.assertEqual(2, mode_reads)
                    self.assertTrue(mode_readers)
                    self.assertTrue(all(
                        reader != threading.get_ident() for reader in mode_readers
                    ))
            finally:
                release.set()
                window.shutdown()

    def test_legacy_revoke_waits_for_consent_and_retries_only_local_cleanup(self) -> None:
        """Exercise both authorization stages of Settings revocation through Qt.

        Returns:
            None: Refusal preserves the command, and retry uses the same proved worker.
        """
        commands = mock.Mock()
        commands.events = Queue()
        commands.snapshot.return_value = CaptureStatus()
        commands.report_target.return_value = None
        commands.revoke_legacy.return_value = None
        operation = mock.Mock(spec=FinalizationWorker)
        with tempfile.TemporaryDirectory() as folder:
            history_limit = MAIN.WatcherConfig().activity_history_limit
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', history_limit, False, capture=commands)
            self.addCleanup(window.shutdown)
            capture = window.capture
            assert capture is not None
            refreshed = Event()
            capture.credentials_changed.connect(refreshed.set)
            with mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.No):
                capture.revoke_legacy(lambda: False)
            commands.revoke_legacy.assert_not_called()
            with mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes):
                capture.revoke_legacy(lambda: False)
            self.wait_for(lambda: commands.revoke_legacy.called and not capture.busy())
            commands.revoke_legacy.assert_called_once_with()
            commands.complete_legacy_revocation.side_effect = [False, True]
            commands.events.put({'kind': 'api_key_revoked', 'payload': {'operation': object()}})
            commands.events.put({'kind': 'api_key_revoked', 'payload': {'operation': operation}})
            commands.snapshot.return_value = CaptureStatus(alive=True, revocation_cleanup_pending=True)
            self.wait_for(lambda: capture.retry_revocation_button.isEnabled())
            commands.complete_legacy_revocation.assert_called_once_with(operation)
            self.assertTrue(window.settings_protected())
            self.assertFalse(refreshed.is_set())
            capture.retry_legacy_revocation_cleanup()
            self.wait_for(refreshed.is_set)
            self.assertTrue(refreshed.is_set())
            self.assertEqual([mock.call(operation), mock.call(operation)],
                             commands.complete_legacy_revocation.call_args_list)
            commands.revoke_legacy.assert_called_once_with()
            commands.snapshot.return_value = CaptureStatus()
            window.shutdown()

    def test_storage_settings_measure_shared_pools_and_preserve_a_failed_quota(self) -> None:
        """Exercise the Qt cache form without operating on the runner's real cache.

        Returns:
            None: Safe counts use the common cache, writes use the shared quota
                owner, and a failed save restores the observed drive quota.
        """
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 100, False)
            settings = window.settings
            cache = mock.Mock()
            cache.thumbnail_storage_snapshot.return_value = (3, BYTES_PER_GIB, 4 * BYTES_PER_GIB, True, None)
            cache.retained_storage_snapshot.return_value = (1, 2, 1024, 0, 0, True)
            with (
                mock.patch('uploader.qt_settings.GalleryMediaCache.for_current_user', return_value=cache),
                mock.patch('uploader.qt_settings.set_thumbnail_cache_limit_gib', return_value=False) as save,
            ):
                try:
                    settings.refresh_storage()
                    self.wait_for(settings.storage_limit.isEnabled)
                    self.assertEqual(4, settings.storage_limit.currentData())
                    self.assertIn(settings._storage_text('keep_detail').split(':')[0], settings.storage_usage.text())
                    settings.choose_storage_limit(settings.storage_limit.findData(8))
                    self.assertTrue(settings.writes_storage())
                    self.wait_for(lambda: not settings.writes_storage())
                    save.assert_called_once_with(8)
                    self.assertEqual(settings._storage_text('save_failed'), settings.storage_note.text())
                    self.assertEqual(4, settings.storage_limit.currentData())
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_capture_finish_uses_real_fifo_recorder_and_staged_simbrief_plan(self) -> None:
        """Drive capture, Finish and held-UTC Reset using mounted Qt controls.

        Returns:
            None: Restores the exact queue and recorder identity, then finishes it
                with the originally attached OFP; confirmed Reset waits for its
                physical UTC setter before cleaning owned queue state.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            root, photographs = profile / 'flights', profile / 'screenshots'
            root.mkdir()
            photographs.mkdir()
            FlightPreferences(recording=False, reports=False).save(root)
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-fixture.example.test/index.php'
            config.api_key = 'isolated capture credential'
            config.watched_folder = str(photographs)
            config.attach_sim_camera_metadata = False
            config.stable_seconds = MAIN.MIN_STABLE_SECONDS
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            planned = DispatchPlan('LKPR', 'ESSA', '', '', '', '', '', '', '')
            with (
                mock.patch.object(watcher_state, 'CONFIG_DIR', profile),
                mock.patch.object(watcher_desktop, 'fetch_dispatch', return_value=planned),
            ):
                owner = MAIN.DesktopCapture(store, lambda: config, mode, lambda: None)
                window = QtWindow(profile, MAIN.APP_VERSION, '', config.activity_history_limit, False, capture=owner)
                view = window.capture
                assert view is not None
                try:
                    window.show_page('watcher')
                    self.assertEqual('LKPR → ESSA', owner.load_dispatch('fixture-pilot'))
                    view.start_button.click()
                    self.wait_for(lambda: owner.worker is not None and owner.worker.initial_captured
                                  and view.finish_button.isEnabled())
                    assert owner.recorder is not None
                    session = owner.recorder.directory
                    self.assertEqual(planned, load_dispatch(session))
                    window.restart()
                    self.wait_for(lambda: window.restart_requested and window._shutdown_done)
                    outgoing_activity = window._activity_writer
                    if outgoing_activity is not None:
                        self.wait_for(
                            lambda: outgoing_activity.poll_close() is not None,
                            'The outgoing test window still owns its Activity file.',
                        )
                    plan = SessionPlan.load(session)
                    work = inspect_gui_profile_work(
                        profile, capture_binding=plan.binding, restart_version=MAIN.APP_VERSION,
                    )
                    self.assertFalse(work.blocked)
                    self.assertIsNotNone(work.restart)
                    owner = MAIN.DesktopCapture(store, lambda: config, mode, lambda: None)
                    owner.restart_record = work.restart
                    window = QtWindow(
                        profile, MAIN.APP_VERSION, '', config.activity_history_limit, False,
                        capture=owner, recoverable_capture=True,
                    )
                    view = window.capture
                    assert view is not None
                    window.show()
                    window.show_page('watcher')
                    view.show_progress()
                    self.assertFalse(view._progress_continue.isHidden())
                    self.assertTrue(view._progress_continue.isEnabled())
                    view._progress_continue.click()
                    self.wait_for(lambda: owner.recorder is not None and view.finish_button.isEnabled())
                    assert owner.recorder is not None and owner.lease is not None
                    self.assertEqual(session, owner.recorder.directory)
                    checkpoint = WatcherContinuation.load(owner.lease)
                    assert checkpoint is not None
                    self.assertEqual('consumed', checkpoint.phase)
                    drain_entered, release_drain = Event(), Event()
                    drain = owner._wait_for_drain

                    def hold_drain(
                        plan: SessionPlan, worker: MAIN.WatcherThread | None,
                        cancelled: Event, deadline: float,
                    ) -> None:
                        """Hold the real finalizer at the draining phase for native evidence.

                        Args:
                            plan (SessionPlan): Exact active session plan from Finish.
                            worker (MAIN.WatcherThread | None): Current accepted queue worker.
                            cancelled (Event): Finalizer cancellation fence.
                            deadline (float): Original absolute drain deadline.
                        Returns:
                            None: The existing drain runs when the fixture releases it.
                        """
                        drain_entered.set()
                        if not release_drain.wait(SCENE_WAIT_MS / 1000):
                            raise RuntimeError('The native fixture did not release the Watcher drain.')
                        drain(plan, worker, cancelled, deadline)

                    with (mock.patch.object(owner, '_wait_for_drain', side_effect=hold_drain),
                          mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes)):
                        try:
                            view.finish_button.click()
                            self.wait_for(lambda: drain_entered.is_set() and not view._busy
                                          and owner.snapshot().force_finish_available)
                            view.show_progress()
                            panel = view._progress_dialog
                            self.assertIsNotNone(panel)
                            self.assertIs(panel.parentWidget(), window.centralWidget())
                            self.assertTrue(panel.graphicsEffect().isEnabled())
                            force = view._progress_force_finish
                            self.assertTrue(force.isVisibleTo(panel))
                            self.assertTrue(force.isEnabled())
                            self.assertTrue(panel.rect().contains(force.mapTo(panel, force.rect().center())))
                            output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                            if output:
                                artifacts = Path(output)
                                artifacts.mkdir(parents=True, exist_ok=True)
                                self.assertTrue(window.grab().save(str(artifacts / 'watcher-force-finish.png')))
                        finally:
                            release_drain.set()
                    self.wait_for(lambda: not view.busy() and owner.finalizer is not None)
                    self.assertEqual('completed', owner.snapshot().phase)
                    self.assertTrue(SessionPlan.load(session).completed)
                    self.assertTrue(MAIN.WatchQueueStore.read_journal(session / 'watch-drain.json')['completed'])
                    original = photographs / 'original-kept.txt'
                    original_bytes = b'fixture original outside the queue'
                    original.write_bytes(original_bytes)
                    queue_path = session / 'watch-drain.json'
                    queue_bytes = queue_path.read_bytes()
                    dll = FakeTimeDLL()
                    native_entered, release_native, native_expired = Event(), Event(), Event()
                    entered_values: list[int] = []
                    original_transmit = dll.SimConnect_TransmitClientEvent

                    def held_transmit(*arguments: int | ctypes.c_void_p) -> int:
                        """Hold the real simulated setter until Reset owns the drain.

                        Args:
                            arguments (int | ctypes.c_void_p): Native SDK values
                                in the existing SimConnect call order.

                        Returns:
                            int: The fake DLL result after the physical hold ends.
                        """
                        entered_values.append(int(arguments[3]))
                        native_entered.set()
                        if not release_native.wait(CAPTURE_UTC_NATIVE_WAIT_SECONDS):
                            native_expired.set()
                        return original_transmit(*arguments)

                    dll.SimConnect_TransmitClientEvent = NativeFunction(held_transmit)
                    # Reset needs the real Win32 workspace identity provider.
                    # Replace only the UTC module's view of the SimConnect DLL.
                    utc_ctypes = SimpleNamespace(**(
                        vars(ctypes) | {'WinDLL': mock.Mock(return_value=dll)}
                    ))
                    utc_patches = (
                        mock.patch.object(UTC, 'os', SimpleNamespace(name='nt')),
                        mock.patch.object(
                            UTC.SimConnectTimeClient, 'resolve_dll_path',
                            return_value=(profile / 'SimConnect.dll', []),
                        ),
                        mock.patch.object(UTC, 'ctypes', utc_ctypes),
                        mock.patch.object(UTC, 'msfs_running', return_value=True),
                        mock.patch.object(UTC, 'UTC_SETTLE_SECONDS', 0.0),
                        mock.patch.object(UTC, 'UTC_CHECK_INTERVAL_SECONDS', 0.01),
                    )
                    for patcher in utc_patches:
                        patcher.start()
                    manager = owner.utc
                    reconcile_workers = owner.reconcile_workers
                    try:
                        # The completed Watcher thread remains referenced until
                        # Qt retires it. Keep its ordinary lifecycle poll from
                        # revoking this independently held manager before Reset.
                        owner.reconcile_workers = mock.Mock()
                        manager.start(
                            str(profile / 'SimConnect.dll'), lambda: True,
                            owner=threading.Thread(name='Qt Reset UTC owner'),
                        )
                        self.wait_for(native_entered.is_set)
                        self.assertEqual(1, len(entered_values))
                        self.assertTrue(view.reset_button.isEnabled())
                        with mock.patch.object(
                            QMessageBox, 'question',
                            return_value=QMessageBox.StandardButton.Yes,
                        ) as confirm_reset:
                            view.reset_button.click()
                            confirm_reset.assert_called_once()
                        self.assertTrue(view.busy())

                        heartbeat = Event()
                        QTimer.singleShot(0, heartbeat.set)
                        self.wait_for(heartbeat.is_set)
                        self.wait_for(lambda: manager.is_alive()
                                      and manager.status() == 'UTC sync draining')
                        self.assertEqual(queue_bytes, queue_path.read_bytes())
                        self.assertEqual(original_bytes, original.read_bytes())
                        self.assertEqual(1, len(entered_values))
                        self.assertFalse(owner.reset_completed)
                        self.assertFalse(native_expired.is_set())

                        release_native.set()
                        self.wait_for(
                            lambda: not view._busy,
                            'Qt Reset never returned after the actual UTC setter released.',
                        )
                        self.assertEqual('reset', owner.snapshot().phase, view.status.text())
                        self.assertFalse(view.busy())
                        self.assertFalse(manager.is_alive())
                        self.assertEqual(1, len(entered_values))
                        self.assertFalse(queue_path.exists())
                        self.assertEqual(original_bytes, original.read_bytes())
                        self.assertFalse(native_expired.is_set())
                    finally:
                        manager.stop()
                        release_native.set()
                        manager.join(CAPTURE_UTC_NATIVE_WAIT_SECONDS)
                        manager.reconcile()
                        owner.reconcile_workers = reconcile_workers
                        for patcher in reversed(utc_patches):
                            patcher.stop()
                    reset = MAIN.WatcherProfile.load(root)
                    assert reset is not None
                    self.assertFalse(reset.pending)
                    self.assertEqual('', reset.binding)
                    self.assertTrue(original.is_file())
                    self.assertEqual(planned, load_dispatch(session))
                    self.assertEqual('isolated capture credential', config.api_key)
                finally:
                    if owner.worker is not None and owner.worker.is_alive():
                        owner.worker.stop()
                        owner.worker.join(timeout=QT_CHILD_SECONDS)
                    if owner.recorder is not None and owner.recorder.is_alive():
                        owner.recorder.stop()
                        owner.recorder.join(timeout=QT_CHILD_SECONDS)
                    self.exit_window_and_drain_profile(window)

    def test_qt_start_filesystem_wait_is_event_held_and_cancellable(self) -> None:
        """Cancel real Qt startup while its folder provider is held.

        Returns:
            None: The visible Qt owner stays responsive, accepts cancellation
                before plan publication and retains no physical worker.
        """
        with tempfile.TemporaryDirectory() as temporary:
            profile = Path(temporary).resolve()
            root = profile / 'flights'
            photographs = profile / 'screenshots'
            root.mkdir()
            photographs.mkdir()
            FlightPreferences(recording=False, reports=False).save(root)
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-cancel-fixture.example.test/index.php'
            config.api_key = 'isolated cancel credential'
            config.watched_folder = str(photographs)
            config.attach_sim_camera_metadata = False
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            entered = Event()
            release = Event()
            original_is_dir = Path.is_dir

            def held_is_dir(path: Path) -> bool:
                """Hold the selected path validation until Qt cancels it.

                Args:
                    path (Path): Filesystem entry whose folder kind is checked.
                Returns:
                    bool: Original directory status after explicit release.
                """
                if path == photographs:
                    entered.set()
                    if not release.wait(QT_CHILD_SECONDS):
                        raise TimeoutError('Held Qt Watcher folder check expired.')
                return original_is_dir(path)

            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                owner = MAIN.DesktopCapture(store, lambda: config, mode, lambda: None)
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', config.activity_history_limit,
                    False, capture=owner,
                )
                capture = window.capture
                assert capture is not None
                self.addCleanup(release.set)
                self.addCleanup(window.shutdown)
                original_cancel_start = owner.cancel_start
                early_cancel = [True]

                def cancel_start_with_registration_race() -> str:
                    """Model a click before the command owner registers its token.

                    Returns:
                        str: The early refusal once, then the real owner's result.
                    """
                    if early_cancel[0]:
                        early_cancel[0] = False
                        return 'not_ready'
                    return original_cancel_start()

                with mock.patch.object(
                    Path, 'is_dir', autospec=True, side_effect=held_is_dir,
                ), mock.patch.object(
                    owner, 'cancel_start',
                    side_effect=cancel_start_with_registration_race,
                ):
                    window.show()
                    window.show_page('watcher')
                    capture.start_button.click()
                    self.wait_for(lambda: capture.cancel_start_button.isVisible())
                    capture.cancel_start_button.click()
                    self.assertTrue(capture.cancel_start_button.isEnabled())
                    self.assertTrue(entered.wait(QT_CHILD_SECONDS))
                    self.assertIsNotNone(owner._start_cancel)
                    self.assertTrue(capture.cancel_start_button.isVisible())
                    self.assertTrue(capture.cancel_start_button.isEnabled())
                    capture.cancel_start_button.click()
                    self.assertIsNotNone(owner._start_cancel)
                    self.assertTrue(owner._start_cancel.is_set())
                    self.assertTrue(owner._start_cancel_available)
                    release.set()
                    self.wait_for(lambda: not capture.busy())
                    self.assertIsNone(owner.worker)
                    self.assertIsNone(owner.recorder)
                    self.assertEqual(
                        gettext('Watcher startup cancelled before a session was prepared.'),
                        capture.status.text(),
                    )

    def test_normal_close_checkpoints_active_capture_without_relaunch(self) -> None:
        """Preserve an active capture while ordinary Qt close publishes its checkpoint.

        Returns:
            None: Activity remains usable while publication is held. Close waits
                for the prepared original session and its matching restart mirror.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            root, photographs = profile / 'flights', profile / 'screenshots'
            root.mkdir()
            photographs.mkdir()
            FlightPreferences(recording=False, reports=False).save(root)
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            config.gallery_url = 'https://capture-close-fixture.example.test/index.php'
            config.api_key = 'isolated close credential'
            config.watched_folder = str(photographs)
            config.attach_sim_camera_metadata = False
            config.stable_seconds = MAIN.MIN_STABLE_SECONDS
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                owner = MAIN.DesktopCapture(store, lambda: config, mode, lambda: None)
                window = QtWindow(
                    profile, MAIN.APP_VERSION, '', config.activity_history_limit,
                    False, capture=owner,
                )
                view = window.capture
                assert view is not None
                entered, released, heartbeat = Event(), Event(), Event()
                prepared_records: list[WatcherContinuation] = []
                original_save = WatcherContinuation.save

                def hold_checkpoint(
                    record: WatcherContinuation, lease: WorkspaceLease,
                    *, ordinary_restart: bool = False,
                ) -> None:
                    """Hold the real primary publication after capture has paused.

                    Args:
                        record (WatcherContinuation): Exact checkpoint to read back.
                        lease (WorkspaceLease): Accepted flight workspace owner.
                        ordinary_restart (bool): Whether the write targets the mirror.
                    Returns:
                        None: Runs the real save after the native Activity heartbeat.
                    Raises:
                        TimeoutError: The fixture did not release its bounded barrier.
                    """
                    if record.phase == 'prepared' and not ordinary_restart:
                        prepared_records.append(record)
                        entered.set()
                        if not released.wait(QT_CHILD_SECONDS):
                            raise TimeoutError('Fixture did not release continuation publication.')
                    original_save(record, lease, ordinary_restart=ordinary_restart)

                try:
                    window.show_page('watcher')
                    view.start_button.click()
                    self.wait_for(lambda: owner.worker is not None
                                  and owner.worker.initial_captured
                                  and view.finish_button.isEnabled())
                    assert owner.recorder is not None
                    session = owner.recorder.directory
                    original_plan = SessionPlan.load(session)
                    with self.assertRaises(RuntimeError):
                        WorkspaceLease(root)

                    journal = session / 'watch-drain.json'
                    with mock.patch.object(
                        WatcherContinuation, 'save', new=hold_checkpoint,
                    ):
                        window.close()
                        try:
                            self.wait_for(entered.is_set)
                            self.assertTrue(window.isVisible())
                            self.assertTrue(view.busy())
                            self.assertFalse(owner.snapshot().restart_saved)
                            self.assertFalse((root / 'watcher-restart.json').exists())
                            with self.assertRaises(RuntimeError):
                                WorkspaceLease(root)
                            original_journal = journal.read_bytes()
                            window.show_page('activity')
                            QTimer.singleShot(0, heartbeat.set)
                            self.wait_for(heartbeat.is_set)
                            self.assertIs(window.tabs.currentWidget(), window.operator.activity)
                            self.assertTrue(window.isVisible())
                            self.assertTrue(view.busy())
                        finally:
                            released.set()
                        self.wait_for(lambda: not window.isVisible()
                                      and not owner.snapshot().alive
                                      and owner.snapshot().restart_saved)
                    self.assertFalse(window.restart_requested)
                    self.assertEqual(session, owner.recorder.directory)
                    self.assertEqual(original_journal, journal.read_bytes())

                    competitor = WorkspaceLease(root)
                    try:
                        checkpoint = WatcherContinuation.load(competitor)
                        ordinary = WatcherContinuation.load(
                            competitor, ordinary_restart=True,
                        )
                        self.assertIsNotNone(checkpoint)
                        self.assertEqual(checkpoint, ordinary)
                        self.assertEqual([checkpoint], prepared_records)
                        assert checkpoint is not None
                        self.assertEqual('prepared', checkpoint.phase)
                        self.assertEqual(session.name, checkpoint.session_id)
                        self.assertEqual(original_plan, SessionPlan.load(session))
                    finally:
                        competitor.release()
                finally:
                    if owner.worker is not None and owner.worker.is_alive():
                        owner.worker.stop()
                        owner.worker.join(timeout=QT_CHILD_SECONDS)
                    if owner.recorder is not None and owner.recorder.is_alive():
                        owner.recorder.stop()
                        owner.recorder.join(timeout=QT_CHILD_SECONDS)
                    window.shutdown()

    def test_qt_support_report_includes_cached_updater_phase(self) -> None:
        """Expose current allowlisted updater phase and age in Qt Support.

        Returns:
            None: Support reads the held provider's cached event without
                blocking Qt, and a newer operation replaces stale diagnostics.
        """
        entered = Event()
        releases = [Event(), Event()]
        calls = 0

        def held_discovery(_version: str) -> None:
            """Publish a safe stage fact and hold each synthetic discovery.

            Args:
                _version (str): Requested app version, ignored by the fixture.
            Returns:
                None: Discovery reports no available update after release.
            Raises:
                TimeoutError: The fixture did not release its held operation.
                OSError: The first discovery records a redacted provider refusal.
            """
            nonlocal calls
            index = calls
            calls += 1
            stages = ('http_open', 'metadata_read')
            qt_update.self_update.report_update_diagnostic(
                'discovery', stages[index], 'release_api', 'api.github.com',
                'started', source='self_update._open', started=time.monotonic(),
            )
            entered.set()
            if not releases[index].wait(QT_CHILD_SECONDS):
                raise TimeoutError('Held updater fixture was not released.')
            if index == 0:
                error = OSError('fixture-private-download-query')
                qt_update.self_update.report_update_diagnostic(
                    'discovery', stages[index], 'release_api', 'api.github.com',
                    'failed', source='self_update._open', error=error,
                )
                raise error
            return None

        with tempfile.TemporaryDirectory() as folder, mock.patch.object(
            qt_update.self_update, 'find_update', side_effect=held_discovery,
        ):
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 100, False)
            updater = window.updater
            try:
                window.show()
                updater.check()
                self.wait_for(entered.is_set, 'Updater discovery did not enter its fixture.')
                report = window._current_live_support_diagnostic()
                self.assertIn('Updater phase: check', report)
                self.assertIn('Updater phase age seconds:', report)
                self.assertIn('Updater last observation age seconds:', report)
                self.assertIn('phase=discovery stage=http_open', report)
                self.assertIn('outcome=started', report)

                releases[0].set()
                self.wait_for(lambda: not updater.busy())
                entered.clear()
                updater.check()
                self.wait_for(
                    lambda: entered.is_set() and calls == 2,
                    'Replacement updater discovery did not enter its fixture.',
                )
                replacement = window._current_live_support_diagnostic()
                self.assertIn('phase=discovery stage=metadata_read', replacement)
                recent = replacement.partition('Updater recent phases:')[2]
                self.assertNotIn('stage=http_open', recent)
                self.assertIn('Updater last failure: [updater] phase=discovery stage=http_open',
                              replacement)
                self.assertNotIn('fixture-private-download-query', replacement)
                releases[1].set()
                self.wait_for(lambda: not updater.busy())
                self.assertIn('Updater last failure:', window._current_live_support_diagnostic())
            finally:
                for release in releases:
                    release.set()
                window.shutdown()

    def test_qt_updater_session_retirement_keeps_gui_responsive(self) -> None:
        """Retire a marked update session off-thread without gating exit.

        Returns:
            None: A held real owner check permits Qt work and normal dismissal;
                only its exact private session is eventually removed.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            window = QtWindow(profile, MAIN.APP_VERSION, '', 100, False)
            updater = window.updater
            updater.directory = profile / 'updates'
            entered = Event()
            release = Event()
            retirements: list[tuple[Path, Path]] = []
            original_retire = qt_update.self_update.retire_download_session

            def hold_validated_session(
                path: Path, updates_directory: Path,
            ) -> None:
                """Hold the marked-session cleanup before its real disk work.

                Args:
                    path (Path): Exact private session captured by QtUpdater.
                    updates_directory (Path): Exact updater root captured by it.
                Returns:
                    None: The original validated cleanup returned after release.
                Raises:
                    TimeoutError: The fixture did not release its held cleanup.
                """
                retirements.append((path, updates_directory))
                entered.set()
                if not release.wait(QT_CHILD_SECONDS):
                    raise TimeoutError('Held update cleanup was not released.')
                original_retire(path, updates_directory)

            session = qt_update.self_update.create_download_session(updater.directory)
            installer = session / 'uploader-update-abcdefgh.exe'
            installer.write_bytes(b'verified fixture bytes')
            qt_update.self_update._record_download_file(
                session, installer.name,
            )
            updater.installer = installer
            try:
                window.show()
                with mock.patch.object(
                    qt_update.self_update, 'retire_download_session',
                    side_effect=hold_validated_session,
                ):
                    updater._receive(False)
                    self.wait_for(
                        entered.is_set,
                        'Private-session cleanup did not enter its disk boundary.',
                    )
                    self.assertIsNone(updater.installer)
                    self.assertTrue(installer.is_file())
                    heartbeat = Event()
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(heartbeat.is_set, 'Qt heartbeat stalled during cleanup.')
                    window.show_page('watcher')
                    self.assertEqual(
                        'workspace-watcher',
                        window.tabs.currentWidget().objectName(),
                    )

                    # The prior owner is no longer needed after a verified
                    # copy was handed to an external shell, so preserve it.
                    external_session = qt_update.self_update.create_download_session(
                        updater.directory,
                    )
                    external_installer = external_session / 'uploader-update-ijklmnop.exe'
                    external_installer.write_bytes(b'externally opened bytes')
                    qt_update.self_update._record_download_file(
                        external_session, external_installer.name,
                    )
                    updater.installer = external_installer
                    updater._external_opened = True
                    updater._receive(False)
                    self.assertTrue(external_installer.is_file())

                    window.exit_window()
                    self.wait_for(
                        lambda: window._shutdown_done,
                        'Normal exit waited on optional session cleanup.',
                    )
                    self.assertTrue(installer.is_file())
                release.set()
                self.wait_for(
                    lambda: not session.exists(),
                    'Exact private-session cleanup did not finish after release.',
                )
                self.assertEqual([(session, updater.directory)], retirements)
                self.assertTrue(external_installer.is_file())
            finally:
                release.set()
                if not window._shutdown_done:
                    window.shutdown()

    def test_update_verifies_exact_qt_installer_and_waits_for_owned_work(self) -> None:
        """Exercise the native updater's real bytes and final admission gates.

        Returns:
            None: Active work refuses install; verified helper readiness permits close.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            window = QtWindow(profile, MAIN.APP_VERSION, '', 100, False)
            self.addCleanup(window.shutdown)
            window.show()
            updater = window.updater
            updater.installed = True
            updater.directory = profile / 'updates'
            name = 'PHPGalleryUploader-99.0.0-Setup.exe'
            content = b'fixture update bytes'
            release = ReleaseAsset(
                '99.0.0', name,
                'https://github.com/klusik/PHP_gallery/releases/download/fixture/' + name,
                len(content), sha256(content).hexdigest(), 1, 1,
            )
            session = qt_update.self_update.create_download_session(updater.directory)
            installer = session / 'fixture.exe'
            installer.write_bytes(content)
            with mock.patch.object(qt_update.self_update, 'find_update', return_value=release) as find:
                updater.present()
                self.wait_for(lambda: updater.asset is release and not updater.busy())
            find.assert_called_once_with(MAIN.APP_VERSION)
            updater.installer = installer
            with mock.patch.object(qt_update.update_helper, 'launch_update') as helper:
                with mock.patch.object(updater, 'protected', return_value=True):
                    updater.install()
                helper.assert_not_called()
                with mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes):
                    updater.install()
                self.wait_for(lambda: not window.isVisible())
                helper.assert_called_once_with(installer, release)

    def test_update_busy_indicator_ticks_until_held_checkpoint_finishes(self) -> None:
        """Animate Qt update preparation while its exact checkpoint is held.

        Returns:
            None: The native event loop keeps ticking during the held checkpoint;
                terminal helper readiness hides the indicator and closes once.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            window = QtWindow(profile, MAIN.APP_VERSION, '', 100, False)
            updater = window.updater
            updater.installed = True
            updater.directory = profile / 'updates'
            installer = profile / 'fixture-setup.exe'
            installer.write_bytes(b'verified setup fixture')
            release = ReleaseAsset(
                '99.0.0', installer.name,
                'https://github.com/klusik/PHP_gallery/releases/download/fixture/'
                + installer.name,
                installer.stat().st_size, sha256(installer.read_bytes()).hexdigest(),
                1, 1,
            )
            updater.installer = installer
            updater.asset = release
            updater._controls()
            entered, release_checkpoint = Event(), Event()
            heartbeats = [0]
            user_triggers = [0]
            updater.install_button.clicked.connect(
                lambda: user_triggers.__setitem__(0, user_triggers[0] + 1),
            )
            heartbeat = QTimer(window)
            heartbeat.setInterval(OBSERVATION_MS)
            heartbeat.timeout.connect(
                lambda: heartbeats.__setitem__(0, heartbeats[0] + 1),
            )

            def checkpoint(ticket: Path) -> None:
                """Hold the real Qt updater worker at its checkpoint callback.

                Args:
                    ticket (Path): Helper ticket staged for this verified setup.
                Returns:
                    None: Resumes only after the test releases this owner.
                Raises:
                    TimeoutError: The fixture did not release its held checkpoint.
                """
                self.assertIsNot(
                    threading.current_thread(), threading.main_thread(),
                    'Qt checkpoint preparation ran on the GUI thread.',
                )
                self.assertEqual(
                    profile / 'updates' / 'fixture-ticket.json', ticket,
                    'Qt checkpoint callback received the wrong helper ticket path.',
                )
                entered.set()
                if not release_checkpoint.wait(QT_CHILD_SECONDS):
                    raise TimeoutError('Fixture did not release the update checkpoint.')

            capture_checkpoint = mock.Mock(return_value=checkpoint)
            updater.capture_checkpoint = capture_checkpoint
            self.addCleanup(window.shutdown)
            try:
                window.show()
                # Exercise the actual visible updater dialog after download.
                updater.show()
                heartbeat.start()
                with (
                    mock.patch.object(
                        QMessageBox, 'question',
                        return_value=QMessageBox.StandardButton.Yes,
                    ) as confirmation,
                    mock.patch.object(
                        qt_update.self_update, 'verify_installer', return_value=None,
                    ),
                    mock.patch.object(
                        qt_update.update_helper, 'prepare_helper',
                        return_value=profile / 'updates' / 'fixture-ticket.json',
                    ),
                    mock.patch.object(qt_update.update_helper, 'launch_helper') as launch,
                ):
                    self.assertTrue(
                        updater.install_button.isVisible() and updater.install_button.isEnabled(),
                        'Verified installer was not available for a direct native command.',
                    )
                    updater.install_button.click()
                    self.wait_for(
                        entered.is_set,
                        'Qt update worker never entered the held checkpoint callback.',
                    )
                    self.assertTrue(
                        updater.progress.isVisible(),
                        'Qt preparation indicator was hidden while the checkpoint was held.',
                    )
                    self.assertEqual((0, 0), (
                        updater.progress.minimum(), updater.progress.maximum(),
                    ), 'Qt preparation progress must remain indeterminate while blocked.')
                    self.assertEqual(
                        gettext('Preparing installation…'), updater.status.text(),
                        'Qt did not identify the active preparation phase.',
                    )
                    self.assertTrue(
                        updater.gate.active,
                        'Qt reopened update admission before checkpoint completion.',
                    )
                    diagnostic = window._current_live_support_diagnostic()
                    self.assertIn('Updater phase: install', diagnostic)
                    self.assertIn('phase=handoff stage=helper_bind', diagnostic)
                    self.wait_for(
                        lambda: heartbeats[0] >= 2,
                        'Qt event loop did not tick twice while the checkpoint was held.',
                    )
                    self.assertTrue(
                        entered.is_set(),
                        'The held checkpoint owner unexpectedly left its wait.',
                    )
                    self.assertTrue(
                        updater.busy(),
                        'Qt stopped reporting updater work while the checkpoint remained held.',
                    )
                    self.assertTrue(
                        window.isVisible() and updater.isVisible(),
                        'Qt hid the window or update dialog during native preparation.',
                    )
                    self.assertFalse(
                        updater.install_button.isEnabled(),
                        'Qt left the Install command enabled while preparation owned it.',
                    )
                    updater.install_button.click()
                    self.assertEqual(
                        [1], user_triggers,
                        'A held preparation accepted a repeated native Install trigger.',
                    )
                    confirmation.assert_called_once()
                    capture_checkpoint.assert_called_once_with()
                    launch.assert_not_called()
                    release_checkpoint.set()
                    self.wait_for(
                        lambda: window._shutdown_done,
                        'Qt did not finish update shutdown after helper readiness.',
                    )
                    self.assertFalse(
                        updater.progress.isVisible(),
                        'Qt kept the preparation indicator visible after helper readiness.',
                    )
                    self.assertEqual((0, 100), (
                        updater.progress.minimum(), updater.progress.maximum(),
                    ), 'Qt did not restore the normal determinate download scale.')
                    launch.assert_called_once_with(
                        profile / 'updates' / 'fixture-ticket.json',
                    )
                    confirmation.assert_called_once()
                    capture_checkpoint.assert_called_once_with()
            finally:
                heartbeat.stop()
                release_checkpoint.set()
                self.exit_window_and_drain_profile(window)

    def test_retained_scene_codec_and_stale_details(self) -> None:
        """Render and replace a retained detail before closing its nested surfaces.

        Returns:
            None: Verifies wheel and keyboard transforms preserve the scene
                image, toolbar actions have accessible names, and grid selection
                survives keyboard entry, Lightbox navigation and Escape.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            image_paths = (profile / "first.jpg", profile / "second.webp")
            # Two distinct formats and colors make replacement observable.
            for path, color, encoding in zip(image_paths, ("red", "blue"), ("JPEG", "WEBP")):
                buffer = BytesIO()
                with Image.new("RGB", (360, 200), color) as fixture:
                    fixture.save(buffer, format=encoding)
                image, original = decode_photo(buffer.getvalue(), thumbnail=True)
                self.assertEqual(360, original.width())
                self.assertEqual(144, image.width())
                path.write_bytes(buffer.getvalue())
            configure_language("en")
            window = QtWindow(profile, "1.7.1", "", 500, False)
            try:
                window.show()
                window.photos.open_files(image_paths)
                self.wait_for(lambda: len(window.photos.model.texture_urls) == 2)
                self.assertFalse(window.photos.quick.grabFramebuffer().isNull())
                first_identity = window.photos.model.rows[0].identity
                second_identity = window.photos.model.rows[1].identity
                window.photos.openPhoto(0)
                self.assertEqual({first_identity}, window.photos.model.selected)
                window.photos.openPhoto(1)
                self.assertEqual({first_identity}, window.photos.model.selected)
                self.wait_for(lambda: window.photos.detailTitle == "second.webp")
                self.assertTrue(window.photos.detailUrl)
                location = window.photos._detail_location_button
                self.assertTrue(location.isVisible())
                self.assertFalse(location.isEnabled())
                toolbar_buttons = window.photos._detail_toolbar.findChildren(QPushButton)
                self.assertEqual(9, len(toolbar_buttons))
                toolbar_names = []
                for button in toolbar_buttons:
                    accessible = QAccessible.queryAccessibleInterface(button)
                    self.assertIsNotNone(
                        accessible,
                        f'Missing accessibility interface for toolbar action {button.text()!r}.',
                    )
                    toolbar_names.append(accessible.text(QAccessible.Text.Name))
                self.assertTrue(all(toolbar_names), toolbar_names)
                previous, following = window.photos._detail_edges
                self.assertTrue(previous.isVisible() and following.isVisible())
                self.assertLess(previous.x(), window.photos._detail_controls.x())
                self.assertGreater(following.x(), window.photos._detail_controls.x())
                quick = window.photos.quick
                scene = quick.rootObject()
                lightbox = scene.findChild(QObject, 'photosLightbox')
                image_item = scene.findChild(QObject, 'photosLightboxImage')
                assert lightbox is not None and image_item is not None
                wheel_delta_units = scene.property('wheelNotchUnits')
                touchpad_step_units = scene.property('touchpadStepUnits')
                wheel_step = scene.property('wheelZoomStep')
                self.wait_for(lambda: bool(image_item.property('frameReady')))
                retained_url = window.photos.detailUrl

                def scroll(angle: QPoint, pixels: QPoint) -> None:
                    """Send one native wheel or trackpad packet through Quick.

                    Args:
                        angle (QPoint): Signed wheel rotation in Qt angle units.
                        pixels (QPoint): Signed scroll displacement, if available.
                    Returns:
                        None: The original scene processes the native input.
                    """
                    center = quick.rect().center()
                    event = QWheelEvent(
                        QPointF(center), QPointF(quick.mapToGlobal(center)), pixels, angle,
                        Qt.MouseButton.NoButton, Qt.KeyboardModifier.NoModifier,
                        Qt.ScrollPhase.ScrollUpdate, False,
                    )
                    QApplication.sendEvent(quick, event)

                half_notch = wheel_delta_units // 2
                scroll(QPoint(0, half_notch), QPoint())
                self.assertEqual(1.0, lightbox.property('zoom'))
                scroll(QPoint(0, half_notch), QPoint())
                self.wait_for(lambda: lightbox.property('zoom') > 1.0)
                self.assertAlmostEqual(wheel_step, lightbox.property('zoom'))
                scroll(QPoint(wheel_delta_units, 0), QPoint())
                self.assertAlmostEqual(wheel_step, lightbox.property('zoom'))
                scroll(QPoint(0, -wheel_delta_units), QPoint())
                self.assertAlmostEqual(1.0, lightbox.property('zoom'))
                half_touchpad_step = touchpad_step_units // 2
                scroll(QPoint(), QPoint(0, half_touchpad_step))
                self.assertEqual(1.0, lightbox.property('zoom'))
                scroll(QPoint(), QPoint(0, half_touchpad_step))
                self.wait_for(lambda: lightbox.property('zoom') > 1.0)
                self.assertAlmostEqual(wheel_step, lightbox.property('zoom'))
                self.assertEqual(retained_url, window.photos.detailUrl)
                QTest.keyClick(quick, Qt.Key.Key_0)
                self.wait_for(lambda: lightbox.property('zoom') == 1.0)
                QTest.keyClick(quick, Qt.Key.Key_Plus)
                self.wait_for(lambda: lightbox.property('zoom') > 1.0)
                following.click()
                self.wait_for(lambda: window.photos.detailTitle == 'first.jpg')
                self.assertEqual(1.0, lightbox.property('zoom'))
                previous.click()
                self.wait_for(lambda: window.photos.detailTitle == 'second.webp')
                window.photos.toggle_slideshow()
                self.wait_for(window.photos._slideshow.isActive)
                window.photos._advance_slideshow()
                self.wait_for(lambda: window.photos.detailTitle == "first.jpg")
                window.photos.stop_slideshow()
                self.assertFalse(window.photos._slideshow.isActive())
                self.assertEqual({first_identity}, window.photos.model.selected)
                self.assertTrue(window.isFullScreen())
                retained = window.photos.detailUrl
                center = quick.rect().center()
                context = QContextMenuEvent(
                    QContextMenuEvent.Reason.Keyboard, center, quick.mapToGlobal(center),
                )
                QApplication.sendEvent(quick, context)
                menu = window.photos._detail_menu
                assert menu is not None
                self.assertTrue(menu.isVisible())
                self.assertEqual(1, len(menu.actions()))
                QTest.keyClick(menu, Qt.Key.Key_Escape)
                self.wait_for(lambda: window.photos._detail_menu is None)
                self.assertTrue(window.isFullScreen())
                self.assertEqual(retained, window.photos.detailUrl)
                QTest.keyClick(quick, Qt.Key.Key_Escape)
                self.wait_for(lambda: not window.isFullScreen())
                self.assertTrue(window.photos.detailOpen)
                self.assertEqual(retained, window.photos.detailUrl)
                QTest.keyClick(quick, Qt.Key.Key_Escape)
                self.assertFalse(window.photos.detailOpen)
                self.assertFalse(window.photos.detailUrl)
                self.assertEqual({first_identity}, window.photos.model.selected)

                grid = quick.rootObject().findChild(QQuickItem, "photosGrid")
                assert grid is not None
                window.photos.model.select(set())
                grid.setProperty("currentIndex", 0)
                grid.forceActiveFocus()
                QTest.keyClick(quick, Qt.Key.Key_Enter)
                self.wait_for(lambda: window.photos.detailTitle == "first.jpg")
                self.assertEqual({first_identity}, window.photos.model.selected)
                QTest.keyClick(quick, Qt.Key.Key_Escape)
                self.wait_for(lambda: not window.photos.detailOpen)
                self.assertEqual({first_identity}, window.photos.model.selected)

                window.photos.model.select({first_identity, second_identity})
                window.photos.openPhoto(1)
                self.wait_for(lambda: window.photos.detailTitle == "second.webp")
                self.assertEqual(
                    {first_identity, second_identity}, window.photos.model.selected,
                )
                window.photos.dismissPhoto()
                self.assertEqual(
                    {first_identity, second_identity}, window.photos.model.selected,
                )
                window.show_page('settings')
                output = os.environ.get("PHP_GALLERY_QT_ARTIFACT_DIR")
                for label, size in (
                    ("desktop", (980, 580)), ("narrow", QT_WINDOW_MINIMUM),
                ):
                    window.resize(*size)
                    self.wait_for(window.settings.isVisible)
                    if output:
                        directory = Path(output)
                        directory.mkdir(parents=True, exist_ok=True)
                        self.assertTrue(window.grab().save(str(directory / f"settings-{label}.png")))
            finally:
                self.exit_window_and_drain_profile(window)

    def test_ready_child_runs_to_normal_close(self) -> None:
        """Require an actual first Qt Quick frame from the independent event loop.

        Returns:
            None: Confirms the actual public backend runner reaches and exits ready.
        """
        with tempfile.TemporaryDirectory() as folder:
            child_source = (
                "from pathlib import Path\n"
                "import sys\n"
                "from PySide6.QtCore import QTimer\n"
                "from PySide6.QtWidgets import QApplication\n"
                "from uploader.qt_application import run_qt\n"
                "ready = lambda: QTimer.singleShot(0, QApplication.instance().quit)\n"
                "restart = run_qt(profile=Path(sys.argv[1]), version='1.7.1',"
                " gallery_address='', history_limit=500, close_to_tray=False,"
                " start_minimized=False, activation_requested=lambda: False, ready=ready)\n"
                "raise SystemExit(int(restart))\n"
            )
            environment = os.environ.copy()
            environment["PYTHONPATH"] = str(Path(__file__).resolve().parents[1])
            completed = subprocess.run(
                [sys.executable, "-c", child_source, folder],
                env=environment, capture_output=True, check=False, timeout=QT_CHILD_SECONDS,
            )
            self.assertEqual(0, completed.returncode, completed.stderr.decode("utf-8", "replace")[-1200:])

    def test_ai_settings_and_dependency_actions_share_the_profile_and_fence(self) -> None:
        """Exercise the native AI cards and explicit shared workflow consent.

        Returns:
            None: The collapsed card opens by keyboard and actual AI writes and
                dependency results use their existing owners.
        """
        values = MAIN.WatcherConfig().to_dict()
        save = mock.Mock(side_effect=lambda draft: {**values, **draft})
        runtime = RuntimeSettings(lambda: dict(values), save)
        released = Event()
        entered = Event()

        def install() -> tuple[bool, str]:
            """Simulate a source dependency installation owning the runtime.

            Returns:
                tuple[bool, str]: Bounded fixture result after explicit release.
            """
            entered.set()
            released.wait(QT_CHILD_SECONDS)
            return True, 'fixture complete'

        install_ai = mock.Mock(side_effect=install)
        dependency_status = mock.Mock(side_effect=['First runtime', 'Refreshed runtime'])
        dependencies = DependencyActions(dependency_status, mock.Mock(), install_ai, False)
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', MAIN.WatcherConfig().activity_history_limit,
                False, runtime_settings=runtime, dependencies=dependencies,
            )
            ai = window.ai
            try:
                window.show()
                window.show_page('ai')
                self.application.processEvents()
                toggle = ai.findChild(QCheckBox, 'advancedAiSettings')
                advanced = ai.findChild(QFrame, 'advancedAiFields')
                assert toggle is not None and advanced is not None
                self.assertTrue(toggle.isVisibleTo(window))
                self.assertTrue(advanced.isHidden())
                self.assertGreaterEqual(ai.start_button.height(), AI_ACTION_MIN_HEIGHT_PX)
                QTest.keyClick(toggle, Qt.Key.Key_Space)
                self.assertTrue(advanced.isVisibleTo(window))
                self.assertTrue(any(
                    label.isVisibleTo(window) and label.text().startswith('Default 60.')
                    for label in advanced.findChildren(QLabel)
                ))
                QTest.keyClick(toggle, Qt.Key.Key_Space)
                self.assertTrue(advanced.isHidden())
                ai.backend.setCurrentIndex(ai.backend.findData('pillow'))
                self.assertTrue(ai._save_preferences())
                self.wait_for(lambda: not window.settings.writes_storage())
                save.assert_called_once_with({'ai_vision_backend': 'pillow'})
                with mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.No):
                    ai.install_local_ai()
                install_ai.assert_not_called()
                with (
                    mock.patch.object(QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes),
                    mock.patch.object(QMessageBox, 'open'),
                ):
                    ai.install_local_ai()
                    self.wait_for(entered.is_set)
                    self.assertTrue(window.settings_protected())
                    ai.repair_dependencies()
                    dependencies.repair.assert_not_called()
                    released.set()
                    self.wait_for(lambda: not ai.has_work())
                self.assertEqual('Refreshed runtime', ai.dependency_status())
                self.assertEqual('Refreshed runtime', window.settings._dependency_caption.text())
            finally:
                released.set()
                window.shutdown()

    def test_ai_start_waits_for_async_settings_readback_and_preserves_retry(self) -> None:
        """Keep the Qt AI editor responsive through held and failed profile saves.

        Returns:
            None: Save and fresh read run off the GUI thread, failure retains the
                draft, and Start prepares only after verified retry readback.
        """
        config = MAIN.WatcherConfig()
        config.ai_worker_enabled = True
        values = config.to_dict()
        save_entered, release_failure = Event(), Event()
        read_entered, release_read = Event(), Event()
        read_gate = {'armed': False}
        load_threads: list[int] = []
        save_threads: list[int] = []
        save_drafts: list[RuntimeValues] = []

        def load_values() -> RuntimeValues:
            """Return current shared settings and record the owning thread.

            Returns:
                RuntimeValues: Exact values visible to the existing profile owner.
            """
            load_threads.append(threading.get_ident())
            if read_gate['armed']:
                read_gate['armed'] = False
                read_entered.set()
                if not release_read.wait(SCENE_WAIT_MS / 1000):
                    raise RuntimeError('AI fresh-read barrier was not released.')
            return dict(values)

        def save_values(draft: RuntimeValues) -> RuntimeValues:
            """Fail one held save and then publish the exact retry draft.

            Args:
                draft (RuntimeValues): Changed AI fields from the captured form.
            Returns:
                RuntimeValues: Complete persisted settings after a successful retry.
            Raises:
                OSError: The first operation simulates a held mode/vault refusal.
                RuntimeError: The fixture did not release its bounded barrier.
            """
            save_threads.append(threading.get_ident())
            save_drafts.append(dict(draft))
            if len(save_drafts) == 1:
                save_entered.set()
                if not release_failure.wait(SCENE_WAIT_MS / 1000):
                    raise RuntimeError('AI settings save barrier was not released.')
                raise OSError('Synthetic held profile save failure.')
            values.update(draft)
            return dict(values)

        runtime = RuntimeSettings(load_values, save_values)
        worker = mock.Mock()
        worker.is_alive.return_value = False
        worker.current_progress.return_value = (0, '')
        factory = mock.Mock(return_value=worker)
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), MAIN.APP_VERSION, '', config.activity_history_limit,
                False, ai_factory=factory, runtime_settings=runtime,
            )
            ai = window.ai
            settings = window.settings
            gui_thread = threading.get_ident()
            ai.backend.setCurrentIndex(ai.backend.findData('pillow'))
            try:
                window.show()
                window.show_page('ai')
                ai.start_button.click()
                self.wait_for(save_entered.is_set)
                self.assertNotEqual(gui_thread, save_threads[0])
                self.assertNotEqual(gui_thread, load_threads[-1])
                self.assertTrue(ai._saving_preferences)
                self.assertTrue(settings.writes_storage())
                self.assertTrue(window.operator_busy())
                self.assertFalse(ai.start_button.isEnabled())
                ai.start()
                self.assertEqual(1, len(save_drafts))
                factory.assert_not_called()

                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set)
                activity = window.findChild(QPushButton, 'rail-activity')
                assert activity is not None
                activity.click()
                self.assertIs(window.tabs.currentWidget(), window.operator.activity)
                window.show_page('ai')
                window.restart()
                self.assertFalse(window.restart_requested)
                window.close()
                self.assertTrue(window.isVisible())

                release_failure.set()
                self.wait_for(lambda: not settings.writes_storage())
                self.assertFalse(ai._saving_preferences)
                self.assertEqual(gettext('Configuration error'), ai.status.text())
                self.assertEqual('pillow', ai.backend.currentData())
                self.assertTrue(ai.start_button.isEnabled())
                factory.assert_not_called()

                ai.start_button.click()
                self.wait_for(lambda: worker.start.called)
                self.assertEqual(
                    [{'ai_vision_backend': 'pillow'}] * 2, save_drafts,
                )
                self.assertNotEqual(gui_thread, save_threads[-1])
                self.assertEqual('pillow', values['ai_vision_backend'])
                self.wait_for(lambda: not ai.has_work())
                factory.assert_called_once()

                read_gate['armed'] = True
                read_entered.clear()
                release_read.clear()
                ai.start_button.click()
                self.wait_for(read_entered.is_set)
                self.assertEqual(1, factory.call_count)
                self.assertEqual(1, worker.start.call_count)
                self.assertEqual(2, len(save_drafts))
                self.assertTrue(settings.writes_storage())
                release_read.set()
                self.wait_for(lambda: worker.start.call_count == 2)
                self.wait_for(lambda: not ai.has_work())
                self.assertEqual(2, factory.call_count)

                ai.backend.setCurrentIndex(ai.backend.findData('auto'))
                ai.backend.setCurrentIndex(ai.backend.findData('pillow'))
                read_gate['armed'] = True
                read_entered.clear()
                release_read.clear()
                ai.start_button.click()
                self.wait_for(read_entered.is_set)
                self.assertEqual(2, factory.call_count)
                self.assertEqual(2, worker.start.call_count)
                self.assertEqual(2, len(save_drafts))
                release_read.set()
                self.wait_for(lambda: worker.start.call_count == 3)
                self.wait_for(lambda: not ai.has_work())
                self.assertEqual(3, factory.call_count)
            finally:
                release_failure.set()
                release_read.set()
                if settings.writes_storage():
                    self.wait_for(lambda: not settings.writes_storage())
                window.shutdown()

    def test_ai_start_reports_verified_linked_mode_without_exposing_details(self) -> None:
        """Give the explicit API-key path when linked mode refuses AI.

        Returns:
            None: Typed linked-mode refusal gets localized guidance; unrelated
                refusal details stay private behind the generic message.
        """
        configure_language('en')
        values = MAIN.WatcherConfig().to_dict()
        values.update({
            'ai_worker_enabled': True,
            'gallery_url': 'https://gallery.invalid',
            'api_key': 'fixture-secret-value',
        })
        runtime = RuntimeSettings(
            lambda: dict(values), lambda draft: {**values, **draft},
        )

        def save_settings(
            draft: RuntimeValues, _status: QLabel,
            saved: Callable[[RuntimeValues], None], _failed: Callable[[], None],
        ) -> bool:
            """Simulate the shared Settings owner's verified async readback.

            Args:
                draft (RuntimeValues): Captured AI preferences submitted by Start.
                _status (QLabel): Shared Settings status surface.
                saved (Callable[[RuntimeValues], None]): Verified owner callback.
                _failed (Callable[[], None]): Save-failure callback, unused on success.
            Returns:
                bool: True because this fixture accepts the save request.
            """
            values.update(draft)
            QTimer.singleShot(0, lambda: saved(dict(values)))
            return True

        cases = (
            (
                mock.Mock(side_effect=LinkedAiModeRefusal()),
                'Linked gallery upload does not grant AI access. Switch explicitly '
                'to the saved API-key connection to use this worker.',
            ),
            (
                mock.Mock(side_effect=RuntimeError('private failure detail')),
                'Enable the AI worker in Settings and verify the saved gallery connection.',
            ),
        )
        for factory, expected in cases:
            ai = QtAiWorker(factory, lambda text: text, runtime, None, lambda: False)
            ai.set_runtime_save_handler(save_settings)
            self.addCleanup(ai.close_view)
            ai.start()
            self.wait_for(lambda: not ai.has_work())
            self.assertEqual(expected, ai.status.text())
            self.assertNotIn('private failure detail', ai.status.text())
            ai.close_view()

    def test_restart_keeps_worker_alive_until_it_finishes(self) -> None:
        """Keep GUI ownership until the existing worker releases its request.

        Returns:
            None: Qt marks running work once, requests stop once and closes only
                after actual completion.
        """
        with tempfile.TemporaryDirectory() as folder:
            worker = mock.Mock()
            running = True
            worker.is_alive.side_effect = lambda: running
            worker.current_progress.return_value = (25, "synthetic worker owns a request")
            factory = mock.Mock(return_value=worker)
            window = QtWindow(Path(folder), "1.7.1", "", 500, False, ai_factory=factory)
            monitor: list[bool] = []
            window.ai.work_changed.connect(monitor.append)
            try:
                window.show()
                window.ai.start()
                self.wait_for(window.ai.running)
                worker.start.assert_called_once_with()
                self.assertEqual([True], monitor)
                window.restart()
                self.assertTrue(window.isVisible())
                self.assertTrue(window.restart_requested)
                worker.stop.assert_called_once_with()
                running = False
                self.wait_for(lambda: not window.isVisible())
                worker.stop.assert_called_once_with()
                self.assertEqual([True, False], monitor)
            finally:
                running = False
                self.exit_window_and_drain_profile(window)

    def test_activity_close_flush_stays_responsive_and_keeps_latest_choice(self) -> None:
        """Poll optional Activity flush while retaining the latest close choice.

        Returns:
            None: Timely flush keeps the Qt loop responsive and applies the
                latest Restart or Exit; an overdue flush cannot hold exit.
        """
        scenarios = (
            (False, False, False),
            (True, False, False),
            (True, True, False),
            (False, False, True),
        )
        for supersede_with_exit, expire, settings_owner in scenarios:
            with self.subTest(
                supersede_with_exit=supersede_with_exit, expire=expire,
                settings_owner=settings_owner,
            ), tempfile.TemporaryDirectory() as folder:
                window = QtWindow(Path(folder), '1.7.1', '', 500, False)
                store = JobStateStore(Path(folder) / 'upload_state.json', 500)
                writer = ActivityWriter(store)
                window._activity_writer = writer
                entered = Event()
                release = Event()
                persisted = Event()
                append_events = writer._store.append_events
                heartbeats = [0]
                settings_busy = False
                heartbeat = QTimer(window)
                heartbeat.setInterval(OBSERVATION_MS)
                heartbeat.timeout.connect(
                    lambda: heartbeats.__setitem__(0, heartbeats[0] + 1),
                )

                def hold_activity_batch(events: list[ActivityEvent]) -> None:
                    """Hold the real writer at its atomic persistence boundary.

                    Args:
                        events (list[ActivityEvent]): Ordered durable batch
                            already removed from the writer's pending queue.
                    Returns:
                        None: Persists the same batch after the test releases it.
                    """
                    entered.set()
                    release.wait()
                    append_events(events)
                    persisted.set()

                try:
                    with (
                        mock.patch.object(
                            writer._store, 'append_events',
                            side_effect=hold_activity_batch,
                        ),
                        mock.patch.object(
                            window.settings, 'writes_storage',
                            side_effect=lambda: settings_busy,
                        ),
                        mock.patch.object(
                            window.settings, 'writes_connection_test',
                            return_value=False,
                        ),
                    ):
                        self.assertTrue(writer.submit(ActivityEvent(
                            'info', 'synthetic close activity', operation='system',
                        )))
                        self.assertTrue(entered.wait(ACTIVITY_CLOSE_WAIT_SECONDS))
                        window.show()
                        heartbeat.start()
                        window.restart()
                        activity_timer = window._activity_close_timer
                        self.assertIsNotNone(activity_timer)
                        assert activity_timer is not None
                        self.assertTrue(activity_timer.isActive())
                        self.assertFalse(window._shutdown_done)
                        if settings_owner:
                            settings_busy = True
                        if supersede_with_exit:
                            window.exit_window()
                        self.wait_for(
                            lambda: heartbeats[0] > 0,
                            'The Qt event loop stalled while Activity was held.',
                        )
                        self.assertFalse(window._shutdown_done)
                        if settings_owner:
                            release.set()
                            self.wait_for(
                                lambda: window._deferred_close is not None,
                                'A newly active Settings owner did not retain close.',
                            )
                            self.assertFalse(window._shutdown_done)
                            self.assertFalse(writer._closing)
                            self.assertTrue(writer.submit(ActivityEvent(
                                'info', 'activity after deferred close',
                                operation='system',
                            )))
                            self.wait_for(
                                lambda: len(store.list_events()) == 2,
                                'Activity submitted after close refusal was lost.',
                            )
                            settings_busy = False
                            self.wait_for(
                                lambda: window._shutdown_done,
                                'Qt did not close after Settings and Activity settled.',
                            )
                            self.assertTrue(window.restart_requested)
                        elif expire:
                            self.wait_for(
                                lambda: window._shutdown_done,
                                'The overdue optional Activity flush held Qt exit.',
                            )
                            self.assertTrue(writer._thread.is_alive())
                            self.assertFalse(window.restart_requested)
                        else:
                            release.set()
                            self.wait_for(
                                lambda: window._shutdown_done,
                                'Qt did not close after the Activity writer released.',
                            )
                            self.assertEqual(
                                not supersede_with_exit, window.restart_requested,
                            )
                        release.set()
                        self.wait_for(
                            lambda: persisted.is_set() and not writer._thread.is_alive(),
                            'The retained Activity batch did not finish its atomic write.',
                        )
                        self.assertEqual(
                            (['synthetic close activity', 'activity after deferred close']
                             if settings_owner else ['synthetic close activity']),
                            [event.message for event in store.list_events()],
                        )
                finally:
                    release.set()
                    heartbeat.stop()
                    if not window._shutdown_done:
                        window.exit_window()
                    writer._thread.join(ACTIVITY_CLOSE_WAIT_SECONDS)
                    self.exit_window_and_drain_profile(window)

    def test_restart_rechecks_after_settings_owner_settles_once(self) -> None:
        """Retain one restart across an owned Settings save and recheck live state.

        Returns:
            None: The Qt loop stays responsive and one relaunch follows the
                Settings owner's terminal state through normal restart admission.
        """
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), '1.7.1', '', 500, False)
            settings_busy = True
            heartbeats = [0]
            heartbeat = QTimer(window)
            heartbeat.setInterval(OBSERVATION_MS)
            heartbeat.timeout.connect(
                lambda: heartbeats.__setitem__(0, heartbeats[0] + 1),
            )
            heartbeat.start()
            try:
                window.show()
                with (
                    mock.patch.object(
                        window.settings, 'writes_storage',
                        side_effect=lambda: settings_busy,
                    ),
                    mock.patch.object(
                        window.settings, 'writes_connection_test', return_value=False,
                    ),
                    mock.patch.object(window, 'shutdown', wraps=window.shutdown) as shutdown,
                ):
                    window.restart()
                    pending = window._deferred_close
                    self.assertIsNotNone(pending)
                    assert pending is not None
                    self.assertTrue(pending.relaunch)
                    self.assertFalse(window.restart_requested)
                    self.assertTrue(window.isVisible())
                    settings_busy = False
                    self.wait_for(lambda: window._shutdown_done)
                    self.assertTrue(window.restart_requested)
                    self.assertEqual(1, shutdown.call_count)
                    self.assertGreater(heartbeats[0], 0)
            finally:
                heartbeat.stop()
                self.exit_window_and_drain_profile(window)

    def test_restart_waits_for_exact_admitted_finish_and_latest_choice(self) -> None:
        """Retain the latest shell choice only for the same ordinary Finish.

        Returns:
            None: One responsive Qt wait completes after the exact finalizer's
                terminal phase and physical release; a changed owner cancels it.
        """
        # Opaque owner identities stay unequal even at the same phase.
        finalizer_id, replacement_id = 41, 42
        active = CaptureStatus(
            phase='rendering', alive=True, finishing=True,
            ordinary_finish=True, finalizer_identity=finalizer_id,
        )
        state = active
        command_busy = False
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), '1.7.1', '', 500, False)
            window.capture = SimpleNamespace(
                commands=SimpleNamespace(snapshot=lambda: state),
                busy=lambda: command_busy or state.alive,
                can_checkpoint=lambda: False,
                cancel_pending_startup_finish=mock.Mock(),
                close_view=mock.Mock(),
            )
            try:
                window.show()
                # Exercise exceptional outcomes on the same live native window.
                for owner_change in ('replaced', 'error', 'cancelled'):
                    state = active
                    window.restart()
                    self.assertIsNotNone(window._deferred_close)
                    if owner_change == 'replaced':
                        state = replace(active, finalizer_identity=replacement_id)
                    else:
                        state = CaptureStatus(
                            phase=owner_change, finalizer_identity=finalizer_id,
                            ordinary_finish=owner_change == 'error',
                        )
                    self.wait_for(lambda: window._deferred_close is None)
                    self.assertFalse(window._shutdown_done)
                    self.assertTrue(window.isVisible(), owner_change)

                state = active
                window.restart()
                pending = window._deferred_close
                self.assertIsNotNone(pending)
                assert pending is not None
                self.assertEqual(finalizer_id, pending.finish_identity)
                self.assertTrue(pending.relaunch)
                self.assertEqual(
                    gettext('WinApp will restart when the current work is complete.'),
                    window.statusBar().currentMessage(),
                )
                window.exit_window()
                pending = window._deferred_close
                self.assertIsNotNone(pending)
                assert pending is not None
                self.assertFalse(pending.relaunch)
                self.assertEqual(
                    gettext('WinApp will exit when the current work is complete.'),
                    window.statusBar().currentMessage(),
                )
                state = replace(active, phase='completed', finishing=False)
                window._continue_waiting_close()
                self.assertIsNotNone(window._deferred_close)
                self.assertTrue(window.isVisible())
                state = replace(state, alive=False)
                command_busy = True
                window._continue_waiting_close()
                self.assertTrue(window._deferred_close_timer.isActive())
                self.assertTrue(window.isVisible())
                command_busy = False
                self.wait_for(lambda: window._shutdown_done)
                self.assertFalse(window.restart_requested)
            finally:
                command_busy = False
                state = CaptureStatus(phase='completed')
                self.exit_window_and_drain_profile(window)
                # Retire the native window while this case still owns its
                # wrapper. The child must still return its actual exit code.
                window.capture = None
                window.deleteLater()
                self.application.sendPostedEvents(window, QEvent.Type.DeferredDelete.value)
                self.assertFalse(isValid(window))

    def test_finish_close_waits_for_exact_context_key_cleanup(self) -> None:
        """Keep the chosen Qt close until the exact temporary key is detached.

        Returns:
            None: Pending or failed cleanup retains the close, while a changed
                target withdraws it and confirmed detachment resumes it.
        """
        # Distinct structural identities distinguish replacement from release.
        finalizer_id, context_id, replacement_id = 51, 61, 62
        state = CaptureStatus(
            phase='rendering', alive=True, finishing=True,
            ordinary_finish=True, finalizer_identity=finalizer_id,
            contextual_target_identity=context_id,
        )
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), '1.7.1', '', 500, False)
            capture = SimpleNamespace(
                commands=SimpleNamespace(snapshot=lambda: state),
                busy=lambda: state.alive,
                can_checkpoint=lambda: False,
                blocks_connection_action=lambda **options: (
                    state.alive or (state.context_cleanup_failed and not options['allow_failed_cleanup'])
                ),
                cancel_pending_startup_finish=mock.Mock(),
                close_view=mock.Mock(),
            )
            window.capture = capture
            try:
                window.show()
                window.restart()
                pending = window._deferred_close
                self.assertIsNotNone(pending)
                assert pending is not None
                self.assertEqual(context_id, pending.contextual_target_identity)

                state = replace(state, phase='completed', finishing=False, alive=False)
                window._continue_waiting_close()
                self.assertIsNotNone(window._deferred_close)
                self.assertTrue(window.isVisible())

                state = replace(state, context_cleanup_failed=True)
                window._continue_waiting_close()
                self.assertIsNotNone(window._deferred_close)
                self.assertFalse(window._shutdown_done)

                state = replace(
                    state, contextual_target_identity=replacement_id,
                )
                window._continue_waiting_close()
                self.assertIsNone(window._deferred_close)
                self.assertFalse(window._shutdown_done)

                state = CaptureStatus(
                    phase='completed',
                    ordinary_finish=True, finalizer_identity=finalizer_id,
                    contextual_target_identity=context_id,
                )
                window.restart()
                window._continue_waiting_close()
                self.assertIsNotNone(window._deferred_close)
                state = replace(
                    state, contextual_target_identity=0,
                    context_cleanup_failed=False,
                )
                window._continue_waiting_close()
                self.wait_for(lambda: window._shutdown_done)
                self.assertTrue(window.restart_requested)
                capture.close_view.assert_called_once_with()
            finally:
                self.exit_window_and_drain_profile(window)
                window.capture = None
                # Retire the native scene while this case still owns its Python wrapper.
                window.deleteLater()
                self.application.sendPostedEvents(window, QEvent.Type.DeferredDelete.value)
                self.assertFalse(isValid(window))

    def test_restart_wait_is_cancelled_when_another_owner_supersedes_it(self) -> None:
        """Drop retained Restart if an unsafe owner appears before retry.

        Returns:
            None: A newly active Photos operation cancels the queued restart,
                and clearing that operation later does not relaunch the app.
        """
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), '1.7.1', '', 500, False)
            settings_busy = True
            try:
                window.show()
                with (
                    mock.patch.object(
                        window.settings, 'writes_storage',
                        side_effect=lambda: settings_busy,
                    ),
                    mock.patch.object(
                        window.settings, 'writes_connection_test', return_value=False,
                    ),
                    mock.patch.object(window.photos, 'busy', return_value=False) as photos_busy,
                ):
                    window.restart()
                    self.assertIsNotNone(window._deferred_close)
                    photos_busy.return_value = True
                    self.wait_for(lambda: window._deferred_close is None)
                    self.assertFalse(window._deferred_close_timer.isActive())
                    self.assertFalse(window.restart_requested)
                    self.assertTrue(window.isVisible())
                    photos_busy.return_value = False
                    settings_busy = False
                    self.application.processEvents()
                    self.assertFalse(window.restart_requested)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_explicit_exit_cancels_waiting_restart(self) -> None:
        """Let explicit Exit supersede a Restart waiting for Settings.

        Returns:
            None: Exit completes once Settings ends without relaunch or
                a second Exit request.
        """
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(Path(folder), '1.7.1', '', 500, False)
            settings_busy = True
            try:
                window.show()
                with (
                    mock.patch.object(
                        window.settings, 'writes_storage',
                        side_effect=lambda: settings_busy,
                    ),
                    mock.patch.object(
                        window.settings, 'writes_connection_test', return_value=False,
                    ),
                ):
                    window.restart()
                    self.assertIsNotNone(window._deferred_close)
                    window.exit_window()
                    pending = window._deferred_close
                    self.assertIsNotNone(pending)
                    assert pending is not None
                    self.assertFalse(pending.relaunch)
                    self.assertFalse(window.restart_requested)
                    self.assertTrue(window.isVisible())
                    settings_busy = False
                    self.wait_for(lambda: window._shutdown_done)
                    self.assertFalse(window.restart_requested)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_exit_waits_for_verified_settings_save_and_preserves_failed_draft(self) -> None:
        """Drive one native Exit request during a physically held Settings save.

        Returns:
            None: Verified readback admits shutdown once. Failed persistence
                leaves the window and exact editable draft available.
        """
        config = MAIN.WatcherConfig()
        draft_url = 'https://deferred-exit.example.test'
        for fail in (False, True):
            with self.subTest(fail=fail), tempfile.TemporaryDirectory() as folder:
                entered, release = Event(), Event()

                def save(draft: RuntimeValues) -> RuntimeValues:
                    """Hold the exact Settings writer while Qt handles Exit.

                    Args:
                        draft (RuntimeValues): Fields from this Settings form.
                    Returns:
                        RuntimeValues: Verified full values on success.
                    Raises:
                        OSError: The fixture refuses persistence for this case.
                        RuntimeError: The fixture did not release its writer.
                    """
                    entered.set()
                    if not release.wait(SCENE_WAIT_MS / 1000):
                        raise RuntimeError('Settings save was not released.')
                    if fail:
                        raise OSError('Synthetic Settings save refusal.')
                    return {**config.to_dict(), **draft}

                publish = mock.Mock(side_effect=save)
                window = QtWindow(
                    Path(folder), MAIN.APP_VERSION, '',
                    config.activity_history_limit, False,
                    runtime_settings=RuntimeSettings(config.to_dict, publish),
                )
                settings = window.settings
                gallery_url = settings.fields['gallery_url']
                assert isinstance(gallery_url, QLineEdit)
                button = settings.findChild(QPushButton, 'saveSettings')
                assert button is not None
                try:
                    window.show()
                    window.show_page('settings')
                    gallery_url.setText(draft_url)
                    button.click()
                    self.wait_for(entered.is_set)
                    window.exit_window()
                    self.assertTrue(window.isVisible())
                    self.assertFalse(window._shutdown_done)
                    self.assertIsNotNone(window._deferred_close)
                    self.assertEqual(
                        gettext('WinApp will exit after Settings finishes.'),
                        window.statusBar().currentMessage(),
                    )
                    release.set()
                    self.wait_for(lambda: window._deferred_close is None)
                    self.assertFalse(window.restart_requested)
                    self.assertEqual(1, publish.call_count)
                    if fail:
                        self.assertTrue(window.isVisible())
                        self.assertFalse(window._shutdown_done)
                        self.assertTrue(gallery_url.isEnabled())
                        self.assertEqual(draft_url, gallery_url.text())
                        self.assertEqual(
                            gettext('Configuration error'),
                            settings.runtime_status.text(),
                        )
                    else:
                        self.wait_for(lambda: window._shutdown_done)
                        self.assertFalse(window.isVisible())
                finally:
                    release.set()
                    if settings.writes_storage():
                        self.wait_for(lambda: not settings.writes_storage())
                    self.exit_window_and_drain_profile(window)

    def test_close_during_watcher_start_retries_cancellation_and_exits_once(self) -> None:
        """Keep a single shell close through the Qt startup registration race.

        Returns:
            None: One explicit action stays pending through preparation and
                physical release. The original Exit or Restart runs once.
        """
        for restart in (False, True):
            with self.subTest(restart=restart), tempfile.TemporaryDirectory() as folder:
                entered, release = Event(), Event()

                def hold_start() -> None:
                    """Keep the Qt command lane alive after cancellation admission.

                    Returns:
                        None: Releases the captured start command when signalled.
                    Raises:
                        TimeoutError: The fixture did not release its owner.
                    """
                    entered.set()
                    if not release.wait(SCENE_WAIT_MS / 1000):
                        raise TimeoutError('Held Watcher start was not released.')

                commands = mock.Mock()
                commands.events = Queue()
                commands.snapshot.return_value = CaptureStatus()
                commands.report_target.return_value = None
                commands.start.side_effect = hold_start
                commands.cancel_start.side_effect = ['not_started', 'accepted']
                window = QtWindow(
                    Path(folder), MAIN.APP_VERSION, '',
                    MAIN.WatcherConfig().activity_history_limit, False, capture=commands,
                )
                capture = window.capture
                assert capture is not None
                try:
                    window.show()
                    window.show_page('watcher')
                    capture.start_button.click()
                    self.wait_for(entered.is_set)
                    if restart:
                        window.restart()
                    else:
                        window.exit_window()
                    pending = window._deferred_close
                    assert pending is not None
                    self.assertTrue(pending.watcher_start)
                    self.assertEqual(restart, pending.relaunch)
                    self.assertTrue(window.isVisible())
                    self.wait_for(lambda: commands.cancel_start.call_count == 2)
                    self.assertTrue(window.isVisible())
                    self.assertFalse(window._shutdown_done)
                    release.set()
                    self.wait_for(lambda: window._shutdown_done)
                    self.assertEqual(restart, window.restart_requested)
                    self.assertIsNone(window._deferred_close)
                    self.assertEqual(2, commands.cancel_start.call_count)
                    commands.start.assert_called_once()
                finally:
                    release.set()
                    if capture.watcher_start_work()[1]:
                        self.wait_for(lambda: not capture.watcher_start_work()[1])
                    window.shutdown()

    def test_close_waits_for_held_ai_owner_thread(self) -> None:
        """Keep Qt open until a stopped AI owner physically exits.

        Returns:
            None: One real held thread survives the rejected close and no second
                worker is admitted; releasing it permits the pending close.
        """
        entered = Event()
        release = Event()

        def hold_owner() -> None:
            """Keep the physical fixture owner alive until explicit release.

            Returns:
                None: Releases the native close path when the fixture signals.
            """
            entered.set()
            release.wait()

        owner_thread = threading.Thread(
            target=hold_owner,
            name='QtFixtureHeldAiOwner',
            daemon=True,
        )
        stop_requested = Event()
        starts: list[bool] = []
        stops: list[bool] = []

        def start_owner() -> None:
            """Start the single physical fixture owner thread.

            Returns:
                None: The owner remains held until the fixture releases it.
            """
            starts.append(True)
            owner_thread.start()

        def stop_owner() -> None:
            """Record one stop request without releasing the physical owner.

            Returns:
                None: The held thread continues until the fixture releases it.
            """
            stops.append(True)
            stop_requested.set()

        owner = SimpleNamespace(
            start=start_owner,
            stop=stop_owner,
            is_alive=owner_thread.is_alive,
            current_progress=lambda: (25, 'synthetic held AI owner'),
        )
        factory = mock.Mock(return_value=owner)
        with tempfile.TemporaryDirectory() as folder:
            window = QtWindow(
                Path(folder), '1.7.1', '', 500, False, ai_factory=factory,
            )
            try:
                window.show()
                window.ai.start()
                self.wait_for(lambda: window.ai.running() and entered.is_set())
                window.exit_window()
                self.assertTrue(window.isVisible())
                self.assertTrue(window._exit_after_ai)
                self.assertTrue(owner_thread.is_alive())
                self.assertTrue(stop_requested.is_set())
                loop_turn = Event()
                QTimer.singleShot(0, loop_turn.set)
                self.wait_for(loop_turn.is_set)
                window.ai.start()
                factory.assert_called_once_with(window.ai._events)
                self.assertEqual([True], starts)
                self.assertEqual([True], stops)
                self.assertTrue(owner_thread.is_alive())

                release.set()
                self.wait_for(lambda: not owner_thread.is_alive())
                self.wait_for(lambda: window._shutdown_done)
                self.assertFalse(window.isVisible())
                self.assertFalse(window.ai.has_work())
                self.assertIsNotNone(owner_thread.ident)
            finally:
                release.set()
                if owner_thread.ident is not None and owner_thread.is_alive():
                    self.wait_for(lambda: not owner_thread.is_alive())
                self.exit_window_and_drain_profile(window)

    def test_import_owns_review_pause_cancel_and_retry(self) -> None:
        """Drive native controls through the real preflight and import lifetimes.

        Returns:
            None: Verifies explicit first admission, pause and cancellation,
                the restart barrier, separate Watcher controls, and reuse of
                one selected durable job across its cancellation and retry.
        """
        with tempfile.TemporaryDirectory() as folder:
            # Compare the physical profile used by native locks and bindings.
            profile = Path(folder).resolve()
            state = profile / 'upload_state.json'
            (profile / 'flights').mkdir()
            source_folder = profile / 'manual-input'
            nested_folder = source_folder / 'subfolder'
            nested_folder.mkdir(parents=True)
            original = source_folder / 'import.jpg'
            with Image.new('RGB', (144, 108), 'green') as fixture:
                fixture.save(original)
            with Image.new('RGB', (144, 108), 'red') as fixture:
                fixture.save(nested_folder / 'additional.jpg')
            store = MAIN.ConfigStore(str(profile / 'config.json'))
            config = store.load()
            config.gallery_url = 'https://gallery.example.test/'
            config.api_key = 'isolated-fixture-key'
            store.save(config)
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            entered = Event()
            released = Event()
            attempts: list[MAIN.ManualUploadThread] = []

            class SyntheticRejectedUpload(RuntimeError):
                """Represent a proven server rejection without opening a socket."""

                status = 503
                request_started = True
                definitely_rejected = True

            def hold_upload(
                consumer: watcher_worker.WatcherThread, _endpoint: str,
                _path: Path, _metadata: dict[str, str], _file_hash: str,
                _expected_size: int | None,
            ) -> None:
                """Hold after the real dispatch marker, then reject locally.

                Args:
                    consumer (watcher_worker.WatcherThread): Real FIFO consumer
                        owned by the admitted Import worker.
                    _endpoint (str): Isolated non-routable test Gallery URL.
                    _path (Path): Exact original source selected for dispatch.
                    _metadata (dict[str, str]): Captured local metadata fields.
                    _file_hash (str): Exact digest prepared by FIFO admission.
                    _expected_size (int | None): Captured source length.
                Returns:
                    None: Raises a local, definitely rejected response after Stop.
                """
                parent = consumer._producer_thread
                assert isinstance(parent, MAIN.ManualUploadThread)
                consumer._mark_watch_dispatch()
                attempts.append(parent)
                entered.set()
                if not released.wait(QT_CHILD_SECONDS):
                    raise TimeoutError('Synthetic upload boundary was not released.')
                if len(attempts) > 1:
                    parent.stop_event.set()
                raise SyntheticRejectedUpload('Synthetic 503; no network request was made.')

            with (
                mock.patch.multiple(
                    watcher_state, CONFIG_DIR=profile, STATE_PATH=state,
                ),
                mock.patch.object(
                    watcher_worker.WatcherThread, 'upload_watched_file',
                    hold_upload,
                ),
                mock.patch(
                    'uploader.http_transport.RemoteInventorySession.refresh',
                    return_value=True,
                ),
            ):
                actions = MAIN.desktop_import_actions(store, config, lambda: mode)
                window = QtWindow(profile, '1.7.1', '', 500, False, import_actions=actions)
                view = window.import_flow
                assert view is not None
                ledger = MAIN.JobStateStore(state, read_only=True)
                try:
                    window.show_page('import')
                    view.select_source(ImportSource(folder=source_folder))
                    self.wait_for(lambda: not view.busy())
                    self.assertTrue(view.start_button.isEnabled(), view.status.text())
                    self.assertEqual(1, len(view._plan.job.items))
                    original_draft = view._plan.job.id
                    view.recursive.click()
                    self.wait_for(lambda: not view.busy())
                    self.assertNotEqual(original_draft, view._plan.job.id)
                    self.assertEqual(2, len(view._plan.job.items))
                    view.recursive.click()
                    self.wait_for(lambda: not view.busy())
                    self.assertEqual(1, len(view._plan.job.items))
                    self.assertFalse(entered.is_set())
                    saved = ledger.get_job(view._plan.job.id)
                    self.assertIsNotNone(saved)
                    assert saved is not None
                    self.assertEqual('queued', saved.items[0].state)
                    self.assertFalse(ImportBindings(profile / 'flights').entries())

                    finish, abandon = mock.Mock(), mock.Mock()
                    view.set_capture_actions('Finish flight…', finish, 'Abandon flight…', abandon)
                    view.set_admission_locked(True)
                    self.assertTrue(view.files.isEnabled(), 'Local preflight remains available.')
                    self.assertFalse(view.start_button.isEnabled())
                    view.start()
                    view.select_source(ImportSource(files=(original,)))
                    self.wait_for(lambda: not view.busy())
                    self.assertFalse(entered.is_set())
                    self.assertNotEqual(saved.id, view._plan.job.id)
                    self.assertIsNone(ledger.get_job(saved.id))
                    selected = ledger.get_job(view._plan.job.id)
                    self.assertIsNotNone(selected)
                    assert selected is not None
                    self.assertEqual('queued', selected.items[0].state)
                    self.assertEqual(str(original), selected.items[0].path)
                    saved = selected
                    view._capture_primary.click()
                    view._capture_secondary.click()
                    finish.assert_called_once_with()
                    abandon.assert_called_once_with()
                    view.set_admission_locked(False)

                    view.start_button.click()
                    self.wait_for(lambda: entered.is_set() and view.pause_button.isEnabled())
                    view.pause(True)
                    self.assertTrue(attempts[0].pause_event.is_set())
                    view.pause(False)
                    self.assertFalse(attempts[0].pause_event.is_set())
                    window.restart()
                    self.assertFalse(window.restart_requested)
                    self.assertTrue(window.isVisible())
                    view.cancel_button.click()
                    self.assertTrue(attempts[0].stop_event.is_set())
                    released.set()
                    self.wait_for(lambda: not view.busy())
                    self.assertEqual('cancelled', ledger.get_job(saved.id).items[0].state)
                    self.assertTrue(original.is_file())
                    self.assertIn(saved.id, ImportBindings(profile / 'flights').entries())

                    self.wait_for(lambda: bool(window.operator.imports.model.rows))
                    window.operator.review_startup_import(saved.id)
                    self.wait_for(lambda: window.operator.selected_import_id() == saved.id)
                    view.retry_button.click()
                    self.wait_for(lambda: len(attempts) == 2 and not view.busy())
                    self.assertEqual(saved.id, attempts[1].import_job_id)
                    self.assertNotEqual(attempts[0].import_generation, attempts[1].import_generation)
                finally:
                    released.set()
                    if view.busy():
                        view.cancel()
                        self.wait_for(lambda: not view.busy())
                    self.exit_window_and_drain_profile(window)

    def test_local_flight_report_holds_workspace_and_preserves_previous_editions(self) -> None:
        """Use the real report worker and filesystem lease from native Qt.

        Returns:
            None: SimBrief attaches through DesktopCapture, the new revision
                uses that plan, prior bytes survive and report work holds a lease.
        """
        entered = Event()
        released = Event()
        rendered_dispatches: list[DispatchPlan | None] = []

        def render(
            _analysis: FlightAnalysis, destinations: dict[str, Path],
            _cancel: Event, started: Callable[[str], None],
            completed: Callable[[str, Path], None], *,
            prepare_maps: ReportMaps, render: ReportRenderer,
        ) -> dict[str, Path]:
            """Complete the admitted revision without native flight data or network.

            Args:
                _analysis (FlightAnalysis): Isolated synthetic analysis fixture.
                destinations (dict[str, Path]): Shared owner's reserved edition paths.
                _cancel (Event): Shared worker's cancellation flag.
                started (Callable[[str], None]): Existing edition progress callback.
                completed (Callable[[str, Path], None]): Existing durable edition callback.
                prepare_maps (ReportMaps): Unused real map preparation function.
                render (ReportRenderer): Unused native renderer for a PDF edition.
            Returns:
                dict[str, Path]: Dummy edition files admitted through the actual worker.
            """
            rendered_dispatches.append(_analysis.dispatch)
            entered.set()
            released.wait(QT_CHILD_SECONDS)
            for language, destination in destinations.items():
                started(language)
                destination.write_bytes(b'%PDF-1.4\n%%EOF\n')
                completed(language, destination)
            return destinations

        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            root = profile / 'flights'
            directory = root / 'flight-fixture'
            directory.mkdir(parents=True)
            plan = SessionPlan(directory, 'a' * 64, ('en',), False, completed=True, local_only=True)
            plan.save()
            completion = directory / 'completion.json'
            before = completion.read_bytes()
            MAIN.atomic_write_json(directory / 'session.json', {'recording_ended': True})
            previous = directory / 'reports' / 'previous.pdf'
            previous.parent.mkdir()
            previous.write_bytes(b'previous report edition')
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            planned = DispatchPlan('LKPR', 'ESSA', '', '', '', '', '', '', '')
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture = MAIN.DesktopCapture(store, lambda: config, mode, lambda: None)
                window = QtWindow(profile, '1.7.1', '', 500, False, capture=capture)
            view = window.capture
            assert view is not None
            with (
                mock.patch.object(
                    flight_workflow, 'analyze_session',
                    side_effect=lambda selected: mock.Mock(
                        samples=[True], dispatch=load_dispatch(selected),
                    ),
                ),
                mock.patch.object(flight_workflow, 'render_report_variants', side_effect=render),
                mock.patch.object(flight_workflow.flight_delivery, 'deliver_report') as deliver,
                mock.patch.object(
                    QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes,
                ) as confirm,
                mock.patch.object(
                    QInputDialog, 'getText', return_value=('fixture-pilot', True),
                ) as identity,
                mock.patch.object(watcher_desktop, 'fetch_dispatch', return_value=planned) as fetch,
            ):
                try:
                    window.show_page('flight')
                    tree = window.operator.report_tree
                    self.wait_for(lambda: bool(tree.topLevelItemCount()))
                    tree.setCurrentItem(tree.topLevelItem(0))
                    load_button = window.operator.saved_flight_simbrief_button
                    self.wait_for(load_button.isVisible)
                    load_button.click()
                    self.wait_for(lambda: not view.busy())
                    self.assertEqual(planned, load_dispatch(directory))
                    reports = window.flight_reports
                    self.wait_for(reports.create_button.isEnabled)
                    confirm.assert_called_once()
                    identity.assert_called_once()
                    fetch.assert_called_once_with('fixture-pilot')
                    capture_lease = WorkspaceLease(root)
                    capture_lease.release()
                    reports.create_button.click()
                    self.wait_for(entered.is_set)
                    self.assertTrue(reports.busy())
                    with self.assertRaises((OSError, RuntimeError)):
                        WorkspaceLease(root)
                    window.restart()
                    self.assertFalse(window.restart_requested)
                    self.assertTrue(window.isVisible())
                    released.set()
                    self.wait_for(lambda: not reports.busy())
                    self.assertEqual([planned], rendered_dispatches)
                    self.assertEqual(before, completion.read_bytes())
                    self.assertEqual(b'previous report edition', previous.read_bytes())
                    self.assertEqual(len(REPORT_LANGUAGES) + 1, len(tuple(previous.parent.glob('*.pdf'))))
                    self.assertTrue(any(
                        'LKPR-ESSA' in path.name
                        for path in previous.parent.glob('*.pdf')
                        if path != previous
                    ))
                    deliver.assert_not_called()
                    lease = WorkspaceLease(root)
                    lease.release()
                finally:
                    released.set()
                    self.wait_for(lambda: not window.flight_reports.busy())
                    self.exit_window_and_drain_profile(window)

    def test_restores_stable_gallery_selection_and_remembered_photo_focus(self) -> None:
        """Check visible Photos controls and restore the same saved selection.

        Returns:
            None: Verifies the disconnected card, actual ratio labels and
                stable tree, focused photo and range anchor after navigation.
                An ordinary tree refresh leaves an in-flight photo read intact.
                A tree-only rename keeps the authorized renderer and selection.
                Only the exact linked capture paints the heading and collapsed parents.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            path = photos_account_tree_path(profile, issuer, 1)
            self.assertTrue(save_photos_tree_preferences(path, opened={1: False}, selected=2))
            before = path.read_bytes()
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            galleries = (LinkedGallery(1, None, 'Root'), LinkedGallery(2, 1, 'Child'))
            rows = {
                1: (PhotoRow(1, 'Root photo', LinkedPhoto(1, 'Root photo')),),
                2: tuple(PhotoRow(index, str(index), LinkedPhoto(index, str(index))) for index in range(2, 17)),
            }
            root_read_entered = Event()
            release_root_read = Event()

            def read_photos(
                _session: LinkingSession, gallery: int, cancelled: Event,
            ) -> tuple[PhotoRow, ...]:
                """Hold the root catalogue read until the overlapping refresh is exercised.

                Args:
                    _session (LinkingSession): Linked authority captured by the worker.
                    gallery (int): Selected physical gallery ID.
                    cancelled (Event): Cancellation fence for this worker generation.
                Returns:
                    tuple[PhotoRow, ...]: Exact catalogue rows for the selected gallery.
                Raises:
                    AssertionError: The fixture timed out or the refresh cancelled the read.
                """
                if gallery == 1:
                    root_read_entered.set()
                    self.assertTrue(release_root_read.wait(SCENE_WAIT_MS / 1000))
                    self.assertFalse(cancelled.is_set())
                return rows[gallery]

            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            renamed = (galleries[0], LinkedGallery(2, 1, 'Renamed child'))
            with (mock.patch('uploader.photos.qt.media.read_gallery_photos',
                             side_effect=read_photos) as photo_reads,
                  mock.patch('uploader.photos.qt.media.read_gallery_tree', return_value=renamed) as tree_reads,
                  mock.patch('uploader.photos.qt.media.stream_thumbnails')):
                try:
                    window.show()
                    self.wait_for(lambda: photos._connect_card.isVisible())
                    self.assertLessEqual(
                        photos._connect_card.height(), photos._connect_card.sizeHint().height(),
                    )
                    self.assertTrue(photos.link_button.isVisible())
                    self.assertFalse(photos._split.isVisible())
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, galleries, load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: len(photos.model.rows) == len(rows[2]))
                    self.wait_for(lambda: photos._format_row.isVisible())
                    self.assertFalse(photos._connect_card.isVisible())
                    for format_key, button in photos._format_buttons.items():
                        caption = photos._text('card_format_default') if format_key == 'default' else format_key
                        self.assertEqual(caption, button.text())
                        self.assertTrue(button.isVisible())
                        self.assertFalse(button.icon().isNull())
                        self.assertEqual(Qt.ToolButtonStyle.ToolButtonTextUnderIcon, button.toolButtonStyle())
                    photos._format_buttons['9:16'].click()
                    self.assertLess(photos.tileWidth, photos.tileHeight)
                    photos._format_buttons['default'].click()
                    tree = photos._gallery_tree
                    parent = tree.topLevelItem(0)
                    self.assertTrue(parent.isExpanded())
                    self.assertEqual(before, path.read_bytes())
                    photos.choosePhoto(1, False, False)
                    selected = photos.model.rows[1].identity
                    photos.focusedPhoto(1)
                    restored = []
                    photos.restoreScroll.connect(lambda _first, focus: restored.append(focus))
                    tree.setCurrentItem(parent)
                    self.wait_for(root_read_entered.is_set, 'Root catalogue read did not enter.')
                    photos.refresh_gallery_tree()
                    self.assertEqual(gettext('A gallery request is already in progress.'), photos.status.text())
                    self.assertEqual(1, photos._gallery_id)
                    self.assertEqual('Root', photos._gallery_title.text())
                    tree_reads.assert_not_called()
                    release_root_read.set()
                    self.wait_for(lambda: photos.model.rows == rows[1])
                    self.assertEqual(1, load_photos_tree_preferences(path).selected)
                    tree.setCurrentItem(parent.child(0))
                    self.wait_for(lambda: selected in photos.model.selected)
                    self.assertEqual(photos.model.index_by_id[selected], restored[-1])
                    self.assertEqual(2, load_photos_tree_preferences(path).selected)
                    # The selection can be published before the catalogue worker
                    # exits. A tree refresh intentionally refuses a busy loader.
                    self.wait_for(lambda: not photos._load.busy(), 'Gallery selection loader did not finish.')
                    tree_reads.assert_not_called()
                    reads_before_refresh = photo_reads.call_count
                    render_revision = photos._revision
                    photos.refresh_gallery_tree()
                    self.wait_for(
                        lambda: photos._gallery_title.text() == renamed[1].title,
                        'Tree refresh did not publish the renamed gallery.',
                    )
                    self.assertEqual(2, photos._gallery_id)
                    self.assertIn(selected, photos.model.selected)
                    self.assertEqual(reads_before_refresh, photo_reads.call_count)
                    tree_reads.assert_called_once()
                    self.assertEqual(render_revision, photos._revision)
                    parent = tree.topLevelItem(0)
                    parent.setExpanded(False)
                    photos.set_capture_target((issuer, 1, 2))
                    self.assertEqual({1, 2}, photos._capture_markers)
                    self.assertTrue(photos._capture_heading.isVisibleTo(window))
                    parent.setExpanded(True)
                    self.assertEqual({2}, photos._capture_markers)
                    window.show_page('settings')
                    self.assertFalse(photos._capture_pulse_timer.isActive())
                    photos.set_capture_target((issuer, 3, 2))
                    self.assertFalse(photos._capture_markers)
                    self.assertTrue(photos._capture_heading.isHidden())
                finally:
                    release_root_read.set()
                    self.exit_window_and_drain_profile(window)

    def test_qt_preload_worker_start_refusal_restores_owner(self) -> None:
        """Retry a proven preload refusal and retain a physically entered owner.

        Returns:
            None: One accepted action retries its exact scope, observes an
                entered worker once, and surfaces a separate repeated refusal
                passively without leaving a stale owner.
        """
        issuer = 'https://gallery.example.test/'
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        session.available.return_value = True
        session.can_read_media.return_value = True
        start_calls = 0
        entered = Event()
        release = Event()
        run_calls: list[GalleryPreloadWorker] = []
        workers: list[GalleryPreloadWorker] = []
        original_start = GalleryPreloadWorker.start

        def held_owned_run(worker: GalleryPreloadWorker) -> None:
            """Hold the real preload thread before its terminal snapshot.

            Args:
                worker (GalleryPreloadWorker): Exact thread constructed by Photos.
            Returns:
                None: Retains only its fixture scope and publishes completion.
            """
            run_calls.append(worker)
            entered.set()
            if not release.wait(FIXTURE_CALLBACK_WAIT_SECONDS):
                raise TimeoutError('Held preload fixture was not released.')
            worker._finish('complete', '', pinned=False)

        def refuse_then_start(worker: GalleryPreloadWorker) -> None:
            """Refuse the first entry and raise after the second real entry.

            Args:
                worker (GalleryPreloadWorker): Current native Photos worker.
            Returns:
                None: Only the second start enters physically.
            Raises:
                RuntimeError: One late exception and configured native refusals.
            """
            nonlocal start_calls
            start_calls += 1
            workers.append(worker)
            if start_calls != 2:
                raise RuntimeError('fixture pre-entry refusal')
            original_start(worker)
            if not entered.wait(FIXTURE_CALLBACK_WAIT_SECONDS):
                raise RuntimeError('fixture worker entry was not observed')
            raise RuntimeError('fixture late start exception')

        with tempfile.TemporaryDirectory() as folder, mock.patch.object(
            GalleryPreloadWorker, '_run_owned', held_owned_run,
        ), mock.patch.object(
            GalleryPreloadWorker, 'start', refuse_then_start,
        ):
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 100, False)
            photos = window.photos
            photos._session = session
            photos._identity = (issuer, 1)
            photos._gallery_id = 7
            try:
                window.show()
                window.show_page('photos')

                photos._start_preload(session, 7, thumbnails_only=True)
                worker = photos._preload_worker
                self.assertIsNotNone(worker)
                assert worker is not None
                self.wait_for(entered.is_set)
                self.assertEqual(2, len(workers))
                self.assertIsNone(workers[0].ident)
                self.assertIs(worker, workers[1])
                self.assertIs(session, photos._preload_session)
                self.assertIs(session, worker._session)
                self.assertEqual(7, worker._gallery_id)
                self.assertTrue(worker._thumbnails_only)
                self.assertIsNotNone(worker.ident)
                self.assertTrue(worker.is_alive())
                self.assertIs(worker, run_calls[0])
                self.assertEqual(1, len(run_calls))
                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self.wait_for(heartbeat.is_set, 'Qt heartbeat stalled during preload entry.')

                release.set()
                self.wait_for(
                    lambda: not worker.is_alive()
                    and not photos._preload_timer.isActive()
                    and worker.snapshot().phase == 'complete',
                    'Late start exception lost the admitted preload terminal.',
                )
                self.assertIs(worker, photos._preload_worker)
                self.assertIs(session, photos._preload_session)
                self.assertEqual(1, len(run_calls))

                # The next explicit command encounters a persistent native
                # admission refusal. Its one retry also stays outside I/O.
                photos._start_preload(session, 7, thumbnails_only=True)
                self.assertEqual(4, len(workers))
                self.assertTrue(all(attempt.ident is None for attempt in workers[2:]))
                self.assertEqual([worker], run_calls)
                self.assertIsNone(photos._preload_worker)
                self.assertIsNone(photos._preload_session)
                self.assertFalse(photos._preload_timer.isActive())
                self.assertTrue(photos._preload_row.isVisible())
                self.assertEqual(photos._text('preload_error'), photos._preload_label.text())
                self.assertEqual(
                    photos._text('preload_close_status'), photos._preload_stop.text(),
                )
                self.assertIsNone(self.application.activeModalWidget())
            finally:
                release.set()
                current_worker = photos._preload_worker
                if current_worker is not None and current_worker.is_alive():
                    self.wait_for(
                        lambda: not current_worker.is_alive(),
                        'Preload fixture thread did not physically release.',
                    )
                self.exit_window_and_drain_profile(window)

    def test_photos_tree_cache_probe_composes_cache_pin_and_watcher_markers(self) -> None:
        """Keep cache observations local, bounded, generation-bound and composable.

        Returns:
            None: Covers unknown, cloud, partial and local states plus the pin
                and active recording overlays without a gallery transport read.
                Verifies shared colors and a native hover tooltip on the marker.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.gallery_pinned.return_value = True
            one = LinkedPhoto(11, 'One')
            two = LinkedPhoto(12, 'Two')
            session.has_cached_photo.side_effect = [True, True, True, True]
            local = probe_gallery_cache_status(session, 7, (one, two), True, Event())
            self.assertEqual(('local', 2, 2, True, True), local)
            session.has_cached_photo.side_effect = [True, False]
            partial = probe_gallery_cache_status(session, 7, (one,), True, Event())
            self.assertEqual(('partial', 0, 1, True, True), partial)
            session.has_cached_photo.side_effect = [False, False]
            cloud = probe_gallery_cache_status(session, 7, (one,), True, Event())
            self.assertEqual(('cloud', 0, 1, True, True), cloud)
            unknown = probe_gallery_cache_status(session, 7, None, False, Event())
            self.assertEqual((None, 0, 0, False, True), unknown)
            session.media_page.assert_not_called()
            session.gallery_tree.assert_not_called()

            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            item = QTreeWidgetItem(['Root'])
            item.setData(0, Qt.ItemDataRole.UserRole, '7')
            photos._gallery_tree.addTopLevelItem(item)
            child = QTreeWidgetItem(['Child'])
            child.setData(0, Qt.ItemDataRole.UserRole, '8')
            item.addChild(child)
            photos._gallery_items = {7: item, 8: child}
            photos._session = session
            photos._identity = (issuer, 1)
            photos._tree_path = photos_account_tree_path(profile, issuer, 1)
            photos._gallery_id = 7
            photos._revision = 3
            try:
                for state in ('unknown', 'cloud', 'partial', 'local'):
                    photos._receive_cache_probe(QtGalleryCacheProbe(
                        session, 7, 3, (state, 1, 1, True, True),
                    ))
                    self.assertEqual(state, photos._cache_states[7])
                    self.assertTrue(photos._gallery_pins[7])
                    self.assertFalse(item.icon(0).isNull())
                    description = '\n'.join((
                        photos._text('cache_' + state), photos._text('cache_marker_pinned'),
                    ))
                    self.assertEqual(description, item.toolTip(0))
                    self.assertEqual(description, item.data(
                        0, Qt.ItemDataRole.AccessibleDescriptionRole,
                    ))
                window.show()
                tree = photos._gallery_tree
                previous = tree.blockSignals(True)
                try:
                    photos._gallery_panel.show()
                    tree.show()
                    self.application.processEvents()
                finally:
                    tree.blockSignals(previous)
                rect = tree.visualItemRect(item)
                self.assertTrue(rect.isValid())
                point = QPoint(rect.left() + tree.iconSize().width() // 2, rect.center().y())
                self.application.sendEvent(tree.viewport(), QHelpEvent(
                    QEvent.Type.ToolTip, point, tree.viewport().mapToGlobal(point),
                ))
                try:
                    self.assertEqual(item.toolTip(0), QToolTip.text())
                finally:
                    QToolTip.hideText()
                session.has_cached_photo.side_effect = None
                session.has_cached_photo.return_value = False
                loaded_rows = (PhotoRow(one.image_id, one.title, one),)
                photos._queue_gallery_cache_probe(loaded_rows)
                self.wait_for(lambda: photos._cache_states[7] == 'cloud')
                photos._receive_cache_probe(QtGalleryCacheProbe(
                    session, 7, 3, ('local', 1, 1, True, True),
                ))
                photos.set_capture_target((issuer, 1, 7))
                self.assertIn(7, photos._capture_markers)
                self.assertIn(photos._text('cache_marker_pinned'), item.toolTip(0))
                self.assertIn(photos._text('cache_marker_watcher'), item.toolTip(0))
                item.setExpanded(False)
                photos.set_capture_target((issuer, 1, 8))
                self.assertIn(7, photos._capture_markers)
                self.assertIn(photos._text('cache_marker_watcher_descendant'), item.toolTip(0))
                self.assertIn(photos._text('cache_marker_watcher'), child.toolTip(0))
                item.setExpanded(True)
                self.assertNotIn(7, photos._capture_markers)
                photos.set_capture_target((issuer, 1, 7))
                bright = qt_icon(
                    'local', size=PHOTO_TREE_MARKER_SIZE, pinned=True,
                    recording=True, pulse=True,
                ).pixmap(PHOTO_TREE_MARKER_SIZE).toImage()
                for mode in (QIcon.Mode.Normal, QIcon.Mode.Active, QIcon.Mode.Selected):
                    for icon_state in (QIcon.State.Off, QIcon.State.On):
                        self.assertEqual(
                            bright,
                            item.icon(0).pixmap(
                                PHOTO_TREE_MARKER_SIZE, mode, icon_state,
                            ).toImage(),
                        )
                expected = qt_icon(
                    'local', size=PHOTO_TREE_MARKER_SIZE,
                    pinned=True, recording=True, pulse=True,
                )
                self.assertEqual(
                    expected.pixmap(PHOTO_TREE_MARKER_SIZE).toImage(),
                    item.icon(0).pixmap(PHOTO_TREE_MARKER_SIZE).toImage(),
                )
                menu_status = qt_icon('local', size=PHOTO_TREE_MARKER_SIZE, pinned=True)
                self.assertEqual(
                    menu_status.pixmap(PHOTO_TREE_MARKER_SIZE).toImage(),
                    photos._gallery_options.icon().pixmap(PHOTO_TREE_MARKER_SIZE).toImage(),
                )
                photos.set_capture_target(None)
                self.assertNotIn(photos._text('cache_marker_watcher'), item.toolTip(0))
                self.assertIn(photos._text('cache_marker_pinned'), item.toolTip(0))
                photos._revision += 1
                photos._receive_cache_probe(QtGalleryCacheProbe(
                    session, 7, 3, ('cloud', 0, 1, True, False),
                ))
                self.assertEqual('local', photos._cache_states[7])
                session.media_page.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_folder_shelf_uses_exact_child_ids_and_shared_view_preferences(self) -> None:
        """Check real shelf navigation and independent portable folder controls.

        Returns:
            None: Stores only the current parent's folder preferences, restores
                the split, and selects a child with a full-width server ID.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            path = photos_account_tree_path(profile, issuer, 1)
            view = path.with_name(path.stem + '.view.json')
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = False
            # A valid identifier outside Qt's signed 32-bit integer signal range.
            high_id = 5_000_000_001
            child = LinkedGallery(high_id, 1, 'Second subgallery')
            first = LinkedGallery(7, 1, 'First subgallery')
            galleries = (LinkedGallery(1, None, 'Parent'), first, child)
            root_rows = (PhotoRow(4, 'Parent photo', LinkedPhoto(4, 'Parent photo')),)
            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            with (mock.patch('uploader.photos.qt.media.read_gallery_photos',
                             side_effect=lambda _session, gallery, _cancel: root_rows if gallery == 1 else ()),
                  mock.patch('uploader.photos.qt.media.stream_thumbnails')):
                try:
                    window.show()
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, galleries, load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: photos._folder_shelf.isVisible() and photos.model.rows == root_rows)
                    self.assertEqual(PHOTOS_TREE_WIDTH, photos.tree_width())
                    self.assertEqual((first, child), photos._folder_shelf.cards.rows)
                    self.assertIs(photos._format_row.parentWidget(), photos._photo_pane)
                    photos._folder_format_buttons['4:5'].click()
                    photos._folder_order.click()
                    self.assertEqual((child, first), photos._folder_shelf.cards.rows)
                    self.assertEqual('4:5', load_gallery_card_format(view, 1, folders=True))
                    self.assertEqual('default', load_gallery_card_format(view, 1))
                    self.assertEqual('newest', load_gallery_photo_order(view, 1, folders=True))
                    self.assertEqual('oldest', load_gallery_photo_order(view, 1))
                    # A manual split is stored in the existing thousandths wire format.
                    photos._save_folder_split(375)
                    self.assertEqual(375, load_gallery_folder_split(view, 1))
                    photos._subgallery_switch.click()
                    self.assertFalse(photos._folder_shelf.isVisible())
                    self.assertIs(photos._format_row.parentWidget(), photos._center_toolbar)
                    photos._subgallery_switch.click()
                    self.assertTrue(photos._folder_shelf.isVisible())
                    photos._folder_shelf._activate(photos._folder_shelf.cards.index(0, 0))
                    self.wait_for(lambda: photos._gallery_id == high_id and not photos._folder_shelf.isVisible())
                    self.assertEqual(high_id, load_photos_tree_preferences(path).selected)
                    self.assertEqual(high_id, int(photos._gallery_tree.currentItem().data(0, Qt.ItemDataRole.UserRole)))
                    session.media_page.assert_not_called()
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_gallery_title_editor_reviews_current_value_and_fences_its_write(self) -> None:
        """Edit a linked gallery through the real native pencil and exact worker.

        Returns:
            None: Renames a child of a hidden gallery while a linked Watcher
                remains active and fences connection changes and accepted writes.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            tree = photos_account_tree_path(profile, issuer, 1)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_edit_gallery_metadata.return_value = True
            session.can_read_media.return_value = True
            parent = LinkedGallery(2, None, 'Hidden parent')
            child = LinkedGallery(1, 2, 'Short tree caption')
            photo_rows = tuple(
                PhotoRow(index, f'Compositor proof photo {index}', LinkedPhoto(index, str(index)))
                for index in range(91, 103)
            )
            patterned_photo = QImage(QSize(256, 160), QImage.Format.Format_RGB32)
            patterned_photo.fill(QColor('#d82e3f'))
            painter = QPainter(patterned_photo)
            colors = ('#16a085', '#f1c40f', '#2874a6', '#d82e3f')
            for row_index in range(4):
                for column_index in range(4):
                    painter.fillRect(
                        QRect(column_index * 64, row_index * 40, 64, 40),
                        QColor(colors[(row_index + column_index) % len(colors)]),
                    )
            painter.end()
            session.read_gallery_edit.return_value = LinkedGalleryEditSnapshot(
                1, 'Complete server title', '', '1', 'unpublished', False, False,
            )
            commands = mock.Mock()
            commands.events = Queue()
            commands.report_target.return_value = None
            watching = CaptureStatus(
                phase='watching', alive=True, capturing=True, linked_mode=True,
                watcher_worker_active=True, can_checkpoint=True,
                capture_target=(issuer, 1, child.gallery_id),
            )
            commands.snapshot.return_value = watching
            entered, released = Event(), Event()

            def save(gallery: int, field: str, value: str, cancel: Event) -> LinkedGalleryEditSnapshot:
                """Hold the existing field writer at its accepted phase.

                Args:
                    gallery (int): Original authorized gallery ID.
                    field (str): Exact field selected by the pencil.
                    value (str): Native user draft submitted to the existing owner.
                    cancel (Event): Current editor lifetime while the write is active.
                Returns:
                    LinkedGalleryEditSnapshot: Confirmed result for precisely that field.
                """
                entered.set()
                if not released.wait(QT_CHILD_SECONDS) or cancel.is_set():
                    raise TimeoutError('The editor fixture did not reach terminal publication.')
                return LinkedGalleryEditSnapshot(gallery, value, '', '2', 'unpublished', False, False)

            session.apply_gallery_edit.side_effect = save
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False, capture=commands)
            photos = window.photos
            def publish_patterned_thumbnails(
                rows: tuple[PhotoRow, ...], _session: LinkingSession | None,
                _gallery: int | None, cancelled: Event,
                publish: Callable[[PhotoFrame | ThumbnailActivity | ThumbnailGroup], None],
            ) -> None:
                """Feed synthetic tiles into the real Photos Quick scene.

                Args:
                    rows (tuple[PhotoRow, ...]): Current native gallery rows.
                    _session (LinkingSession | None): Captured grant, unused by the fixture.
                    _gallery (int | None): Captured gallery ID, unused by the fixture.
                    cancelled (Event): Current thumbnail generation fence.
                    publish (Callable[[PhotoFrame | ThumbnailActivity | ThumbnailGroup], None]):
                        Native thumbnail lane receiver.
                Returns:
                    None: Publishes patterned rasters and healthy completion.
                """
                for row in rows:
                    if cancelled.is_set():
                        return
                    publish(PhotoFrame(row, patterned_photo, patterned_photo.size()))
                publish(ThumbnailGroup(True))

            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=photo_rows),
                mock.patch('uploader.photos.qt.media.read_gallery_tree',
                           return_value=(parent, replace(child, title='New title'))),
                mock.patch('uploader.photos.qt.media.stream_thumbnails',
                           side_effect=publish_patterned_thumbnails),
            ):
                try:
                    window.show()
                    window.show_page('photos')
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (parent, child),
                        load_photos_tree_preferences(tree),
                    ))
                    photos._open_folder(child.gallery_id)
                    self.wait_for(lambda: not photos._load.busy())
                    self.wait_for(lambda: photos._photos_active)
                    photos.viewport(0, min(len(photo_rows), len(photos.model.rows)))
                    visible_photo_id = photos.model.rows[0].identity
                    self.wait_for(lambda: visible_photo_id in photos.model.texture_urls)
                    self.assertEqual(child.gallery_id, photos._gallery_id)
                    commands.snapshot.return_value = replace(watching, can_checkpoint=False)
                    photos._edit_title_button.click()
                    self.assertIsNone(photos._gallery_editor)
                    self.assertEqual(gettext('Wait for the current operation to finish.'), photos.status.text())
                    commands.snapshot.return_value = watching
                    photos.edit_gallery(field='description')
                    self.assertIsNone(photos._gallery_editor)
                    self.assertFalse(photos._can_disconnect())
                    session.read_gallery_edit.assert_not_called()
                    native_screen = (
                        sys.platform == 'win32'
                        and self.application.platformName() == 'windows'
                    )
                    before_desktop = None
                    screen = self.application.primaryScreen() if native_screen else None
                    artifact_root = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                    if native_screen:
                        self.assertIsNotNone(screen)
                        self.application.processEvents()
                        QTest.qWait(OBSERVATION_MS)
                        assert screen is not None
                        before_desktop = screen.grabWindow(0).toImage()
                        self.assertFalse(before_desktop.isNull())
                        if artifact_root:
                            artifacts = Path(artifact_root)
                            artifacts.mkdir(parents=True, exist_ok=True)
                            self.assertTrue(before_desktop.save(str(
                                artifacts / 'gallery-editor-patterned-backdrop.png',
                            )))
                    photos._edit_title_button.click()
                    editor = photos._gallery_editor
                    self.assertIsNotNone(editor)
                    self.wait_for(editor.save_button.isEnabled)
                    self.assertTrue(
                        editor.testAttribute(Qt.WidgetAttribute.WA_TranslucentBackground),
                        'The frameless gallery editor must expose a native alpha surface.',
                    )
                    shadow = editor._surface.graphicsEffect()
                    self.assertIsNotNone(shadow)
                    self.assertLessEqual(shadow.blurRadius(), 8)
                    self.assertEqual(2.0, shadow.offset().y())
                    if native_screen:
                        self.application.processEvents()
                        QTest.qWait(OBSERVATION_MS)
                        after_desktop = screen.grabWindow(0).toImage()
                        self.assertFalse(after_desktop.isNull())
                        if artifact_root:
                            artifacts = Path(artifact_root)
                            artifacts.mkdir(parents=True, exist_ok=True)
                            self.assertTrue(after_desktop.save(str(
                                artifacts / 'gallery-editor-translucent-native.png',
                            )))
                        dialog_rect = QRect(editor.mapToGlobal(QPoint(0, 0)), editor.size())
                        surface_rect = QRect(
                            editor._surface.mapToGlobal(QPoint(0, 0)),
                            editor._surface.size(),
                        )
                        quick_rect = QRect(
                            photos.quick.mapToGlobal(QPoint(0, 0)), photos.quick.size(),
                        )
                        sample_points = [
                            QPoint(x, y)
                            for y in range(max(dialog_rect.top(), quick_rect.top()),
                                           min(dialog_rect.bottom(), quick_rect.bottom()) + 1, 2)
                            for x in range(max(dialog_rect.left(), quick_rect.left()),
                                           min(dialog_rect.right(), quick_rect.right()) + 1, 2)
                            if not surface_rect.contains(QPoint(x, y))
                        ]
                        ratio = after_desktop.devicePixelRatio()
                        screen_origin = screen.geometry().topLeft()

                        def sampled_colors(image: QImage) -> set[str]:
                            """Read composed native pixels around the actual editor card.

                            Args:
                                image (QImage): Full-screen native Windows capture.
                            Returns:
                                set[str]: RGB samples from the popup margin over Photos.
                            """
                            colors: set[str] = set()
                            for point in sample_points:
                                x = round((point.x() - screen_origin.x()) * ratio)
                                y = round((point.y() - screen_origin.y()) * ratio)
                                if 0 <= x < image.width() and 0 <= y < image.height():
                                    colors.add(image.pixelColor(x, y).name())
                            return colors

                        self.assertGreaterEqual(
                            len(sample_points), 4,
                            'No visible gallery margin pixels overlap the editor.',
                        )
                        self.assertGreaterEqual(
                            len(sampled_colors(before_desktop)), 4,
                            'The native photo backdrop is not visible behind the editor area.',
                        )
                        self.assertGreaterEqual(
                            len(sampled_colors(after_desktop)), 4,
                            'The popup margin obscured the gallery pixels instead of compositing them.',
                        )
                    self.assertIsInstance(editor.entry, QLineEdit)
                    self.assertEqual('Complete server title', editor.entry.text())
                    session.apply_gallery_edit.assert_not_called()
                    editor.entry.setText('New title')
                    editor.save_button.click()
                    self.wait_for(entered.is_set)
                    self.assertTrue(photos.busy())
                    editor.reject()
                    self.assertTrue(editor.isVisible())
                    released.set()
                    self.wait_for(lambda: photos._gallery_editor is None)
                    session.apply_gallery_edit.assert_called_once_with(1, 'title', 'New title', mock.ANY)
                    self.wait_for(lambda: photos._gallery_title.text() == 'New title')
                    self.assertEqual('Hidden parent', photos._gallery_items[child.gallery_id].parent().text(0))
                    self.assertTrue(window.transfer_busy())
                    commands.interrupt.assert_not_called()
                    commands.finish.assert_not_called()
                    commands.close.assert_not_called()
                finally:
                    released.set()
                    commands.snapshot.return_value = CaptureStatus()
                    self.wait_for(lambda: not photos.busy())
                    self.exit_window_and_drain_profile(window)

    def test_gallery_create_keeps_failed_draft_and_admits_the_verified_child(self) -> None:
        """Keep one request's title for retry and admit only its verified receipt.

        Returns:
            None: The same journal command consumes the original title and
                parent, displays its confirmed child, and leaves the parent selected.
                A gallery action also follows the exact cached simulator context.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test'
            path = photos_account_tree_path(profile, issuer, 1)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_create_gallery.return_value = True
            session.can_read_media.return_value = False
            parent = LinkedGallery(1, None, 'Parent')
            child = LinkedGallery(2, 1, 'Retained child title')
            receipt = BoundCreateReceipt(child, 'a' * 64)
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False)
            photos = window.photos
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                mock.patch('uploader.photos.qt.actions.QInputDialog.getText', return_value=(child.title, True)) as editor,
                mock.patch('uploader.photos.qt.actions.GalleryCreateJournal.acknowledge') as acknowledge,
                mock.patch('uploader.photos.qt.actions.GalleryCreateJournal.create_or_resume',
                           side_effect=(LinkingError('synthetic lost response'), receipt)) as create,
            ):
                try:
                    window.show()
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (parent,), load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: not photos._load.busy())
                    simbrief = mock.Mock()
                    available = mock.Mock(return_value=False)
                    demand: list[bool] = []
                    photos.simbrief_available = available
                    photos.simbrief_action = simbrief
                    photos.gallery_context_changed.connect(demand.append)
                    photos._populate_gallery_menu()
                    action = photos._simbrief_menu_entry
                    self.assertIsNotNone(action)
                    self.assertFalse(action.isVisible())
                    self.assertEqual([True], demand)
                    available.return_value = True
                    photos.update_simbrief_context(True)
                    self.assertTrue(action.isVisible())
                    action.trigger()
                    simbrief.assert_called_once_with()
                    photos._end_gallery_context(photos._gallery_menu)
                    self.wait_for(lambda: demand == [True, False])
                    photos._create_child_button.click()
                    self.wait_for(lambda: not photos.busy())
                    self.assertNotIn(2, photos._gallery_items)
                    acknowledge.assert_not_called()
                    photos._create_child_button.click()
                    self.wait_for(lambda: not photos.busy() and 2 in photos._gallery_items)
                    self.assertEqual(['', child.title], [call.kwargs['text'] for call in editor.call_args_list])
                    self.assertEqual([mock.call(session, issuer, 1, child.title, 1)] * 2, create.call_args_list)
                    acknowledge.assert_called_once_with(issuer, 1, receipt)
                    self.assertEqual((child,), photos._folder_shelf.cards.rows)
                    self.assertEqual(1, photos._gallery_id)
                    self.assertIsNone(photos._create_draft)
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_gallery_create_survives_unconfirmed_watcher_key_closure(self) -> None:
        """Exercise native gallery creation after a stopped Watcher needs retry.

        Returns:
            None: An in-flight closure blocks creation. A failed closure retains
                the link-change fence while Photos creates a root and a child.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test'
            parent = LinkedGallery(1, None, 'Parent')
            root = LinkedGallery(2, None, 'New root')
            child = LinkedGallery(3, parent.gallery_id, 'New child')
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_create_gallery.return_value = True
            session.can_read_media.return_value = False
            session.can_upload.return_value = True
            commands = mock.Mock()
            commands.events = Queue()
            commands.report_target.return_value = None
            pending = CaptureStatus(context_cleanup_failed=True, linked_mode=True)
            commands.snapshot.return_value = replace(pending, alive=True)
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: None, lambda: None)
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', MAIN.WatcherConfig().activity_history_limit,
                False, capture=commands, connections=connections,
            )
            photos = window.photos
            path = photos_account_tree_path(profile, issuer, 1)
            receipts = (
                BoundCreateReceipt(root, sha256(b'root creation').hexdigest()),
                BoundCreateReceipt(child, sha256(b'child creation').hexdigest()),
            )
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                mock.patch('uploader.photos.qt.actions.QInputDialog.getText',
                           side_effect=((root.title, True), (child.title, True))) as editor,
                mock.patch('uploader.photos.qt.actions.GalleryCreateJournal.acknowledge'),
                mock.patch('uploader.photos.qt.actions.GalleryCreateJournal.create_or_resume',
                           side_effect=receipts) as create,
                mock.patch('uploader.photos.qt.actions.verify_linked_upload_target') as verify,
            ):
                try:
                    window.show()
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (parent,), load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: not photos._load.busy())
                    photos.create_gallery(choose_parent=False)
                    editor.assert_not_called()
                    create.assert_not_called()
                    self.assertEqual(
                        gettext('Wait for the current operation to finish.'),
                        photos.status.text(),
                    )

                    commands.snapshot.return_value = pending
                    photos.select_upload_gallery(parent.gallery_id)
                    self.assertEqual(
                        gettext('Wait for the current operation to finish.'),
                        photos.status.text(),
                    )
                    verify.assert_not_called()
                    select.assert_not_called()
                    photos.create_gallery(choose_parent=False)
                    self.wait_for(
                        lambda: not photos.busy() and root.gallery_id in photos._gallery_items,
                    )
                    photos._create_child_button.click()
                    self.wait_for(
                        lambda: not photos.busy() and child.gallery_id in photos._gallery_items,
                    )
                    self.assertEqual([
                        mock.call(session, issuer, 1, root.title, None),
                        mock.call(session, issuer, 1, child.title, parent.gallery_id),
                    ], create.call_args_list)
                    commands.retry_context_cleanup.assert_not_called()
                    self.assertTrue(window.transfer_busy())
                finally:
                    commands.snapshot.return_value = CaptureStatus()
                    self.exit_window_and_drain_profile(window)

    def test_gallery_context_menu_groups_actions_and_opens_the_clicked_gallery(self) -> None:
        """Check the real tree menu on desktop and narrow Qt layouts.

        Returns:
            None: The first two actions are scannable and the browser handoff
                targets the context row while the selected gallery stays put.
        """
        language = current_language()
        configure_language('cs')
        self.addCleanup(configure_language, language)
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            save_ui_language(profile, 'cs')
            issuer = 'https://gallery.example.test/Galerie'
            parent = LinkedGallery(1, None, 'Mass Effect')
            child = LinkedGallery(2, parent.gallery_id, 'Screenshoty')
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.matches_issuer.side_effect = lambda candidate: candidate == issuer
            session.can_create_gallery.return_value = True
            session.can_read_media.return_value = True
            session.can_read_admin_media.return_value = True
            session.can_edit_gallery_metadata.return_value = True
            session.can_change_gallery_visibility.return_value = True
            session.can_upload.return_value = True
            session.gallery_pinned.return_value = False
            connections = ConnectionActions(mock.Mock(), mock.Mock(), lambda: None, lambda: None)
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', MAIN.WatcherConfig().activity_history_limit,
                False, connections=connections,
            )
            photos = window.photos
            photos.start_contextual = mock.Mock()
            tree = photos._gallery_tree
            path = photos_account_tree_path(profile, issuer, 1)
            artifact_dir = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                mock.patch('uploader.photos.qt.actions.webbrowser.open', return_value=True) as browser,
            ):
                try:
                    window.show()
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (parent, child), load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: not photos._load.busy())
                    self.assertEqual(parent.gallery_id, photos._gallery_id)
                    tree.expandItem(photos._gallery_items[parent.gallery_id])
                    for variant, size in (
                        ('desktop', (window.width(), window.height())),
                        ('narrow', QT_WINDOW_MINIMUM),
                    ):
                        window.resize(*size)
                        self.application.processEvents()
                        row = tree.visualItemRect(photos._gallery_items[child.gallery_id])
                        self.assertTrue(row.isValid())
                        photos._tree_context_menu(row.center())
                        menu = photos._active_gallery_menu
                        assert menu is not None
                        self.wait_for(menu.isVisible)
                        sections = [action for action in menu.actions() if action.isSeparator()]
                        self.assertEqual([
                            'Galerie', gettext('Watcher'), 'Lokální cache', 'Úpravy a nástroje',
                        ], [action.text() for action in sections])
                        entries = [action for action in menu.actions() if not action.isSeparator()]
                        self.assertEqual(
                            ['Přidat podgalerii', 'Zobrazit online galerii'],
                            [entry.text() for entry in entries[:2]],
                        )
                        for action in menu.actions():
                            geometry = menu.actionGeometry(action)
                            self.assertTrue(geometry.isValid() and menu.rect().contains(geometry))
                            if not action.isSeparator() and not action.isCheckable():
                                self.assertFalse(action.icon().isNull(), action.text())
                        if artifact_dir:
                            artifacts = Path(artifact_dir)
                            artifacts.mkdir(parents=True, exist_ok=True)
                            image_path = artifacts / f'gallery-context-menu-{variant}.png'
                            self.assertTrue(menu.grab().save(str(image_path)))
                        if variant == 'narrow':
                            QTest.mouseClick(
                                menu, Qt.MouseButton.LeftButton,
                                pos=menu.actionGeometry(entries[1]).center(),
                            )
                        else:
                            menu.close()
                    browser.assert_called_once_with(
                        f'{issuer}/index.php?page=admin_edit_gallery'
                        f'&id={child.gallery_id}&open_online=1',
                    )
                    self.assertEqual(parent.gallery_id, photos._gallery_id)
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_photos_watcher_menu_rejects_a_stale_capture_target(self) -> None:
        """Keep the active gallery clear and reject a stale switch action.

        Returns:
            None: The exact gallery is disabled, another gallery offers a
                switch, and a captured QAction cannot start against changed
                Watcher authority.
        """
        language = current_language()
        configure_language('en')
        self.addCleanup(configure_language, language)
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            save_ui_language(profile, 'en')
            issuer = 'https://gallery.example.test/Galerie'
            root = LinkedGallery(1, None, 'Mass Effect')
            active = LinkedGallery(2, root.gallery_id, 'Current gallery')
            another = LinkedGallery(3, root.gallery_id, 'Another gallery')
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.matches_issuer.side_effect = lambda candidate: candidate == issuer
            session.can_read_media.return_value = True
            session.can_upload.return_value = True
            session.gallery_pinned.return_value = False
            connections = ConnectionActions(mock.Mock(), mock.Mock(), mock.Mock(), mock.Mock())
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', MAIN.WatcherConfig().activity_history_limit,
                False, connections=connections,
            )
            photos = window.photos
            photos.start_contextual = mock.Mock()
            tree = photos._gallery_tree
            preferences_path = photos_account_tree_path(profile, issuer, 1)
            with mock.patch(
                'uploader.photos.qt.media.read_gallery_photos', return_value=(),
            ):
                try:
                    window.show()
                    window.show_page('photos')
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (root, active, another),
                        load_photos_tree_preferences(preferences_path),
                    ))
                    self.wait_for(lambda: not photos._load.busy())
                    photos.set_capture_target((issuer, 1, active.gallery_id))
                    tree.expandItem(photos._gallery_items[root.gallery_id])

                    active_row = tree.visualItemRect(
                        photos._gallery_items[active.gallery_id],
                    )
                    self.assertTrue(active_row.isValid())
                    photos._tree_context_menu(active_row.center())
                    active_menu = photos._active_gallery_menu
                    assert active_menu is not None
                    self.wait_for(active_menu.isVisible)
                    active_action = next(
                        action for action in active_menu.actions()
                        if action.text() == 'Watcher already uses this gallery'
                    )
                    self.assertFalse(active_action.isEnabled())
                    active_menu.close()

                    another_row = tree.visualItemRect(
                        photos._gallery_items[another.gallery_id],
                    )
                    self.assertTrue(another_row.isValid())
                    photos._tree_context_menu(another_row.center())
                    other_menu = photos._active_gallery_menu
                    assert other_menu is not None
                    self.wait_for(other_menu.isVisible)
                    switch_action = next(
                        action for action in other_menu.actions()
                        if action.text() == 'Switch Watcher to this gallery'
                    )
                    self.assertTrue(switch_action.isEnabled())
                    photos.set_capture_target((issuer, 1, root.gallery_id))
                    switch_action.trigger()
                    photos.start_contextual.assert_not_called()
                    self.assertEqual(
                        'The Watcher target changed. Reopen this gallery menu.',
                        photos.status.text(),
                    )
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_photos_load_simbrief_is_independent_of_gallery_menu_context(self) -> None:
        """Expose the load-only action for eligible linked Photos grids.

        Returns:
            None: Cached simulator presence controls the above-grid action,
                unrelated Watcher gallery context hides it, and clicking it
                delegates only to the existing load callback.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            path = photos_account_tree_path(profile, issuer, 1)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = True
            session.can_upload.return_value = True
            row = PhotoRow(7, 'Synthetic photo', LinkedPhoto(7, 'Synthetic photo'))
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False)
            photos = window.photos
            available = mock.Mock(return_value=True)
            load_plan = mock.Mock()
            photos.simbrief_available = available
            photos.load_simbrief_action = load_plan
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=(row,)),
                mock.patch('uploader.photos.qt.media.stream_thumbnails'),
            ):
                try:
                    window.show()
                    window.tabs.setCurrentWidget(photos)
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (LinkedGallery(1, None, 'Root'),),
                        load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: photos.model.rows == (row,))
                    button = photos.findChild(QPushButton, 'photosLoadSimBrief')
                    self.assertIsNotNone(button)
                    self.wait_for(button.isVisible)
                    button.click()
                    load_plan.assert_called_once_with()

                    available.return_value = False
                    photos.update_simbrief_context(False)
                    self.assertFalse(button.isVisible())
                    available.return_value = True
                    photos.update_simbrief_context(True)
                    photos.set_capture_target((issuer, 1, 2))
                    self.assertFalse(button.isVisible())
                    load_plan.assert_called_once_with()
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_photos_retries_catalogue_after_typed_transport_failure(self) -> None:
        """Retry one exact catalogue after a classified no-response failure.

        Returns:
            None: One current gallery read retries through the existing owner,
                keeps the Lightbox and its selected photo, clears its wait
                status on success, and cancels after rebinding.
        """
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        session.available.return_value = True
        session.can_read_media.return_value = True
        session.keepalive_due.return_value = False
        gallery = FIXTURE_GALLERY_ID
        original = LinkedPhoto(913, 'Open photo')
        added = LinkedPhoto(914, 'New photo')
        finished = Event()
        reads: list[int] = []
        raster = QImage(QSize(8, 8), QImage.Format.Format_RGB888)
        raster.fill(QColor('blue'))
        frame = PhotoFrame(PhotoRow(original.image_id, original.title, original),
                           raster, raster.size())

        def read_catalogue(
            gallery_id: int, after_id: int | None, cancelled: Event,
        ) -> LinkedMediaPage:
            """Return the renewed album after one exact temporary transport failure.

            Args:
                gallery_id (int): Selected physical gallery ID.
                after_id (int | None): Exclusive cursor, absent for this single page.
                cancelled (Event): The current read's cancellation fence.
            Returns:
                LinkedMediaPage: The original or renewed authorized fixture page.
            Raises:
                LinkingResponseError: The refresh has a typed temporary no-response.
            """
            self.assertIsNone(after_id)
            self.assertFalse(cancelled.is_set())
            reads.append(gallery_id)
            if len(reads) == 1:
                return LinkedMediaPage(gallery_id, None, (original,), None)
            if len(reads) == 2:
                raise LinkingResponseError(
                    'media', 'app_linking_media', None, 'other',
                    'transport_failure', operation_finished=finished,
                )
            self.assertTrue(finished.is_set())
            renewed = replace(original, thumbnail_verified_at=time.monotonic())
            return LinkedMediaPage(gallery_id, None, (renewed, added), None)

        session.media_page.side_effect = read_catalogue
        with (
            tempfile.TemporaryDirectory() as folder,
            mock.patch('uploader.qt_photos.read_photo', return_value=frame),
        ):
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 500, False)
            photos = window.photos
            # Patch only this instance after PySide builds its native widget type.
            quiet_group = mock.patch.object(photos, '_start_group')
            quiet_group.start()
            try:
                photos._session = session
                photos._identity = ('https://gallery.example.test', 1)
                photos._gallery_id = gallery
                photos._newest = True
                photos._sync_connection_state()
                window.show()
                window.show_page('photos')
                self.wait_for(
                    lambda: photos._photos_active and photos.quick.isVisible(),
                    'Qt did not mount the linked Photos view.',
                )

                photos.refresh()
                self.wait_for(lambda: original.image_id in photos.model.index_by_id
                              and not photos._load.busy())
                photos.openPhoto(photos.model.index_by_id[original.image_id])
                self.wait_for(lambda: bool(photos.detailUrl) and not photos._details.busy())
                detail_url = photos.detailUrl
                self.assertEqual({original.image_id}, set(photos.model.selected))

                photos.refresh()
                self.wait_for(
                    lambda: photos._catalogue_retry.deadline is not None
                    and not photos._load.busy(),
                    'Typed temporary catalogue failure did not enter retry wait.',
                )
                self.assertEqual([gallery, gallery], reads)
                assert photos._catalogue_retry_target is not None
                self.assertIs(session, photos._catalogue_retry_target[0])
                self.assertEqual(gallery, photos._catalogue_retry_target[1])
                self.assertIn('retrying in', photos.status.text())
                photos._catalogue_retry_timer.stop()
                photos._catalogue_retry.deadline = time.monotonic()
                photos._resume_catalogue_retry()
                self.assertTrue(photos._catalogue_retry_timer.isActive())
                self.assertEqual([gallery, gallery], reads)
                self.assertEqual(tr(photos.language, 'linking_media_wait_ready'), photos.status.text())
                self.assertEqual(detail_url, photos.detailUrl)
                finished.set()
                photos._catalogue_retry_timer.start(0)
                self.wait_for(
                    lambda: added.image_id in photos.model.index_by_id
                    and not photos._load.busy(),
                    'The same catalogue did not recover automatically.',
                )
                self.assertEqual([gallery, gallery, gallery], reads)
                self.assertIs(photos._session, session)
                self.assertEqual(gallery, photos._gallery_id)
                self.assertEqual({original.image_id}, set(photos.model.selected))
                self.assertTrue(photos.detailOpen)
                self.assertEqual(detail_url, photos.detailUrl)
                self.assertEqual('2 / 2', photos.detailPosition)
                self.assertEqual('', photos.status.text())

                # A pending result from the prior gallery cannot retry after
                # the user's selection changes while its view remains mounted.
                photos._catalogue_retry_target = (session, gallery)
                photos._catalogue_retry.deadline = time.monotonic()
                photos._gallery_id = gallery + 1
                photos._resume_catalogue_retry()
                self.assertIsNone(photos._catalogue_retry.deadline)
                self.assertEqual([gallery, gallery, gallery], reads)
            finally:
                quiet_group.stop()
                self.exit_window_and_drain_profile(window)

    def test_photos_retries_missing_thumbnails_after_physical_release(self) -> None:
        """Recover partial albums while Qt Photos serves foreground details.

        Returns:
            None: Each held physical read retries only its missing row; view
                timers, reader lanes and decoded texture bytes remain bounded;
                a current detail also replaces a stale selection independently.
        """
        runs: dict[
            int,
            tuple[PhotoRow, PhotoRow, Event, list[tuple[int, ...]]],
        ] = {}
        for cycle in range(QT_PHOTOS_RETRY_ENDURANCE_CYCLES):
            first_id = 41 + cycle * 2
            gallery_id = 17 + cycle
            first = PhotoRow(
                first_id, f'Already loaded {cycle}',
                LinkedPhoto(first_id, f'Already loaded {cycle}'),
            )
            second = PhotoRow(
                first_id + 1, f'Recoverable read {cycle}',
                LinkedPhoto(first_id + 1, f'Recoverable read {cycle}'),
            )
            runs[gallery_id] = (first, second, Event(), [])
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        session.available.return_value = True
        session.can_read_media.return_value = True
        session.keepalive_due.return_value = False
        detail_states: dict[
            int,
            tuple[Event, Event, list[tuple[int, int, bool]]],
        ] = {
            gallery_id: (Event(), Event(), [])
            for gallery_id in runs
        }

        detail_body_stream = BytesIO()
        with Image.new('RGB', (8, 8), 'blue') as detail_image:
            detail_image.save(detail_body_stream, format='PNG')
        detail_body = detail_body_stream.getvalue()

        def read_authorized_detail(
            requested_gallery: int,
            image_id: int,
            thumbnail: bool,
            cancelled: Event | None = None,
            *,
            cache_eligible: bool | None = None,
            thumbnail_etag: str | None = None,
            thumbnail_verified_at: float | None = None,
            preload_eligible: bool | None = None,
            preload_thumbnail_etag: str | None = None,
            preload_verified_at: float | None = None,
            timings: MediaReadTimings | None = None,
            use_preloaded_snapshot: bool = False,
            bypass_cache_on_contention: bool = False,
        ) -> tuple[bytes, str]:
            """Return fixture bytes only for a current row in its exact gallery.

            Args:
                requested_gallery (int): Physical owner from the Photos request.
                image_id (int): Exact descriptor identity requested by read_photo.
                thumbnail (bool): Whether the shared caller requested a thumbnail.
                cancelled (Event | None): Current detail generation's fence.
                cache_eligible (bool | None): Descriptor's public-cache permission.
                thumbnail_etag (str | None): Current descriptor validator.
                thumbnail_verified_at (float | None): Proof time for its validator.
                preload_eligible (bool | None): Current Admin preload permission.
                preload_thumbnail_etag (str | None): Admin thumbnail validator.
                preload_verified_at (float | None): Admin proof time.
                timings (MediaReadTimings | None): Optional transport observation.
                use_preloaded_snapshot (bool): Whether the detail may use its
                    explicitly authorized saved snapshot.
                bypass_cache_on_contention (bool): Whether a detail may bypass
                    optional cache work held by another local reader.

            Returns:
                tuple[bytes, str]: Encoded fixture image and its PNG media type.
            """
            self.assertIn(requested_gallery, detail_states)
            first, second, _release, _requests = runs[requested_gallery]
            entered, release, reads = detail_states[requested_gallery]
            self.assertIn(image_id, (first.identity, second.identity))
            self.assertFalse(thumbnail)
            self.assertTrue(use_preloaded_snapshot)
            self.assertTrue(bypass_cache_on_contention)
            self.assertFalse(cancelled.is_set() if cancelled is not None else False)
            reads.append((requested_gallery, image_id, thumbnail))
            if image_id == first.identity and sum(
                request_id == first.identity for _, request_id, _ in reads
            ) == 1:
                entered.set()
                if not release.wait(FIXTURE_CALLBACK_WAIT_SECONDS):
                    raise TimeoutError('Held detail fixture was not released.')
            return detail_body, 'image/png'

        session.media_photo.side_effect = read_authorized_detail
        raster = QImage(QSize(8, 8), QImage.Format.Format_RGB888)
        raster.fill(Qt.GlobalColor.green)
        lifecycle_samples: list[tuple[int, int, int, int, int, int]] = []

        def partial_then_complete(
            rows: tuple[PhotoRow, ...], linked: LinkingSession | None,
            gallery_id: int | None, cancelled: Event,
            publish: Callable[[PhotoFrame], None],
        ) -> None:
            """Publish the first frame and report a held transient for the next.

            Args:
                rows (tuple[PhotoRow, ...]): Current visible missing rows.
                linked (LinkingSession | None): Captured Photos grant.
                gallery_id (int | None): Captured gallery identity.
                cancelled (Event): Exact viewport generation's cancellation.
                publish (Callable[[PhotoFrame], None]): Native lane frame receiver.

            Returns:
                None: Delivers the currently authorized synthetic frames.

            Raises:
                LinkingResponseError: First request returns an observed HTTP 503.
            """
            self.assertIsNotNone(gallery_id)
            assert gallery_id is not None
            first, second, physical_release, requests = runs[gallery_id]
            self.assertIs(session, linked)
            self.assertFalse(cancelled.is_set())
            requests.append(tuple(row.identity for row in rows))
            for row in rows:
                if len(requests) == 1 and row.identity == second.identity:
                    raise LinkingResponseError(
                        'media', 'app_linking_thumbnail_batch', 503,
                        'json', 'http_status', operation_finished=physical_release,
                    )
                self.assertTrue(row.identity == first.identity or physical_release.is_set())
                publish(PhotoFrame(row, raster, raster.size()))

        with tempfile.TemporaryDirectory() as folder, mock.patch(
            'uploader.photos.qt.media.stream_thumbnails', side_effect=partial_then_complete,
        ):
            window = QtWindow(Path(folder), MAIN.APP_VERSION, '', 500, False)
            photos = window.photos
            try:
                # Mount a complete linked view. The session alone keeps the
                # actual native splitter hidden behind the Connect card.
                photos._session = session
                photos._identity = ('https://gallery.example.test', 1)
                photos._sync_connection_state()
                window.show()
                window.show_page('photos')
                self.wait_for(
                    lambda: photos._photos_active and photos.quick.isVisible(),
                    'Qt did not mount the linked Photos grid.',
                )
                photos._newest = False
                thumbnail_lane = photos._thumbnails
                retry_timer = photos._thumbnail_retry_timer
                cache_probe_patch = mock.patch.object(
                    photos, '_queue_gallery_cache_probe',
                )
                cache_probe_patch.start()
                self.addCleanup(cache_probe_patch.stop)

                for cycle, (gallery_id, run) in enumerate(runs.items()):
                    first, second, physical_release, requests = run
                    if cycle:
                        window.show_page('watcher')
                        self.wait_for(lambda: not photos._photos_active)
                        self.assertFalse(photos._viewport_timer.isActive())
                        window.show_page('photos')
                        self.wait_for(lambda: photos._photos_active)

                    photos._gallery_id = gallery_id
                    retired_texture_keys = set(photos._tiles.values())
                    photos._install_catalogue((second, first))
                    self.assertFalse(
                        retired_texture_keys.intersection(photos.textures._images),
                    )
                    self.wait_for(
                        lambda: photos._thumbnail_retry.deadline is not None,
                        f'Gallery {gallery_id} did not enter its retry wait from '
                        'the native grid.',
                    )
                    expected = [(first.identity, second.identity)]
                    self.assertEqual(expected, requests)
                    self.assertEqual({first.identity}, set(photos._tiles))
                    retained_key = photos._tiles[first.identity]
                    deadline = photos._thumbnail_retry.deadline
                    assert deadline is not None
                    if cycle == 0:
                        self.wait_for(lambda: time.monotonic() >= deadline)
                    else:
                        # Expire the repeated wait independently from the
                        # separately held physical operation and real QTimer.
                        photos._thumbnail_retry.deadline = time.monotonic()
                    photos._resume_thumbnail_group()
                    self.assertTrue(retry_timer.isActive())
                    self.assertFalse(thumbnail_lane.busy())
                    self.assertFalse(physical_release.is_set())
                    self.assertEqual(
                        expected, requests,
                        'The held physical request must not be replayed.',
                    )
                    self.assertEqual('', photos.status.text())
                    self.assertIsNone(self.application.activeModalWidget())

                    first_index = photos.model.index_by_id[first.identity]
                    second_index = photos.model.index_by_id[second.identity]
                    detail_entered, detail_release, detail_reads = detail_states[
                        gallery_id
                    ]
                    photos.model.select({first.identity})
                    photos.openPhoto(first_index)
                    self.wait_for(
                        detail_entered.is_set,
                        'Qt Photos did not admit its detail while thumbnail '
                        'release remained pending.',
                    )
                    photos.openPhoto(second_index)
                    detail_release.set()
                    self.wait_for(
                        lambda: photos._detail_display_index == second_index
                        and photos.detailTitle == second.title
                        and not photos._details.busy(),
                        'The newest detail did not replace the cancelled selection.',
                    )
                    self.assertFalse(
                        physical_release.is_set(),
                        'Foreground detail waited for thumbnail physical release.',
                    )
                    self.assertEqual(
                        [
                            (gallery_id, first.identity, False),
                            (gallery_id, second.identity, False),
                        ],
                        detail_reads,
                    )
                    self.assertIsNone(self.application.activeModalWidget())

                    photos.dismissPhoto()
                    self.assertFalse(photos._details.busy())
                    self.assertEqual('', photos.detailUrl)
                    self.assertTrue(retry_timer.isActive())
                    self.assertIsNotNone(photos._thumbnail_retry.deadline)
                    self.assertEqual(expected, requests)
                    self.assertFalse(physical_release.is_set())
                    self.wait_for(
                        lambda: second.identity in photos._wanted,
                        'The restored native grid did not include both cards.',
                    )
                    # The native GridView can briefly report an empty range
                    # after a visibility change and before scroll layout.
                    photos.viewport(len(photos.model.rows), len(photos.model.rows))
                    photos._apply_viewport()
                    self.assertIn(second.identity, photos._wanted)
                    self.assertEqual(retained_key, photos._tiles[first.identity])
                    self.assertEqual(expected, requests)
                    physical_release.set()
                    try:
                        self.wait_for(
                            lambda: second.identity in photos._tiles
                            and not photos._group and not thumbnail_lane.busy(),
                        )
                    except AssertionError as error:
                        raise AssertionError(
                            f'Gallery {gallery_id} did not restore its missing row. '
                            f'Requests={requests!r}, wanted={photos._wanted!r}, '
                            f'viewport={photos._requested!r}, '
                            f'rows={len(photos.model.rows)}, '
                            f'active={photos._photos_active}, '
                            f'group={photos._group!r}, tiles={tuple(photos._tiles)!r}, '
                            f'retry={retry_timer.isActive()}, '
                            f'deadline={photos._thumbnail_retry.deadline!r}.'
                        ) from error
                    self.assertEqual([*expected, (second.identity,)], requests)
                    self.assertEqual(retained_key, photos._tiles[first.identity])
                    self.assertEqual('', photos.status.text())
                    self.assertFalse(retry_timer.isActive())
                    self.assertIsNone(photos._thumbnail_retry.deadline)
                    self.assertIsNone(photos._thumbnail_group_retry)
                    self.assertEqual((), photos._group)
                    self.assertEqual(set(), photos._loading_thumbnails)
                    self.assertTrue(thumbnail_lane._events.empty())
                    self.assertIsNone(thumbnail_lane._terminal_event)
                    self.assertIsNone(thumbnail_lane._pending)
                    self.assertEqual(2, len(photos._tiles))
                    self.assertEqual(3, len(photos.textures._images))
                    texture_bytes = sum(
                        image.sizeInBytes()
                        for image in photos.textures._images.values()
                    )
                    lifecycle_samples.append((
                        int(thumbnail_lane.busy()),
                        int(retry_timer.isActive()),
                        len(photos._tiles), len(photos.textures._images),
                        texture_bytes, int(photos._details.busy()),
                    ))
                    self.assertEqual(0, photos._retained_bytes)
                    self.assertIs(thumbnail_lane, photos._thumbnails)
                    self.assertIs(retry_timer, photos._thumbnail_retry_timer)

                self.assertTrue(lifecycle_samples)
                self.assertTrue(
                    all(sample == lifecycle_samples[0]
                        for sample in lifecycle_samples),
                    f'Qt Photos owners or decoded bytes grew across recovery: '
                    f'{lifecycle_samples!r}',
                )
            finally:
                for _first, _second, physical_release, _requests in runs.values():
                    physical_release.set()
                for _entered, detail_release, _reads in detail_states.values():
                    detail_release.set()
                self.exit_window_and_drain_profile(window)

    def test_photos_simbrief_gallery_preview_screenshots(self) -> None:
        """Capture the actual Czech Photos gallery before and after SimBrief load.

        Returns:
            None: Real Qt gallery and capture controls show synthetic photo cards,
                then the route from a real DesktopCapture command and stubbed API.
        """
        language = current_language()
        route = 'LKPR → ESSA'
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder).resolve()
            save_ui_language(profile, 'cs')
            issuer = 'https://scenic-air.example.test/'
            account_id = 1704
            preference_path = photos_account_tree_path(profile, issuer, account_id)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = True
            session.can_upload.return_value = True
            rows = (
                PhotoRow(401, 'Přiblížení na dráhu 24 · LKPR', LinkedPhoto(
                    401, 'Přiblížení na dráhu 24 · LKPR',
                )),
                PhotoRow(402, 'Podvečerní stojánka · Praha', LinkedPhoto(
                    402, 'Podvečerní stojánka · Praha',
                )),
                PhotoRow(403, 'Výstup nad pobřeží · Island', LinkedPhoto(
                    403, 'Výstup nad pobřeží · Island',
                )),
            )
            # These 360 × 220 RGB rasters are synthetic fixture photos, not user data.
            mountain_color = (62, 103, 87)

            def synthetic_photo(base: tuple[int, int, int]) -> QImage:
                """Render one small in-memory aviation thumbnail for the gallery.

                Args:
                    base (tuple[int, int, int]): Synthetic sky color for this photo.
                Returns:
                    QImage: Detached Qt raster with synthetic runway and landscape art.
                """
                canvas = Image.new('RGB', (360, 220), base)
                drawing = ImageDraw.Draw(canvas)
                drawing.rectangle((0, 150, 360, 220), fill=(39, 52, 54))
                drawing.polygon(
                    ((0, 150), (92, 86), (168, 150)), fill=(54, 89, 78),
                )
                drawing.polygon(
                    ((114, 151), (220, 69), (332, 151)), fill=mountain_color,
                )
                drawing.rectangle((170, 151, 191, 220), fill=(79, 84, 81))
                drawing.ellipse((278, 26, 316, 64), fill=(240, 194, 105))
                return QImage(
                    canvas.tobytes(), 360, 220, 360 * 3,
                    QImage.Format.Format_RGB888,
                ).copy()

            frames = {
                row.identity: synthetic_photo(color)
                for row, color in zip(rows, (
                    (93, 157, 190), (211, 126, 91), (88, 147, 175),
                ))
            }

            def stream_synthetic_thumbnails(
                group: tuple[PhotoRow, ...], _linked: LinkingSession | None,
                _gallery_id: int | None, cancelled: Event,
                publish: Callable[
                    [PhotoFrame | ThumbnailActivity | ThumbnailGroup], None
                ],
            ) -> None:
                """Publish synthetic decoded pixels through the real Qt thumbnail lane.

                Args:
                    group (tuple[PhotoRow, ...]): Exact visible gallery rows.
                    _linked (LinkingSession | None): Current synthetic gallery grant.
                    _gallery_id (int | None): Current synthetic gallery identity.
                    cancelled (Event): Real view-generation cancellation fence.
                    publish (Callable[[PhotoFrame | ThumbnailActivity | ThumbnailGroup], None]):
                        QtReadLane receiver for thumbnail activity and pixels.
                Returns:
                    None: Delivers only current in-memory synthetic frames.
                """
                identities = tuple(row.identity for row in group)
                publish(ThumbnailActivity(identities))
                for row in group:
                    if cancelled.is_set():
                        return
                    frame = frames[row.identity]
                    publish(PhotoFrame(row, frame, frame.size()))
                publish(ThumbnailActivity(()))
                publish(ThumbnailGroup(True))

            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            mode.view.return_value.state = 'legacy'
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                capture_owner = MAIN.DesktopCapture(
                    store, lambda: config, mode, lambda: None,
                )
            process_presence = mock.Mock()
            process_presence.flight_detected = True
            process_presence.action_label.return_value = 'Let ukončit'
            process_presence.text.return_value = 'Let ukončit'
            planned = DispatchPlan(
                'LKPR', 'ESSA', 'DCT', 'Airbus A320', '148', '8900', 'kg',
                '2406', '2026-11-27T12:00:00Z', flight_number='CSA204',
                callsign='CSA204',
                origin_name='Praha Ruzyně', destination_name='Stockholm Arlanda',
            )
            preview_dir = os.environ.get('PHP_GALLERY_SIMBRIEF_PREVIEW_DIR')
            configure_language('cs')
            try:
                with (
                    mock.patch(
                        'uploader.qt_application.GamePresence',
                        return_value=process_presence,
                    ),
                    mock.patch.object(watcher_desktop, 'fetch_dispatch', return_value=planned) as fetch,
                    mock.patch(
                        'uploader.photos.qt.media.read_gallery_photos', return_value=rows,
                    ),
                    mock.patch(
                        'uploader.photos.qt.media.stream_thumbnails',
                        side_effect=stream_synthetic_thumbnails,
                    ),
                    mock.patch.object(
                        QInputDialog, 'getText', return_value=('simbrief-demo', True),
                    ) as identity,
                ):
                    window = QtWindow(
                        profile, MAIN.APP_VERSION, '', 500, False,
                        capture=capture_owner,
                    )
                    capture = window.capture
                    assert capture is not None
                    if capture._presence is None:
                        capture._presence = process_presence
                    photos = window.photos
                    photos.update_simbrief_context(capture.simbrief_available())
                    # A desktop fixture viewport with room for all three photos.
                    window.resize(1080, 640)
                    window.show()
                    window.show_page('photos')

                    def thumbnails_painted() -> bool:
                        """Verify the current rendered frame contains each fixture photo.

                        Returns:
                            bool: Each visible card has its actual raster and the
                                thumbnail loading strip has cleared.
                        """
                        if photos.progress.isVisible():
                            return False
                        grid = photos.quick.rootObject().findChild(QQuickItem, 'photosGrid')
                        if grid is None:
                            return False
                        tiles = tuple(
                            tile for tile in grid.property('contentItem').childItems()
                            if tile.objectName() == 'photoTile' and not tile.property('pooled')
                        )
                        frame = photos.quick.grabFramebuffer()
                        if len(tiles) != len(rows) or frame.isNull():
                            return False
                        x_scale = frame.width() / photos.quick.width()
                        y_scale = frame.height() / photos.quick.height()
                        for tile in tiles:
                            thumbnail = tile.findChild(QQuickItem, 'photoThumbnail')
                            if thumbnail is None:
                                return False
                            center = thumbnail.mapToScene(QPointF(
                                thumbnail.width() / 2, thumbnail.height() / 2,
                            ))
                            pixel = frame.pixelColor(
                                int(center.x() * x_scale), int(center.y() * y_scale),
                            )
                            if pixel.getRgb()[:3] != mountain_color:
                                return False
                        return True

                    try:
                        photos._receive_catalogue(LinkedPhotos(
                            session, issuer, account_id,
                            (LinkedGallery(1, None, 'Scenic Aviation · Fotogalerie'),),
                            load_photos_tree_preferences(preference_path),
                        ))
                        button = photos.findChild(QPushButton, 'photosLoadSimBrief')
                        self.wait_for(lambda: (
                            photos._photos_active and button is not None
                            and button.isVisible()
                            and len(photos.model.texture_urls) == len(rows)
                        ))
                        self.assertIsNotNone(button)
                        self.assertEqual('cs', current_language())
                        self.assertEqual(tr('cs', 'simbrief_load_quick'), button.text())
                        self.assertEqual('', photos._simbrief_status.text())
                        if preview_dir:
                            self.wait_for(thumbnails_painted)
                            destination = Path(preview_dir)
                            destination.mkdir(parents=True, exist_ok=True)
                            before = window.grab()
                            self.assertFalse(before.isNull())
                            self.assertTrue(before.save(
                                str(destination / '01-nacist-simbrief.png'),
                            ))

                        button.click()
                        self.wait_for(lambda: not capture.busy())
                        self.wait_for(lambda: photos._simbrief_route == route)
                        self.assertTrue(photos._simbrief_status.isVisible())
                        self.assertEqual(
                            tr('cs', 'simbrief_ready') + ' · ' + route,
                            photos._simbrief_status.text(),
                        )
                        identity.assert_called_once()
                        fetch.assert_called_once_with('simbrief-demo')
                        self.assertEqual(planned, capture_owner.dispatch)
                        if preview_dir:
                            self.wait_for(thumbnails_painted)
                            after = window.grab()
                            self.assertFalse(after.isNull())
                            self.assertTrue(after.save(
                                str(destination / '02-simbrief-nacten.png'),
                            ))
                    finally:
                        self.exit_window_and_drain_profile(window)
            finally:
                configure_language(language)

    def test_native_switch_pixmap_preserves_all_rows_of_tk_artwork(self) -> None:
        """Check the native adapter does not misalign or alter any switch row.

        Returns:
            None: Shared switch pixels match and the native icon preserves the
                exact two-times source artwork and density.
        """
        for selected, display in ((False, 'normal'), (True, 'normal'), (True, 'focus')):
            with self.subTest(selected=selected, display=display):
                artwork = render_toggle_switch(selected, display)
                self.assertIsNotNone(artwork)
                image = _switch_pixmap(selected, display, 1.0).toImage()
                self.assertEqual(artwork.size, (image.width(), image.height()))
                with artwork:
                    for y in range(artwork.height):
                        self.assertEqual(
                            [artwork.getpixel((x, y)) for x in range(artwork.width)],
                            [image.pixelColor(x, y).getRgb()[:3] for x in range(image.width())],
                        )
        density = ICON_DENSITIES[1]
        icon_size = ACTION_ICON_SIZE
        native_icon = qt_icon('folder', size=icon_size).pixmap(
            QSize(icon_size, icon_size), density,
        )
        source_icon = render_smooth_icon(
            'folder', (icon_size, icon_size), dpi_scale=density,
        )
        self.assertIsNotNone(source_icon)
        expected_pixels = icon_size * density
        self.assertEqual((expected_pixels, expected_pixels),
                         (native_icon.width(), native_icon.height()))
        self.assertEqual(density, native_icon.devicePixelRatio())
        with source_icon:
            source_image = QImage(
                source_icon.tobytes(), source_icon.width, source_icon.height,
                source_icon.width * 4, QImage.Format.Format_RGBA8888,
            ).copy().convertToFormat(QImage.Format.Format_RGBA8888_Premultiplied)
        native_image = native_icon.toImage().convertToFormat(
            QImage.Format.Format_RGBA8888_Premultiplied,
        )
        self.assertEqual(source_image.size(), native_image.size())
        self.assertEqual(source_image, native_image)

    def test_admin_media_confirmation_refresh_and_metadata_scope(self) -> None:
        """Use Qt's native confirmation with an exact synthetic Admin photo set.

        Returns:
            None: Cancel sends no write, an ambiguous deletion refreshes once,
                confirmed deletion removes the exact rows, GPS is scoped, and
                the inspector reuses only authorized results and rejects late reads.
                The inline card preserves the real action order and keyboard exit.
                Long names expand individually and keep the viewport controls usable.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            path = photos_account_tree_path(profile, issuer, 1)
            self.assertTrue(save_gallery_photo_order(path.with_name(path.stem + '.view.json'), 1, 'newest'))
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = True
            session.can_read_admin_media.return_value = False
            session.can_delete_admin_media.return_value = True
            long_photo_name = (
                'Synthetic_flight_capture_with_a_single_long_filename_for_the_'
                'information_pane_and_no_spaces_to_wrap_when_resizing_the_gallery_'
                'while_the_original_file_details_remain_available.jpg'
            )
            session.media_photo_info.return_value = {
                'title': long_photo_name, 'filename': long_photo_name, 'gps_lat': 49.12,
                'exif_camera_model': 'Synthetic camera body',
            }
            # This synthetic thumbnail retains more decoded detail than a grid tile.
            preview_body = BytesIO()
            with Image.new('RGB', (480, 270), '#28748e') as preview:
                preview.save(preview_body, format='PNG')
            session.media_photo.return_value = (preview_body.getvalue(), 'image/png')
            galleries = (LinkedGallery(1, None, 'Root'),)
            # Keep the direct photo IDs in a stable but deliberately nonnumeric order.
            rows = (
                PhotoRow(12, 'Retained', LinkedPhoto(12, 'Retained', visibility='public')),
                PhotoRow(8, long_photo_name, LinkedPhoto(
                    8, long_photo_name, visibility='private',
                )),
                PhotoRow(3, 'Other selected', LinkedPhoto(3, 'Other selected', visibility='private')),
            )
            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=rows) as catalogue,
                mock.patch('uploader.photos.qt.media.stream_thumbnails'),
            ):
                try:
                    window.show()
                    window.resize(1100, 760)
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, galleries, load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: photos.model.rows == rows)
                    photos.photoMenu(1, photos.quick.width() - 1, photos.quick.height() - 1)
                    context = photos._photo_context
                    self.assertIsNotNone(context)
                    self.assertTrue(context.isVisibleTo(window))
                    self.assertTrue(photos.rect().contains(context.geometry()))
                    captions = [button.text() for button in context.findChildren(QPushButton)]
                    self.assertEqual([
                        photos._text('select_photo'), photos._text('delete_photo'),
                        photos._text('photo_info'),
                    ], captions[:3])
                    QTest.keyClick(context, Qt.Key.Key_Escape)
                    self.assertIsNone(photos._photo_context)
                    session.delete_media_photos.assert_not_called()
                    splitter = photos._split
                    tree_width = photos.tree_width()
                    inspector = photos._inspector_panel
                    with mock.patch.object(inspector, '_reduce_motion', return_value=False):
                        photos._request_information(session, 1, 8)
                    sizes = splitter.sizes()
                    animation = inspector.transition
                    animation.pause()
                    animation.setCurrentTime(0)
                    self.assertGreater(inspector.card.x(), 0)
                    # 180 ms includes the brief settling motion within the 200 ms cap.
                    self.assertEqual(180, animation.duration())
                    animation.setCurrentTime(animation.duration() * 2 // 3)
                    self.assertLess(inspector.card.x(), 0)
                    animation.setCurrentTime(animation.duration())
                    animation.stop()
                    self.assertEqual(0, inspector.card.x())
                    self.assertEqual(sizes, splitter.sizes())
                    self.wait_for(lambda: 'Synthetic' in photos._inspector.toPlainText())
                    self.wait_for(lambda: not photos._inspector_preview.image.isNull())
                    self.assertEqual((480, 270), (
                        photos._inspector_preview.image.width(), photos._inspector_preview.image.height(),
                    ))
                    self.assertEqual((1, 8, True), session.media_photo.call_args.args[:3])
                    text = photos._inspector.toPlainText()
                    self.assertTrue(photos._inspector_panel.isVisible())
                    self.assertGreater(photos.inspector_width(), 0)
                    self.assertIsInstance(splitter, QSplitter)
                    self.assertTrue(photos._gallery_tree.isVisibleTo(window))
                    self.assertTrue(photos.quick.isVisibleTo(window))
                    self.assertEqual(tree_width, photos.tree_width())
                    heading = photos._inspector_heading
                    self.assertEqual(long_photo_name, heading.accessibleName())
                    self.assertIn(long_photo_name, heading.toolTip())
                    self.assertNotIn(long_photo_name, text)
                    metadata = photos._inspector
                    document = metadata.document()
                    document.documentLayout().documentSize()
                    title_toggle = document.find('▸')
                    filename_toggle = document.find('▸', title_toggle)
                    self.assertFalse(title_toggle.isNull())
                    self.assertFalse(filename_toggle.isNull())
                    self.assertEqual(1, title_toggle.block().layout().lineCount())
                    self.assertEqual(1, filename_toggle.block().layout().lineCount())
                    filename_toggle.setPosition(filename_toggle.selectionStart())
                    metadata.setTextCursor(filename_toggle)
                    # A point just inside the glyph activates the native text link.
                    point = metadata.cursorRect(filename_toggle).center() + QPoint(3, 0)
                    self.assertEqual('#photos_workspace_field_filename', metadata.anchorAt(point))
                    QTest.mouseClick(metadata.viewport(), Qt.MouseButton.LeftButton, pos=point)
                    self.wait_for(lambda: long_photo_name in metadata.toPlainText())
                    self.assertEqual(1, metadata.toPlainText().count(long_photo_name))
                    filename_value = document.find(long_photo_name)
                    self.assertEqual(long_photo_name, filename_value.selectedText())
                    camera_value = document.find('Synthetic camera body')
                    table = filename_value.currentTable()
                    self.assertIsNotNone(table)
                    self.assertEqual(2, table.columns())
                    self.assertEqual(table, camera_value.currentTable())
                    self.assertEqual(1, table.cellAt(filename_value).column())
                    self.assertEqual(1, table.cellAt(camera_value).column())
                    self.assertGreater(filename_value.block().layout().lineCount(), 1)
                    collapse = document.find('▾')
                    collapse.setPosition(collapse.selectionStart())
                    metadata.setTextCursor(collapse)
                    point = metadata.cursorRect(collapse).center() + QPoint(3, 0)
                    QTest.mouseClick(metadata.viewport(), Qt.MouseButton.LeftButton, pos=point)
                    self.wait_for(lambda: long_photo_name not in metadata.toPlainText())
                    self.assertIn('…', heading.text())
                    self.assertLessEqual(
                        heading.fontMetrics().horizontalAdvance(heading.text()),
                        heading.contentsRect().width(),
                    )
                    self.assertGreaterEqual(
                        splitter.sizes()[1], UI_LAYOUT_VIEWER_MINIMUM_WIDTH,
                    )
                    self.assertLessEqual(
                        photos.inspector_width(), UI_LAYOUT_INFO_WIDTH_BOUNDS[1],
                    )
                    close_info = next(
                        button for button in inspector.findChildren(QPushButton)
                        if button.accessibleName() == photos._text('close_photo_info')
                    )
                    handle_index = splitter.indexOf(inspector)
                    original = photos.inspector_width()
                    splitter.moveSplitter(0, handle_index)
                    self.application.processEvents()
                    widened = photos.inspector_width()
                    self.assertGreater(widened, original)
                    self.assertEqual(tree_width, photos.tree_width())
                    self.assertGreaterEqual(
                        splitter.sizes()[1], UI_LAYOUT_VIEWER_MINIMUM_WIDTH,
                    )
                    self.assertLessEqual(
                        widened, UI_LAYOUT_INFO_WIDTH_BOUNDS[1],
                    )
                    self.assertTrue(splitter.contentsRect().contains(inspector.geometry()))
                    self.assertTrue(inspector.rect().contains(close_info.geometry()))
                    desktop_size = window.size()
                    window.resize(*QT_WINDOW_MINIMUM)
                    self.wait_for(lambda: photos.inspector_width() < widened)
                    self.assertEqual(0, photos._inspector.horizontalScrollBar().maximum())
                    self.assertGreaterEqual(
                        splitter.sizes()[1], UI_LAYOUT_VIEWER_MINIMUM_WIDTH,
                    )
                    window._save_layout()
                    self.assertEqual(widened, window._layout.photos_info_width)
                    window.resize(desktop_size)
                    self.wait_for(lambda: photos.inspector_width() == widened)
                    splitter.moveSplitter(splitter.width(), handle_index)
                    self.application.processEvents()
                    narrowed = photos.inspector_width()
                    self.assertLess(narrowed, widened)
                    self.assertEqual(narrowed, photos.preferred_inspector_width)
                    self.assertEqual(tree_width, photos.tree_width())
                    self.assertIn('Synthetic', text)
                    self.assertNotIn('49.12', text)
                    session.can_read_admin_media.return_value = True
                    photos._request_information(session, 1, 8)
                    self.wait_for(lambda: '49.12' in photos._inspector.toPlainText())
                    text = photos._inspector.toPlainText()
                    self.assertIn('49.12', text)
                    photos._close_inspector()
                    self.assertFalse(photos._inspector_panel.isVisible())
                    self.assertTrue(photos._inspector_preview.image.isNull())
                    reads = session.media_photo_info.call_count
                    with mock.patch.object(inspector, '_reduce_motion', return_value=True):
                        photos._request_information(session, 1, 8)
                    self.assertEqual(0, inspector.card.x())
                    self.assertEqual(narrowed, photos.inspector_width())
                    self.assertEqual(tree_width, photos.tree_width())
                    self.assertIn('49.12', photos._inspector.toPlainText())
                    self.assertNotIn(long_photo_name, photos._inspector.toPlainText())
                    self.assertEqual(reads, session.media_photo_info.call_count)
                    session.can_read_admin_media.return_value = False
                    photos._request_information(session, 1, 8)
                    self.assertNotIn('49.12', photos._inspector.toPlainText())
                    self.assertEqual(reads, session.media_photo_info.call_count)

                    entered, release, saw_cancel = Event(), Event(), Event()

                    def held_information(
                        gallery_id: int, photo_id: int, *, cancelled: Event | None = None,
                    ) -> LinkedMediaDetails:
                        """Return one late synthetic reply after the visible pane closes.

                        Args:
                            gallery_id (int): Authorized fixture gallery identifier.
                            photo_id (int): Exact requested direct photo identifier.
                            cancelled (Event | None): Current inspector generation fence.
                        Returns:
                            LinkedMediaDetails: Exact fixture IDs and late camera field.
                        """
                        entered.set()
                        if not release.wait(SCENE_WAIT_MS / 1000):
                            raise TimeoutError('The dismissed metadata fixture was not released.')
                        if cancelled is not None and cancelled.is_set():
                            saw_cancel.set()
                        return {'gallery_id': gallery_id, 'image_id': photo_id, 'exif_camera_model': 'Late'}

                    session.media_photo_info.side_effect = held_information
                    try:
                        photos.choosePhoto(2, False, False)
                        self.wait_for(entered.is_set)
                        close_info = next(button for button in photos._inspector_panel.findChildren(QPushButton)
                                          if button.accessibleName() == photos._text('close_photo_info'))
                        self.assertTrue(close_info.isVisibleTo(window))
                        close_info.click()
                        self.assertEqual({3}, photos.model.selected)
                    finally:
                        release.set()
                    self.wait_for(lambda: saw_cancel.is_set() and not photos._information.busy())
                    self.assertFalse(photos._inspector_panel.isVisible())
                    self.assertNotIn((1, 3, False), photos._photo_info_cache)
                    session.media_photo_info.side_effect = None
                    photo_ids = (8, 3)

                    def confirmation_button(action: str) -> QPushButton:
                        """Find an explicit action inside the real anchored confirmation.

                        Args:
                            action (str): Localized Photos action key.
                        Returns:
                            QPushButton: Visible action for the selected direct photo set.
                        """
                        photos.model.select(set(photo_ids))
                        photos.photoMenu(1, photos.quick.width() - 1, photos.quick.height() - 1)
                        menu = photos._photo_context
                        assert menu is not None
                        trigger = next(button for button in menu.findChildren(QPushButton)
                                       if button.text() == photos._text('delete_selected').format(count=len(photo_ids)))
                        anchor = photos._photo_context_anchor
                        trigger.click()
                        prompt = photos._photo_context
                        assert prompt is not None
                        self.assertIsNot(menu, prompt)
                        self.assertEqual(anchor, photos._photo_context_anchor)
                        self.assertTrue(prompt.isVisibleTo(window))
                        self.assertTrue(photos.rect().contains(prompt.geometry()))
                        return next(button for button in prompt.findChildren(QPushButton)
                                    if button.text() == photos._text(action))

                    cancel = confirmation_button('cancel')
                    QTest.keyClick(cancel, Qt.Key.Key_Escape)
                    self.assertIsNone(photos._photo_context)
                    session.delete_media_photos.assert_not_called()
                    confirmation_button('cancel').click()
                    self.assertIsNone(photos._photo_context)
                    remove = confirmation_button('delete_permanently')
                    self.assertTrue(remove.property('destructive'))
                    session.can_delete_admin_media.return_value = False
                    remove.click()
                    session.delete_media_photos.assert_not_called()
                    session.can_delete_admin_media.return_value = True
                    session.delete_media_photos.side_effect = LinkingError('Ambiguous synthetic reply.')
                    confirmation_button('delete_permanently').click()
                    self.wait_for(lambda: (
                        photos.model.rows == rows and photos.status.text() == photos._text('delete_uncertain')
                    ))
                    self.assertEqual(2, catalogue.call_count)
                    session.delete_media_photos.assert_called_once_with(1, photo_ids, mock.ANY)
                    session.delete_media_photos.side_effect = None
                    session.delete_media_photos.return_value = photo_ids
                    catalogue.return_value = rows[:1]
                    confirmation_button('delete_permanently').click()
                    self.wait_for(lambda: photos.model.rows == rows[:1])
                    self.assertEqual([mock.call(1, photo_ids, mock.ANY)] * 2, session.delete_media_photos.call_args_list)
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_photos_watcher_transfers_only_its_confirmed_temporary_authority(self) -> None:
        """Save a required folder before verifying Photos Watcher authority.

        Returns:
            None: Stops the previous Watcher, resumes the latest gallery after
                async settings readback and closes a refused temporary key.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            store = MAIN.ConfigStore(profile / 'config.json')
            config = store.load()
            chosen_path = str(profile / 'chosen-watch-folder')
            saved_path = str(profile / 'verified-watch-folder')
            Path(saved_path).mkdir()
            writer_threads: list[int] = []

            def save(draft: RuntimeValues) -> RuntimeValues:
                """Return the settings owner's verified folder readback.

                Args:
                    draft (RuntimeValues): Explicit selected Watcher folder.
                Returns:
                    RuntimeValues: Full settings with the normalized saved path.
                """
                writer_threads.append(threading.get_ident())
                config.watched_folder = saved_path
                store.save(config)
                return config.to_dict()

            publish = mock.Mock(side_effect=save)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_upload.return_value = True
            session.matches_issuer.return_value = True
            session.open_watch_key.return_value = 'refused synthetic key'
            target = LinkedUploadTarget(session, issuer, 1, 2, 'Replacement')
            mode = mock.MagicMock(spec=MAIN.GuiModeOwner)
            with mock.patch.object(watcher_state, 'CONFIG_DIR', profile):
                owner = MAIN.DesktopCapture(store, lambda: config, mode, lambda: target)
            old_source = profile / 'old-watch-folder'
            old_source.mkdir()
            old_journal = WatchQueueStore(
                profile / 'prior-capture' / 'watch-drain.json',
                'a' * 32 + 'b' * 32, old_source, False,
            )
            old_journal.initialize([])
            old_cutoff = time.time()
            old_stopped = Event()
            old_publication = Event()
            old_worker = mock.Mock()
            old_worker._queue = old_journal
            old_worker.drain_manifest = old_journal.path
            old_worker._retained_stop_publishing = Event()
            old_worker._retained_stop_publication_done = old_publication
            old_worker._retained_stop_cutoff = old_cutoff
            old_worker._retained_stop_durable = False
            old_worker._retained_stop_publication_error = ''
            old_worker.is_alive.side_effect = lambda: not old_stopped.is_set()

            def stop_old_capture() -> bool:
                """Publish the old queue's real cutoff before handing over the target.

                Returns:
                    bool: True after the simulated writer exits with retained work.
                """
                old_journal.stop_and_retain(old_cutoff)
                old_worker._retained_stop_durable = True
                old_publication.set()
                old_stopped.set()
                return True

            old_worker.start_retained_stop_publication.side_effect = stop_old_capture
            owner.worker = old_worker
            start = mock.Mock(wraps=owner.start_contextual)
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), mock.Mock(), mock.Mock())
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', 500, False, connections=connections,
                runtime_settings=RuntimeSettings(config.to_dict, publish),
            )
            photos = window.photos
            photos.start_contextual = start
            preload = mock.Mock()
            with (
                mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                mock.patch('uploader.photos.qt.actions.verify_linked_upload_target', return_value=target) as verify,
                mock.patch.object(QMessageBox, 'question') as question,
                mock.patch.object(
                    owner, '_start_capture', side_effect=ValueError('Synthetic capture refusal.'),
                ) as start_capture,
                mock.patch.object(
                    QFileDialog, 'getExistingDirectory',
                ) as picker,
            ):
                def select_folder(parent: QtWindow, title: str, directory: str) -> str:
                    """Offer the local folder before requesting any server authority.

                    Args:
                        parent (QtWindow): Window opening the native picker.
                        title (str): Localized folder picker title.
                        directory (str): Initially selected folder, empty after reset.
                    Returns:
                        str: Path selected by the operator in this fixture.
                    """
                    self.assertIs(window, parent)
                    self.assertEqual(gettext('Choose folder…'), title)
                    self.assertEqual('', directory)
                    self.assertTrue(old_stopped.is_set())
                    verify.assert_not_called()
                    session.open_watch_key.assert_not_called()
                    photos._start_contextual_watcher(session, target.gallery_id)
                    return chosen_path

                picker.side_effect = select_folder
                try:
                    window.show()
                    path = photos_account_tree_path(profile, issuer, 1)
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (
                            LinkedGallery(1, None, 'Root'),
                            LinkedGallery(target.gallery_id, None, target.title),
                        ),
                        load_photos_tree_preferences(path),
                    ))
                    photos._preload_worker = preload
                    photos._preload_session = session
                    photos._start_contextual_watcher(session, 1)
                    preload.stop.assert_called_once_with()
                    photos._preload_worker = None
                    self.wait_for(lambda: start_capture.called and not photos.busy())
                    picker.assert_called_once_with(window, gettext('Choose folder…'), '')
                    self.assertTrue(writer_threads)
                    self.assertNotEqual(threading.get_ident(), writer_threads[0])
                    publish.assert_called_once_with({'watched_folder': chosen_path})
                    self.assertEqual(saved_path, window.settings.cached_runtime_values()['watched_folder'])
                    self.assertEqual(2, start.call_count)
                    verify.assert_called_once_with(
                        session, issuer, 1, session.approved_scope(), target.gallery_id, mock.ANY,
                    )
                    session.open_watch_key.assert_called_once_with(target.gallery_id, cancelled=mock.ANY)
                    old_worker.start_retained_stop_publication.assert_called_once_with()
                    retained = WatchQueueStore.read_journal(old_journal.path)
                    self.assertIs(retained['retained_stop'], True)
                    self.assertEqual(old_cutoff, retained['cutoff'])
                    question.assert_not_called()
                    select.assert_called_once_with(target)
                    self.assertIsNone(select.call_args.args[0].watch_key)
                    session.close_watch_key.assert_called_once_with(target.gallery_id, 'refused synthetic key')
                    self.assertEqual(
                        gettext('Watcher could not start preparation.'),
                        photos.status.text(),
                    )
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_startup_profile_rechecks_held_work_without_blocking_qt(self) -> None:
        """Run the pre-frame startup recheck on an actual Qt event loop.

        Returns:
            None: One held read and one verified retry use the worker thread.
                A held read stays with the same owner after the startup window yields.
        """
        admitted = RecoveredQtStartupWork(
            GuiProfileWork(False, recoverable_capture=True, retry_target_verified=True),
            mock.Mock(), mock.Mock(), mock.Mock(),
        )
        gui_thread = threading.current_thread()
        for recover_before_deadline in (True, False):
            with self.subTest(recover_before_deadline=recover_before_deadline):
                entered, released, retired = Event(), Event(), Event()
                threads: list[threading.Thread] = []
                heartbeats: list[bool] = []

                def release_on_event_loop() -> None:
                    """Observe a real event turn while the first read is held.

                    Returns:
                        None: Releases the held read only in the recovery case.
                    """
                    if entered.is_set():
                        heartbeats.append(True)
                        if recover_before_deadline:
                            released.set()

                def recheck() -> RecoveredQtStartupWork | None:
                    """Mimic the unavailable then verified profile read boundary.

                    Returns:
                        RecoveredQtStartupWork | None: Exact restored commands on
                            retry, or an unavailable first attempt before recovery.
                    """
                    threads.append(threading.current_thread())
                    if len(threads) == 1:
                        entered.set()
                        released.wait()
                        retired.set()
                        if recover_before_deadline:
                            return None
                    return admitted

                timer = QTimer()
                timer.setInterval(OBSERVATION_MS)
                timer.timeout.connect(release_on_event_loop)
                timer.start()
                recovery = QtProfileRecovery(recheck)
                try:
                    actual = _recover_startup_work(recovery)
                    self.assertTrue(heartbeats)
                    if recover_before_deadline:
                        self.assertIs(admitted, actual)
                        self.assertEqual(2, len(threads))
                    else:
                        self.assertIsNone(actual)
                        self.assertEqual(1, len(threads))
                        self.assertFalse(retired.is_set())
                        self.assertTrue(recovery.pending())
                    self.assertNotIn(gui_thread, threads)
                finally:
                    recovery.close()
                    timer.stop()
                    timer.timeout.disconnect(release_on_event_loop)
                    released.set()
                    if entered.is_set():
                        self.assertTrue(retired.wait(ACTIVITY_CLOSE_WAIT_SECONDS))
                    for worker in threads:
                        worker.join(ACTIVITY_CLOSE_WAIT_SECONDS)
                        self.assertFalse(worker.is_alive())

    def test_late_profile_recovery_discards_work_on_close_or_replacement(self) -> None:
        """Keep stale or cancelled results from attaching to an actual Qt shell.

        Returns:
            None: One held read can return after Exit or a changed authority.
                Neither case publishes upload commands or requests a restart.
        """
        for close_window in (True, False):
            with self.subTest(close_window=close_window), tempfile.TemporaryDirectory() as temporary:
                window = QtWindow(Path(temporary), '1.7.1', '', 500, False, capture_queue_unavailable=True)
                entered, released = Event(), Event()
                workers: list[threading.Thread] = []
                current = True
                # Structural fixture identity for the original saved Finish.
                finish = StartupFinishCandidate('a' * 64, 'original-session', time.time())
                bundle = RecoveredQtStartupWork(
                    GuiProfileWork(False, recoverable_capture=True, retry_finish=finish),
                    mock.Mock(), mock.Mock(), mock.Mock(),
                    is_current=lambda: current, settings_values={},
                )

                def verify() -> RecoveredQtStartupWork | Literal[False]:
                    """Release the exact first read after the native decision.

                    Returns:
                        RecoveredQtStartupWork | Literal[False]: First result,
                            or a terminal refusal when the saved target changed.
                    """
                    workers.append(threading.current_thread())
                    if len(workers) > 1:
                        return False
                    entered.set()
                    released.wait()
                    return bundle

                with mock.patch(
                    'uploader.qt_application.FINISH_INSPECTION_RETRY_SECONDS',
                    OBSERVATION_MS / 1000,
                ):
                    recovery = QtProfileRecovery(verify)
                timer = QTimer()
                timer.setInterval(OBSERVATION_MS)
                timer.timeout.connect(window.observe_profile_recovery)
                try:
                    window.continue_profile_recovery(recovery)
                    window.show()
                    timer.start()
                    self.wait_for(entered.is_set)
                    self.assertIsNone(window.capture)
                    if close_window:
                        window.exit_window()
                        self.wait_for(lambda: window._shutdown_done)
                        self.assertFalse(recovery.pending())
                    else:
                        current = False
                    released.set()
                    self.wait_for(lambda: not recovery.pending())
                    self.assertEqual(1 if close_window else 2, len(workers))
                    self.assertIsNone(window.capture)
                    self.assertIsNone(window.import_flow)
                    self.assertFalse(window.restart_requested)
                finally:
                    timer.stop()
                    timer.timeout.disconnect(window.observe_profile_recovery)
                    released.set()
                    if not window._shutdown_done:
                        window.exit_window()
                    for worker in workers:
                        worker.join(ACTIVITY_CLOSE_WAIT_SECONDS)
                        self.assertFalse(worker.is_alive())
                    self.exit_window_and_drain_profile(window)

    def test_startup_finish_retries_once_on_the_qt_command_lane(self) -> None:
        """Use the real Qt timer and command lane for one recoverable read.

        Returns:
            None: One temporary failure leads to a second off-GUI submission
                and terminal admission without an operator confirmation.
        """
        with tempfile.TemporaryDirectory() as temporary:
            commands = mock.Mock()
            commands.events = Queue()
            commands.snapshot.return_value = CaptureStatus()
            commands.report_target.return_value = None
            commands.watcher_health.return_value = None
            commands.lifecycle_snapshot.return_value = None
            binding = 'a' * 64
            commands.resume_pending_finish.side_effect = (
                StartupFinishAttempt(binding, False, retry_io=True),
                StartupFinishAttempt(binding, True),
            )
            capture = QtCapture(
                commands, Path(temporary), lambda: False, lambda message: message,
                lambda: None, pending=True,
            )
            try:
                with mock.patch(
                    'uploader.qt_capture.FINISH_INSPECTION_RETRY_SECONDS', 0.0,
                ), mock.patch.object(QMessageBox, 'question') as confirm:
                    capture.resume_pending_finish()
                    self.wait_for(lambda: (
                        commands.resume_pending_finish.call_count == 2
                        and not capture.busy()
                    ))
                    self.assertIsNone(capture._startup_retry_at)
                    self.assertEqual(
                        [None, binding],
                        [call.args[1] for call in commands.resume_pending_finish.call_args_list],
                    )
                    capture._poll()
                    self.assertEqual(2, commands.resume_pending_finish.call_count)
                    confirm.assert_not_called()
            finally:
                capture.close_view()
                capture.deleteLater()

            pinned_commands = mock.Mock()
            pinned_commands.events = Queue()
            pinned_commands.snapshot.return_value = CaptureStatus()
            pinned_commands.report_target.return_value = None
            pinned_commands.watcher_health.return_value = None
            pinned_commands.lifecycle_snapshot.return_value = None
            candidate = StartupFinishCandidate(
                binding, 'pinned-finish-session', time.time(),
            )
            pinned_commands.resume_pending_finish.side_effect = (
                StartupFinishAttempt(binding, False, retry_io=True),
                StartupFinishAttempt(binding, True),
            )
            pinned_capture = QtCapture(
                pinned_commands, Path(temporary), lambda: False,
                lambda message: message, lambda: None, pending=True,
            )
            try:
                with mock.patch(
                    'uploader.qt_capture.FINISH_INSPECTION_RETRY_SECONDS', 0.0,
                ):
                    pinned_capture.resume_pending_finish(candidate)
                    self.wait_for(lambda: (
                        pinned_commands.resume_pending_finish.call_count == 2
                        and not pinned_capture.busy()
                    ))
                    attempts = pinned_commands.resume_pending_finish.call_args_list
                    self.assertEqual(
                        [candidate, candidate],
                        [call.args[0].expected_candidate for call in attempts],
                    )
                    self.assertEqual(
                        [binding, binding],
                        [call.args[1] for call in attempts],
                    )
            finally:
                pinned_capture.close_view()
                pinned_capture.deleteLater()

    def test_gallery_music_popup_allows_hide_after_native_disposal(self) -> None:
        """Hide a normal menu and tolerate its earlier native destruction.

        Returns:
            None: Popup hide and late toggle leave the Qt wrapper safe during
                Photos workspace teardown.
        """
        playback = GalleryPlayback('en')
        self.addCleanup(playback.deleteLater)
        popup = playback._panel
        popup.popup(QPoint())
        self.wait_for(popup.isVisible)
        playback.close_panel()
        self.assertFalse(popup.isVisible())

        popup.deleteLater()
        self.application.sendPostedEvents(popup, QEvent.Type.DeferredDelete.value)
        self.assertFalse(isValid(popup))
        playback.close_panel()
        playback._toggle_panel()

    def test_gallery_music_and_slideshow_use_the_current_presentation_grant(self) -> None:
        """Exercise Qt presentation with a real playlist and isolated prepared media.

        Returns:
            None: Loads the authorized interval, transfers one verified track,
                preserves native pause and removes the file when scope is lost.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.can_read_presentation.return_value = True
            body = b'verified synthetic track'
            track = LinkedTrack('a' * 32, 'Fixture track', 'audio/wav', len(body), sha256(body).hexdigest())
            session.media_presentation.return_value = LinkedPresentation(True, True, 3, 'fast', True, (track,))
            session.media_track.return_value = body
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False)
            playback = window.photos.playback
            playback._platform_playback = True
            prepared: list[Path] = []

            def adopt_file(path: Path) -> None:
                """Replace the audio device while keeping production file cleanup.

                Args:
                    path (Path): Verified temporary file prepared by the real worker.
                Returns:
                    None: The same native owner removes the adopted path.
                """
                playback._player._path = path
                prepared.append(path)

            with (
                mock.patch.object(playback._player, 'start', side_effect=adopt_file),
                mock.patch.object(playback._player, 'running', return_value=True),
                mock.patch.object(playback._player, 'pause') as pause,
            ):
                try:
                    playback.bind(session, 1)
                    self.wait_for(lambda: playback.choice.count() == 1)
                    self.assertEqual('photosMusicButton', playback.music_button.objectName())
                    self.assertTrue(all(button.isEnabled() for button in playback._lightbox_buttons))
                    session.media_track.assert_not_called()
                    self.assertEqual(3000, window.photos._slideshow.interval())
                    self.assertTrue(playback.start_slideshow_music())
                    self.wait_for(lambda: bool(prepared))
                    self.assertEqual(body, prepared[0].read_bytes())
                    session.media_track.assert_called_once_with(1, track, mock.ANY)
                    playback.play.click()
                    pause.assert_called_once_with(True)
                    session.can_read_presentation.return_value = False
                    playback.check_authority()
                    self.assertFalse(prepared[0].exists())
                    self.assertTrue(all(not button.isEnabled() for button in playback._lightbox_buttons))
                    self.assertFalse(playback.start_slideshow_music())
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_gallery_presentation_failures_keep_safe_response_diagnostics(self) -> None:
        """Classify one settings read without retrying or leaking its exception.

        Returns:
            None: Access denial, unsupported response, transport and cancellation
                remain distinguishable; manual interval and single-read behavior
                survive every outcome without entering Watcher.
        """
        cases = (
            (
                LinkingResponseError(
                    'media', 'app_linking_media', 403, 'json', 'http_status',
                ),
                'access_denied', 'audio_consent', ('http=403', 'reason=http_status'),
            ),
            (
                LinkingResponseError(
                    'media', 'app_linking_media', 200, 'json', 'invalid_shape',
                ),
                'unsupported_response', 'audio_error', ('http=200', 'reason=invalid_shape'),
            ),
            (
                LinkingResponseError(
                    'media', 'app_linking_media', None, 'other', 'timeout',
                ),
                'transport', 'audio_error', ('http=none', 'reason=timeout'),
            ),
            (ReadCancelled(), 'cancelled', '', ()),
        )
        secret = 'https://private.example.test/path?token=never-log response body'
        for error, category, expected_label, diagnostic_facts in cases:
            with self.subTest(category=category):
                playback = GalleryPlayback('en')
                self.addCleanup(playback.deleteLater)
                session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                session.can_read_presentation.return_value = True
                if isinstance(error, LinkingResponseError):
                    error.args = (secret,)
                session.media_presentation.side_effect = error
                intervals: list[int] = []
                log_level = 'WARNING' if category != 'cancelled' else 'INFO'
                with self.assertLogs('uploader.qt_gallery_playback', level=log_level) as captured:
                    playback.bind(session, 7)
                    playback.interval_changed.connect(intervals.append)
                    self.wait_for(lambda: not playback._settings_lane.busy())
                output = '\n'.join(captured.output)
                self.assertIn(f'category={category}', output)
                for fact in diagnostic_facts:
                    self.assertIn(fact, output)
                self.assertNotIn(secret, output)
                session.media_presentation.assert_called_once_with(7, mock.ANY)
                session.media_track.assert_not_called()
                if category == 'cancelled':
                    self.assertEqual([], intervals)
                else:
                    self.assertEqual(MEDIA_SLIDESHOW_DEFAULT_SECONDS, intervals[-1])
                if expected_label:
                    self.assertEqual(playback._text(expected_label), playback._feedback.text())
                else:
                    self.assertNotEqual(playback._text('audio_error'), playback._feedback.text())

    def test_photos_authorization_uses_shared_recent_address_history(self) -> None:
        """Use the bounded profile history without changing active grants.

        Returns:
            None: Recent selection, live-site parity, retry captions, local
                removal, busy refusal and the active-site guard stay visible.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            history_path = profile / 'recent-gallery-links.json'
            newest = 'https://gallery.example/A'
            older = 'https://gallery.example/B'
            save_recent_gallery_addresses(history_path, (newest, older))
            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            try:
                window.show()
                self.wait_for(lambda: photos._connect_card.isVisible())
                photos.link_button.click()
                dialog = photos._authorization_dialog
                self.assertIsNotNone(dialog)
                self.wait_for(lambda: dialog.isVisible())
                recent = dialog.findChild(QTreeWidget, 'photosAuthorizationRecent')
                address = dialog.findChild(QLineEdit, 'photosAuthorizationAddress')
                forget = dialog.findChild(QPushButton, 'photosAuthorizationForget')
                cancel = dialog.findChild(QPushButton, 'photosAuthorizationCancel')
                self.assertIsNotNone(recent)
                self.assertIsNotNone(address)
                self.assertIsNotNone(forget)
                self.assertIsNotNone(cancel)
                self.assertEqual(1, recent.topLevelItemCount())
                group = recent.topLevelItem(0)
                self.assertTrue(group.isExpanded())
                self.assertEqual((newest, older), tuple(
                    group.child(index).data(0, Qt.ItemDataRole.UserRole)
                    for index in range(group.childCount())
                ))
                self.assertEqual(newest, address.text())
                self.assertFalse(recent.selectedItems())
                recent.setFocus()
                QTest.keyClick(recent, Qt.Key.Key_Down)
                self.assertEqual(older, address.text())
                self.assertTrue(forget.isVisible())
                forget.click()
                self.assertEqual((newest,), load_recent_gallery_addresses(history_path))
                self.assertEqual('', address.text())
                self.assertFalse(forget.isVisible())
                cancel.click()

                session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                session.available.return_value = True
                session.can_upload.return_value = False
                accepted = 'https://gallery.example/C'
                tree_path = photos_account_tree_path(profile, accepted, 7)
                photos._receive_catalogue(LinkedPhotos(
                    session, accepted, 7, (), load_photos_tree_preferences(tree_path),
                ))
                self.assertEqual((accepted, newest), load_recent_gallery_addresses(history_path))
                photos._open_authorization_dialog(False, None, None, False)
                browse_dialog = photos._authorization_dialog
                self.assertIsNotNone(browse_dialog)
                assert browse_dialog is not None
                recent = browse_dialog.findChild(QTreeWidget, 'photosAuthorizationRecent')
                browse_address = browse_dialog.findChild(
                    QLineEdit, 'photosAuthorizationAddress',
                )
                browse_submit = browse_dialog.findChild(
                    QPushButton, 'photosAuthorizationSubmit',
                )
                assert recent is not None and browse_address is not None
                assert browse_submit is not None
                live_item = recent.topLevelItem(0).child(0)
                self.assertIsNotNone(live_item)
                browse_address.setText(newest)
                self.assertEqual(
                    tr('en', 'linking_connect_website'), browse_submit.text(),
                )
                recent.setCurrentItem(None)
                recent.setCurrentItem(live_item)
                self.assertEqual(accepted, browse_address.text())
                self.assertEqual(
                    tr('en', 'linking_open_saved_link'), browse_submit.text(),
                )
                with mock.patch.object(photos._load, 'submit') as read:
                    browse_submit.click()
                read.assert_not_called()
                self.assertIsNone(photos._authorization_dialog)

                photos._open_authorization_dialog(False, None, None, False)
                retry_dialog = photos._authorization_dialog
                assert retry_dialog is not None
                retry_address = retry_dialog.findChild(
                    QLineEdit, 'photosAuthorizationAddress',
                )
                retry_submit = retry_dialog.findChild(
                    QPushButton, 'photosAuthorizationSubmit',
                )
                retry_cancel = retry_dialog.findChild(
                    QPushButton, 'photosAuthorizationCancel',
                )
                assert retry_address is not None and retry_submit is not None
                assert retry_cancel is not None
                retry_address.setText('https://retry.gallery.example')
                with mock.patch.object(photos._load, 'submit') as queue_request:
                    retry_submit.click()
                    queue_request.assert_called_once()
                self.assertTrue(photos._authorization_active)
                self.assertEqual(
                    tr('en', 'linking_connect_again'), retry_submit.text(),
                )
                failed_attempt = photos._attempt
                photos._catalogue_finished('SyntheticLinkError')
                if failed_attempt is not None:
                    failed_attempt.close()
                self.assertFalse(photos._authorization_active)
                self.assertEqual(
                    tr('en', 'linking_connect_again'), retry_submit.text(),
                )
                retry_address.setText(accepted)
                self.assertEqual(
                    tr('en', 'linking_open_saved_link'), retry_submit.text(),
                )
                retry_cancel.click()
                self.assertFalse(photos._authorization_active)

                photos._open_authorization_dialog(False, None, None, False)
                busy_dialog = photos._authorization_dialog
                assert busy_dialog is not None
                busy_address = busy_dialog.findChild(
                    QLineEdit, 'photosAuthorizationAddress',
                )
                busy_submit = busy_dialog.findChild(
                    QPushButton, 'photosAuthorizationSubmit',
                )
                busy_status = busy_dialog.findChild(
                    QLabel, 'photosAuthorizationStatus',
                )
                assert busy_address is not None and busy_submit is not None
                assert busy_status is not None
                busy_address.setText('https://busy.gallery.example')
                with mock.patch.object(photos, '_maintenance_busy', True):
                    busy_submit.click()
                self.assertEqual(
                    'Wait for the current operation to finish.', busy_status.text(),
                    'The modal must explain why a busy connection cannot switch.',
                )
                self.assertFalse(photos._authorization_active)
                assert photos._authorization_dialog is not None
                photos._authorization_dialog.reject()

                photos.approve_admin()
                active_dialog = photos._authorization_dialog
                self.assertIsNotNone(active_dialog)
                self.wait_for(lambda: active_dialog.isVisible())
                active_recent = active_dialog.findChild(
                    QTreeWidget, 'photosAuthorizationRecent',
                )
                active_address = active_dialog.findChild(
                    QLineEdit, 'photosAuthorizationAddress',
                )
                active_forget = active_dialog.findChild(
                    QPushButton, 'photosAuthorizationForget',
                )
                self.assertEqual(accepted, active_address.text())
                self.assertTrue(active_address.isReadOnly())
                self.assertEqual(1, active_recent.topLevelItemCount())
                self.assertFalse(active_recent.isEnabled())
                group = active_recent.topLevelItem(0)
                self.assertEqual((newest,), tuple(
                    group.child(index).data(0, Qt.ItemDataRole.UserRole)
                    for index in range(group.childCount())
                ))
                self.assertFalse(active_forget.isVisible())
                self.assertIs(session, photos._session)
                self.assertEqual((accepted, 7), photos._identity)
                active_dialog.findChild(
                    QPushButton, 'photosAuthorizationCancel',
                ).click()
                self.assertIs(session, photos._session)
                session.close.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_photos_switches_parked_live_site_without_changing_upload_target(self) -> None:
        """Mount verified live sites one at a time without changing upload mode.

        Returns:
            None: New grants park the prior session and reopen it through the
                cancellable tree lane without consent or target selection.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            first_session = mock.create_autospec(
                LinkingSession, instance=True, spec_set=True,
            )
            second_session = mock.create_autospec(
                LinkingSession, instance=True, spec_set=True,
            )
            first_session.available.return_value = True
            second_session.available.return_value = True
            first_session.can_list_galleries.return_value = True
            first_issuer = 'https://gallery.example/first'
            second_issuer = 'https://gallery.example/second'
            writer = LinkedUploadTarget(first_session, first_issuer, 17, 29, 'Uploads')
            saved = mock.Mock(spec=ModeRecord)
            saved.mode = 'linked'
            saved.issuer = first_issuer
            saved.account_id = writer.user_id
            saved.gallery_id = writer.gallery_id
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: saved, lambda: writer)
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                self.wait_for(lambda: photos._connect_card.isVisible())
                first_path = photos_account_tree_path(profile, first_issuer, 17)
                second_path = photos_account_tree_path(profile, second_issuer, 29)
                with mock.patch.object(window.settings, 'refresh_storage'):
                    photos._receive_catalogue(LinkedPhotos(
                        first_session, first_issuer, 17, (),
                        load_photos_tree_preferences(first_path),
                    ))
                pending_attempt = mock.Mock()
                with (
                    mock.patch('uploader.photos.qt.link_management.LinkingAttempt', return_value=pending_attempt),
                    mock.patch.object(photos._load, 'submit') as submit,
                ):
                    photos._authorize(
                        False, address_override=second_issuer,
                    )
                    self.assertTrue(photos._authorization_active)
                    self.assertIs(first_session, photos._session)
                    self.assertEqual((first_issuer, 17), photos._identity)
                    first_session.close.assert_not_called()
                    submit.assert_called_once()
                    photos.cancel_authorization()
                pending_attempt.close.assert_called_once_with()
                photos._receive_catalogue(LinkedPhotos(
                    second_session, second_issuer, 29, (),
                    load_photos_tree_preferences(second_path),
                ))

                self.assertEqual((second_issuer, 29), photos._identity)
                self.assertEqual(1, len(photos._parked_links))
                self.assertIs(first_session, photos._parked_links[0].session)
                first_session.close.assert_not_called()
                self.assertIs(saved, connections.saved())
                self.assertIs(writer, connections.active())
                history_path = profile / 'recent-gallery-links.json'
                self.assertEqual(
                    (second_issuer, first_issuer),
                    load_recent_gallery_addresses(history_path),
                )

                output = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                for layout, size in (
                    ('desktop', window.size()), ('narrow', window.minimumSize()),
                ):
                    with self.subTest(layout=layout):
                        window.resize(size)
                        self.application.processEvents()
                        trigger = window._links_trigger
                        address_end = window.link_address.mapTo(
                            window, window.link_address.rect().topRight(),
                        )
                        trigger_start = trigger.mapTo(window, trigger.rect().topLeft())
                        self.assertGreater(trigger_start.x(), address_end.x())
                        # QRect's last pixel is inclusive, then the layout gap starts.
                        self.assertLessEqual(
                            trigger_start.x() - address_end.x(), SHELL_RAIL_GAP + 1,
                        )
                        trigger.click()
                        manager = photos._authorization_dialog
                        assert manager is not None
                        self.wait_for(manager.isVisible)
                        self.assertLessEqual(manager.width(), LINKING_ADDRESS_PANEL_WIDTH)
                        for corner in (manager.rect().topLeft(), manager.rect().bottomRight()):
                            self.assertTrue(window.rect().contains(
                                window.mapFromGlobal(manager.mapToGlobal(corner)),
                            ))
                        rows = manager.findChild(QTreeWidget, 'photosAuthorizationRecent')
                        assert rows is not None
                        group = rows.topLevelItem(0)
                        self.assertEqual(tr('en', 'linking_paired_addresses'), group.text(0))
                        self.assertEqual(f'✓ {first_issuer}', group.child(1).text(0))
                        self.assertEqual(
                            f'✓ {second_issuer} · ' + tr('en', 'linking_current_address'),
                            group.child(0).text(0),
                        )
                        if output:
                            artifacts = Path(output)
                            artifacts.mkdir(parents=True, exist_ok=True)
                            self.assertTrue(window.grab().save(str(
                                artifacts / f'gallery-link-header-{layout}.png',
                            )))
                            self.assertTrue(manager.grab().save(str(
                                artifacts / f'gallery-link-manager-{layout}.png',
                            )))
                        manager.reject()

                window._links_trigger.click()
                manager = photos._authorization_dialog
                assert manager is not None
                address = manager.findChild(QLineEdit, 'photosAuthorizationAddress')
                submit = manager.findChild(QPushButton, 'photosAuthorizationSubmit')
                assert address is not None and submit is not None
                address.setText(first_issuer)
                with mock.patch(
                    'uploader.photos.qt.link_management.read_gallery_tree',
                    side_effect=LinkingError('Fixture catalogue unavailable.'),
                ) as read_tree:
                    submit.click()
                    self.assertIs(second_session, photos._session)
                    self.assertFalse(submit.isEnabled())
                    self.wait_for(lambda: not photos._load.busy() and submit.isEnabled())
                read_tree.assert_called_once_with(first_session, mock.ANY)
                self.assertIs(manager, photos._authorization_dialog)
                self.assertIs(second_session, photos._session)
                self.assertEqual(
                    (second_issuer, first_issuer),
                    load_recent_gallery_addresses(history_path),
                )
                manager.reject()

                photos._populate_gallery_menu()
                site_menu = photos._gallery_menu.actions()[0].menu()
                self.assertIsNotNone(site_menu)
                first_action = next(
                    action for action in site_menu.actions()
                    if first_issuer in action.text()
                )
                with mock.patch(
                    'uploader.photos.qt.link_management.read_gallery_tree', return_value=(),
                ) as read_tree:
                    first_action.trigger()
                    self.wait_for(lambda: photos._session is first_session)
                read_tree.assert_called_once_with(first_session, mock.ANY)
                self.assertEqual((first_issuer, 17), photos._identity)
                self.assertEqual(1, len(photos._parked_links))
                self.assertIs(second_session, photos._parked_links[0].session)
                second_session.close.assert_not_called()
                self.assertEqual(
                    (first_issuer, second_issuer),
                    load_recent_gallery_addresses(history_path),
                )
                self.assertIs(saved, connections.saved())
                self.assertIs(writer, connections.active())
                select.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_photos_restores_browsing_site_and_saved_pairs_after_restart(self) -> None:
        """Resume the last viewed site ahead of an independent upload selection.

        Returns:
            None: Restores the saved album, shows both paired websites, switches
                from the vault without browser consent, and confirms unlinking
                just one chosen pairing without a modal question or target change.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            first = 'https://gallery.example/visited'
            second = 'https://gallery.example/paired'
            recent = 'https://gallery.example/recent'
            upload = 'https://upload.example/target'
            account = FIXTURE_ADMIN_ID
            # Two authorized album rows distinguish restored selection from fallback.
            root = LinkedGallery(17, None, 'First album')
            selected = LinkedGallery(29, None, 'Last viewed album')
            first_session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            second_session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            for session in (first_session, second_session):
                session.available.return_value = True
                session.approved_scope.return_value = ROLLING_GALLERIES_SCOPE
            saved = mock.Mock(spec=ModeRecord, mode='linked', issuer=upload)
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: saved, lambda: None)
            path = profile / 'recent-gallery-links.json'
            save_recent_gallery_addresses(path, (first, second, recent))
            self.assertTrue(save_photos_tree_preferences(
                photos_account_tree_path(profile, first, account), selected=selected.gallery_id,
            ))
            hint = profile / 'offline-link.json'
            for issuer in (first, second):
                save_offline_binding(offline_binding_path(hint, issuer), OfflineBinding(
                    issuer, account, ROLLING_GALLERIES_SCOPE,
                ))
            window = QtWindow(profile, MAIN.APP_VERSION, upload, 500, False, connections=connections)
            photos = window.photos
            sites = (DesktopLinkedSite(first, first_session, account),
                     DesktopLinkedSite(second, second_session, account))
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch('uploader.desktop_connection.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=sites,
                    ) as restore,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        side_effect=((root, selected), ()),
                    ),
                    mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                    mock.patch('uploader.photos.qt.link_management.LinkingAttempt') as attempt,
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open') as browser,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(lambda: photos._session is first_session and not photos._load.busy())
                    self.assertEqual(selected.gallery_id, photos._gallery_id)
                    restore.assert_called_once_with(
                        profile, first, mock.ANY, retry_safe_transients=True,
                    )
                    window._links_trigger.click()
                    manager = photos._authorization_dialog
                    assert manager is not None
                    rows = manager.findChild(QTreeWidget, 'photosAuthorizationRecent')
                    submit = manager.findChild(QPushButton, 'photosAuthorizationSubmit')
                    assert rows is not None and submit is not None
                    paired = rows.topLevelItem(0)
                    self.assertEqual(f'✓ {second}', paired.child(1).text(0))
                    self.assertEqual(recent, rows.topLevelItem(1).child(0).text(0))
                    rows.setCurrentItem(rows.topLevelItem(1).child(0))
                    self.assertEqual(tr('en', 'linking_connect_website'), submit.text())
                    rows.setCurrentItem(paired.child(1))
                    self.assertEqual(tr('en', 'linking_open_saved_link'), submit.text())
                    submit.click()
                    self.wait_for(lambda: photos._session is second_session and not photos._load.busy())
                    restore.assert_called_with(
                        profile, second, mock.ANY, retry_safe_transients=True,
                    )
                    attempt.return_value.push_request.assert_not_called()
                    browser.assert_not_called()
                    self.assertEqual((second, first, recent), load_recent_gallery_addresses(path))

                    window._links_trigger.click()
                    manager = photos._authorization_dialog
                    assert manager is not None
                    field = manager.findChild(QLineEdit, 'photosAuthorizationAddress')
                    unlink = manager.findChild(QPushButton, 'photosAuthorizationUnlink')
                    assert field is not None and unlink is not None
                    field.setText(first)
                    self.assertTrue(unlink.isVisible())
                    binding = OfflineBinding(first, account, ROLLING_GALLERIES_SCOPE)
                    with (
                        mock.patch.object(QMessageBox, 'question') as question,
                        mock.patch(
                            'uploader.photos.qt.link_management.desktop_upload_vault',
                            return_value=mock.sentinel.vault,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.revoke_saved_gallery_grant',
                            return_value=True,
                        ) as revoke,
                    ):
                        unlink.click()
                        self.wait_for(lambda: first_session.close.called and not photos.busy())
                        question.assert_not_called()
                        revoke.assert_called_once_with(profile, first, account, binding, mock.sentinel.vault)
                    self.assertIs(second_session, photos._session)
                    self.assertIs(saved, connections.saved())
                    second_session.close.assert_not_called()
                    select.assert_not_called()
                    manager.reject()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_saved_browse_leaves_selection_until_explicit_verified_reconnect(self) -> None:
        """Open the saved gallery on the read lane before any upload admission.

        Returns:
            None: The explicit reconnect checks the original target again without
                opening a browser or rotating the same grant twice.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/previous'
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            owner = LinkedIdentity(17, 'Visual fixture')
            session.available.return_value = True
            session.can_upload.return_value = True
            session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
            session.identity.return_value = owner
            target = LinkedUploadTarget(session, issuer, owner.user_id, 29, 'Uploads')
            saved = mock.Mock(spec=ModeRecord)
            saved.mode = 'linked'
            saved.issuer = issuer
            saved.account_id = owner.user_id
            saved.gallery_id = target.gallery_id
            saved.scope = ROLLING_UPLOAD_SCOPE
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: saved, lambda: None)
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        return_value=DesktopLinkedSite(issuer, session, owner.user_id),
                    ) as restore,
                    mock.patch('uploader.photos.qt.link_management.read_gallery_tree', return_value=()),
                    mock.patch('uploader.photos.qt.link_management.open_saved_upload_session') as rotate,
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open') as browser,
                    mock.patch(
                        'uploader.photos.qt.link_management.verify_linked_upload_target', return_value=target,
                    ) as verify,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(lambda: photos._session is session and not photos._load.busy())
                    restore.assert_called_once_with(
                        profile, issuer, mock.ANY, retry_safe_transients=True,
                    )
                    verify.assert_not_called()
                    select.assert_not_called()
                    photos.reconnect_uploads()
                    self.assertTrue(photos.busy())
                    photos.cancel_authorization()
                    self.assertTrue(photos.busy())
                    self.wait_for(lambda: not photos.busy() and not photos._load.busy())
                    verify.assert_called_once_with(
                        session, issuer, owner.user_id, ROLLING_UPLOAD_SCOPE,
                        target.gallery_id, mock.ANY,
                    )
                    select.assert_called_once_with(target)
                    rotate.assert_not_called()
                    browser.assert_not_called()
                    session.close.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_saved_browse_reuses_exact_live_watcher_grant_after_restart(self) -> None:
        """Use Watcher's already restored exact grant for Photos browsing.

        Returns:
            None: The same account, gallery and list scope are browsed without
                rotating the saved credential a second time.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/restarted'
            account_id = FIXTURE_ADMIN_ID
            gallery_id = FIXTURE_GALLERY_ID
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.matches_issuer.return_value = True
            session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
            session.can_list_galleries.return_value = True
            target = LinkedUploadTarget(
                session, issuer, account_id, gallery_id, 'Uploads',
            )
            saved = ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, account_id, ROLLING_UPLOAD_SCOPE, gallery_id,
            )
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), lambda: saved, lambda: target,
            )
            window = QtWindow(
                profile, MAIN.APP_VERSION, issuer, 500, False,
                connections=connections,
            )
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                    ) as restore,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        return_value=(),
                    ) as read_tree,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(lambda: photos._session is session and not photos._load.busy())
                    restore.assert_not_called()
                    read_tree.assert_called_once_with(session, mock.ANY)
                    self.assertEqual((issuer, account_id), photos._identity)
                    self.assertIs(saved, connections.saved())
                    self.assertIs(target, connections.active())
                    session.close.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_saved_browse_retries_once_when_watcher_target_arrives_late(self) -> None:
        """Recover browse after a saved refresh races Watcher restoration.

        Returns:
            None: One initial rejected grant is replaced by the exact target
                activated during that read; the saved token is not rotated again.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/restarted-late'
            account_id = FIXTURE_ADMIN_ID
            gallery_id = FIXTURE_GALLERY_ID
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.matches_issuer.return_value = True
            session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
            session.can_list_galleries.return_value = True
            target = LinkedUploadTarget(
                session, issuer, account_id, gallery_id, 'Uploads',
            )
            saved = ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, account_id, ROLLING_UPLOAD_SCOPE, gallery_id,
            )
            active: list[LinkedUploadTarget | None] = [None]
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), lambda: saved, lambda: active[0],
            )
            first_restore_started, release_restore = Event(), Event()
            restore_calls: list[str] = []

            def restore_saved(
                _profile: Path, _issuer: str, _cancelled: Event, *,
                retry_safe_transients: bool,
            ) -> None:
                """Hold the initial credential read until Watcher publishes.

                Args:
                    _profile (Path): Isolated profile used by Photos startup.
                    _issuer (str): Exact selected site under test.
                    _cancelled (Event): Read-lane lifetime fence.
                    retry_safe_transients (bool): Safe retry policy from startup.
                Returns:
                    None: The stale first restoration returns its known denial.
                Raises:
                    LinkingGrantRejected: The concurrent rotation invalidated
                        this old saved-grant read.
                """
                self.assertEqual(profile, _profile)
                self.assertEqual(issuer, _issuer)
                self.assertTrue(retry_safe_transients)
                self.assertFalse(_cancelled.is_set())
                restore_calls.append('attempted')
                first_restore_started.set()
                if not release_restore.wait(5):
                    raise TimeoutError('Watcher target was not published.')
                raise app_linking.LinkingGrantRejected()

            window = QtWindow(
                profile, MAIN.APP_VERSION, issuer, 500, False,
                connections=connections,
            )
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=restore_saved,
                    ) as restore,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        return_value=(),
                    ) as read_tree,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(first_restore_started.is_set)
                    active[0] = target
                    photos.set_capture_target((issuer, account_id, gallery_id))
                    release_restore.set()
                    self.wait_for(lambda: photos._session is session and not photos._load.busy())
                    restore.assert_called_once()
                    self.assertEqual(['attempted'], restore_calls)
                    read_tree.assert_called_once_with(session, mock.ANY)
                    self.assertEqual((issuer, account_id), photos._identity)
                    self.assertIs(saved, connections.saved())
            finally:
                release_restore.set()
                self.exit_window_and_drain_profile(window)

    def test_saved_browse_retries_when_watcher_target_arrives_after_failure(self) -> None:
        """Recover when Watcher publishes after Photos has shown its failure.

        Returns:
            None: One later exact target event restarts the saved browse once.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/restarted-after-failure'
            account_id = FIXTURE_ADMIN_ID
            gallery_id = FIXTURE_GALLERY_ID
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.matches_issuer.return_value = True
            session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
            session.can_list_galleries.return_value = True
            target = LinkedUploadTarget(
                session, issuer, account_id, gallery_id, 'Uploads',
            )
            saved = ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, account_id, ROLLING_UPLOAD_SCOPE, gallery_id,
            )
            active: list[LinkedUploadTarget | None] = [None]
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), lambda: saved, lambda: active[0],
            )
            window = QtWindow(
                profile, MAIN.APP_VERSION, issuer, 500, False,
                connections=connections,
            )
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=app_linking.LinkingGrantRejected,
                    ) as restore,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        return_value=(),
                    ) as read_tree,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(lambda: not photos._startup_browse and not photos._load.busy())
                    self.assertEqual(
                        gettext('Could not verify the saved link. Try again.'),
                        photos.status.text(),
                    )
                    active[0] = target
                    photos.set_capture_target((issuer, account_id, gallery_id))
                    self.wait_for(lambda: photos._session is session and not photos._load.busy())
                    restore.assert_called_once()
                    read_tree.assert_called_once_with(session, mock.ANY)
                    self.assertEqual((issuer, account_id), photos._identity)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_saved_browse_late_target_does_not_restore_after_disconnect(self) -> None:
        """Fence a late Watcher event after the saved link is disconnected.

        Returns:
            None: One rejected restore is terminal when saved authority was
                removed before the queued target event is handled.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/disconnected'
            account_id = FIXTURE_ADMIN_ID
            gallery_id = FIXTURE_GALLERY_ID
            saved = [ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, account_id, ROLLING_UPLOAD_SCOPE, gallery_id,
            )]
            active: list[LinkedUploadTarget | None] = [None]
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), lambda: saved[0], lambda: active[0],
            )
            started, release = Event(), Event()
            attempts: list[str] = []

            def reject_old_grant(
                _profile: Path, _issuer: str, _cancelled: Event, *,
                retry_safe_transients: bool,
            ) -> None:
                """Hold stale restore until the fixture removes its authority.

                Args:
                    _profile (Path): Isolated profile under test.
                    _issuer (str): Original exact website issuer.
                    _cancelled (Event): Read-lane lifetime fence.
                    retry_safe_transients (bool): Safe retry policy from startup.
                Returns:
                    None: Always raises the observed stale-grant result.
                Raises:
                    LinkingGrantRejected: Captured saved token is stale.
                """
                self.assertEqual(profile, _profile)
                self.assertEqual(issuer, _issuer)
                self.assertTrue(retry_safe_transients)
                self.assertFalse(_cancelled.is_set())
                attempts.append('attempted')
                started.set()
                if not release.wait(5):
                    raise TimeoutError('Disconnect fixture was not released.')
                raise app_linking.LinkingGrantRejected()

            window = QtWindow(
                profile, MAIN.APP_VERSION, issuer, 500, False,
                connections=connections,
            )
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=reject_old_grant,
                    ) as restore,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        return_value=(),
                    ) as read_tree,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(started.is_set)
                    saved[0] = None
                    photos.set_capture_target((issuer, account_id, gallery_id))
                    release.set()
                    self.wait_for(lambda: not photos._startup_browse and not photos._load.busy())
                    restore.assert_called_once()
                    self.assertEqual(['attempted'], attempts)
                    read_tree.assert_not_called()
                    self.assertIsNone(photos._session)
            finally:
                release.set()
                self.exit_window_and_drain_profile(window)

    def test_pending_startup_refresh_offers_exact_saved_link_reapproval(self) -> None:
        """Recover a fenced startup link through explicit matching browser consent.

        Returns:
            None: Startup offers recovery without authorizing automatically. The
                action accepts the original selection and refuses a changed mode.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/recovery'
            saved = ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, FIXTURE_ADMIN_ID, ROLLING_UPLOAD_SCOPE, 29,
            )
            binding = OfflineBinding(issuer, FIXTURE_ADMIN_ID, ROLLING_UPLOAD_SCOPE)
            read_mode = mock.Mock(return_value=saved)
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), read_mode, lambda: None,
                select_reapproved=mock.Mock(),
            )
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys', mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=OfflineRefreshPending('Fixture pending refresh.'),
                    ),
                    mock.patch('uploader.photos.qt.link_management.saved_desktop_gallery_binding', return_value=binding),
                    mock.patch(
                        'uploader.photos.qt.link_management.desktop_upload_vault',
                        return_value=_MemoryCredentialStore(),
                    ),
                    mock.patch.object(photos, '_authorize') as authorize,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(lambda: not photos._load.busy())
                    self.assertEqual(gettext('Reapprove saved link'), photos.link_button.text())
                    self.assertEqual(tr(photos.language, 'linking_saved_refresh_pending'), photos.status.text())
                    authorize.assert_not_called()
                    photos.link_button.click()
                    self.wait_for(lambda: authorize.called)
                    self.assertEqual((True, saved), authorize.call_args.args)
                    self.assertTrue(authorize.call_args.kwargs['reapprove'])
                    self.wait_for(lambda: not photos._saved_link_reapproval.busy())

                    read_mode.return_value = replace(saved, generation='d' * 32)
                    photos.link()
                    self.wait_for(lambda: not photos._saved_link_reapproval.busy())
                    self.assertEqual(tr(photos.language, 'linking_start'), photos.link_button.text())
                    authorize.assert_called_once()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_held_saved_browse_keeps_consent_passive_and_local_work(self) -> None:
        """Keep one held saved-link attempt passive while local Photos work proceeds.

        Returns:
            None: One exact saved issuer/account/scope attempt remains intact,
                unrelated account preferences persist, and no new consent starts.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/held-recovery'
            account_id = FIXTURE_ADMIN_ID
            scope = ROLLING_UPLOAD_SCOPE
            saved = ModeRecord(
                'a' * 32, 'b' * 32, 'linked', 'c' * 64,
                issuer, account_id, scope, FIXTURE_GALLERY_ID,
            )
            binding = OfflineBinding(issuer, account_id, scope)
            binding_path = offline_binding_path(profile / 'offline-link.json', issuer)
            save_offline_binding(binding_path, binding)
            store = _MemoryCredentialStore()
            refresh = 'pglr_' + base64.urlsafe_b64encode(
                bytes(range(32)),
            ).rstrip(b'=').decode('ascii')
            store_approved_refresh(
                store, issuer, account_id, scope, refresh,
                FIXTURE_REFRESH_LIFETIME_SECONDS,
            )
            original_credential = store.record
            transaction = mock.MagicMock()
            transaction.__enter__.return_value = transaction
            transaction.__exit__.return_value = False
            transaction.read_current.side_effect = lambda: store.record
            transaction.begin_rotation.side_effect = lambda: setattr(
                store, 'pending', True,
            )
            transaction.abort_unstarted_rotation.side_effect = lambda: setattr(
                store, 'pending', False,
            )
            transaction.commit_rotated.side_effect = lambda payload: (
                setattr(store, 'record', payload), setattr(store, 'pending', False),
            )
            refresh_transaction = mock.Mock(return_value=transaction)
            read_mode = mock.Mock(return_value=saved)
            connections = ConnectionActions(
                mock.Mock(), mock.Mock(), read_mode, lambda: None,
            )
            window = QtWindow(
                profile, MAIN.APP_VERSION, '', 500, False, connections=connections,
            )
            photos = window.photos
            restore_entered = Event()
            release_restore = Event()
            operation_finished = Event()
            refresh_calls: list[tuple[Path, str]] = []
            other_issuer = 'https://other.example/local-preferences'
            other_account_id = account_id + 1
            # The wire bearer contains 32 bytes before URL-safe encoding.
            bearer_bytes = 32
            access_token = 'pgla_' + base64.urlsafe_b64encode(
                b'a' * bearer_bytes,
            ).rstrip(b'=').decode('ascii')
            replacement_refresh = 'pglr_' + base64.urlsafe_b64encode(
                b'r' * bearer_bytes,
            ).rstrip(b'=').decode('ascii')
            token_response = {
                'access_token': access_token,
                'token_type': 'Bearer',
                'expires_in': FIXTURE_ACCESS_LIFETIME_SECONDS,
                'scope': scope,
                'refresh_token': replacement_refresh,
                'refresh_expires_in': FIXTURE_REFRESH_LIFETIME_SECONDS,
            }

            def held_refresh(
                requested_issuer: str, route: str, method: str,
                body: bytes | None, bearer: str | None, *, cancelled: Event,
            ) -> dict[str, JsonValue]:
                """Hold the real refresh owner before a proven no-dispatch failure.

                Args:
                    requested_issuer (str): Exact saved issuer.
                    route (str): Fixed endpoint selected by offline rotation.
                    method (str): HTTP method selected by offline rotation.
                    body (bytes | None): Exact token form body or None.
                    bearer (str | None): Optional bearer for this request.
                    cancelled (Event): Current read-lane cancellation signal.
                Returns:
                    dict[str, JsonValue]: Exact token or verified identity response.
                Raises:
                    LinkingResponseError: Token refresh completed without dispatch.
                """
                self.assertEqual(issuer, requested_issuer)
                self.assertFalse(cancelled.is_set())
                if route == 'app_linking_identity':
                    self.assertEqual('GET', method)
                    self.assertIsNone(body)
                    self.assertEqual(access_token, bearer)
                    self.assertTrue(store.pending)
                    return {
                        'user': {'id': account_id, 'username': 'fixture-admin'},
                        'scope': scope,
                    }
                self.assertEqual('app_linking_token', route)
                self.assertEqual('POST', method)
                if body is None:
                    self.fail('Refresh exchange did not stage its form body.')
                self.assertEqual({
                    'grant_type': ['refresh_token'],
                    'refresh_token': [refresh],
                    'client_id': [app_linking.CLIENT_ID],
                }, parse_qs(body.decode('ascii'), strict_parsing=True))
                self.assertIsNone(bearer)
                refresh_calls.append((profile, requested_issuer))
                if len(refresh_calls) == 1:
                    restore_entered.set()
                    if not release_restore.wait(FIXTURE_OPERATION_TIMEOUT_SECONDS):
                        raise TimeoutError('Held saved refresh was not released.')
                    operation_finished.set()
                    raise LinkingResponseError(
                        'linking', 'app_linking_token', None, 'other',
                        'connect_failure', request_started=False,
                        operation_finished=operation_finished,
                    )
                self.assertTrue(operation_finished.is_set())
                self.assertEqual(original_credential, store.record)
                self.assertTrue(store.pending)
                return token_response

            local_preferences = photos_account_tree_path(
                profile, other_issuer, other_account_id,
            )
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.sys',
                               mock.Mock(platform='win32')),
                    mock.patch('uploader.desktop_connection.sys',
                               mock.Mock(platform='win32')),
                    mock.patch(
                        'uploader.desktop_connection.desktop_upload_vault',
                        return_value=store,
                    ),
                    mock.patch(
                        'uploader.offline_linking.discover_linking_capabilities',
                        return_value=frozenset({'rolling_access'}),
                    ) as discovery,
                    mock.patch.object(
                        store, 'refresh_transaction', new=refresh_transaction,
                    ),
                    mock.patch(
                        'uploader.offline_linking._request_json',
                        side_effect=held_refresh,
                    ) as refresh_request,
                    mock.patch(
                        'uploader.linking.session_lifecycle._request_json',
                        return_value={
                            'user': {'id': account_id, 'username': 'fixture-admin'},
                            'scope': scope,
                        },
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree',
                        return_value=(),
                    ),
                    mock.patch('uploader.photos.qt.link_management.LinkingAttempt') as attempt,
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open') as browser,
                    mock.patch.object(photos, '_authorize') as authorize,
                ):
                    photos.resume_saved_browse()
                    self.wait_for(restore_entered.is_set)
                    self.assertTrue(photos._load.busy())
                    photos.resume_saved_browse()
                    self.assertEqual([(profile, issuer)], refresh_calls)
                    discovery.assert_called_once_with(
                        issuer, mock.ANY, propagate_transport_errors=True,
                    )
                    refresh_request.assert_called_once()
                    refresh_transaction.assert_called_once_with(issuer, account_id)
                    self.assertTrue(store.pending)

                    self.assertTrue(save_photos_tree_preferences(
                        local_preferences, selected=FIXTURE_GALLERY_ID,
                    ))
                    self.assertEqual(
                        FIXTURE_GALLERY_ID,
                        load_photos_tree_preferences(local_preferences).selected,
                    )
                    self.assertEqual(binding, load_offline_binding(binding_path, issuer))
                    self.assertEqual(saved, read_mode())
                    self.assertTrue(store.pending)
                    self.assertEqual(original_credential, store.record)
                    authorize.assert_not_called()
                    attempt.assert_not_called()
                    browser.assert_not_called()

                    release_restore.set()
                    self.wait_for(lambda: photos._identity == (issuer, account_id)
                                  and not photos._load.busy())
                    self.assertTrue(operation_finished.is_set())
                    self.assertEqual(3, refresh_request.call_count)
                    self.assertEqual(2, len(refresh_calls))
                    self.assertEqual(2, refresh_transaction.call_count)
                    self.assertTrue(all(
                        call.args == (issuer, account_id)
                        for call in refresh_transaction.call_args_list
                    ))
                    self.assertFalse(store.pending)
                    self.assertNotEqual(original_credential, store.record)
                    self.assertEqual(scope, photos._session.approved_scope())
                    self.assertEqual(account_id, photos._session.identity().user_id)
                    transaction.abort_unstarted_rotation.assert_called_once_with()
                    transaction.commit_rotated.assert_called_once()
                    authorize.assert_not_called()
                    attempt.assert_not_called()
                    browser.assert_not_called()
                    self.assertEqual(binding, load_offline_binding(binding_path, issuer))
                    self.assertEqual(saved, read_mode())
            finally:
                release_restore.set()
                self.exit_window_and_drain_profile(window)

    def test_normal_link_requests_uploads_with_safe_listing_fallback(self) -> None:
        """Verify Photos grants and safe browser fallback in the native lane.

        Returns:
            None: Listing-only fallback is persisted with its actual scope,
                normal capable sites receive upload access, and uncertain
                rotation and cancellation preserve their original owners.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example/browse'
            identity = LinkedIdentity(17, 'Gallery Owner')
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = True
            session.can_upload.return_value = False
            session.approved_scope.return_value = ROLLING_GALLERIES_SCOPE
            session.identity.return_value = identity
            attempt = mock.Mock()
            attempt.push_request.return_value.authorization_url = issuer + '/approve'
            attempt.wait_for_callback.return_value = 'approved'
            attempt.requests_offline_access.return_value = True
            refresh = 'synthetic browse refresh'
            attempt.exchange_offline_once.return_value = (
                session, refresh, CALLBACK_LIFETIME_SECONDS,
            )
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: None, lambda: None)
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                with (
                    mock.patch('uploader.photos.qt.link_management.LinkingAttempt', return_value=attempt),
                    mock.patch('uploader.photos.qt.link_management.restore_desktop_gallery_link', return_value=None),
                    mock.patch('uploader.photos.qt.link_management.desktop_upload_vault', return_value=mock.sentinel.vault),
                    mock.patch('uploader.photos.qt.link_management.read_gallery_tree', return_value=()),
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open', return_value=True),
                    mock.patch('uploader.photos.qt.link_management.persist_browser_gallery_grant') as store,
                    mock.patch('uploader.photos.qt.link_management.persist_browser_upload_grant') as store_upload,
                ):
                    photos._authorize(False, address_override=issuer)
                    self.wait_for(lambda: photos._session is session and not photos._load.busy())
                    self.assertTrue(attempt.push_request.call_args.kwargs['prefer_upload'])
                    self.assertTrue(attempt.push_request.call_args.kwargs['prefer_rolling'])
                    store.assert_called_once_with(
                        profile, mock.sentinel.vault, issuer, identity, session, refresh,
                        mock.ANY, mock.ANY,
                    )
                    store_upload.assert_not_called()
                    select.assert_not_called()

                saved = mock.Mock(spec=ModeRecord)
                saved.mode = 'linked'
                saved.issuer = issuer
                saved.account_id = 23
                saved.gallery_id = 41
                saved.scope = ROLLING_UPLOAD_SCOPE
                writer_session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                writer_session.available.return_value = True
                writer_session.can_upload.return_value = True
                writer_session.approved_scope.return_value = ROLLING_UPLOAD_SCOPE
                writer = LinkedUploadTarget(
                    writer_session, issuer, 23, 41, 'Retained writer',
                )
                mode_state: dict[str, object] = {'saved': saved, 'active': writer}
                photos.connections = ConnectionActions(
                    select, mock.Mock(), lambda: mode_state['saved'],
                    lambda: mode_state['active'],
                )
                fallback_issuer = 'http://localhost:8888/galerie'
                binding_path = offline_binding_path(
                    profile / 'offline-link.json', fallback_issuer,
                )
                save_offline_binding(binding_path, OfflineBinding(
                    fallback_issuer, 17, ROLLING_GALLERIES_SCOPE,
                ))
                binding_bytes = binding_path.read_bytes()
                fallback_session = mock.create_autospec(
                    LinkingSession, instance=True, spec_set=True,
                )
                fallback_session.available.return_value = True
                fallback_session.can_read_media.return_value = True
                fallback_session.can_upload.return_value = False
                fallback_session.approved_scope.return_value = GALLERIES_SCOPE
                fallback_session.identity.return_value = LinkedIdentity(
                    29, 'Fallback Gallery Owner',
                )
                fallback_attempt = mock.Mock()
                fallback_attempt.push_request.return_value.authorization_url = (
                    fallback_issuer + '/approve'
                )
                fallback_attempt.wait_for_callback.return_value = 'approved'
                fallback_attempt.requests_offline_access.return_value = False
                fallback_attempt.exchange_once.return_value = fallback_session
                browser_opened = Event()
                continue_browser = Event()
                browser_urls: list[str] = []

                def hold_browser(url: str) -> bool:
                    """Pause browser launch until saved owners are checked.

                    Args:
                        url (str): Exact approval URL submitted by Photos.
                    Returns:
                        bool: True after the test releases the browser step.
                    """
                    browser_urls.append(url)
                    browser_opened.set()
                    return continue_browser.wait(SCENE_WAIT_MS / 1000)

                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.LinkingAttempt',
                        return_value=fallback_attempt,
                    ) as attempt_factory,
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=CredentialStoreUnavailable(
                            'Saved native credential is unavailable.',
                        ),
                    ) as restore,
                    mock.patch('uploader.photos.qt.link_management.desktop_upload_vault') as vault,
                    mock.patch(
                        'uploader.photos.qt.link_management.read_gallery_tree', return_value=(),
                    ),
                    mock.patch(
                        'uploader.photos.qt.link_management.webbrowser.open', side_effect=hold_browser,
                    ) as browser,
                    mock.patch(
                        'uploader.photos.qt.link_management.persist_browser_gallery_grant',
                    ) as persist_browse,
                    mock.patch(
                        'uploader.photos.qt.link_management.persist_browser_upload_grant',
                    ) as persist_upload,
                    mock.patch(
                        'uploader.photos.qt.link_management.remember_desktop_transient_link',
                    ) as remember_transient,
                ):
                    photos._open_authorization_dialog(False, None, None, False)
                    fallback_dialog = photos._authorization_dialog
                    assert fallback_dialog is not None
                    fallback_address = fallback_dialog.findChild(
                        QLineEdit, 'photosAuthorizationAddress',
                    )
                    fallback_submit = fallback_dialog.findChild(
                        QPushButton, 'photosAuthorizationSubmit',
                    )
                    assert fallback_address is not None and fallback_submit is not None
                    fallback_address.setText(fallback_issuer)
                    fallback_submit.click()
                    self.wait_for(browser_opened.is_set)
                    attempt_factory.assert_called_once_with(
                        fallback_issuer, scope=GALLERIES_SCOPE,
                    )
                    restore.assert_called_once_with(
                        profile, fallback_issuer, mock.ANY,
                        retry_safe_transients=True,
                    )
                    self.assertIs(photos._session, session)
                    self.assertIs(mode_state['saved'], saved)
                    self.assertIs(mode_state['active'], writer)
                    self.assertEqual(binding_bytes, binding_path.read_bytes())
                    continue_browser.set()
                    self.wait_for(
                        lambda: photos._session is fallback_session
                        and not photos._load.busy(),
                    )
                    self.assertFalse(
                        fallback_attempt.push_request.call_args.kwargs['prefer_rolling'],
                    )
                    browser.assert_called_once_with(fallback_issuer + '/approve')
                    self.assertEqual([fallback_issuer + '/approve'], browser_urls)
                    fallback_attempt.exchange_offline_once.assert_not_called()
                    vault.assert_not_called()
                    persist_browse.assert_not_called()
                    persist_upload.assert_not_called()
                    remember_transient.assert_not_called()
                    self.assertIs(mode_state['saved'], saved)
                    self.assertIs(mode_state['active'], writer)
                    self.assertEqual(binding_bytes, binding_path.read_bytes())
                    select.assert_not_called()

                uncertain_issuer = 'http://localhost:8888/galerie/uncertain'
                uncertain_binding_path = offline_binding_path(
                    profile / 'offline-link.json', uncertain_issuer,
                )
                save_offline_binding(uncertain_binding_path, OfflineBinding(
                    uncertain_issuer, 31, ROLLING_GALLERIES_SCOPE,
                ))
                uncertain_binding_bytes = uncertain_binding_path.read_bytes()
                failed_attempt = mock.Mock()
                with (
                    mock.patch(
                        'uploader.photos.qt.link_management.LinkingAttempt',
                        return_value=failed_attempt,
                    ) as failed_factory,
                    mock.patch(
                        'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                        side_effect=RuntimeError('uncertain saved rotation'),
                    ) as failed_restore,
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open') as no_browser,
                    self.assertLogs('uploader.qt_photos', level='WARNING') as failure_log,
                ):
                    photos._open_authorization_dialog(False, None, None, False)
                    failed_dialog = photos._authorization_dialog
                    assert failed_dialog is not None
                    failed_address = failed_dialog.findChild(
                        QLineEdit, 'photosAuthorizationAddress',
                    )
                    failed_submit = failed_dialog.findChild(
                        QPushButton, 'photosAuthorizationSubmit',
                    )
                    failed_status = failed_dialog.findChild(
                        QLabel, 'photosAuthorizationStatus',
                    )
                    assert failed_address is not None and failed_submit is not None
                    assert failed_status is not None
                    failed_address.setText(uncertain_issuer)
                    failed_submit.click()
                    self.wait_for(lambda: not photos._load.busy())
                    failed_factory.assert_called_once_with(
                        uncertain_issuer, scope=GALLERIES_SCOPE,
                    )
                    failed_restore.assert_called_once_with(
                        profile, uncertain_issuer, mock.ANY,
                        retry_safe_transients=True,
                    )
                    self.assertEqual(
                        'Gallery connection is unavailable.', failed_status.text(),
                    )
                    self.assertEqual(
                        tr('en', 'linking_connect_again'), failed_submit.text(),
                        'An unsuccessful request must retain the browser retry action.',
                    )
                    self.assertTrue(failed_submit.isEnabled())
                    no_browser.assert_not_called()
                    failed_attempt.push_request.assert_not_called()
                    self.assertIn(
                        'step=restore; reason=RuntimeError', ' '.join(failure_log.output),
                    )
                    self.assertNotIn('uncertain saved rotation', ' '.join(failure_log.output))
                    self.assertNotIn(uncertain_issuer, ' '.join(failure_log.output))
                    self.assertIs(photos._session, fallback_session)
                    self.assertIs(mode_state['saved'], saved)
                    self.assertIs(mode_state['active'], writer)
                    self.assertEqual(
                        uncertain_binding_bytes, uncertain_binding_path.read_bytes(),
                    )

                authority = LoopbackLinkingAuthority(
                    admin_photos_edit=True, mount='galerie',
                )
                cancelled_authority = LoopbackLinkingAuthority(
                    admin_photos_edit=True, mount='galerie-cancel',
                )
                credential_store = _MemoryCredentialStore()
                authority_ports = {
                    authority.server.server_port,
                    cancelled_authority.server.server_port,
                }
                native_getaddrinfo = socket.getaddrinfo
                consent_threads: list[threading.Thread] = []
                consent_errors: list[str] = []
                approval_urls: list[str] = []

                def resolve_fixture_host(
                    host: str, port: int | str, family: int = 0,
                    socktype: int = 0, proto: int = 0, flags: int = 0,
                ) -> list[tuple[int, int, int, str, tuple[str, int]]]:
                    """Resolve only the disposable authorities to IPv4 loopback.

                    Args:
                        host (str): Requested protocol host.
                        port (int | str): Requested protocol port.
                        family (int): Optional address family constraint.
                        socktype (int): Optional socket type constraint.
                        proto (int): Optional transport protocol constraint.
                        flags (int): Optional resolver flags.
                    Returns:
                        list[tuple[int, int, int, str, tuple[str, int]]]:
                            Native resolver results for this local fixture.
                    """
                    if host == 'localhost' and int(port) in authority_ports:
                        return native_getaddrinfo(
                            '127.0.0.1', port, family, socktype, proto, flags,
                        )
                    return native_getaddrinfo(
                        host, port, family, socktype, proto, flags,
                    )

                def deliver_consent() -> None:
                    """Send one callback and retain only a safe failure class.

                    Returns:
                        None: Delivers the local callback or records its class.
                    """
                    try:
                        authority.grant_consent()
                    except Exception as error:
                        consent_errors.append(type(error).__name__)

                def launch_fixture_approval(url: str) -> bool:
                    """Launch fixture consent asynchronously from the worker.

                    Args:
                        url (str): Browser approval URL supplied by LinkingAttempt.
                    Returns:
                        bool: True after scheduling the local callback sender.
                    """
                    approval_urls.append(url)
                    thread = threading.Thread(
                        target=deliver_consent, daemon=True,
                    )
                    consent_threads.append(thread)
                    thread.start()
                    return True

                expected_scope = (
                    app_linking.READ_UPLOAD_SCOPE + ' gallery:visibility galleries:search'
                    + app_linking.ADMIN_PRESENTATION_SCOPE_SUFFIX
                    + app_linking.GALLERY_EDIT_SCOPE_SUFFIX
                    + app_linking.ROLLING_SCOPE_SUFFIX
                )
                try:
                    with (
                        mock.patch.object(
                            socket, 'getaddrinfo',
                            side_effect=resolve_fixture_host,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.restore_desktop_gallery_link',
                            return_value=None,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.desktop_upload_vault',
                            return_value=credential_store,
                        ),
                        mock.patch(
                            'uploader.photos.qt.link_management.webbrowser.open',
                            side_effect=launch_fixture_approval,
                        ),
                    ):
                        photos._open_authorization_dialog(False, None, None, False)
                        approval_dialog = photos._authorization_dialog
                        assert approval_dialog is not None
                        approval_address = approval_dialog.findChild(
                            QLineEdit, 'photosAuthorizationAddress',
                        )
                        approval_submit = approval_dialog.findChild(
                            QPushButton, 'photosAuthorizationSubmit',
                        )
                        assert approval_address is not None and approval_submit is not None
                        approval_address.setText(authority.issuer)
                        approval_submit.click()
                        self.wait_for(
                            lambda: photos._identity
                            == (authority.issuer, FIXTURE_ADMIN_ID)
                            and not photos._load.busy(),
                        )
                        for consent_thread in consent_threads:
                            consent_thread.join(FIXTURE_OPERATION_TIMEOUT_SECONDS)
                        self.assertTrue(consent_threads)
                        self.assertEqual(1, len(approval_urls))
                        self.assertTrue(approval_urls[0].startswith(
                            authority.issuer
                            + '/index.php?page=app_linking_start&request_handle=',
                        ))
                        self.assertEqual([], consent_errors)
                        self.assertEqual(expected_scope, authority.scope)
                        self.assertEqual(1, authority.token_exchange_count)
                        self.assertEqual(0, authority.refresh_exchange_count)
                        self.assertIsNone(photos._authorization_dialog)
                        self.assertIsNotNone(photos._session)
                        assert photos._session is not None
                        self.assertTrue(photos._session.available())
                        self.assertTrue(photos._session.can_list_galleries())
                        self.assertTrue(photos._session.can_read_admin_media())
                        self.assertTrue(photos._session.can_edit_gallery_metadata())
                        self.assertTrue(photos._session.can_upload())
                        self.assertEqual(1, photos._gallery_tree.topLevelItemCount())
                        approved_binding = load_offline_binding(
                            offline_binding_path(profile / 'offline-link.json', authority.issuer),
                            authority.issuer,
                        )
                        self.assertEqual(
                            OfflineBinding(
                                authority.issuer, FIXTURE_ADMIN_ID, expected_scope,
                            ),
                            approved_binding,
                        )
                        self.assertIsNotNone(
                            credential_store.read(authority.issuer, FIXTURE_ADMIN_ID),
                        )
                        self.assertIs(mode_state['saved'], saved)
                        self.assertIs(mode_state['active'], writer)
                        select.assert_not_called()

                        approved_path = offline_binding_path(
                            profile / 'offline-link.json', authority.issuer,
                        )
                        approved_bytes = approved_path.read_bytes()
                        approved_credential = credential_store.record
                        approved_session = photos._session

                        browser_entered = Event()
                        release_browser = Event()
                        cancel_browser_urls: list[str] = []

                        def hold_cancelled_browser(url: str) -> bool:
                            """Hold the second browser handoff until cancellation.

                            Args:
                                url (str): Approval URL for the cancellation issuer.
                            Returns:
                                bool: True after the test releases the handoff.
                            """
                            cancel_browser_urls.append(url)
                            browser_entered.set()
                            return release_browser.wait(
                                FIXTURE_CALLBACK_WAIT_SECONDS,
                            )

                        with mock.patch(
                            'uploader.photos.qt.link_management.webbrowser.open',
                            side_effect=hold_cancelled_browser,
                        ):
                            photos._open_authorization_dialog(
                                False, None, None, False,
                            )
                            cancel_dialog = photos._authorization_dialog
                            assert cancel_dialog is not None
                            cancel_address = cancel_dialog.findChild(
                                QLineEdit, 'photosAuthorizationAddress',
                            )
                            cancel_submit = cancel_dialog.findChild(
                                QPushButton, 'photosAuthorizationSubmit',
                            )
                            assert cancel_address is not None and cancel_submit is not None
                            cancel_address.setText(cancelled_authority.issuer)
                            cancel_submit.click()
                            try:
                                self.wait_for(browser_entered.is_set)
                                self.assertTrue(photos._authorization_active)
                                photos.cancel_authorization()
                            finally:
                                release_browser.set()
                            self.wait_for(
                                lambda: not photos._authorization_active
                                and not photos._load.busy(),
                            )
                        self.assertIsNone(photos._authorization_dialog)
                        self.assertEqual(1, len(cancel_browser_urls))
                        self.assertTrue(
                            cancel_browser_urls[0].startswith(
                                cancelled_authority.issuer + '/',
                            ),
                        )
                        self.assertEqual(0, cancelled_authority.token_exchange_count)
                        self.assertIs(photos._session, approved_session)
                        self.assertEqual(approved_bytes, approved_path.read_bytes())
                        self.assertEqual(approved_credential, credential_store.record)
                        self.assertIs(mode_state['saved'], saved)
                        self.assertIs(mode_state['active'], writer)
                        select.assert_not_called()
                finally:
                    authority.close()
                    cancelled_authority.close()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_linked_header_disconnect_revokes_only_the_selected_bearer(self) -> None:
        """Invoke the actual header unlink action with an active and parked site.

        Returns:
            None: The native operation cancels preloading, closes the exact
                session away from Qt, and retains the parked site.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            first, second = 'https://gallery.example/first', 'https://gallery.example/second'
            account_id = 17
            old = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            current = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            old.available.return_value = current.available.return_value = True
            current.approved_scope.return_value = ROLLING_GALLERIES_SCOPE
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: None, lambda: None)
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            preload = mock.Mock()
            close_threads: list[int] = []

            def close_session() -> None:
                """Record which thread tears down the selected transport.

                Returns:
                    None: Records the caller's thread identity for the assertion.
                """
                close_threads.append(threading.get_ident())

            current.close.side_effect = close_session
            try:
                window.show_page('settings')
                for session, issuer in ((old, first), (current, second)):
                    path = photos_account_tree_path(profile, issuer, account_id)
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, account_id, (), load_photos_tree_preferences(path),
                    ))
                self.assertEqual(1, len(photos._parked_links))
                self.assertTrue(window._link_disconnect.isVisible())
                with (
                    mock.patch('uploader.photos.qt.link_management.load_transient', return_value=None),
                    mock.patch('uploader.photos.qt.link_management.saved_desktop_gallery_binding', return_value=None),
                ):
                    photos._preload_worker = preload
                    photos._preload_session = current
                    window._link_disconnect.click()
                    preload.stop.assert_called_once_with()
                    photos._preload_worker = None
                    self.wait_for(lambda: photos._session is None and not photos.busy())
                current.revoke.assert_called_once_with()
                current.close.assert_called_once_with()
                self.assertNotIn(threading.get_ident(), close_threads)
                old.revoke.assert_not_called()
                old.close.assert_not_called()
                self.assertIs(old, photos._parked_links[0].session)
                select.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_header_gallery_choice_filters_the_live_tree_on_a_non_photos_page(self) -> None:
        """Use the linked header button to choose a gallery without upload authority.

        Returns:
            None: The actual native picker filters the current read-only tree,
                records the selected gallery, and retains the active workspace.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example'
            account_id, root_id, child_id = 17, 29, 30
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_list_galleries.return_value = True
            session.can_upload.return_value = False
            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            try:
                window.show_page('settings')
                path = photos_account_tree_path(profile, issuer, account_id)
                galleries = (
                    LinkedGallery(root_id, None, 'Gallery Alpha'),
                    LinkedGallery(child_id, None, 'Gallery Beta'),
                )
                with mock.patch.object(photos, '_select_gallery') as select:
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, account_id, galleries, load_photos_tree_preferences(path),
                    ))
                    self.assertTrue(window.link_address.isVisible())
                    self.assertEqual('gallery.example', window.link_address.text())
                    self.assertTrue(window._link_choose.isVisible())
                    window._link_choose.click()
                    dialog = photos._gallery_picker
                    self.assertIsNotNone(dialog)
                    self.assertEqual(Qt.WindowModality.WindowModal, dialog.windowModality())
                    search = dialog.findChild(QLineEdit, 'linkedGallerySearch')
                    choices = dialog.findChild(QTreeView, 'linkedGalleryChoices')
                    button = dialog.findChild(QPushButton, 'linkedGalleryChoose')
                    search.setText('Gallery Beta')
                    model = choices.model()
                    self.assertEqual(1, model.rowCount())
                    choices.setCurrentIndex(model.index(0, 0))
                    button.click()
                    select.assert_called_with(child_id)
                    self.assertIs(window.settings, window.tabs.currentWidget())
                    self.assertTrue(dialog.isVisible())
                    dialog.reject()
                    self.assertIsNone(photos._gallery_picker)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_read_only_picker_keeps_the_gallery_through_upload_authorization(self) -> None:
        """Select an exact upload target from an existing read-only website.

        Returns:
            None: The real Qt picker requests one browser grant, rejects a
                different account and sets the original gallery on success.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example'
            account = FIXTURE_ADMIN_ID
            row = LinkedGallery(17, None, 'Fixture gallery')
            browse = mock.create_autospec(LinkingSession, instance=True)
            browse.available.return_value = True
            browse.can_list_galleries.return_value = True
            browse.can_upload.return_value = False
            browse.approved_scope.return_value = GALLERIES_SCOPE
            foreign = mock.create_autospec(LinkingSession, instance=True)
            foreign.can_upload.return_value = True
            foreign.identity.return_value = LinkedIdentity(account + 1, 'Different account')
            upload = mock.create_autospec(LinkingSession, instance=True)
            upload.available.return_value = True
            upload.can_list_galleries.return_value = True
            upload.can_upload.return_value = True
            upload.approved_scope.return_value = UPLOAD_SCOPE
            upload.identity.return_value = LinkedIdentity(account, 'Original account')
            attempts = mock.Mock()
            attempts.push_request.return_value.authorization_url = issuer + '/approve'
            attempts.wait_for_callback.return_value = 'approved'
            attempts.requests_offline_access.return_value = False
            attempts.exchange_once.side_effect = (foreign, upload)
            target = LinkedUploadTarget(upload, issuer, account, row.gallery_id, row.title)
            select = mock.Mock()
            connections = ConnectionActions(select, mock.Mock(), lambda: None, lambda: None)
            window = QtWindow(profile, MAIN.APP_VERSION, '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                window.show_page('watcher')
                with (
                    mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=()),
                    mock.patch('uploader.photos.qt.link_management.LinkingAttempt', return_value=attempts),
                    mock.patch('uploader.photos.qt.link_management.desktop_upload_vault', return_value=None),
                    mock.patch('uploader.photos.qt.link_management.read_gallery_tree', return_value=(row,)),
                    mock.patch('uploader.photos.qt.link_management.webbrowser.open', return_value=True) as browser,
                    mock.patch('uploader.photos.qt.link_management.remember_desktop_transient_link'),
                    mock.patch('uploader.photos.qt.link_management.verify_linked_upload_target', return_value=target) as verify,
                    mock.patch.object(QMessageBox, 'question') as question,
                ):
                    path = photos_account_tree_path(profile, issuer, account)
                    photos._receive_catalogue(LinkedPhotos(
                        browse, issuer, account, (row,), load_photos_tree_preferences(path),
                    ))
                    self.wait_for(lambda: not photos._load.busy())
                    for variant, size in (
                        ('desktop', (window.width(), window.height())),
                        ('narrow', QT_WINDOW_MINIMUM),
                    ):
                        window.resize(*size)
                        window._link_choose.click()
                        picker = photos._gallery_picker
                        assert picker is not None
                        choose = picker.findChild(QPushButton, 'linkedGalleryChoose')
                        assert choose is not None
                        self.wait_for(choose.isVisible)
                        self.assertTrue(choose.isEnabled())
                        self.assertEqual(tr(photos.language, 'linking_use_for_upload'), choose.text())
                        self.assertTrue(picker.rect().contains(choose.geometry()))
                        artifact_dir = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
                        if artifact_dir:
                            artifacts = Path(artifact_dir)
                            artifacts.mkdir(parents=True, exist_ok=True)
                            self.assertTrue(picker.grab().save(str(
                                artifacts / f'linked-gallery-upload-{variant}.png',
                            )))
                        if variant == 'desktop':
                            choose.click()
                            self.wait_for(lambda: not photos._load.busy())
                            self.assertIs(photos._session, browse)
                            foreign.close.assert_called_once_with()
                            verify.assert_not_called()
                            select.assert_not_called()
                            picker.reject()
                        else:
                            browser.reset_mock()
                            choose.click()
                            self.wait_for(lambda: photos._session is upload and not photos._load.busy())
                            browser.assert_called_once_with(issuer + '/approve')
                    verify.assert_called_once_with(upload, issuer, account, UPLOAD_SCOPE, row.gallery_id, mock.ANY)
                    select.assert_called_once_with(target)
                    question.assert_not_called()
                    self.assertIsNone(photos._gallery_picker)
                    self.assertEqual(row.gallery_id, photos._gallery_id)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_gallery_picker_recovery_cancel_and_observation_do_not_select_or_upload(self) -> None:
        """Use the real picker for bounded uncertain-source observation only.

        Returns:
            None: Cancel makes no owner call; observation uses the exact current
                target and never changes selection or resends the source.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer, account_id, gallery_id = 'https://gallery.example', 17, 29
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_list_galleries.return_value = True
            session.can_upload.return_value = True
            target = LinkedUploadTarget(session, issuer, account_id, gallery_id, 'Gallery Alpha')
            select = mock.Mock()
            probe = mock.Mock(return_value=('unknown', 'exact-journal-marker'))
            is_current = mock.Mock(return_value=True)
            review = mock.Mock(return_value='exact-journal-marker')
            transfer = [False]
            connections = ConnectionActions(
                select, mock.Mock(), mock.Mock(), lambda: target,
                recovery=LinkedRecoveryActions(probe, is_current, review),
            )
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                path = photos_account_tree_path(profile, issuer, account_id)
                photos._receive_catalogue(LinkedPhotos(
                    session, issuer, account_id,
                    (LinkedGallery(gallery_id, None, target.title),),
                    load_photos_tree_preferences(path),
                ))
                photos.open_gallery_picker()
                dialog = photos._gallery_picker
                self.assertIsNotNone(dialog)
                check = dialog.findChild(QPushButton, 'linkedRecoveryCheck')
                self.assertIsNotNone(check)
                self.assertTrue(check.isVisible())
                photos.transfer_busy = lambda: transfer[0]
                with mock.patch(
                    'uploader.photos.qt.actions.QInputDialog.getInt',
                    return_value=(0, False),
                ) as prompt:
                    check.click()
                    prompt.assert_called_once()
                probe.assert_not_called()
                review.assert_not_called()

                def accept_after_transfer_starts(
                    parent: QDialog, title: str, label: str, *,
                    value: int, minValue: int, maxValue: int,
                ) -> tuple[int, bool]:
                    """Expose a transfer admission during the native size prompt.

                    Args:
                        parent (QDialog): Current picker passed to the prompt.
                        title (str): Localized prompt title, unused.
                        label (str): Localized size guidance, unused.
                        value (int): Initial prompt value.
                        minValue (int): Bounded minimum accepted size.
                        maxValue (int): Bounded maximum accepted size.
                    Returns:
                        tuple[int, bool]: One accepted test size after the fence moves.
                    """
                    del parent, title, label, value, minValue, maxValue
                    transfer[0] = True
                    return RECOVERY_FIXTURE_FILE_SIZE_BYTES, True

                with mock.patch(
                    'uploader.photos.qt.actions.QInputDialog.getInt',
                    side_effect=accept_after_transfer_starts,
                ):
                    check.click()
                self.assertTrue(transfer[0])
                probe.assert_not_called()
                transfer[0] = False
                with mock.patch(
                    'uploader.photos.qt.actions.QInputDialog.getInt',
                    return_value=(RECOVERY_FIXTURE_FILE_SIZE_BYTES, True),
                ):
                    check.click()
                self.wait_for(lambda: (
                    not photos.busy()
                    and 'observation is unknown' in photos._gallery_picker_feedback.text()
                ))
                probe.assert_called_once_with(target, RECOVERY_FIXTURE_FILE_SIZE_BYTES)
                is_current.assert_called_with(target, 'exact-journal-marker')
                review.assert_not_called()
                select.assert_not_called()
                self.assertIs(target, connections.active())
                self.assertEqual(gallery_id, target.gallery_id)
            finally:
                self.exit_window_and_drain_profile(window)

    def test_gallery_picker_review_requires_default_no_then_exact_marker_confirmation(self) -> None:
        """Record only explicit review of the still-current linked marker.

        Returns:
            None: No leaves the marker untouched; Yes records that exact marker
                while retaining the original upload as unresolved and unsent.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer, account_id, gallery_id = 'https://gallery.example', 17, 29
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_list_galleries.return_value = True
            session.can_upload.return_value = True
            target = LinkedUploadTarget(session, issuer, account_id, gallery_id, 'Gallery Alpha')
            select = mock.Mock()
            probe = mock.Mock()
            marker = 'exact-uncertain-journal-marker'
            review = mock.Mock(side_effect=lambda _target, value: marker if value in (None, marker) else None)
            is_current = mock.Mock(return_value=True)
            connections = ConnectionActions(
                select, mock.Mock(), mock.Mock(), lambda: target,
                recovery=LinkedRecoveryActions(probe, is_current, review),
            )
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                path = photos_account_tree_path(profile, issuer, account_id)
                photos._receive_catalogue(LinkedPhotos(
                    session, issuer, account_id,
                    (LinkedGallery(gallery_id, None, target.title),),
                    load_photos_tree_preferences(path),
                ))
                photos.open_gallery_picker()
                dialog = photos._gallery_picker
                self.assertIsNotNone(dialog)
                review_button = dialog.findChild(QPushButton, 'linkedRecoveryReview')
                self.assertIsNotNone(review_button)

                with mock.patch.object(
                    QMessageBox, 'question', return_value=QMessageBox.StandardButton.No,
                ) as confirm:
                    review_button.click()
                self.assertEqual(
                    QMessageBox.StandardButton.No, confirm.call_args.args[-1],
                )
                self.assertEqual([mock.call(target, None)], review.call_args_list)

                with mock.patch.object(
                    QMessageBox, 'question', return_value=QMessageBox.StandardButton.Yes,
                ) as confirm:
                    review_button.click()
                self.assertEqual(
                    QMessageBox.StandardButton.No, confirm.call_args.args[-1],
                )
                self.assertEqual(
                    [mock.call(target, None), mock.call(target, None), mock.call(target, marker)],
                    review.call_args_list,
                )
                is_current.assert_not_called()
                self.assertIn('original remains uncertain', photos._gallery_picker_feedback.text())
                self.assertIs(target, connections.active())
                self.assertEqual(gallery_id, target.gallery_id)
                probe.assert_not_called()
                select.assert_not_called()
            finally:
                self.exit_window_and_drain_profile(window)

    def test_gallery_picker_recovery_refuses_a_target_replaced_while_open(self) -> None:
        """Block both recovery actions after the selected writer target changes.

        Returns:
            None: A chooser retaining the earlier target cannot probe or review
                its journal once another gallery becomes authoritative.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer, account_id = 'https://gallery.example', 17
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_list_galleries.return_value = True
            session.can_upload.return_value = True
            original = LinkedUploadTarget(session, issuer, account_id, 29, 'Gallery Alpha')
            replacement = LinkedUploadTarget(session, issuer, account_id, 30, 'Gallery Beta')
            active_target = [original]
            probe, is_current, review = mock.Mock(), mock.Mock(return_value=True), mock.Mock()
            select = mock.Mock()
            connections = ConnectionActions(
                select, mock.Mock(), mock.Mock(), lambda: active_target[0],
                recovery=LinkedRecoveryActions(probe, is_current, review),
            )
            window = QtWindow(profile, '1.7.1', '', 500, False, connections=connections)
            photos = window.photos
            try:
                window.show()
                path = photos_account_tree_path(profile, issuer, account_id)
                photos._receive_catalogue(LinkedPhotos(
                    session, issuer, account_id,
                    (LinkedGallery(29, None, original.title),),
                    load_photos_tree_preferences(path),
                ))
                photos.open_gallery_picker()
                dialog = photos._gallery_picker
                self.assertIsNotNone(dialog)
                check = dialog.findChild(QPushButton, 'linkedRecoveryCheck')
                review_button = dialog.findChild(QPushButton, 'linkedRecoveryReview')
                active_target[0] = replacement
                with (
                    mock.patch('uploader.photos.qt.actions.QInputDialog.getInt') as prompt,
                    mock.patch.object(QMessageBox, 'question') as confirm,
                ):
                    check.click()
                    review_button.click()
                prompt.assert_not_called()
                confirm.assert_not_called()
                probe.assert_not_called()
                is_current.assert_not_called()
                review.assert_not_called()
                select.assert_not_called()
                self.assertIs(replacement, connections.active())
            finally:
                self.exit_window_and_drain_profile(window)

    def test_viewport_reuses_decoded_frames_without_retaining_old_scene_slots(self) -> None:
        """Replay a warm viewport through the real retained Qt scene.

        Returns:
            None: Reuses decoded data and withdraws QML URLs before retiring slots.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            photo = profile / "synthetic.jpg"
            with Image.new("RGB", (144, 108), "green") as fixture:
                fixture.save(photo)
            window = QtWindow(profile, "1.7.1", "", 500, False)
            photos = window.photos
            provider = photos.textures
            discard = provider.discard
            retired: list[str] = []
            dangling: list[str] = []
            warnings: list[str] = []

            def observe_retirement(key: str) -> None:
                """Record any advertised source at the actual provider retirement.

                Args:
                    key (str): Current logical provider key about to be retired.
                Returns:
                    None: Records the ordering and releases the real provider slot.
                """
                retired.append(key)
                if f"image://photos/{key}" in photos.model.texture_urls.values():
                    dangling.append(key)
                discard(key)

            def observe_warnings(messages: list[QQmlError]) -> None:
                """Retain an image-provider failure from the native Qt Quick engine.

                Args:
                    messages (list[QQmlError]): QML diagnostics from this fixture.
                Returns:
                    None: Collects only local thumbnail lookup failures.
                """
                for message in messages:
                    text = message.description()
                    if "Failed to get image from provider: image://photos/tile/" in text:
                        warnings.append(text)

            photos.quick.engine().warnings.connect(observe_warnings)
            with mock.patch.object(provider, 'discard', side_effect=observe_retirement):
                try:
                    window.show()
                    # One hundred logical entries span multiple viewport positions.
                    photos.open_files((photo,) * 100)
                    self.wait_for(lambda: bool(photos.model.texture_urls))
                    first = photos._wanted[0]
                    self.wait_for(lambda: first in photos.model.texture_urls)
                    key = photos.model.texture_urls[first].removeprefix("image://photos/")
                    self.assertFalse(provider.requestImage(key, QSize(), QSize()).isNull())
                    retained = photos._retained[first][0]
                    photos.scrollTo.emit(90)
                    self.wait_for(lambda: first not in photos.model.texture_urls)
                    self.assertIn(key, retired)
                    self.assertTrue(provider.requestImage(key, QSize(), QSize()).isNull())
                    self.assertIs(retained, photos._retained[first][0])
                    photos.scrollTo.emit(0)
                    self.wait_for(lambda: first in photos.model.texture_urls)
                    self.assertFalse(provider.requestImage(key, QSize(), QSize()).isNull())
                    self.assertIs(retained, photos._retained[first][0])
                    photos.refresh()
                    self.assertNotIn(first, photos._retained)
                    self.assertTrue(provider.requestImage(key, QSize(), QSize()).isNull())
                    self.assertEqual([], dangling)
                    self.assertEqual([], warnings)
                finally:
                    self.exit_window_and_drain_profile(window)

    def test_warm_viewport_texture_changes_coalesce_only_contiguous_rows(self) -> None:
        """Verify a warm batch reports its exact changes through Qt model roles.

        Returns:
            None: Adjacent changes share one notification. Unchanged rows and
                unknown IDs never emit a notification.
        """
        model = PhotoListModel()
        source = Path("fixture.jpg")
        model.replace(tuple(PhotoRow(identity, source.name, source) for identity in range(4)))
        model.texture(2, "unchanged")
        ranges: list[tuple[int, int, list[int]]] = []

        def observe(first: QModelIndex, last: QModelIndex, roles: list[int]) -> None:
            """Keep the exact model range consumed by a Qt Quick delegate.

            Args:
                first (QModelIndex): First affected row of the role update.
                last (QModelIndex): Last affected row, inclusive.
                roles (list[int]): Qt role identifiers changed by this event.
            Returns:
                None: Appends the notification to the assertion input.
            """
            ranges.append((first.row(), last.row(), roles))

        model.dataChanged.connect(observe)
        model.update_textures({3: "last", 1: "second", 2: "unchanged", 0: "first", 99: "foreign"})
        self.assertEqual([(0, 1), (3, 3)], [(first, last) for first, last, _roles in ranges])
        self.assertEqual(ranges[0][2], ranges[1][2])
        model.update_textures({1: "second", 0: "first"})
        self.assertEqual({0: "first", 1: "second", 2: "unchanged", 3: "last"}, model.texture_urls)
        self.assertEqual(2, len(ranges))

    def test_thumbnail_proof_must_still_hold_after_qt_decode(self) -> None:
        """Reject a revoked proof before the decoded pixels can enter Qt.

        Returns:
            None: Delivers only an authorized body-free publication to the GUI.
        """
        buffer = BytesIO()
        with Image.new("RGB", (144, 108), "blue") as fixture:
            fixture.save(buffer, format="PNG")
        session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
        photo = LinkedPhoto(11, "Synthetic thumbnail")
        row = PhotoRow(photo.image_id, photo.title, photo)
        witness = ThumbnailBatchWitness(
            session, "synthetic", 9, photo, "public", ('"fixture"', time.monotonic()), None, 0,
        )
        publication = ThumbnailPublication(
            witness, photo, "ok", buffer.getvalue(), "image/png", '"fixture"', True,
        )

        def deliver(
            _gallery: int, _photos: tuple[LinkedPhoto, ...],
            publish: Callable[[ThumbnailPublication, MediaReadTimings, Callable[[], None]], None],
            _cancelled: Event, *, active_photos: Callable[[tuple[int, ...]], None] | None = None,
        ) -> None:
            """Release a fixture result at the shared publication boundary.

            Args:
                _gallery (int): Fixture gallery ID.
                _photos (tuple[LinkedPhoto, ...]): Current exact request rows.
                publish (Callable[[ThumbnailPublication, MediaReadTimings, Callable[[], None]], None]):
                    Decoder callback for the complete result and active check.
                _cancelled (Event): Current request's existing cancellation flag.
                active_photos (Callable[[tuple[int, ...]], None] | None): Optional
                    thumbnail activity observer outside this proof fixture.
            Returns:
                None: Publishes one result under the mocked authorization state.
            """
            del active_photos
            publish(publication, MediaReadTimings(), lambda: None)

        session.media_thumbnails.side_effect = deliver
        values: list[PhotoFrame | ThumbnailActivity | ThumbnailGroup] = []
        session.thumbnail_publication_current.return_value = False
        with self.assertRaises(LinkingThumbnailProofChanged):
            stream_thumbnails((row,), session, 9, Event(), values.append)
        self.assertEqual([
            ThumbnailActivity((row.identity,)), ThumbnailActivity(()),
        ], values)
        values.clear()
        session.thumbnail_publication_current.return_value = True
        stream_thumbnails((row,), session, 9, Event(), values.append)
        self.assertEqual(ThumbnailActivity((row.identity,)), values[0])
        self.assertIsInstance(values[1], PhotoFrame)
        self.assertIsNone(values[1].publication.body)


class QtWidePhotosViewportTests(_NativeQtAppFixture):
    """Qualify the large native photo surface in its own bounded Qt process."""

    def test_viewport_return_admits_rows_departed_during_an_overlapping_group(self) -> None:
        """Re-admit thumbnails discarded while an overlapping viewport was active.

        Returns:
            None: A late group completion cannot strand formerly visible rows.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            source = profile / 'synthetic.jpg'
            # Four identities allow one overlapping row and one entirely new tile.
            rows = tuple(PhotoRow(identity, str(identity), source) for identity in range(4))
            window = QtWindow(profile, '2.0.0', '', 500, False)
            photos = window.photos
            photos._photos_active = True
            photos.model.replace(rows)
            try:
                with mock.patch.object(photos._thumbnails, 'submit'):
                    photos._requested = (0, 3)
                    photos._apply_viewport()
                    self.assertEqual((0, 1, 2), photos._group)
                    photos._requested = (2, 4)
                    photos._apply_viewport()
                    self.assertEqual((0, 1, 2), photos._group)
                    image = QImage(photos.tileWidth, photos.tileHeight, QImage.Format.Format_RGB32)
                    image.fill(QColor(Qt.GlobalColor.green))
                    photos._receive_thumbnail(PhotoFrame(rows[2], image, image.size()))
                    photos._group_finished('')
                    self.assertEqual((3,), photos._group)
                    photos._requested = (0, 3)
                    photos._apply_viewport()
                    self.assertEqual((0, 1), photos._group)
                    self.assertEqual({2}, set(photos.model.texture_urls))
            finally:
                self.exit_window_and_drain_profile(window)

    def test_expired_thumbnail_proofs_renew_only_the_visible_page(self) -> None:
        """Recover native thumbnails after a fresh page renews their exact proofs.

        Returns:
            None: Keeps a confirmed tile and selection, retries the renewed row,
                and never requests a photograph absent from the new proof page.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            session.can_read_media.return_value = True
            session.thumbnail_publication_current.return_value = True
            gallery = 1
            timestamp = time.monotonic()
            expired = timestamp - 2 * MEDIA_THUMBNAIL_MEMORY_FRESH_SECONDS
            visible = LinkedPhoto(44, 'Displayed', thumbnail_etag='"displayed"',
                                  thumbnail_verified_at=timestamp, cache_eligible=True)
            gone = LinkedPhoto(43, 'Removed', thumbnail_verified_at=expired, cache_eligible=True)
            missing = LinkedPhoto(42, 'Missing raster', thumbnail_etag='"missing"',
                                  thumbnail_verified_at=expired, cache_eligible=True)
            renewed = replace(missing, thumbnail_verified_at=timestamp)
            session.media_page.return_value = LinkedMediaPage(gallery, None, (renewed, visible), None)
            rows = tuple(PhotoRow(photo.image_id, photo.title, photo)
                         for photo in (visible, gone, missing))
            buffer = BytesIO()
            with Image.new('RGB', (144, 108), 'blue') as fixture:
                fixture.save(buffer, format='PNG')
            body = buffer.getvalue()

            def deliver(
                gallery_id: int, descriptors: tuple[LinkedPhoto, ...],
                publish: Callable[[ThumbnailPublication, MediaReadTimings, Callable[[], None]], None],
                _cancelled: Event, *, active_photos: Callable[[tuple[int, ...]], None] | None = None,
            ) -> None:
                """Simulate the shared session's typed refusal for an old descriptor.

                Args:
                    gallery_id (int): Exact gallery used for this fixture.
                    descriptors (tuple[LinkedPhoto, ...]): Current visible read order.
                    publish (Callable[[ThumbnailPublication, MediaReadTimings, Callable[[], None]], None]):
                        Worker callback for a verified encoded thumbnail.
                    _cancelled (Event): Existing cancellation fence for this group.
                    active_photos (Callable[[tuple[int, ...]], None] | None): Optional activity receiver.
                Returns:
                    None: Publishes the available rows in order.
                Raises:
                    LinkingThumbnailProofChanged: A row still uses expired evidence.
                """
                for photo in descriptors:
                    if photo.thumbnail_verified_at == expired:
                        raise LinkingThumbnailProofChanged('Synthetic expired proof.')
                    if active_photos is not None:
                        active_photos((photo.image_id,))
                    witness = ThumbnailBatchWitness(
                        session, 'synthetic', gallery_id, photo, 'public',
                        (photo.thumbnail_etag, photo.thumbnail_verified_at), None, 0,
                    )
                    publish(ThumbnailPublication(
                        witness, photo, 'ok', body, 'image/png', photo.thumbnail_etag, True,
                    ), MediaReadTimings(), lambda: None)

            session.media_thumbnails.side_effect = deliver
            window = QtWindow(profile, '2.0.0', '', 500, False)
            photos = window.photos
            resets: list[bool] = []
            try:
                window.show()
                photos._session = session
                photos._identity = ('https://gallery.example.test/', 1)
                photos._gallery_id = gallery
                photos._sync_connection_state()
                photos._install_catalogue(rows)
                photos.model.select({visible.image_id})
                photos.model.modelReset.connect(lambda: resets.append(True))
                self.wait_for(lambda: set(photos.model.texture_urls) == {42, 44}
                              and not photos._thumbnails.busy())
                self.assertEqual([], resets)
                self.assertEqual({44}, photos.model.selected)
                self.assertEqual({43}, photos._attempted)
                self.assertEqual(renewed, photos.model.rows[2].source)
                self.assertEqual(1, session.media_page.call_count)
                self.assertEqual((gallery, 41), session.media_page.call_args.args[:2])
                self.assertEqual([(visible, gone, missing), (renewed,)], [
                    call.args[1] for call in session.media_thumbnails.call_args_list
                ])
            finally:
                self.exit_window_and_drain_profile(window)

    def test_wide_21_9_viewport_fills_all_visible_cards(self) -> None:
        """Exercise large linked viewport geometry and exact active arrow roles.

        Returns:
            None: Visible top, middle and bottom rows all receive textures.
                Rotation starts for one admitted group, shrinks per frame,
                and stops on the inactive workspace and after loading.
        """
        with tempfile.TemporaryDirectory() as folder:
            profile = Path(folder)
            issuer = 'https://gallery.example.test/'
            tree = photos_account_tree_path(profile, issuer, 1)
            gallery_id = 1
            self.assertTrue(save_gallery_card_format(
                tree.with_name(tree.stem + '.view.json'), gallery_id, '21:9',
            ))
            session = mock.create_autospec(LinkingSession, instance=True, spec_set=True)
            session.available.return_value = True
            rows = tuple(PhotoRow(index, str(index), LinkedPhoto(index, str(index)))
                         for index in range(1, WIDE_21_9_PHOTO_COUNT + 1))
            window = QtWindow(profile, '1.7.1', '', 500, False)
            photos = window.photos
            photos.quick.setFixedSize(*WIDE_21_9_VIEWPORT)
            scene = photos.quick.rootObject()
            grid = scene.findChild(QObject, 'photosGrid')
            self.assertIsNotNone(grid)
            read_first = Event()
            finish_first = Event()
            hold_cancel = Event()
            finish_cancel = Event()
            first_ids: tuple[int, ...] = ()
            image = QImage(photos.tileWidth, photos.tileHeight, QImage.Format.Format_RGB32)
            image.fill(QColor(Qt.GlobalColor.green))
            source_color = image.pixelColor(0, 0)
            artifact_directory = os.environ.get('PHP_GALLERY_QT_ARTIFACT_DIR')
            evidence = Path(artifact_directory) if artifact_directory else None
            if evidence is not None:
                evidence.mkdir(parents=True, exist_ok=True)

            def active_arrow_ids() -> set[int]:
                """Observe the actual loading artwork in the mounted Quick delegates.

                Returns:
                    set[int]: Visible arrow identities in the current model order.
                """
                result: set[int] = set()
                for tile in grid.property('contentItem').childItems():
                    if tile.objectName() != 'photoTile' or tile.property('pooled'):
                        continue
                    arrow = next((child for child in tile.childItems()
                                  if child.objectName() == 'photoThumbnailLoading'), None)
                    index = tile.property('index')
                    if arrow is not None and arrow.property('visible') and 0 <= index < len(photos.model.rows):
                        result.add(photos.model.rows[index].identity)
                return result

            def stream(
                group: tuple[PhotoRow, ...], _session: LinkingSession | None,
                _gallery_id: int | None, cancelled: Event,
                publish: Callable[[PhotoFrame | ThumbnailActivity | ThumbnailGroup], None],
            ) -> None:
                """Hold the first admitted group while the native scene renders.

                Args:
                    group (tuple[PhotoRow, ...]): Exact admitted synthetic thumbnails.
                    _session (LinkingSession | None): Fixture's read-only session.
                    _gallery_id (int | None): Fixture catalogue owner.
                    cancelled (Event): Existing request generation cancellation.
                    publish (Callable[[PhotoFrame | ThumbnailActivity | ThumbnailGroup], None]):
                        Real Qt worker receiver.
                Returns:
                    None: Publishes current synthetic pixels in the admitted order.
                """
                nonlocal first_ids
                admitted = tuple(row.identity for row in group)
                held = not first_ids
                if held:
                    first_ids = admitted
                publish(ThumbnailActivity(admitted))
                if hold_cancel.is_set() and not finish_cancel.wait(SCENE_WAIT_MS / 1000):
                    raise RuntimeError('The native fixture did not release cancelled thumbnail work.')
                if held and not read_first.wait(SCENE_WAIT_MS / 1000):
                    raise RuntimeError('The native fixture did not release the first thumbnail.')
                for index, row in enumerate(group):
                    if cancelled.is_set():
                        return
                    publish(PhotoFrame(row, image, image.size()))
                    if held and index == 0 and not finish_first.wait(SCENE_WAIT_MS / 1000):
                        raise RuntimeError('The native fixture did not release the thumbnail group.')
                publish(ThumbnailActivity(()))
                publish(ThumbnailGroup(True))

            with (mock.patch('uploader.photos.qt.media.read_gallery_photos', return_value=rows),
                  mock.patch('uploader.photos.qt.media.stream_thumbnails', side_effect=stream)):
                try:
                    window.show()
                    photos._receive_catalogue(LinkedPhotos(
                        session, issuer, 1, (LinkedGallery(gallery_id, None, 'Wide gallery'),),
                        load_photos_tree_preferences(tree),
                    ))
                    self.wait_for(lambda: bool(first_ids) and photos.model.thumbnailsLoading)
                    self.assertEqual(MEDIA_HTTP_BATCH_INITIAL_SIZE, len(first_ids))
                    self.assertEqual(set(first_ids), photos.model.loading_ids)
                    self.assertGreater(len(photos._wanted), len(first_ids))
                    heading = photos._center_toolbar
                    final_ratio = photos._format_buttons['9:16']
                    self.assertTrue(final_ratio.isVisibleTo(heading))
                    ratio_end = final_ratio.mapTo(heading, QPoint(final_ratio.width(), 0)).x()
                    gap = photos._gallery_heading_actions.x() - ratio_end
                    self.assertGreaterEqual(gap, 0)
                    # The title consumes spare width. Leave only the heading
                    # and format gutters between the two action groups.
                    self.assertLessEqual(
                        gap, heading.layout().horizontalSpacing() + photos._format_row.layout().spacing()
                        + photos._format_actions.layout().horizontalSpacing() * 2,
                    )
                    self.wait_for(lambda: scene.property('loadingAngle') > 0
                                  and active_arrow_ids() == set(first_ids))
                    if evidence is not None:
                        self.assertTrue(photos.quick.grabFramebuffer().save(
                            str(evidence / 'wide-21-9-loading.png'),
                        ))
                    read_first.set()
                    self.wait_for(lambda: first_ids[0] in photos.model.texture_urls)
                    self.assertEqual(set(first_ids[1:]), photos.model.loading_ids)
                    self.wait_for(lambda: active_arrow_ids() == set(first_ids[1:]))
                    finish_first.set()

                    self.wait_for(lambda: float(grid.property('contentHeight')) > float(grid.property('height')))
                    visible_order = tuple(row.identity for row in photos.model.rows)
                    self.assertCountEqual((row.identity for row in rows), visible_order)
                    stride = float(grid.property('cellHeight'))
                    columns = floor(float(grid.property('width')) / float(grid.property('cellWidth')))
                    self.assertEqual(WIDE_21_9_COLUMNS, columns)
                    height = float(grid.property('height'))
                    travel = float(grid.property('contentHeight')) - height
                    screenshot = QImage()
                    for position in (0.0, travel / 2, travel):  # Top, midpoint and end.
                        origin = float(grid.property('originY'))
                        self.assertTrue(grid.setProperty('contentY', origin + position))
                        self.wait_for(lambda: not photos._viewport_timer.isActive() and not photos._thumbnails.busy())
                        offset = float(grid.property('contentY')) - float(grid.property('originY'))
                        # A native view can align the requested offset to the nearest logical pixel.
                        self.assertAlmostEqual(position, offset, delta=1.0)
                        first = floor(offset / stride) * columns
                        after = ceil((offset + height) / stride) * columns
                        visible = set(visible_order[first:after])
                        # The last row can be incomplete and the first can be clipped.
                        self.assertGreaterEqual(len(visible), columns * (floor(height / stride) - 1))
                        rendered = set(photos.model.texture_urls)
                        self.assertEqual(visible, rendered, (
                            f'offset={offset}; requested={photos._requested}; '
                            f'missing={len(visible - rendered)}; departed={len(rendered - visible)}'
                        ))
                        self.assertFalse(photos.model.thumbnailsLoading)
                        # Check every card center inside the clip against the
                        # fixture raster after the scene paints its current page.
                        cell_width = float(grid.property('cellWidth'))
                        left = float(grid.property('x'))
                        top = float(grid.property('y'))
                        centers = tuple(
                            (left + index % columns * cell_width + photos.tileWidth / 2,
                             top + index // columns * stride - offset + photos.tileHeight / 2)
                            for index in range(first, min(after, len(visible_order)))
                            if 0 <= index // columns * stride - offset + photos.tileHeight / 2 < height
                        )
                        self.assertTrue(centers)
                        sampled_colors: tuple[str, ...] = ()

                        def visible_cards_painted() -> bool:
                            """Read the current frame and verify all visible photo centers.

                            Returns:
                                bool: The latest actual frame contains each current card.
                            """
                            nonlocal screenshot, sampled_colors
                            screenshot = photos.quick.grabFramebuffer()
                            if screenshot.isNull():
                                return False
                            horizontal_scale = screenshot.width() / photos.quick.width()
                            vertical_scale = screenshot.height() / photos.quick.height()
                            sampled_colors = tuple(
                                screenshot.pixelColor(int(x * horizontal_scale), int(y * vertical_scale)).name()
                                for x, y in centers
                            )
                            return all(color == source_color.name() for color in sampled_colors)

                        try:
                            self.wait_for(visible_cards_painted)
                        except AssertionError:
                            if evidence is not None and not screenshot.isNull():
                                screenshot.save(str(evidence / 'wide-21-9-paint-failure.png'))
                            tiles = [tile for tile in grid.property('contentItem').childItems()
                                     if tile.objectName() == 'photoTile' and not tile.property('pooled')]
                            first_row = []
                            for tile in tiles[:columns]:
                                raster = tile.findChild(QObject, 'photoThumbnail')
                                first_row.append((tile.property('index'), tile.property('y'),
                                                  None if raster is None else raster.property('status')))
                            self.fail(
                                f'Wide frame did not paint its cards at offset {offset}; '
                                f'grid={grid.property("width")}×{height}; assigned={len(rendered)}; '
                                f'mounted={len(tiles)}; first mounted (index, y, status)={first_row}; '
                                f'expected={source_color.name()}; first samples={sampled_colors[:columns]}.',
                            )
                    if evidence is not None:
                        self.assertTrue(screenshot.save(str(evidence / 'wide-21-9-bottom.png')))
                    hold_cancel.set()
                    grid.setProperty('contentY', float(grid.property('originY')))
                    self.wait_for(lambda: photos.model.thumbnailsLoading)
                    window.show_page('activity')
                    self.assertFalse(photos.model.thumbnailsLoading)
                finally:
                    read_first.set()
                    finish_first.set()
                    finish_cancel.set()
                    self.exit_window_and_drain_profile(window)
