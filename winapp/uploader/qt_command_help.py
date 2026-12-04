# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/qt_command_help.py
# Module Type: WinApp Qt presentation
# Purpose: Help users find real commands and understand current availability.
# Responsibilities: Read live Qt menus and own search, menu reveal and focus.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Present local command help and reveal live Qt menu items."""

from collections.abc import Callable, Sequence
from html import escape
import sys
from weakref import WeakKeyDictionary

from PySide6.QtCore import (
    QCoreApplication, QEvent, QObject, QPoint, QRect, QSignalBlocker, Qt, QTimer, QUrl,
)
from PySide6.QtGui import QAction, QKeyEvent, QKeySequence, QMouseEvent
from PySide6.QtWidgets import (
    QApplication, QDialog, QHBoxLayout, QLabel, QLineEdit, QListWidget,
    QListWidgetItem, QMenu, QMenuBar, QPushButton, QSplitter, QTextBrowser,
    QVBoxLayout, QWidget,
)
from shiboken6 import isValid

from .help_content import HelpTopic, action_entry, help_topics
from .help_search import HelpEntry, HelpIndex
from .localization import gettext, gettext_noop

# Purpose: Keep search and its details within one compact surface.
# Type: tuple[int, int]. Units: logical pixels (width, height).
# Scope: One command help panel. Consumers: QtCommandHelp._position.
# Rationale: Fits short translated paths and a scrollable list beside details.
HELP_PREFERRED_SIZE = (540, 360)
# Purpose: Keep the two columns readable in narrow windows.
# Type: int. Units: logical pixels. Scope: One command help panel.
# Consumers: QtCommandHelp.show_search. Rationale: Below 460, stack both panes.
HELP_SIDE_BY_SIDE_WIDTH = 460

_SECTION_NAMES = {
    "menu": gettext_noop("Menu items"),
    "topic": gettext_noop("Help topics"),
    "setting": gettext_noop("Settings"),
}
_MAC_APPLICATION_ROLES = {
    QAction.MenuRole.AboutRole,
    QAction.MenuRole.PreferencesRole,
    QAction.MenuRole.QuitRole,
}

_MenuChain = tuple[tuple[QAction, QMenu], ...]
_MenuTargets = dict[str, tuple[_MenuChain, QAction]]


class QtCommandHelp(QObject):
    """Own search and navigation for one actual Qt window and menu bar."""

    def __init__(
        self, window: QWidget, menubar: QMenuBar,
        context: Callable[[], tuple[str, ...]] | None = None,
        topics: Sequence[HelpTopic] | None = None,
    ) -> None:
        """Attach local help to a shell or the saved-flights window.

        Args:
            window (QWidget): Owning top-level window.
            menubar (QMenuBar): Live menu bar supplying searchable commands.
            context (Callable[[], tuple[str, ...]] | None): Current topic contexts.
            topics (Sequence[HelpTopic] | None): Optional localized topic collection.
        Returns:
            None: Prepares search without creating a popup or processing input.
        """
        super().__init__(window)
        self.window = window
        self.menubar = menubar
        self.context = context or (lambda: ())
        self.topics = tuple(topics if topics is not None else help_topics())
        self.index = HelpIndex()
        self.dialog: QDialog | None = None
        self._query: QLineEdit | None = None
        self._results: QListWidget | None = None
        self._details: QTextBrowser | None = None
        self._instruction: QLabel | None = None
        self._show_button: QPushButton | None = None
        self._close_button: QPushButton | None = None
        self._focus: QWidget | None = None
        self._context_override: tuple[str, ...] | None = None
        self._context_widgets: WeakKeyDictionary[QWidget, str] = WeakKeyDictionary()
        self._targets: _MenuTargets = {}
        self._preview_menus: tuple[QMenu, ...] = ()
        self._preview_chain: _MenuChain = ()
        self._preview_id: str | None = None
        self._menu_triggered = False
        self._retire_menu = QTimer(self)
        self._retire_menu.setSingleShot(True)
        self._retire_menu.timeout.connect(self._retire_native_menu)
        self._pressed_result: QListWidgetItem | None = None
        self._pointer_in_menu = False
        self._restore_focus = True
        self._filtering = False
        if not any(
            action.shortcut() == QKeySequence("Ctrl+Shift+P")
            for action in window.actions()
        ):
            shortcut = QAction(gettext("Search commands and help…"), window)
            shortcut.setShortcut(QKeySequence("Ctrl+Shift+P"))
            shortcut.triggered.connect(self.show_search)
            window.addAction(shortcut)

    def attach_context_action(self, widget: QWidget, context_id: str) -> None:
        """Route F1 when an explicitly registered widget owns the key event.

        Args:
            widget (QWidget): Contextual widget belonging to the owner.
            context_id (str): Stable topic context for this view.
        Returns:
            None: Observes F1 only on that widget when search is closed.
        """
        self._context_widgets[widget] = context_id
        widget.installEventFilter(self)

    def index_entries(self) -> tuple[HelpEntry, ...]:
        """Read current authorized menu entries and bundled topics.

        Returns:
            tuple[HelpEntry, ...]: Live action captions, paths, shortcuts,
                readiness and local topics.
        """
        entries: list[HelpEntry] = []
        targets: _MenuTargets = {}
        for top in self.menubar.actions():
            menu = top.menu()
            if menu is not None and top.isVisible():
                self._collect(menu, (), ((top, menu),), top.isEnabled(), entries, targets)
        self._targets = targets
        entries.extend(topic.entry() for topic in self.topics)
        return tuple(entries)

    def _collect(
        self, menu: QMenu, ancestors: tuple[str, ...], chain: _MenuChain,
        enabled: bool, entries: list[HelpEntry], targets: _MenuTargets,
    ) -> None:
        """Read actual menu descendants without running any post or action hook.

        Args:
            menu (QMenu): Current real menu.
            ancestors (tuple[str, ...]): Display names of its parent menus.
            chain (_MenuChain): Live menu actions and menus from the bar to here.
            enabled (bool): Whether the parent accepts normal interaction.
            entries (list[HelpEntry]): Destination for live searchable commands.
            targets (_MenuTargets): Action IDs and their live menu chain and command.
        Returns:
            None: Indexes visible children and remembers their reveal targets.
        """
        path = (*ancestors, self._label(menu.title()))
        for action in menu.actions():
            if not action.isVisible() or action.isSeparator() or not action.text():
                continue
            child = action.menu()
            admitted = enabled and action.isEnabled()
            if child is not None:
                self._collect(child, path, (*chain, (action, child)), admitted, entries, targets)
                continue
            owner = action.property("help_owner_widget")
            if isinstance(owner, QWidget):
                if not isValid(owner):
                    continue
                admitted = enabled and owner.isEnabled()
            label = self._label(action.text())
            breadcrumb = (*path, label)
            action_id = str(action.property("help_entry_id") or "/".join(breadcrumb))
            if sys.platform == "darwin" and self.menubar.isNativeMenuBar():
                if action.menuRole() in _MAC_APPLICATION_ROLES:
                    breadcrumb = (gettext("Application menu"), label)
            reason = ""
            if not admitted:
                reason = str(action.property("help_unavailable") or gettext(
                    "Unavailable in the current state.",
                ))
            shortcut = action.shortcut().toString(QKeySequence.SequenceFormat.NativeText)
            entry = action_entry(
                action_id, label, breadcrumb, shortcut, reason,
                kind="setting" if action_id.startswith("settings.") else "menu",
            )
            entries.append(entry)
            # PySide ties the wrapper returned by QAction.menu() to the
            # action wrapper. Retain the cascade actions with their menus.
            targets[action_id] = (chain, action)

    @staticmethod
    def _label(text: str) -> str:
        """Remove native mnemonic syntax while preserving literal ampersands.

        Args:
            text (str): Native action or menu caption.
        Returns:
            str: Caption as it appears in the menu.
        """
        return text.replace("&&", "\0").replace("&", "").replace("\0", "&")

    def show_search(self) -> None:
        """Open the compact help panel and focus the search field.

        Returns:
            None: Opens a nonmodal tool anchored to the menu bar or owner.
        """
        if self.dialog is not None:
            self.dialog.raise_()
            self.dialog.activateWindow()
            self._query.setFocus()
            return
        self._focus = QApplication.focusWidget()
        self._restore_focus = True
        dialog = QDialog(self.window, Qt.WindowType.Tool | Qt.WindowType.FramelessWindowHint)
        dialog.setAttribute(Qt.WidgetAttribute.WA_DeleteOnClose)
        dialog.setWindowTitle(gettext("Search commands and help…"))
        dialog.finished.connect(self._dialog_finished)
        self.dialog = dialog
        layout = QVBoxLayout(dialog)
        self._query = QLineEdit(dialog)
        self._query.setAccessibleName(gettext("Search commands and help…"))
        self._query.setPlaceholderText(gettext("Search commands and help…"))
        self._query.setClearButtonEnabled(True)
        self._query.textChanged.connect(self._refresh)
        layout.addWidget(self._query)
        split = QSplitter(dialog)
        self._results = QListWidget(split)
        self._results.setAccessibleName(gettext("Search results"))
        self._results.setMouseTracking(True)
        self._results.currentItemChanged.connect(self._selection_changed)
        self._results.itemEntered.connect(self._select_hovered)
        self._results.itemClicked.connect(self._activate)
        self._details = QTextBrowser(split)
        self._details.setAccessibleName(gettext("Help topics"))
        self._details.setOpenLinks(False)
        self._details.anchorClicked.connect(self._topic_link)
        split.addWidget(self._results)
        split.addWidget(self._details)
        layout.addWidget(split, stretch=1)
        self._instruction = QLabel(dialog)
        self._instruction.setWordWrap(True)
        self._instruction.hide()
        layout.addWidget(self._instruction)
        controls = QHBoxLayout()
        self._show_button = QPushButton(gettext("Show in menu"), dialog)
        self._show_button.setAutoDefault(False)
        self._show_button.clicked.connect(self._show_selected)
        self._close_button = QPushButton(gettext("Close"), dialog)
        self._close_button.setAutoDefault(False)
        self._close_button.clicked.connect(dialog.reject)
        controls.addStretch()
        controls.addWidget(self._show_button)
        controls.addWidget(self._close_button)
        layout.addLayout(controls)
        self._position(dialog, split)
        self._refresh("")
        self._set_filtering(True)
        dialog.show()
        dialog.activateWindow()
        self._query.setFocus()

    def _position(self, dialog: QDialog, split: QSplitter) -> None:
        """Fit the help surface to its owner and the screen containing Help.

        Args:
            dialog (QDialog): The nonmodal search surface being shown.
            split (QSplitter): Results and detail panes.
        Returns:
            None: Places the view using native menu and screen coordinates.
        """
        help_action = next((
            action for action in self.menubar.actions()
            if self._label(action.text()) == gettext("Help")
        ), None)
        if help_action is not None and self.menubar.isVisible():
            anchor = self.menubar.mapToGlobal(
                self.menubar.actionGeometry(help_action).bottomRight(),
            )
        else:
            anchor = self.window.mapToGlobal(self.window.rect().topRight())
        screen = QApplication.screenAt(anchor) or self.window.screen()
        available = screen.availableGeometry()
        width = min(HELP_PREFERRED_SIZE[0], self.window.width(), available.width())
        height = min(HELP_PREFERRED_SIZE[1], available.height())
        if width < HELP_SIDE_BY_SIDE_WIDTH:
            split.setOrientation(Qt.Orientation.Vertical)
        dialog.resize(width, height)
        right_edge = self.window.mapToGlobal(self.window.rect().topRight()).x()
        x = max(available.left(), min(
            max(anchor.x(), right_edge - width), available.right() - width + 1,
        ))
        y = max(available.top(), min(anchor.y(), available.bottom() - height + 1))
        dialog.move(x, y)

    def show_contextual_help(self, contexts: tuple[str, ...] | None = None) -> None:
        """Open topic suggestions for the active view.

        Args:
            contexts (tuple[str, ...] | None): Context override for an explicit F1 route.
        Returns:
            None: Shows the current context's topics before general help.
        """
        self._context_override = contexts
        already_open = self.dialog is not None
        self.show_search()
        if already_open:
            if self._query.text():
                self._query.clear()
            else:
                self._refresh("")

    def show_topic(self, topic_id: str) -> None:
        """Open one local guide by its stable topic ID.

        Args:
            topic_id (str): ID belonging to the local topic collection.
        Returns:
            None: Selects the requested article in the search surface.
        """
        if not any(topic.topic_id == topic_id for topic in self.topics):
            return
        self.show_contextual_help()
        for row in range(self._results.count()):
            item = self._results.item(row)
            entry = self._entry(item)
            if entry is not None and entry.entry_id == topic_id:
                self._results.setCurrentItem(item)
                self._results.scrollToItem(item)
                break

    @staticmethod
    def _entry(item: QListWidgetItem | None) -> HelpEntry | None:
        """Read the entry stored on a result row, excluding section headers.

        Args:
            item (QListWidgetItem | None): Current, hovered or activated row.
        Returns:
            HelpEntry | None: Safe metadata only, or None for a heading.
        """
        return item.data(Qt.ItemDataRole.UserRole) if item is not None else None

    def _refresh(self, query: str) -> None:
        """Replace results without posting a menu or sending a command.

        Args:
            query (str): Current search text.
        Returns:
            None: Rebuilds the visible result list and selects its first result.
        """
        self._clear_preview()
        contexts = self.context() if self._context_override is None else self._context_override
        matches = self.index.search(self.index_entries(), query, contexts)
        first = None
        previous_kind = ""
        with QSignalBlocker(self._results):
            self._results.clear()
            for entry in matches:
                if entry.kind != previous_kind:
                    heading = QListWidgetItem(gettext(_SECTION_NAMES[entry.kind]))
                    heading.setFlags(Qt.ItemFlag.NoItemFlags)
                    self._results.addItem(heading)
                    previous_kind = entry.kind
                row = QListWidgetItem(entry.label)
                row.setData(Qt.ItemDataRole.UserRole, entry)
                self._results.addItem(row)
                if first is None:
                    first = row
            self._results.setCurrentItem(first)
        self._render(self._entry(first))

    def _render(self, entry: HelpEntry | None) -> None:
        """Display a command's path or the selected offline guide.

        Args:
            entry (HelpEntry | None): Selected result, if present.
        Returns:
            None: Presents details and enables discovery only for real paths.
        """
        self._instruction.hide()
        self._show_button.setEnabled(entry is not None and bool(entry.path))
        if entry is None:
            self._details.setPlainText(gettext("No matching commands or help topics."))
            return
        topic = next((value for value in self.topics if value.topic_id == entry.entry_id), None)
        if topic is None:
            lines = [" › ".join(entry.path), entry.description, entry.unavailable]
            if entry.shortcut:
                lines.insert(1, gettext("Shortcut: {shortcut}").format(shortcut=entry.shortcut))
            self._details.setPlainText("\n\n".join(line for line in lines if line))
            return
        by_id = {result.entry_id: result for result in self.index_entries()}
        links = "".join(
            f'<li><a href="action:{escape(action_id)}">{escape(" › ".join(by_id[action_id].path))}</a></li>'
            for action_id in topic.action_ids if action_id in by_id and by_id[action_id].path
        )
        body = escape(topic.body).replace("\n", "<br>")
        related = "<p>" + escape(gettext("Related actions")) + "</p><ul>" + links + "</ul>"
        self._details.setHtml("<p>" + body + "</p>" + (related if links else ""))

    def _selection_changed(
        self, current: QListWidgetItem | None, previous: QListWidgetItem | None,
    ) -> None:
        """Update guidance and preview the real target from a new selection.

        Args:
            current (QListWidgetItem | None): Newly selected row.
            previous (QListWidgetItem | None): Prior row from the toolkit signal.
        Returns:
            None: Shows details and reveals the current path when supported.
        """
        entry = self._entry(current)
        self._render(entry)
        if entry is not None and entry.path:
            self._preview(entry)
        else:
            self._clear_preview()

    def _select_hovered(self, item: QListWidgetItem) -> None:
        """Select a genuine result under the pointer.

        Args:
            item (QListWidgetItem): Row reached by native mouse tracking.
        Returns:
            None: Previews the row, leaving headings and menu targets alone.
        """
        entry = self._entry(item)
        if entry is None:
            return
        if item is self._results.currentItem() and entry.path:
            self._preview(entry)
        else:
            self._results.setCurrentItem(item)

    def _topic_link(self, url: QUrl) -> None:
        """Reveal a guide's linked action using its live menu reference.

        Args:
            url (QUrl): Guide URL holding an action ID.
        Returns:
            None: Locates the real action or keeps the guide open.
        """
        if url.scheme() != "action":
            return
        entry = next((value for value in self.index_entries()
                      if value.entry_id == url.path()), None)
        if entry is not None:
            self._show_menu_entry(entry)

    def _activate(self, item: QListWidgetItem | None) -> None:
        """Handle a deliberate click or Enter on a result.

        Args:
            item (QListWidgetItem | None): Activated result or heading.
        Returns:
            None: Shows the command location or the local topic text.
        """
        entry = self._entry(item)
        if entry is not None and entry.path:
            self._show_menu_entry(entry)

    def _show_selected(self) -> None:
        """Reveal the selected result on the user's explicit request.

        Returns:
            None: Hands off to the real menu or leaves exact path instructions.
        """
        self._activate(self._results.currentItem())

    def _can_reveal(self) -> bool:
        """Check that the real menu bar is controlled by this window.

        Returns:
            bool: True when this toolkit can post its actual window menus.
        """
        return self.menubar.isVisible() and not self.menubar.isNativeMenuBar()

    def _show_menu_entry(self, entry: HelpEntry) -> None:
        """Hand the interaction to the real menu or display its current route.

        Args:
            entry (HelpEntry): Selected command or setting result.
        Returns:
            None: Locates the item without invoking its action.
        """
        current = next((item for item in self.index_entries()
                        if item.entry_id == entry.entry_id), None)
        if current is None or not current.path:
            return
        if self._can_reveal() and not current.unavailable:
            query = self._query.text() if self._query is not None else ''
            self._close_dialog()
            if self._preview(current):
                return
            self.show_search()
            self._query.setText(query)
        if self._instruction is not None:
            self._instruction.setText(gettext("Open this path in the menu: {path}").format(
                path=" › ".join(current.path),
            ))
            self._instruction.show()
        elif hasattr(self.window, "statusBar"):
            self.window.statusBar().showMessage(" › ".join(current.path))

    def _preview(self, entry: HelpEntry) -> bool:
        """Post and highlight real menus while keeping search results reachable.

        Args:
            entry (HelpEntry): Current command result to demonstrate.
        Returns:
            bool: Whether Qt could open the actual menu chain and set its active action.
        """
        if entry.entry_id == self._preview_id and any(
            isValid(menu) and menu.isVisible() for menu in self._preview_menus
        ):
            return True
        self._clear_preview()
        target = self._targets.get(entry.entry_id)
        if target is None or not self._can_reveal() or entry.unavailable:
            return False
        chain, action = target
        menus = tuple(menu for _, menu in chain)
        if not isValid(action) or not action.isVisible() or not all(isValid(m) for m in menus):
            return False
        root_action, root = chain[0]
        if root_action not in self.menubar.actions():
            return False
        root_geometry = self.menubar.actionGeometry(root_action)
        if root_geometry.isEmpty():
            return False
        point = self.menubar.mapToGlobal(root_geometry.bottomLeft())
        if self.dialog is not None and not self._preview_has_room(menus, point):
            return False
        self._preview_id = entry.entry_id
        self._preview_menus = menus
        self._preview_chain = chain
        root.aboutToHide.connect(self._native_menu_hiding)
        for menu in menus:
            menu.triggered.connect(self._dismiss_after_command)
        self._set_filtering(True)
        root.popup(point)
        for (_, parent), (cascade, child) in zip(chain, chain[1:]):
            # Qt activates the submenu with its normal cascade ownership.
            # Posting the child independently would take a separate popup grab.
            parent.setActiveAction(cascade)
            if not child.isVisible():
                self._clear_preview()
                return False
        menus[-1].setActiveAction(action)
        return root.isVisible()

    def _dismiss_after_command(self, _action: QAction) -> None:
        """Retire the discovery surface after a normal menu activation.

        Args:
            _action (QAction): Command already handled by its original owner.
        Returns:
            None: Clears discovery and preserves focus chosen by the command.
        """
        self._menu_triggered = True
        self._retire_menu.start()

    def _native_menu_hiding(self) -> None:
        """Schedule cleanup after Qt completes its menu input event.

        Returns:
            None: Lets Qt finish any pending QAction dispatch before cleanup.
        """
        self._retire_menu.start()

    def _retire_native_menu(self) -> None:
        """Retire the preview after the original menu event has returned.

        Returns:
            None: Clears the revealed menu and dismisses Help after activation.
        """
        if self._menu_triggered:
            self._close_dialog(restore_focus=False)
        else:
            self._clear_preview()

    def _preview_has_room(self, menus: tuple[QMenu, ...], position: QPoint) -> bool:
        """Keep a revealed command from landing over a search result.

        Args:
            menus (tuple[QMenu, ...]): Live menu chain being posted.
            position (QPoint): Global anchor under the top menu caption.
        Returns:
            bool: Whether the search list stays clear of the projected menus.
        """
        viewport = self._results.viewport()
        results = QRect(viewport.mapToGlobal(QPoint()), viewport.size())
        screen = QApplication.screenAt(position) or self.window.screen()
        available = screen.availableGeometry()
        for menu in menus:
            size = menu.sizeHint()
            x = max(available.left(), min(position.x(), available.right() - size.width() + 1))
            y = max(available.top(), min(position.y(), available.bottom() - size.height() + 1))
            if results.intersects(QRect(QPoint(x, y), size)):
                return False
            position = QPoint(x + size.width(), y)
        return True

    def _clear_preview(self) -> None:
        """Hide this controller's posted menu chain, deepest menu first.

        Returns:
            None: Removes all temporary active rows and popup ownership.
        """
        menus, self._preview_menus = self._preview_menus, ()
        self._retire_menu.stop()
        self._menu_triggered = False
        self._preview_id = None
        self._pressed_result = None
        self._pointer_in_menu = False
        if menus and isValid(menus[0]):
            menus[0].aboutToHide.disconnect(self._native_menu_hiding)
        for menu in reversed(menus):
            if isValid(menu):
                menu.triggered.disconnect(self._dismiss_after_command)
                if menu.isVisible():
                    menu.setActiveAction(None)
                    menu.hide()
        if self.dialog is None:
            self._set_filtering(False)
        self._preview_chain = ()

    def _set_filtering(self, enabled: bool) -> None:
        """Observe app input only while search needs shared popup routing.

        Args:
            enabled (bool): Whether a help surface is currently open.
        Returns:
            None: Installs or retires one application filter.
        """
        if enabled == self._filtering:
            return
        application = QApplication.instance()
        if application is not None:
            if enabled:
                application.installEventFilter(self)
            else:
                application.removeEventFilter(self)
            self._filtering = enabled

    @staticmethod
    def _contains(widget: QWidget, point: QPoint) -> bool:
        """Check a point against the visible client rectangle of a widget.

        Args:
            widget (QWidget): Widget whose current bounds apply.
            point (QPoint): Global mouse position from a toolkit event.
        Returns:
            bool: True when the point lies in the widget's visible rectangle.
        """
        return widget.isVisible() and widget.rect().contains(widget.mapFromGlobal(point))

    def _move_result(self, delta: int) -> None:
        """Move selection by one row while skipping section headers.

        Args:
            delta (int): Direction, positive toward the next result.
        Returns:
            None: Changes only the selected entry and its preview.
        """
        rows = self._results
        start = rows.currentRow()
        for row in range(start + delta, rows.count() if delta > 0 else -1, delta):
            item = rows.item(row)
            if item is not None and self._entry(item) is not None:
                rows.setCurrentItem(item)
                rows.scrollToItem(item)
                return
        if self._entry(rows.currentItem()) is not None:
            self._select_hovered(rows.currentItem())

    def _route_key(self, watched: QObject, event: QKeyEvent) -> bool:
        """Keep search keyboard navigation separate from actual menu activation.

        Args:
            watched (QObject): Widget receiving the original key press.
            event (QKeyEvent): Original Qt input event.
        Returns:
            bool: True only for keys handled by the search interaction.
        """
        key = event.key()
        menu_grab = watched in self._preview_menus
        if key == Qt.Key.Key_Escape:
            self._close_dialog()
            return True
        if menu_grab and self._pointer_in_menu:
            return False
        if key in (Qt.Key.Key_Down, Qt.Key.Key_Up):
            self._move_result(1 if key == Qt.Key.Key_Down else -1)
            return True
        if key in (Qt.Key.Key_Return, Qt.Key.Key_Enter):
            self._show_selected()
            return True
        if menu_grab and self._query is not None:
            self._clear_preview()
            self._query.setFocus()
            QCoreApplication.sendEvent(self._query, event)
            return True
        return False

    def _route_pointer(self, watched: QObject, event: QMouseEvent) -> bool:
        """Allow pointer travel between results and the actual menu chain.

        Args:
            watched (QObject): Widget receiving the original pointer event.
            event (QMouseEvent): Actual mouse position and button information.
        Returns:
            bool: Whether the event was routed to search during a menu grab.
        """
        point = event.globalPosition().toPoint()
        if any(isValid(menu) and self._contains(menu, point) for menu in self._preview_menus):
            if event.type() == QEvent.Type.MouseMove:
                self._pointer_in_menu = True
            return False
        self._pointer_in_menu = False
        if not self._contains(self.dialog, point):
            if event.type() == QEvent.Type.MouseButtonPress:
                self._close_dialog(restore_focus=False)
            return False
        if watched not in self._preview_menus:
            return False
        viewport = self._results.viewport()
        if self._contains(viewport, point):
            item = self._results.itemAt(viewport.mapFromGlobal(point))
            if item is not None:
                if event.type() == QEvent.Type.MouseMove:
                    self._select_hovered(item)
                elif event.type() == QEvent.Type.MouseButtonPress:
                    self._pressed_result = item
                elif self._pressed_result is item and event.button() == Qt.MouseButton.LeftButton:
                    self._activate(item)
            return True
        if event.type() == QEvent.Type.MouseButtonRelease and event.button() == Qt.MouseButton.LeftButton:
            if self._contains(self._show_button, point):
                self._show_selected()
            elif self._contains(self._close_button, point):
                self._close_dialog()
        if event.type() == QEvent.Type.MouseButtonPress and self._contains(self._query, point):
            self._clear_preview()
            self._query.setFocus()
            self._query.setCursorPosition(
                self._query.cursorPositionAt(self._query.mapFromGlobal(point)),
            )
        return True

    def eventFilter(self, watched: QObject, event: QEvent) -> bool:
        """Observe dismissal and route input between the panel and live menus.

        Args:
            watched (QObject): Qt input target or owner receiving this event.
            event (QEvent): Event currently being delivered.
        Returns:
            bool: True only when this controller handled the event.
        """
        kind = event.type()
        if isinstance(event, QKeyEvent) and kind == QEvent.Type.KeyPress:
            context = self._context_widgets.get(watched)
            if event.key() == Qt.Key.Key_F1 and context is not None:
                self.show_contextual_help((context,))
                return True
        if self.dialog is None:
            if self._preview_menus and kind == QEvent.Type.ApplicationDeactivate:
                self._clear_preview()
            if isinstance(event, QKeyEvent) and kind == QEvent.Type.KeyPress:
                if event.key() == Qt.Key.Key_Escape and watched in self._preview_menus:
                    self._clear_preview()
                    return True
            return False
        if kind == QEvent.Type.ApplicationDeactivate or (
            watched is self.window and kind in (QEvent.Type.Hide, QEvent.Type.Close)
        ):
            self._close_dialog(restore_focus=False)
            return False
        if isinstance(event, QMouseEvent) and kind in (
            QEvent.Type.MouseMove, QEvent.Type.MouseButtonPress, QEvent.Type.MouseButtonRelease,
        ):
            return self._route_pointer(watched, event)
        if isinstance(event, QKeyEvent) and kind == QEvent.Type.KeyPress:
            if watched in self._preview_menus or watched is self.dialog or (
                isinstance(watched, QWidget) and self.dialog.isAncestorOf(watched)
            ):
                return self._route_key(watched, event)
        return False

    def _close_dialog(self, *, restore_focus: bool = True) -> None:
        """Dismiss search and close any currently previewed native menu.

        Args:
            restore_focus (bool): Whether focus should return to the opener.
        Returns:
            None: The original work surface receives normal input again.
        """
        self._restore_focus = restore_focus
        if self.dialog is not None:
            self.dialog.reject()
        else:
            self._clear_preview()

    def _dialog_finished(self) -> None:
        """Retire the current help panel and its transient input hooks.

        Returns:
            None: Releases widgets and returns focus to a surviving opener.
        """
        self.dialog = None
        self._clear_preview()
        self._set_filtering(False)
        self._context_override = None
        focus, self._focus = self._focus, None
        if self._restore_focus and focus is not None and isValid(focus) and focus.isVisible():
            focus.setFocus()
        self._query = self._results = self._details = self._instruction = None
        self._show_button = self._close_button = None

    def focused_editor(self) -> QWidget | None:
        """Return the original text editor while the help panel owns focus.

        Returns:
            QWidget | None: Live pre-search focus, or normal application focus
                when help is closed.
        """
        focus = self._focus if self.dialog is not None else QApplication.focusWidget()
        return focus if focus is not None and isValid(focus) else None
