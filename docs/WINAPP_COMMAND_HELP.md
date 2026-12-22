# WinApp command discovery

A person who wants to resume an upload or make a flight PDF can describe that
goal in Help. The result gives them the command's current name, where to find
it on future visits, and any prerequisite. Only the original command entry
point performs the action. [Issue #472](https://github.com/klusik/PHP_gallery/issues/472)

Use the [binding Qt-only policy](WINAPP_GUI_BACKENDS.md).

<a id="baseline-and-menu-changes-historical"></a>

Current navigation keeps direct File imports and shortcuts, focused Edit
commands, Settings (native application menu on macOS), Photos and Uploads task
routes, View Activity and AI, Flight → Saved flights, and Help diagnostics
and updates. Photos retains both the real chooser and its header shortcut.
Saved flights keeps local generation distinct from opening an existing PDF.

## Current command owners

| Surface | Routes and command owners |
| --- | --- |
| Shared shell affordances | `qt_application.py` builds menus, workspace navigation, link controls and tray menus. Text editing goes to the remembered field. Updates, shutdown, restart, diagnostics and preferences retain their current owners. |
| Import, queue and history | `qt_import.py` owns the Import presentation and controls; Activity retains selection and route back to Import. |
| Watcher and live flight | `qt_capture.py` owns start, progress, interruption, stop and finish presentation. SimConnect and independent UTC writes stay on shared owners. |
| Saved flights | `qt_operator_views.py` and `qt_flight_reports.py` own saved rows, report menus, local generation, opening and delivery. |
| Photos and Lightbox | `qt_photos.py`, `photos/qt/actions.py`, `photos/qt/ui_mixin.py` and `qt_gallery_playback.py` own the gallery options, contextual photo/folder actions, slideshow and music. |
| Settings and AI | `qt_settings.py` and `qt_ai.py` own preference presentation, connection controls and AI commands. There is no backend selector. |

The gallery chooser and report actions were the primary icon-only routes
affected by this work. The Photos right-click and overflow controls are tied to
their current object, approval and operation. The adapters read only menu
scopes registered by their owners. A global query cannot construct a photo
deletion action or infer a grant. Tray and transient photo context commands
continue to be documented in their owning workflow topics.

## Search and interaction

`help_content.py` owns stable action IDs, localized descriptions, aliases and
article links. The adapters read visible labels, accelerators, paths and live
availability from their actual menu objects. `help_search.py` normalizes these
fields and ranks them offline. The cache retains normalized text for current
metadata. Context ranks text matches and puts relevant topics first in an empty
search. Commands remain discoverable when their current menu disables them.

Opening Help focuses the query. A change discards the previous selection and
reads current entries. Hover and keyboard navigation select where to look.
Show in menu resolves or explains the current path. A real menu receives its
ordinary pointer and keyboard events when the user enters it. Escape, an
outside click or losing the owning window dismisses the search interaction.
Localized articles link to stable actions in the same live catalog. The Python
modules are normal runtime imports and the translations are in the established
bundled catalogs. [Product design contract](PRODUCT_DESIGN_PRINCIPLES.md)

## Platform behavior

Qt can post actual in-window `QMenu` objects and select a live `QAction`.
It retains the cascade actions with their menu references for PySide wrapper
ownership. Submenus use Qt's ordinary cascade so the user can activate the
highlighted item with the original menu interaction. When a preview would cover
search results, the explicit Show in menu action hands off to the real menu.
Native macOS menubars belong to the desktop and keep their platform roles.
Those menus use the displayed route when the Qt adapter cannot safely keep
the search surface and a posted menu interactive together. The path instructions are permanent compatibility behavior for
native toolkit menus. Changing that behavior requires native display, focus,
normal command activation and dismissal evidence on the affected backend.
[Qt menu](https://doc.qt.io/qtforpython-6/PySide6/QtWidgets/QMenu.html)
[Qt menu bar](https://doc.qt.io/qtforpython-6/PySide6/QtWidgets/QMenuBar.html)

## Verification

The central WinApp suite discovers the shared search tests and Qt interaction
fixtures. Its `winapp-command-help` selection covers native Windows/macOS
and path guidance on a desktop-owned menu bar. BASIC owns source syntax and
declarations. See [the qualified test owner](../TESTING.md).

Record actual Windows installation, macOS native menu tracking, physical
mixed-DPI panels, sustained idle resource use and simulator results when
applicable. [Original menu and measurements](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_COMMAND_HELP.md#verification).
