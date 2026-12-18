# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_overlay.py
# Module Type: Qt overlay designer
# Purpose: Edit persistent OBS profiles from WinApp with independent drafts.
# Responsibilities: Coordinate profile management, widget placement, native
#   inspection, undo and redo, publication, and the shared browser preview.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

from copy import deepcopy
from dataclasses import dataclass
from math import isclose
from pathlib import Path
from threading import Event
from typing import TYPE_CHECKING, Callable

from PySide6.QtCore import QSize, QSignalBlocker, Qt, QTimer, QUrl, Signal
from PySide6.QtGui import QCloseEvent, QDesktopServices, QKeySequence, QShowEvent
from PySide6.QtWidgets import (
    QAbstractItemView, QComboBox, QDialog, QFileDialog, QHBoxLayout, QInputDialog,
    QLabel, QLineEdit, QListWidget, QMenu, QMessageBox, QSizePolicy, QSplitter,
    QTabWidget, QTreeWidget, QTreeWidgetItem, QVBoxLayout, QWidget,
)

from .localization import gettext, gettext_noop
from .overlay.profile_schema import DEFAULT_CANVAS_HEIGHT, DEFAULT_CANVAS_WIDTH, MAX_NAME_LENGTH
from .overlay.profile_templates import DEFAULT_STARTER_TEMPLATE
from .overlay.profiles import OverlayProfileStore
from .qt_overlay_canvas import OverlayCanvas
from .qt_overlay_layout import (
    LIBRARY_MARGIN, PHASES, LayoutHistory, Phase, Profile, add_group, ancestry, edit_field,
    effective_profile, elements, is_locked, new_widget, remove_elements, reorder,
    same_layout, ungroup,
)
from .qt_overlay_panels import (
    PANEL_SPACING, ROLE_ID, ROLE_TYPE, WIDGETS, OverlayInspector, OverlayTestControls,
    ProfileTree, Value, WidgetLibrary, fit_overlay_dialog,
)
from .qt_read_lane import QtReadLane
from .qt_theme import ActionButton, qt_icon

if TYPE_CHECKING:
    from .overlay.runtime import OverlayRuntime

# Keep the canvas central while letting both sidebars contract on small windows.
# Type: QSize, tuple[int, int, int] and tuple[int, int]. Units: logical pixels.
# Scope: initial Overlay Designer placement. Consumers: splitters and dialog.
# Rationale: make room for a wider canvas and localized inspector fields,
# with the layers and inspector independently adjustable.
DESIGNER_SIZE = QSize(1480, 850)
PANE_WIDTHS = (218, 920, 330)
LAYER_HEIGHTS = (215, 605)

# Give names and choices a readable line and revision history a useful list.
# Type: QSize. Units: logical pixels. Scope: Overlay profile dialogs.
# Consumers: name, destination, archive identity and published history.
# Rationale: keep short forms compact and show several historical layers.
PROFILE_INPUT_SIZE = QSize(420, 0)
HISTORY_SIZE = QSize(580, 420)
# Use symmetric zoom steps and keep controls reachable after extreme scrolling.
# Type: float. Units: viewport scale factor. Scope: preview editor zoom.
# Consumers: OverlayDesigner._zoom. Rationale: match one canvas wheel step.
ZOOM_STEP = 1.15
# Treat numeric scene-transform noise as the same authored position.
# Type: float. Units: virtual canvas pixels. Scope: one geometry commit.
# Consumers: OverlayDesigner.commit_geometry.
# Rationale: avoid creating unrelated phase overrides on pointer release.
GEOMETRY_ROUND_TRIP_TOLERANCE = 0.000001

EDITOR_ERRORS = (KeyError, OSError, RuntimeError, ValueError)
ARCHIVE_OPERATIONS = {
    "import": gettext_noop("Import a profile or folder…"),
    "restore": gettext_noop("Restore a backup…"),
    "export": gettext_noop("Export selected…"),
    "backup": gettext_noop("Back up all profiles…"),
}


@dataclass(frozen=True)
class _ArchiveResult:
    """Describe the outcome of an explicitly admitted archive command."""

    message: str
    reload_profiles: bool = False
    failed: bool = False


@dataclass(frozen=True)
class _WidgetPreview:
    """Keep an individual browser preview pinned to its profile and widget."""

    profile_id: str
    widget_id: str
    token: str


class OverlayDesigner(QDialog):
    """Own visual editing without admitting simulator or capture operations."""

    guide_requested = Signal(str, object)
    publication_changed = Signal()

    def __init__(
        self, store: OverlayProfileStore, runtime: "OverlayRuntime",
        parent: QWidget | None = None,
    ) -> None:
        """Compose the reusable, nonmodal designer and recover saved drafts.

        Args:
            store (OverlayProfileStore): Local profile and asset persistence.
            runtime (OverlayRuntime): Owner of local OBS output and preview routes.
            parent (QWidget | None): The application window, or None in tests.
        Returns:
            None: Opens no browser or published output on construction.
        """
        super().__init__(parent)
        self.setWindowTitle(gettext("Overlay Designer"))
        self.setWindowFlag(Qt.WindowType.WindowMaximizeButtonHint)
        self.setModal(False)
        self.store = store
        self.runtime = runtime
        self._draft: Profile | None = None
        self._published: Profile | None = None
        self._phase: Phase = None
        self._selection: list[str] = []
        self._preview_token: str | None = None
        self._widget_preview: _WidgetPreview | None = None
        self._follow_test = True
        self._histories: dict[str, LayoutHistory] = {}
        self._profile_nodes: dict[str, QTreeWidgetItem] = {}
        self._layer_nodes: dict[str, QTreeWidgetItem] = {}
        self._fit_pending = True
        self._opened = False
        self._live = False
        self._archive = QtReadLane[_ArchiveResult](
            self._receive_archive, self._finish_archive, self,
        )

        outer = QVBoxLayout(self)
        outer.setContentsMargins(PANEL_SPACING, PANEL_SPACING, PANEL_SPACING, PANEL_SPACING)
        outer.setSpacing(PANEL_SPACING)
        self._editor = QWidget()
        editor = QVBoxLayout(self._editor)
        editor.setContentsMargins(0, 0, 0, 0)
        editor.setSpacing(PANEL_SPACING)
        self._tools(editor)
        self._splitter = QSplitter(Qt.Orientation.Horizontal)
        self._splitter.setChildrenCollapsible(False)
        self._splitter.addWidget(self._left_pane())
        self._splitter.addWidget(self._layout_pane())
        self._splitter.addWidget(self._right_pane())
        self._splitter.setStretchFactor(1, 1)
        self._splitter.setSizes(PANE_WIDTHS)
        editor.addWidget(self._splitter, 1)
        outer.addWidget(self._editor, 1)
        self.status = QLabel()
        self.status.setTextFormat(Qt.TextFormat.PlainText)
        self.status.setObjectName("status")
        self.status.setWordWrap(True)
        outer.addWidget(self.status)
        self._refresh_profiles()
        self._load_profile(store.selected_profile_id)

    def _tools(self, editor: QVBoxLayout) -> None:
        """Build the publication controls and user-invoked preview actions.

        Args:
            editor (QVBoxLayout): Owning top-level designer content.
        Returns:
            None: Installs the toolbar above the profile and canvas panes.
        """
        tools = QHBoxLayout()
        tools.setSpacing(PANEL_SPACING)
        mode_label = QLabel(gettext("Mode"))
        self.mode = QComboBox()
        self.mode.setObjectName("overlayEditMode")
        self.mode.addItem(gettext("Draft"), False)
        self.mode.addItem(gettext("Live"), True)
        mode_label.setBuddy(self.mode)
        self.mode.activated.connect(self._change_mode)
        tools.addWidget(mode_label)
        tools.addWidget(self.mode)
        self.apply_button = ActionButton(gettext("Apply"), self.apply_draft, primary=True, icon="check")
        self.apply_button.setObjectName("overlayApply")
        tools.addWidget(self.apply_button)
        self.cancel_button = ActionButton(gettext("Discard draft"), self.discard_draft)
        tools.addWidget(self.cancel_button)
        self.undo_button = ActionButton(gettext("Undo"), lambda: self._traverse_history(False), icon="back", icon_only=True)
        self.undo_button.setShortcut(QKeySequence(QKeySequence.StandardKey.Undo))
        tools.addWidget(self.undo_button)
        self.redo_button = ActionButton(gettext("Redo"), lambda: self._traverse_history(True), icon="next", icon_only=True)
        self.redo_button.setShortcut(QKeySequence(QKeySequence.StandardKey.Redo))
        tools.addWidget(self.redo_button)
        tools.addStretch(1)
        self.preview_button = ActionButton(gettext("Browser preview"), self._open_preview, icon="external")
        self.preview_button.setObjectName("overlayBrowserPreview")
        tools.addWidget(self.preview_button)
        self.guide_button = ActionButton(gettext("OBS setup"), self._request_guide, icon="help")
        self.guide_button.setObjectName("overlayObsSetup")
        tools.addWidget(self.guide_button)
        editor.addLayout(tools)

    def _left_pane(self) -> QTabWidget:
        """Assemble separate profile and widget-library views in one column.

        Returns:
            QTabWidget: Compact workspace tab holding the two browse trees.
        """
        tabs = QTabWidget()
        profile_panel = QWidget()
        profiles_layout = QVBoxLayout(profile_panel)
        profiles_layout.setContentsMargins(0, PANEL_SPACING, 0, 0)
        profiles_layout.setSpacing(PANEL_SPACING)
        self.profiles = ProfileTree()
        self.profiles.currentItemChanged.connect(self._profile_selected)
        self.profiles.move_requested.connect(self._move_item)
        profiles_layout.addWidget(self.profiles, 1)
        profile_actions = QHBoxLayout()
        profile_actions.addWidget(ActionButton(gettext("New profile"), self._create_profile, icon="add"))
        menu = QMenu(self)
        for label, callback in (
            (gettext("New folder…"), self._create_folder),
            (gettext("Rename…"), self._rename_item),
            (gettext("Duplicate"), self._duplicate_item),
            (gettext("Move to folder…"), self._choose_folder),
            (gettext("Delete…"), self._delete_item),
            (gettext("Use for OBS"), self._activate_profile),
            (gettext("Published history…"), self._open_history),
        ):
            menu.addAction(label, callback)
        menu.addSeparator()
        menu.addAction(gettext("Expand all"), self.profiles.expandAll)
        menu.addAction(gettext("Collapse all"), self.profiles.collapseAll)
        menu.addSeparator()
        for key, title in ARCHIVE_OPERATIONS.items():
            menu.addAction(gettext(title), lambda checked=False, operation=key: self._archive_dialog(operation))
        menu_button = ActionButton(gettext("Profile actions"), lambda: None, icon="more", icon_only=True)
        menu_button.setMenu(menu)
        profile_actions.addWidget(menu_button)
        profiles_layout.addLayout(profile_actions)
        tabs.addTab(profile_panel, gettext("Profiles"))

        library_panel = QWidget()
        library_layout = QVBoxLayout(library_panel)
        library_layout.setContentsMargins(0, PANEL_SPACING, 0, 0)
        library_layout.setSpacing(PANEL_SPACING)
        search = QLineEdit()
        search.setAccessibleName(gettext("Search widgets"))
        search.setPlaceholderText(gettext("Search widgets"))
        self.library = WidgetLibrary()
        search.textChanged.connect(self.library.search)
        self.library.itemActivated.connect(lambda item: self.add_library_widget(item.data(ROLE_ID)))
        library_layout.addWidget(search)
        library_layout.addWidget(self.library, 1)
        library_layout.addWidget(ActionButton(gettext("Add widget"), self._add_selected_widget, icon="add"))
        tabs.addTab(library_panel, gettext("Widgets"))
        return tabs

    def _layout_pane(self) -> QWidget:
        """Give the virtual-pixel canvas its own title, phase and zoom controls.

        Returns:
            QWidget: Native geometry editor with editor-only snapping aids.
        """
        panel = QWidget()
        column = QVBoxLayout(panel)
        column.setContentsMargins(0, 0, 0, 0)
        column.setSpacing(PANEL_SPACING)
        self.profile_title = QLabel()
        self.profile_title.setTextFormat(Qt.TextFormat.PlainText)
        self.profile_title.setObjectName("heading")
        self.profile_title.setWordWrap(True)
        self.profile_title.setSizePolicy(QSizePolicy.Policy.Ignored, QSizePolicy.Policy.Preferred)
        column.addWidget(self.profile_title)
        row = QHBoxLayout()
        row.setSpacing(PANEL_SPACING)
        self.phase = QComboBox()
        self.phase.setAccessibleName(gettext("Layout phase"))
        self.phase.setToolTip(gettext("Layout phase"))
        for value, label in PHASES:
            self.phase.addItem(gettext(label), value)
        self.phase.activated.connect(self._select_phase)
        row.addWidget(self.phase)
        self.phase_preview_button = ActionButton(
            gettext("Preview phase"), lambda: self._open_preview(phase_only=True, reuse=True),
        )
        row.addWidget(self.phase_preview_button)
        row.addStretch(1)
        row.addWidget(ActionButton(gettext("Zoom out"), lambda: self._zoom(1 / ZOOM_STEP), icon="remove", icon_only=True))
        row.addWidget(ActionButton(gettext("Zoom in"), lambda: self._zoom(ZOOM_STEP), icon="zoom_in", icon_only=True))
        row.addWidget(ActionButton(gettext("Fit canvas"), self._fit_canvas, icon="fit", icon_only=True))
        self.canvas = OverlayCanvas()
        self.canvas.setObjectName("overlayLayoutCanvas")
        # A virtual scene can be larger than any work area. The splitter
        # allocates the viewport independently of the scene's natural size.
        self.canvas.setSizePolicy(QSizePolicy.Policy.Ignored, QSizePolicy.Policy.Ignored)
        self.canvas.selectionChanged.connect(self._canvas_selected)
        self.canvas.geometryChanged.connect(self.commit_geometry)
        self.canvas.itemDropped.connect(self.add_library_widget)
        grid_options = QMenu(self)
        self._grid_controls = []
        for label, checked in (
            (gettext("Show Grid"), True), (gettext("Snap to Grid"), False),
            (gettext("Show Smart Guides"), True), (gettext("Snap to Objects"), True),
        ):
            option = grid_options.addAction(label)
            option.setCheckable(True)
            option.setChecked(checked)
            option.toggled.connect(self._update_grid)
            self._grid_controls.append(option)
        grid = ActionButton(gettext("Alignment controls"), lambda: None, icon="settings", icon_only=True)
        grid.setMenu(grid_options)
        row.addWidget(grid)
        column.addLayout(row)
        test_row = QHBoxLayout()
        self.test_flight = OverlayTestControls(self.runtime)
        self.test_flight.changed.connect(self._test_changed)
        self.test_flight.error.connect(lambda message: self._tell(message, error=True))
        test_row.addWidget(self.test_flight)
        self.preview_context = QLabel()
        self.preview_context.setSizePolicy(QSizePolicy.Policy.Ignored, QSizePolicy.Policy.Preferred)
        self.preview_context.setWordWrap(True)
        test_row.addWidget(self.preview_context, 1)
        column.addLayout(test_row)
        column.addWidget(self.canvas, 1)
        return panel

    def _right_pane(self) -> QSplitter:
        """Build a compact hierarchy above the native property inspector.

        Returns:
            QSplitter: Adjustable layer and inspector vertical panes.
        """
        self.layers = QTreeWidget()
        self.layers.setObjectName("overlayLayers")
        self.layers.setAccessibleName(gettext("Overlay layers"))
        self.layers.setHeaderLabels([gettext("Layers")])
        self.layers.setUniformRowHeights(True)
        self.layers.setSelectionMode(QAbstractItemView.SelectionMode.ExtendedSelection)
        self.layers.itemSelectionChanged.connect(self._layers_selected)
        layer_panel = QWidget()
        layout = QVBoxLayout(layer_panel)
        layout.setContentsMargins(0, 0, 0, 0)
        layout.setSpacing(PANEL_SPACING)
        layout.addWidget(self.layers, 1)
        row = QHBoxLayout()
        row.addWidget(ActionButton(gettext("Profile defaults"), self._select_defaults))
        layer_menu = QMenu(self)
        for label, callback in (
            (gettext("Bring forward"), lambda: self._reorder(True)),
            (gettext("Send backward"), lambda: self._reorder(False)),
            (gettext("Group selected"), self._group),
            (gettext("Ungroup selected"), self._ungroup),
            (gettext("Delete selected"), self._delete_layers),
        ):
            layer_menu.addAction(label, callback)
        layer_menu.addSeparator()
        self.widget_preview_action = layer_menu.addAction(
            gettext("Preview widget"), self._open_widget_preview,
        )
        self.widget_guide_action = layer_menu.addAction(
            gettext("OBS setup"), lambda: self._request_guide(widget_id=self._selected_widget()),
        )
        layer_menu.aboutToShow.connect(self._refresh_widget_actions)
        tools = ActionButton(gettext("Layer actions"), lambda: None, icon="more", icon_only=True)
        tools.setMenu(layer_menu)
        row.addWidget(tools)
        layout.addLayout(row)

        self.inspector = OverlayInspector()
        self.inspector.modified.connect(self._modify_property)
        self.inspector.preset_requested.connect(self._apply_preset)
        self.inspector.asset_requested.connect(self._pick_asset)
        self.inspector.clear_asset_requested.connect(self._clear_asset)
        self.inspector.reset_phase_requested.connect(self._reset_phase)
        result = QSplitter(Qt.Orientation.Vertical)
        result.setChildrenCollapsible(False)
        result.addWidget(layer_panel)
        result.addWidget(self.inspector)
        result.setSizes(LAYER_HEIGHTS)
        result.setStretchFactor(1, 1)
        return result

    def _tell(self, message: str, *, error: bool = False) -> None:
        """Report a localized outcome inside the designer.

        Args:
            message (str): User-visible status detail.
            error (bool): Apply the shared notice treatment to a failure.
        Returns:
            None: Replaces the persistent editor status.
        """
        self.status.setObjectName("notice" if error else "status")
        self.status.style().unpolish(self.status)
        self.status.style().polish(self.status)
        self.status.setText(message)

    def _error(self, error: Exception) -> None:
        """Expose a recoverable local error without discarding editor work.

        Args:
            error (Exception): Failure from validated profile or runtime work.
        Returns:
            None: Keeps the current draft and the appropriate action available.
        """
        self._tell(gettext("Overlay action could not be completed. {detail}").format(
            detail=gettext(str(error)),
        ), error=True)

    def _refresh_profiles(self, target: str | None = None) -> None:
        """Show the complete profile tree while preserving expansion and selection.

        Args:
            target (str | None): New focused profile or folder ID, or prior focus.
        Returns:
            None: Repopulates the stable-ID tree without changing live output.
        """
        target = target or self._profile_identity() or self.store.selected_profile_id
        existing = set(self._profile_nodes)
        expanded = {identity for identity, item in self._profile_nodes.items() if item.isExpanded()}
        with QSignalBlocker(self.profiles):
            self.profiles.clear()
            self._profile_nodes.clear()
            folders = self.store.list_folders()
            nodes = {}
            for entry in folders:
                node = self._profile_node(entry["id"], entry["name"], "folder")
                nodes[entry["id"]] = node
            for entry in folders:
                parent = nodes.get(entry["parent_id"])
                node = nodes[entry["id"]]
                if parent is None:
                    self.profiles.addTopLevelItem(node)
                else:
                    parent.addChild(node)
            for entry in self.store.list_profiles():
                node = self._profile_node(entry["id"], entry["name"], "profile")
                if entry["id"] == self.store.selected_profile_id:
                    node.setToolTip(0, gettext("Active OBS profile"))
                    style = node.font(0)
                    style.setBold(True)
                    node.setFont(0, style)
                parent = nodes.get(entry.get("folder_id"))
                if parent is None:
                    self.profiles.addTopLevelItem(node)
                else:
                    parent.addChild(node)
            for identity, item in nodes.items():
                item.setExpanded(identity not in existing or identity in expanded)
            selected = self._profile_nodes.get(target)
            if selected is not None:
                self.profiles.setCurrentItem(selected)
                self.profiles.scrollToItem(selected)
        preview = self._widget_preview
        if preview is not None and preview.profile_id not in self._profile_nodes:
            self.runtime.remove_preview(preview.token)
            self._widget_preview = None
        self.publication_changed.emit()

    def _profile_node(self, identity: str, title: str, kind: str) -> QTreeWidgetItem:
        """Create a folder or profile row addressed by its durable identity.

        Args:
            identity (str): Store UUID for profile or folder.
            title (str): User-supplied display name.
            kind (str): Profile or folder discriminator.
        Returns:
            QTreeWidgetItem: Unowned native item ready to insert into the tree.
        """
        node = QTreeWidgetItem([title])
        node.setData(0, ROLE_ID, identity)
        node.setData(0, ROLE_TYPE, kind)
        node.setIcon(0, qt_icon("list" if kind == "folder" else "fit", item_view=True))
        if kind == "profile":
            node.setFlags(node.flags() & ~Qt.ItemFlag.ItemIsDropEnabled)
        self._profile_nodes[identity] = node
        return node

    def _profile_identity(self, *, kind: str | None = None) -> str | None:
        """Read the identity represented by the focused profile tree row.

        Args:
            kind (str | None): Require a profile or folder kind when provided.
        Returns:
            str | None: Matching store identity, or no usable tree focus.
        """
        item = self.profiles.currentItem()
        if item is None or kind is not None and item.data(0, ROLE_TYPE) != kind:
            return None
        return item.data(0, ROLE_ID)

    def _profile_selected(
        self, current: QTreeWidgetItem | None, previous: QTreeWidgetItem | None,
    ) -> None:
        """Edit a selected profile independently of the active OBS selection.

        Args:
            current (QTreeWidgetItem | None): Newly focused tree row.
            previous (QTreeWidgetItem | None): Row focused before the selection.
        Returns:
            None: Folder focus preserves the current editing context.
        """
        if current is not None and current.data(0, ROLE_TYPE) == "profile":
            identity = current.data(0, ROLE_ID)
            if self._draft is None or self._draft["id"] != identity:
                self._load_profile(identity)

    def _load_profile(self, identity: str | None) -> None:
        """Load a published revision and its recoverable local editing draft.

        Args:
            identity (str | None): Exact profile to edit, or no available profile.
        Returns:
            None: Recovers the candidate strictly in Preview mode.
        """
        self._draft = self._published = None
        self._selection = []
        self._set_live(False)
        if identity:
            try:
                self._published = self.store.get_profile(identity)
                recovered = self.store.get_draft(identity)
                self._draft = recovered or deepcopy(self._published)
                self._tell(
                    gettext("Recovered unpublished draft.") if recovered
                    else gettext("Preview edits stay private until you apply them."),
                )
            except EDITOR_ERRORS as error:
                self._error(error)
        else:
            self._tell(gettext("Create a profile to begin."))
        self._fit_pending = True
        self._refresh_editor()

    def _refresh_editor(self) -> None:
        """Present one coherent draft in the canvas, layers and browser preview.

        Returns:
            None: Preserves applicable selection and updates publication controls.
        """
        draft = self._draft
        self.profile_title.setText(draft["name"] if draft else "")
        self._splitter.widget(1).setEnabled(draft is not None)
        self._splitter.widget(2).setEnabled(draft is not None)
        if draft is None:
            self._selection = []
            with QSignalBlocker(self.layers):
                self.layers.clear()
                self._layer_nodes.clear()
            with QSignalBlocker(self.canvas):
                self.canvas.set_profile({
                    "width": DEFAULT_CANVAS_WIDTH, "height": DEFAULT_CANVAS_HEIGHT,
                    "groups": [], "widgets": [],
                })
        else:
            effective = effective_profile(draft, self._phase)
            by_id = elements(effective)
            self._selection = [identity for identity in self._selection if identity in by_id]
            with QSignalBlocker(self.canvas):
                self.canvas.set_profile(effective)
                self.canvas.select_ids(self._selection)
            if self._fit_pending:
                self._fit_canvas()
                self._fit_pending = False
            self._refresh_layers(effective)
            self.inspector.set_target(draft, effective, self._selection, self._phase)
        self._refresh_buttons()
        self._refresh_preview()

    def _refresh_layers(self, effective: Profile) -> None:
        """Expose hierarchy and front-to-back layer order in the native tree.

        Args:
            effective (Profile): Selected-phase layout displayed on the canvas.
        Returns:
            None: Replaces layer presentation while preserving selection.
        """
        expanded = {identity for identity, node in self._layer_nodes.items() if node.isExpanded()}
        existing = set(self._layer_nodes)
        records = elements(effective)
        with QSignalBlocker(self.layers):
            self.layers.clear()
            self._layer_nodes = {}
            for identity, record in records.items():
                item = QTreeWidgetItem([record["name"]])
                item.setData(0, ROLE_ID, identity)
                kind = record.get("kind")
                item.setIcon(0, qt_icon(WIDGETS.get(kind, ("", "list"))[1], item_view=True))
                flags = []
                if not record.get("visible", True):
                    flags.append(gettext("Hidden"))
                if is_locked(records, identity):
                    flags.append(gettext("Geometry locked"))
                item.setToolTip(0, " · ".join(flags))
                self._layer_nodes[identity] = item
            ordered = {}
            for record in reversed(effective["widgets"]):
                group_chain = reversed(ancestry(records, record["id"]))
                ordered.update(dict.fromkeys(group_chain))
                ordered[record["id"]] = None
            ordered.update(dict.fromkeys(records))
            for identity in ordered:
                node = self._layer_nodes[identity]
                parent = self._layer_nodes.get(records[identity]["group_id"])
                if parent is None:
                    self.layers.addTopLevelItem(node)
                else:
                    parent.addChild(node)
            for identity, node in self._layer_nodes.items():
                node.setExpanded(identity not in existing or identity in expanded)
                node.setSelected(identity in self._selection)

    def _refresh_buttons(self) -> None:
        """Show the commands that can advance or reverse the current draft.

        Returns:
            None: Updates command availability and leaves the active mode explicit.
        """
        changed = self._changed()
        history = self._history()
        self.apply_button.setEnabled(changed and not self._live)
        self.cancel_button.setEnabled(changed and not self._live)
        self.mode.setEnabled(self._draft is not None)
        self.preview_button.setEnabled(self._draft is not None)
        self.phase_preview_button.setEnabled(self._draft is not None and self._phase is not None)
        self.guide_button.setEnabled(self._draft is not None)
        self.undo_button.setEnabled(bool(history and history.past))
        self.redo_button.setEnabled(bool(history and history.future))

    def _refresh_preview(self) -> None:
        """Publish the current editable composition to its private previews.

        Returns:
            None: Leaves the published OBS selection and revision untouched.
        """
        draft = self._draft
        if self._preview_token is not None:
            self.runtime.set_preview(
                self._preview_token, draft, self._phase, follow_test=self._follow_test,
            )
        preview = self._widget_preview
        if preview is not None and draft is not None and draft["id"] == preview.profile_id:
            exists = any(widget["id"] == preview.widget_id for widget in draft["widgets"])
            self.runtime.set_preview(
                preview.token, draft if exists else None, self._phase, follow_test=True,
            )
        self.refresh_test_controls()

    def refresh_test_controls(self) -> None:
        """Update the preview context when either test control changes.

        Returns:
            None: Uses the shared runtime scenario and the editor's phase choice.
        """
        self.test_flight.refresh()
        active = self.runtime.scenario is not None
        self.test_flight.setEnabled(active or self._draft is not None)
        if self._draft is None:
            self.preview_context.clear()
            return
        data = (
            gettext("Test flight") if active and self._follow_test else
            gettext("Phase preview") if self._phase is not None else gettext("Live data")
        )
        self.preview_context.setText(f"{gettext('Draft preview')} · {data}")

    def _test_changed(self, started: bool) -> None:
        """Route an explicit editor test start to the current draft preview.

        Args:
            started (bool): Whether the editor just started the synthetic flight.
        Returns:
            None: Reuses the open preview and opens one only on an explicit start.
        """
        if started:
            self._open_preview(reuse=True)
        else:
            self.refresh_test_controls()

    def _changed(self) -> bool:
        """Check whether the editor holds unpublished layout changes.

        Returns:
            bool: True when the current draft differs from its public revision.
        """
        return (
            self._draft is not None and self._published is not None
            and not same_layout(self._draft, self._published)
        )

    def _history(self) -> LayoutHistory | None:
        """Get the in-memory transaction history for the editing profile.

        Returns:
            LayoutHistory | None: Only the current profile's bounded history.
        """
        if self._draft is None:
            return None
        return self._histories.setdefault(self._draft["id"], LayoutHistory())

    def _write_candidate(self, candidate: Profile) -> bool:
        """Persist a draft or publish an entire accepted Live transaction.

        Args:
            candidate (Profile): Detached validated candidate to accept.
        Returns:
            bool: True after the corresponding local write succeeds.
        """
        if self._published is None:
            return False
        identity = self._published["id"]
        revision = self._published["revision"]
        candidate.update(id=identity, revision=revision, name=self._published["name"])
        if "folder_id" in self._published:
            candidate["folder_id"] = self._published["folder_id"]
        try:
            if self._live:
                current = self.store.publish(identity, candidate, expected_revision=revision)
                self._published = current
                self._draft = deepcopy(current)
                self.publication_changed.emit()
            elif same_layout(candidate, self._published):
                self.store.delete_draft(identity)
                self._draft = deepcopy(self._published)
            else:
                self._draft = self.store.save_draft(
                    identity, candidate, expected_revision=revision,
                )
        except EDITOR_ERRORS as error:
            self._error(error)
            return False
        return True

    def _edit(self, candidate: Profile, select: list[str] | None = None) -> bool:
        """Accept one undoable layout transaction and synchronize the view.

        Args:
            candidate (Profile): Result of the proposed editing operation.
            select (list[str] | None): Replacement layer selection on success.
        Returns:
            bool: True when a changed candidate was accepted and persisted.
        """
        previous = self._draft
        if previous is None or same_layout(previous, candidate):
            return False
        history = self._history()
        if self._write_candidate(candidate):
            if history is not None:
                history.push(previous)
            if select is not None:
                self._selection = select
            self._tell(
                gettext("Live change published.") if self._live
                else gettext("Draft saved to preview. Apply to update OBS."),
            )
            self._refresh_editor()
            return True
        self._refresh_editor()
        return False

    def _traverse_history(self, redo: bool) -> None:
        """Undo or redo one transaction within the active publication mode.

        Args:
            redo (bool): Move toward the newer state when True.
        Returns:
            None: History position advances only after safe persistence.
        """
        previous = self._draft
        history = self._history()
        if previous is None or history is None:
            return
        take, destination = (history.future, history.past) if redo else (history.past, history.future)
        if take and self._write_candidate(deepcopy(take[-1])):
            take.pop()
            destination.append(previous)
            self._tell(gettext("Change redone.") if redo else gettext("Change undone."))
            self._refresh_editor()

    def apply_draft(self) -> None:
        """Publish the complete Preview draft in one durable revision.

        Returns:
            None: Retains an unchanged draft when publication fails.
        """
        if not self._changed():
            return
        current = deepcopy(self._draft)
        self._set_live(False)
        current = self._publish(current)
        if current is not None:
            self._published = current
            self._draft = deepcopy(current)
            self._tell(gettext("Overlay revision published."))
            self._refresh_editor()
            self.publication_changed.emit()

    def _publish(self, candidate: Profile) -> Profile | None:
        """Publish against the exact previously displayed public revision.

        Args:
            candidate (Profile): Complete private editor configuration.
        Returns:
            Profile | None: Newly published configuration, or None on failure.
        """
        active = self._published
        if active is not None:
            try:
                return self.store.publish(active["id"], candidate, expected_revision=active["revision"])
            except EDITOR_ERRORS as error:
                self._error(error)
        return None

    def discard_draft(self) -> None:
        """Discard the current unpublished configuration and its undo branch.

        Returns:
            None: Leaves the existing OBS revision in place.
        """
        if self._published is None:
            return
        try:
            self.store.delete_draft(self._published["id"])
        except EDITOR_ERRORS as error:
            self._error(error)
            return
        self._histories.pop(self._published["id"], None)
        self._draft = deepcopy(self._published)
        self._tell(gettext("Draft discarded."))
        self._refresh_editor()

    def _set_live(self, enabled: bool) -> None:
        """Synchronize the mode control without publishing any changes.

        Args:
            enabled (bool): True for live commits and False for private drafts.
        Returns:
            None: Subsequent valid transactions use the selected mode.
        """
        self._live = enabled
        self.mode.setCurrentIndex(self.mode.findData(enabled))

    def _change_mode(self, index: int) -> None:
        """Enter Live only when private changes already have a clear disposition.

        Args:
            index (int): Activated mode combo index.
        Returns:
            None: Keeps the private draft in Preview pending Apply or Discard.
        """
        live = bool(self.mode.itemData(index))
        if live and self._changed():
            self._set_live(False)
            self._tell(gettext("Apply or discard this draft before switching to Live."))
        else:
            self._set_live(live)
            self._tell(
                gettext("Each completed change is published in Live mode.") if live
                else gettext("Preview edits stay private until you apply them."),
            )
        self._refresh_buttons()

    def _select_phase(self, index: int) -> None:
        """Change the editing layout and the phase used for static preview.

        Args:
            index (int): Selected phase dropdown row.
        Returns:
            None: Displays effective geometry without changing a running flight.
        """
        self._phase = self.phase.itemData(index)
        self._refresh_editor()

    def _update_grid(self) -> None:
        """Apply four independent canvas-only grid and alignment policies.

        Returns:
            None: Does not edit the draft or the published configuration.
        """
        self.canvas.set_options(*(choice.isChecked() for choice in self._grid_controls))

    def _fit_canvas(self) -> None:
        """Reset the native zoom to show all configured canvas coordinates.

        Returns:
            None: Adjusts only geometry presentation.
        """
        self.canvas.fit_canvas()

    def _zoom(self, factor: float) -> None:
        """Change virtual canvas zoom within usable viewport limits.

        Args:
            factor (float): Relative zoom step.
        Returns:
            None: Preserves scene geometry and layer selection.
        """
        self.canvas.zoom_by(factor)

    def _canvas_selected(self, identities: list[str]) -> None:
        """Reflect pointer or rubber-band selection in the layer hierarchy.

        Args:
            identities (list[str]): Stable identifiers selected on the canvas.
        Returns:
            None: Synchronizes the layer tree and property inspector.
        """
        self._selection = identities
        with QSignalBlocker(self.layers):
            for identity, item in self._layer_nodes.items():
                item.setSelected(identity in identities)
        self._refresh_inspector()

    def _layers_selected(self) -> None:
        """Reflect keyboard or pointer layer selection on the virtual canvas.

        Returns:
            None: Retains selected hidden layers in the property inspector.
        """
        self._selection = [node.data(0, ROLE_ID) for node in self.layers.selectedItems()]
        with QSignalBlocker(self.canvas):
            self.canvas.select_ids(self._selection)
        self._refresh_inspector()

    def _refresh_inspector(self) -> None:
        """Update only property fields when layer focus changes.

        Returns:
            None: Leaves the canvas transform and draft version intact.
        """
        if self._draft is not None:
            effective = effective_profile(self._draft, self._phase)
            self.inspector.set_target(self._draft, effective, self._selection, self._phase)

    def _select_defaults(self) -> None:
        """Edit canvas, theme and transition defaults with no layer selected.

        Returns:
            None: Clears layer and canvas selection together.
        """
        self.layers.clearSelection()

    def _add_selected_widget(self) -> None:
        """Place the current library selection at the default canvas margin.

        Returns:
            None: Adds one independent widget when a selection is available.
        """
        item = self.library.currentItem()
        if item is not None and not item.isHidden():
            self.add_library_widget(item.data(ROLE_ID))

    def add_library_widget(
        self, kind: str, x: float = LIBRARY_MARGIN, y: float = LIBRARY_MARGIN,
    ) -> None:
        """Add a fresh instance through the shared library creation command.

        Args:
            kind (str): Validated widget type from the library.
            x (float): Virtual canvas x coordinate at drop or default margin.
            y (float): Virtual canvas y coordinate at drop or default margin.
        Returns:
            None: Creates one undoable base-layout widget.
        """
        if self._draft is None or kind not in WIDGETS:
            return
        candidate = deepcopy(self._draft)
        widget = new_widget(kind, gettext(WIDGETS[kind][0]), x, y)
        candidate["widgets"].append(widget)
        self._edit(candidate, [widget["id"]])

    def commit_geometry(self, changes: list[dict[str, Value]]) -> None:
        """Commit a complete pointer gesture in local virtual coordinates.

        Args:
            changes (list[dict[str, Value]]): Stable ID and local x/y and optional
                widget width/height for each moved or resized element.
        Returns:
            None: Writes one coherent transaction with only changed properties.
        """
        if self._draft is None:
            return
        candidate = deepcopy(self._draft)
        effective = elements(effective_profile(self._draft, self._phase))
        for change in changes:
            identity = str(change["id"])
            if identity not in effective or is_locked(effective, identity):
                continue
            for key in ("x", "y", "width", "height"):
                if key in change and key in effective[identity]:
                    value = float(change[key])
                    if not isclose(
                        value, effective[identity][key], abs_tol=GEOMETRY_ROUND_TRIP_TOLERANCE,
                    ):
                        edit_field(candidate, identity, self._phase, None, key, value)
        self._edit(candidate)

    def _modify_property(self, section: str, key: str, value: Value, reset: bool) -> None:
        """Commit one field edit or remove its explicit inherited override.

        Args:
            section (str): Profile, style, settings or direct element category.
            key (str): Field key for the inspector row.
            value (Value): Scalar accepted by the native field.
            reset (bool): Restore the property's inherited value.
        Returns:
            None: Records an ordinary undoable editor transaction.
        """
        if self._draft is None:
            return
        candidate = deepcopy(self._draft)
        if not self._selection:
            if section == "canvas":
                candidate[key] = value
            elif section == "transitions":
                candidate["transitions"][key] = value
            elif section == "style":
                if reset:
                    candidate["theme"].pop(key, None)
                else:
                    candidate["theme"][key] = value
        elif len(self._selection) == 1:
            identity = self._selection[0]
            effective = elements(effective_profile(self._draft, self._phase))
            if section == "element" and key in {"x", "y", "width", "height"}:
                if is_locked(effective, identity):
                    return
            field = None if section == "element" else section
            phase = None if key in {"name", "locked"} else self._phase
            edit_field(candidate, identity, phase, field, key, value, reset=reset)
        self._edit(candidate)

    def _apply_preset(self, width: int, height: int) -> None:
        """Replace virtual canvas dimensions in a single undoable command.

        Args:
            width (int): Preset canvas width in virtual pixels.
            height (int): Preset canvas height in virtual pixels.
        Returns:
            None: Resizes the canvas without modifying widget coordinates.
        """
        if self._draft is not None:
            candidate = deepcopy(self._draft)
            candidate.update(width=width, height=height)
            self._edit(candidate)

    def _reset_phase(self) -> None:
        """Remove selected layers' explicit overrides in the current phase.

        Returns:
            None: Leaves base properties and other phases intact.
        """
        if self._draft is None or self._phase is None:
            return
        candidate = deepcopy(self._draft)
        overrides = candidate["overrides"].get(self._phase, {})
        for identity in self._selection:
            overrides.pop(identity, None)
        if not overrides:
            candidate["overrides"].pop(self._phase, None)
        self._edit(candidate)

    def _pick_asset(self) -> None:
        """Choose a supported raster, then use its portable store identity.

        Returns:
            None: Changes only the selected image or its phase override.
        """
        if self._draft is None or len(self._selection) != 1:
            return
        name, _filter = QFileDialog.getOpenFileName(
            self, gettext("Choose overlay image…"), "",
            gettext("Images (*.png *.jpg *.jpeg *.webp)"),
        )
        if name:
            try:
                digest = self.store.add_asset(Path(name))
            except EDITOR_ERRORS as error:
                self._error(error)
            else:
                self._modify_property("settings", "asset", digest, False)

    def _clear_asset(self) -> None:
        """Restore the selected image's inherited asset reference.

        Returns:
            None: Does not remove shared asset bytes from other profiles.
        """
        self._modify_property("settings", "asset", "", True)

    def _group(self) -> None:
        """Wrap selected unlocked layers in a group with stable child identities.

        Returns:
            None: Commits the hierarchy and all phase coordinates atomically.
        """
        if self._draft is None:
            return
        effective = elements(effective_profile(self._draft, self._phase))
        if any(is_locked(effective, identity) for identity in self._selection):
            self._tell(gettext("Unlock selected layers before grouping them."))
            return
        candidate = deepcopy(self._draft)
        group_id = add_group(candidate, self._selection, gettext("Group"))
        if group_id is not None:
            self._edit(candidate, [group_id])

    def _ungroup(self) -> None:
        """Release one selected unlocked group while retaining child geometry.

        Returns:
            None: Keeps the released children selected.
        """
        if self._draft is None or len(self._selection) != 1:
            return
        identity = self._selection[0]
        effective = elements(effective_profile(self._draft, self._phase))
        if effective[identity].get("kind") or is_locked(effective, identity):
            return
        candidate = deepcopy(self._draft)
        children = ungroup(candidate, identity)
        self._edit(candidate, children)

    def _delete_layers(self) -> None:
        """Remove selected layer subtrees as one undoable edit.

        Returns:
            None: Clears the removed identities from the canvas and overrides.
        """
        if self._draft is not None and self._selection:
            candidate = deepcopy(self._draft)
            remove_elements(candidate, self._selection)
            self._edit(candidate, [])

    def _reorder(self, forward: bool) -> None:
        """Move selected layers one position in paint order.

        Args:
            forward (bool): Bring layers forward when True, send back otherwise.
        Returns:
            None: Leaves layer identity, positions and membership intact.
        """
        if self._draft is not None and self._selection:
            candidate = deepcopy(self._draft)
            reorder(candidate, self._selection, forward)
            self._edit(candidate)

    def _destination(self) -> str | None:
        """Find the currently focused container for a new profile or folder.

        Returns:
            str | None: Selected folder or selected profile's parent folder.
        """
        item = self.profiles.currentItem()
        if item is not None and item.data(0, ROLE_TYPE) != "folder":
            item = item.parent()
        return item.data(0, ROLE_ID) if item is not None else None

    def _name(self, title: str, initial: str = "") -> str | None:
        """Request a profile or folder name through the standard native dialog.

        Args:
            title (str): Localized operation caption.
            initial (str): Existing or suggested text.
        Returns:
            str | None: Accepted nonblank name, or None without a valid edit.
        """
        dialog = QInputDialog(self)
        dialog.setWindowTitle(title)
        dialog.setLabelText(gettext("Name"))
        dialog.setOkButtonText(gettext("Save"))
        dialog.setCancelButtonText(gettext("Cancel"))
        dialog.setTextValue(initial)
        fit_overlay_dialog(dialog, PROFILE_INPUT_SIZE)
        if dialog.exec() != QDialog.DialogCode.Accepted:
            return None
        result = dialog.textValue().strip()
        if not result or len(result) > MAX_NAME_LENGTH:
            self._tell(gettext("Enter a short, nonempty name."), error=True)
            return None
        return result

    def _create_profile(self) -> None:
        """Offer the general-purpose starter first and copy the chosen layout.

        Returns:
            None: Focuses the new profile without switching existing OBS output.
        """
        templates = {gettext(name): name for name in self.store.starter_templates()}
        default = list(templates.values()).index(DEFAULT_STARTER_TEMPLATE)
        title, ok = QInputDialog.getItem(
            self, gettext("New profile"), gettext("Start with"),
            list(templates), current=default, editable=False,
        )
        if not ok:
            return
        name = self._name(gettext("New profile"), title)
        if name is None:
            return
        try:
            profile = self.store.create_from_template(templates[title], name, self._destination())
        except EDITOR_ERRORS as error:
            self._error(error)
        else:
            self._refresh_profiles(profile["id"])
            self._load_profile(profile["id"])

    def _create_folder(self) -> None:
        """Create a named folder under the focused container.

        Returns:
            None: Selects the new folder while retaining the current editor.
        """
        name = self._name(gettext("New folder"))
        if name is not None:
            try:
                folder = self.store.create_folder(name, self._destination())
                self._refresh_profiles(folder["id"])
            except EDITOR_ERRORS as error:
                self._error(error)

    def _rename_item(self) -> None:
        """Rename a folder or profile without replacing its durable identity.

        Returns:
            None: Synchronizes the focused row and preserves draft edits.
        """
        row = self.profiles.currentItem()
        if row is None:
            return
        identity = row.data(0, ROLE_ID)
        name = self._name(gettext("Rename"), row.text(0))
        if name is None:
            return
        try:
            self.store.rename_item(identity, name)
        except EDITOR_ERRORS as error:
            self._error(error)
            return
        self._refresh_profiles(identity)
        if self._draft is not None and self._draft["id"] == identity:
            self._draft["name"] = name
            self._published["name"] = name
            self._refresh_editor()

    def _duplicate_item(self) -> None:
        """Copy the selected profile or complete subtree beside its original.

        Returns:
            None: Reveals the new independent identity in the profile tree.
        """
        item = self.profiles.currentItem()
        if item is not None:
            parent = item.parent()
            self._move_item(
                item.data(0, ROLE_ID), parent.data(0, ROLE_ID) if parent else None, True,
            )

    def _choose_folder(self) -> None:
        """Provide a keyboard-accessible alternative to profile drag and drop.

        Returns:
            None: Moves the selected item after a destination is chosen.
        """
        identity = self._profile_identity()
        if identity is None:
            return
        destinations = {gettext("Top level"): None}
        for folder in self.store.list_folders():
            item = self._profile_nodes[folder["id"]]
            parts = []
            while item is not None:
                parts.append(item.text(0))
                item = item.parent()
            path = " / ".join(reversed(parts))
            if path in destinations:
                path = gettext("{path} ({identity})").format(path=path, identity=folder["id"])
            destinations[path] = folder["id"]
        label = self._choose_option(
            gettext("Move to folder"), gettext("Destination folder"), list(destinations),
            gettext("Move to folder"),
        )
        if label is not None:
            self._move_item(identity, destinations[label], False)

    def _choose_option(
        self, title: str, prompt: str, options: list[str], action: str,
    ) -> str | None:
        """Offer a native choice whose contents can include long folder paths.

        Args:
            title (str): Localized operation caption.
            prompt (str): Field label naming the offered choice.
            options (list[str]): Visible, mutually exclusive choices.
            action (str): Localized button caption describing the next operation.
        Returns:
            str | None: Selected caption, or None when canceled.
        """
        dialog = QInputDialog(self)
        dialog.setWindowTitle(title)
        dialog.setLabelText(prompt)
        dialog.setOkButtonText(action)
        dialog.setCancelButtonText(gettext("Cancel"))
        dialog.setComboBoxItems(options)
        dialog.setComboBoxEditable(False)
        combo = dialog.findChild(QComboBox)
        combo.setSizeAdjustPolicy(QComboBox.SizeAdjustPolicy.AdjustToMinimumContentsLengthWithIcon)
        for index, option in enumerate(options):
            combo.setItemData(index, option, Qt.ItemDataRole.ToolTipRole)
        combo.currentTextChanged.connect(combo.setToolTip)
        combo.setToolTip(combo.currentText())
        fit_overlay_dialog(dialog, PROFILE_INPUT_SIZE)
        if dialog.exec() != QDialog.DialogCode.Accepted:
            return None
        return dialog.textValue()

    def _move_item(self, identity: str, folder: str | None, copying: bool) -> None:
        """Submit one hierarchy transaction from a drag, copy or move action.

        Args:
            identity (str): Selected library item's UUID.
            folder (str | None): Destination folder ID or top level.
            copying (bool): Generate new identities while preserving the original.
        Returns:
            None: Refreshes affected rows after durable success.
        """
        try:
            result = self.store.move_item(identity, folder, copy_item=copying)
        except EDITOR_ERRORS as error:
            self._error(error)
            return
        self._refresh_profiles(result)
        if self._profile_identity(kind="profile") == result:
            if self._draft is None or self._draft["id"] != result:
                self._load_profile(result)
            else:
                self._draft["folder_id"] = folder
                self._published["folder_id"] = folder
        self._tell(gettext("Copy created.") if copying else gettext("Item moved."))

    def _delete_item(self) -> None:
        """Delete the chosen profile or subtree after an explicit editor action.

        Returns:
            None: Updates the tree, draft and selected live profile as applicable.
        """
        item = self.profiles.currentItem()
        if item is None:
            return
        folder = item.data(0, ROLE_TYPE) == "folder"
        prompt = (
            gettext("Delete this folder, its subfolders and all profiles inside?")
            if folder else gettext("Delete this profile and its saved revisions?")
        )
        if not self._confirm(gettext("Delete overlay item"), prompt, gettext("Delete")):
            return
        identity = item.data(0, ROLE_ID)
        try:
            if folder:
                self.store.delete_folder(identity)
            else:
                self.store.delete_profile(identity)
        except EDITOR_ERRORS as error:
            self._error(error)
            return
        self._reload_library()
        self._tell(gettext("Overlay item deleted."))

    def _confirm(self, title: str, detail: str, action: str) -> bool:
        """Resolve an explicitly selected destructive library operation.

        Args:
            title (str): Native dialog caption naming the operation.
            detail (str): Localized consequence tied to the selection.
            action (str): Explicit localized label for the destructive action.
        Returns:
            bool: True when the operator chooses the named action.
        """
        dialog = QMessageBox(
            QMessageBox.Icon.Question, title, detail, QMessageBox.StandardButton.Cancel, self,
        )
        confirm = dialog.addButton(action, QMessageBox.ButtonRole.DestructiveRole)
        dialog.button(QMessageBox.StandardButton.Cancel).setText(gettext("Cancel"))
        dialog.setDefaultButton(QMessageBox.StandardButton.Cancel)
        dialog.exec()
        return dialog.clickedButton() is confirm

    def _activate_profile(self) -> None:
        """Select the chosen profile for the stable composed OBS endpoint.

        Returns:
            None: Existing drafts retain their current publication status.
        """
        identity = self._profile_identity(kind="profile")
        if identity is not None:
            try:
                self.store.select_profile(identity)
                self._refresh_profiles(identity)
            except EDITOR_ERRORS as error:
                self._error(error)
            else:
                self._tell(gettext("Active OBS profile changed."))

    def _reload_library(self) -> None:
        """Reconcile the open editor with the store after a hierarchy replacement.

        Returns:
            None: Reopens surviving current profile, or selects the saved default.
        """
        identity = self._draft["id"] if self._draft is not None else None
        surviving = {profile["id"] for profile in self.store.list_profiles()}
        chosen = identity if identity in surviving else self.store.selected_profile_id
        for stale in self._histories.keys() - surviving:
            self._histories.pop(stale)
        self._refresh_profiles(chosen)
        self._load_profile(chosen)

    def _open_history(self) -> None:
        """Inspect the last published revisions and restore one as an edit.

        Returns:
            None: Browsing history leaves the draft and public layout unchanged.
        """
        if self._draft is None:
            return
        identity = self._draft["id"]
        revisions = self.store.history(identity)
        if not revisions:
            self._tell(gettext("This profile has no previous published revisions."))
            return
        dialog = QDialog(self)
        dialog.setWindowTitle(gettext("Published overlay history"))
        layout = QVBoxLayout(dialog)
        options = QComboBox()
        options.setAccessibleName(gettext("Published revision"))
        for revision in reversed(revisions):
            options.addItem(
                gettext("Revision {number} · {width} × {height}").format(
                    number=revision["revision"], width=revision["width"], height=revision["height"],
                ), revision["revision"],
            )
        layout.addWidget(options)
        items = QListWidget()
        items.setAccessibleName(gettext("Revision layers"))
        layout.addWidget(items)
        options.currentIndexChanged.connect(
            lambda _index: self._inspect_revision(items, identity, options.currentData()),
        )
        self._inspect_revision(items, identity, options.currentData())
        panel = QHBoxLayout()
        action = gettext("Restore and publish") if self._live else gettext("Restore into draft")
        panel.addWidget(ActionButton(action, dialog.accept, primary=True))
        panel.addWidget(ActionButton(gettext("Close"), dialog.reject))
        layout.addLayout(panel)
        fit_overlay_dialog(dialog, HISTORY_SIZE)
        if dialog.exec() == QDialog.DialogCode.Accepted:
            try:
                candidate = self.store.revision(identity, options.currentData())
            except EDITOR_ERRORS as error:
                self._error(error)
            else:
                self._edit(candidate, [])

    def _inspect_revision(self, listing: QListWidget, identity: str, revision: int) -> None:
        """List the actual layers in a historical publication.

        Args:
            listing (QListWidget): Historical layers shown in the open dialog.
            identity (str): Profile UUID.
            revision (int): Selected earlier publication revision.
        Returns:
            None: Refreshes inspection only.
        """
        listing.clear()
        profile = self.store.revision(identity, revision)
        for record in profile["groups"] + profile["widgets"]:
            listing.addItem(record["name"])

    def _archive_dialog(self, operation: str) -> None:
        """Choose the path and explicit identity policy for an archive command.

        Args:
            operation (str): Import, restore, export or backup.
        Returns:
            None: Dispatches selected local file operations away from the GUI.
        """
        if self._archive.busy():
            return
        item = self.profiles.currentItem()
        identity = item.data(0, ROLE_ID) if item is not None else None
        folder = item is not None and item.data(0, ROLE_TYPE) == "folder"
        if operation == "export" and identity is None:
            self._tell(gettext("Select a profile or folder to export."))
            return
        caption = gettext(ARCHIVE_OPERATIONS[operation])
        pattern = gettext("Overlay archives (*.zip)")
        if operation in {"export", "backup"}:
            file_dialog = QFileDialog(self, caption, "", pattern)
            file_dialog.setAcceptMode(QFileDialog.AcceptMode.AcceptSave)
            file_dialog.setDefaultSuffix("zip")
            if file_dialog.exec() != QDialog.DialogCode.Accepted:
                return
            [filename] = file_dialog.selectedFiles()
        else:
            filename, _filter = QFileDialog.getOpenFileName(self, caption, "", pattern)
        if not filename:
            return
        path = Path(filename)
        policy = "copy"
        if operation == "restore" and not self._confirm(
            caption, gettext("Replace the current overlay library with this backup?"),
            gettext("Restore backup"),
        ):
            return
        if operation == "import":
            selected = self._import_policy()
            if selected is None:
                return
            policy = selected
        self._editor.setEnabled(False)
        self._tell(gettext("Working with overlay archive…"))
        self._archive.submit(
            lambda cancel, publish: self._run_archive(
                operation, path, identity, folder, policy, cancel, publish,
            ),
        )

    def _import_policy(self) -> str | None:
        """Select how the store treats portable profile UUID conflicts.

        Returns:
            str | None: Explicit identity policy or None if canceled.
        """
        choices = {
            gettext("Create independent copies"): "copy",
            gettext("Keep original identities if available"): "preserve",
            gettext("Skip items with conflicting identities"): "skip",
            gettext("Replace items with matching identities"): "replace",
        }
        label = self._choose_option(
            gettext("Import overlays"), gettext("Profile identity"), list(choices),
            gettext("Import"),
        )
        return choices.get(label) if label is not None else None

    def _run_archive(
        self, operation: str, path: Path, identity: str | None, folder: bool, policy: str,
        cancel: Event, publish: Callable[[_ArchiveResult], None],
    ) -> None:
        """Run one authorized file operation and report its durable result.

        Args:
            operation (str): Import, restore, export or backup command.
            path (Path): Exact selected local archive path.
            identity (str | None): Selected profile or folder ID for export.
            folder (bool): Export the folder subtree rather than one profile.
            policy (str): Explicit import identity conflict policy.
            cancel (Event): View cancellation signal before execution.
            publish (Callable[[_ArchiveResult], None]): Queues a typed result.
        Returns:
            None: Uses only the thread-safe local profile store.
        """
        if cancel.is_set():
            return
        try:
            if operation == "import":
                self.store.import_archive(path, policy)
            elif operation == "restore":
                self.store.restore_backup(path)
            elif operation == "backup":
                self.store.backup(path)
            elif identity is not None and folder:
                self.store.export_subtree(identity, path)
            elif identity is not None:
                self.store.export_profile(identity, path)
        except EDITOR_ERRORS as error:
            publish(_ArchiveResult(str(error), failed=True))
        else:
            publish(_ArchiveResult(
                gettext_noop("Overlay archive operation completed."), operation in {"import", "restore"},
            ))

    def _receive_archive(self, result: _ArchiveResult) -> None:
        """Apply a completed archive result to the native presentation.

        Args:
            result (_ArchiveResult): Outcome from the serial archive worker.
        Returns:
            None: Refreshes replaced profile identities after success.
        """
        if result.reload_profiles:
            self._histories.clear()
            self._reload_library()
        self._tell(gettext(result.message), error=result.failed)

    def _finish_archive(self, failure: str) -> None:
        """Return editor interaction after the archive command releases the store.

        Args:
            failure (str): Safe error class from the worker owner, or empty.
        Returns:
            None: Restores control availability even on unexpected failure.
        """
        self._editor.setEnabled(True)
        if failure:
            self._tell(gettext("Overlay archive operation could not be completed."), error=True)

    def _selected_widget(self) -> str | None:
        """Find the widget selected by a single native layer selection.

        Returns:
            str | None: Widget UUID, or None for groups and other selections.
        """
        if self._draft is None or len(self._selection) != 1:
            return None
        [identity] = self._selection
        return identity if any(widget["id"] == identity for widget in self._draft["widgets"]) else None

    def _refresh_widget_actions(self) -> None:
        """Offer standalone actions only for one selected widget.

        Returns:
            None: Leaves profile-wide actions available in the main toolbar.
        """
        available = self._selected_widget() is not None
        self.widget_preview_action.setEnabled(available)
        self.widget_guide_action.setEnabled(available)

    def _request_guide(self, *, widget_id: str | None = None) -> None:
        """Open OBS setup with the current profile or a selected widget.

        Args:
            widget_id (str | None): Standalone widget UUID, or None for the profile.
        Returns:
            None: Passes the exact output identity to the guide.
        """
        if self._draft is not None:
            self.guide_requested.emit(self._draft["id"], widget_id)

    def _open_widget_preview(self) -> None:
        """Open a private Browser Source for the selected draft widget.

        Returns:
            None: Pins the resulting browser preview to this widget and profile.
        """
        widget_id = self._selected_widget()
        if widget_id is not None:
            self._open_preview(widget_id=widget_id)

    def _open_preview(
        self, *, phase_only: bool = False, reuse: bool = False, widget_id: str | None = None,
    ) -> None:
        """Present the isolated draft in the shared browser renderer.

        Args:
            phase_only (bool): Audition the edited phase during a test flight.
            reuse (bool): Update an existing preview instead of opening a new tab.
            widget_id (str | None): Pin to one widget, or follow the editor profile.

        Returns:
            None: Updates the context before handing any new URL to the browser.
        """
        if self._draft is None:
            return
        try:
            if widget_id is None:
                self._follow_test = not phase_only
                already_open = self._preview_token is not None
                if self._preview_token is None:
                    self._preview_token = self.runtime.new_preview(self._draft)
                token = self._preview_token
            else:
                profile_id = self._draft["id"]
                preview = self._widget_preview
                already_open = (
                    preview is not None and (preview.profile_id, preview.widget_id) == (profile_id, widget_id)
                )
                if not already_open:
                    token = self.runtime.new_preview(self._draft, widget_id=widget_id)
                    if preview is not None:
                        self.runtime.remove_preview(preview.token)
                    preview = self._widget_preview = _WidgetPreview(profile_id, widget_id, token)
                token = preview.token
            self._refresh_preview()
            if reuse and already_open:
                return
            url = self.runtime.preview_url(token)
        except EDITOR_ERRORS as error:
            self._error(error)
            return
        if not QDesktopServices.openUrl(QUrl(url)):
            self._tell(gettext("Open this preview URL in your browser. {url}").format(url=url), error=True)

    def _retire_preview(self) -> None:
        """Withdraw both private preview capabilities owned by this editor.

        Returns:
            None: Leaves the persistent draft and the active OBS overlay intact.
        """
        if self._preview_token is not None:
            token, self._preview_token = self._preview_token, None
            self.runtime.remove_preview(token)
        if self._widget_preview is not None:
            preview, self._widget_preview = self._widget_preview, None
            self.runtime.remove_preview(preview.token)

    def showEvent(self, event: QShowEvent) -> None:
        """Give the workspace room on its screen and fit its first viewport.

        Args:
            event (QShowEvent): Native window visibility event.
        Returns:
            None: Keeps subsequent zoom and normal geometry when reopening.
        """
        super().showEvent(event)
        fit_overlay_dialog(self, None if self._opened else DESIGNER_SIZE)
        if not self._opened:
            self._opened = True
            QTimer.singleShot(0, self._fit_canvas)

    def reject(self) -> None:
        """Close the editor without publishing the saved private draft.

        Returns:
            None: Releases the outgoing browser capability.
        """
        self._retire_preview()
        super().reject()

    def closeEvent(self, event: QCloseEvent) -> None:
        """Retain recoverable work and close private preview access.

        Args:
            event (QCloseEvent): Native editor close request.
        Returns:
            None: Applies ordinary native dialog close semantics.
        """
        self._retire_preview()
        super().closeEvent(event)

    def shutdown(self) -> None:
        """Fence archive presentation and retire the editor at application exit.

        Returns:
            None: Keeps durable drafts available to the next start.
        """
        self._archive.close()
        self._retire_preview()
        self.hide()
