# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_backend_preference_worker.py
# Module Type: Hosted Qt backend preference regression
# Purpose: Keep next-launch backend and language choices responsive.
# Responsibilities: Hold one local preference write, observe the real Qt event
#   loop and verify Later and Cancel after exact atomic readback.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise the background-owned Qt backend preference command."""

import errno
import importlib.util
import json
import os
from pathlib import Path
import tempfile
from threading import Event
import time
from typing import Callable
import unittest
from unittest import mock

QT_AVAILABLE = importlib.util.find_spec('PySide6') is not None
if QT_AVAILABLE:
    from PySide6.QtCore import QTimer
    from PySide6.QtWidgets import QApplication, QMessageBox
    from uploader import qt_settings
    from uploader.qt_settings import QtSettings

from uploader.config import LANGUAGE_FILE, load_ui_language, save_ui_language
from uploader.gui_backend import GuiBackend, load_gui_backend, save_gui_backend
from uploader.localization import configure_language, current_language

# Purpose: Bound backend preference and safe-default dialog observations.
# Type: float. Units: seconds. Scope: one isolated Qt preference regression.
# Consumers: QtBackendPreferenceWorkerTests.wait_for.
# Rationale: Fifteen seconds includes Qt startup, transient retry and teardown.
QT_BACKEND_PREFERENCE_WAIT_SECONDS = 15.0
# Purpose: Yield between Qt preference observations without a tight loop.
# Type: float. Units: seconds. Scope: one test event-loop observation turn.
# Consumers: QtBackendPreferenceWorkerTests.wait_for.
# Rationale: Ten milliseconds services native callbacks while keeping waits bounded.
QT_BACKEND_PREFERENCE_POLL_SECONDS = 0.01


class QtBackendPreferenceWorkerTests(unittest.TestCase):
    """Prove local interface preference writes stay under Qt ownership."""

    def wait_for(
        self, application: 'QApplication', predicate: Callable[[], bool], label: str,
    ) -> None:
        """Service Qt events until one bounded preference condition is true.

        Args:
            application (QApplication): Native event loop owning the settings widget.
            predicate (Callable[[], bool]): Zero-argument observable condition.
            label (str): Short condition included in a timeout failure.
        Returns:
            None: The exact event or persisted preference became observable.
        Raises:
            AssertionError: The condition did not arrive within the shared wait.
        """
        deadline = time.monotonic() + QT_BACKEND_PREFERENCE_WAIT_SECONDS
        while not predicate() and time.monotonic() < deadline:
            application.processEvents()
            time.sleep(QT_BACKEND_PREFERENCE_POLL_SECONDS)
        application.processEvents()
        if not predicate():
            raise AssertionError(f'Qt did not observe {label}.')

    def test_backend_write_is_off_gui_and_later_cancel_follow_verified_readback(self) -> None:
        """Hold one backend write while Qt remains responsive, then Cancel it.

        Returns:
            None: The saved choice appears only after readback and remains
                cancellable through the existing Later and Cancel controls.
        """
        if not QT_AVAILABLE:
            if os.environ.get('PHP_GALLERY_REQUIRE_QT') == '1':
                self.fail('Hosted backend preference qualification requires PySide6.')
            self.skipTest('Optional PySide6 runtime is unavailable.')
        application = QApplication.instance() or QApplication([])
        restart = mock.Mock()
        entered = Event()
        release = Event()
        heartbeat = Event()
        attempts: list[str] = []
        modal_warnings: list[str] = []
        original_save = qt_settings.save_gui_backend

        def held_save(profile: Path, backend: GuiBackend) -> None:
            """Hold and refuse the first exact write before the shared retry.

            Args:
                profile (Path): Isolated profile owned by this test.
                backend (GuiBackend): Exact backend captured by the UI command.
            Returns:
                None: The later retry publishes through the original atomic owner.
            Raises:
                BlockingIOError: The first attempt receives one transient refusal.
            """
            attempts.append(backend)
            if len(attempts) == 1:
                entered.set()
                if not release.wait(QT_BACKEND_PREFERENCE_WAIT_SECONDS):
                    raise TimeoutError('The fixture did not release its held preference.')
                raise BlockingIOError(
                    errno.EAGAIN, 'Fixture preference is temporarily busy.',
                )
            original_save(profile, backend)

        with tempfile.TemporaryDirectory(prefix='qt-backend-preference-') as folder:
            profile = Path(folder)
            save_gui_backend(profile, 'pyside6')
            settings = QtSettings(profile, restart)
            settings.show()
            warning_patch = mock.patch.object(
                QMessageBox, 'warning',
                side_effect=lambda *_args, **_kwargs: modal_warnings.append('warning'),
            )
            warning_patch.start()
            try:
                with mock.patch.object(
                    qt_settings, 'save_gui_backend', side_effect=held_save,
                ):
                    later_waiting = [True]
                    later_deadline = time.monotonic() + QT_BACKEND_PREFERENCE_WAIT_SECONDS
                    later_clicked = Event()

                    def choose_later() -> None:
                        """Select Later when the real restart offer is visible.

                        Returns:
                            None: Dismisses only the current restart dialog safely.
                        """
                        if not later_waiting[0]:
                            return
                        dialog = QApplication.activeModalWidget()
                        if not isinstance(dialog, QMessageBox):
                            if time.monotonic() >= later_deadline:
                                later_waiting[0] = False
                                return
                            QTimer.singleShot(10, choose_later)
                            return
                        later = next((
                            button for button in dialog.buttons()
                            if button.text() == 'Later'
                        ), None)
                        if later is None:
                            if time.monotonic() >= later_deadline:
                                later_waiting[0] = False
                                dialog.reject()
                                return
                            QTimer.singleShot(10, choose_later)
                            return
                        later_waiting[0] = False
                        later_clicked.set()
                        later.click()

                    QTimer.singleShot(0, choose_later)
                    backend_index = settings.backend.findData('tkinter')
                    if backend_index < 0:
                        raise AssertionError('The Qt backend picker omitted Legacy Tk.')
                    settings.backend.setCurrentIndex(backend_index)
                    settings.backend.activated.emit(backend_index)
                    self.wait_for(application, entered.is_set, 'the held atomic backend write')
                    self.assertEqual('pyside6', settings.requested)
                    self.assertEqual('pyside6', load_gui_backend(profile))
                    self.assertEqual(
                        {'backend': 'pyside6'},
                        json.loads((profile / 'ui-backend.json').read_text(encoding='utf-8')),
                    )
                    self.assertTrue(settings.writes_storage())
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(application, heartbeat.is_set, 'Qt heartbeat during the held write')
                    self.assertEqual('pyside6', settings.requested)
                    self.assertEqual('pyside6', load_gui_backend(profile))
                    self.assertEqual(
                        {'backend': 'pyside6'},
                        json.loads((profile / 'ui-backend.json').read_text(encoding='utf-8')),
                    )
                    self.assertFalse(settings.restart_button.isEnabled())
                    release.set()
                    self.wait_for(
                        application,
                        lambda: settings.requested == 'tkinter'
                        and load_gui_backend(profile) == 'tkinter'
                        and not settings.writes_storage(),
                        'exact backend readback and Later handoff',
                    )
                    self.assertIsNone(settings._backend_draft)
                    self.assertNotIn('backend', settings._local_preference_failures)
                    self.assertFalse(restart.called)
                    self.assertFalse(later_waiting[0])
                    self.assertTrue(later_clicked.is_set())
                    self.assertEqual(['tkinter', 'tkinter'], attempts)
                    self.assertFalse(settings.cancel_button.isHidden())

                    settings.cancel_button.click()
                    self.wait_for(
                        application,
                        lambda: settings.requested == 'pyside6'
                        and load_gui_backend(profile) == 'pyside6'
                        and not settings.writes_storage(),
                        'verified Cancel back to the active Qt backend',
                    )
                    self.assertEqual(['tkinter', 'tkinter', 'pyside6'], attempts)
                    self.assertEqual(
                        {'backend': 'pyside6'},
                        json.loads((profile / 'ui-backend.json').read_text(encoding='utf-8')),
                    )
                    self.assertTrue(settings.cancel_button.isHidden())
                    self.assertFalse(restart.called)
                    self.assertEqual([], modal_warnings)
            finally:
                release.set()
                settle_deadline = time.monotonic() + QT_BACKEND_PREFERENCE_WAIT_SECONDS
                while (settings.writes_storage()
                       and time.monotonic() < settle_deadline):
                    application.processEvents()
                    time.sleep(QT_BACKEND_PREFERENCE_POLL_SECONDS)
                workers = [
                    settings._local_preference_thread,
                    *settings._retired_local_preference_threads,
                ]
                for worker in workers:
                    if worker is not None and worker.isRunning():
                        worker.wait(int(QT_BACKEND_PREFERENCE_WAIT_SECONDS * 1000))
                application.processEvents()
                dialog = QApplication.activeModalWidget()
                if isinstance(dialog, QMessageBox):
                    dialog.reject()
                warning_patch.stop()
                settings.close()
                settings.deleteLater()
                application.processEvents()

    def test_language_write_is_held_without_changing_effective_locale(self) -> None:
        """Keep the old locale effective until one exact language save succeeds.

        Returns:
            None: One held transient refusal preserves the draft and Qt remains
                responsive until the same value is verified and Later is chosen.
                A subsequent permanent refusal retains the verified bytes and
                the later draft without opening another dialog.
        """
        if not QT_AVAILABLE:
            if os.environ.get('PHP_GALLERY_REQUIRE_QT') == '1':
                self.fail('Hosted language preference qualification requires PySide6.')
            self.skipTest('Optional PySide6 runtime is unavailable.')
        application = QApplication.instance() or QApplication([])
        prior_language = current_language()
        configure_language('en')
        restart = mock.Mock()
        entered = Event()
        release = Event()
        heartbeat = Event()
        later_clicked = Event()
        attempts: list[str] = []
        modal_warnings: list[str] = []
        original_save = qt_settings.save_ui_language

        def held_save(profile: Path, language: str) -> None:
            """Hold and refuse the first language write before shared retry.

            Args:
                profile (Path): Isolated profile owned by this test.
                language (str): Exact catalog code captured by the UI command.
            Returns:
                None: The retry publishes through the original atomic owner.
            Raises:
                BlockingIOError: The first attempt receives one transient refusal.
            """
            attempts.append(language)
            if len(attempts) == 1:
                entered.set()
                if not release.wait(QT_BACKEND_PREFERENCE_WAIT_SECONDS):
                    raise TimeoutError('The fixture did not release its held language choice.')
                raise BlockingIOError(
                    errno.EAGAIN, 'Fixture language preference is temporarily busy.',
                )
            original_save(profile, language)

        with tempfile.TemporaryDirectory(prefix='qt-language-preference-') as folder:
            profile = Path(folder)
            save_ui_language(profile, 'en')
            settings = QtSettings(profile, restart)
            settings.show()
            warning_patch = mock.patch.object(
                QMessageBox, 'warning',
                side_effect=lambda *_args, **_kwargs: modal_warnings.append('warning'),
            )
            warning_patch.start()
            later_waiting = [True]
            later_deadline = time.monotonic() + QT_BACKEND_PREFERENCE_WAIT_SECONDS
            later_timer = QTimer()
            later_timer.setInterval(10)

            def choose_later() -> None:
                """Choose Later or dismiss a missing prompt at the fixture deadline.

                Returns:
                    None: Resolves only this test's next-launch restart offer.
                """
                if not later_waiting[0]:
                    later_timer.stop()
                    return
                dialog = QApplication.activeModalWidget()
                if isinstance(dialog, QMessageBox):
                    later = next((
                        button for button in dialog.buttons()
                        if button.text() == 'Later'
                    ), None)
                    if later is not None:
                        later_waiting[0] = False
                        later_clicked.set()
                        later_timer.stop()
                        later.click()
                        return
                if time.monotonic() >= later_deadline:
                    later_waiting[0] = False
                    later_timer.stop()
                    if isinstance(dialog, QMessageBox):
                        dialog.reject()

            later_timer.timeout.connect(choose_later)
            later_timer.start()
            try:
                with mock.patch.object(
                    qt_settings, 'save_ui_language', side_effect=held_save,
                ):
                    language_index = settings.language.findData('cs')
                    if language_index < 0:
                        raise AssertionError('The Qt language picker omitted Czech.')
                    settings.language.setCurrentIndex(language_index)
                    settings.language.activated.emit(language_index)
                    self.wait_for(application, entered.is_set, 'the held atomic language write')
                    self.assertEqual('en', settings.saved_language)
                    self.assertEqual('en', load_ui_language(profile))
                    self.assertEqual('cs', settings.language.currentData())
                    self.assertTrue(settings.writes_storage())
                    self.assertEqual(
                        json.dumps({'language': 'en'}, indent=2).encode('utf-8'),
                        (profile / LANGUAGE_FILE).read_bytes(),
                    )
                    QTimer.singleShot(0, heartbeat.set)
                    self.wait_for(
                        application, heartbeat.is_set,
                        'Qt heartbeat during the held language write',
                    )
                    self.assertEqual('en', settings.saved_language)
                    self.assertEqual('en', load_ui_language(profile))
                    release.set()
                    self.wait_for(
                        application,
                        lambda: settings.saved_language == 'cs'
                        and load_ui_language(profile) == 'cs'
                        and not settings.writes_storage(),
                        'exact language readback and Later handoff',
                    )
                    self.assertIsNone(settings._language_draft)
                    self.assertEqual('en', current_language())
                    self.assertEqual(['cs', 'cs'], attempts)
                    self.assertEqual(
                        json.dumps({'language': 'cs'}, indent=2).encode('utf-8'),
                        (profile / LANGUAGE_FILE).read_bytes(),
                    )
                    self.assertTrue(later_clicked.is_set())
                    self.assertFalse(restart.called)
                    self.assertEqual([], modal_warnings)

                with mock.patch.object(
                    qt_settings, 'save_ui_language',
                    side_effect=PermissionError(errno.EACCES, 'Fixture access was refused.'),
                ) as refuse:
                    language_index = settings.language.findData('de')
                    self.assertGreaterEqual(language_index, 0)
                    settings.language.setCurrentIndex(language_index)
                    settings.language.activated.emit(language_index)
                    self.wait_for(
                        application,
                        lambda: not settings.writes_storage()
                        and 'language' in settings._local_preference_failures,
                        'the retained language draft after a permanent refusal',
                    )
                    refuse.assert_called_once_with(profile, 'de')
                    self.assertEqual('cs', settings.saved_language)
                    self.assertEqual('de', settings.language.currentData())
                    self.assertEqual('de', settings._language_draft)
                    self.assertEqual('Could not save the interface language.', settings.status.text())
                    self.assertEqual(
                        json.dumps({'language': 'cs'}, indent=2).encode('utf-8'),
                        (profile / LANGUAGE_FILE).read_bytes(),
                    )
                    self.assertIsNone(QApplication.activeModalWidget())
                    self.assertFalse(restart.called)
                    self.assertEqual([], modal_warnings)
            finally:
                release.set()
                settle_deadline = time.monotonic() + QT_BACKEND_PREFERENCE_WAIT_SECONDS
                while (settings.writes_storage()
                       and time.monotonic() < settle_deadline):
                    application.processEvents()
                    time.sleep(QT_BACKEND_PREFERENCE_POLL_SECONDS)
                workers = [
                    settings._local_preference_thread,
                    *settings._retired_local_preference_threads,
                ]
                for worker in workers:
                    if worker is not None and worker.isRunning():
                        worker.wait(int(QT_BACKEND_PREFERENCE_WAIT_SECONDS * 1000))
                application.processEvents()
                dialog = QApplication.activeModalWidget()
                if isinstance(dialog, QMessageBox):
                    dialog.reject()
                later_timer.stop()
                warning_patch.stop()
                settings.close()
                settings.deleteLater()
                application.processEvents()
                configure_language(prior_language)


if __name__ == '__main__':
    unittest.main()
