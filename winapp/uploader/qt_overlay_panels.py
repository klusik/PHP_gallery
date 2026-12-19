# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay_panels.py
# Module Type: Qt overlay designer panels
# Purpose: Present the native profile tree, widget library and property fields.
# Responsibilities: Translate native editing gestures into discrete, typed
#   designer commands and expose inherited property state.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from dataclasses import dataclass
from typing import TypeAlias

from PySide6.QtCore import QMimeData, QPoint, QSize, QSignalBlocker, Qt, Signal
from PySide6.QtGui import QColor, QDrag, QDragEnterEvent, QDragMoveEvent, QDropEvent
from PySide6.QtWidgets import (
    QApplication, QCheckBox, QColorDialog, QComboBox, QDialog, QDoubleSpinBox,
    QDialogButtonBox, QFormLayout, QHBoxLayout, QInputDialog, QLabel, QLineEdit, QListWidget,
    QListWidgetItem, QPlainTextEdit, QPushButton, QScrollArea, QSpinBox,
    QTabWidget, QTreeWidget, QVBoxLayout, QWidget,
)

from .localization import gettext, gettext_noop
from .overlay.profile_schema import (
    DEFAULT_CANVAS_HEIGHT, DEFAULT_CANVAS_WIDTH, DEFAULT_OVERSHOOT,
    DEFAULT_TRANSITION_MS, MAX_CANVAS_SIZE, MAX_LANDING_SECONDS, MAX_MAP_ZOOM,
    MAX_NAME_LENGTH, MAX_OVERSHOOT, MAX_POSITION, MAX_STYLE_SIZE,
    MAX_TRANSITION_MS, MIN_MAP_ZOOM, canvas_has_overflow, resize_canvas,
)
from .overlay.runtime import OverlayPortError, OverlayRuntime
from .overlay.scenarios import SCENARIOS, TEST_FLIGHT
from .qt_overlay_layout import PHASES, Element, Phase, Profile, ancestry, elements, is_locked
from .qt_theme import ActionButton, qt_icon

ROLE_ID = Qt.ItemDataRole.UserRole
ROLE_TYPE = Qt.ItemDataRole.UserRole + 1
WIDGET_MIME = "application/x-php-gallery-overlay-widget"
PROFILE_MIME = "application/x-php-gallery-overlay-profile-node"
Value: TypeAlias = str | int | float | bool

# Match the shared interface's compact tool spacing and keep scrolling in
# property pages rather than clipping controls at small desktop sizes.
# Type: int. Units: device-independent pixels. Scope: Qt overlay panels.
# Consumers: OverlayInspector. Rationale: align labels with native controls.
PANEL_SPACING = 6

# Reserve space for native decoration and the desktop around a new dialog.
# Type: int. Units: device-independent pixels per edge. Scope: Overlay dialogs.
# Consumers: fit_overlay_dialog. Rationale: initial placement fits before the
# window manager has reported the real frame, including on small work areas.
DIALOG_SCREEN_INSET = 20

# Give multiline text a readable line and room to edit several lines.
# Type: QSize. Units: device-independent pixels. Scope: Overlay static text.
# Consumers: OverlayInspector._choose_text. Rationale: profiles can contain
# multiple paragraphs, which otherwise open in Qt's compact input dialog.
STATIC_TEXT_DIALOG_SIZE = QSize(560, 320)


class OverlayTestControls(QWidget):
    """Operate the shared synthetic flight from the editor or OBS setup."""

    changed = Signal(bool)
    error = Signal(str)

    def __init__(self, runtime: OverlayRuntime, parent: QWidget | None = None) -> None:
        """Build the same scenario chooser and test action in both surfaces.

        Args:
            runtime (OverlayRuntime): Owner of the single synthetic flight.
            parent (QWidget | None): The Qt surface containing these controls.
        Returns:
            None: Renders the current scenario without activating it.
        """
        super().__init__(parent)
        self.runtime = runtime
        captions = {
            **dict(PHASES),
            TEST_FLIGHT: gettext_noop("Automatic flight"),
            "missing_data": gettext_noop("Missing data"),
            "stale": gettext_noop("Stale data"),
        }
        row = QHBoxLayout(self)
        row.setContentsMargins(0, 0, 0, 0)
        row.setSpacing(PANEL_SPACING)
        self.scenario = QComboBox()
        self.scenario.setAccessibleName(gettext("Synthetic scenario"))
        for scenario in (TEST_FLIGHT, *SCENARIOS):
            self.scenario.addItem(gettext(captions[scenario]), scenario)
        self.scenario.currentIndexChanged.connect(self._change_scenario)
        row.addWidget(self.scenario)
        self.toggle = ActionButton(gettext("Test flight"), self._toggle)
        row.addWidget(self.toggle)
        self.refresh()

    def refresh(self) -> None:
        """Reflect the runtime selection after a change from either surface.

        Returns:
            None: Preserves this chooser's next selection while the test is idle.
        """
        active = self.runtime.scenario
        if active is not None:
            with QSignalBlocker(self.scenario):
                self.scenario.setCurrentIndex(self.scenario.findData(active))
        self.toggle.setText(gettext("Stop test") if active is not None else gettext("Test flight"))

    def _toggle(self) -> None:
        """Start the selected flight example or stop synthetic data.

        Returns:
            None: Signals whether this action just started a test flight.
        """
        starting = self.runtime.scenario is None
        self._activate(self.scenario.currentData() if starting else None, started=starting)

    def _change_scenario(self, _index: int) -> None:
        """Change the scenario only when synthetic output is already active.

        Args:
            _index (int): New scenario chooser index.
        Returns:
            None: Keeps an idle selection ready for the next explicit start.
        """
        if self.runtime.scenario is not None:
            self._activate(self.scenario.currentData())

    def _activate(self, scenario: str | None, *, started: bool = False) -> None:
        """Apply a test change without changing draft or published selection.

        Args:
            scenario (str | None): Selected synthetic example, or None to stop.
            started (bool): Whether the operator is starting an idle test.
        Returns:
            None: Reports a failure or notifies the two native presentations.
        """
        try:
            self.runtime.set_scenario(scenario)
        except OverlayPortError as error:
            self.error.emit(gettext("Overlay port {port} is unavailable.").format(port=error.port))
        except (OSError, ValueError):
            self.error.emit(gettext("Could not start the overlay source."))
        else:
            self.changed.emit(started)
        self.refresh()


def fit_overlay_dialog(dialog: QDialog, preferred: QSize | None = None) -> None:
    """Place a new or reopened normal dialog within its screen's work area.

    Args:
        dialog (QDialog): Dialog whose layout and window frame are measured.
        preferred (QSize | None): Initial content size, or None to retain the
            current size and placement when they fit.
    Returns:
        None: Updates normal geometry while keeping the dialog resizable.
    """
    if dialog.isMaximized() or dialog.isFullScreen():
        return
    frame = dialog.frameGeometry()
    parent = dialog.parentWidget()
    screen = QApplication.screenAt(frame.center()) if preferred is None else None
    screen = screen or (parent.screen() if parent is not None else dialog.screen())
    available = screen.availableGeometry()
    decoration = frame.size() - dialog.size()
    size = dialog.size()
    if preferred is not None:
        available = available.adjusted(
            DIALOG_SCREEN_INSET, DIALOG_SCREEN_INSET,
            -DIALOG_SCREEN_INSET, -DIALOG_SCREEN_INSET,
        )
        hint = dialog.sizeHint()
        size = QSize(
            preferred.width() or hint.width(), preferred.height() or hint.height(),
        ).expandedTo(dialog.minimumSizeHint())
    dialog.resize(size.boundedTo(available.size() - decoration))
    frame_size = dialog.size() + decoration
    origin = frame.topLeft()
    if preferred is not None or not available.intersects(frame):
        center = parent.window().frameGeometry().center() if parent is not None else available.center()
        origin = center - QPoint(frame_size.width() // 2, frame_size.height() // 2)
    dialog.move(
        max(available.left(), min(origin.x(), available.right() - frame_size.width() + 1)),
        max(available.top(), min(origin.y(), available.bottom() - frame_size.height() + 1)),
    )


# Native control ranges mirror the overlay profile's virtual-pixel, color
# channel and animation units. The persistence owner validates publication.
# Type: tuple[int, int, int]. Units: selected property units, min/max/decimals.
# Scope: OverlayInspector. Consumers: geometry, appearance and content controls.
# Rationale: display large layouts and allow subpixel positions where needed.
POSITION_RANGE = (-MAX_POSITION, MAX_POSITION, 2)
SIZE_RANGE = (1, MAX_CANVAS_SIZE, 2)
OPACITY_RANGE = (0, 1, 2)
FONT_RANGE = (1, MAX_STYLE_SIZE, 0)
DECORATION_RANGE = (0, MAX_STYLE_SIZE, 0)
FADE_RANGE = (0, MAX_TRANSITION_MS, 0)
OVERSHOOT_RANGE = (0, MAX_OVERSHOOT, 2)
DURATION_RANGE = (1, MAX_LANDING_SECONDS, 0)
ZOOM_RANGE = (MIN_MAP_ZOOM, MAX_MAP_ZOOM, 2)

# Type: tuple[tuple[int, int], ...]. Units: canvas pixels.
# Scope: Overlay Designer and OBS Setup. Consumers: CanvasSizeDialog.
# Rationale: offer common streaming canvases along with custom dimensions.
PRESETS = (
    (1280, 720), (DEFAULT_CANVAS_WIDTH, DEFAULT_CANVAS_HEIGHT), (2560, 1440),
    (2560, 1080), (3440, 1440), (3840, 2160),
)


class CanvasSizeDialog(QDialog):
    """Choose one pixel size and how to carry existing layout geometry forward."""

    def __init__(
        self, profile: Profile, parent: QWidget, private: Profile | None = None,
    ) -> None:
        """Build the same canvas size control for both Overlay entry points.

        Args:
            profile (Profile): Layout currently shown on the invoking surface.
            parent (QWidget): Overlay surface on the relevant display.
            private (Profile | None): Separate recoverable draft to consider
                when sizing an OBS publication.
        Returns:
            None: Waits for the user to confirm the proposed size and fit.
        """
        super().__init__(parent)
        self.setWindowTitle(gettext("Canvas size"))
        self._profile = profile
        self._private = private
        outer = QVBoxLayout(self)
        form = QFormLayout()
        form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
        outer.addLayout(form)
        self.preset = QComboBox()
        self.preset.addItem(gettext("Custom"), None)
        for width, height in PRESETS:
            self.preset.addItem(f"{width} × {height}", (width, height))
        screen = parent.screen()
        if screen is not None and screen.devicePixelRatio() == 1.0:
            size = screen.size()
            if 1 <= size.width() <= MAX_CANVAS_SIZE and 1 <= size.height() <= MAX_CANVAS_SIZE:
                self.preset.addItem(
                    gettext("Current display ({width} × {height})").format(
                        width=size.width(), height=size.height(),
                    ), (size.width(), size.height()),
                )
        self.preset.setAccessibleName(gettext("Canvas preset"))
        self.preset.setCurrentIndex(self._preset_index((profile["width"], profile["height"])))
        self.preset.activated.connect(self._select_preset)
        form.addRow(gettext("Canvas preset"), self.preset)
        self.width_field = QSpinBox()
        self.height_field = QSpinBox()
        for label, field, key in (
            (gettext("Canvas width"), self.width_field, "width"),
            (gettext("Canvas height"), self.height_field, "height"),
        ):
            field.setRange(1, MAX_CANVAS_SIZE)
            field.setValue(profile[key])
            field.setAccessibleName(label)
            field.valueChanged.connect(self._dimensions_changed)
            form.addRow(label, field)
        self.fit = QComboBox()
        self.fit.addItem(gettext("Fit layout proportionally"), True)
        self.fit.addItem(gettext("Keep pixel positions and sizes"), False)
        self.fit.currentIndexChanged.connect(self._update_warning)
        form.addRow(gettext("Existing layout"), self.fit)
        hint = QLabel(gettext(
            "Use the same width and height in the OBS Browser Source. "
            "These usually match the OBS Base Canvas.",
        ))
        hint.setWordWrap(True)
        outer.addWidget(hint)
        self.warning = QLabel()
        self.warning.setWordWrap(True)
        self.warning.setObjectName("status")
        outer.addWidget(self.warning)
        buttons = QDialogButtonBox(QDialogButtonBox.StandardButton.Cancel)
        buttons.button(QDialogButtonBox.StandardButton.Cancel).setText(gettext("Cancel"))
        buttons.addButton(gettext("Set size"), QDialogButtonBox.ButtonRole.AcceptRole)
        buttons.accepted.connect(self.accept)
        buttons.rejected.connect(self.reject)
        outer.addWidget(buttons)
        self._update_warning()

    def _select_preset(self, index: int) -> None:
        """Apply paired dimensions from the chosen preset.

        Args:
            index (int): Activated preset row.
        Returns:
            None: Updates the two fields or focuses the custom input.
        """
        pair = self.preset.itemData(index)
        if pair is None:
            self.width_field.setFocus()
            self.width_field.selectAll()
        else:
            with QSignalBlocker(self.width_field), QSignalBlocker(self.height_field):
                self.width_field.setValue(pair[0])
                self.height_field.setValue(pair[1])
        self._update_warning()

    def _dimensions_changed(self) -> None:
        """Reflect typed dimensions in the preset chooser.

        Returns:
            None: Updates size preview and the potential clipping warning.
        """
        self.preset.setCurrentIndex(self._preset_index(self.values()[:2]))
        self._update_warning()

    def _preset_index(self, dimensions: tuple[int, int]) -> int:
        """Find a preset using value comparison of the native combo row data.

        Args:
            dimensions (tuple[int, int]): Current width and height in canvas pixels.
        Returns:
            int: Matching row index, or the Custom row for unmatched dimensions.
        """
        return next((
            index for index in range(self.preset.count())
            if self.preset.itemData(index) == dimensions
        ), 0)

    def _update_warning(self) -> None:
        """Show clipping before accepting the new size and layout policy.

        Returns:
            None: Updates the warning for the publication and any private draft.
        """
        profiles = (self._profile,) if self._private is None else (self._profile, self._private)
        overflow = any(canvas_has_overflow(resize_canvas(item, *self.values())) for item in profiles)
        self.warning.setText(
            gettext("Some widgets extend beyond the canvas in at least one layout.") if overflow else "",
        )
        self.warning.setVisible(overflow)

    def values(self) -> tuple[int, int, bool]:
        """Read the selected canvas dimensions and layout strategy.

        Returns:
            tuple[int, int, bool]: Width, height and whether to fit the layout.
        """
        return self.width_field.value(), self.height_field.value(), self.fit.currentData()

WIDGETS = {
    "flight": (gettext_noop("Flight information"), "info"),
    "departure": (gettext_noop("Departure"), "location"),
    "destination": (gettext_noop("Destination"), "location"),
    "aircraft": (gettext_noop("Aircraft"), "info"),
    "callsign": (gettext_noop("Flight number and callsign"), "info"),
    "airline": (gettext_noop("Airline"), "info"),
    "altitude": (gettext_noop("Altitude"), "upload"),
    "agl": (gettext_noop("Height above ground"), "upload"),
    "ias": (gettext_noop("Indicated airspeed"), "next"),
    "ground_speed": (gettext_noop("Ground speed"), "next"),
    "mach": (gettext_noop("Mach"), "next"),
    "vertical_speed": (gettext_noop("Vertical speed"), "upload"),
    "heading": (gettext_noop("Heading"), "location"),
    "track": (gettext_noop("Track"), "location"),
    "phase": (gettext_noop("Flight phase"), "list"),
    "flight_time": (gettext_noop("Flight time"), "recording"),
    "progress": (gettext_noop("Route progress"), "list"),
    "eta": (gettext_noop("Estimated arrival"), "recording"),
    "remaining_time": (gettext_noop("Time remaining"), "recording"),
    "remaining_distance": (gettext_noop("Distance remaining"), "location"),
    "temperature": (gettext_noop("Ambient temperature"), "info"),
    "wind": (gettext_noop("Wind"), "next"),
    "text": (gettext_noop("Static text"), "list"),
    "image": (gettext_noop("Image or logo"), "fit"),
    "separator": (gettext_noop("Separator"), "remove"),
    "shape": (gettext_noop("Shape"), "fit"),
    "map": (gettext_noop("Map"), "location"),
    "landing": (gettext_noop("Landing analysis"), "recording"),
    "statistics": (gettext_noop("Flight statistics"), "list"),
}


@dataclass(frozen=True)
class Field:
    """Describe one inspector property, its input shape and inheritance."""

    section: str
    key: str
    title: str
    default: Value
    options: tuple[tuple[str, Value], ...] = ()
    number_range: tuple[float, float, int] | None = None
    color: bool = False
    kinds: tuple[str, ...] = ()


LAYOUT_FIELDS = (
    Field("element", "name", gettext_noop("Name"), ""),
    Field("element", "x", "X", 0, number_range=POSITION_RANGE),
    Field("element", "y", "Y", 0, number_range=POSITION_RANGE),
    Field("element", "width", gettext_noop("Width"), 1, number_range=SIZE_RANGE),
    Field("element", "height", gettext_noop("Height"), 1, number_range=SIZE_RANGE),
    Field("element", "visible", gettext_noop("Visible"), True),
    Field("element", "locked", gettext_noop("Lock geometry"), False),
)
STYLE_FIELDS = (
    Field("style", "font_family", gettext_noop("Font family"), "sans-serif"),
    Field("style", "font_size", gettext_noop("Font size"), 24, number_range=FONT_RANGE),
    Field("style", "font_weight", gettext_noop("Font weight"), 600, options=(
        (gettext_noop("Normal"), 400), (gettext_noop("Medium"), 500),
        (gettext_noop("Semibold"), 600), (gettext_noop("Bold"), 700),
        (gettext_noop("Heavy"), 800),
    )),
    Field("style", "color", gettext_noop("Text color"), "#ffffff", color=True),
    Field("style", "background", gettext_noop("Background"), "transparent", color=True),
    Field("style", "opacity", gettext_noop("Opacity"), 1, number_range=OPACITY_RANGE),
    Field("style", "padding", gettext_noop("Padding"), 8, number_range=DECORATION_RANGE),
    Field("style", "spacing", gettext_noop("Spacing"), 4, number_range=DECORATION_RANGE),
    Field("style", "border_color", gettext_noop("Border color"), "transparent", color=True),
    Field("style", "border_width", gettext_noop("Border width"), 0, number_range=DECORATION_RANGE),
    Field("style", "radius", gettext_noop("Corner radius"), 0, number_range=DECORATION_RANGE),
    Field("style", "units", gettext_noop("Units"), "aviation", options=(
        (gettext_noop("Aviation"), "aviation"), (gettext_noop("Metric"), "metric"),
    )),
)
CONTENT_FIELDS = (
    Field("settings", "label", gettext_noop("Label"), ""),
    Field("settings", "hide_unavailable", gettext_noop("Hide when unavailable"), False),
    Field("settings", "text", gettext_noop("Text"), "", kinds=("text",)),
    Field("settings", "framing", gettext_noop("Framing"), "route", options=(
        (gettext_noop("Full route"), "route"), (gettext_noop("Follow aircraft"), "follow"),
    ), kinds=("map",)),
    Field("settings", "zoom_mode", gettext_noop("Map zoom"), "auto", options=(
        (gettext_noop("Automatic"), "auto"), (gettext_noop("Fixed"), "fixed"),
    ), kinds=("map",)),
    Field("settings", "zoom", gettext_noop("Zoom factor"), 1, number_range=ZOOM_RANGE, kinds=("map",)),
    Field("settings", "orientation", gettext_noop("Orientation"), "north", options=(
        (gettext_noop("North Up"), "north"), (gettext_noop("Track Up"), "track"),
    ), kinds=("map",)),
    Field("settings", "show_planned", gettext_noop("Show planned route"), True, kinds=("map",)),
    Field("settings", "show_flown", gettext_noop("Show flown track"), True, kinds=("map",)),
    Field("settings", "show_aircraft", gettext_noop("Show aircraft"), True, kinds=("map",)),
    Field("settings", "planned_color", gettext_noop("Planned route color"), "#9cc9ff", color=True, kinds=("map",)),
    Field("settings", "flown_color", gettext_noop("Flown track color"), "#57e4a5", color=True, kinds=("map",)),
    Field("settings", "aircraft_color", gettext_noop("Aircraft color"), "#ffffff", color=True, kinds=("map",)),
    Field("settings", "duration", gettext_noop("Display time (seconds)"), 45, number_range=DURATION_RANGE, kinds=("landing",)),
    Field("transitions", "fade_in_ms", gettext_noop("Fade in (ms)"), DEFAULT_TRANSITION_MS, number_range=FADE_RANGE),
    Field("transitions", "fade_out_ms", gettext_noop("Fade out (ms)"), DEFAULT_TRANSITION_MS, number_range=FADE_RANGE),
    Field("transitions", "move_ms", gettext_noop("Movement (ms)"), DEFAULT_TRANSITION_MS, number_range=FADE_RANGE),
    Field("transitions", "easing", gettext_noop("Movement easing"), "spring", options=(
        (gettext_noop("Spring"), "spring"), (gettext_noop("Ease"), "ease"),
        (gettext_noop("Ease in"), "ease-in"), (gettext_noop("Ease out"), "ease-out"),
        (gettext_noop("Ease in and out"), "ease-in-out"), (gettext_noop("Linear"), "linear"),
    )),
    Field("transitions", "overshoot", gettext_noop("Movement overshoot"), DEFAULT_OVERSHOOT, number_range=OVERSHOOT_RANGE),
)


class ProfileTree(QTreeWidget):
    """Provide one native folder/profile drag or Ctrl-drag copy gesture."""

    move_requested = Signal(str, object, bool)

    def __init__(self) -> None:
        """Create a compact tree that delegates storage changes to the designer.

        Returns:
            None: Accepts only its own profile or folder drag payloads.
        """
        super().__init__()
        self.setHeaderHidden(True)
        self.setUniformRowHeights(True)
        self.setAccessibleName(gettext("Overlay profiles"))
        self.setToolTip(gettext("Drag to move. Hold Ctrl while dropping to copy."))
        self.setDragEnabled(True)
        self.setAcceptDrops(True)
        self.setDropIndicatorShown(True)

    def startDrag(self, supportedActions: Qt.DropAction) -> None:
        """Start a drag with native move and copy cursors.

        Args:
            supportedActions (Qt.DropAction): Actions offered by the tree.
        Returns:
            None: The drop path resolves the selected action and target.
        """
        item = self.currentItem()
        if item is None:
            return
        data = QMimeData()
        data.setData(PROFILE_MIME, item.data(0, ROLE_ID).encode())
        drag = QDrag(self)
        drag.setMimeData(data)
        drag.exec(Qt.DropAction.MoveAction | Qt.DropAction.CopyAction, Qt.DropAction.MoveAction)

    def dragEnterEvent(self, event: QDragEnterEvent) -> None:
        """Accept only a source in this same profile tree.

        Args:
            event (QDragEnterEvent): Potential profile hierarchy drag.
        Returns:
            None: Rejects unrelated drops.
        """
        if event.source() is self and event.mimeData().hasFormat(PROFILE_MIME):
            event.acceptProposedAction()
        else:
            event.ignore()

    def dragMoveEvent(self, event: QDragMoveEvent) -> None:
        """Expose the current destination and native copy indicator.

        Args:
            event (QDragMoveEvent): Pointer movement with current modifiers.
        Returns:
            None: Accepts an internal drag and applies the Ctrl copy action.
        """
        if event.source() is self and event.mimeData().hasFormat(PROFILE_MIME):
            copying = bool(event.modifiers() & Qt.KeyboardModifier.ControlModifier)
            super().dragMoveEvent(event)
            event.setDropAction(Qt.DropAction.CopyAction if copying else Qt.DropAction.MoveAction)
            event.accept()
        else:
            event.ignore()

    def dropEvent(self, event: QDropEvent) -> None:
        """Emit an intentional move or independent copy into the target folder.

        Args:
            event (QDropEvent): Native drop with source and modifiers.
        Returns:
            None: Sends one request without changing model rows optimistically.
        """
        if event.source() is not self or not event.mimeData().hasFormat(PROFILE_MIME):
            event.ignore()
            return
        item = self.itemAt(event.position().toPoint())
        if item is not None and item.data(0, ROLE_TYPE) != "folder":
            item = item.parent()
        target = item.data(0, ROLE_ID) if item else None
        identity = bytes(event.mimeData().data(PROFILE_MIME)).decode()
        copying = bool(event.modifiers() & Qt.KeyboardModifier.ControlModifier)
        event.setDropAction(Qt.DropAction.CopyAction if copying else Qt.DropAction.MoveAction)
        event.accept()
        self.move_requested.emit(identity, target, copying)


class WidgetLibrary(QListWidget):
    """Display searchable themed widget entries and drag stable type keys."""

    def __init__(self) -> None:
        """Fill the library with the common WinApp action artwork.

        Returns:
            None: Items are keyboard-activatable and drag-enabled.
        """
        super().__init__()
        self.setAccessibleName(gettext("Overlay widgets"))
        self.setDragEnabled(True)
        self.setUniformItemSizes(True)
        for key, (title, icon) in WIDGETS.items():
            item = QListWidgetItem(qt_icon(icon), gettext(title))
            item.setData(ROLE_ID, key)
            self.addItem(item)

    def search(self, query: str) -> None:
        """Show only localized names matching the entered query.

        Args:
            query (str): Whole or partial label, case insensitive.
        Returns:
            None: Keeps library identities fixed while filtering.
        """
        normalized = query.strip().casefold()
        for index in range(self.count()):
            item = self.item(index)
            item.setHidden(normalized not in item.text().casefold())

    def startDrag(self, supportedActions: Qt.DropAction) -> None:
        """Drag a selected widget type without modifying its library entry.

        Args:
            supportedActions (Qt.DropAction): Actions offered by the list.
        Returns:
            None: The canvas gets a reusable widget type identifier.
        """
        item = self.currentItem()
        if item is not None:
            mime = QMimeData()
            mime.setData(WIDGET_MIME, item.data(ROLE_ID).encode())
            drag = QDrag(self)
            drag.setMimeData(mime)
            drag.exec(Qt.DropAction.CopyAction)


@dataclass
class _Control:
    """Hold the native editor and inheritance affordance for a field."""

    spec: Field
    form: QFormLayout
    row: QWidget
    label: QLabel
    editor: QWidget
    reset: ActionButton


def _color_from_css(value: str) -> QColor:
    """Read an existing overlay foreground or alpha-aware background.

    Args:
        value (str): Transparent or a literal CSS hex value.
    Returns:
        QColor: Native picker color with preserved alpha.
    """
    if len(value) == len("#RGBA") and value.startswith("#"):
        value = "#" + "".join(channel * 2 for channel in value[1:])
    if len(value) == len("#RRGGBBAA") and value.startswith("#"):
        value = "#" + value[-2:] + value[1:-2]
    return QColor(value)


def _css_color(color: QColor) -> str:
    """Return a CSS color string in RGBA hex order.

    Args:
        color (QColor): Accepted native picker result.
    Returns:
        str: Literal CSS hex with an optional trailing alpha byte.
    """
    rgb = color.name(QColor.NameFormat.HexRgb)
    return rgb if color.alphaF() == 1 else f"{rgb}{color.alpha():02x}"


class OverlayInspector(QTabWidget):
    """Edit a layout target using regular Qt fields and reset buttons."""

    modified = Signal(str, str, object, bool)
    asset_requested = Signal()
    clear_asset_requested = Signal()
    canvas_size_requested = Signal()
    reset_phase_requested = Signal()

    def __init__(self) -> None:
        """Build the inspector pages and register transaction-level edits.

        Returns:
            None: Controls are synchronized by set_target.
        """
        super().__init__()
        self.setAccessibleName(gettext("Overlay properties"))
        self._controls: list[_Control] = []
        self._syncing = False
        for caption, fields in (
            (gettext("Layout"), LAYOUT_FIELDS),
            (gettext("Appearance"), STYLE_FIELDS),
            (gettext("Content"), CONTENT_FIELDS),
        ):
            host = QWidget()
            outer = QVBoxLayout(host)
            outer.setContentsMargins(PANEL_SPACING, PANEL_SPACING, PANEL_SPACING, PANEL_SPACING)
            outer.setSpacing(PANEL_SPACING)
            form = QFormLayout()
            form.setRowWrapPolicy(QFormLayout.RowWrapPolicy.WrapLongRows)
            form.setSpacing(PANEL_SPACING)
            outer.addLayout(form)
            if fields is LAYOUT_FIELDS:
                self.canvas_size = ActionButton("", self.canvas_size_requested.emit, icon="fit")
                self.canvas_size.setAccessibleName(gettext("Change canvas size"))
                self.canvas_size.setToolTip(gettext("Change canvas size"))
                form.addRow(gettext("Canvas size"), self.canvas_size)
            for spec in fields:
                self._add_field(form, spec)
            if fields is LAYOUT_FIELDS:
                self.reset_phase = ActionButton(gettext("Reset phase overrides"), self.reset_phase_requested.emit)
                outer.addWidget(self.reset_phase)
            if fields is CONTENT_FIELDS:
                self.asset = ActionButton(gettext("Choose image…"), self.asset_requested.emit, icon="fit")
                self.clear_asset = ActionButton(gettext("Reset image"), self.clear_asset_requested.emit, icon="back")
                outer.addWidget(self.asset)
                outer.addWidget(self.clear_asset)
            outer.addStretch(1)
            scroll = QScrollArea()
            scroll.setWidgetResizable(True)
            scroll.setWidget(host)
            scroll.setFrameShape(QScrollArea.Shape.NoFrame)
            self.addTab(scroll, caption)

    def _add_field(self, form: QFormLayout, spec: Field) -> None:
        """Create a native field with an adjacent contextual inheritance reset.

        Args:
            form (QFormLayout): Owning property page form.
            spec (Field): Property name, localized caption and admissible shape.
        Returns:
            None: Registers the control for profile or element synchronization.
        """
        label = QLabel(gettext(spec.title))
        row = QWidget()
        content = QHBoxLayout(row)
        content.setContentsMargins(0, 0, 0, 0)
        content.setSpacing(PANEL_SPACING)
        editor = self._editor(spec)
        editor.setAccessibleName(gettext(spec.title))
        label.setBuddy(editor)
        content.addWidget(editor, 1)
        reset = ActionButton(
            gettext("Reset to inherited value"),
            lambda: self.modified.emit(spec.section, spec.key, spec.default, True),
            icon="back", icon_only=True,
        )
        content.addWidget(reset)
        form.addRow(label, row)
        self._controls.append(_Control(spec, form, row, label, editor, reset))

    def _emit(self, spec: Field, value: Value) -> None:
        """Forward accepted native edit events and ignore field synchronization.

        Args:
            spec (Field): Edited field.
            value (Value): Scalar value accepted by the native control.
        Returns:
            None: Emits at most one edit on an input commit.
        """
        if not self._syncing:
            self.modified.emit(spec.section, spec.key, value, False)

    def _editor(self, spec: Field) -> QWidget:
        """Create the native widget matching a property's data type.

        Args:
            spec (Field): Property type, optional choices and input bounds.
        Returns:
            QWidget: Text, numeric, choice, toggle or native color control.
        """
        if spec.color:
            color = QPushButton()
            color.clicked.connect(lambda: self._choose_color(spec, color))
            return color
        if spec.key == "text":
            multiline = QPushButton(gettext("Edit text…"))
            multiline.clicked.connect(lambda: self._choose_text(spec, multiline))
            return multiline
        if spec.options:
            choice = QComboBox()
            for title, value in spec.options:
                choice.addItem(gettext(title), value)
            choice.activated.connect(lambda index: self._emit(spec, choice.itemData(index)))
            return choice
        if isinstance(spec.default, bool):
            checkbox = QCheckBox()
            checkbox.toggled.connect(lambda checked: self._emit(spec, checked))
            return checkbox
        if spec.number_range:
            minimum, maximum, decimals = spec.number_range
            if decimals:
                number = QDoubleSpinBox()
                number.setDecimals(decimals)
                number.setRange(minimum, maximum)
                if maximum <= 1:
                    number.setSingleStep(10 ** -decimals)
            else:
                number = QSpinBox()
                number.setRange(int(minimum), int(maximum))
            number.setKeyboardTracking(False)
            number.editingFinished.connect(lambda: self._finish_number(spec, number))
            return number
        text = QLineEdit()
        text.setMaxLength(MAX_NAME_LENGTH)
        text.editingFinished.connect(
            lambda: self._emit(spec, text.text()) if text.isModified() else None,
        )
        return text

    def _finish_number(self, spec: Field, number: QSpinBox | QDoubleSpinBox) -> None:
        """Publish edited numbers without inventing overrides on focus changes.

        Args:
            spec (Field): Current numeric field.
            number (QSpinBox | QDoubleSpinBox): Native numeric editor.
        Returns:
            None: Forwards only a change from the displayed value.
        """
        value = number.value()
        if value != number.property("overlayInitialValue"):
            self._emit(spec, value)

    def _choose_color(self, spec: Field, button: QPushButton) -> None:
        """Open the system color picker for one appearance property.

        Args:
            spec (Field): Selected appearance field.
            button (QPushButton): Control carrying the current CSS literal.
        Returns:
            None: Emits a valid color only after explicit picker acceptance.
        """
        color = QColorDialog.getColor(
            _color_from_css(button.property("overlayColor")), self,
            gettext(spec.title), QColorDialog.ColorDialogOption.ShowAlphaChannel,
        )
        if color.isValid():
            self._emit(spec, _css_color(color))

    def _choose_text(self, spec: Field, button: QPushButton) -> None:
        """Edit custom static text, preserving multiple lines and whitespace.

        Args:
            spec (Field): Static text content property.
            button (QPushButton): Control carrying the currently displayed text.
        Returns:
            None: Commits the accepted plain text as one transaction.
        """
        dialog = QInputDialog(self)
        dialog.setWindowTitle(gettext("Static text"))
        dialog.setLabelText(gettext("Text"))
        dialog.setOption(QInputDialog.InputDialogOption.UsePlainTextEditForTextInput)
        dialog.setOkButtonText(gettext("Save"))
        dialog.setCancelButtonText(gettext("Cancel"))
        dialog.setTextValue(button.property("overlayText"))
        dialog.findChild(QPlainTextEdit).setLineWrapMode(QPlainTextEdit.LineWrapMode.WidgetWidth)
        fit_overlay_dialog(dialog, STATIC_TEXT_DIALOG_SIZE)
        if dialog.exec() == QDialog.DialogCode.Accepted:
            self._emit(spec, dialog.textValue())

    def _set_value(self, control: _Control, value: Value) -> None:
        """Paint one editor's effective value without creating a transaction.

        Args:
            control (_Control): Native property row and its property spec.
            value (Value): Resolved scalar from the current target.
        Returns:
            None: updates the native control in its own display format.
        """
        editor = control.editor
        if isinstance(editor, QCheckBox):
            editor.setChecked(bool(value))
        elif isinstance(editor, QComboBox):
            choice_count = len(control.spec.options)
            if editor.count() > choice_count:
                editor.removeItem(choice_count)
            index = editor.findData(value)
            if index < 0:
                editor.addItem(str(value), value)
                index = choice_count
            editor.setCurrentIndex(index)
        elif isinstance(editor, QDoubleSpinBox):
            editor.setValue(float(value))
            editor.setProperty("overlayInitialValue", editor.value())
        elif isinstance(editor, QSpinBox):
            editor.setValue(int(value))
            editor.setProperty("overlayInitialValue", editor.value())
        elif isinstance(editor, QLineEdit):
            editor.setText(str(value))
        elif control.spec.key == "text":
            editor.setProperty("overlayText", value)
        else:
            editor.setProperty("overlayColor", str(value))
            editor.setText(gettext("Transparent") if value == "transparent" else str(value))

    def set_target(self, profile: Profile, effective: Profile, identities: list[str], phase: Phase) -> None:
        """Reflect base or scoped values and the user's current selection.

        Args:
            profile (Profile): Draft with sparse overrides.
            effective (Profile): Effective layout resolved for the current phase.
            identities (list[str]): Zero, one or several selected stable IDs.
            phase (Phase): Edit scope or None for base layout.
        Returns:
            None: Updates fields, reset controls and group lock affordances.
        """
        self._syncing = True
        try:
            self._show_target(profile, effective, identities, phase)
        finally:
            self._syncing = False

    def _show_target(self, profile: Profile, effective: Profile, identities: list[str], phase: Phase) -> None:
        """Synchronize native visibility and effective values for selected objects.

        Args:
            profile (Profile): Editable profile with ordered elements and overrides.
            effective (Profile): Effective element geometry, style and settings.
            identities (list[str]): Current layer selection.
            phase (Phase): Sparse override scope or None.
        Returns:
            None: Refreshes compact property rows and markers.
        """
        by_id = elements(effective)
        identity = identities[0] if len(identities) == 1 else None
        entry = by_id.get(identity, {})
        kind = entry.get("kind")
        profile_scope = not identities
        form = self._controls[0].form
        form.setRowVisible(self.canvas_size, profile_scope)
        self.canvas_size.setText(f"{profile['width']} × {profile['height']}")
        override = profile["overrides"].get(phase, {}).get(identity, {})
        self.reset_phase.setVisible(
            any(entry in profile["overrides"].get(phase, {}) for entry in identities),
        )
        self.asset.setVisible(kind == "image")
        self.clear_asset.setVisible(kind == "image")
        self.clear_asset.setEnabled(bool(
            entry.get("settings", {}).get("asset")
            if phase is None else override.get("settings", {}).get("asset")
        ))
        inherited_style = dict(profile["theme"])
        if identity in by_id:
            for parent in reversed(ancestry(by_id, identity)):
                inherited_style.update(by_id[parent].get("style", {}))
        for control in self._controls:
            spec = control.spec
            visible = self._visible(spec, profile_scope, entry, kind, phase)
            control.form.setRowVisible(control.row, visible)
            if not visible:
                continue
            value, explicit = self._value(
                spec, profile, entry, override, inherited_style, phase,
            )
            self._set_value(control, value)
            geometry = spec.section == "element" and spec.key in {"x", "y", "width", "height"}
            control.editor.setEnabled(not geometry or not is_locked(by_id, identity))
            inherited = not explicit and (
                spec.section == "style" or phase is not None and bool(entry)
            )
            suffix = gettext(" (inherited)") if inherited else ""
            control.label.setText(gettext(spec.title) + suffix)
            resettable = spec.section == "style" or phase is not None and bool(entry)
            control.reset.setVisible(resettable and explicit)
            control.reset.setEnabled(control.editor.isEnabled())

    @staticmethod
    def _visible(
        spec: Field, profile_scope: bool, entry: Element, kind: str | None,
        phase: Phase,
    ) -> bool:
        """Decide whether a property applies to the selected target.

        Args:
            spec (Field): Property declared in the inspector schema.
            profile_scope (bool): True if no layers are selected.
            entry (Element): Effective selected widget or group, or empty.
            kind (str | None): Selected widget kind, absent for a group.
            phase (Phase): Active sparse override scope or None.
        Returns:
            bool: True when the field edits a legitimate current target.
        """
        if spec.section == "transitions":
            return profile_scope
        if spec.section == "style":
            return profile_scope or bool(entry)
        if not entry:
            return False
        if spec.section == "settings":
            return kind is not None and (not spec.kinds or kind in spec.kinds)
        if spec.key in {"name", "locked"}:
            return phase is None
        return spec.key not in {"width", "height"} or kind is not None

    @staticmethod
    def _value(
        spec: Field, profile: Profile, entry: Element, override: Element,
        inherited_style: dict[str, Value], phase: Phase,
    ) -> tuple[Value, bool]:
        """Resolve the control value and whether it is explicit in the scope.

        Args:
            spec (Field): Current field's name, category and fallback.
            profile (Profile): Editable profile including common theme defaults.
            entry (Element): One effective widget/group or an empty mapping.
            override (Element): Current phase's sparse properties for the element.
            inherited_style (dict[str, Value]): Merged theme and ancestor style.
            phase (Phase): Current override scope or None for base editing.
        Returns:
            tuple[Value, bool]: Display scalar and flag for explicit ownership.
        """
        key, section = spec.key, spec.section
        if section == "transitions":
            return profile["transitions"].get(key, spec.default), True
        if not entry:
            return profile["theme"].get(key, spec.default), key in profile["theme"]
        if section == "element":
            return entry.get(key, spec.default), phase is None or key in override
        properties = entry.get(section, {})
        fallback = inherited_style.get(key, spec.default) if section == "style" else spec.default
        explicit = key in (override.get(section, {}) if phase else properties)
        return properties.get(key, fallback), explicit
