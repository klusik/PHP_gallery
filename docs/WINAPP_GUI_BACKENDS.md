# WinApp desktop runtime

<a id="historical-notes"></a>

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
runtime. [Upgrade compatibility](#profile-and-upgrade-compatibility) preserves existing data
locations and confines installer cleanup to the prior runtime's owned directories.

## Composition

`winapp/gallery_watch_upload.pyw` is the compatibility entrypoint. It handles
headless flags before desktop composition. `uploader/launcher.py` owns launch,
instance activation, and shutdown. On Windows, `windows_startup.py` owns the
single-instance lease and activation event. `uploader/qt_startup.py` supervises
the Qt child and bounds startup readiness and teardown. An observed nonzero
child exit invalidates its startup acknowledgement. A clean exit can follow
an acknowledgement when the launcher activates an existing instance. Startup
supervision ends after the acknowledgement is accepted. A normal desktop
session uses one `QApplication`.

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
- For close and restart fixtures, observe the affected controllers' shutdown
  and deliver native widget deletion within the owning case. Verify that the
  wrapper is invalid after deferred deletion. Require the child to exit
  successfully after its assertions and fixture cleanup.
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

## Native integration acceptance

Use the current registered Qt/shared-domain cases. Record exact candidate,
platform and display mode; skips and missing reports never give native PASS.
Exercise fresh install and upgrade separately when affected. Check the
user-visible entry points, keyboard focus/shortcut conflicts, cancellation,
and preserved selections/preferences/queues at normal and minimum sizes.

On installed Windows inspect root-owned dialogs, notice and file picker
(including asynchronous listing, filtering, cancellation and ownership
revalidation). Verify F1/Ctrl+O/Ctrl+,/Ctrl+Shift+D, focus restoration, and that
modal UI does not suspend unrelated admitted workers. In Support diagnostics
exercise Refresh, Copy, Save, absent/unreadable and oversized logs. Review
redaction before sharing. Source assertions cover the 64 KiB tail and
credential/location redaction, not complete anonymization. UI and package
observations are distinct. [Original support and desktop cases](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#flight-recording-and-report-delivery).

[Linked Photos acceptance](APP_LINKING_PHASE_0.md#native-linking-and-photos-acceptance),
[command help](WINAPP_COMMAND_HELP.md#verification) and
[overlay](WINAPP_OVERLAY.md#support-diagnostics) own their narrower workflows.

For installed Photos progress acceptance, exercise completed, canceled, partial
and failed preload outcomes on the actual Qt surface. Where the progress surface
supports dismissal, reopen the gallery, resize and allow worker polling without
resurrecting dismissed progress. Check durable accounting and an explicit new
preload independently. Record missing native coverage as open. Retired Tk
fixture outcomes cannot establish Qt equivalence.

For physical macOS Photos/HDR acceptance, use a compatible HDR source and
EDR display. Check extended image headroom in the same-window AppKit surface
before and after fullscreen, zoom, pan and HUD reveal. Repeat with an SDR
source or display. Verify wheel/trackpad zoom, 0 reset, movement reveal and
timed hiding. Start a configured grid presentation and check fullscreen,
automatic advance/music and manual pause/track change. Compare contextual
panels at minimum and desktop widths using click-away, Escape and Control-click.
Keep native output and display observations separate from source/SDR fixtures.
[Physical native acceptance origin](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#physical-display-and-feature-media-acceptance).
