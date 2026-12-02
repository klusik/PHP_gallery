# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_capture_preferences.py
# Module Type: Native Qt capture preference regression
# Purpose: Keep first-open preference reads off the Qt GUI thread.
# Responsibilities: Verify read admission, current-view fencing and safe defaults.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Exercise Qt capture's verified first-open preference path."""

import errno
import os
from pathlib import Path
import queue
import sys
import tempfile
from threading import Event
import time
from typing import Callable
import unittest
from unittest.mock import MagicMock, patch

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

try:
    from PySide6.QtCore import QEvent, QSignalBlocker, QTimer
    from PySide6.QtWidgets import QApplication
    from native_qt_fixture import NativeQtTestCase
    from uploader.flight_jobs import FlightPreferences
    from uploader.flight_report_translations import recovery_text
    from uploader.qt_capture import QtCapture
    from uploader.qt_theme import apply_qt_theme
    from uploader.watcher.capture_session import CaptureStatus
except (ImportError, OSError):
    if os.environ.get('PHP_GALLERY_REQUIRE_QT') == '1':
        raise
    QApplication = None
    NativeQtTestCase = unittest.TestCase
    FlightPreferences = None
    recovery_text = None
    QtCapture = None
    QSignalBlocker = None
    QTimer = None
    QEvent = None

# Purpose: Bound held preference I/O and native Qt event-loop observations.
# Type: float. Units: seconds. Scope: one preference startup test.
# Consumers: QtCapturePreferenceStartupTests._wait_for.
# Rationale: Five seconds covers hosted worker scheduling without holding UI state.
PREFERENCE_STARTUP_WAIT_SECONDS = 5.0
# Purpose: Yield between native event-loop observations without busy polling.
# Type: float. Units: seconds. Scope: one preference startup test.
# Consumers: QtCapturePreferenceStartupTests._wait_for.
# Rationale: Five milliseconds is short enough for the deterministic barriers.
PREFERENCE_STARTUP_POLL_SECONDS = 0.005


@unittest.skipIf(
    QApplication is None and os.environ.get('PHP_GALLERY_REQUIRE_QT') != '1',
    'Optional Qt source dependencies are absent.',
)
class QtCapturePreferenceStartupTests(NativeQtTestCase):
    """Verify async preference loading cannot authorize provisional settings."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create the native application for isolated capture views.

        Returns:
            None: Each test creates and closes only its own QtCapture widget.
        """
        if QApplication is None:
            raise AssertionError('The hosted Qt dependencies are unavailable.')
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        cls.application.setQuitOnLastWindowClosed(False)
        apply_qt_theme(cls.application)

    def test_saved_preferences_load_off_gui_and_gate_edits(self) -> None:
        """Keep the GUI live and edits disabled until exact saved state arrives.

        Returns:
            None: The exact snapshot becomes active after release; provisional
                defaults cannot be persisted while the provider read is held.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            entered = Event()
            release = Event()
            returned = Event()
            observed_roots: list[Path] = []
            accepted = FlightPreferences(recording=False, reports=False, languages=())

            def held_load(workspace: Path) -> FlightPreferences:
                """Hold the saved preferences provider until GUI checks finish.

                Args:
                    workspace (Path): Exact workspace captured by QtCapture.

                Returns:
                    FlightPreferences: Current persisted fixture snapshot.
                """
                observed_roots.append(workspace)
                entered.set()
                if not release.wait(PREFERENCE_STARTUP_WAIT_SECONDS):
                    raise AssertionError('Held preference read was not released.')
                returned.set()
                return accepted

            commands = self._commands()
            with patch.object(FlightPreferences, 'load', side_effect=held_load):
                capture = QtCapture(
                    commands, root, lambda: False, lambda message: message,
                    lambda: None,
                )
                self.addCleanup(self._close_capture, capture)
                self.addCleanup(release.set)
                self.assertTrue(entered.wait(PREFERENCE_STARTUP_WAIT_SECONDS))
                self.assertFalse(capture._preferences_verified)
                self.assertFalse(capture.record.isEnabled())
                self.assertFalse(capture.reports.isEnabled())

                with QSignalBlocker(capture.record):
                    capture.record.setChecked(False)
                capture._save_preferences(False)
                commands.set_preferences.assert_not_called()

                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self._wait_for(heartbeat.is_set, 'Qt heartbeat did not run.')
                release.set()
                self._wait_for(
                    lambda: capture._preferences_verified,
                    'The exact preference snapshot was not accepted.',
                )
                self.assertTrue(returned.is_set())
                self.assertEqual([root], observed_roots)
                self.assertEqual(accepted, capture._preferences)
                self.assertFalse(capture.record.isChecked())
                self.assertFalse(capture.reports.isChecked())
                self.assertTrue(capture.record.isEnabled())

    def test_closed_read_cannot_replace_new_views_verified_snapshot(self) -> None:
        """Discard an old read after close and preserve injected fast-path state.

        Returns:
            None: A closed first owner cannot change the replacement view, whose
                verified startup snapshot requires no additional disk read.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            entered = Event()
            release = Event()
            returned = Event()
            stale = FlightPreferences(recording=True)
            current = FlightPreferences(recording=False, reports=False, languages=())

            def held_load(_workspace: Path) -> FlightPreferences:
                """Return stale preferences only after the original view closes.

                Args:
                    _workspace (Path): Original capture workspace.

                Returns:
                    FlightPreferences: Stale snapshot for the retired view.
                """
                entered.set()
                if not release.wait(PREFERENCE_STARTUP_WAIT_SECONDS):
                    raise AssertionError('Held preference read was not released.')
                returned.set()
                return stale

            with patch.object(FlightPreferences, 'load', side_effect=held_load) as load:
                original = QtCapture(
                    self._commands(), root, lambda: False, lambda message: message,
                    lambda: None,
                )
                self.addCleanup(self._close_capture, original)
                self.addCleanup(release.set)
                self.assertTrue(entered.wait(PREFERENCE_STARTUP_WAIT_SECONDS))
                original.close_view()

                replacement = QtCapture(
                    self._commands(), root, lambda: False, lambda message: message,
                    lambda: None, preferences=current,
                )
                self.addCleanup(self._close_capture, replacement)
                self.assertTrue(replacement._preferences_verified)
                self.assertEqual(current, replacement._preferences)
                self.assertEqual(1, load.call_count)

                release.set()
                self._wait_for(returned.is_set, 'Retired read did not return.')
                self.application.processEvents()
                self.assertFalse(original._preferences_verified)
                self.assertEqual(current, replacement._preferences)
                self.assertFalse(replacement.record.isChecked())

    def test_first_use_defaults_are_verified_asynchronously(self) -> None:
        """Use legacy first-use defaults only after the file read completes.

        Returns:
            None: Missing preferences yield the genuine defaults on the worker
                lane before preference controls become available.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            capture = QtCapture(
                self._commands(), root, lambda: False, lambda message: message,
                lambda: None,
            )
            self.addCleanup(self._close_capture, capture)
            self.assertFalse(capture._preferences_verified)
            self._wait_for(
                lambda: capture._preferences_verified,
                'First-use preferences were not accepted.',
            )
            self.assertEqual(FlightPreferences(), capture._preferences)
            self.assertTrue(capture.record.isChecked())
            self.assertTrue(capture.record.isEnabled())

    def test_transient_preferences_read_retries_once_without_write(self) -> None:
        """Retry one recognized interruption and retain the saved choices.

        Returns:
            None: One transient read recovers automatically without blocking Qt
                or writing a changed recording/report preference.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            accepted = FlightPreferences(recording=False, reports=False, languages=())
            accepted.save(root)
            original_bytes = (root / 'preferences.json').read_bytes()
            attempts: list[Path] = []
            entered = Event()

            def transient_then_success(workspace: Path) -> FlightPreferences:
                """Fail once with a recognized local interruption, then recover.

                Args:
                    workspace (Path): Exact current Flight preference directory.

                Returns:
                    FlightPreferences: Exact saved choice after one retry.
                Raises:
                    ValueError: First read wraps the transient native error.
                """
                attempts.append(workspace)
                if len(attempts) == 1:
                    entered.set()
                    try:
                        raise OSError(errno.EAGAIN, 'temporary read interruption')
                    except OSError as cause:
                        raise ValueError('Flight state needs recovery.') from cause
                return accepted

            commands = self._commands()
            with patch.object(
                FlightPreferences, 'load', side_effect=transient_then_success,
            ):
                capture = QtCapture(
                    commands, root, lambda: False, lambda message: message,
                    lambda: None,
                )
                self.addCleanup(self._close_capture, capture)
                self.assertTrue(entered.wait(PREFERENCE_STARTUP_WAIT_SECONDS))
                self.assertFalse(capture.record.isEnabled())

                heartbeat = Event()
                QTimer.singleShot(0, heartbeat.set)
                self._wait_for(heartbeat.is_set, 'Qt heartbeat did not run during retry.')
                self._wait_for(
                    lambda: capture._preferences_verified,
                    'Transient preference read did not recover automatically.',
                )

            self.assertEqual([root, root], attempts)
            self.assertEqual(accepted, capture._preferences)
            self.assertFalse(capture.record.isChecked())
            self.assertFalse(capture.reports.isChecked())
            commands.set_preferences.assert_not_called()
            self.assertEqual(original_bytes, (root / 'preferences.json').read_bytes())

    def test_transient_retry_does_not_turn_disappearance_into_defaults(self) -> None:
        """Reject defaults if an observed preference file vanishes on retry.

        Returns:
            None: The retry may not convert a previously existing but unreadable
                file into verified first-use defaults.
        """
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            FlightPreferences(recording=False).save(root)
            attempts: list[Path] = []
            entered = Event()

            def transient_then_missing(workspace: Path) -> FlightPreferences:
                """Make the exact file disappear before a default-shaped retry.

                Args:
                    workspace (Path): Exact current Flight preference directory.

                Returns:
                    FlightPreferences: Provisional defaults that caller must
                        reject because the observed source disappeared.
                Raises:
                    ValueError: First read wraps a recognized transient error.
                """
                attempts.append(workspace)
                if len(attempts) == 1:
                    entered.set()
                    try:
                        raise OSError(errno.EINTR, 'temporary read interruption')
                    except OSError as cause:
                        raise ValueError('Flight state needs recovery.') from cause
                (workspace / 'preferences.json').unlink()
                return FlightPreferences()

            with patch.object(
                FlightPreferences, 'load', side_effect=transient_then_missing,
            ):
                capture = QtCapture(
                    self._commands(), root, lambda: False, lambda message: message,
                    lambda: None,
                )
                self.addCleanup(self._close_capture, capture)
                self.assertTrue(
                    entered.wait(PREFERENCE_STARTUP_WAIT_SECONDS),
                    'Initial preference read did not enter the injected provider.',
                )
                self._wait_for(
                    lambda: capture.status.text() == recovery_text(
                        capture.language, 'watch_preferences_unverified',
                    ),
                    'Vanished preference file was not reported as unverified.',
                )
            self.assertEqual([root, root], attempts)
            self.assertFalse(capture._preferences_verified)
            self.assertFalse(capture.record.isEnabled())

    def _commands(self) -> MagicMock:
        """Create the minimal read-only Watcher command surface for a panel.

        Returns:
            MagicMock: Idle snapshot owner with an independent event queue.
        """
        commands = MagicMock()
        commands.snapshot.return_value = CaptureStatus()
        commands.events = queue.Queue()
        commands.report_target.return_value = None
        return commands

    def _close_capture(self, capture: QtCapture) -> None:
        """Close and delete one capture view after its test barriers release.

        Args:
            capture (QtCapture): Test-owned capture surface and its read lanes.

        Returns:
            None: Cancels late results and dispatches native deferred deletion.
        """
        capture.close_view()
        capture.deleteLater()
        self.application.sendPostedEvents(None, QEvent.Type.DeferredDelete.value)

    def _wait_for(self, predicate: Callable[[], bool], failure: str) -> None:
        """Pump Qt until one fixture predicate succeeds or its deadline expires.

        Args:
            predicate (Callable[[], bool]): Zero-argument condition to observe.
            failure (str): Exact assertion message for an expired observation.

        Returns:
            None: Continues only after the native event loop made progress.
        Raises:
            AssertionError: The predicate did not become true before the bound.
        """
        deadline = time.monotonic() + PREFERENCE_STARTUP_WAIT_SECONDS
        while not predicate():
            self.application.processEvents()
            if time.monotonic() >= deadline:
                raise AssertionError(failure)
            time.sleep(PREFERENCE_STARTUP_POLL_SECONDS)
