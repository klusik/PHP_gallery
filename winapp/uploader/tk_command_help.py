# Project: PHP Gallery
# Repository: https://github.com/klusik/PHP_gallery
# File: winapp/uploader/tk_command_help.py
# Module Type: Legacy Tk UI adapter
# Purpose: Present searchable live menu commands and contextual help.
# Responsibilities: Read live Tk menu structure and explain navigation.
# Author: Rudolf Klusal
# License: MIT License (see LICENSE file in repository)

"""Present local help using the native Tk menu structure."""

from dataclasses import dataclass
from typing import Callable
import tkinter as tk
from tkinter import ttk

from uploader.help_content import action_entry, help_topics
from uploader.help_search import HelpEntry, HelpIndex
from uploader.localization import gettext
from uploader.overlay import OverlayPanel
from uploader.ui_shell import active_panel
from uploader.ui_theme import Button

# Purpose: Keep results and instructions in one compact Tk surface.
# Type: tuple[int, int]. Units: Tk pixels (width, height).
# Scope: One command help panel. Consumers: open and _position_near_anchor.
# Rationale: Fits localized navigation alongside a usable scrollable list.
HELP_PANEL_SIZE = (580, 420)
# Purpose: Keep the Help panel clear of the containing panel edges.
# Type: int. Units: Tk pixels. Scope: One Help panel.
# Consumers: TkCommandHelp._position_near_anchor. Rationale: Matches the shell inset.
HELP_PANEL_MARGIN = 12


def add_help_command(
    menu: tk.Menu, action_id: str, label: str, action: Callable[[], object],
    shortcut: str = "",
) -> int:
    """Register a real menu entry and attach its stable search identity.

    Args:
        menu (tk.Menu): Actual menu accepting the command.
        action_id (str): Stable identifier independent of label and location.
        label (str): Localized caption displayed by the native menu.
        action (Callable[[], object]): Normal application callback for the item.
        shortcut (str): Native accelerator text, or empty when no shortcut exists.
    Returns:
        int: The newly added menu index for owners that update its state.
    """
    menu.add_command(label=label, command=action, accelerator=shortcut)
    index = menu.index('end')
    if index is None:
        raise tk.TclError('The command was not added to its menu.')
    ids = getattr(menu, '_winapp_help_ids', {})
    ids[str(menu.entrycget(index, 'command'))] = action_id
    menu._winapp_help_ids = ids
    return index


@dataclass
class _MenuScope:
    """Describe a live menu and the action IDs assigned to its entries.

    Attributes:
        menu (tk.Menu): Actual menu widget queried whenever search refreshes.
        trigger (tk.Misc): Existing widget that ordinarily opens this menu.
        path (Callable[[], tuple[str, ...]]): Current breadcrumb to the menu.
        actions (dict[str, str]): Native command tokens and their stable IDs.
        unavailable (Callable[[str], str] | None): Explanation for disabled items.
        context (str | None): Topic context while the popup's trigger is visible.
    """

    menu: tk.Menu
    trigger: tk.Misc
    path: Callable[[], tuple[str, ...]]
    actions: dict[str, str]
    unavailable: Callable[[str], str] | None = None
    context: str | None = None


class TkCommandHelp:
    """Provide nonmodal command search inside the existing Tk window.

    Menu entries are read from their actual Tk menus on each refresh. Selecting
    a result never runs its command; this adapter gives its real breadcrumb and
    platform-appropriate instructions for opening the menu.
    """

    def __init__(
        self,
        owner: tk.Misc,
        menu: tk.Menu,
        contexts: Callable[[], tuple[str, ...]],
        unavailable: Callable[[str], str] | None = None,
    ) -> None:
        """Initialize the live menu source and contextual help provider.

        Args:
            owner (tk.Misc): Existing application widget hosting the panel.
            menu (tk.Menu): Current root menu bar.
            contexts (Callable[[], tuple[str, ...]]): Current UI context keys.
            unavailable (Callable[[str], str] | None): Live disabled-action reason.
        Returns:
            None: Creates the search index and defers the panel until requested.
        """
        self.owner = owner
        self.menu = menu
        self.contexts = contexts
        self.index = HelpIndex()
        self.scopes = [_MenuScope(menu, owner, lambda: (), {}, unavailable)]
        self.panel: OverlayPanel | None = None
        self.query = tk.StringVar(owner, value="")
        self.results: ttk.Treeview | None = None
        self.detail: ttk.Label | None = None
        self.entry: ttk.Entry | None = None
        self.show_button: Button | None = None
        self.related: ttk.Combobox | None = None
        self._related_actions: tuple[str, ...] = ()
        self._entries: dict[str, HelpEntry] = {}
        self._selected: dict[str, HelpEntry] = {}
        self._after: str | None = None
        self._focus_after: str | None = None
        self.open_contexts: tuple[str, ...] = ()
        self.topics = help_topics()
        self.query.trace_add("write", lambda *_: self._schedule_refresh())
        self.owner.bind("<Button-1>", self._outside_click, add="+")
        self.owner.bind("<FocusOut>", self._focus_out, add="+")
        self.owner.bind("<Unmap>", self._owner_unmapped, add="+")

    def register_popup(
        self,
        menu: tk.Menu,
        trigger: tk.Misc,
        path: Callable[[], tuple[str, ...]],
        actions: dict[str, int],
        unavailable: Callable[[str], str] | None = None,
        context: str | None = None,
    ) -> None:
        """Register a secondary real menu while its containing dialog exists.

        Args:
            menu (tk.Menu): Existing popup menu to inspect live.
            trigger (tk.Misc): Existing control that opens the menu.
            path (Callable[[], tuple[str, ...]]): Current parent breadcrumb.
            actions (dict[str, int]): Stable action IDs mapped to menu indexes.
            unavailable (Callable[[str], str] | None): Live availability reason.
            context (str | None): Context key attached to this live menu scope.
        Returns:
            None: Adds the popup to subsequent searches without owning its life.
        """
        self.scopes.append(_MenuScope(
            menu, trigger, path, {
                str(menu.entrycget(index, 'command')): action_id
                for action_id, index in actions.items()
            }, unavailable, context,
        ))
        trigger.bind(
            "<Destroy>",
            lambda event, target=menu: self._remove_scope(event, target),
            add="+",
        )

    def _remove_scope(self, event: tk.Event, menu: tk.Menu) -> None:
        """Release a popup scope as soon as its owning trigger is destroyed.

        Args:
            event (tk.Event): Tk Destroy event from the registered trigger.
            menu (tk.Menu): Menu whose dialog-owned widgets are being released.
        Returns:
            None: Removes only the scope paired with the destroyed trigger.
        """
        if event.widget is not None:
            self.scopes = [scope for scope in self.scopes
                           if scope.menu is not menu]

    def open(
        self,
        query: str = "",
        *,
        topic_id: str | None = None,
    ) -> None:
        """Show search or a selected help topic without taking a modal grab.

        Args:
            query (str): Optional initial user query.
            topic_id (str | None): Optional topic identifier to locate.
        Returns:
            None: Displays the in-window help surface and focuses search.
        """
        host = active_panel(self.owner)
        anchor = None
        if host is not None:
            anchor = next((scope.trigger for scope in self.scopes
                           if self._within(scope.trigger, host)
                           and self._scope_alive(scope)), None)
            if anchor is None:
                return
        self._ensure_panel(host if host is not None else self.owner)
        self.query.set(query)
        focus = self.owner.focus_get()
        if focus is None or not self._within(focus, self.panel):
            self.panel._previous_focus = focus
        self.panel.deiconify()
        self._position_near_anchor(anchor)
        self._prioritize_help_keys()
        self.entry.focus_set()
        self.entry.selection_range(0, "end")
        self._refresh()
        if topic_id:
            for row, entry in self._selected.items():
                if entry.entry_id == topic_id:
                    self.results.selection_set(row)
                    self.results.see(row)
                    self._show_entry(entry)
                    break

    def _position_near_anchor(self, anchor: tk.Misc | None) -> None:
        """Place the panel beside its invoking control within the same window.

        Args:
            anchor (tk.Misc | None): Existing dialog trigger, or None for the menu bar.
        Returns:
            None: Keeps the panel fully visible within the invoking toplevel.
        """
        self.owner.update_idletasks()
        host = self.panel.host
        margin = HELP_PANEL_MARGIN
        width = min(HELP_PANEL_SIZE[0], max(1, host.winfo_width() - 2 * margin))
        height = min(HELP_PANEL_SIZE[1], max(1, host.winfo_height() - 2 * margin))
        x = host.winfo_width() - width - margin
        y = margin
        if anchor is not None:
            x = anchor.winfo_rootx() - host.winfo_rootx()
            trigger_y = anchor.winfo_rooty() - host.winfo_rooty()
            y = trigger_y + anchor.winfo_height()
            if y + height > host.winfo_height() - margin:
                y = trigger_y - height
        x = max(margin, min(x, host.winfo_width() - width - margin))
        y = max(margin, min(y, host.winfo_height() - height - margin))
        self.panel.place(relx=0, rely=0, anchor='nw', x=x, y=y, width=width, height=height)

    def contextual_help(self, _event: tk.Event | None = None) -> None:
        """Open contextual help topics relevant to the active application view.

        Args:
            _event (tk.Event | None): Tk key event, or None from a menu command.
        Returns:
            None: Shows contextual topics and focuses the search field.
        """
        self.open()

    def _ensure_panel(self, host: tk.Misc) -> None:
        """Create the compact panel once in the current host window.

        Args:
            host (tk.Misc): Existing root or embedded window containing Help.
        Returns:
            None: Builds keyboard-operable search, results and guidance controls.
        """
        if self.panel is not None and self.panel.winfo_exists():
            if self.panel.host is host:
                return
            self.panel.destroy()
        self.panel = OverlayPanel(
            self.owner, gettext("Search commands and help…"),
            width=HELP_PANEL_SIZE[0], height=HELP_PANEL_SIZE[1], host=host,
        )
        self.panel.protocol('WM_DELETE_WINDOW', self._close)
        body = self.panel.body
        body.columnconfigure(0, weight=1)
        body.rowconfigure(1, weight=1)
        self.entry = ttk.Entry(body, textvariable=self.query)
        self.entry.grid(row=0, column=0, sticky="ew", pady=(0, 8))
        self.results = ttk.Treeview(body, show="tree", takefocus=True, selectmode="browse")
        self.results.grid(row=1, column=0, sticky="nsew")
        scrollbar = ttk.Scrollbar(body, orient="vertical",
                                  command=self.results.yview)
        scrollbar.grid(row=1, column=1, sticky="ns")
        self.results.configure(yscrollcommand=scrollbar.set)
        self.detail = ttk.Label(body, text="", justify="left")
        self.detail.grid(row=2, column=0, columnspan=2, sticky="ew",
                         pady=(8, 0))
        body.bind('<Configure>', lambda event: self.detail.configure(
            wraplength=max(1, event.width - 2 * HELP_PANEL_MARGIN),
        ))
        self.related = ttk.Combobox(body, state='readonly')
        self.related.grid(row=3, column=0, columnspan=2, sticky='ew')
        self.related.grid_remove()
        self.related.bind('<<ComboboxSelected>>', self._related_selected)
        show = Button(self.panel.footer, text=gettext("Show in menu"),
                      command=self._show_selected)
        show.pack(side="left")
        self.show_button = show
        self.results.bind("<<TreeviewSelect>>", self._result_selected, add="+")
        self.results.bind("<Return>", lambda _event: self._show_selected()
                          or "break", add="+")
        self.entry.bind("<Down>", self._focus_results, add="+")
        self.entry.bind("<Return>", lambda _event: self._show_selected() or "break")
        for control in (self.entry, self.results, self.related, show, self.panel.close_button):
            control.bind('<Escape>', self._escape)

    def _schedule_refresh(self) -> None:
        """Coalesce rapid typing into one live menu search refresh.

        Returns:
            None: Schedules the latest query for the Tk event loop.
        """
        if self._after is None and self.panel is not None and self.panel._visible:
            self._after = self.owner.after_idle(self._refresh)

    def _refresh(self) -> None:
        """Rebuild results from current menu labels, states and help topics.

        Returns:
            None: Publishes grouped deterministic results without executing them.
        """
        if self._after is not None:
            try:
                self.owner.after_cancel(self._after)
            except tk.TclError:
                pass
            self._after = None
        entries = self._live_entries()
        self._entries = {entry.entry_id: entry for entry in entries}
        matches = self.index.search(entries, self.query.get(), self.open_contexts)
        self.results.delete(*self.results.get_children())
        self._selected.clear()
        group_names = {
            "menu": gettext("Menu items"),
            "topic": gettext("Help topics"),
            "setting": gettext("Settings"),
        }
        groups: dict[str, str] = {}
        for result in matches:
            group = groups.get(result.kind)
            if group is None:
                group = "group-" + result.kind
                groups[result.kind] = group
                self.results.insert("", "end", iid=group,
                                    text=group_names[result.kind],
                                    open=True, tags=("group",))
            iid = "result-" + str(len(self._selected))
            self._selected[iid] = result
            label = result.label
            self.results.insert(group, "end", iid=iid, text=label)
        for group in groups.values():
            self.results.item(group, open=True)
        children = self.results.get_children()
        if children:
            self.results.selection_set(children[0])
            first = self.results.get_children(children[0])
            if first:
                self.results.selection_set(first[0])
                self.results.focus(first[0])
                self._show_entry(self._selected[first[0]])
        elif self.detail is not None:
            self.detail.configure(text=gettext("No matching commands or help topics."))
            self.related.grid_remove()
            self.show_button.state(['disabled'])

    def _live_entries(self) -> tuple[HelpEntry, ...]:
        """Read actual visible menu entries and current state from Tk menus.

        Returns:
            tuple[HelpEntry, ...]: Current menu actions followed by shared topics.
        """
        entries: list[HelpEntry] = []
        scoped_contexts: list[str] = []
        self.scopes = [scope for scope in self.scopes
                       if scope.trigger is self.owner or self._scope_alive(scope)]
        for scope in tuple(self.scopes):
            if not scope.menu.winfo_exists():
                continue
            try:
                if scope.trigger is not self.owner and not scope.trigger.winfo_viewable():
                    continue
            except tk.TclError:
                continue
            base = scope.path()
            if scope.context:
                scoped_contexts.append(scope.context)
            entries.extend(self._walk_menu(
                scope.menu, base, scope.actions, scope.unavailable,
            ))
        self.open_contexts = tuple(dict.fromkeys((*self.contexts(), *scoped_contexts)))
        for topic in self.topics:
            entries.append(topic.entry())
        return tuple(entries)

    @staticmethod
    def _scope_alive(scope: _MenuScope) -> bool:
        """Return whether a registered popup still has its original widgets.

        Args:
            scope (_MenuScope): Registered live menu source.
        Returns:
            bool: True while both trigger and menu remain valid Tk widgets.
        """
        try:
            return bool(scope.trigger.winfo_exists() and scope.menu.winfo_exists())
        except tk.TclError:
            return False

    def _walk_menu(
        self,
        menu: tk.Menu,
        path: tuple[str, ...],
        actions: dict[str, str],
        unavailable: Callable[[str], str] | None = None,
        parent_disabled: bool = False,
    ) -> list[HelpEntry]:
        """Traverse a real menu cascade and capture its current user-facing data.

        Args:
            menu (tk.Menu): Menu to inspect.
            path (tuple[str, ...]): Actual ancestor labels.
            actions (dict[str, str]): Popup-native command tokens and their stable IDs.
            unavailable (Callable[[str], str] | None): Localized disabled reason.
            parent_disabled (bool): Whether an ancestor menu entry is disabled.
        Returns:
            list[HelpEntry]: Search entries reflecting current labels and states.
        """
        result: list[HelpEntry] = []
        menu_ids: dict[str, str] = getattr(menu, '_winapp_help_ids', {})
        end = menu.index("end")
        if end is None:
            return result
        for index in range(end + 1):
            try:
                kind = menu.type(index)
                label = str(menu.entrycget(index, "label") or "")
                if kind == "separator" or not label:
                    continue
                current_path = (*path, label)
                disabled = parent_disabled or menu.entrycget(index, 'state') == 'disabled'
                if kind == "cascade":
                    child = menu.nametowidget(menu.entrycget(index, "menu"))
                    result.extend(self._walk_menu(
                        child, current_path, {}, unavailable, disabled,
                    ))
                    continue
                command = str(menu.entrycget(index, 'command'))
                action_id = actions.get(command) or menu_ids.get(command) or '/'.join(current_path)
                reason = (unavailable(action_id)
                          if disabled and unavailable is not None else "")
                if not reason and disabled:
                    reason = gettext("This command is currently unavailable.")
                result.append(action_entry(
                    action_id, label, path=current_path,
                    shortcut=str(menu.entrycget(index, "accelerator") or ""),
                    unavailable=reason,
                    kind='setting' if action_id.startswith('settings.') else 'menu',
                ))
            except tk.TclError:
                continue
        return result

    def _result_selected(self, _event: tk.Event) -> None:
        """Present the selected result's real path and safe navigation guidance.

        Args:
            _event (tk.Event): Tree selection event.
        Returns:
            None: Updates details only; no menu command is dispatched.
        """
        selected = self.results.selection()
        if selected and selected[0] in self._selected:
            self._show_entry(self._selected[selected[0]])

    def _show_entry(self, entry: HelpEntry) -> None:
        """Explain where an entry lives without activating its command.

        Args:
            entry (HelpEntry): Current search result.
        Returns:
            None: Displays the breadcrumb, state and exact navigation instruction.
        """
        self.related.grid_remove()
        self._related_actions = ()
        if entry.kind == "topic":
            self.show_button.state(['disabled'])
            topic = next((item for item in self.topics
                          if item.topic_id == entry.entry_id), None)
            text = topic.body if topic is not None else entry.description
            if topic is not None:
                self._related_actions = tuple(
                    key for key in topic.action_ids if key in self._entries
                )
                if self._related_actions:
                    self.related.configure(values=tuple(
                        ' › '.join(self._entries[key].path) for key in self._related_actions
                    ))
                    self.related.set(gettext('Related actions'))
                    self.related.grid()
        else:
            self.show_button.state(['!disabled'])
            path = ' › '.join(entry.path)
            text = '\n'.join(part for part in (
                path, entry.shortcut, entry.description, entry.unavailable,
            ) if part)
        self.detail.configure(text=text)

    def _related_selected(self, _event: tk.Event) -> None:
        """Show a linked guide action through its current native path.

        Args:
            _event (tk.Event): Selection from the related actions control.
        Returns:
            None: Looks up the stable action and explains where it lives.
        """
        index = self.related.current()
        if index >= 0:
            self._show_path(self._related_actions[index])

    def _show_selected(self) -> None:
        """Show guidance for the selected item without invoking it.

        Returns:
            None: Keeps the panel open and never calls the target menu command.
        """
        selected = self.results.selection()
        if selected and selected[0] in self._selected:
            entry = self._selected[selected[0]]
            if entry.path:
                self._show_path(entry.entry_id)

    def _show_path(self, action_id: str) -> None:
        """Display instructions for opening a real current menu entry.

        Args:
            action_id (str): Stable identifier of the selected native command.
        Returns:
            None: Explains the exact route without posting a native menu.
        """
        entry = next((item for item in self._live_entries() if item.entry_id == action_id), None)
        if entry is not None:
            instruction = gettext('Open this path in the menu: {path}').format(
                path=' › '.join(entry.path),
            )
            self.detail.configure(text='\n'.join(part for part in (
                instruction, entry.description, entry.unavailable,
            ) if part))

    def _focus_results(self, _event: tk.Event) -> str:
        """Move keyboard focus from query entry into the result list.

        Args:
            _event (tk.Event): Down-arrow key event.
        Returns:
            str: Tk break marker after moving focus.
        """
        self.results.focus_set()
        children = self.results.get_children()
        if children:
            first = self.results.get_children(children[0])
            if first:
                self.results.focus(first[0])
                self.results.selection_set(first[0])
                self._show_entry(self._selected[first[0]])
        return "break"

    def _escape(self, _event: tk.Event) -> str:
        """Dismiss the help surface without changing application state.

        Args:
            _event (tk.Event): Escape key event.
        Returns:
            str: Tk break marker after closing the panel.
        """
        self._close()
        return "break"

    def _close(self, *, restore_focus: bool = True) -> None:
        """Retire current help and its pending callbacks without taking a grab.

        Args:
            restore_focus (bool): Whether the invoking widget keeps focus.
        Returns:
            None: Releases the Help surface while retaining the last menu owner.
        """
        for callback in (self._after, self._focus_after):
            if callback is not None:
                self.owner.after_cancel(callback)
        self._after = self._focus_after = None
        if self.panel is not None and self.panel.winfo_exists():
            if not restore_focus:
                self.panel._previous_focus = None
            self.panel.withdraw()

    def _prioritize_help_keys(self) -> None:
        """Give Help first choice on Escape while a report owns the grab.

        Returns:
            None: Child Escape bindings come before the containing panel tag.
        """
        for widget in (
            self.entry, self.results, self.related, self.show_button, self.panel.close_button,
        ):
            tags = tuple(widget.bindtags())
            widget.bindtags((str(widget), *(tag for tag in tags if tag != str(widget))))

    @staticmethod
    def _within(widget: tk.Misc, parent: tk.Misc) -> bool:
        """Check whether a Tk widget lives under a particular application panel.

        Args:
            widget (tk.Misc): Focus, pointer or menu trigger widget.
            parent (tk.Misc): Candidate owning panel.
        Returns:
            bool: Whether the widget belongs to that panel.
        """
        current = widget
        while current is not None:
            if current is parent:
                return True
            current = getattr(current, 'master', None)
        return False

    def _focus_out(self, _event: tk.Event) -> None:
        """Check focus after Tk finishes a native window focus change.

        Args:
            _event (tk.Event): Focus leaving a widget in the application.
        Returns:
            None: Coalesces focus changes while the help panel is visible.
        """
        if self.panel is not None and self.panel._visible and self._focus_after is None:
            self._focus_after = self.owner.after_idle(self._check_focus)

    def _check_focus(self) -> None:
        """Close help when the application window loses focus to another app.

        Returns:
            None: Leaves the other window's focus alone.
        """
        self._focus_after = None
        if self.owner.focus_displayof() is None:
            self._close(restore_focus=False)

    def _owner_unmapped(self, event: tk.Event) -> None:
        """End Help if its containing window is hidden.

        Args:
            event (tk.Event): Tk event from the owner or its children.
        Returns:
            None: Clears Help when the underlying owner becomes unavailable.
        """
        if self.panel is not None and event.widget in (self.owner, self.panel.host):
            self._close(restore_focus=False)

    def _outside_click(self, event: tk.Event) -> None:
        """Dismiss the panel after an outside click without consuming it.

        Args:
            event (tk.Event): Root bindtag click delivered after child bindings.
        Returns:
            None: Hides help only when the click target is outside the panel.
        """
        if self.panel is None or not self.panel._visible:
            return
        if not self._within(event.widget, self.panel):
            self._close(restore_focus=False)
