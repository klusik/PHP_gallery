# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_overlay_designer.py
# Module Type: Qt overlay designer regression
# Purpose: Verify durable preview and publication through native editor commands.
# Responsibilities: Cover runtime preview isolation, editing history, phase
#   inheritance, grouping, profile tree identity and responsive workspace layout.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import json
import os
from pathlib import Path
import socket
import sys
from tempfile import TemporaryDirectory
import time
from typing import Callable
import unittest
from unittest.mock import Mock, patch
from urllib.error import HTTPError, URLError
from urllib.request import urlopen

from native_qt_fixture import NativeQtTestCase
from test_overlay_runtime import REQUEST_TIMEOUT, choose_port

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

try:
    from PySide6.QtCore import QMimeData, QPoint, QPointF, QSize, Qt, QTimer
    from PySide6.QtGui import QDropEvent
    from PySide6.QtTest import QTest
    from PySide6.QtWidgets import QApplication, QPlainTextEdit, QPushButton, QScrollArea
    from uploader.localization import LANGUAGE_NAMES, configure_language, current_language
    from uploader.overlay.profile_schema import MAX_NAME_LENGTH
    from uploader.overlay.runtime import OverlayRuntime
    from uploader.qt_application import QtWindow
    from uploader.qt_overlay import OverlayDesigner
    from uploader.qt_overlay_guide import QtOverlayGuide
    from uploader.qt_overlay_layout import effective_profile, elements
    from uploader.qt_overlay_panels import PROFILE_MIME, CanvasSizeDialog
    from uploader.qt_theme import apply_qt_theme
except (ImportError, OSError):
    if os.environ.get("PHP_GALLERY_REQUIRE_QT") == "1":
        raise
    QApplication = None

# These coordinates exercise exact virtual movement across native zoom and
# sparse phase overrides using deterministic imported fixture geometry.
# Type: float. Units: virtual canvas pixels. Scope: editor regression fixtures.
# Consumers: QtOverlayDesignerTests. Rationale: fractional base value detects
# unwanted rounding and differs from the intended phase-only move.
BASE_X = 32.125
BASE_Y = 48.5
CRUISE_X = 200.25
NEW_BASE_Y = 136.5

# Retain a meaningful resize step between the test workspace and its first size.
# Type: tuple[int, int]. Units: device-independent pixels. Scope: Qt dialog regression.
# Consumers: test_designer_and_guide_recover_displaced_window_geometry.
# Rationale: exercise a measurable valid user adjustment without invoking Qt's
# platform-dependent minimum-size correction in the normal reopen case.
USER_RESIZE_STEP = (24, 24)
# Type: int and float. Units: milliseconds and seconds, respectively.
# Scope: native OBS setup fixture. Consumers: wait_for.
# Rationale: pump Qt while the bounded real loopback check finishes.
SETUP_POLL_MS = 10
SETUP_DEADLINE = 4.0


@unittest.skipIf(QApplication is None, "Optional Qt dependencies are absent.")
class QtOverlayDesignerTests(NativeQtTestCase):
    """Check editor semantics through its local store and native Qt controls."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create a native application after isolated test admission.

        Returns:
            None: Uses the shared subprocess fixture for QApplication.
        """
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])
        apply_qt_theme(cls.application)

    def setUp(self) -> None:
        """Open an actual designer over a fresh local profile library.

        Returns:
            None: Sets the owning profile and arranges deterministic cleanup.
        """
        if self._native_report is not None:
            return
        workspace = TemporaryDirectory()
        self.addCleanup(workspace.cleanup)
        self.runtime = OverlayRuntime(Path(workspace.name))
        self.addCleanup(self.runtime.close)
        self.store = self.runtime.store
        profile = self.store.create_profile("Editor test")
        self.profile_id = profile["id"]
        self.store.select_profile(self.profile_id)
        self.editor = OverlayDesigner(self.store, self.runtime)
        self.addCleanup(self.editor.shutdown)
        self.editor.show()
        self.application.processEvents()

    def add_widget(self, kind: str = "altitude") -> str:
        """Create one library instance and return its selected identity.

        Args:
            kind (str): Library type to insert into the editing canvas.
        Returns:
            str: Stable UUID assigned to this new widget.
        """
        self.editor.add_library_widget(kind, BASE_X, BASE_Y)
        return self.editor._selection[0]

    def phase(self, phase: str | None) -> None:
        """Switch via the same phase signal as the editor combo control.

        Args:
            phase (str | None): Named phase or None for base editing.
        Returns:
            None: Updates the effective design without publishing.
        """
        index = self.editor.phase.findData(phase)
        self.editor.phase.setCurrentIndex(index)
        self.editor.phase.activated.emit(index)

    def mode(self, live: bool) -> None:
        """Switch automatic publishing through the editor's actual menu action.

        Args:
            live (bool): Whether to enable publication after every completed edit.
        Returns:
            None: Applies the native mode gate to the visible editor.
        """
        if self.editor.auto_publish.isChecked() != live:
            self.editor.auto_publish.trigger()

    def wait_for(self, condition: Callable[[], bool]) -> None:
        """Pump the native event loop until the current outcome arrives.

        Args:
            condition (Callable[[], bool]): Expected Qt control or clipboard state.
        Returns:
            None: Observes the actual outcome before the fixture deadline.
        """
        deadline = time.monotonic() + SETUP_DEADLINE
        while time.monotonic() < deadline and not condition():
            QTest.qWait(SETUP_POLL_MS)
        self.assertTrue(condition(), "The expected OBS setup outcome did not arrive.")

    def test_setup_actions_fit_in_the_first_view_in_every_language(self) -> None:
        """Check the visible setup flow and scroll boundaries in all translations.

        Returns:
            None: Verifies the URL and scenario controls fit before any scroll.
        """
        self.addCleanup(configure_language, current_language())
        for language in LANGUAGE_NAMES:
            with self.subTest(language=language):
                configure_language(language)
                guide = QtOverlayGuide(self.runtime)
                self.addCleanup(guide.shutdown)
                guide.show()
                self.application.processEvents()
                setup = next(area for area in guide.findChildren(QScrollArea) if area.isVisible())
                self.assertTrue(guide.screen().availableGeometry().contains(guide.frameGeometry()))
                for control in (guide.enabled, guide.profile, guide.copy, guide.test_button):
                    self.assertTrue(control.isVisible())
                    viewport = setup.viewport()
                    self.assertTrue(
                        viewport.rect().contains(control.mapTo(viewport, control.rect().bottomRight())),
                        f'{control.accessibleName() or control.objectName()} is outside setup.',
                    )
                guide.resize(guide.minimumSizeHint())
                self.application.processEvents()
                for index in range(guide.tabs.count()):
                    guide.tabs.setCurrentIndex(index)
                    self.application.processEvents()
                    content = guide.tabs.widget(index)
                    self.assertEqual(content.horizontalScrollBar().maximum(), 0)
                    close = guide.findChild(QPushButton, "overlayGuideClose")
                    self.assertTrue(close.isVisible())
                    self.assertTrue(guide.rect().contains(close.mapTo(guide, close.rect().bottomRight())))
                guide.close()

    def test_copy_and_profile_selection_survive_long_names_and_resizing(self) -> None:
        """Keep profile identity and copy the stable URL from the keyboard.

        Returns:
            None: Verifies the URL, selectable dimensions and retained selection.
        """
        identity = self.add_widget()
        self.editor.apply_button.click()
        name = "W" * MAX_NAME_LENGTH
        self.store.rename_item(self.profile_id, name)
        self.runtime.configure(True, choose_port())
        guide = QtOverlayGuide(self.runtime)
        self.addCleanup(guide.shutdown)
        guide.show()
        self.wait_for(guide.copy.isEnabled)
        self.assertEqual(self.profile_id, guide.profile.currentData())
        self.assertEqual(name, guide.profile.currentText())
        self.assertEqual(0, guide.address.cursorPosition())
        guide.address.setFocus()
        QTest.keyClick(guide.address, Qt.Key.Key_Tab)
        self.assertIs(guide.focusWidget(), guide.copy)
        self.application.clipboard().clear()
        QTest.keyClick(guide.copy, Qt.Key.Key_Space)
        url = self.runtime.base_url + "/overlay"
        self.wait_for(lambda: self.application.clipboard().text() == url)

        profile = self.store.get_profile()
        self.store.set_canvas_size(self.profile_id, profile["revision"], 2560, 1440, False)
        guide.refresh()
        self.assertEqual(self.profile_id, guide.profile.currentData())
        self.assertEqual(url, guide.address.text())
        self.assertEqual("2560 × 1440", guide.dimensions.text())
        guide.dimensions.setSelection(0, len(guide.dimensions.text()))
        self.assertEqual(guide.dimensions.selectedText(), guide.dimensions.text())
        with urlopen(self.runtime.base_url + f"/overlay/widget/{identity}", timeout=REQUEST_TIMEOUT) as response:
            self.assertEqual(200, response.status)

    def test_designer_and_guide_recover_displaced_window_geometry(self) -> None:
        """Keep user resizing and bring displaced windows back onto the screen.

        Returns:
            None: Verifies restoration, first canvas priority and reachable actions.
        """
        guide = QtOverlayGuide(self.runtime)
        self.addCleanup(guide.shutdown)
        self.add_widget()
        self.assertGreater(self.editor.canvas.width(), self.editor.profiles.width())
        self.assertGreater(self.editor.canvas.width(), self.editor.inspector.width())
        for window in (self.editor, guide):
            with self.subTest(window=window.windowTitle()):
                window.show()
                self.application.processEvents()
                area = window.screen().availableGeometry()
                self.assertTrue(area.contains(window.frameGeometry()))
                smaller = window.size() - QSize(*USER_RESIZE_STEP)
                normal = smaller.expandedTo(window.minimumSizeHint())
                window.resize(normal)
                window.close()
                window.show()
                self.application.processEvents()
                self.assertEqual(normal, window.size())
                window.close()
                window.move(area.bottomRight() + QPoint(1, 1))
                window.show()
                self.application.processEvents()
                self.assertTrue(area.contains(window.frameGeometry()))
                self.assertEqual(normal, window.size())
        self.editor.resize(self.editor.minimumSizeHint())
        self.application.processEvents()
        for button in (self.editor.apply_button, self.editor.preview_button,
                       self.editor.findChild(QPushButton, "overlayObsSetup")):
            self.assertTrue(button.isVisible())
            self.assertTrue(self.editor.rect().contains(button.mapTo(self.editor, button.rect().bottomRight())))

    def test_static_text_dialog_shows_a_complete_line_and_preserves_whitespace(self) -> None:
        """Check the real multiline dialog's viewport and accepted draft text.

        Returns:
            None: Verifies a readable first width and wrapping at minimum size.
        """
        identity = self.add_widget("text")
        line = "Welcome aboard. We will depart as soon as the runway is clear."
        replacement = f"{line}\n\n  Flight deck"
        line_fits: list[bool] = []
        horizontal_ranges: list[int] = []

        def finish_edit() -> None:
            """Record the native input width and commit the sample text.

            Returns:
                None: Accepts the modal after replacing its plain text value.
            """
            dialog = self.application.activeModalWidget()
            text = dialog.findChild(QPlainTextEdit)
            line_fits.append(text.fontMetrics().horizontalAdvance(line) < text.viewport().width())
            text.setPlainText(replacement)
            dialog.resize(dialog.minimumSizeHint())
            horizontal_ranges.append(text.horizontalScrollBar().maximum())
            dialog.accept()

        button = next(control.editor for control in self.editor.inspector._controls
                      if control.spec.key == "text")
        QTimer.singleShot(0, finish_edit)
        button.click()
        self.assertEqual([True], line_fits)
        self.assertEqual([0], horizontal_ranges)
        draft = self.store.get_draft(self.profile_id)
        self.assertEqual(replacement, elements(draft)[identity]["settings"]["text"])

    def test_apply_and_discard_preserve_published_layout(self) -> None:
        """Preview edits leave the current OBS revision until coherent Apply.

        Returns:
            None: Verifies the two independently configurable widgets persist.
        """
        first = self.add_widget()
        self.editor._modify_property("style", "color", "#aabbcc", False)
        second = self.add_widget()
        self.assertNotEqual(first, second)
        self.assertFalse(self.store.get_profile()["widgets"])
        self.assertEqual(len(self.store.get_draft(self.profile_id)["widgets"]), 2)
        self.editor.apply_button.click()
        published = self.store.get_profile()
        self.assertEqual([entry["id"] for entry in published["widgets"]], [first, second])
        self.assertEqual(published["widgets"][0]["style"], {"color": "#aabbcc"})
        self.assertEqual(published["widgets"][1]["style"], {})
        self.add_widget("wind")
        self.editor.cancel_button.click()
        self.assertEqual(self.store.get_profile(), published)
        self.assertIsNone(self.store.get_draft(self.profile_id))

    def test_live_requires_apply_and_undo_publishes_one_revision(self) -> None:
        """Switching modes cannot implicitly publish recovered private work.

        Returns:
            None: Verifies Live edits and their undo maintain exact output state.
        """
        self.add_widget()
        self.mode(True)
        self.assertFalse(self.editor.auto_publish.isChecked())
        self.assertFalse(self.store.get_profile()["widgets"])
        self.editor.apply_button.click()
        original = self.store.get_profile()
        self.mode(True)
        self.add_widget("wind")
        changed = self.store.get_profile()
        self.assertEqual(changed["revision"], original["revision"] + 1)
        self.assertEqual(len(changed["widgets"]), 2)
        self.editor.undo_button.click()
        undone = self.store.get_profile()
        self.assertEqual(undone["revision"], changed["revision"] + 1)
        self.assertEqual(undone["widgets"], original["widgets"])
        self.editor.redo_button.click()
        self.assertEqual(self.store.get_profile()["widgets"], changed["widgets"])

    def test_phase_edits_are_sparse_and_resettable_at_any_zoom(self) -> None:
        """Keep virtual geometry and inherited coordinates stable during zoom.

        Returns:
            None: Verifies one phase-only x edit and a newly inherited base y.
        """
        identity = self.add_widget()
        self.phase("cruise")
        self.editor._zoom(1.15)
        scale = self.editor.canvas.transform().m11()
        self.editor.commit_geometry([{"id": identity, "x": CRUISE_X, "y": BASE_Y}])
        self.assertAlmostEqual(self.editor.canvas.transform().m11(), scale)
        self.assertEqual(self.editor._draft["overrides"], {"cruise": {identity: {"x": CRUISE_X}}})
        self.phase(None)
        self.editor._modify_property("element", "y", NEW_BASE_Y, False)
        self.phase("cruise")
        resolved = elements(effective_profile(self.editor._draft, "cruise"))[identity]
        self.assertEqual((resolved["x"], resolved["y"]), (CRUISE_X, NEW_BASE_Y))
        self.editor._modify_property("element", "x", 0, True)
        self.assertFalse(self.editor._draft["overrides"])
        self.assertEqual(self.editor._draft["widgets"][0]["x"], BASE_X)

    def test_group_lock_preserves_phase_children_and_resets_on_ungroup(self) -> None:
        """Keep selected child UUIDs and precise locations through structural edits.

        Returns:
            None: Verifies group creation, inherited locking and undo.
        """
        first = self.add_widget()
        second = self.add_widget("wind")
        self.phase("cruise")
        self.editor._canvas_selected([first])
        self.editor.commit_geometry([{"id": first, "x": CRUISE_X}])
        self.editor._canvas_selected([first, second])
        self.editor._group()
        group = self.editor._selection[0]
        self.assertEqual(self.editor._draft["groups"][0]["id"], group)
        self.assertEqual(self.editor._draft["overrides"]["cruise"][first]["x"], CRUISE_X)
        self.phase(None)
        self.editor._modify_property("element", "locked", True, False)
        self.editor.commit_geometry([{"id": first, "y": NEW_BASE_Y}])
        self.assertEqual(self.editor._draft["widgets"][0]["y"], BASE_Y)
        self.editor._modify_property("element", "locked", False, False)
        self.editor._ungroup()
        self.assertFalse(self.editor._draft["groups"])
        self.assertEqual(self.editor._draft["overrides"]["cruise"][first]["x"], CRUISE_X)
        self.editor.undo_button.click()
        self.assertEqual(self.editor._draft["groups"][0]["id"], group)

    def test_browser_preview_token_retires_and_draft_recovers_on_reopen(self) -> None:
        """Open only on explicit preview action and retain an isolated draft.

        Returns:
            None: Observes capability withdrawal and a private recovered draft.
        """
        identity = self.add_widget("map")
        with patch.object(self.runtime, "preview_url", return_value="http://127.0.0.1:18765/preview/mock"):
            with patch("uploader.qt_overlay.QDesktopServices.openUrl", return_value=True) as browser:
                self.editor.preview_button.click()
                browser.assert_called_once()
        token = self.editor._preview_token
        self.assertIsNotNone(token)
        self.assertEqual(
            self.runtime._snapshot({"preview": token})["profile"]["widgets"][0]["id"],
            identity,
        )
        self.editor.close()
        self.assertIsNone(self.runtime._snapshot({"preview": token}))
        recovered = OverlayDesigner(self.store, self.runtime)
        self.addCleanup(recovered.shutdown)
        self.assertFalse(recovered.auto_publish.isChecked())
        self.assertEqual(recovered._draft["widgets"][0]["id"], identity)
        self.assertFalse(self.store.get_profile()["widgets"])

    def test_test_flight_follows_editor_and_setup_opens_the_same_obs_source(self) -> None:
        """Exercise actual WinApp entry points with distinct published and edited profiles.

        Returns:
            None: Checks the retained preview, phase audition, standalone widget
                and single published OBS address for both entry points.
        """
        version = (WINAPP_DIR / "VERSION").read_text(encoding="utf-8").strip()
        window = QtWindow(self.runtime.root / "desktop", version, "", 100, False)
        self.addCleanup(window.shutdown)
        self.addCleanup(window.close)
        runtime = window._overlay
        runtime.configure(False, choose_port())
        first = runtime.store.create_profile("Two-card flight")
        second = runtime.store.create_from_template("IFR Airliner")
        runtime.store.select_profile(first["id"])
        window.show()
        window.show_page("settings")
        window.settings.findChild(QPushButton, "settingsOverlayDesigner").click()
        editor = window._overlay_designer
        editor.add_library_widget("text", BASE_X, BASE_Y)
        editor.add_library_widget("altitude", CRUISE_X, NEW_BASE_Y)
        first_widgets = [widget["id"] for widget in editor._draft["widgets"]]

        with patch("PySide6.QtGui.QDesktopServices.openUrl", return_value=True) as browser:
            editor.preview_button.click()
            token = editor._preview_token
            selector = {"preview": token}
            before = runtime._snapshot(selector)
            self.assertFalse(before["synthetic"])
            self.assertEqual([widget["id"] for widget in before["profile"]["widgets"]], first_widgets)
            controls = editor.test_flight
            controls.scenario.setCurrentIndex(controls.scenario.findData("cruise"))
            controls.toggle.click()
            self.assertEqual(browser.call_count, 1)
            self.assertEqual(runtime._snapshot(selector)["phase"], "cruise")
            self.assertEqual(runtime._snapshot(selector)["profile"], before["profile"])

            editor.profiles.setCurrentItem(editor._profile_nodes[second["id"]])
            self.assertEqual(editor._preview_token, token)
            self.assertEqual(runtime._snapshot(selector)["profile"], second)
            self.assertEqual(runtime.store.selected_profile_id, first["id"])
            editor.add_library_widget("text", CRUISE_X, BASE_Y)
            [added] = editor._selection
            self.assertEqual(runtime._snapshot(selector)["profile"]["widgets"][-1]["id"], added)
            editor.undo_button.click()
            self.assertEqual(runtime._snapshot(selector)["profile"], second)
            editor.redo_button.click()
            self.assertEqual(len(runtime._snapshot(selector)["profile"]["widgets"]), len(second["widgets"]) + 1)
            index = editor.phase.findData("approach")
            editor.phase.setCurrentIndex(index)
            editor.phase.activated.emit(index)
            self.assertEqual(runtime._snapshot(selector)["phase"], "cruise")
            editor.phase_preview_button.click()
            self.assertEqual(runtime._snapshot(selector)["phase"], "approach")
            self.assertTrue(runtime._snapshot(selector)["phase_preview"])
            self.assertEqual(runtime.scenario, "cruise")
            self.assertEqual(browser.call_count, 1)

            editor.layers.clearSelection()
            editor._layer_nodes[added].setSelected(True)
            editor.widget_preview_action.trigger()
            widget_preview = runtime._snapshot({"preview": editor._widget_preview.token})
            self.assertEqual(widget_preview["widget_id"], added)
            self.assertEqual(widget_preview["profile"]["id"], second["id"])
            editor.guide_button.click()
            guide = window._overlay_guide
            self.assertEqual(first["id"], guide.profile.currentData())
            self.assertEqual(0, guide.tabs.currentIndex())
            self.assertEqual(guide.address.text(), runtime.base_url + "/overlay")
            self.assertFalse(guide.open_button.isEnabled())
            index = guide.profile.findData(second["id"])
            guide.profile.setCurrentIndex(index)
            guide.profile.activated.emit(index)
            with urlopen(runtime.base_url + "/api/v1/state?test=1", timeout=REQUEST_TIMEOUT) as response:
                self.assertEqual(second, json.load(response)["profile"])
            self.assertEqual(second, runtime.store.published(second["id"]))
            self.assertEqual(runtime._snapshot(selector)["profile"]["widgets"][-1]["id"], added)

            guide.test_button.click()
            self.assertIsNone(runtime.scenario)
            self.assertEqual(editor.test_flight.toggle.text(), "Test flight")
            guide.enabled.click()
            self.wait_for(guide.open_button.isEnabled)
            guide.open_button.click()
            self.wait_for(lambda: browser.call_args.args[0].toString() == runtime.base_url + "/overlay")

            window.settings.findChild(QPushButton, "settingsOverlayObsSetup").click()
            self.assertEqual(second["id"], guide.profile.currentData())
            self.assertEqual(guide.address.text(), runtime.base_url + "/overlay")

    def test_focused_tree_item_and_active_obs_profile_are_independent(self) -> None:
        """Move and copy by stable UUID while changing active output explicitly.

        Returns:
            None: Verifies hierarchy moves retain source identity and drafts.
        """
        self.add_widget()
        folder = self.store.create_folder("Flights")
        self.editor._refresh_profiles()
        self.editor._move_item(self.profile_id, folder["id"], False)
        self.assertEqual(self.store.get_profile()["folder_id"], folder["id"])
        self.editor._move_item(self.profile_id, folder["id"], True)
        clone_id = self.editor._profile_identity(kind="profile")
        self.assertNotEqual(clone_id, self.profile_id)
        self.assertEqual(self.store.selected_profile_id, self.profile_id)
        guide = QtOverlayGuide(self.runtime)
        self.addCleanup(guide.shutdown)
        index = guide.profile.findData(clone_id)
        guide.profile.setCurrentIndex(index)
        guide.profile.activated.emit(index)
        self.assertEqual(self.store.selected_profile_id, clone_id)
        self.assertEqual(len(self.store.get_draft(self.profile_id)["widgets"]), 1)

    def test_new_profile_offers_full_flight_without_switching_obs(self) -> None:
        """Create the recommended starter through the designer's normal action.

        Returns:
            None: Checks the choice, effective layout and independent OBS selection.
        """
        with (
            patch("uploader.qt_overlay.QInputDialog.getItem", return_value=("Full Flight", True)) as choose,
            patch.object(self.editor, "_name", return_value="Stream"),
        ):
            self.editor._create_profile()
        names = choose.call_args.args[3]
        self.assertEqual(names[choose.call_args.kwargs["current"]], "Full Flight")
        draft = self.editor._draft
        self.assertEqual(draft["name"], "Stream")
        cruise = effective_profile(draft, "cruise")
        self.assertIn("progress", {row["kind"] for row in cruise["widgets"] if row["visible"]})
        self.assertEqual(self.store.selected_profile_id, self.profile_id)

    def test_ctrl_drop_creates_an_independent_profile(self) -> None:
        """Use the native tree drop handler to copy the source into a folder.

        Returns:
            None: Verifies the copy action, target and retained source.
        """
        widget = self.add_widget("map")
        self.editor.apply_draft()
        title = "Ctrl-drop destination"
        folder = self.store.create_folder(title)
        self.editor._refresh_profiles()
        tree = self.editor.profiles
        [destination] = tree.findItems(title, Qt.MatchFlag.MatchExactly)
        payload = QMimeData()
        payload.setData(PROFILE_MIME, self.profile_id.encode())
        event = Mock(spec=QDropEvent)
        event.source.return_value = tree
        event.mimeData.return_value = payload
        event.modifiers.return_value = Qt.KeyboardModifier.ControlModifier
        event.position.return_value = QPointF(tree.visualItemRect(destination).center())
        tree.dropEvent(event)
        event.setDropAction.assert_called_once_with(Qt.DropAction.CopyAction)
        event.accept.assert_called_once_with()
        self.assertIsNone(self.store.get_profile(self.profile_id)["folder_id"])
        [copy] = [item for item in self.store.list_profiles() if item["folder_id"] == folder["id"]]
        self.assertNotEqual(copy["id"], self.profile_id)
        self.assertNotEqual(copy["widgets"][0]["id"], widget)
    def test_one_switch_verifies_the_stable_source_with_an_existing_preview_listener(self) -> None:
        """Exercise the reported 404 path through the real Settings entry point.

        Returns:
            None: Compares disabled and enabled HTTP, JSON, SSE and clipboard
                states, then switches profiles and restores the saved source.
        """
        version = (WINAPP_DIR / "VERSION").read_text(encoding="utf-8").strip()
        directory = self.runtime.root / "desktop"
        window = QtWindow(directory, version, "", 100, False)
        self.addCleanup(window.shutdown)
        self.addCleanup(window.close)
        runtime = window._overlay
        runtime.configure(False, choose_port())
        initial = runtime.store.get_profile()
        token = runtime.new_preview(initial)
        runtime.preview_url(token)
        listener = runtime._transport
        window.show()
        window.show_page("settings")
        window.settings.findChild(QPushButton, "settingsOverlayObsSetup").click()
        guide = window._overlay_guide
        url = runtime.base_url + "/overlay"
        settings_address = guide.address.text()
        self.assertEqual(settings_address, url)
        self.assertIsNone(window._overlay_designer)
        self.assertFalse(guide.copy.isEnabled())
        with self.assertRaises(HTTPError) as error:
            urlopen(url, timeout=REQUEST_TIMEOUT)
        error.exception.close()
        self.assertEqual(404, error.exception.code)

        guide.enabled.click()
        self.wait_for(guide.copy.isEnabled)
        self.assertIs(listener, runtime._transport)
        self.assertIn("Waiting for flight data", guide.status.text())
        with urlopen(url, timeout=REQUEST_TIMEOUT) as response:
            self.assertEqual(200, response.status)
        with urlopen(runtime.base_url + "/api/v1/state", timeout=REQUEST_TIMEOUT) as response:
            self.assertEqual(initial["id"], json.load(response)["profile"]["id"])
        self.application.clipboard().clear()
        guide.copy.click()
        self.wait_for(lambda: self.application.clipboard().text() == url)
        pinned = runtime.base_url + f"/overlay/profile/{initial['id']}"
        with urlopen(pinned, timeout=REQUEST_TIMEOUT) as response:
            self.assertEqual(200, response.status)

        other = runtime.store.create_from_template("IFR Airliner")
        private = runtime.store.save_draft(other["id"], {**other, "width": 2560})
        guide.refresh()
        with urlopen(runtime.base_url + "/api/v1/events", timeout=REQUEST_TIMEOUT) as stream:
            self.assertEqual(initial["id"], json.loads(stream.readline()[6:])["profile"]["id"])
            stream.readline()
            index = guide.profile.findData(other["id"])
            guide.profile.setCurrentIndex(index)
            guide.profile.activated.emit(index)
            self.wait_for(guide.copy.isEnabled)
            self.assertEqual(other, json.loads(stream.readline()[6:])["profile"])
        self.assertEqual(private, runtime.store.get_draft(other["id"]))
        self.assertEqual(url, guide.address.text())
        self.assertIs(listener, runtime._transport)

        with patch("PySide6.QtGui.QDesktopServices.openUrl", return_value=True) as browser:
            guide.test_button.click()
            self.wait_for(lambda: browser.called)
            self.assertEqual(runtime.test_url(), browser.call_args.args[0].toString())
            self.assertIn("Test flight running", guide.status.text())
            for query, synthetic in (("", False), ("?test=1", True)):
                with urlopen(runtime.base_url + "/api/v1/state" + query, timeout=REQUEST_TIMEOUT) as response:
                    state = json.load(response)
                self.assertEqual(other, state["profile"])
                self.assertIs(state["synthetic"], synthetic)
            guide.test_button.click()
            self.assertIsNone(runtime.scenario)
            self.assertEqual(url, guide.address.text())

        window.shutdown()
        window.close()
        restarted = QtWindow(directory, version, "", 100, False)
        self.addCleanup(restarted.shutdown)
        self.addCleanup(restarted.close)
        restarted.show()
        restarted.show_page("settings")
        restarted.settings.findChild(QPushButton, "settingsOverlayObsSetup").click()
        guide = restarted._overlay_guide
        self.wait_for(guide.copy.isEnabled)
        self.assertEqual(url, guide.address.text())
        self.assertEqual(other["id"], guide.profile.currentData())
        guide.enabled.click()
        self.wait_for(lambda: "URL inactive" in guide.status.text())
        with self.assertRaises(URLError):
            urlopen(url, timeout=REQUEST_TIMEOUT)

    def test_setup_recovers_a_port_conflict_and_rejects_an_unusable_renderer(self) -> None:
        """Exercise bind recovery and renderer evidence through native setup.

        Returns:
            None: Refuses copying when the port or a renderer asset is unavailable.
        """
        with socket.socket() as reservation:
            reservation.bind(("127.0.0.1", 0))
            reservation.listen()
            port = reservation.getsockname()[1]
            self.runtime.configure(False, port)
            guide = QtOverlayGuide(self.runtime)
            self.addCleanup(guide.shutdown)
            guide.show()
            guide.enabled.click()
            self.wait_for(lambda: guide.retry.isVisible())
            self.assertIn(str(port), guide.status.text())
            self.assertFalse(guide.copy.isEnabled())
            self.assertFalse(self.runtime.settings()["enabled"])
            guide.tabs.setCurrentIndex(1)
            replacement = choose_port()
            guide.port.setValue(replacement)
            guide.save_port.click()
            self.wait_for(guide.copy.isEnabled)
            self.assertEqual(f"http://127.0.0.1:{replacement}/overlay", guide.address.text())
            self.assertTrue(self.runtime.settings()["enabled"])

        renderer = self.runtime._assets
        with patch.object(
            self.runtime._transport._server, "assets",
            side_effect=lambda path: None if path == "/overlay.js" else renderer(path),
        ):
            guide.refresh()
            self.wait_for(lambda: "renderer files" in guide.status.text())
            self.assertFalse(guide.copy.isEnabled())
            self.assertFalse(guide.open_button.isEnabled())

    def test_canvas_size_is_shared_and_reversible_in_setup_and_designer(self) -> None:
        """Use the same native size dialog and canonical layout at both entry points.

        Returns:
            None: Preserves a private overlay edit through a published resize and undo.
        """
        identity = self.add_widget()
        self.editor.apply_button.click()
        original = self.store.get_profile()
        self.editor._modify_property("element", "x", CRUISE_X, False)
        private = self.store.get_draft(self.profile_id)
        guide = QtOverlayGuide(self.runtime)
        self.addCleanup(guide.shutdown)
        guide.library_changed.connect(self.editor.refresh_publication)
        guide.show()
        guide_id = self.profile_id

        def accept_size() -> None:
            """Choose the ultrawide preset through the real modal controls.

            Returns:
                None: Accepts the new dimensions with proportional fitting.
            """
            dialog = self.application.activeModalWidget()
            self.assertIsInstance(dialog, CanvasSizeDialog)
            index = dialog._preset_index((3440, 1440))
            self.assertGreater(index, 0)
            dialog.preset.setCurrentIndex(index)
            dialog.preset.activated.emit(index)
            dialog.accept()

        QTimer.singleShot(0, accept_size)
        guide.change_size.click()
        self.assertEqual("3440 × 1440", guide.dimensions.text())
        self.assertEqual("3440 × 1440", self.editor.inspector.canvas_size.text())
        published = self.store.published(guide_id)
        self.assertAlmostEqual(original["widgets"][0]["x"] * 4 / 3 + 440, published["widgets"][0]["x"])
        self.assertNotEqual(published["widgets"][0]["x"], self.store.get_draft(guide_id)["widgets"][0]["x"])
        guide.undo_size.click()
        self.assertEqual("1920 × 1080", guide.dimensions.text())
        self.assertEqual(original["widgets"], self.store.get_profile()["widgets"])
        self.assertEqual(private["widgets"], self.store.get_draft(guide_id)["widgets"])

        self.editor._select_defaults()
        QTimer.singleShot(0, accept_size)
        self.editor.inspector.canvas_size.click()
        self.assertEqual("3440 × 1440", self.editor.inspector.canvas_size.text())
        self.assertEqual(1920, self.store.get_profile()["width"])
        self.editor.undo_button.click()
        self.assertEqual("1920 × 1080", self.editor.inspector.canvas_size.text())
        self.assertIn(identity, elements(self.editor._draft))
