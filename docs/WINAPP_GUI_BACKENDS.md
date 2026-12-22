# WinApp desktop runtime

## Development and support policy

Apply [WinApp AGENTS.md](../winapp/AGENTS.md#qt-only-desktop-runtime-binding)
to the Qt-only runtime and its shared owners. Earlier Qt-first, dual-backend
and Tk maintenance instructions are superseded.

### Remove discovered Tk remnants in the same change

Inspect imports, branches, modules, dependencies, packaging, selectors, active
tests and fixtures, benchmarks, CI registrations, translations and current
instructions. Preserve authorization, persistence, recovery, cancellation and
data integrity when transferring behavior. Keep immutable Tk records,
retired-test inventories, original run/report identities, and exact
predecessor/upgrade evidence including fixtures. Historical results cannot
qualify the current build. Preserve negative regression assertions forbidding
Tk and safe migration of old data without executing the retired backend.

### Automatic enforcement

Hosted BASIC runs the central whole-tree source policy before its retained
syntax/declaration profile. Authoring, shared FULL source-contracts and release
also require it. To inspect just the import policy, run its registered suite.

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

Record native Qt and portable coverage separately. Missing reports and skipped
Qt cases provide no native PASS.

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

## Fixture contracts

- When bypassing a worker constructor, initialize its full current lifecycle
  state and preserve existing consumer assertions.
- Give widget constructor spies distinct instances per call. Model the invoking
  toplevel's numeric geometry for dialog placement. Assert the parent's row and
  each child control's row separately after nesting.
- Scope simulated Windows attributes to the tested transport module namespace.
  Preserve the runner platform for pathlib, profile lookup and diagnostic redaction.
- Supply every required replay sample-builder field in every phase. Include
  explicit zero vertical speed for fixed-altitude airborne and ground rows.
  Review related builder calls and retain strict assertions.
- Forward ReportLab canvas options at the document owner. Verify actual PDF
  catalog metadata and stable output hashes after manifest loss. Keep binary
  assertion messages concise and exact.

## Historical notes

Older releases used both Tkinter and Qt during the gradual frontend migration.
References elsewhere in issue records, old release notes, and archived test
results describe those historical builds only. They do not describe the current
WinApp runtime or a supported launch path.
