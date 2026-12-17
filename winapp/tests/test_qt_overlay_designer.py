# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_overlay_designer.py
# Module Type: Qt overlay designer regression
# Purpose: Verify durable preview and publication through native editor commands.
# Responsibilities: Cover runtime preview isolation, editing history, phase
#   inheritance, grouping and profile tree identity.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

import os
from pathlib import Path
import sys
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import Mock, patch

from native_qt_fixture import NativeQtTestCase

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

try:
    from PySide6.QtCore import QMimeData, QPointF, Qt
    from PySide6.QtGui import QDropEvent
    from PySide6.QtWidgets import QApplication
    from uploader.overlay.runtime import OverlayRuntime
    from uploader.qt_overlay import OverlayDesigner
    from uploader.qt_overlay_layout import effective_profile, elements
    from uploader.qt_overlay_panels import PROFILE_MIME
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
        """Switch via the same mode signal as the editor combo control.

        Args:
            live (bool): Attempt to enter Live when True.
        Returns:
            None: Applies the native mode gate to the visible editor.
        """
        index = self.editor.mode.findData(live)
        self.editor.mode.setCurrentIndex(index)
        self.editor.mode.activated.emit(index)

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
        self.assertFalse(self.editor.mode.currentData())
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
        self.assertFalse(recovered.mode.currentData())
        self.assertEqual(recovered._draft["widgets"][0]["id"], identity)
        self.assertFalse(self.store.get_profile()["widgets"])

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
        self.editor._activate_profile()
        self.assertEqual(self.store.selected_profile_id, clone_id)
        self.assertEqual(len(self.store.get_draft(self.profile_id)["widgets"]), 1)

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
