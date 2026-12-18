# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_canvas.py
# Module Type: Qt overlay geometry editor
# Purpose: Edit overlay widget and group geometry on a zoomable canvas.
# Responsibilities:
#   - Render authoring-only grids, guides, selections, and resize handles.
#   - Keep pointer geometry in virtual canvas pixels independent of display scale.
#   - Emit committed geometry changes and accept library widget drops.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Provide a native graphics canvas for overlay layout editing."""

from dataclasses import dataclass
from math import ceil
from typing import Any

from PySide6.QtCore import QLineF, QPoint, QPointF, QRectF, QSignalBlocker, Qt, Signal
from PySide6.QtGui import (
    QBrush, QColor, QDragEnterEvent, QDragMoveEvent, QDropEvent, QKeyEvent,
    QMouseEvent, QPainter, QPen, QResizeEvent, QWheelEvent,
)
from PySide6.QtWidgets import (
    QGraphicsItem, QGraphicsRectItem, QGraphicsScene, QGraphicsView,
    QStyleOptionGraphicsItem, QWidget,
)

from .overlay.profile_schema import MAX_CANVAS_SIZE, MAX_POSITION
from .ui_palette import PALETTE

# Purpose: Give independent grid snapping and grid paint a shared spacing.
# Type: float. Units: virtual pixels. Scope: one overlay canvas.
# Consumers: OverlayCanvas. Rationale: match the designer's standard grid.
GRID_SPACING = 24.0
# Purpose: Make guides equally easy to acquire at different zoom levels.
# Type: float. Units: logical pixels. Scope: one pointer gesture.
# Consumers: OverlayCanvas. Rationale: fixed interaction distance on screen.
SNAP_TOLERANCE = 8.0
# Purpose: Keep the resize target usable without covering small widgets.
# Type: float. Units: logical pixels. Scope: one selected widget.
# Consumers: OverlayCanvas. Rationale: preserve a predictable native hit area.
HANDLE_SIZE = 8.0
# Purpose: Make an empty group selectable at its logical origin.
# Type: float. Units: virtual pixels. Scope: one empty overlay group.
# Consumers: OverlayCanvas. Rationale: match one alignment-grid cell.
EMPTY_GROUP_SIDE = GRID_SPACING
# Purpose: Keep temporary pointer resize geometry publishable.
# Type: float. Units: virtual pixels. Scope: one widget dimension.
# Consumers: OverlayCanvas. Rationale: a widget needs a positive visible extent.
MIN_WIDGET_SIDE = 1.0
# Purpose: Give the empty authoring view a standard video coordinate space.
# Type: tuple[int, int]. Units: virtual pixels. Scope: one unbound canvas.
# Consumers: OverlayCanvas. Rationale: match the standard 1080p starter profile.
DEFAULT_CANVAS_SIZE = (1920, 1080)
# Purpose: Bound wheel zoom and preserve useful detail at each step.
# Type: tuple[float, float, float]. Units: scale factors.
# Scope: one canvas viewport. Consumers: OverlayCanvas.
# Rationale: zoom stays usable even for the smallest and largest profiles.
ZOOM_LIMITS = (0.025, 8.0, 1.15)
# Purpose: Suppress transactions for floating-point round-trip jitter.
# Type: float. Units: virtual pixels. Scope: one committed geometry property.
# Consumers: OverlayCanvas. Rationale: subpixel noise is invisible at any zoom.
GEOMETRY_EPSILON = 1e-6

WIDGET_MIME = 'application/x-php-gallery-overlay-widget'


@dataclass(frozen=True)
class _Guide:
    """Describe one nearby alignment or equal-spacing match."""

    correction: float
    lines: tuple[QLineF, ...]
    spacing: bool = False


@dataclass(frozen=True)
class _Gesture:
    """Capture immutable geometry before an interactive move or resize."""

    origin: QPointF
    bounds: QRectF
    anchors: dict[str, QPointF]
    roots: tuple[str, ...]
    resize_id: str | None = None


class _CanvasRect(QGraphicsRectItem):
    """Represent an overlay element at its actual virtual scene anchor."""

    def __init__(
        self, record: dict[str, Any], group: bool, ancestors: tuple[str, ...],
        anchor: QPointF, locked: bool,
    ) -> None:
        """Create a selectable widget or group outline with an inherited anchor.

        Args:
            record (dict[str, Any]): Profile element containing an ID, optional
                name and local coordinates. Widgets also supply dimensions.
            group (bool): Whether the rectangle outlines a group of widgets.
            ancestors (tuple[str, ...]): Group IDs from nearest to outermost.
            anchor (QPointF): Effective anchor in virtual scene coordinates.
            locked (bool): Effective geometry lock, including ancestor locks.
        Returns:
            None: The graphics item is ready for scene ownership.
        """
        super().__init__()
        self.identity = record['id']
        self.group = group
        self.ancestors = ancestors
        self.locked = locked
        self.local_anchor = QPointF(record['x'], record['y'])
        self.setPos(anchor)
        self.setFlag(QGraphicsItem.GraphicsItemFlag.ItemIsSelectable, True)
        self.label = record.get('name') or record.get('kind') or self.identity
        self.setToolTip(self.label)
        color = PALETTE['muted'] if group or locked else PALETTE['focus']
        pen = QPen(QColor(color), 1.0)
        pen.setCosmetic(True)
        if group:
            pen.setStyle(Qt.PenStyle.DashLine)
        else:
            self.setRect(0, 0, record['width'], record['height'])
            self.setBrush(QBrush(QColor(PALETTE['surface_alt'])))
        self.setPen(pen)

    def geometry(self) -> QRectF:
        """Return the authoring rectangle without stroke decoration.

        Returns:
            QRectF: Current virtual canvas geometry independent of pen width.
        """
        return self.rect().translated(self.pos())

    def paint(
        self, painter: QPainter, option: QStyleOptionGraphicsItem,
        widget: QWidget | None = None,
    ) -> None:
        """Paint each widget's label within its geometry when it fits.

        Args:
            painter (QPainter): Qt painter in local item coordinates.
            option (QStyleOptionGraphicsItem): Current item selection and exposure.
            widget (QWidget | None): Rendering viewport, if supplied by Qt.
        Returns:
            None: Draws a widget label without changing item hit geometry.
        """
        super().paint(painter, option, widget)
        if not self.group:
            _paint_item_label(painter, self.rect(), self.label)


class OverlayCanvas(QGraphicsView):
    """Edit virtual canvas geometry and expose committed selection changes."""

    geometryChanged = Signal(list)
    selectionChanged = Signal(list)
    itemDropped = Signal(str, float, float)

    def __init__(self, parent: QWidget | None = None) -> None:
        """Create an empty overlay authoring canvas.

        Args:
            parent (QWidget | None): Optional Qt parent widget.
        Returns:
            None: The view is ready to receive a profile.
        """
        super().__init__(parent)
        self._scene = QGraphicsScene(self)
        self.setScene(self._scene)
        self._canvas = QRectF(0, 0, *DEFAULT_CANVAS_SIZE)
        self._scene.setSceneRect(self._canvas)
        self._items: dict[str, _CanvasRect] = {}
        self._selection: list[str] = []
        self._show_grid = True
        self._snap_grid = False
        self._show_guides = True
        self._snap_objects = True
        self._auto_fit = True
        self._fitting = False
        self._owns_press = False
        self._gesture: _Gesture | None = None
        self._guides: tuple[_Guide, ...] = ()
        self.setRenderHint(QPainter.RenderHint.Antialiasing)
        self.setDragMode(QGraphicsView.DragMode.RubberBandDrag)
        self.setRubberBandSelectionMode(Qt.ItemSelectionMode.ContainsItemShape)
        self.setAcceptDrops(True)
        self.setBackgroundBrush(QColor(PALETTE['scrim']))
        self.setTransformationAnchor(QGraphicsView.ViewportAnchor.AnchorUnderMouse)
        self.setResizeAnchor(QGraphicsView.ViewportAnchor.AnchorViewCenter)
        self._scene.selectionChanged.connect(self._selection_changed)

    @property
    def selected_ids(self) -> list[str]:
        """Return selected element identities, including hidden layer selections.

        Returns:
            list[str]: Selected widget and group IDs in stable request order.
        """
        return self._selection.copy()

    def select_ids(self, ids: list[str]) -> None:
        """Select requested identities for synchronized layer controls.

        Args:
            ids (list[str]): Widget and group IDs to select.
        Returns:
            None: Updates selection and emits one change after synchronization.
        """
        selection = list(dict.fromkeys(identity for identity in ids if identity in self._items))
        wanted = set(selection)
        with QSignalBlocker(self._scene):
            for identity, item in self._items.items():
                item.setSelected(identity in wanted and item.isVisible())
        if selection != self._selection:
            self._selection = selection
            self.selectionChanged.emit(self.selected_ids)
        self.viewport().update()

    def set_profile(self, profile: dict[str, Any]) -> None:
        """Load effective profile geometry and resolve nested group presentation.

        Args:
            profile (dict[str, Any]): Effective canvas width and height, ordered
                widget records and group records with local x/y and parent IDs.
        Returns:
            None: Rebuilds the scene while preserving usable zoom and selection.
        """
        size = (profile.get('width', DEFAULT_CANVAS_SIZE[0]),
                profile.get('height', DEFAULT_CANVAS_SIZE[1]))
        resized = size != (self._canvas.width(), self._canvas.height())
        self._canvas = QRectF(0, 0, *size)
        self._gesture = None
        self._guides = ()
        with QSignalBlocker(self._scene):
            self._scene.clear()
            self._items.clear()
            self._scene.setSceneRect(self._canvas)
            groups = {record['id']: record for record in profile.get('groups', [])}
            layers = profile.get('widgets', [])
            for order, record in enumerate(layers):
                self._add_item(record, groups, order)
            for order, record in enumerate(groups.values(), start=len(layers)):
                self._add_item(record, groups, order, group=True)
            self._refresh_group_bounds()
        self.select_ids(self._selection)
        if self._auto_fit or resized:
            self.fit_canvas()
        self.viewport().update()

    def _add_item(
        self, record: dict[str, Any], groups: dict[str, dict[str, Any]], order: int,
        *, group: bool = False,
    ) -> None:
        """Place one record with its effective ancestor offsets and protections.

        Args:
            record (dict[str, Any]): Widget or group ID, geometry and flags.
            groups (dict[str, dict[str, Any]]): Group ID to parent and geometry record.
            order (int): Back-to-front paint order for this item.
            group (bool): Whether the record is a group rather than a widget.
        Returns:
            None: Adds the resolved item to the canvas.
        """
        anchor = QPointF(record['x'], record['y'])
        ancestors: list[str] = []
        locked = bool(record.get('locked'))
        visible = bool(record.get('visible', True))
        parent_id = record.get('group_id')
        seen = {record['id']}
        while parent_id in groups and parent_id not in seen:
            parent = groups[parent_id]
            seen.add(parent_id)
            ancestors.append(parent_id)
            anchor += QPointF(parent['x'], parent['y'])
            locked = locked or bool(parent.get('locked'))
            visible = visible and bool(parent.get('visible', True))
            parent_id = parent.get('group_id')
        item = _CanvasRect(record, group, tuple(ancestors), anchor, locked)
        item.setZValue(order)
        self._scene.addItem(item)
        item.setVisible(visible)
        self._items[item.identity] = item

    def _refresh_group_bounds(self) -> None:
        """Outline the visible descendants of each group at their live positions.

        Returns:
            None: Updates derived group rectangles without moving their anchors.
        """
        bounds: dict[str, QRectF] = {}
        for item in self._items.values():
            if item.group or not item.isVisible():
                continue
            geometry = item.geometry()
            for group_id in item.ancestors:
                bounds[group_id] = (
                    bounds[group_id].united(geometry)
                    if group_id in bounds else geometry
                )
        for item in self._items.values():
            if item.group:
                group_bounds = bounds.get(item.identity)
                item.setRect(
                    group_bounds.translated(-item.x(), -item.y())
                    if group_bounds is not None
                    else QRectF(0, 0, EMPTY_GROUP_SIDE, EMPTY_GROUP_SIDE)
                )

    def set_options(
        self, show_grid: bool, snap_grid: bool, show_guides: bool, snap_objects: bool,
    ) -> None:
        """Set independent editor grid and smart guide controls.

        Args:
            show_grid (bool): Whether to paint the editor grid.
            snap_grid (bool): Whether manipulated geometry snaps to grid lines.
            show_guides (bool): Whether to paint nearby alignment guides.
            snap_objects (bool): Whether geometry snaps to nearby objects.
        Returns:
            None: Applies appearance and snapping options to authoring only.
        """
        self._show_grid, self._snap_grid = show_grid, snap_grid
        self._show_guides, self._snap_objects = show_guides, snap_objects
        self.viewport().update()

    def fit_canvas(self) -> None:
        """Fit the full composition into the current viewport.

        Returns:
            None: Updates visual zoom while preserving virtual geometry.
        """
        if self._fitting:
            return
        self._fitting = True
        self._auto_fit = True
        try:
            self.fitInView(self._canvas, Qt.AspectRatioMode.KeepAspectRatio)
        finally:
            self._fitting = False

    def resizeEvent(self, event: QResizeEvent) -> None:
        """Refit automatic zoom after viewport resizing.

        Args:
            event (QResizeEvent): Native graphics view resize event.
        Returns:
            None: Leaves a manually zoomed viewport at its chosen scale.
        """
        super().resizeEvent(event)
        if self._auto_fit:
            self.fit_canvas()

    def wheelEvent(self, event: QWheelEvent) -> None:
        """Zoom the preview while preserving virtual-pixel coordinates.

        Args:
            event (QWheelEvent): Native wheel event.
        Returns:
            None: Changes only the viewport transformation.
        """
        delta = event.angleDelta().y()
        if delta:
            step = ZOOM_LIMITS[2]
            self.zoom_by(step if delta > 0 else 1 / step)
            event.accept()
        else:
            super().wheelEvent(event)

    def zoom_by(self, factor: float) -> None:
        """Adjust manual zoom without moving any canvas geometry.

        Args:
            factor (float): Positive multiplier for the current view scale.
        Returns:
            None: Keeps the chosen scale through profile edits and resizes.
        """
        minimum, maximum, _ = ZOOM_LIMITS
        current = self.transform().m11()
        scale = min(maximum, max(minimum, current * factor)) / current
        self._auto_fit = False
        self.scale(scale, scale)

    def _selection_changed(self) -> None:
        """Publish native rubber-band selection to the inspector and layer tree.

        Returns:
            None: Synchronizes the logical selection with Qt scene items.
        """
        self.select_ids([
            identity for identity, item in self._items.items() if item.isSelected()
        ])

    def drawBackground(self, painter: QPainter, rect: QRectF) -> None:
        """Paint the virtual canvas and its optional editor-only grid.

        Args:
            painter (QPainter): Qt painter in virtual scene coordinates.
            rect (QRectF): Visible scene area that needs repainting.
        Returns:
            None: Draws authoring aids behind the overlay element rectangles.
        """
        super().drawBackground(painter, rect)
        area = self._canvas.intersected(rect)
        painter.fillRect(area, QColor(PALETTE['background']))
        if not self._show_grid or area.isEmpty():
            return
        painter.setPen(QPen(QColor(PALETTE['line']), 0))
        left, top, right, bottom = area.getCoords()
        x = ceil(left / GRID_SPACING) * GRID_SPACING
        y = ceil(top / GRID_SPACING) * GRID_SPACING
        while x < right:
            painter.drawLine(QLineF(x, top, x, bottom))
            x += GRID_SPACING
        while y < bottom:
            painter.drawLine(QLineF(left, y, right, y))
            y += GRID_SPACING

    def drawForeground(self, painter: QPainter, rect: QRectF) -> None:
        """Paint selection handles and guides on the authoring view.

        Args:
            painter (QPainter): Qt painter in virtual scene coordinates.
            rect (QRectF): Visible scene area that needs repainting.
        Returns:
            None: Decorations stay outside the published overlay renderer.
        """
        super().drawForeground(painter, rect)
        painter.save()
        if len(self._selection) == 1:
            item = self._items[self._selection[0]]
            if item.group and item.isVisible():
                _paint_item_label(painter, item.geometry(), item.label)
        painter.setPen(QPen(QColor(PALETTE['focus']), 0))
        if self._show_guides:
            for guide in self._guides:
                for line in guide.lines:
                    painter.drawLine(line)
                    if guide.spacing:
                        self._paint_spacing(painter, line)
        handle = self._resize_handle()
        if handle is not None:
            painter.setBrush(QColor(PALETTE['primary']))
            painter.drawRect(handle)
        painter.restore()

    def _paint_spacing(self, painter: QPainter, span: QLineF) -> None:
        """Mark both limits and the virtual-pixel length of an equal gap.

        Args:
            painter (QPainter): Foreground painter in scene coordinates.
            span (QLineF): Horizontal or vertical equal-spacing indicator.
        Returns:
            None: Draws short ticks and a native readable measurement.
        """
        scale = self.transform().m11()
        tick = HANDLE_SIZE / (2 * scale)
        dx, dy = (0, tick) if span.dy() == 0 else (tick, 0)
        for endpoint in (span.p1(), span.p2()):
            painter.drawLine(QLineF(
                endpoint.x() - dx, endpoint.y() - dy,
                endpoint.x() + dx, endpoint.y() + dy,
            ))
        painter.save()
        painter.translate(span.center())
        painter.scale(1 / scale, 1 / scale)
        caption = f'{span.length():.1f}'.removesuffix('.0')
        caption_x = (-painter.fontMetrics().horizontalAdvance(caption) / 2
                     if span.dy() == 0 else HANDLE_SIZE)
        caption_y = -HANDLE_SIZE if span.dy() == 0 else 0
        painter.drawText(QPointF(caption_x, caption_y), caption)
        painter.restore()

    def _resize_handle(self) -> QRectF | None:
        """Resolve the handle on the single selected editable widget.

        Returns:
            QRectF | None: Scene hit rectangle, or None without a resize target.
        """
        if len(self._selection) != 1:
            return None
        item = self._items[self._selection[0]]
        if item.group or item.locked or not item.isVisible():
            return None
        edge = HANDLE_SIZE / self.transform().m11()
        corner = item.geometry().bottomRight()
        return QRectF(corner.x() - edge / 2, corner.y() - edge / 2, edge, edge)

    def _hit_item(self, position: QPoint) -> _CanvasRect | None:
        """Find the most specific item a pointer actually intersects.

        Args:
            position (QPoint): Viewport position in native logical pixels.
        Returns:
            _CanvasRect | None: Topmost widget or nearby group border.
        """
        point = self.mapToScene(position)
        tolerance = HANDLE_SIZE / (2 * self.transform().m11())
        for item in self.items(position):
            if not isinstance(item, _CanvasRect):
                continue
            if not item.group:
                return item
            bounds = item.geometry().adjusted(tolerance, tolerance, -tolerance, -tolerance)
            if not bounds.isValid() or not bounds.contains(point):
                return item
        return None

    def mousePressEvent(self, event: QMouseEvent) -> None:
        """Start a resize, multi-object move or native rubber-band selection.

        Args:
            event (QMouseEvent): Native view pointer press.
        Returns:
            None: Captures one immutable gesture or delegates empty-space selection.
        """
        if event.button() != Qt.MouseButton.LeftButton:
            super().mousePressEvent(event)
            return
        position = event.position().toPoint()
        point = self.mapToScene(position)
        handle = self._resize_handle()
        if handle is not None and handle.contains(point):
            self._owns_press = True
            identity = self._selection[0]
            item = self._items[identity]
            self._gesture = _Gesture(
                point, item.geometry(), {identity: item.pos()}, (identity,), identity,
            )
            event.accept()
            return
        item = self._hit_item(position)
        if item is None:
            self.select_ids([])
            super().mousePressEvent(event)
            return
        self._owns_press = True
        selection = self.selected_ids
        additive = bool(event.modifiers() & Qt.KeyboardModifier.ControlModifier)
        if not additive:
            selected_ancestor = next(
                (identity for identity in selection if identity in item.ancestors),
                None,
            )
            if selected_ancestor is not None:
                item = self._items[selected_ancestor]
        if additive:
            if item.identity in selection:
                selection.remove(item.identity)
            else:
                selection.append(item.identity)
        elif item.identity not in selection:
            selection = [item.identity]
        self.select_ids(selection)
        if item.identity in selection and not item.locked:
            self._start_move(point)
        event.accept()

    def _start_move(self, origin: QPointF) -> None:
        """Resolve a multi-selection into independently editable root nodes.

        Args:
            origin (QPointF): Pointer press in virtual scene coordinates.
        Returns:
            None: Captures each affected item once and excludes locked roots.
        """
        selected = {
            identity for identity in self._selection
            if self._items[identity].isVisible() and not self._items[identity].locked
        }
        roots = tuple(
            identity for identity in self._selection if identity in selected
            and selected.isdisjoint(self._items[identity].ancestors)
        )
        if not roots:
            return
        root_ids = set(roots)
        bounds = QRectF()
        for identity in roots:
            bounds = bounds.united(self._items[identity].geometry())
        anchors = {
            identity: item.pos()
            for identity, item in self._items.items()
            if identity in root_ids or not root_ids.isdisjoint(item.ancestors)
        }
        self._gesture = _Gesture(origin, bounds, anchors, roots)

    def mouseMoveEvent(self, event: QMouseEvent) -> None:
        """Update temporary move or resize geometry and alignment guides.

        Args:
            event (QMouseEvent): Native view pointer movement.
        Returns:
            None: Paints the gesture without committing a profile revision.
        """
        if self._gesture is None:
            super().mouseMoveEvent(event)
            return
        point = self.mapToScene(event.position().toPoint())
        self._update_gesture(point)
        event.accept()

    def _update_gesture(self, point: QPointF) -> None:
        """Move the selection or resize its widget from the initial anchor.

        Args:
            point (QPointF): Current pointer in virtual scene coordinates.
        Returns:
            None: Synchronizes temporary geometry and group outlines.
        """
        gesture = self._gesture
        if gesture is None:
            return
        raw_delta = point - gesture.origin
        if gesture.resize_id is not None:
            proposed = QRectF(gesture.bounds)
            proposed.setWidth(_widget_side(proposed.width() + raw_delta.x()))
            proposed.setHeight(_widget_side(proposed.height() + raw_delta.y()))
            if not raw_delta.isNull():
                proposed = self._aligned(proposed, gesture.anchors, resize=True)
            self._items[gesture.resize_id].setRect(
                0, 0, proposed.width(), proposed.height(),
            )
        else:
            proposed = gesture.bounds.translated(raw_delta)
            if not raw_delta.isNull():
                proposed = self._aligned(proposed, gesture.anchors, resize=False)
            offset = proposed.topLeft() - gesture.bounds.topLeft()
            local = [self._items[identity].local_anchor for identity in gesture.roots]
            offset.setX(_bounded_delta(offset.x(), [anchor.x() for anchor in local]))
            offset.setY(_bounded_delta(offset.y(), [anchor.y() for anchor in local]))
            for identity, anchor in gesture.anchors.items():
                self._items[identity].setPos(anchor + offset)
        if raw_delta.isNull():
            self._guides = ()
        self._refresh_group_bounds()
        self.viewport().update()

    def _aligned(
        self, bounds: QRectF, moving: dict[str, QPointF], *, resize: bool,
    ) -> QRectF:
        """Project independent grid and object guides onto a proposed rectangle.

        Args:
            bounds (QRectF): Unsnapped selection or resize rectangle.
            moving (dict[str, QPointF]): Initial scene anchors keyed by affected ID.
            resize (bool): Whether only the trailing edges can move.
        Returns:
            QRectF: Candidate after enabled snapping on each axis.
        """
        targets = [
            item.geometry() for identity, item in self._items.items()
            if identity not in moving and item.isVisible() and not item.group
        ]
        guides: list[_Guide] = []
        corrections: list[float] = []
        for horizontal in (True, False):
            guide = None
            if self._show_guides or self._snap_objects:
                guide = self._nearest_guide(bounds, targets, horizontal, resize)
            if guide is not None:
                guides.append(guide)
            if guide is not None and self._snap_objects:
                corrections.append(guide.correction)
            elif self._snap_grid:
                if horizontal:
                    edge = bounds.right() if resize else bounds.left()
                else:
                    edge = bounds.bottom() if resize else bounds.top()
                corrections.append(round(edge / GRID_SPACING) * GRID_SPACING - edge)
            else:
                corrections.append(0)
        self._guides = tuple(guides) if self._show_guides else ()
        if not resize:
            return bounds.translated(*corrections)
        width = _widget_side(bounds.width() + corrections[0])
        height = _widget_side(bounds.height() + corrections[1])
        return QRectF(bounds.x(), bounds.y(), width, height)

    def _nearest_guide(
        self, bounds: QRectF, targets: list[QRectF], horizontal: bool, resize: bool,
    ) -> _Guide | None:
        """Find the nearest matching edges, centers or equal gaps on an axis.

        Args:
            bounds (QRectF): Proposed widget or group selection rectangle.
            targets (list[QRectF]): Stationary visible widget rectangles.
            horizontal (bool): Compare x coordinates when true, y otherwise.
            resize (bool): Compare trailing edge and moving center on resize.
        Returns:
            _Guide | None: Closest valid guide within a viewport-scaled tolerance.
        """
        first, last = _axis_range(bounds, horizontal)
        middle = (first + last) / 2
        cross_start, cross_end = _axis_range(self._canvas, not horizontal)
        tolerance = SNAP_TOLERANCE / self.transform().m11()
        candidates: list[_Guide] = []
        for target in [self._canvas, *targets]:
            start, end = _axis_range(target, horizontal)
            center = (start + end) / 2
            matches = [
                (start - last, start), (end - last, end),
                ((center - middle) * (2 if resize else 1), center),
            ]
            if not resize:
                matches.extend(((start - first, start), (end - first, end)))
            for correction, axis in matches:
                if abs(correction) > tolerance:
                    continue
                size = last - first + correction
                if resize and not MIN_WIDGET_SIDE <= size <= MAX_CANVAS_SIZE:
                    continue
                line = _guide_line(axis, cross_start, cross_end, horizontal)
                candidates.append(_Guide(correction, (line,)))
        if not resize:
            candidates.extend(
                guide for guide in self._spacing_guides(bounds, targets, horizontal)
                if abs(guide.correction) <= tolerance
            )
        return min(
            candidates, key=lambda guide: (abs(guide.correction), not guide.spacing),
            default=None,
        )

    @staticmethod
    def _spacing_guides(
        bounds: QRectF, targets: list[QRectF], horizontal: bool,
    ) -> list[_Guide]:
        """Propose equal spacing between neighbors or beyond the nearest pair.

        Args:
            bounds (QRectF): Raw proposed selection rectangle.
            targets (list[QRectF]): Stationary visible widget rectangles.
            horizontal (bool): Whether gaps are measured along x rather than y.
        Returns:
            list[_Guide]: Equal-gap candidates for this row or column.
        """
        first, last = _axis_range(bounds, horizontal)
        cross_first, cross_last = _axis_range(bounds, not horizontal)
        cross = (cross_first + cross_last) / 2
        size = last - first
        left: list[tuple[float, float]] = []
        right: list[tuple[float, float]] = []
        for target in targets:
            cross_start, cross_end = _axis_range(target, not horizontal)
            if cross_start >= cross_last or cross_end <= cross_first:
                continue
            start, end = _axis_range(target, horizontal)
            if end <= first:
                left.append((start, end))
            elif start >= last:
                right.append((start, end))
        left.sort(key=lambda span: span[1], reverse=True)
        right.sort()
        plans: list[tuple[float, tuple[float, float], tuple[float, float]]] = []
        if left and right:
            low, high = left[0][1], right[0][0]
            position = (high + low - size) / 2
            plans.append((position, (low, position), (position + size, high)))
        if len(left) > 1:
            low, high = left[1][1], left[0][0]
            position = left[0][1] + high - low
            plans.append((position, (low, high), (left[0][1], position)))
        if len(right) > 1:
            low, high = right[0][1], right[1][0]
            position = right[0][0] - (high - low) - size
            plans.append((position, (position + size, right[0][0]), (low, high)))
        return [
            _Guide(position - first, (
                _guide_line(cross, *previous, not horizontal),
                _guide_line(cross, *following, not horizontal),
            ), spacing=True)
            for position, previous, following in plans
            if previous[0] < previous[1] and following[0] < following[1]
        ]

    def mouseReleaseEvent(self, event: QMouseEvent) -> None:
        """Commit a single geometry transaction after pointer release.

        Args:
            event (QMouseEvent): Native view pointer release.
        Returns:
            None: Emits changed records once for the completed gesture.
        """
        if not self._owns_press or event.button() != Qt.MouseButton.LeftButton:
            super().mouseReleaseEvent(event)
            return
        self._owns_press = False
        gesture = self._gesture
        if gesture is not None:
            self._update_gesture(self.mapToScene(event.position().toPoint()))
            self._gesture = None
            self._guides = ()
            self.viewport().update()
            self._emit_geometry(gesture)
        event.accept()

    def _emit_geometry(self, gesture: _Gesture) -> None:
        """Emit changed root geometry expressed in local virtual coordinates.

        Args:
            gesture (_Gesture): Original geometry for the finished interaction.
        Returns:
            None: Sends one list of IDs and local coordinates to the editor.
        """
        changes: list[dict[str, str | float]] = []
        for identity in gesture.roots:
            item = self._items[identity]
            delta = item.pos() - gesture.anchors[identity]
            resized = gesture.resize_id == identity and (
                abs(item.rect().width() - gesture.bounds.width()) > GEOMETRY_EPSILON
                or abs(item.rect().height() - gesture.bounds.height()) > GEOMETRY_EPSILON
            )
            if (not resized and abs(delta.x()) <= GEOMETRY_EPSILON
                    and abs(delta.y()) <= GEOMETRY_EPSILON):
                continue
            item.local_anchor += delta
            change = {
                'id': identity, 'x': item.local_anchor.x(), 'y': item.local_anchor.y(),
            }
            if not item.group:
                change.update(width=item.rect().width(), height=item.rect().height())
            changes.append(change)
        if changes:
            self.geometryChanged.emit(changes)

    def keyPressEvent(self, event: QKeyEvent) -> None:
        """Allow Escape to cancel an active geometry gesture.

        Args:
            event (QKeyEvent): Native view keyboard press.
        Returns:
            None: Restores the initial gesture geometry or delegates the key.
        """
        gesture = self._gesture
        if gesture is None or event.key() != Qt.Key.Key_Escape:
            super().keyPressEvent(event)
            return
        self._update_gesture(gesture.origin)
        self._gesture = None
        event.accept()

    def dragEnterEvent(self, event: QDragEnterEvent) -> None:
        """Accept widget library drag payloads.

        Args:
            event (QDragEnterEvent): Native drag enter event.
        Returns:
            None: Accepts a drag from the widget library.
        """
        if event.mimeData().hasFormat(WIDGET_MIME):
            event.acceptProposedAction()
        else:
            event.ignore()

    def dragMoveEvent(self, event: QDragMoveEvent) -> None:
        """Track an accepted widget payload over the virtual canvas.

        Args:
            event (QDragMoveEvent): Native drag movement event.
        Returns:
            None: Accepts widget drops within the profile dimensions.
        """
        point = self.mapToScene(event.position().toPoint())
        if event.mimeData().hasFormat(WIDGET_MIME) and self._canvas.contains(point):
            event.acceptProposedAction()
        else:
            event.ignore()

    def dropEvent(self, event: QDropEvent) -> None:
        """Emit a dropped widget kind at virtual canvas coordinates.

        Args:
            event (QDropEvent): Native drop event.
        Returns:
            None: Gives the owner the widget kind and canvas creation point.
        """
        mime = event.mimeData()
        point = self.mapToScene(event.position().toPoint())
        if not mime.hasFormat(WIDGET_MIME) or not self._canvas.contains(point):
            event.ignore()
            return
        kind = bytes(mime.data(WIDGET_MIME)).decode('utf-8', 'replace').strip()
        if kind:
            self.itemDropped.emit(kind, point.x(), point.y())
            event.acceptProposedAction()
        else:
            event.ignore()


def _paint_item_label(painter: QPainter, bounds: QRectF, label: str) -> None:
    """Draw a legible, elided editor label inside the current item bounds.

    Args:
        painter (QPainter): Painter in the widget or group coordinate space.
        bounds (QRectF): Widget or group rectangle in painter coordinates.
        label (str): User's name or catalog label for this element.
    Returns:
        None: Draws text only when the screen rectangle can contain it.
    """
    scale = painter.worldTransform().m11()
    width = int(bounds.width() * scale - HANDLE_SIZE)
    if width <= 0:
        return
    painter.save()
    painter.translate(bounds.topLeft())
    painter.scale(1 / scale, 1 / scale)
    painter.setPen(QColor(PALETTE['ink']))
    metrics = painter.fontMetrics()
    inset = HANDLE_SIZE / 2
    if bounds.height() * scale >= metrics.height() + HANDLE_SIZE:
        caption = metrics.elidedText(label, Qt.TextElideMode.ElideRight, width)
        painter.drawText(QPointF(inset, metrics.ascent() + inset), caption)
    painter.restore()


def _widget_side(value: float) -> float:
    """Keep dragged widget dimensions within the profile schema limits.

    Args:
        value (float): Proposed virtual width or height.
    Returns:
        float: Side length between one pixel and the schema dimension limit.
    """
    return min(MAX_CANVAS_SIZE, max(MIN_WIDGET_SIDE, value))


def _bounded_delta(delta: float, anchors: list[float]) -> float:
    """Clamp group movement without changing relative selection spacing.

    Args:
        delta (float): Proposed translation along one virtual axis.
        anchors (list[float]): Nonempty local coordinates of movable roots.
    Returns:
        float: Largest accepted delta toward the proposed movement.
    """
    return min(MAX_POSITION - max(anchors), max(-MAX_POSITION - min(anchors), delta))


def _axis_range(rect: QRectF, horizontal: bool) -> tuple[float, float]:
    """Get ordered endpoints for one axis of a scene rectangle.

    Args:
        rect (QRectF): Virtual scene rectangle.
        horizontal (bool): Use x coordinates when true, y otherwise.
    Returns:
        tuple[float, float]: Leading and trailing edge coordinates.
    """
    return (rect.left(), rect.right()) if horizontal else (rect.top(), rect.bottom())


def _guide_line(
    coordinate: float, start: float, end: float, vertical: bool,
) -> QLineF:
    """Create an alignment line or gap indicator in scene coordinates.

    Args:
        coordinate (float): Fixed axis coordinate of the line.
        start (float): First varying endpoint coordinate.
        end (float): Last varying endpoint coordinate.
        vertical (bool): Whether the line varies along the y axis.
    Returns:
        QLineF: Scene-space line between the two supplied endpoints.
    """
    if vertical:
        return QLineF(coordinate, start, coordinate, end)
    return QLineF(start, coordinate, end, coordinate)
