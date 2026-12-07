# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_command_help_gui.py
# Module Type: WinApp GUI Regression Tests
# Purpose: Verify real menu discovery remains safe and keyboard-operable.
# Responsibilities: Exercise Qt command help against synthetic local actions.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)
"""Exercise Qt command discovery through actual menus and controls."""

import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest import mock

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

from native_qt_fixture import NativeQtTestCase
from uploader.localization import gettext

try:
    from PySide6.QtCore import QEvent, QPoint, Qt
    from PySide6.QtGui import QAction
    from PySide6.QtTest import QSignalSpy, QTest
    from PySide6.QtWidgets import (
        QApplication, QLabel, QLineEdit, QListWidget, QMainWindow, QPushButton, QWidget,
    )
    from uploader.qt_command_help import QtCommandHelp
    from uploader.qt_operator_views import QtOperatorViews
except (ImportError, OSError):
    if os.environ.get("PHP_GALLERY_REQUIRE_QT") == "1":
        raise
    QApplication = None
    QAction = None
    QtCommandHelp = None
    QtOperatorViews = None


# Purpose: Exercise repeated native popup creation without an unbounded fixture.
# Type: int. Units: open/close cycles. Scope: one toolkit's retained help controller.
# Consumers: CommandHelpQtTests.
# Rationale: 100 cycles cover repeated lifecycle stability within the GUI audit bound.
HELP_PANEL_STABILITY_CYCLES = 100


@unittest.skipIf(
    QApplication is None and os.environ.get("PHP_GALLERY_REQUIRE_QT") != "1",
    "Optional PySide6 runtime is unavailable.",
)
class CommandHelpQtTests(NativeQtTestCase):
    """Verify Qt search reads real QMenus without dispatching their actions."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create the shared native Qt application when the binding is present.

        Returns:
            None: One QApplication owns this class's disposable widget fixtures.
        """
        if QApplication is None:
            raise RuntimeError("Hosted Qt GUI qualification requires PySide6.")
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        cls.application.setQuitOnLastWindowClosed(False)

    def setUp(self) -> None:
        """Build a real menu bar with inert synthetic commands.

        Returns:
            None: The action counters represent protected application state.
        """
        if self._native_report is not None:
            return
        self.window = QMainWindow()
        self.window.setAttribute(Qt.WidgetAttribute.WA_NativeWindow, False)
        # Leave room to preview the left-side menus beside the Help panel.
        self.window.resize(1000, 480)
        self.window.menuBar().setNativeMenuBar(False)
        self.underlying_click = mock.Mock()
        self.underlying_container = QWidget(self.window)
        self.window.setCentralWidget(self.underlying_container)
        self.underlying_button = QPushButton(
            "Continue underlying work", self.underlying_container,
        )
        self.underlying_button.setGeometry(8, 100, 120, 32)
        self.underlying_button.clicked.connect(self.underlying_click)
        self.settings = {"language": "en", "theme": "system"}
        self.command = mock.Mock()
        self.photo_action = mock.Mock()
        file_menu = self.window.menuBar().addMenu("&File")
        file_menu.addAction("Open watched folder", self.command)
        self.photos_menu = self.window.menuBar().addMenu("&Photos")
        self.photos_menu.addAction("Open gallery…", self.photo_action)
        self.library_menu = self.photos_menu.addMenu("Libraries")
        self.archive_callback = mock.Mock()
        self.archive_action = QAction("Choose archive…", self.library_menu)
        self.archive_action.triggered.connect(self.archive_callback)
        self.library_menu.addAction(self.archive_action)
        restricted = self.photos_menu.addAction("Delete remote gallery…")
        restricted.setEnabled(False)
        restricted.setProperty("help_unavailable", "Requires gallery permission.")
        hidden = self.photos_menu.addAction('Delete protected photo…')
        hidden.setVisible(False)
        settings_menu = self.window.menuBar().addMenu("&Settings")
        self.settings_action = mock.Mock()
        settings_action = settings_menu.addAction("Language…", self.settings_action)
        settings_action.setProperty("help_description", "Choose the display language.")
        settings_action.setProperty("help_aliases", ("change language",))
        self.help = QtCommandHelp(self.window, self.window.menuBar(), topics=())
        self.window.show()
        self.window.activateWindow()
        self.application.processEvents()

    def tearDown(self) -> None:
        """Release popup and widget ownership through ordinary Qt close events.

        Returns:
            None: The shared QApplication remains alive for later native fixtures.
        """
        if self._native_report is not None:
            return
        if self.help.dialog is not None:
            self.help.dialog.close()
        self.window.close()
        self.window.deleteLater()
        self.application.sendPostedEvents(None, QEvent.Type.DeferredDelete)
        self.application.processEvents()

    def _move_pointer(self, widget: QWidget, position: QPoint) -> None:
        """Deliver a Qt pointer move through the target's native window handle.

        Args:
            widget (QWidget): Real target widget in the desktop fixture.
            position (QPoint): Local position in that widget.
        Returns:
            None: Processes actual Qt hover events without moving the host cursor.
        """
        window = widget.window()
        handle = window.windowHandle()
        self.assertIsNotNone(handle)
        QTest.mouseMove(handle, widget.mapTo(window, position))
        self.application.processEvents()

    def test_real_menu_search_navigation_and_show_do_not_dispatch(self) -> None:
        """Search and reveal actual command paths without invoking any action.

        Returns:
            None: Query, hover-like row selection, keyboard navigation and reveal
                preserve callback counts and the synthetic saved settings.
        """
        entries = self.help.index_entries()
        settings_entry = next(item for item in entries if item.label == "Language…")
        photo_entry = next(item for item in entries if item.label == "Open gallery…")
        self.assertEqual(settings_entry.path, ("Settings", "Language…"))
        self.assertEqual(photo_entry.path, ("Photos", "Open gallery…"))
        archive_entry = next(item for item in entries if item.label == "Choose archive…")
        self.assertEqual(
            archive_entry.path, ("Photos", "Libraries", "Choose archive…"),
        )
        restricted_entry = next(
            item for item in entries if item.label == "Delete remote gallery…"
        )
        self.assertEqual(restricted_entry.unavailable, "Requires gallery permission.")
        self.assertNotIn('Delete protected photo…', [item.label for item in entries])
        self.help._show_menu_entry(restricted_entry)
        self.assertEqual(self.photo_action.call_count, 0)
        self.help.show_search()
        self.application.processEvents()
        dialog = self.help.dialog
        self.assertIsNotNone(dialog)
        search = dialog.findChild(QLineEdit)
        results = dialog.findChild(QListWidget)
        self.assertIsNotNone(search)
        self.assertIsNotNone(results)
        self.assertTrue(search.hasFocus(), 'search receives the initial keyboard focus')
        QTest.keyClicks(search, "archive")
        self.application.processEvents()
        archive_row = next(
            results.item(row) for row in range(results.count())
            if results.item(row).text() == archive_entry.label
        )
        hover = QSignalSpy(results.itemEntered)
        self._move_pointer(search, search.rect().center())
        self._move_pointer(
            results.viewport(), results.visualItemRect(archive_row).center(),
        )
        self.assertGreater(hover.count(), 0, 'Qt delivers hover on the real result row')
        self.assertIs(self.help.dialog, dialog)
        self.assertTrue(self.library_menu.isVisible(), 'hover posts the actual submenu')
        self.assertIs(self.library_menu.activeAction(), self.archive_action)
        self.archive_callback.assert_not_called()
        self._move_pointer(
            self.library_menu, self.library_menu.actionGeometry(self.archive_action).center(),
        )
        self.assertTrue(self.library_menu.isVisible(), 'pointer travel preserves the menu')
        QTest.keyClick(dialog, Qt.Key.Key_Escape)
        self.application.processEvents()
        self.assertIsNone(self.help.dialog)
        self.assertFalse(self.library_menu.isVisible())

        self.help.show_search()
        dialog = self.help.dialog
        search = dialog.findChild(QLineEdit)
        results = dialog.findChild(QListWidget)
        self.application.processEvents()
        QTest.keyClicks(search, 'archive')
        self._move_pointer(search, search.rect().center())
        QTest.keyClick(search, Qt.Key.Key_Down)
        QTest.keyClick(results, Qt.Key.Key_Down)
        QTest.keyClick(results, Qt.Key.Key_Up)
        self.application.processEvents()
        show_button = next(
            button for button in dialog.findChildren(QPushButton)
            if button.text() == gettext("Show in menu")
        )
        self._move_pointer(show_button, show_button.rect().center())
        QTest.mouseClick(show_button, Qt.MouseButton.LeftButton)
        self.application.processEvents()
        self.assertTrue(self.library_menu.isVisible(), 'Show in menu posts the actual submenu')
        self.assertEqual(self.command.call_count, 0)
        self.assertEqual(self.photo_action.call_count, 0)
        self.assertEqual(self.archive_callback.call_count, 0)
        self.settings_action.assert_not_called()
        self.assertEqual(self.settings, {"language": "en", "theme": "system"})
        archive_point = self.library_menu.actionGeometry(self.archive_action).center()
        self._move_pointer(self.library_menu, archive_point)
        self.assertIs(self.library_menu.activeAction(), self.archive_action)
        QTest.mouseClick(
            self.library_menu, Qt.MouseButton.LeftButton, pos=archive_point,
        )
        self.archive_callback.assert_called_once()
        for action in self.window.menuBar().actions():
            if action.menu() is not None:
                action.menu().hide()
        self.help.show_search()
        self.application.processEvents()
        search = self.help.dialog.findChild(QLineEdit)
        QTest.keyClicks(search, "language")
        self.application.processEvents()
        results = self.help.dialog.findChild(QListWidget)
        QTest.keyClick(results, Qt.Key.Key_Return)
        self.application.processEvents()
        self.assertIsNone(self.help.dialog)
        self.assertEqual(self.settings_action.call_count, 0)

    def test_hidden_menu_bar_provides_the_real_path(self) -> None:
        """Show path guidance for a hidden or desktop-owned menu bar.

        Returns:
            None: The path stays available without posting or invoking the menu.
        """
        bar = self.window.menuBar()
        modes = (False, True) if sys.platform == 'darwin' else (False,)
        for native in modes:
            with self.subTest(native=native):
                bar.setNativeMenuBar(native)
                bar.setVisible(native)
                self.assertEqual(native, bar.isNativeMenuBar())
                self.help.show_search()
                archive = next(entry for entry in self.help.index_entries()
                               if entry.label == 'Choose archive…')
                self.help._show_menu_entry(archive)
                self.application.processEvents()
                self.assertTrue(any(
                    label.isVisible()
                    and 'Photos › Libraries › Choose archive…' in label.text()
                    for label in self.help.dialog.findChildren(QLabel)
                ))
                self.assertFalse(self.library_menu.isVisible())
                self.help.dialog.close()
        self.archive_callback.assert_not_called()

    def test_saved_report_menu_uses_existing_actions_and_gates(self) -> None:
        """Index the saved-report menu returned by its real Qt owner.

        Returns:
            None: Menu discovery preserves QMenu/action identity, disabled reasons,
                readiness refresh and existing PDF callback ownership.
        """
        with tempfile.TemporaryDirectory() as directory:
            view = QtOperatorViews(
                Path(directory), 100, self.window, open_import=mock.Mock(),
                retry_import=mock.Mock(), open_folder=mock.Mock(),
                open_log=mock.Mock(), open_support=mock.Mock(),
                copy_support=mock.Mock(), sanitize=str,
            )
            self.addCleanup(view.close)
            self.addCleanup(view.flights.hide)
            self.addCleanup(view.activity.hide)
            refresh = mock.Mock()
            create_callback = mock.Mock()
            create_action = QAction("Create local PDF")
            create_action.triggered.connect(create_callback)
            shared_menu = view.saved_report_menu(create_action, refresh)
            self.assertIs(shared_menu, view._saved_report_menu)
            self.window.menuBar().addMenu(shared_menu)
            self.application.processEvents()
            entries = self.help.index_entries()
            create_entry = next(item for item in entries if item.label == "Create local PDF")
            open_entry = next(item for item in entries if item.label == gettext("Open saved PDF"))
            self.assertEqual(create_entry.path[-1], "Create local PDF")
            self.assertTrue(open_entry.unavailable)
            self.help._show_menu_entry(create_entry)
            self.assertIn(create_action, shared_menu.actions())
            self.assertFalse(view._open_pdf_action.isEnabled())
            self.assertEqual(refresh.call_count, 1)
            self.assertEqual(create_callback.call_count, 0)
            shared_menu.hide()

    def test_contextual_f1_and_repeated_open_close(self) -> None:
        """Open F1 help from a focused widget and retain stable dialog ownership.

        Returns:
            None: F1 opens a nonmodal local help view and repeated dismissal is safe.
        """
        target = QWidget(self.window)
        target.setGeometry(12, 100, 120, 32)
        target.show()
        self.help.attach_context_action(target, "photos")
        target.setFocus()
        self.application.processEvents()
        QTest.keyClick(target, Qt.Key.Key_F1)
        self.application.processEvents()
        self.assertIsNotNone(self.help.dialog)
        self.assertFalse(self.help.dialog.isModal())
        QTest.mouseClick(self.underlying_button, Qt.MouseButton.LeftButton)
        self.application.processEvents()
        self.assertEqual(self.underlying_click.call_count, 1)
        self.assertIsNone(self.help.dialog)
        self.help.show_search()
        self.application.processEvents()
        QTest.keyClick(self.help.dialog, Qt.Key.Key_Escape)
        self.application.processEvents()
        self.assertIsNone(self.help.dialog)
        for _ in range(HELP_PANEL_STABILITY_CYCLES):
            self.help.show_search()
            self.application.processEvents()
            self.assertIsNotNone(self.help.dialog)
            self.help.dialog.close()
            self.application.processEvents()
        self.assertEqual(self.command.call_count, 0)
