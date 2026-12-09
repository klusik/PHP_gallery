# WinApp desktop runtime

## Development and support policy

WinApp ships Qt / PySide6 as its only desktop runtime. New desktop work, startup
recovery, settings, gallery views, and update flows use the Qt application.
There is no Tkinter runtime, selector, command-line override, or UI fallback.
This is a binding Qt-only policy for all development and maintenance, not a
Qt-first preference. No new or existing feature may depend on retired Tk/Tcl
widgets, ttk, compatibility adapters or a second desktop backend.

### Remove discovered Tk remnants in the same change

Every implementation, fix, refactor and review must inspect affected code and
callers. Whenever a retired Tk remnant is discovered, remove it in the same
change, even if the original task concerns another feature. This applies to
runtime imports, dead branches and modules, configuration selectors, build and
installer inputs, active tests, benchmarks, CI registrations, translations and
current instructions. Do not keep an executable obsolete path as a fallback.

If a retired path still owns necessary behavior, move that behavior and its
regression assertions to the existing Qt or toolkit-independent owner before
removal. Preserve authorization, persistence, recovery, cancellation and data
integrity. Verify affected callers, actual hosted Qt coverage and the shipped
payload where applicable. A missing test report or skipped Qt case is not a
native pass. Do not weaken tests or delete useful coverage to satisfy cleanup.

Keep historical records, exact retired-test inventories, negative checks and
predecessor upgrade fixtures that document or reject the old runtime. Preserve
old user data and safe migration/cleanup mechanisms without executing Tk.
Correct obsolete comments and docstrings rather than deleting them wholesale.
If removal is genuinely blocked by a safety or compatibility dependency, record
the exact blocker and leave the work incomplete; do not add another fallback.
This policy supersedes every earlier Qt-first, dual-backend or Tk maintenance
instruction in current or historical documentation.

### Automatic enforcement

Hosted BASIC runs the central whole-tree source policy before its retained
syntax/declaration profile. The shared source-contracts FULL and release
profiles also require it. Run the exact suite directly for exceptional local
diagnosis:

```sh
php scripts/audit.php --suite=python-import-policy
```

The AST policy rejects real Tk imports, statically resolvable literal dynamic
imports, retired desktop module imports, Tk matplotlib backends and literal
PyInstaller collection/hidden-import inputs. It also checks restored retired
module filenames and WinApp requirement/constraint declarations. It scans
unchanged files too; failures and unavailable analysis block qualification.
The report gives file, line and rule, not inspected source contents. Historical
text, negative assertions, package exclusion lists and predecessor data are not
violations. No general static checker proves arbitrary runtime-computed names
or all transitive package behavior: the frozen Windows qualification inspects
the installed payload, and the PyInstaller spec explicitly excludes Tk modules.
Do not add debt allowances for real violations or bypass the gate.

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
