# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/tests/test_qt_overlay_canvas.py
# Module Type: Qt overlay canvas regression
# Purpose: Verify edits in virtual overlay coordinates using native pointers.
# Responsibilities: Cover selection, resize, group movement, locking and guides.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Exercise both scene outcomes and committed overlay gestures."""

import os
import sys
import unittest
from pathlib import Path
from typing import Any

from native_qt_fixture import NativeQtTestCase

WINAPP_DIR = Path(__file__).resolve().parents[1]
if str(WINAPP_DIR) not in sys.path:
    sys.path.insert(0, str(WINAPP_DIR))

try:
    from PySide6.QtCore import QMimeData, QPoint, QPointF, Qt
    from PySide6.QtGui import QDropEvent, QWheelEvent
    from PySide6.QtTest import QSignalSpy, QTest
    from PySide6.QtWidgets import QApplication
    from uploader.qt_overlay_canvas import WIDGET_MIME, OverlayCanvas
except (ImportError, OSError):
    if os.environ.get('PHP_GALLERY_REQUIRE_QT') == '1':
        raise
    QApplication = None


@unittest.skipIf(QApplication is None, 'Optional Qt dependencies are absent.')
class QtOverlayCanvasTests(NativeQtTestCase):
    """Cover native pointer gestures, draw-only aids and local coordinates."""

    @classmethod
    def setUpClass(cls) -> None:
        """Create a Qt application for the native fixture process.

        Returns:
            None: Uses the shared native owner to isolate QApplication.
        """
        if cls.delegate_native_cases():
            return
        cls.application = QApplication.instance() or QApplication([])

    def setUp(self) -> None:
        """Create and show a small canvas with ordinary pointer interactions.

        Returns:
            None: The native child receives an unsnapped canvas. The reporting
                parent uses the child's recorded outcome without creating Qt.
        """
        if self._native_report is not None:
            return
        self.canvas = OverlayCanvas()
        self.addCleanup(self.canvas.close)
        self.canvas.resize(600, 440)
        self.canvas.show()
        self.application.processEvents()
        self.canvas.set_options(False, False, False, False)
        self.commits = QSignalSpy(self.canvas.geometryChanged)

    def prepare(
        self, widgets: list[dict[str, Any]], groups: list[dict[str, Any]] | None = None,
    ) -> None:
        """Load a 400 by 300 design for exact pointer-to-pixel checks.

        Args:
            widgets (list[dict[str, Any]]): Element IDs and virtual geometry.
            groups (list[dict[str, Any]] | None): Group IDs, offsets and parents.
        Returns:
            None: Positions a unit-scale viewport over the virtual composition.
        """
        self.canvas.set_profile({
            'width': 400, 'height': 300, 'widgets': widgets,
            'groups': groups or [],
        })
        self.canvas.resetTransform()
        self.canvas.centerOn(self.canvas.sceneRect().center())
        self.application.processEvents()

    def move(self, start: tuple[float, float], end: tuple[float, float]) -> None:
        """Move the pointer from one exact virtual location to another.

        Args:
            start (tuple[float, float]): Virtual coordinates of the press.
            end (tuple[float, float]): Virtual coordinates of the release.
        Returns:
            None: Dispatches a native press, motion and release to the view.
        """
        target = self.canvas.viewport()
        start_point = self.canvas.mapFromScene(QPointF(*start))
        end_point = self.canvas.mapFromScene(QPointF(*end))
        QTest.mousePress(target, Qt.MouseButton.LeftButton, pos=start_point)
        QTest.mouseMove(target, end_point)
        QTest.mouseRelease(target, Qt.MouseButton.LeftButton, pos=end_point)

    def test_move_commits_local_coordinates_once_and_preserves_input(self) -> None:
        """Move a nested widget without replacing its initial coordinates.

        Returns:
            None: The owner receives one group-local edit and input is unchanged.
        """
        widget = {'id': 'w', 'kind': 'text', 'x': 10, 'y': 20, 'width': 100,
                  'height': 30, 'group_id': 'g'}
        self.prepare([widget], [{'id': 'g', 'x': 40, 'y': 30}])
        self.move((84, 64), (108, 76))
        self.assertEqual(self.commits.count(), 1)
        self.assertEqual(self.commits.at(0)[0], [
            {'id': 'w', 'x': 34, 'y': 32, 'width': 100, 'height': 30},
        ])
        self.assertEqual((widget['x'], widget['y']), (10, 20))

    def test_resize_keeps_virtual_geometry_through_viewport_zoom(self) -> None:
        """Resize using each of two zoom levels through the same coordinates.

        Returns:
            None: Both pointer gestures supply the exact same virtual size.
        """
        widget = {'id': 'w', 'kind': 'text', 'x': 80, 'y': 80,
                  'width': 100, 'height': 40}
        for scale in (0.5, 1.5):
            with self.subTest(scale=scale):
                self.prepare([widget])
                self.canvas.scale(scale, scale)
                self.canvas.centerOn(self.canvas.sceneRect().center())
                self.canvas.select_ids(['w'])
                self.move((180, 120), (204, 132))
        self.assertEqual(self.commits.count(), 2)
        for index in range(self.commits.count()):
            self.assertEqual(self.commits.at(index)[0], [
                {'id': 'w', 'x': 80, 'y': 80, 'width': 124, 'height': 52},
            ])

    def test_selection_of_group_moves_its_subtree_in_one_transaction(self) -> None:
        """Move group descendants together while preserving their local offsets.

        Returns:
            None: Only the outer group's local coordinates are committed.
        """
        groups = [
            {'id': 'outer', 'x': 40, 'y': 30},
            {'id': 'inner', 'x': 20, 'y': 10, 'group_id': 'outer'},
        ]
        widgets = [
            {'id': 'w', 'x': 6, 'y': 8, 'width': 80, 'height': 24,
             'group_id': 'inner', 'locked': True},
            {'id': 'w2', 'x': 48, 'y': 38, 'width': 70, 'height': 28,
             'group_id': 'inner'},
        ]
        self.prepare(widgets, groups)
        self.canvas.select_ids(['outer', 'w2'])
        self.move((92, 56), (124, 80))
        self.assertEqual(self.commits.count(), 1)
        self.assertEqual(self.commits.at(0)[0], [{'id': 'outer', 'x': 72, 'y': 54}])
        self.assertEqual(self.canvas._items['w'].geometry().getRect(), (98, 72, 80, 24))
        self.assertEqual(self.canvas._items['w2'].local_anchor, QPointF(48, 38))

    def test_locked_or_hidden_ancestor_prevents_direct_interaction(self) -> None:
        """Apply inherited visibility and lock through every nested group.

        Returns:
            None: Layer selection survives hidden state and cannot edit a lock.
        """
        widget = {'id': 'w', 'x': 8, 'y': 6, 'width': 80, 'height': 20,
                  'group_id': 'inner'}
        outer = {'id': 'outer', 'x': 100, 'y': 50, 'locked': True}
        inner = {'id': 'inner', 'x': 20, 'y': 10, 'group_id': 'outer'}
        self.prepare([widget], [outer, inner])
        self.canvas.select_ids(['w'])
        self.assertIsNone(self.canvas._resize_handle())
        self.move((160, 76), (180, 96))
        self.assertEqual(self.commits.count(), 0)
        self.assertEqual(self.canvas._items['w'].geometry().getRect(), (128, 66, 80, 20))
        self.prepare([widget], [dict(outer, visible=False), inner])
        self.canvas.select_ids(['w'])
        self.assertEqual(self.canvas.selected_ids, ['w'])
        self.assertFalse(self.canvas._items['w'].isVisible())
        self.assertIsNone(self.canvas._resize_handle())

    def test_multi_selection_preserves_distance_and_click_does_not_commit(self) -> None:
        """Select with a native Control-click and move one shared offset.

        Returns:
            None: A click emits no edit and the multi-move emits one transaction.
        """
        self.prepare([
            {'id': 'a', 'x': 40, 'y': 50, 'width': 40, 'height': 20},
            {'id': 'b', 'x': 100, 'y': 90, 'width': 40, 'height': 20},
        ])
        viewport = self.canvas.viewport()
        QTest.mouseClick(
            viewport, Qt.MouseButton.LeftButton,
            pos=self.canvas.mapFromScene(QPointF(50, 60)),
        )
        QTest.mouseClick(
            viewport, Qt.MouseButton.LeftButton, Qt.KeyboardModifier.ControlModifier,
            pos=self.canvas.mapFromScene(QPointF(114, 100)),
        )
        self.assertEqual(self.canvas.selected_ids, ['a', 'b'])
        self.assertEqual(self.commits.count(), 0)
        self.move((50, 60), (70, 96))
        self.assertEqual(self.commits.count(), 1)
        self.assertEqual(self.commits.at(0)[0], [
            {'id': 'a', 'x': 60, 'y': 86, 'width': 40, 'height': 20},
            {'id': 'b', 'x': 120, 'y': 126, 'width': 40, 'height': 20},
        ])

    def test_rubber_band_selects_contained_widgets_without_a_geometry_commit(self) -> None:
        """Contain a subset of a group without selecting the whole group.

        Returns:
            None: Scene selection contains only the two enclosed widget IDs.
        """
        self.prepare([
            {'id': 'a', 'x': 40, 'y': 50, 'width': 40, 'height': 20, 'group_id': 'g'},
            {'id': 'b', 'x': 100, 'y': 90, 'width': 40, 'height': 20, 'group_id': 'g'},
            {'id': 'c', 'x': 240, 'y': 160, 'width': 40, 'height': 20, 'group_id': 'g'},
        ], [{'id': 'g', 'x': 0, 'y': 0}])
        self.move((10, 20), (170, 140))
        self.assertEqual(self.canvas.selected_ids, ['a', 'b'])
        self.assertEqual(self.commits.count(), 0)

    def test_escape_cancels_an_active_resize(self) -> None:
        """Cancel temporary geometry without creating an undo transaction.

        Returns:
            None: Restores the selected rectangle and emits no committed edit.
        """
        self.prepare([
            {'id': 'w', 'x': 80, 'y': 80, 'width': 100, 'height': 40},
        ])
        self.canvas.select_ids(['w'])
        view = self.canvas.viewport()
        start = self.canvas.mapFromScene(QPointF(180, 120))
        end = self.canvas.mapFromScene(QPointF(204, 132))
        QTest.mousePress(view, Qt.MouseButton.LeftButton, pos=start)
        QTest.mouseMove(view, end)
        self.assertEqual(self.canvas._items['w'].geometry().width(), 124)
        QTest.keyClick(self.canvas, Qt.Key.Key_Escape)
        QTest.mouseRelease(view, Qt.MouseButton.LeftButton, pos=end)
        self.assertEqual(self.canvas._items['w'].geometry().getRect(), (80, 80, 100, 40))
        self.assertEqual(self.commits.count(), 0)

    def test_equal_gap_guides_and_snapping_are_independently_enabled(self) -> None:
        """Show equal-space marks without snap and snap without painting guides.

        Returns:
            None: The placed position follows exactly the active option.
        """
        widgets = [
            {'id': 'left', 'x': 40, 'y': 80, 'width': 24, 'height': 24},
            {'id': 'middle', 'x': 100, 'y': 80, 'width': 24, 'height': 24},
            {'id': 'right', 'x': 180, 'y': 80, 'width': 24, 'height': 24},
        ]
        self.prepare(widgets)
        start = self.canvas.mapFromScene(QPointF(112, 90))
        end = self.canvas.mapFromScene(QPointF(126, 90))
        self.canvas.set_options(False, False, True, False)
        view = self.canvas.viewport()
        QTest.mousePress(view, Qt.MouseButton.LeftButton, pos=start)
        QTest.mouseMove(view, end)
        self.application.processEvents()
        spacing = next(guide for guide in self.canvas._guides if guide.spacing)
        self.assertEqual(tuple(line.length() for line in spacing.lines), (46, 46))
        with_guides = self.canvas.grab().toImage()
        self.canvas.set_options(False, False, False, False)
        without_guides = self.canvas.grab().toImage()
        self.assertFalse(with_guides.isNull())
        self.assertNotEqual(with_guides, without_guides)
        QTest.mouseRelease(view, Qt.MouseButton.LeftButton, pos=end)
        self.assertEqual(self.commits.at(0)[0][0]['x'], 114)
        self.assertFalse(self.canvas._guides)
        self.prepare(widgets)
        self.canvas.set_options(False, False, False, True)
        self.move((112, 90), (126, 90))
        self.assertEqual(self.commits.at(1)[0][0]['x'], 110)
        self.assertFalse(self.canvas._guides)

    def test_canvas_center_and_grid_targets_resolve_in_scene_pixels(self) -> None:
        """Align to a true canvas center and optionally snap with a hidden grid.

        Returns:
            None: The two unrelated controls each produce their own target.
        """
        widgets = [{'id': 'w', 'x': 100, 'y': 80, 'width': 32, 'height': 20}]
        self.prepare(widgets)
        self.canvas.set_options(True, False, False, True)
        self.move((112, 90), (198, 90))
        self.assertEqual(self.commits.at(0)[0][0]['x'], 184)
        self.prepare(widgets)
        self.canvas.set_options(False, True, False, False)
        self.move((112, 90), (127, 99))
        self.assertEqual(self.commits.at(1)[0][0]['x'], 120)
        self.assertEqual(self.commits.at(1)[0][0]['y'], 96)

    def test_resize_snaps_the_trailing_edge_without_moving_the_anchor(self) -> None:
        """Snap one resize edge to an adjacent widget on the virtual canvas.

        Returns:
            None: The snap changes width without modifying top-left geometry.
        """
        self.prepare([
            {'id': 'w', 'x': 80, 'y': 80, 'width': 100, 'height': 40},
            {'id': 'target', 'x': 200, 'y': 80, 'width': 60, 'height': 40},
        ])
        self.canvas.set_options(False, False, False, True)
        self.canvas.select_ids(['w'])
        self.move((180, 120), (203, 120))
        self.assertEqual(self.commits.at(0)[0], [
            {'id': 'w', 'x': 80, 'y': 80, 'width': 120, 'height': 40},
        ])

    def test_drop_reports_original_canvas_coordinates_at_custom_zoom(self) -> None:
        """A dragged catalog item arrives at virtual rather than viewport pixels.

        Returns:
            None: Emits the widget kind and known scene position through Qt.
        """
        self.prepare([])
        position = self.canvas.mapFromScene(QPointF(180, 120))
        event = QWheelEvent(
            QPointF(position), QPointF(self.canvas.viewport().mapToGlobal(position)),
            QPoint(), QPoint(0, 120), Qt.MouseButton.NoButton,
            Qt.KeyboardModifier.NoModifier, Qt.ScrollPhase.ScrollUpdate, False,
        )
        self.application.sendEvent(self.canvas.viewport(), event)
        self.assertGreater(self.canvas.transform().m11(), 1)
        before = self.canvas.transform()
        self.canvas.set_profile({'width': 400, 'height': 300})
        self.assertEqual(self.canvas.transform(), before)

        position = self.canvas.mapFromScene(QPointF(180, 120))
        expected = self.canvas.mapToScene(position)
        mime = QMimeData()
        mime.setData(WIDGET_MIME, b'altitude')
        dropped = QSignalSpy(self.canvas.itemDropped)
        event = QDropEvent(
            QPointF(position), Qt.DropAction.CopyAction, mime,
            Qt.MouseButton.LeftButton, Qt.KeyboardModifier.NoModifier,
        )
        self.canvas.dropEvent(event)
        self.assertTrue(event.isAccepted())
        self.assertEqual(dropped.at(0), ['altitude', expected.x(), expected.y()])
