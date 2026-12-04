# WinApp command discovery

A person who wants to resume an upload or make a flight PDF can describe that
goal in Help. The result gives them the command's current name, where to find
it on future visits, and any prerequisite. Only the original command entry
point performs the action. [Issue #472](https://github.com/klusik/PHP_gallery/issues/472)

## Baseline and menu changes

The audit used the WinApp 2.0.11 source at `d0c411f97d2440c3e49a4fcc5b9cbe8bbb200a70`.
The Qt and Tk shells each had **File**, **Edit**, **View**, **Tools** and
**Help**. Both already provided F1 guidance, diagnostics and About. The
Qt dependency is pinned to PySide6 Essentials and Shiboken 6.10.3. The
installed Windows baseline uses CPython 3.14 and supports Tcl/Tk 9. Source
launches use the Tcl/Tk shipped with their Python. The entry-point refactor
issue covers ownership in some of the same files. No WinApp pull request was
open during the audit. This feature keeps the current owners and the launcher
interface. [Backend strategy](WINAPP_GUI_BACKENDS.md) · [Refactor issue #443](https://github.com/klusik/PHP_gallery/issues/443)

| Before | After | User reason |
| --- | --- | --- |
| File held import source choices, local folders and Exit. | File keeps direct import choices and application file actions. | People can continue to open files with the established shortcut. |
| Edit held text commands and Settings. | Edit keeps the focused editor commands. Settings has its own menu or the native macOS application menu where applicable. | Preferences have one discoverable entry point. |
| View mixed Photos, Watcher, Import, Activity, AI and Settings. | Photos and Uploads group their task routes. View retains Activity and AI. | Users see job controls next to the work that uses them. |
| Tools mixed gateway, backend, queue and support actions. | Settings owns connection and interface actions. Uploads owns queue actions. Help owns diagnostics and updates. | Each command sits next to a related task. |
| Choose gallery lived in Tools and the gallery header. | Photos contains the real chooser and still has the header shortcut. | Browsing and choosing a gallery share a location. |
| Saved reports opened from Watcher controls. | Flight provides a direct Saved flights route. More report actions offers local PDF creation and opening in the saved-flights window. | A saved flight can be found without starting a recording, and a new PDF is distinct from an existing edition. |
| Help supplied a general message, diagnostics and About. | Help adds search, context and local guides. | A user can look up an intent and learn the actual location. |

## Existing command owners

| Surface | Routes and command owners |
| --- | --- |
| Shared shell affordances | `qt_application.py` and `watcher/ui/shell.py` build menu bars, workspace navigation, link controls and tray menus. Text editing goes to the remembered field. Updates, shutdown, restart, diagnostics and preferences keep their existing controllers. |
| Import, queue and history | File pickers enter `qt_import.py` or `watcher/ui/imports_activity.py`. Import owns preflight, start, pause, resume, retry and cancel. Activity owns selection and route back to Import. The queue controls supply current readiness. |
| Watcher and live flight | `qt_capture.py`, `watcher/ui/watcher.py` and `flight/ui/lifecycle.py` own start, progress, interruption, stop and finish. Flight recording follows the Watcher and simulator configuration. SimConnect and independent UTC writes stay on their shared owners. |
| Saved flights | `qt_operator_views.py`, `qt_flight_reports.py` and `flight/ui/reports.py` own saved rows, report menus, local generation, opening and delivery. A selected report, busy worker or capture and the active gallery can affect readiness. |
| Qt Photos and Lightbox | `qt_photos.py`, `photos/qt/actions.py`, `photos/qt/ui_mixin.py` and `qt_gallery_playback.py` own the gallery options, folder and gallery context menus, photo actions, map copy commands, slideshow and music. Their contents depend on the selected row, gallery grant and playback state. |
| Tk Photos and Lightbox | `photos/tk/workspace/{catalogue,layout,actions}.py` and `photos/tk/viewer/view.py` own contextual cards and the viewer actions. The keyboard routes and standard contextual gestures still reach these surfaces. |
| Settings and AI | `qt_settings.py`, `watcher/ui/settings/`, `qt_ai.py` and the existing Tk worker UI own preference writes, connection controls, backend choice and AI commands. |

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
Those menus and Tk native menu sessions use the displayed route when the
adapter cannot safely keep the search surface and a posted menu interactive
together. The path instructions are permanent compatibility behavior for
native toolkit menus. Changing that behavior requires native display, focus,
normal command activation and dismissal evidence on the affected backend.
[Qt menu](https://doc.qt.io/qtforpython-6/PySide6/QtWidgets/QMenu.html)
[Qt menu bar](https://doc.qt.io/qtforpython-6/PySide6/QtWidgets/QMenuBar.html) · [Tk menu](https://www.tcl-lang.org/man/tcl8.6.13/TkCmd/menu.htm)

## Verification

The central WinApp suite discovers the shared search tests and the backend
interaction fixtures. The focused `command-help` diagnostic runs them on native
Windows and macOS, including the Qt path guidance on a desktop-owned menu bar.
BASIC covers source syntax and declaration contracts.

| Source window on Linux X11 | Main menu commands | Offline topics | Median search | Search p95 | Query to repaint p95 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Qt 6.10.3 | 31 | 13 | 7.50 ms | 11.98 ms | 14.12 ms |
| Tk 8.6 | 33 | 13 | 7.47 ms | 12.36 ms | 15.11 ms |

Each measurement covered 1,000 searches across eight queries in a disposable
source profile, with the live menu inventory read before measuring. The counts
depend on current command ownership. Search timing measures ranking and cache
lookup. Repaint timing used 96 separate queries through the native event loops
on a virtual X11 display. After warm-up and 300 open/close cycles, widget counts
were stable. Resident process memory increased by 12 KiB in Qt and 4 KiB in Tk
over those sampled cycles. The Saved flights window added its own real PDF
menu and showed the prerequisite in both frontends. The Qt run also opened the
actual Flight menu from an intent search. Evidence for Windows installation,
macOS native menu tracking, physical mixed-DPI panels, sustained idle resource
usage and a live simulator remains separate from this source-window exercise.
The draft pull request records exact-SHA checks and current coverage.
[Testing guide](../TESTING.md) · [Issue #472](https://github.com/klusik/PHP_gallery/issues/472)
