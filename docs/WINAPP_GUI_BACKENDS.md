# WinApp desktop runtime

## Development and support policy

WinApp ships Qt / PySide6 as its only desktop runtime. New desktop work, startup
recovery, settings, gallery views, and update flows use the Qt application.
There is no Tkinter runtime, selector, command-line override, or UI fallback.

Shared upload, persistence, transport, authorization, session recovery,
SimConnect, and AI behavior remain in their domain owners. Test those contracts
at the owning layer, then cover the Qt integration boundaries affected by a
change. Hosted GitHub Actions provides native Windows packaging and startup
qualification; Linux offscreen Qt checks do not replace it.

A failed supervised Qt startup is reported through the native Windows error
dialog with repair instructions. The standard installer replaces the app-local
runtime. Upgrades keep user profiles, credentials, gallery state, queue
journals, and history in their existing locations. Installer cleanup is
restricted to the prior installation's owned runtime directories.

## Composition

`winapp/gallery_watch_upload.pyw` is the compatibility entrypoint. It handles
headless flags before desktop composition. `uploader/launcher.py` owns launch,
instance activation, and shutdown. On Windows, `windows_startup.py` owns the
single-instance lease and activation event. `uploader/qt_startup.py` supervises
the Qt child and bounds startup readiness and teardown. A normal desktop session
uses one `QApplication`.

| Area | Qt owner | Shared domain owners |
| --- | --- | --- |
| Shell, Settings, tray | `qt_application.py`, `qt_settings.py` | `config`, `ConfigStore`, localization, `windows_startup.py` |
| Photos, gallery and Lightbox | `qt_gallery_editor.py`, `photos/qt/` | Linking session, gallery catalogue/media caches, thumbnail protocol, gallery preferences and raster services |
| Import and Activity | Qt application and import presentation | `imports/`, discovery, media, `JobStateStore`, upload journal and mode owners |
| Watcher and recovery | Qt application and Watcher Qt presentation | `watcher/workers/`, `watcher/runtime.py`, `watcher/state.py`, `watcher/profile.py`, `watcher/queue.py`, `watcher/recovery.py`, capture and mode owners |
| Flight and SimConnect | Qt flight presentation | `FlightRecorder`, finalization, flight jobs, delivery, rendering, SimBrief and SimConnect services |
| Linking | Qt Photos/linking views | `linking/` transport/session owners, offline linking, credential stores and mode fences |
| AI and updates | Qt application and update helper | Shared AI configuration, `self_update`, `update_helper`, update and restart checkpoints |

Qt Widgets provides native form and table controls. Qt Quick provides the
retained scene graph used by image-heavy views. Windows builds collect the
pinned PySide6 runtime, plugins, and QML resources into the replaceable
`_internal` directory. The Inno Setup upgrade path retires only recognized
runtime trees from the previous installation and preserves user data.

## Profile and upgrade compatibility

Prior versions could store a desktop-backend preference in the profile. The
Qt-only application ignores that legacy preference and starts Qt without
rewriting or deleting it. Profile migration must continue to preserve language,
connection credentials, gallery selections, upload history, retained queue
journals, and flight data. No upgrade path may require the retired UI to read or
convert existing data.

Qualification from a prior release should install the candidate over the real
released installer, confirm the prior runtime is retired, start and close the
Qt application, and compare protected profile state before and after the
upgrade. Hosted Windows qualification also inspects the installed runtime for
Tcl/Tk payloads. The release workflow records the exact source SHA, installer
hash, version, and native check results.

## Historical notes

Older releases used both Tkinter and Qt during the gradual frontend migration.
References elsewhere in issue records, old release notes, and archived test
results describe those historical builds only. They do not describe the current
WinApp runtime or a supported launch path.
