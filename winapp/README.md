# PHP Gallery uploader for Windows

The Windows companion app is a desktop import client for one PHP Gallery target
gallery. PHP Gallery remains authoritative for authentication, validation,
duplicate decisions, storage, image records, thumbnail acceptance, metadata, and
AI job ownership.

The application keeps the existing `gallery_watch_upload.pyw` launcher,
`run_gallery_watcher.bat`, and `--once` compatibility. The Windows setup includes
the application runtime. Source launches use Python and the
[corresponding requirements](#dependency-installation).

Linked-gallery transport and session code live under `uploader/linking/`; its
`ui/` package owns the Tk linking dialog and picker. `app_linking.py` and
`app_linking_ui.py` remain compatibility import facades. Flight report
translations are grouped by locale and interface domain in
`uploader/translation_catalog/`; `flight_report_translations.py` retains the
lookup interface.

The stable `gallery_watch_upload.pyw` entry handles early launch flags before
desktop imports; `uploader/launcher.py` assembles CLI and backend startup.
Watcher state, queue, recovery, capture, workers and Tk event presentation are
grouped under `uploader/watcher/`. Manual Import and AI code live under
`uploader/imports/` and `uploader/ai/`.

## Durable capture and FIFO uploads

Connect once, start capture and press Finish once at the end. An independent
local producer records source generations in the original session throughout
HTTP, renewal, offline and rate-limit waits. Windows notifications plus a
one-second reconciliation scan cover missed events. Every accepted source has
a persistent ID and immutable sequence before stability or hashing is known.
Only the oldest unresolved item may start inventory, connect or upload. Missing,
partial, unreadable, retry-wait and unknown heads block all newer photographs.
Import, including locally extracted ZIP sources, uses the same consumer and a
shared native pipeline lease. Remote batch duplicate preflight is deferred to
the current head. Each upload request contains one original and optional
thumbnails.

The compact **Refresh queue** icon requests same-session reconciliation and
safe processing recovery. Repeated requests coalesce; an active transport keeps
its owner until it really ends. Refresh does not clear Retry-After, uncertainty,
history, startup exclusions, scope or Finish cutoff. Status and diagnostics show
the head, count, reason, next retry and progress, retaining the last failure
separately from the short Activity tail.

After an interrupted capture and restart, **Refresh queue** opens recovery for
the saved capture even without a live Watcher. The panel shows the number of
retained sessions, the next session's unresolved count and its first pending
file. **Review pending uploads…** also opens this panel while recovery is
pending. **Continue** first tries the original verified account and gallery.
In Qt, **Start Watcher** from Watcher or the Photos gallery menu takes priority
over automatic recovery. The previous Watcher stops and releases its upload
owner before the selected gallery starts, even when both use the same folder.
From Photos, Watcher checks the folder before requesting temporary upload access.
If the folder is missing, choose one in the picker. Once it is saved, the latest
requested gallery starts automatically. `watcher.log` records each start phase,
including folder selection, gallery verification, key handling, and worker startup.
The initial scan excludes files already present. Earlier queues keep their
original destinations.
Qt keeps the prior blocker reason in a separate wrapped panel above the
scrollable recovery details, including in a narrow window.
If WinApp needs a new grant, reconnect that account with upload permission and
continue the retained work there.

**Close retained capture…** is available for an inactive, verifiable session
even when its gallery is unreachable. Confirming the action closes that session
locally and preserves its screenshots, local reports, upload outcomes and queue
history. The next capture starts from a fresh boundary. Unverifiable local
evidence stays pending and the panel directs you to **Help → Support diagnostics…**.

Use **Watcher factory reset…** in the Watcher tab to stop capture and clear
Watcher queues, restart intent, the watched folder and the saved Watcher
destination. Qt also retires the profile's old folder protection and capacity
records. The confirmation explains that an upload already sent can still
reach the server. Reset restores the default Watcher preferences and preserves
screenshots, flight recordings, local reports, logs and Activity history.
Photos, manual Import and AI retain their shared connections and settings.
Choose **Connect Watcher…** and a folder to start again. **Use for Watcher** in
Photos can also explicitly select a gallery. A reset interrupted after its local
checkpoint continues on next launch. A filesystem failure leaves a visible
retry and a reason in **Support diagnostics…** and `watcher.log`. The completed
log entry includes the resulting settings and how many journals were removed.

`[watcher-recovery]` records the outcome of saved-plan inspection, exact
target verification, queue admission and local closure. Entries include fixed
phase and reason codes, safe error locations, retained counts and available
HTTP status. Support diagnostics keeps the latest result and the last failure
separately. `[watcher-process]` uses the process ID to pair a GUI launch with
its intentional teardown. A process stopped outside WinApp may leave only its
last recorded step.

Finish persists its first cutoff and continues eligible local reconciliation.
The cutoff write runs in the captured finalization worker so the window remains
responsive while the journal is busy. Progress distinguishes the requested
cutoff from its durable read-back; a failed write retains the queue for review.
It completes only after all accepted items and a fresh final scan are durable.
If Qt Force Finish publication fails, wait for the finalizer, recorder and
Watcher owners to quiesce, then use **Close retained capture…** for that saved
session. This provides a separate local-close recovery; retrying the same
Force Finish attempt in-process is not supported.
After restart, verified same-target screenshot Finish intent continues
automatically; legacy Revoke still needs the existing renewed confirmation.
Changed historical sources lacking original byte evidence and old multi-path
set queues with unprovable order block for review. A truly new session still
excludes historical files. Capture clocks and late-arrival limits, source
generation/deduplication, persistence and the full retry protocol are specified
in [the queue contract](../docs/UPLOADER_QUEUE.md).

The server now separates inventory and original-upload budgets in 60-second
windows, scoped by verified grant/account/gallery, account, IP and global load.
The old shared 60 requests/300 seconds no longer charges two requests against
one small image budget. Server hints and bounded automatic backoff preserve the
head indefinitely. Unknown post-dispatch results require review; hash inventory
is not an operation receipt. Speculative Photos preload/prefetch yields during
upload waits while explicit browsing remains available. These source changes
require corresponding server deployment and an updated installed client;
feature BASIC does not establish either installation.

An unknown upload result shows **Needs attention** with its queue position,
target and retained progress. Open **Resume…** in Watcher or **Force Continue…**
in Finish to review the exact pending local generation beside the authorized
remote preview. A latest-gallery observation is identified separately from an
upload receipt; unavailable sources or media remain visible failures.
In Qt, Finish progress shows when the current head requires review. It names an
unknown upload result explicitly and shows the reason for known blockers such
as a missing source or authorization. **Force Continue…** is available after
the current request ends. You can review the retained photo and use the
permitted decisions while the optional remote comparison loads.
**Confirm already uploaded (receipt)** requires an exact durable acknowledgement.
**Skip photo** explicitly keeps the original and unknown history while allowing
the next accepted item to continue. It is counted separately from successful
uploads. **Photo is OK — upload** means you checked the displayed source and
confirm that it is not a duplicate. It lets only that same queue head enter the
ordinary upload order. The server still applies its usual duplicate checks.
The prior unknown attempt stays in the history, and the one-use approval is
consumed before dispatch; another unclear result needs a new decision. The
existing request must finish before the approved head proceeds. **Cancel / Keep
pending** leaves this review undecided. **Continue** opens a waiting queue with
the same verified target after restart.
In addition to coordinator-approved Skip for an exact retained uncertain,
blocked, or authorization-required head, Review offers Skip for a stabilizing
head or local pre-dispatch source, stability, or preparation retry. It first
revalidates the current session, head, source generation and target; a physical
request, saved recovery intent, or earlier unresolved marker blocks Skip. A
rate-limited head keeps its saved deadline and continues with the same head;
Skip cannot bypass that wait.
Local preview validation enables photo approval without waiting for an optional
comparison preview from the server.
After submitting a decision, **Hide (saving decision…)** hides its progress
while the authorized durable write finishes; it does not undo that decision.
In a short window, scroll the evidence while the decision and close controls
remain visible at the bottom.
After a worker restart, **Continue** also releases safe pending
work in that same session; an unresolved dispatched head still needs review.
When Tk or Qt has already resumed the exact saved Finish, use **Review pending
uploads…** for that head. A durable decision lets the same Finish continue
within its existing drain deadline.

Close the progress overlay to see the workspace while it runs. **Interrupt** stops capture and new
transfers, retaining the cutoff, accepted files and recovery evidence. A request
still running keeps its ownership until it really ends; the app reports that
wait instead of claiming the transfer was cancelled or successfully finished.
Review and resumption are explicit after a retained stop. Manually uploading a
matching file does not resolve its old Watcher journal.
The worker keeps ownership until the retained cutoff has been saved and read
back. A failed save leaves processing paused under the same owner.
Explicit recovery after that failure restarts reconciliation and the required
final scan while preserving the session cutoff.
The Tk status stays compact; hover it or open Review for the full localized
health details. Tk and Qt report the blocking subsystem and current owner,
blocker age separately from time without forward progress, physical transport
as active, verified idle, unknown or not applicable, and receipt as confirmed,
absent, unknown or not applicable. Details include a known retry deadline and safe actions for
each affected scope. They use worker-cached facts and do not read the journal or
wait on the blocked operation. A caller timeout never means the physical request
finished or its upload succeeded; the owner remains retained until completion
is observed.

A previously force-finished session remains closed and retains originals,
pending items, reports and unknown-upload evidence. Refresh and restart preserve
that terminal state.
Start Watcher creates a new capture boundary. A request already sent may still
return; it keeps its physical ownership until it ends, and its result remains
subject to exact receipt validation. Force finish does not revoke access or
delete a retained source. Once the decision is saved, progress and normal Exit
are available without waiting indefinitely for that request. Exiting terminates
remaining process work; it does not establish the server-side outcome.

If queue capacity refuses a source, the original stays outside the accepted
FIFO and the scan does not claim a complete final result. A persistent compact
profile record preserves the old capture boundary across queue retirement and
target changes. Legacy Tk uses it to check overlapping starts. Finish or review
the exact old session and preserve all accepted or uncertain originals. To
continue with files verified never
admitted, start Watcher on a separate empty folder, wait until its initial
baseline is ready, and only then move those files into the watched folder; a
pre-populated folder is excluded at startup. Authorized normal Import can also
select only positively never-admitted files after the old writer's protection
permits it. Qt can begin a fresh capture in the same folder after taking a new
baseline. If the persistent profile record cannot be confirmed, a session-local
fallback keeps the original
session open and ordinary close remains blocked until matching registry
readback. If both overflow writes fail, the pre-armed active-root witness
remains the overlap guard; keep the old session open for support review while
accepted FIFO work remains eligible.
Start preparation checks the folder in a background owner. Cancel requests
that owner to stop while an in-progress filesystem operation winds down. A late
or cancelled result cannot admit the Watcher.
The folder-status display and **Open watched folder** action also keep directory
checks off the UI thread; changing the selected folder makes an older open result
stale. In Qt, **Cancel Watcher preparation** is available during read-only
checks; once durable session publication begins, its owner stays supervised and
the Qt cancellation window is closed. Tk can still cancel after its durable
preparation receipt and before starting the physical worker. Manual and
recoverable Import pass reviewed source paths to their worker, which revalidates
each original before processing it.

If a saved recovery decision was interrupted, Review keeps new Confirm, Approve
and Skip actions unavailable. **Retry saved decision** appears only after the
exact stored intent is verified and the transport is idle; it retries that
intent without creating a new approval. When another live local owner blocks a
command, the status names the owner and the next action. Independent reads do
not reserve a Watcher writer slot.

Finish waits for its own captured queues, required final scan and actual
transport work. A different live Watcher with no work in that Finish is not a
drain blocker. Queue refresh reconciles its original session; it does not create
an empty Finish operation or revive a force-finished session.

The magnifier is **Inspect folder (read-only)**. Its separate result counts
filesystem files, without changing the accepted queue, startup exclusions or
live Watcher status. It is available during capture and Finish; it does not
refresh or reconcile the queue.

## Interface and local feature settings

Qt/PySide6 is the primary frontend for new features and reliability work.
Legacy Tk remains supported for critical fixes and compatibility. Both use the
same shared upload, recovery and authorization contracts.
[Backend support policy](../docs/WINAPP_GUI_BACKENDS.md#development-and-support-policy).

**Settings > Interface > GUI backend** selects the desktop frontend for the
next launch. WinApp starts **Qt / PySide6** when the profile has no readable,
valid saved choice. The standard Windows setup includes Qt and **Legacy Tk**.
The startup supervisor falls back to Legacy Tk if Qt cannot start. The setting
is independent of the upload configuration and the Tk Canvas choice.
Both frontends show the active
backend, offer restart or a later retry, and can cancel a pending selection.
Qt saves next-launch backend and language choices in the background. Temporary
file locks are retried automatically. The saved choice changes after
verification, and the running backend or language changes when WinApp restarts.
In Legacy Tk, Photos displays a warning above the gallery. **Switch to Qt and
restart** saves Qt as the selected interface and uses the same coordinated
restart as Settings.
The icon rail, compact connection header and latest Activity strip use the
same shell structure in both frontends. Flight is part of Watcher in both.

The Qt Photos inspector opens with a short slide and a small overshoot. It
reserves its final width while the card moves, honors reduced motion where
available, and opens immediately while loading one authorized thumbnail.
The larger preview keeps its aspect ratio. The details below it group selectable
fields into compact sections with one value column. Select the arrow on a long
title or filename to see and copy the full wrapped value.

The current Qt source checkpoint supports viewing local and linked Photos,
including the saved gallery tree and selection, Lightbox with manual fullscreen
slideshow and the approved gallery's interval, gallery music on Windows
and macOS,
recent Activity, Import history and local PDF
creation for saved flights. On Windows and macOS, with a verified profile and
a verified API-key or linked connection,
it can preflight files, folders and ZIPs, run manual imports with live progress,
and pause, resume, cancel or retry an import through the shared worker. Startup
can open a verified unfinished Import for review. After an explicit Pause is
saved, restarting either Tk or Qt keeps the same Import paused. Choose
**Resume** to continue its saved queue. When Qt recovers a previously running
Import after interruption, it uses the original saved gallery and queue and
continues with files it can prove were never sent. A verified receipt can
advance a file that already completed. A confirmed Cancel stays canceled.
If the saved state or the result of a request is uncertain, the files are
retained for Review.
The same connection can start Watcher. A saved API key can also run the
configured AI worker. Link for uploads and select a gallery explicitly in
Photos before using delegated upload access. **Reconnect saved link** uses
the existing Windows Credential Manager or macOS Keychain and verifies the
same installation, account, upload scope and gallery. A saved-link check can
make one safe repeat after a temporary connection failure. It repeats a token
request only after confirming that the request never started and that the
original credential is available. **Reapprove saved link**
opens browser consent for that exact saved scope. When an unfinished refresh
blocks startup restoration of the saved upload link, Qt offers **Reapprove
saved link** directly in Photos. The direct Qt action checks the original
saved account, gallery and permissions in the background. The current Photos
page and selection stay available during the check. Closing the app
withdraws a pending check and waits for an already admitted credential write.
**Forget saved link** removes
the matching local credential. The Photos gallery action can start Watcher with
temporary authority for that exact gallery. Photos provides authorized photo
and gallery details, cache preload and retention. With Admin permission, it
can create and edit galleries, change photo visibility, and confirm deletion
of one photo or a selected batch. Settings
edits the shared Watcher, connection, Import and AI fields and can read or
change the common thumbnail cache limit. In Tk and Qt, a thumbnail batch size
change saves in the background. The previous size stays in use until the new
value is verified. If saving stops, the selected size remains available in
Settings. The Lightbox can prepare the selected photo while the grid's
thumbnail worker is still finishing. Watcher
uses the saved screenshot settings, plus SimConnect recording and UTC sync
where the Windows simulator transport is available,
shared Finish and report delivery, and explicit review of a matching retained
FIFO. The operator can close a retained capture locally while keeping source
files and history. Restart WinApp checkpoints eligible active captures and
resumes the original queue and recorder after revalidating the connection.
The Qt Watcher progress card has a distinct border and shadow. Its available
actions stay grouped in the footer as the operation advances.
A Photos-started capture confirms closure of its original temporary access
before a restart or installer handoff and receives fresh scoped access on resume.
The Watcher factory reset restores its separate preferences and discards its
owned queue journals while keeping screenshots, reports and other settings.
Flight lets the operator change recording and report
languages, load SimBrief, attach an archived OFP to a saved flight and upload
selected saved PDFs through the active Watcher's confirmed destination.
The same destination can receive a newly created PDF revision in one action.
On macOS, Lightbox can render supported HDR sources through Core Image and
the native EDR layer. It keeps a bounded Qt SDR rendition available if the
source, OS or current display cannot present HDR.
Retained work stays on disk while the chosen interface opens. Qt resumes a
Watcher checkpoint only when its saved evidence and any update ticket match.
Qt keeps Photos and local history available when historical work cannot be
verified. Explicit Watcher Start and factory reset have their own workspace and
connection checks. A saved Import preview with no upload binding, dispatch
evidence, or queue leaves both controls available. If retained Import work cannot be verified,
the Watcher and Import pages identify the local block.
Legacy Tk remains available as an explicit recovery choice.
An idle Windows update restarts the selected interface.
Flights explicitly closed by older versions remain available as local history.
The selected backend opens with the verified archived queues and their original
photographs still available in the saved flights.
If Qt fails before a first scene frame, the same WinApp executable
reopens with Tkinter and shows the startup outcome. Launch with
`--gui-backend tkinter` for a one-time stable override. The standard
`PHPGalleryUploader-<version>-Setup.exe` installs one executable and the
app-local Python, Tcl/Tk, Qt and SimConnect runtime. Choose the backend
in Settings and restart. Qt notices are under `licenses` and its libraries
can be replaced with ABI-compatible versions under `_internal`.

Both backends use the same update asset, descriptor and profile. The
standard update installs the common runtime into the registered 1.7.1
location and keeps the profile and shortcuts. Onedir updates stage an
isolated copy of the existing application and its runtime in the user's
update session. The helper starts setup only after the installed process
exits and passes the same checkpoint ticket through the normal Watcher
continuation. To repair a damaged Qt runtime, open Tkinter and run the
same standard update or Setup after the application has closed.
See [GUI backend ownership and qualification](../docs/WINAPP_GUI_BACKENDS.md).

Choose **Settings → Language** to set WinApp to English, Czech, German or
Swedish. WinApp saves the choice immediately and offers to restart. Select
**Later** to apply it the next time WinApp opens. **Restart WinApp** stays
available in Settings while a change is pending, including when active work
delays a restart. Selecting the language currently in use clears that action.
Accepted imports, report work and other incompatible operations must settle
before the restart. A running Watcher that is ready to resume uses the
existing queue checkpoint.
When a Settings save or connection test is the only blocker, WinApp keeps
one requested Exit or Restart and completes it automatically. A failed
save keeps the app and editable draft open.
The app stores it in `ui-language.json` in the local profile. On an existing
profile with no app selection, WinApp uses the previous flight-interface
language if available. Website language and the selected flight PDF editions
have independent settings.

WinApp interface messages use Python gettext with UTF-8 PO catalogs under
`uploader/resources/locale/`. English messages are the source. Add or update
the corresponding entries for Czech, German and Swedish whenever interface
copy changes, keeping named formatting fields intact. Mark text that must stay
stable at its source with `gettext_noop()` and translate it when it becomes a
caption. The catalog regression in GitHub Actions verifies source coverage and
format fields. The production source package lists the three catalogs as
companion locale files, and the WinApp installer bundles them with the runtime.
Flight PDF catalogs retain their per-document language.

Activity renders messages in the selected language from stable events. Local
logs, support reports and persisted operation states retain their source text
and identifiers. Locale changes apply to captions and descriptions in WinApp.

Finish progress, flight settings, saved reports and uncertain-upload review
are overlays inside the main window. They fit its current size without a
separate popup or resize handle. Progress keeps details and its action footer
visible; longer task/evidence lists scroll within their own viewport.
Successful progress announces **Closes in 3 s** and hides automatically.
**Keep open** cancels that countdown. Errors, cancelled work and recovery
decisions remain visible until dismissed; hiding never cancels a worker.

The compact dark interface uses slate glass panels, cyan actions, an icon
navigation rail and borderless contextual icons. Hover over an icon to
discover its action; the selected screen remains highlighted. Tooltips appear
only while the pointer is over their trigger, including after window or screen
changes; keyboard focus alone does not open them. Boolean
preferences use sliding switches, including
keyboard focus, Space activation and disabled states. Glass is composited into
opaque RGB artwork for reliable Windows Tk rendering; it does not change window
opacity. Source mode without Pillow retains usable native controls for repair.
Import, Activity, AI and Settings share the same card spacing, continuous
toolbar surfaces and flat table headings as the Watcher view.

Windows prefers the installed Segoe UI Variable Text or Segoe UI Variable
family, followed by Segoe UI or the native Tk font. Shared fonts cover labels,
tables, inputs, menus and secondary windows; fixed-width diagnostics keep their
monospaced font. Native text respects Windows font smoothing/ClearType.
Known control, cache, pin and recording icons use supersampled artwork rather
than small emoji or font-substitution glyphs. Pillow-free source mode keeps
readable native glyphs. No font download or system preference change is needed.
Before creating Tk windows, an unaware Windows process requests system
DPI awareness; an existing manifest/host context is preserved. This avoids
startup bitmap scaling, but does not add per-monitor layout reflow. Restart on
the destination display when moving between displays with different scaling.

The app header places PHP Gallery, the version, linked site and live controls
beside each other on wide windows. As space narrows, the decorative tagline
hides first while the version stays visible. The link group uses another row
only when needed. The full linked address is available on hover. Empty connection
feedback occupies no row, leaving more height for the gallery. The Watcher screen
shows the upload gallery, chosen folder and primary Start/Stop control.
The link address and shared header stay in place when switching between
Photos and Watcher. Returning to the same gallery viewport reuses its
already applied Canvas geometry.
**Choose folder…** is on the Watcher screen; its settings sheet also offers
the picker and open-folder action. Settings gears sit immediately beside their
gallery, folder or flight control. Record flight is the only flight preference
on the main screen. Its
gear opens an in-window settings overlay containing automatic report creation, report
languages, interface language, progress and the report folder. Closing the sheet
never starts a flight or finalization operation. Interface language uses four
visible language segments. Tooltips, menus and secondary windows share the dark
palette; page scrollbars appear only when content exceeds the viewport.

WinApp centers prompts, update progress and larger tool dialogs inside the
current window. Overlays share the theme's soft shadow. On Windows with
child-window compositing, modal cards also dim the surrounding client while
their text and controls stay opaque. Tab and
Shift+Tab stay with the active dialog. Escape runs its Close action and
closing restores the invoking control when it is still available.

Existing saved paths, Gallery URL, connection and local options are restored on
restart from `%APPDATA%\PHPGalleryUploader\config.json`. Flight switches and
languages use the existing `flights/preferences.json` in the same app profile.
Qt loads them in the background when startup has no verified copy. Flight
preference edits become available once the saved choices have been checked.
Saving feature preferences never resets unrelated settings.

The main window remembers its normal size and position, maximized state and
Photos tree and right information-pane widths automatically in the background.
Ordinary close gives the current placement a short opportunity to save. The independent
`photos.info_width` in `ui-layout.json` stores a preferred width rather than
a sash coordinate; older files use 250 pixels. Temporary narrow/unmapped
layouts preserve that preference. Minimizing, fullscreen and hiding to the tray
do not overwrite the last normal rectangle. On a changed display layout, the
restored rectangle and divider are clamped to usable current bounds. These
view-only preferences are separate from upload configuration and credentials.

Switching albums cancels the old viewer without releasing a transport that is
still finishing DNS or socket work. The next request waits within its original
deadline for that single transport slot instead of showing an immediate busy
failure. It keeps its place in line while it waits. Canceling the new viewer
withdraws its request. The slot stays with the earlier transport through
physical completion.

A foreground full-photo request can bypass an optional disk cache operation
that already owns the local cache lock. The existing authorized read returns
the photo, with normal transport, descriptor and content checks. Explicit
preload still requires its own cache receipts, and a held linked transport
can still delay another linked request.

The optional Photos catalogue retains the last complete local navigation cache.
Its pending save is best effort during app exit. A held optional save does not
retain the desktop process.

The Record flight row includes a single compact, background-matched instrument
line: IAS in knots, altitude in feet and signed V/S in feet per minute. It reads
the recorder's existing acquisition cache; it creates no second SimConnect
connection and performs no disk or network work on a display tick. Stopped,
paused, disconnected or more-than-three-second-old values become dashes.
The adjacent **PDF** shortcut opens saved flights and reports.

### Photos loading progress

Gallery reads show a compact progress strip at the lower right of Photos.
The strip has the shared shadow and keeps its position when the first
thumbnail appears. Newest-first
metadata reads report each confirmed page and the cumulative validated photo
count; when the server does not provide a total, progress remains indeterminate
instead of inventing a percentage. Thumbnail progress becomes determinate only
for the visible thumbnails whose results have been confirmed. After an unusually
long wait, elapsed time and the latest real progress detail remain visible.
Existing retry waits show their actual server wait/countdown; when no automatic
retry applies, the existing **Retry** action remains available. Cached
thumbnails keep precedence. The indicator disappears as soon as the first
usable viewport is resolved, while remaining reads continue in the background.
Canvas and native gallery rendering use this progress behavior. Cancellation
and session-generation checks prevent stale work from publishing into a newer
view. Tk updates remain on its GUI thread. See [WinApp patch notes](PATCH_NOTES.md).

Qt retries a temporary connection failure while reading the current album.
Its inline status shows the next retry or the wait for the preceding read.
The view keeps the current selection and preserves the open Lightbox when its
photo is still present with the same verified access and content details.

## Windows startup and a single running instance (0.7.0)

**Settings > App & integrations > Start with Windows (minimized to tray)** is
enabled by default. The switch starts a background save immediately, preserving
unrelated saved settings and unsaved connection fields. If Windows refuses
registration after the save, the saved choice stays visible and saving Settings
again can retry registration. Turning the switch off removes this user's startup
entry when Windows accepts the change. Upgrades preserve the choice. The installed
executable registers
itself in `HKCU\Software\Microsoft\Windows\CurrentVersion\Run` as
`PHPGalleryUploader`, using a quoted executable path and `--startup`. This runs
after the user signs in to Windows. The installer applies the saved choice as
its original user even when **Launch application** is cleared. Self-update
leaves registration to the original-user app restart. If Setup was explicitly
started elevated or under another account, registration belongs to that account;
the next ordinary app launch also reconciles the signed-in user's preference.

Logon starts with the window withdrawn before painting and exposes the tray
icon. A missing, failed or stalled tray restores the window within five seconds
so the app remains accessible. Import-recovery prompts wait until the user opens
the window. An idle Watcher and new manual imports require explicit Start.
An explicitly paused Import stays paused until **Resume**.
One Resume continues the same Import after a temporary read refusal in its
saved job or queue, keeping the original destination and order.
An active Watcher can continue after a normal **Quit** and restart: Exit waits
for accepted writers, verifies its original queue/session and closes the old
temporary Watcher key before saving a separate credential-free restart intent.
Tk prepares and verifies this checkpoint on its background worker. Capture
admission stays closed while a quit or restart is being prepared.
Within the existing 24-hour checkpoint lifetime, startup restores the exact
saved gallery/account, rechecks permissions and obtains fresh contextual access
before admitting the original queue and recorder. A stopped Watcher stays
stopped; **Stop**, **Finish** and unlink cancel automatic continuation.
This requires an available securely saved gallery grant, or the unchanged
saved API-key mode. Expired/revoked or unsaved transient links need normal
reconnection; uncertain uploads and forced termination retain manual recovery.
Startup waits for mode readiness before inspecting the checkpoint. Temporary
checkpoint-read or gallery-verification failures retain the original restart
intent for bounded retry; malformed state, changed target/scope and revoked
access still block capture. Stop or unlink also cancels pending retries and
late startup results. Continuation diagnostics name the failed phase and a
fixed safe reason without exposing keys, checkpoint contents or local paths.
On Windows, recovery also accepts either slash direction in the recorded folder
while retaining the existing exact boundary and queue verification.
While Watcher capture is active, a red dot pulses on the tray icon in step
with the in-app indicator. All Watcher markers use the same 267 ms phase
interval, or about 534 ms for a complete bright/dim cycle; the update badge
remains visible independently.
Source/Python runs never add an OS startup entry; their startup switch is
disabled.

All Windows desktop launches sharing the app profile use one native mutex,
including copies from different executable/source locations and Windows
sessions. A second manual launch signals the existing process to restore/focus
its window, then exits before opening logs, configuration or state. Another
logon launch keeps the existing process hidden. Restoring never restarts
workers.
An existing process in another Windows session must be opened in that session.
Native coordination failure refuses a second writer. Normal exit or a crash
releases ownership without a stale lock file. `--once` refuses overlapping work
with exit code 1. Before scanning, it also verifies saved mode evidence through
Windows Credential Manager and holds a local legacy-work lease for the scan.
An unavailable vault, first setup, linked mode or ambiguous evidence returns
nonzero without scanning. A verified legacy or unmigrated legacy configuration,
including a UNC config path, retains its API-key scan. This guard does not cover
GUI workers or fence other processes. Once-mode inventory and upload requests
recheck evidence for each endpoint attempt and redirect; an already-running
request can finish. Real Windows
behavior remains unqualified. Version/runtime probes and the independent updater helper keep
their existing early dispatch. Uninstall removes the Run value for its user;
other users' profiles remain independently managed.

Requests carrying the saved API key refuse redirects to another host, an
unapproved port, or from HTTPS to HTTP. Same-host redirects on the same effective
port and the standard HTTP-to-HTTPS upgrade remain supported. If an installation
uses a different redirect, configure its final gallery URL directly.

## Flight recording and reports

The uploader supports a shared, read-only flight-recording/reporting workflow
for
MSFS 2020 and MSFS 2024. Recording is enabled by default and has an independent
opt-out; it does not change screenshot watching or Sync UTC time. Starting the
watcher automatically arms flight recording according to that switch, with no
separate flight-start action. Switching recording off during a session pauses
acquisition; switching it back on resumes the same durable session with an
explicit track discontinuity. Starting with recording off keeps a dormant
recorder ready without opening SimConnect. Accepted photographs keep uploading.
If a fresh flight recorder cannot start, its warning is shown and photo capture
continues; without telemetry, no flight PDF is generated.
Previously captured data remains available for the selected report policy.

In Qt, a Watcher started from Photos recognizes a flight when it detects MSFS
at startup or saves valid SimConnect telemetry during that same run. Finish
uses the saved telemetry even after the simulator disconnects. When automatic
reports are enabled, it creates PDFs in the selected languages for the
original gallery.

The simulator provider records aircraft telemetry, while per-photo camera
coordinates remain
owned by the existing location feature. Unavailable signals are labelled and
degrade the affected metric/chart without disabling basic recording or reports.
Live simulator/aircraft/build qualification remains a separate acceptance step.

The recorder requests the SDK clock as `ABSOLUTE TIME` in `seconds`;
the `E:` prefix is only RPN expression syntax. Load factor uses the SDK unit
`GForce`. A rejected core definition prevents usable flight samples even when
the separate photo-camera connection succeeds. **Copy redacted diagnostics**
includes the app version and independent recorder state: saved sample count,
running/paused state, simulator identity and last session warning. SDK failures
identify a decoded SDK name and meaning, send ID, parameter index and original
operation with named arguments, including the rejected variable and units.
Native failures retain hexadecimal HRESULTs and Windows error names. Unknown
codes stay explicitly unknown. The message states whether core capture failed
or only one optional signal is missing; timeouts include current simulator,
loaded-flight and pause state. Changed failure reasons are also retained in
`session.json`, without repeating an identical consecutive warning. Connection,
first valid frame and first flushed sample have distinct activity messages;
no failed interval is recreated. The code meanings follow the
[SDK exception reference](https://docs.flightsimulator.com/html/Programming_Tools/SimConnect/API_Reference/Structures_And_Enumerations/SIMCONNECT_EXCEPTION.htm).

Read-only acquisition targets 20 Hz, but the observed rate can be lower. Cruise
samples persist at 1 Hz; below 300 m AGL, approach capture uses high-resolution
sampling with a five-second prebuffer (up to 100 samples). Descending below
100 ft AGL explicitly latches final-approach detail. Every acquired frame is
retained through touchdown and rollout until ten seconds continuously on the
ground at 15 kt or less; climbing above 500 m AGL exits for a go-around. Taxi
speed is an exit proxy, not a claim that a runway boundary is known. Unknown
speed keeps dense capture active. After restart, an uninterrupted saved rollout
continues dense capture and starts a fresh taxi confirmation window. The
recording marks the restart gap and preserves the earlier samples. The native
queue drain stops on an empty
read instead of spending a fixed 64 dispatch calls per frame. This removes
queue-poll overhead, but does not guarantee 20 Hz on a busy simulator.
Diagnostics
and session metadata expose capture mode, retained detail count and largest
gap. Raw storage is capped
at 256 MiB per session and 2 GiB in aggregate. Reaching a cap stops flight
recording with a warning while photo capture and report delivery remain usable.
Raw flight data and reports stay in the app-owned
`%APPDATA%\\PHPGalleryUploader\\flights` workspace; the Gallery API key is
not copied there. PDFs are never deleted automatically. Clean the app-owned
workspace manually only after keeping any reports you want to retain.

Derived rates use a fit over the latest second of simulator time, require at
least 0.3 seconds of valid data and reject sample gaps over 0.25 seconds.
Landing
position uses the aircraft reference point, not a gear-impact point; the report
does not guess an airport.

Automatic report creation is enabled by default. The persisted language choices
initially select English, Czech, German and Swedish (EN/CS/DE/SV). Each selected
language renders from one immutable analysis into a separate chart PDF using
bundled ReportLab and DejaVu assets. Reports are retained locally and can be
opened or retried. No raw telemetry is sent to the Gallery.

Standalone Stop and confirmed Revoke use one durable stop/finalize coordinator.
Stop ends the watcher, its owned UTC synchronizer and flight recorder, then
drains accepted photographs and completes required report delivery. It leaves
unrelated AI, manual-import and preflight workers running and keeps the key
configured. Confirmed Revoke runs that same Stop, also stops other authenticated
producers and finishes accepted work before requesting scoped server revocation.
The shared progress view shows phase and elapsed time; remaining time is shown
only when measurable. Non-photo workers retain the 300-second graceful-drain
deadline; an active durable photo queue can wait through longer offline/rate
limits and resume automatically. Failures
retain pending tasks and local artifacts. After restart, pending work is
restored,
but Revoke requires renewed explicit confirmation. No simulator or valid flight
means no empty report.

Gallery delivery is an optional `flight_reports_v1` capability on the existing
gallery-scoped upload token. Inventory advertises the capability. The
`flight_report_status` JSON action takes `report_id`, `language` and
`sha256`; `flight_report` takes those values plus `session_id` and a
multipart `report` PDF. Authentication fixes the destination gallery. Server
validation, safe storage and protected PDF viewer access reuse the general
document services. Stable report identity/language/checksum plus a status check
before retry make delivery idempotent after ambiguous network outcomes. Each
report request has a 180-second HTTP timeout. Reports are distinct from OFP
documents, inherit existing gallery visibility and add no database schema.
Unsupported servers leave reports local and retryable.

An upload starts only after an unambiguous status confirms that its report is
absent. A receipt must match the report checksum and byte length. An incomplete
status or receipt is not success; if bytes may already have been sent, the
client checks status and retains the report when the outcome remains unknown.
The PDF is hashed with a bounded read before delivery and checked again before
recording its receipt. These reads do not atomically exclude an unrelated writer;
the saved-file confirmation dialog does not capture the file's bytes or hash.

### Manual completion and saved PDFs

During capture, **Finish flight…** sits below the upload gallery in Watcher
and Import. Without flight detection it uses **Finish game…**. **Begin
flight…** or **Begin game…** stays available whenever API-key mode is idle,
with or without a saved key or running game. It opens the existing connection
editor directly. A Photos browsing link does not hide this action. Explicit
linked upload mode instead offers its gallery reconnect action. Active capture,
pending work and finalization keep Finish, Review or Progress first; an active
manual import retains its own controls.
A background observer checks every three seconds, even before Watcher starts
and with recording or UTC sync disabled. SimConnect open/close takes priority
only while this account runs MSFS 2020 (`FlightSimulator.exe`) or MSFS 2024
(`FlightSimulator2024.exe`). Photo GPS, recorder connections and UTC sync also
wait or skip silently without either process; other games never trigger native
connection attempts. Established recorder/UTC handles detect simulator exit
through SimConnect. The observer requests no telemetry and changes no simulator
state. When it is unavailable,
known process names owned by the same Windows account provide an optional
fallback without admin rights. Microsoft Flight Simulator processes retain
flight wording. Cyberpunk 2077, the Mass Effect trilogy, Skyrim and Dragon Age
have localized Begin/Finish easter eggs; unknown/ambiguous games retain general
wording.
Current capture controls and progress use neutral session wording outside a
detected flight. Prepar3D and X-Plane join the Microsoft simulator process
fallbacks. Flight detection restores the simulator controls and wording;
hidden UTC controls preserve the saved preference. Saved flight reports keep
their actual flight-specific identity, and custom game action phrases remain.
The SimBrief Load/Unload button, its settings icon and status appear only for
a detected flight; changing context hides/restores them without unloading a
plan.
The legacy key action uses **Abandon flight…** or **Abandon game…** in
Watcher, Import and progress. It clears the local key after its explicit
confirmation and cleanup. Watcher recovery offers **Continue** and **Interrupt**
while keeping both saved connections and the pending queue available.

The bundled offline catalog covers 10,405 games and 10,888 Windows executable
rules from a dated Discord snapshot; it is broad rather than complete. Detection
never downloads data or sends a process list. Add process names/phrases to
`%APPDATA%\PHPGalleryUploader\game-contexts.json` and restart, without
rebuilding.
See [game context rules and examples](../docs/WINAPP_GAME_CONTEXTS.md) for
schema,
source provenance, account filtering, ambiguity and deliberate catalog updates.

Watcher and Import show `Gallery: <title>` using the current display title from
the authenticated inventory response, with long names wrapping inside their
row. The server derives a physical folder name from the title and may add a
number such as `-2` when a sibling exists. Galleries keep their display title
when created or renamed this way. A physical rename updates descendant paths.
Inventory carries the display title and the stored folder path separately.
Older APIs without `gallery_title` display the final folder segment.
Hover over the name to see the complete physical folder
hierarchy on separate indented lines, from the root to the selected gallery.
The heading and tooltip follow connection changes; the full identity remains
available to flight records and import history.

**Stop Watcher** finishes accepted work using the saved report preferences.
The main Watcher/Import **Finish flight/game…** action also requests all PDF editions and, in
saved API-key mode, revokes the exact captured gallery key after accepted work
and required receipts finish. The key is cleared locally only after positive
server confirmation and an atomic mode-owner handoff to ConfigStore. Ordinary
Stop keeps the key. A changed configuration, failed save or stale asynchronous
completion cannot clear another key or report successful cleanup. Finish must
wait for an already running ordinary Stop to complete; Stop cannot gain
revocation authority by changing its active worker. Use the separate confirmed
Revoke action when only ending that saved connection afterward. Linked reports
are attached to the original upload gallery through its live upload-scoped
account link. Its temporary Photos credential is released after completion.
Separate Finish/create-PDF controls retain the saved key.

| Watcher state | How it starts | Next action |
| --- | --- | --- |
| Ready | Upload target and folder are chosen | **Start Watcher**, or use Import for selected files. |
| Starting | Start verifies the gallery and reads the folder's existing files | The Watcher card shows the current preparation phase and activity. Wait for REC before creating a new screenshot. |
| Watching | **Start Watcher** captures the current target and ignores files already in the folder | **Stop Watcher** or **Finish flight/game…** stops discovery and finishes the accepted queue. |
| Finishing | Stop or Finish is draining work or producing reports | **Show progress…** reopens the progress view. Success returns to **Start Watcher**. |
| Pending | WinApp restarted, the gallery became unavailable or completion failed | **Continue** uses the original upload gallery and its saved connection. |
| Interrupted | **Interrupt** stops capture and retains unfinished uploads | **Continue** resumes that queue, preserving its original gallery and order. |

The reconnect dialog prefills the verified saved installation address. An
unavailable gallery leaves its queue paused. You can connect to and browse a
website while an upload queue waits. Continue the original queue before changing
the upload destination. **Continue** opens a photo review when a transfer
result is uncertain.

In Qt, **Abandon flight…** beside Finish in Watcher stops the current
linked capture after confirmation. In-flight requests settle first. The
recording, unsent photos and existing PDFs stay available locally, along with
the receipts for photos already sent.

In legacy API-key mode, **Abandon flight…** is also available in Import and
ordinary flight progress. Use it to recover from a deleted gallery or an
obsolete key.
After explicit confirmation it stops recording and upload producers, waits for
in-flight requests to settle, marks unresolved Watcher sessions as abandoned
and removes the saved key from this PC after checking accepted imports. No
connection test, report generation, upload or server revocation is required.
It also works when
no flight tasks remain and only the obsolete key is still configured. Raw
recordings, queued photograph sources, existing PDFs and acknowledged receipts
remain local; the main action becomes Begin for a new connection, using
flight, game or contextual wording according to the current detection.
A key that remains valid on the server must be revoked separately in Admin.
An already submitted revocation must settle before abandonment can begin.
Failed worker shutdown or local configuration persistence keeps recovery visible
and retains the key for retry. Abandonment does not claim server revocation.

Open **PDF > Saved flights and PDFs**, or the same action in Flight settings.
The passive tree shows session start, aircraft, checkpoint sample count, local
PDF count and state. A flight with one version expands directly to its PDF
files. With multiple versions it expands to version groups (v5, v4, v3…),
each containing its language files. Versions always sort numerically newest
first, independently of the selected column/direction. These are display groups;
browsing does not move or rename files. File rows show language and actual
page count (pypdf) and creation date/time including seconds in local time.
New renders retain creation UTC in their private manifest. Older PDFs use a
star-marked file modification timestamp; deterministic embedded PDF dates are
not mistaken for creation time. Unknown page counts remain visible as `?`.
Double-click or press Enter on a PDF to use the system's default PDF viewer.
The **Folder** action opens retained files. **Show only flights** starts off
and hides photo-only sessions when selected, keeping sessions with recorded
samples or retained PDFs. The **…** menu contains saved-PDF upload, SimBrief,
OFP attachment, refresh, the app log and the existing Finish action.
In Qt, select one stopped flight to use **Load SimBrief** beside
**Generate PDFs only**.
Refresh reloads checkpoints without analyzing samples. Report work logs its
session, phase, edition and failure details.

Click a column heading to sort flights and their retained PDFs; click again to
reverse the direction. The initial order is newest flight first. Names sort
without case differences, counts sort numerically, and dates use their actual
UTC instants. Flight start now includes seconds. Created/page columns order
flights by the newest PDF creation time/total known pages and order individual
PDFs by those same fields; version groups keep descending version order.
Refresh retains direction, expanded flights and
multi-selection, including expanded version groups. Missing pypdf leaves page
counts as `?`, preserving the file tree, timestamps and ordinary open/upload
actions. Creating new PDFs requires
ReportLab; a missing component gives an installation/repair message rather than
classifying the recording as damaged.

**Finish flight and create PDFs** uses the same Finish flow,
enabling EN/CS/DE/SV for pending sessions even when automatic creation was
disabled, without changing that saved preference. Loaded OFP is saved to the
current flight, or the sole pending flight if none is current. It is never
copied across several unrelated pending flights. Partial recordings also render
with their incomplete/unknown evidence; no takeoff or landing is fabricated.

Select a stopped session and choose **Generate PDFs only** in Qt or
**Create local PDF** in Tk. This reads saved raw data independently of its
former gallery connection. It
does not stop another active flight or upload/revoke anything. Each action
automatically uses an already loaded OFP and creates four fresh numbered
editions
in the common `reports/` folder without a confirmation, preserving all earlier
PDFs,
checksums and delivery receipts. A stopped partial flight may render, but
remains
explicitly incomplete; empty recordings create no blank PDF. Active or
interrupted-unclosed recordings must first finish recording.

Report duration, distance and chart timing start at the first sustained
aircraft movement. Groundspeed or plausible displacement confirms motion
for two seconds and dates the start at the first moving sample. If motion
cannot be confirmed or later evidence would exclude a confirmed landing, the
report retains the observed interval. Original telemetry and simulator/UTC
clocks remain available. A SimConnect zero-coordinate pair without plausible
adjacent motion is excluded from the route. Position loss and resumption split
the route, while valid crossings of the equator and prime meridian remain.

Every selected language renders concurrently in a separate spawned process
(one per language, currently at most four). Analysis and both map backgrounds
are prepared once in the parent; children receive normalized flight data and
map bytes, with isolated ReportLab font state. Only the parent owns gallery
credentials, progress, completion journals and uploads. Automatic finalization
waits for the complete language set before uploading any of its PDFs. A render
failure retains successful files and prevents delivery of a partial set; process
startup failures remain visible for retry without a serial fallback.

Local work has independent `manual-report.json` phase, edition paths and error
state. Cancellation stops queued renders and joins already running editions;
their completed PDFs remain available. Local
creation never resolves pending remote delivery or changes `completion.json`.
Shutdown/update cancels and joins local rendering through existing worker
ownership. Windows layout, installed-app recovery and live simulator acceptance
remain pending when this work is prepared without launching the local app.

Start Watcher on the destination gallery using an account link or API key.
The catalog shows that gallery beside **Create and upload**, which first
saves a fresh revision and then sends its PDFs to that captured destination.
Legacy inventory verifies the captured key and the server's
`flight_reports_v1` capability. An upload failure leaves the local files
available. Retry sends that same revision to the captured gallery.

To send existing reports in Qt, select a stopped flight and choose **Send
PDFs only…**. The picker confirms the selected editions and the upload
gallery. A connected upload gallery also works with Watcher stopped. The
**… → Upload saved PDFs…** menu opens the same picker in Qt and is also
available in Tk with a live Watcher. The picker shows each revision, its date
and available languages.
Select one revision or use Ctrl/Shift to select several. In the catalog, Ctrl/Shift
also selects complete revision groups or individual PDF files of one flight.
The displayed destination is captured when the action is admitted. Existing
files are sent as saved, while a different flight continues and the connection
stays configured. Old plans and keys are preserved. The separate
`upload-receipts.json` records acknowledged identities/checksums. Retry checks
server status before sending any missing edition, including after a lost reply.
If an acknowledged edition cannot be confirmed under the same receipt, the app
preserves the original PDF and receipt for review. An unreadable or conflicting
receipt file also holds delivery.
Retry retains the original revision even after another history row is selected.
Cancelling stops between editions and retains completed uploads and local PDFs.
This action sends only the chosen PDFs, never raw telemetry or photographs.

Report protocol errors include the action, HTTP status, Content-Type and a
bounded response excerpt with configured keys and local paths redacted. An
inventory/HTML failure therefore identifies the failed negotiation instead of
implying that the PDF renderer itself failed. Requests carry the same
`PHPGalleryUploader/1.4` User-Agent as the established working client. A
non-JSON 401/403 is classified as an access/protection gateway rejection; a
WEDOS challenge is named explicitly. TLS verification remains enabled. Log
entries identify each selected PDF/revision, confirmed receipt ID/checksum and
acknowledged count/gallery; activity alone never means upload success.

**Open folder with PDFs** opens the actual PDF directory, never the log or
raw-session root. Filenames contain recorded UTC date/time, aircraft, language
and a numbered version, for example
`2026-10-18 09-46-05 UTC - FenixA320 IAE SL - CS - v03.pdf`.
Private checksums and identities live in `reports/.metadata/`. Explicit
generation/folder opening organizes older automatic and nested manual editions
with a restartable journal and atomic renames. Report bytes, delivery IDs, raw
recordings and completion receipts are retained; a destination collision or
redirected path stops migration. Browsing history never renames files. Keep
`.metadata` when backing up the PDFs.

New report editions use A4 landscape (297 x 210 mm), a navy running header,
teal accents, pale background and white rounded panels. Embedded regular/bold
DejaVu supports every edition. Titles use 28 pt, normal text 12 pt, secondary
notes 9.5 pt and plot axes 9 pt. Overview cards sit beside the captured route;
full-flight profiles appear two per page. Each landing has a summary with its
wind card/configuration, followed by a separate page of four larger profiles.
The template identity advances to 9 so older PDFs are retained as earlier
editions; recording, analysis, report upload and completion remain unchanged.

Both route maps fit the complete recorded and optional planned geometry with
an equal margin, independently of print resolution. Short routes receive local
map detail. A detached position block bounded by jumps of at least 50 NM and
a return within 50 NM of the pre-jump position is omitted from map geometry
only when every block point is at least 50 NM from both neighboring positions.
Both maps disclose the omission; raw samples and analysis remain unchanged.
Unbounded relocations and distant starting/ending segments remain visible.
The overview omits the redundant capture/grid explanation after the
phase strip, avoiding a separate page containing only that note.

The bundled bold face is the DejaVu font distributed by the official
[Matplotlib project](https://github.com/matplotlib/matplotlib/blob/main/lib/matplotlib/mpl-data/fonts/ttf/DejaVuSans-Bold.ttf),
Git blob `1f22f07c99bd4d4b8fba9e00094df4e58e69def1`, SHA-256
`b184b89e3c1075f22f6b71575b6fc20d4972b3cfd3b23322ca6fd596dcaef167`.
The existing `uploader/resources/LICENSE_DEJAVU` accompanies both faces; the
installer's existing resource-folder inclusion bundles them together.

Reports use vector metric cards, aircraft-state symbols and phase icons. Long
phase timelines split between rows and repeat their localized heading on each
continuation page. The analysis confirms ordinary climbs and high-altitude
descents after five seconds of sustained vertical speed, dated from the
start of that evidence. Capture gaps restart confirmation. Approach, flare and
go-around retain their dedicated detection rules and raw samples stay available
for re-creating PDFs. A report element that cannot fit or split in an empty page
frame is replaced by a localized warning. The private PDF manifest records the
omitted element type and the remaining pages are rendered normally.

Date and simulator build appear in small header text. Technical versions and
full hashes remain private metadata. Altitude is feet AMSL, approach height
feet AGL, and speed IAS knots. Rounded enclosing axes use subtle minor/major
grids: V/S normally uses 200/1,000 fpm, long flights ten-minute/hourly
references.
Scalar plots linearly bridge omitted values/ordinary cadence gaps up to five
seconds in the series color; gaps of five to 300 seconds use amber dashed
segments and an explicit legend. Longer losses, pauses, reloads and position
jumps remain breaks. This is presentation only: raw data, rate fits and measured
statistics never use interpolated values. The recorded route uses a light
OpenStreetMap background with vector tracks and first/last captured-position
markers. Optional ICAO airport labels come from the OFP, not inferred airport
locations. Contact/configuration cards replace dense
raw sensor tables. Noisy change lists disclose displayed/total counts. No
runway,
touchdown score or missing descent measurement is invented. Landing rollout
deceleration cannot arm a rejected-takeoff event. Landing profiles preserve
the original samples in a one-minute pre-contact/two-minute post-contact window
before overview reduction (4,000 per landing, 20,000 per analysis; truncation is
disclosed). Landing detection and fitted descent are distinguished from the
simulator V/S at first contact. Actual pre-contact cadence/largest interval and
incomplete rollout are disclosed. A true-heading compass compares aircraft
heading with wind-from HDG/KT (for example `020/05`), including heading-relative
head/tailwind and crosswind; it does not infer a runway or magnetic heading.
Single landings have an unnumbered heading and compact paired
charts/configuration.

Fuel defaults to kg (including Airbus); Boeing/PMDG names select lb and common
Cessna/Piper/Beech names select US gallons. This display heuristic does not
identify every aircraft. New recordings request optional `FUEL TOTAL QUANTITY
WEIGHT` in pounds and retain `fuel_weight_kg`, independently of core telemetry.
The
[SDK fuel reference](https://docs.flightsimulator.com/msfs2024/retail/programming-apis/simvars/aircraft-simvars/aircraft-fuel-variables/)
defines this mass signal. Old volume-only captures use a visibly marked
0.80 kg/L estimate for mass display; measured values take priority. Raw gallons
are never overwritten and unavailable fuel stays unavailable.

## Optional SimBrief and route maps (0.6.0)

In Qt on Windows, **Load SimBrief** appears in Watcher and above the photos
in an upload-capable linked gallery when WinApp detects a flight simulator,
such as MSFS 2020/2024, X-Plane or Prepar3D. During a linked Watcher capture,
the Photos action appears in the watched gallery. Enter a pilot ID or username
on first use. WinApp remembers the identity after a successful OFP fetch and
lets you change it in Flight settings. Loading is explicit. A plan loaded before
recording is staged for the next session. A plan loaded during recording is saved
to that session.

In Qt Photos, **Load SimBrief** appears above the photo grid when WinApp
detects a simulator in an upload-capable linked gallery. During a linked
capture, the action belongs to the watched gallery. Once the plan loads, its
airport pair appears next to the button.

The Flight settings action switches from **Load from SimBrief** to
**Unload SimBrief**, with the accepted airport pair below. In Legacy Tk, the
identity sheet uses the same dark controls as the main app, with inline
validation, Enter to load and Escape to cancel.
Unload clears the staged/current plan, removes the current session's OFP
snapshot and hides its route, allowing recording and new reports without
SimBrief. It preserves older sessions and existing PDFs. While loading or
finalizing, the action leaves accepted evidence unchanged. After recording
stops, the main control hides that historical route and offers loading again.
The identity gear can still reload or replace an accepted plan. Failed
reloads retain the previous accepted plan; a new unrelated flight clears it.
Historical OFP attachment appears in the selected flight's details. Successful
loading updates that status/activity without opening a message box. Flight
settings, history, progress and identity sheets open over their invoking window;
confirmation/error dialogs use explicit ownership as well.
For a saved flight, **Load SimBrief** fetches the latest plan. Confirm that it
belongs to the selected flight. You can also attach an archived SimBrief
JSON/XML export from the menu. **Generate PDFs only** in Qt uses the locally stored
plan for report calculations and comparisons. Existing PDFs and delivery
receipts remain intact.

Reports include recorded OpenStreetMap route maps independently of SimBrief.
An attached OFP adds a separate planned route, planned passengers and ramp fuel.
These values never replace measured telemetry. Coordinates come from the OFP
navlog and are retained in a bounded, AIRAC-scoped local SQLite evidence cache;
ambiguous names are not guessed, and no external navigation subscription is
required. Displayed OSM tiles are cached for at least seven days, with
attribution
and a bounded cache. Missing network tiles leave the route visible on a pale
background. Mercator maps clamp polar latitudes; original geographic coordinates
remain in the saved raw recording. Online tile rendering sends viewport tile
coordinates and the app User-Agent to OSM, without Gallery keys or SimBrief
identity.

Maps use native tile pixels sized for their PDF placement at a minimum of
300 dpi, with vector recorded tracks and purple dashed OFP routes. The
first-page
map fades its background; the final map shows the same geography at full
contrast.
Only the requested viewport is fetched, with a 45-second network budget and
existing cache/attribution. The first provider failure ends new requests for
that
viewport while cached tiles and vector routes remain available.

New report filenames may add the OFP flight number and departure/arrival ICAO,
for example
`2026-10-18 09-46-05 UTC - CY0734 - LKPR-EDDF - A320 - EN - v06.pdf`.
Airline codes and leading zeroes are taken from the OFP; none are guessed.
Existing journaled filenames, prior PDFs and delivery receipts are preserved.
Two optional planning pages show passengers, cargo/payload, aircraft
registration,
runways/alternate, cruise altitude, cost index, distance/duration, scheduled UTC
out/in times, fuel components and estimated weights. Unknown fields stay
unknown.

Fuel and altitude charts can overlay timed navlog values. Detected takeoff
anchors
the OFP clock; captured simulator time maps each planned fix onto the recorder's
host-elapsed axis, including simulator-rate changes. Unit conversion is explicit
for known kg/lb mass, and the planned line breaks at capture discontinuities.
If takeoff/time alignment is unavailable, an explicitly labelled position
comparison matches planned fixes within 10 NM of captured route legs. It needs
two distinct, ordered matches and never extends across capture gaps or position
jumps. This mode compares quantities at recorded positions, without inventing
a takeoff time. Missing matching data or compatible units suppress comparison
with a visible chart explanation. Sparse OFP fixes are connected linearly and
are
always identified as planning evidence. Old dispatch snapshots remain readable,
but need an explicit OFP reload/import to obtain fields not retained previously.

### Plan-versus-actual analysis and completed flightplan

Attached dispatches add the same analysis in EN/CS/DE/SV, after the existing
maps, profiles, landing detail and planning pages. The final section is a
repeated-header flightplan retaining every original OFP point in order:
planned/actual elapsed time, simulator UTC date/time, remaining fuel, altitude,
TAS, GS, wind and closest-passage separation. Intermediate fixes require an
ordered passage within 2 NM; airport rows use detected takeoff/landing within
10 NM. Passage values are estimates interpolated only inside a continuous
original sample interval. Unmatched points keep their planned values.

`flight_comparison.py` processes the original JSONL in a bounded second pass,
independently of the 2,000-point overview. Means and distributions use simulator
time, not frame counts or wall time. Summary rows distinguish airborne/block
time, ground-track distance, trip consumption, initial/landing fuel, weights,
reserve difference and estimated schedule delay. Full flight totals require a
matched single takeoff/landing and complete relevant evidence. Route distance
is never compared to the OFP's air-distance fallback. Fuel mass is measured;
historical volume-to-mass estimates remain confined to the existing charts.

Vector error profiles show time deviation, remaining-fuel deviation,
initial-load-adjusted net consumption, pressure-height error and route
separation at projected OFP positions. Ordered fix matches in the final table
remain a separate, stricter comparison. The existing map highlights displayed
segments beyond the descriptive 5 NM route band in amber. Phase tables include
time, net fuel loss, fuel coverage, consumption per hour/NM, IAS/TAS/GS, V/S,
and track-relative head/crosswind. OFP stage totals are shown only when their
inputs are complete; phase boundaries remain inferred.

The analysis uses compact two-column panels, paired P/A/difference cells and
six operational phase groups instead of one row per transient detector state.
Takeoff joins climb; approach/flare join descent; contact/rollout join arrival
ground movement. Original phase detail and coverage remain in the analysis.
Phase variance bars compare plan with actual; speed whiskers show observed
min/max and a time-weighted mean body, with an explicit planned TAS reference.
They are descriptive ranges, not confidence intervals. Lower time/net fuel use
and higher remaining fuel are green; their opposites are red. Loading, speed
and wind changes retain neutral meaning. No empty pressure plot is allocated
for a legacy capture; available geometric height appears as AMSL with a `*`
marker in the flightplan and never substitutes for pressure-height error.
Absent simulator UTC is explained once and the UTC column shows the OFP clock;
host receipt times never become simulator time. Missing table values use a dash.

An OFP may repeat an airport in its navlog and endpoint. Verified duplicate
airport anchors may share the same observed event time, preserving both source
rows and complete summary metrics. Arbitrary coincident intermediate points
still require separate chronological passages. Planned values remain visible
when a corresponding measurement is unavailable.

Signed bias, MAE, RMSE and absolute-error P95 retain metric-specific covered
time. Time-weighted histograms use 1-second, 0.1-NM and 25-ft bins; P95 is an
upper-bin estimate except for the overflow bin's lower bound. Graph thinning
does not change statistics. Descriptive bands are 5 NM and ±300 ft; these are
not operational limits, pilot scores or causal findings. Fuel loss may also
include dumping/removal; extra fuel at takeoff is not classified as savings.

New optional subscriptions retain `PRESSURE ALTITUDE`, parking brake and the
simulator Zulu calendar independently from host UTC. Height deltas require
pressure observations above both known airport transition altitudes. Estimated
OUT/IN require five simulator seconds of stationary parking-brake/movement
evidence and do not identify a stand. Simulator dates more than a day from the
OFP suppress schedule-delay numbers. Missing data, fuel increases, clock breaks,
multiple legs and unmatched plans are disclosed and never filled with zero.
Old JSONL/OFP snapshots remain readable with unknown additive fields; new data
requires a new recording or explicit OFP reload/import. Analysis schema 4 and
template 11 distinguish new editions while preserving prior PDFs and receipts.

The main SimBrief control identifies a staged plan as belonging to the next
flight. Saved-flight details separately show whether that flight has an OFP.
When generating saved-flight PDFs, the loaded plan is attached before the
worker starts, without another confirmation. With no loaded plan the flight's
existing OFP remains unchanged. No fetch or identity prompt is triggered by
generation/Finish. Manual PDF progress also closes after success; historical
PDFs/receipts remain intact. A new explicit OFP load after Finish clears only
cancelled results from the previous completed provider worker.

## Updating the Windows application

The application checks public GitHub releases at startup and at most once hourly
while it remains open. **Check for updates** also runs an explicit check. Checks
use no Gallery API key; their timestamp and any available offer are stored
separately in `%LOCALAPPDATA%\PHPGalleryUploader\updates`, so restarting within
the hourly interval can still display an already discovered update.

A validated offer remains visible as a version banner and marked update control
in the main header across all screens. **Later** hides the notice but leaves
both
indicators available to reopen it. When tray support is available, the tray icon
shows a red update badge, its tooltip identifies the offered version, and its
first menu action becomes **Update <version>** and opens the same notice.
Without
tray support, the full in-app indicator remains available. The app does not set
a Windows taskbar overlay or show operating-system toast notifications.

A failed network recheck preserves the validated cached offer across restart;
cached release metadata passes the current validator before the offer is
restored. A successful check that finds no current offer clears the banner,
header mark, and tray badge.

Installer downloads share one size-based time budget from the first request
through file verification. A download that exceeds the budget is reported as
a timeout before the downloaded file can become an installer. A pending native
call can still hold the updater until the call returns and cleanup completes.

Update checks and installation preparation automatically write structured
`[updater]` records to `watcher.log`. They identify the operation, stage,
endpoint role, trusted host, result and elapsed time. Failures retain HTTP
status, typed transport causes and available numeric platform/TLS codes;
transfer and verification records include known byte counts. Checkpoint,
helper handoff and cleanup have separate stages. A cleanup failure keeps the
original update failure available for diagnosis. The Tk updater reports a
`worker_start` failure separately from the operation itself. If no worker was
admitted, the normal error/completion path retains the verified offer and
requests recovery of any prepared continuation. A refused start also fences
late target entry, so it cannot modify a replacement operation. If the target
acquired admission, its own result remains authoritative.

These records exclude credentials, signed download queries, response bodies,
raw exception messages and local paths. The notice keeps its concise status;
the ordinary log supplies the technical detail automatically, without a debug
switch or another reproduction with a patched executable.

**Copy diagnostics** includes a bounded updater snapshot and its retained last
failure even after a later successful check. It also includes current-session
Photos failures, distinguishing catalogue reads, thumbnail transport and image
decoding. Switching albums keeps those facts; switching the approved live
session resets the Photos snapshot. Full records remain in the log.
The Qt Support report includes the current update phase, its age, and the last
observed network or installer handoff step. The snapshot remains available
while the provider is still holding that step.
Qt can close while an old private download folder is being cleaned up. A later
download checks for older marked folders left behind. A setup file already
opened externally remains available to that process.
Decode refusals include a fixed reason, decoder stage, recognized format,
encoded byte count, source and reduced dimensions, and the unchanged byte/pixel
budgets. Copied support text also includes the Pillow version. Fullscreen
shortcuts have a separate bounded trace of F/F11 handling, lock/modifier bits,
focus category and fullscreen state; successful shortcuts do not replace the
last media failure. These records contain no typed text or widget paths.
The background preload worker uses the same safe diagnostic formatter for
listing, cache checks, transfers and final verification. Its first and later
distinct failures appear immediately in the ordinary log, the visible Log and
copied diagnostics. Every terminal outcome records processed, stored and
skipped counts. `cache_admission` gives the number of photos rejected by each
first failed rule in the final check. It distinguishes explicit cache flags,
missing preload metadata, unavailable Admin capability, and missing intent
for NSFW or unverified photos. A server denial records the result the server
supplied. An album change keeps a running preload's diagnostics within
the same approved session; another session cannot receive them.
Rejected native-media responses include bounded cache-policy facts: which
cache marker and cache-control contract matched, the parsed age and required
Vary/encoding conditions. Raw headers are not copied. These facts explain a
refusal without relaxing media admission or permitting an unapproved disk copy.
The media transport accepts equivalent repeated, split or reordered cache
directives while retaining exact marker, authorization and Vary checks.
Photo responses still require private revalidation and an explicit 60-second
age; additional longer ages do not extend the local 60-second cap. Conflicting
or unknown directives do not grant storage. No-store browsing stays transient.

Discovery examines paginated releases for the highest newer
`PHPGalleryUploader-X.Y.Z-Setup.exe` asset. CMS release tags are not the
uploader
version. The highest candidate must have a trusted published SHA-256 digest;
missing digest information refuses the update rather than selecting an older
installer. Downloaded bytes, file size and SHA-256 are verified before Setup is
allowed to run. This verifies consistency with the GitHub release metadata; it
is not an independent publisher code-signing guarantee. Older release assets
without digest metadata may therefore require a manual installer download.

The nonmodal notice offers **Update** and **Later**. One click on Update downloads with
actual byte progress and **Cancel download**, verifies the installer, and
prepares a safe Watcher checkpoint before launching the external helper.
During installation preparation, Tk and Qt animate the existing progress
indicator while WinApp verifies the handoff.
In Tk the install gate closes before the worker starts checkpoint verification
and publication. A failed preparation reopens admission and retains the installer.
An active Watcher stops dispatching new files after the current upload response and
its acknowledgement/source handling finish. The recorder flushes the same
session. A 120-second checkpoint budget postpones installation if accepted work
cannot settle; the always-running game-presence observer is not a blocker.
Finish an active manual import, AI operation or finalization before updating.
Helper preparation failure leaves the app open and schedules safe continuation.

The private `flights/watcher-continuation.json` contains the exact session,
profile and target fingerprints, original linked scope, versions and one-use
helper nonce, never credentials. After installation the same queue, initial
file boundary, recording identity, preferences and telemetry resume
automatically for verified API-key profiles, including older profiles, and
linked profiles with their original access. Windows may show its installer
elevation prompt. The installed version must be able to save that checkpoint
before the update starts.
Screenshots created during installation remain eligible. Telemetry appends to
the original history with an explicit gap. The first resumed photo dispatch
waits until Tk durably consumes the checkpoint; a rejected checkpoint cannot
send a photograph. Explicit Stop or Quit cancels continuation.

Linked continuation requires the same restored account, issuer, gallery and
exact scope; it never falls back to the saved API key. A contextual Watcher key
is closed before handoff and recreated only under the existing approved grant.
Missing/revoked access keeps the original files and shows a specific reason.
An older helper that never saved active intent cannot prove whether old
unfinished work was running. A verified old-version update can offer **Resume
Watcher** for an unambiguous API session with no interrupted accepted upload;
that first compatibility continuation is explicit and does not require Abandon
or a replacement API key. Stopped/finished sessions remain stopped.

Update shutdown does not save unsaved Settings fields. Persisted settings,
credentials, import checkpoints and flight artifacts remain in the original
profile. Only after the checkpoint and helper readiness does the existing
close owner terminate child processes and exit the uploader.

If Windows definitively refuses to start setup, the helper restarts the
existing installation only after confirming that the complete runtime
fingerprint is unchanged. UAC cancellation follows the same guarded path. A
setup process that started but cannot be observed remains fenced until its
outcome can be verified.

For the installed standalone EXE, a copied external helper acknowledges
readiness
before the application completely exits. The helper
waits for both PyInstaller processes from that installation to exit, invokes
Setup with the existing installation directory, and verifies the installed
version before restarting the app. Windows may request administrator approval.
After the installed version is verified and the app restarts successfully,
the helper progress window closes automatically. Installation failures and
Windows-reboot requirements remain visible until dismissed.
Canceling that approval keeps the old application and permits its restart.
Source-mode Python runs can check and download updates, but offer **Open
installer**
for manual installation and never overwrite the Python source folder. Only a
frozen `PHPGalleryUploader.exe` outside a PyInstaller extraction directory is
eligible for automatic handoff; helper validation also protects the target path.

The frozen updater explicitly loads `version.dll`, `kernel32.dll` and
`shell32.dll` using the Windows System32 search policy. This prevents
PyInstaller from redirecting the extensionless `version` request to the bundled
`VERSION` text file on case-insensitive Windows; no native DLL bundling is
needed.
Before Inno Setup compilation, the build runs a read-only native API smoke check
inside a copied frozen helper outside the original executable directory.

For an upgrade from 0.3.1, manually launch the verified 0.3.2 installer. The
running
older executable copies its helper before installation, so its old helper can
still report the native-DLL error after replacing the app. Future updates
started
from the corrected 0.3.2 executable use the repaired helper. Retain the original
0.3.1 installer and its update metadata; the new installer has distinct metadata
at `winapp/dist/0.3.2/winapp-update.json`.

## Windows installer

The companion app has its own version in `winapp/VERSION`, independent of the
PHP Gallery CMS release. The installer build writes the installer and generated
`winapp-update.json` to `winapp/dist/<version>/` for that companion version.

The update notice fits its wrapped status text and full button row as background
checks change the message. Text and action-row backgrounds match the window;
the primary **Update** action remains distinct.

Develop integration compares the complete tracked installer inputs with current
`main`. If runtime, assets, dependencies, build/installer inputs or `VERSION`
changed, the candidate version must be strictly greater than main's. Tests,
`README.md` and `AGENTS.md` do not trigger this requirement. Several
integrations
may retain one upcoming version while main still has its previous version.
After publication advances main, the next runtime change needs another bump.
This admission runs before FULL and is rechecked before protected publication;
release itself keeps trusting qualified develop.

Setup installs one `PHPGalleryUploader.exe` with the shared Python runtime,
Tcl/Tk, Qt libraries and plugins, SimConnect, and other dependencies under
`_internal`. The `licenses` directory holds redistribution notices and texts.
Setup provides the runtime and both GUI backends. Installation requests
administrator rights and defaults to
`Program Files\PHP Gallery Uploader`, with a Start Menu shortcut, an optional
desktop shortcut for all users, and a normal Windows uninstaller. Existing
settings and jobs
in `%APPDATA%\PHPGalleryUploader` survive upgrades and uninstalling.

Close WinApp, including the tray icon, before running Setup directly.
Self-update coordinates application and worker shutdown after the helper
signals readiness. Setup observes the exact installed executable and requires
it to release its runtime before replacing files. The process check applies
to interactive and silent installs. The final launch checkbox controls
relaunch for a directly launched installer.

To build on Windows, install x64 CPython 3.14.x with Tkinter and Inno Setup 6.3+
(including Inno Setup 7), then run from the repository root:

```bat
winapp\build.bat
```

The script installs `requirements-build.txt` into a temporary virtual
environment in one pip operation, checks the environment,
validates the x64 SimConnect DLL and required exports, and runs the tracked
PyInstaller `uploader.spec` once. The builder validates the app-local DLL
against the source SHA-256 and checks the installed-runtime inventory and
isolated helper startup before invoking `ISCC.exe`. Imported VC14x
redistributable DLLs are collected app-local from the licensed Visual Studio
redist directory on the build host. The build retains their provenance with
the Qt notices.
Internet access to the configured Python package index is needed for each build.
Hosted installer workflows select x64 CPython 3.14. The issue #445 source,
package and benchmark jobs use the same exact Python patch.
The builder prints and validates its interpreter, then runs the frozen EXE's
early `--runtime-info` diagnostic before packaging. Its fresh staging report
identifies the bundled Python patch version, implementation and pointer width,
before configuration/logging/GUI initialization. Missing or non-3.14/x64 CPython
reports fail the build; the runner version alone is insufficient. This does not
change the independent WinApp version.
When the required dependencies are already installed, build without downloads or
package installation using the existing Python and Inno Setup:

```bat
python winapp\build_installer.py --use-installed-dependencies
```

This mode verifies the installed dependency versions and keeps all intermediate
files and caches in the same disposable staging directory.
The build script produces the installer and its matching update metadata
together
in a folder named after the independent WinApp version:

```text
winapp/dist/0.6.0/PHPGalleryUploader-0.6.0-Setup.exe
winapp/dist/0.6.0/winapp-update.json
```

Attach both files from that folder to the same GitHub release as the CMS
release.
The JSON is generated automatically from the completed installer, including its
filename, version, byte size and SHA-256 digest. It provides trusted installer
metadata when GitHub's asset digest is unavailable. Its schema is:

```json
{
  "assets": [
    {
      "name": "PHPGalleryUploader-0.6.0-Setup.exe",
      "version": "0.6.0",
      "size": 12345678,
      "sha256": "<64-character hexadecimal SHA-256 digest>"
    }
  ]
}
```

The app checks for updates at startup and then at most once per hour while it
remains open. The installer is unsigned and may be uploaded manually to GitHub
Releases.
The script never changes CMS version markers or publishes a release. A failed
build returns a nonzero exit code and preserves any previous successful
installer
and its metadata. Older version folders and historical files directly under
`winapp/dist/` are left untouched; new builds publish only to their version
folder.
Its unique `winapp/.build-*` staging directory (virtual environment, downloads,
caches, work files, intermediate application bundle and partial
installer)
is removed on success, errors and normal Ctrl+C cancellation. Forced process
termination or power loss can leave a staging directory; remove that `.build-*`
directory manually before retrying if needed. Existing unrelated files are never
cleaned. Add `dist/`, `build/`, `.build-*/`, and Python build caches to the
local
`.git/info/exclude` to keep generated files out of Git.

The compiler is discovered on PATH and in standard Inno Setup installation
folders. Custom tool locations can be selected explicitly:

```bat
set "PHP_GALLERY_PYTHON=C:\Program Files\Python314\python.exe"
winapp\build.bat --iscc "C:\Program Files\Inno Setup 7\ISCC.exe"
```

`ISCC_EXE` is also accepted as a compiler path override. Alternatively, run
`python winapp/build_installer.py --iscc "C:\path\ISCC.exe"` directly.

The standalone build includes the normal uploader and Pillow AI fallback.
Optional
in-process Transformers/PyTorch packages are not bundled or installable into the
frozen EXE; use Ollama, an external analyzer, or the Python source installation
for
that optional backend. Dependency repair in the EXE reports bundled dependency
status without starting pip. The separate `gallery_http_monitor.py` diagnostic
tool remains a source-only utility.

## Find a command or get help

Open **Help > Search commands and help…** and enter the task you want to
complete. Try “save flight document” or “pause upload”. The result shows the
current menu path, its shortcut, and any action needed before it is available.
Press **F1** for topics related to the current view, including Import,
Settings, Lightbox and Saved flights. The guides and search work offline in
all four interface languages.

Use the arrow keys to browse results. **Show in menu** reveals the item in
supported Qt window menus. On native menus that provide guidance, follow the
shown path. Run the command by selecting it in its own menu. Press **Escape**
or click outside Help to return to your work.

To make a local flight PDF, open **Flight > Saved flights and PDFs**, select a
saved flight, and find the local PDF command under **More report actions**.
Opening an existing PDF uses its own command or the selected PDF row. The menu
layout, compatibility behavior and verification are recorded in the maintainer
guide. [WinApp command help](../docs/WINAPP_COMMAND_HELP.md)

## Main window

A normal launch opens **Photos**, the first task in the navigation order:
**Photos**, **Watcher**, **Import**, **Activity**, **AI**, and **Settings**.
With an active gallery link, Photos shows its last-known saved tree on the
left while checking current server data. It restores the last explicitly
selected gallery for that site and account; otherwise it chooses an initial
gallery automatically. Saved rows are navigation hints: photo requests still
require current server authorization, and upload/create actions wait for fresh
gallery confirmation. Expand or
collapse a branch or the whole tree and click a gallery to show its photos in
the same window. When disconnected, **Connect** opens the existing address
dialog and browser approval flow. An active listing link can browse public
photos directly after approval. Servers advertising `galleries:tree-v1` can
return one bounded complete JSON tree or confirm its saved revision. An older
web, including 1.0.3, uses the original API: first up to 500 entries, then one
page every five seconds. Unsupported, malformed, oversized or unavailable
optional tree replies use that same paged path. Authorization refusals,
cancellation and rate limits stop the read instead of downgrading it.

Servers may implement the optional `media:thumbnail-batch-v1` capability.
PHP Gallery enables it by default for fresh installations and upgrades without
a saved Admin > Features choice. Administrators can disable it there; a saved
choice takes precedence over the legacy `PHP_GALLERY_THUMBNAIL_BATCH_V1`
environment value, which applies only while the setting is absent. It uses the
existing bearer media authority and no new grant; the read-only fixed-page POST
is capped at 32 photos, 8 MiB total and 4 MiB per image and always uses
`private, no-store`. Its SHA-256 is byte-integrity evidence, not cache
authority, and the existing Admin preload opt-in remains separate. The server
buffers at most one 4 MiB image at once and charges N photos against the shared
600/IP, 3,600/global and 600/account per-five-minute limits. When advertised,
WinApp starts with up to eight photos. After a healthy group it uses
**Settings > Server thumbnails per request**, which defaults to 32 and offers
8, 16, 24 and 32. Selection saves immediately and affects the next eligible
request in an open gallery. Slow, large or exceptional groups return to the
small probe. Local hits stay first and unverified originals retain individual
confirmation.
Target-host FPM, proxy and HTTPS acceptance is currently unknown; this server
default does not establish it. Individual reads remain the fallback for
mixed versions and exceptional images.
Photos diagnostics keep a separate 300-second, 256-observation physical batch
window. It counts HTTP attempts and bytes once per operation; p95 remains
unknown below 100 single-send samples, and multi-send timing is not treated as
one request. Dispatch groups and the four-item GUI delivery limit are distinct.
Both cached and complete trees mount in short UI batches; existing rows change
only when their metadata differs. A failed or incomplete pass retains the prior
known structure, including successful pages received before an interruption.
Ascending root rows append using the current batch's last ID; interleaved rows
use the numeric ordering lookup. This keeps sibling order without maintaining a
second tree index, while missing-parent rows can attach during reconciliation.
Every successful page and confirmed creation saves the merged known metadata,
including rows not yet mounted in the UI. Accepted disk writes finish on normal
exit even when network work is cancelled. Rows absent from the new catalogue
disappear only when a complete result or the last successful page confirms
their absence.
The circular-arrow **Refresh galleries** control beside expand, collapse and
add restarts this check from the beginning. It updates renamed galleries and
changed parents while preserving expansion, selection and the current photo
view. A moved selected row opens its new ancestor path to remain visible.
Repeated refreshes cancel and ignore older responses through the same
single catalogue worker. Until fresh confirmation, retained rows remain
navigation hints and upload/create actions wait.
Maintainers can run **WinApp diagnostics** in GitHub Actions on a selected
branch. In the `gallery` profile, `native_only` runs the central `winapp-native`
suite on Windows and records its focused viewer scope. Select `ui-regression`
for complete `winapp-partitioned` discovery on Ubuntu 24.04 with Xvfb and
Windows Server 2025. This profile retains exact-commit runtime evidence for
the integrated shell and support report. Integration qualification uses its
own FULL matrix.
Loaded galleries remain usable while the loading status above the tree and a
small smooth spinning ring beside it indicate more work. The indicator covers
initial reads and paced continuation, then stops on completion, error or
disconnection. It does not estimate a completion percentage.
The optional local snapshot contains only gallery IDs, parent IDs, titles and
revision, separated by verified installation, account and approved scope.
Windows protects it with user-scoped DPAPI in a local profile; unsafe storage
or a corrupt file is a cache miss. File reads and serialized atomic writes run
off the Tk thread. This metadata cache provides no offline photo permission.
An error stops continuation and offers an explicit retry; normal browsing needs
no **Load more** click. Choose the upload target in
Watcher or Import using **Use for uploads**. A logon `--startup` launch stays
in the system tray until restored. An approved saved link can resume on
startup.

The Watcher view shows the gallery target. A verified API-mode title remains
visible across refreshes of the same saved connection, including resumed
capture. Credential or upload-mode changes invalidate that identity; merely
selecting another album in Photos cannot replace the upload title.
The persistent API-key connection
control opens the compact key dialog from every view. The separate ordinary
header **Connect website** flow remains the upload/search path. The app header
also has Settings, updates, and help controls. Icon controls have
hover tooltips and keyboard focus; help opens usage guidance.
Long pages and dialogs scroll with the mouse wheel or scrollbar; text and table
controls keep their own scrolling.

The native menu bar groups commands under **File**, **Edit**, **View**,
**Tools**, and **Help**. File imports files, a folder, or a ZIP; **Ctrl+O**
opens file import. Edit provides standard text editing and **Settings…**;
**Ctrl+,** opens Settings. View switches among Photos, Watcher, Import,
Activity, AI, and Settings. Tools contains watcher and connection controls,
queue refresh, update checking, and support diagnostics. Help opens usage
guidance with **F1**, support diagnostics with **Ctrl+Shift+D**, and About.
The navigation tabs remain available. While a decision or input panel is open,
non-edit menu actions and navigation shortcuts are suppressed; ordinary text
editing commands continue to work in the focused editor.

Settings, help, connection prompts, and notices are presented within the main
window. Informational notices use a nonblocking, dismissible strip with
scrollable text; notices queue up to 32, and the strip reports how many oldest
notices were omitted. They do not take a grab or move focus. Confirmations and
text/integer entry remain modal panels that wait for the user's answer while
existing background work continues. Independent progress panels wait until
the current decision/input panel closes. Actions that need a saved owner still
revalidate that owner before acting. File and folder selection also use an
embedded panel; directory listing runs in a worker and remains bounded.

Embedded panels inherit `DialogSurface -> GlassCard`; their action controls
use the same central `Button` as the workspace. Panel stacking adds behavior
without defining another skin. Capture progress retains its nonmodal
`OverlayPanel` with a fixed footer for Continue and Interrupt when applicable.

**Support diagnostics…** opens a local report preview with **Refresh**,
**Copy**, and **Save** actions. The report includes allowlisted settings and
runtime facts, the current diagnostic snapshot, and up to the last 64 KiB of
the existing application log. Qt runtime messages go to that same rotating
log with their category and severity. Tk and Qt show and copy the live owner
snapshot immediately from worker-cached fields. Preview can add the optional
log excerpt when its independent read returns. Missing or unreadable log
sections are labeled. A truncated tail and any dropped partial first line are
marked. The report builder performs no network access
and filters credential-like values, URL query/fragment data, local paths,
identity labels, email addresses, and recognized coordinate fields. Redaction
cannot guarantee complete anonymization: review the preview before sharing it.
No raw configuration file or photographs are attached. Copying or saving is
explicit; the application does not send the report.

The Watcher screen keeps the selected folder path, watcher status, and source
deletion warning visible. **▶ Start Watcher** starts only after an explicit
click; while active it becomes **■ Stop Watcher**. **Check folder only**
performs
a non-uploading dry run and does not start watching. The dedicated Watcher gear
opens a settings sheet for folder selection, recursion, scan interval, file
stability, simulator metadata, and the saved source-delete setting, with
explicit
**Save watcher settings** and **Cancel** actions. **Sync UTC time** remains an
opt-in control beside the primary actions, with a nearby **?** explanation.
The sheet requires the watcher to be stopped before edits. Saving stores those
settings for the next start; **Cancel**, Escape, or closing the sheet restores
its
opening folder, ignored-file count, last-scan status, and preferences.

Pillow adds an ambient cool gradient and opaque glass-inspired card, footer, and
pill-button artwork. This composited treatment simulates frosted glass without
true alpha transparency or operating-system backdrop blur; text and input/table
surfaces stay solid, high-contrast, and sharp. It uses no whole-window opacity
and adds no runtime dependencies. Without Pillow, readable flat ttk surfaces
remain, and native controls and source-mode operation, including `--once`, stay
supported.

Manual **Import** still requires preflight review and an explicit start.
**Activity**
shows the filtered recent-event list, retry controls, redacted diagnostics, and
the log panel. A compact footer on each screen shows the latest event; selecting
it opens Activity. AI metadata remains optional and disabled
by default. The app header keeps the connection and watcher states visible.

### GUI event processing

Completion and log events retain FIFO order. The Tk queue keeps one pending
projection of the exact current Watcher, replacing it as newer snapshots arrive.
The Tk owner processes
at most 64 messages or eight milliseconds of work between complete event
handlers, then yields and continues after 16 ms. An empty queue retains its
200 ms idle poll. A slow individual handler can exceed that cooperative budget;
the dispatcher does not interrupt accepted operations.

Activity messages still update the footer, retained history and persistence
queue immediately. Only the recent-activity table redraw is deferred and
combined into one pending GUI callback. A filter change renders the latest
history directly. Application shutdown cancels pending callbacks; deferred
shutdown resumes one dispatcher. No additional worker thread or process is
created.

Copied diagnostics include numeric dispatcher counters and callback durations.
These describe this process's observed work, not a screen-response percentile
or a performance guarantee. Manual acceptance checks responsiveness under an
event burst and preserved upload, recovery and revocation behavior.

## Setup

1. Open the target gallery in PHP Gallery admin.
2. Generate a gallery-scoped upload automation API key.
3. Copy the key when it is shown.
4. Run `install.bat` from `winapp`, or start `gallery_watch_upload.pyw`
   directly.
5. Open **Photos** to browse. Use **Connect** there when disconnected. For
   upload setup, select **Watcher** in the rail and then use the header
   connection control.
6. Enter the gallery site URL or upload endpoint.
7. Paste the API key with the **Paste** button or type it into the masked field.
8. Press **Save & Test** in the compact connection dialog.
9. Confirm that the header reports **Connected** and the Watcher view shows
   the expected target gallery.

PHP Gallery advertises the portable query-string front-controller endpoint as
the canonical Windows-uploader URL:

```text
https://example.com/index.php?page=upload_automation_upload
```

A site root or the optional clean alias `https://example.com/api/upload` can
still be entered. The desktop app canonicalizes either form to the query-string
endpoint before saving or sending authenticated work. This is deliberate: some
shared-hosting proxies and WAF configurations route ordinary clean URLs
correctly but mishandle authenticated or multipart POST requests under `/api/`.
If the canonical query-string endpoint is rejected by the web server with a
non-JSON HTTP 404 before PHP Gallery is reached, the client may retry
`/api/upload` as a compatibility fallback. Gallery-generated JSON errors such as
invalid/revoked keys, forbidden access, or a missing target gallery remain
authoritative and are not hidden by route fallback.

### Browser-approved gallery account

Click **Connect website** in the main window. Confirm the website address
suggested from the saved API endpoint, choose a recent address, or enter
the PHP Gallery website address including its installation folder if present.
For a paired site, choose **Switch to website**. **Connect website** opens
browser approval when the address has no usable saved access.
On a supported Qt profile, the standard browser request includes upload
permission when the website advertises it. You choose the upload gallery
after connecting. While approval is pending or
if it fails, choose **Connect again** to start a new request. Approve the
newest browser page. Any running upload keeps its original connection.
You can also type a host and optional installation path without a scheme,
such as `gallery.example/Galerie`. On confirmation, WinApp assumes `https://`
and shows the normalized address in the field before checking the gallery.
Sign in as an administrator if prompted, then choose **Approve** or **Cancel**
on the consent page. **Approval received** means you can return to WinApp.
The app verifies the loopback response and exchanges the
one-use code using PKCE. On success it closes the dialog, shows the linked
site's address and loads its first gallery page. If linking fails, the dialog
shows the error and lets you retry.

For connection problems, compare the WinApp browser-linking diagnostics with
**Admin → Logs → Security** on the website. Follow the attempt reference to
see the request, sign-in, claim and consent results. The exchange reference
pairs a prepared callback with any token request the server received.

Use the **⋯** next to the linked address to open the website manager.
Every site under **Paired websites** has a checkmark. **Current** identifies
the open site. Switching reuses a live approval or verifies its saved grant.
The previous site remains available while another site connects. The power
icon starts disconnecting the selected Qt pairing directly. Qt cancels cache
preloading and releases the selected grant on its worker. Its URL stays in
**Recent addresses**, where × removes the address from the profile.

The profile remembers up to 20 recently used addresses. On Windows and macOS,
Photos tries the last successfully opened website at startup and restores its
last selected album when the saved access and album are still available.
Windows Credential Manager and macOS Keychain store the supported approvals.
The browsing selection is independent of the upload destination. Use
**Choose gallery…** and **Use for uploads** to change the upload destination.

A gallery on the same computer can use its direct `http://localhost`
address. WinApp preserves the installation port and path. For other pasted
HTTP addresses it tries verified HTTPS at that host and path, preserving any
explicit port. The server uses its configured address for the exact issuer.

This action requests account and gallery-list access, including
metadata search when the server offers it. On an admitted local Windows or
macOS profile it also requests image uploads when offered. Consent shows the
actual permissions, including access to private and unpublished galleries.
On compatible servers, the browser also asks you to approve rolling access.
The approval lasts seven days from the last successful authenticated use or
refresh. On a day-v1 server, each authenticated API request also slides access
by 24 hours, including catalogue, metadata, image, conditional-image and upload
requests. A running Watcher checks its exact temporary key every five idle
minutes through the existing inventory API. Other idle live links use identity.
An expired access token can still renew with the approved credential in
macOS Keychain or Windows Credential Manager. This works over verified HTTPS
or direct `http://localhost`. Older servers use a temporary link lasting up
to 15 minutes. On macOS, WinApp uses Keychain without opening a password prompt.
If the saved credential cannot be read before renewal, **Connect website**
offers temporary access through browser approval and keeps the saved link.
The Photos dialog reports whether approval, identity verification, loading
the gallery list or saving the link failed. The support report records the
failed step and safe response fields.
Expiry or revocation requires new browser approval. Browser
linking creates no gallery API keys. Open **Settings** → **Manage link…** for
separate permissions and saved-link controls.
In Qt, connection checks run in the background. You can close the dialog
while a check is pending. A change to the selected connection ends that
check. **Forget saved link** confirms removal of the local credential for the
displayed site. Manage gallery links in the browser to revoke server access.
If you exit or restart while Qt is writing a link change, the window stays
responsive and finishes closing after that write when it is the only blocker.
Approving Admin Photos access checks and saves the chosen link in the
background. The existing upload gallery is preserved during a scope upgrade.

Open the list icon labeled **Choose gallery…** beside the linked address
and type in **Search galleries**. In Tkinter, the picker and **Manage link…**
both open inside the main application window. Suggestions favor names, then
descriptions, then gallery tags.
Names also match a nearby spelling, for example `cyberpnuk` or `cyberpuk`
for `Cyberpunk`. Use quoted phrases, uppercase `AND` or `OR` as on the
website. Indented rows show nesting and the selected row shows its parent
titles. The arrow loads more results for the same search. A basic link or a
catalog beyond the 10,000-gallery search budget can filter the current
page by title. For catalog search on a supporting server, approve a new link.

Choose a result and click **Use for uploads**. Qt verifies and uses the
browser-approved access for that gallery, including on a fresh profile without
an API key. With an existing listing-only link, the same click opens the
browser for upload access and keeps the selected gallery for the same account.
After verification **Upload gallery** shows the destination in Watcher and
Import. **Use this gallery for Watcher** starts Watcher from an authorized
gallery's context menu with a single click. Connecting, choosing an upload
target and starting Watcher take priority over cache preloading.
Save a folder with **Choose folder…** in
Watcher or add files in Import. The ellipsis reveals more gallery actions.
The × icon labeled **Disconnect website** ends the current link. A destination
using that link needs reconnecting.
API-key uploads have their own **Gallery URL** and gallery-scoped `pgu_` key.
The gallery installer and updater provision the linking key
automatically. The server uses its saved website address, including the
installation path. Existing installations with explicit linking settings keep
those settings.

With separately approved read permission, select a gallery and choose
**Read selected details** to see its ID, title, revision and saved visibility,
access and listing settings. These are stored values, not inherited effective
access. A read already checked by the server can complete after concurrent
revocation. An older server may not support this permission or endpoint; the
client reports unsupported or unavailable without silently reducing scope.
The saved `pgu_` upload path remains available. Disposable HTTPS protocol and
desktop/narrow consent rendering have been exercised. Installed Windows and
deployed browser pairing remain unqualified. See
`docs/APP_LINKING_PHASE_0.md` for the current protocol and gates.

The separate `gallery:visibility` permission is offered only when the server
advertises it, and requires explicit browser approval. Before a change, WinApp
confirms the current gallery state; a stale revision or schedule conflict
causes a read-only refresh and never replays the change. Older servers omit
the permission. PHP Gallery's operator inspection defaults to read-only; only
an explicit current review fingerprint can reconcile eligible v2 sidecar
evidence and retire its marker without changing the database revision. Installed
GUI acceptance, MariaDB and deployed recovery behavior remain unqualified.
Candidate `8de8e50a` passed BASIC `42107055888` and WinApp `42107055797`; see
`docs/APP_LINKING_PHASE_0.md` for evidence and limits.

The active gallery listing link permits listed public, non-sensitive photos.
The same public export policy applies to every ancestor. A supported server
can request explicit administrator media consent to also show protected,
hidden and NSFW media in Photos. An earlier link keeps its original consent
until the administrator approves the added access in the browser. WinApp
verifies the new grant and replaces the saved connection for the same site
and account so Photos can use the added permissions immediately and after
restart. A selected Watcher gallery keeps its existing destination and gets
the newly approved scope. Explicit `presentation:read` permits presentation
settings and visible music.
The server verifies the active grant and direct gallery ownership for every
media request. Internal photo pages contain up to 64 items, or eight on older
servers. Each binary is
limited to 16 MiB. If the selected detail asset exceeds that limit, WinApp can
show an existing display WebP or JPG that passes the same checks and size cap.
The server serves detail as unavailable if it has no eligible rendition.
Presentation lists contain at most 32 visible MP3/WAV tracks.
WinApp uses the same verified link, Pillow for photos and native audio on
Windows and macOS.
For a source launch, use the Python interpreter where `requirements.txt` was
installed so its Pillow decoder can display thumbnails and detail images.
The responsive grid scrolls continuously and requests thumbnails for the
viewport and one adjacent row on each side. It does not request detail photos
or start adjacent-photo prefetch while browsing the grid. Opening a photo
starts its detail request; neighboring
details are prepared only while the lightbox remains open. Explicit **Preload
gallery** separately downloads both thumbnails and lightbox renditions.
Thumbnail preparation decodes and resizes directly to a bounded RGB raster,
without an intermediate PNG encode/decode round trip.
Larger JPEG thumbnail variants request decoder subsampling before RGB
allocation, retaining a 288-pixel preparation target for matte detection and
the same final tile and original-source safety bounds.
Recently visited albums reuse a bounded first-page snapshot from the same live
session immediately, then refresh on the existing worker. All returned rows are
kept; this adds no visibility filter. Original proof ages are preserved, and
unchanged refreshes replace old proof timestamps without rebuilding the tiles.
The initial authorized photo page is published before optional presentation
settings are fetched. Visible thumbnails receive a bounded initial turn before
presentation and the background revision probe. Explicit photo/page requests
and active music keep priority; continuous scrolling cannot indefinitely
postpone the initial probe.
The existing serialized session transport remains the network owner.
First viewing does not require a manual preload: eligible Admin renditions use
the already negotiated verified binary protocol directly. Viewed thumbnails
are saved automatically in the account-bound ordinary thumbnail pool. Scroll
uses bounded decoded RAM and the verified persistent disk cache. A thumbnail
entry is identified by its issuer/session-owned gallery, photo, public
eligibility, strong validator and private account. Proof timestamps and row
epochs authorize reuse only for the current session proof; renewal can keep
unchanged content while renewing its proof, but expired or denied access cannot
reuse it. Before per-photo reads, the viewer coalesces renewal of expired
visible thumbnail proofs through the existing bounded metadata-catalogue
refresh. This applies to public and eligible non-NSFW Admin media. Older
servers and no-store responses continue through their existing authorized
reads. One existing revision-interval retry bound prevents repeated refresh
storms. Full
private media still requires the account's explicit saved opt-in. A switched-away
view withdraws cancelled admission tickets; obsolete detail/prefetch reads are
cancelled when a new selection takes priority. Foreground photo/page requests
lead background refresh and adjacent lightbox preparation leads grid thumbnails.

Closing a completed, cancelled, partial or failed preload result with **×**
acknowledges that operation. Polling, gallery navigation and view changes keep
it closed; an explicitly started new preload shows its own progress normally.
Legacy Tk repeats a preload start once when the first worker never entered.
If the worker stops without reporting a result, its status shows an error and
already prepared files remain available.
Closing the message preserves cached files, retention choices and final cache
and storage accounting.

The gallery's cache menu also offers **Preload thumbnails only**. This explicit,
cancellable action lists only the selected gallery's direct photos, resumes
from current authorized cache proofs and requests only thumbnail renditions. It
does not traverse subgalleries or mark lightbox renditions fully preloaded.
It yields between requests for urgent metadata, detail, paging or audio work;
speculative decoded/disk/overscan queues do not reserve the transport. FIFO
session/transport admission gives queued viewport and Watcher work a turn,
retaining one active media GET. An admitted bounded request may finish. The original
**Preload gallery** still prepares both renditions. Both modes respect the
server's HTTP 429 and Retry-After limits; thumbnail-only is not a bulk endpoint.
In Photos, Tk and Qt keep already displayed thumbnails and retry missing
ones automatically after a temporary read failure. The gallery waits for the
previous physical request and honors a validated Retry-After. A persistent
temporary fault spaces retries farther apart while the gallery is visible.
An HTTP 429 without a usable delay can still require a manual retry.
While Qt refreshes the same authorized gallery, the current list and selection
stay visible. A verified catalogue throttle retries automatically when its delay
and the previous read have both finished.
Both modes yield between catalogue pages and image reads when the current view
needs metadata, a selected image, audio or adjacent lightbox preparation.
Explicit full preload checks current authorized cache hits before skipping a
rendition. An existing full file whose response age has expired goes through
normal ETag revalidation; a valid 304 refreshes its age without downloading the
body again. Final coverage still counts verified files, so a long preload does
not promise that every file's short freshness window ends simultaneously.
During full transfer, the stored count advances as both renditions of each
photo are confirmed on disk. Transient or failed publications do not count;
final verification reconciles current coverage without resetting progress to zero.
Selecting the photo already being prefetched adopts its prepared result rather
than cancelling and restarting that same request. Copied diagnostics separate
detail/prefetch disk, network, 304, byte and RAM/adoption counters.
The smooth activity ring appears before listing and stays active during cache
checks, foreground waits, Retry-After and final verification. Processed photos,
current disk hits and cache-confirmed publications have separate counters.
Final availability reuses same-operation verified file witnesses only while
key, pool, safe ancestry, identity, size and mutation timestamps match.
No-store responses and failed cache writes cannot supply these witnesses.
Completion is not a 10–20-second hosting guarantee: the serial API still needs
one request per missing thumbnail and may serve a larger display rendition.
Diagnostics separate metadata/preload work, foreground wait, transport phases,
bytes and cache operations; cumulative overlapping times are not wall-time sums.
The default-on **Subgalleries**
switch shows direct child folder cards above the selected gallery's photos.
Folder cards wrap to the pane width; overflow scrolls vertically, with no
horizontal scrollbar. Mixed galleries reserve space for photos and separate
the sections with a thin draggable line. Drag it vertically to allocate space
between folders and photos. Its relative position is saved only on this computer
for the selected gallery and restored across navigation/restarts; smaller windows
retain usable space for photos. Focus the line and press Up/Down to adjust or
Home to restore automatic compact height. Folder-only and hidden-folder views
have no divider. The folder row has its own identical seven-ratio
selector and oldest/newest record-order arrow. Photo controls sit directly above
the photos when both sections are visible. Empty sections have no format/order
controls; hiding folders also hides their controls, while the switch remains
available to show them again. The switch is omitted when there are no children.
Both formats and both orders are independent local preferences on this computer;
none are written to the website. Folder covers reuse the ordinary verified
thumbnail disk pool. A current session descriptor can display a matching cached
cover before background metadata refresh; after restart, fresh authorized
metadata is required before disk reuse. Permission, validator, cancellation and
private-media checks remain owned by the linking session. All visible cached
covers are checked before a slow background metadata request can block later
cards. Supporting servers return a single authorized cover descriptor. Older
servers fall back once to the established catalogue page so strong thumbnail
validators and private-cache admission remain available. The selected ratio
describes the cover image itself; the folder tab and rim surround that image.
Each folder uses its first authorized direct thumbnail as a cover. When no
eligible image is available, the card shows a neutral folder. Photos keeps
listings in memory and uses the current link grant. If the smallest thumbnail
is missing, the server can use another existing rendition or the existing
public display file within the same byte limit. Click a thumbnail to select it
and show its information in an adjustable right-hand pane. In Qt, the pane
stays beside the gallery grid. A long title may be shortened in the heading.
Hover over it or read the metadata for the complete title. Its top-right Close
control hides the pane and returns the width to the gallery without changing
the selected photo or reloading the album. Click the same photo again to reopen
its information. A pending metadata reply cannot reopen a dismissed pane.
Double-click or
press Enter to open the inline lightbox. Arrow keys move through the grid;
Space toggles the focused photo. Control-click on Windows/Linux or Command-click
on macOS toggles individual selections. Shift-click or Shift-arrow selects a
contiguous range from the anchor, within the existing 64-photo limit.
Control-arrow (Command-arrow on macOS) moves focus while keeping the selection.
Selected photos have a small rounded outline fitted to the actual preview
dimensions and its shared rim, without an empty caption area beneath the image.
Selected formats use a compact 6-pixel gap between card rims horizontally and
vertically; spare viewport width stays after the last column rather than
stretching gaps. Default retains its stable natural-preview row reservation.
A separate
dotted focus frame is not drawn. Filename hints use a compact contrasting,
wrapped tooltip.
The information pane and the context-menu **Photo information** action share
the same authorized metadata groups, formatter and bounded session cache.
Metadata is reused for up to one minute, with at most 32 entries, and is cleared
after relevant mutations or refresh. Rapid selection keeps one metadata reader
and only the latest pending photo; old replies cannot repaint another gallery.
These information reads do not request the full photo. Left and Right in the
lightbox wrap across the whole
album. F or F11 toggles fullscreen. Pointer motion briefly reveals controls
including the music transport for an authorized playlist.
On Windows, NumLock, CapsLock and ScrollLock do not block the shortcut. It also
works without a numeric keypad. Control/Alt shortcuts and text-entry focus keep
their ordinary behavior; other platforms retain their own modifier mapping.
Escape exits fullscreen before closing the lightbox. Closing the lightbox or
pressing Escape restores the tree and grid, including after an image error.
Use the mouse wheel or two-finger scrolling to move through the photo grid.
Repeated scroll/layout signals share one scheduled viewport update. Visible
thumbnails load first, with a bounded adjacent-row buffer that keeps nearby Tk
images ready for a small scroll reversal. Scrolling requests thumbnails only.
The same live session, cache admission and cancellation rules still apply.
The single thumbnail worker passes each completed result to a small bounded
queue and continues its serial batch without waiting for a separate GUI poll
per photo. The session request gate still serializes authenticated transport.
One batch holds at most four thumbnails. GUI slices attempt at most four
attachments and yield after an observed eight-millisecond budget; an attachment
already in progress can exceed that budget. These are initial scheduling
policies, not a measured optimum.
Foreground work and changed viewports interrupt the remaining batch. Ready
results and decoded-memory hits attach in bounded GUI slices, with visible
tiles first, so a warm image does not wait behind another network request.
Verified public disk hits have one separate, persistent disk/decode lane that
cannot issue HTTP requests. Its ready queue holds at most four results, plus
one in-flight decode. A miss returns to the existing serialized network owner;
pending identities prevent duplicate admission. Private Admin cache bytes still
require live server revalidation and cannot use this disk-only shortcut.
The session-shared decoded LRU has a 256 MiB byte cap and a 4,096-entry cap,
using conservative four-bytes-per-pixel accounting. This is a decoded-image
cache limit, not an RSS cap. Visible entries take eviction priority; when full,
speculative overscan is refused rather than displacing recent history.
Expired session/proof data and changed validators cannot authorize a warm hit.
Tk images remain limited to the visible and adjacent-row band. Releasing an
image restores the placeholder; that feedback change is not a speed claim.
Sequential media GETs may reuse one HTTP/1.1 connection and one verifying
SSLContext per session. Both transport serialization gates remain in force.
Only fully consumed, validated, unambiguously framed responses permit reuse.
Server closure, errors, cancellation, renewal and session closure discard the
socket. One stale borrowed socket may reconnect before a response arrives,
within the same deadline; response/body failures and mutations are not replayed.
The initial idle retention is 15 seconds, not a measured hosting optimum.
Copied Photos diagnostics include viewport signals versus applied updates,
Tk image creations/releases, cache hits, retained image counts and the longest
viewport callback. They also separate verified disk hits, received/revalidated
bytes, disk lookup/publication, session-gate wait, credential renewal, media
transport, decoding, queue wait and Tk application. Transport time includes its
own admission, transfer and validation; it is not server response time alone.
Request attempts, new TCP connections, attempted TLS handshakes and socket
reuse are separate counts. SSLContext, DNS, TCP, TLS, request/header wait and
body/validation have separate observations; the encompassing transport total
must not be added to its own component times. Work is counted before GUI
admission, including results later discarded by cancellation or identity fences.
When a network timeout is reported, its safe summary may include one fixed
`transport_step` value: `slot`, `dns`, `connect`, `tls`, `request`, `headers` or
`body`. This identifies the operation active when the timeout was observed; it
does not diagnose the remote cause. The value contains no issuer URL, headers,
credentials, response body or exception text.
Cancelled completed reads and discarded disk results have distinct counters;
these dispositions never imply that their earlier I/O did not happen.
These are cumulative local observations, not an FPS benchmark. Compare cold
and warm browsing separately, using the same gallery, window size and runtime.
The same gestures and + and − zoom in either lightbox mode. Press 0 to reset
the view and drag to pan. When the server permits a
photo's GPS location, its anchored pin offers **Open in OpenStreetMap**, which
opens the system browser. The lightbox prepares the previous and next photos
in bounded memory while open, including at the wrap points. Closing it clears
queued detail prefetch; an already running bounded request may finish.
By default, thumbnails trim detected black bars and show the entire remaining
scene at its own aspect ratio. Seven visible shape buttons in the album toolbar
apply **Default**, **16:9**, **21:9**, **4:3**, **1:1**, **4:5** or **9:16**
immediately. Each rectangle illustrates its ratio; a quiet accent marks the
active choice. Explicit ratios center-crop the grid preview; originals
and the lightbox keep their existing presentation. Choices are stored locally
per gallery and verified site/account, independently of website settings and
upload configuration. There is no Save step. A small **!** reports a local
save failure; the chosen view remains applied and its tooltip explains retry.
Changing the format reuses retained previews without requesting their media
again. The default preserves the existing natural-preview grid.
In Qt, a rotating refresh arrow marks each visible thumbnail being read or
decoded. Cards awaiting a request show the static placeholder. The visible
rows determine the work window at the current aspect ratio, including when
dragging the scrollbar on a wide display.
The compact arrow immediately before the aspect-ratio controls switches
between oldest and newest upload records first. This is a persistent local
rule for each verified site/account/gallery, independent of its card format.
Every refresh applies it again: a newly uploaded photo appears at the beginning
in newest-first mode. The grid, lightbox and slideshow share that order. No
ordering preference is sent to the website. Newest-first first reads the full
metadata sequence through the existing read-only API (up to 100,000 photos),
then pages it locally; it does not preload images. Large catalogues can therefore
take longer to open. HTTP 429 retains the validated metadata cursor so Retry
can continue across a quota window without starting the scan again.
Cancellation or an incomplete catalogue never reports a
partial reversal as a complete ordered view. A local **!** means the rule is
applied for this session but its disk save failed.

Photos retains a separate current-session cache of complete ordering metadata
only (up to four galleries and 10,000 rows total). Its 60-second freshness
starts when a complete fetch begins. Reopening can show the cached order
immediately while the normal full refresh runs. Metadata does not grant or renew
binary-media proof; proof identities and TTLs remain unchanged, and the cache
contains no image bytes or decoded-image pool. RAM thumbnail lookup runs before
background proof refresh; a pending disk read does not block a RAM hit, and a
late binary response cannot replace the currently matching image. A RAM miss, including an evicted or expired entry needing proof, still waits for catalogue reconciliation before disk or network fallback. Session
renewal, workspace close and HTTP 401/403/404 clear the metadata cache. An
interrupted refresh may retain an older unexpired complete snapshot. A cold
newest-first open without a complete current-session snapshot still needs the
full ascending API read: the server has no reverse cursor and the disk tree
cache lacks photo IDs/titles. The cold-open delay is not claimed fixed. For a timeout while awaiting response headers on the read with phase `media` and route `app_linking_media`, with no HTTP status, the validated prefix and cursor are retained. One full refresh invocation permits at most one automatic retry, and only when the prior physical completion event is absent or set. If it is unset, the refresh returns the existing error without waiting or scheduling another attempt, preserving the safe cursor for manual Retry. The retry uses the existing per-request timeout; neither that limit nor metadata freshness is extended. Cancellation, authorization failure, or a malformed response discards partial state. HTTP 429 continues through its existing quota/Retry-After path. A cold open still requires the complete ordered scan.

Both Legacy Tk gallery-menu triggers share compact Information & access,
Local cache, Edit & tools and Create categories. **Gallery information** keeps inventory,
dates and thumbnail-quality summaries read-only. Its visibility action reuses
the existing fresh-revision Public / Private / Unpublished selector. NSFW Guard
saves directly to the online gallery under separately approved metadata
authority. Listed is effective only for Public galleries. **Hide from public
listings** is available only while Public and saves the inverse listing override
online. Private/Unpublished always show Listed off; returning to Public restores
the saved override. Hiding from lists does not itself block direct links.

Click the gallery title or its pencil to edit its name; use the description
pencil in Gallery information for multiline text. WinApp reads complete current
server text and its edit revision before opening either editor. Confirm with
Save (Enter for a title, Control+Enter for a description), or cancel with Escape
or Cancel. Saving obtains a fresh revision and changes only that field. WinApp
automatically reads back an uncertain reply. A confirmed revision conflict can
retry the same field once; a lost reply can retry only if the complete baseline
and revision remain unchanged. A changed unknown outcome never licenses replay.
An unresolved draft stays editable with inline feedback and no reload button.
Confirmed server titles close the editor and update the tree and
heading. A title save derives the physical directory leaf with the server's
existing sanitizer and moves the complete subtree. Gallery/image IDs remain
stable; descendant paths, hierarchy metadata and available public paths follow
the move. Occupied destinations are refused. Grant/revision checks remain locked
through the directory/database transition. A confirmed DB rollback restores the
old directory; an ambiguous commit or failed post-commit sidecar stays unconfirmed
and is reconciled through an authorized read before any further conditional
write. The tree refreshes after confirmation. Repeated A/B/A/B title edits are
serialized by the context worker without blocking the native event loop.
Qt accepts a title edit while a healthy linked Watcher is recording. The same
gallery ID continues to own the queue and flight. Rename and upload requests
share the linked transport and the server's gallery writer lease.

Capture progress offers **Continue** and **Interrupt** as applicable. The app
may reverify the original saved connection after a Finish error. If access is
unavailable, the queue stays paused with its originals, reports, receipts and
uncertain-upload evidence. Continue can use an existing API-key profile
without browser linking. A live request keeps its transport lease until it
ends. Finish drains the exact photo queue and waits for the recorder only when
its path matches a report-enabled, non-abandoned plan. Photo-only and abandoned
plans complete without parsing telemetry. Finish stops UTC separately; a native
UTC read that is already retiring has no photo or report write authority and
does not hold that drain. Exit and update still
observe the actual UTC owner. Independent PDF operations keep their own controls.
Qt Import upload admission follows the live photo worker, a pending capture
mutation, finalizer or credential cleanup. A flight recorder or UTC reader by
itself does not hold that gate; broader capture ownership still protects exit
and report actions.

Metadata edits require a server advertising **gallery:edit** and a new browser
approval; an old read, visibility or deletion grant gains no new permission.
The app offers that approval from the pencil action when needed. Descriptions
retain their complete database TEXT value (up to 65,535 UTF-8 bytes); the shorter
read-only information preview is never used as the edit baseline. Existing
visibility consent remains separate. These changes require matching deployed
server/client code and installed-account acceptance; source CI does not prove
that deployment or upgrade.

Photo and thumbnail downloads have a separate five-minute
quota of 600 requests per IP and 3,600 globally. If the server returns HTTP 429, Photos
shows the limit and pauses speculative requests until **Retry**.
**Fit by content** crops
detected black bands in windowed and fullscreen views. **Show original frame**
brings the bands back. Both modes fit the whole resulting frame within the
available area at its original aspect ratio. The grid reflows when the number
of columns changes. Escape dismisses the open location panel or image menu
first, then exits fullscreen while keeping the photo open. In the regular
Lightbox, Escape returns to the grid. In Qt, the image context menu also offers
photo information for an authorized linked image and the slideshow command.
The lightbox updates a preview during a window resize and
refines it after the resize settles. On macOS 15 or later, WinApp can display
HDR detail and fullscreen photos when the selected image retains HDR data,
the display supports extended dynamic range, and the Python environment has
PyObjC and a Tk build with the AppKit window bridge. Tk 9 was exercised.
Pillow/Tk provides 8-bit SDR on other configurations, including Windows.
Thumbnails use SDR.

JPEG/MPO details larger than the display bound request a reduced decoder
raster before allocating RGB pixels, including ordinary camera photos below
the 36-million-pixel ceiling. Decoder-supported scaling reduces work when
possible. The same pixel guard is checked before conversion, and output stays
within 2,048 by 1,536 pixels. The 16-MiB transfer limit and Pillow's own image
protection remain active. If a detail still exceeds the pixel budget, WinApp
can request its existing authorized thumbnail once as a limited preview. This
uses the current media endpoint on older webs too; failed authorization,
cancellation, throttling or corrupt content do not use that fallback. The
original photo is unchanged, and a remaining refusal includes a safe cause.
These paths are shared by Windows and macOS. A green preload indicator means
verified encoded files, not a gallery of decoded images or Tk textures. Returning
to an album still obtains current authorized metadata, then reuses the bounded
thumbnail memory/disk paths. Detail display still decodes cached bodies;
stale or missing Admin reuse proof follows the normal server path. Fullscreen HDR
may additionally use the existing native renderer. Installed MacBook latency
requires a separately agreed measurement.

If a conditional photo read returns HTTP 304 without the required cache
metadata, WinApp makes one new authorized read without the validator. It does
not display stale bytes on the strength of the rejected response. The fresh
response must pass the normal policy, size and content checks; cancellation,
authorization errors, throttling and content encoding do not enter this retry.

The per-user disk cache stores opted-in bytes with verified content digests.
Ordinary thumbnails use their own `photo-cache/thumbnails` area, capped at
4 GiB by default or 262,144 entries. The labelled storage control sits directly
in the shared header near the update controls, available on every tab. Its contrast
and explicit text identify thumbnails without relying on a background-coloured
icon. It opens shared per-user settings with 1/2/4/8/16/32/64 GiB choices.
All profiles use the same persisted quota. Full/detail photos and audio keep the separate
1 GiB or 4,096-entry main pool. Each pool evicts its own least recently accessed
entries; large photo/audio downloads cannot displace ordinary thumbnails.
Both share the existing lock, gallery retention and account-specific private
preload settings. Pinned thumbnails and details stay outside ordinary quotas.
Unpinning first checks that every converted item fits its destination pool and
verifies all copies before deleting retained files. Failure keeps the existing
retention recovery state. Older cached thumbnails migrate lazily by their exact
rendition key, without refreshing their validation age.
A SQLite index beside the pool maintains physical file count/bytes and indexed
eviction order under the existing process/file lock. Ordinary writes update
totals by delta instead of scanning/statting/sorting the whole pool per write.
A durable dirty marker precedes replacement/eviction; restart, incomplete work
or a changed directory generation requires bounded cancelable metadata
reconciliation on a worker before further quota admission. Existing media and
legacy migration remain intact. The index is accounting, never authorization
or content-integrity evidence. Corrupt/unreadable accounting yields unavailable
storage and refuses ordinary publication. Arbitrary external in-place edits
are unsupported; cooperating writers use atomic replacement and the shared
lock. Lowering the quota preserves data until bounded eviction on later
admissions; a failed admission can remain partial.
An activity ring marks the initial accounting wait. The shared-header
**Thumbnails** indicator and the **Photo storage** control use the compact
Watcher-pill treatment: icons, short counts and simple bars, without long
labels. Storage details remain on demand below the header control, aligned to
the right edge of the visible main-window client area. Resizing the window or
changing the displayed values repositions the whole panel and its final values
inside that area, independently of the Photos workspace's requested width.
The widget refreshes
coalesced snapshots off Tk, including other-process writes,
pin/unpin and recovery. The main thumbnail count and bytes include ordinary
and typed retained thumbnail files, with matching scope. The anchored detail
separates ordinary used/limit, which includes only ordinary files and headers.
**Keep preloaded** has its own retained count/bytes, outside that
quota, with separate thumbnail and other-media counts in the anchored detail.
Other media includes photos, audio and older untyped thumbnail files.
Browsing/cache events and preload progress request a fresh observation through
the same single worker. Ordinary indexed totals can appear before retained/RAM
accounting finishes; partial observations preserve already known retained data.
An unchanged ordinary number does not imply that kept galleries are missing.
Retained accounting initially scans bounded safe metadata off Tk, then reuses
per-gallery totals until directory generations change. It never reads or hashes
bodies for the widget and never holds image-read locks during a walk.
Used/limit uses KiB/MiB/GiB. Loading/unavailable never means measured zero or
authorized offline coverage. RAM is explicitly current-process resident memory:
Windows working set or macOS RSS, excluding children. VRAM stays unavailable; no GPU/game
memory is attributed to the uploader. Selecting a quota saves it immediately;
no Save button or confirmation is required. A save failure keeps the previous
value and reports the error inline. Accounting scopes do not change. Decoded thumbnail limits are 256 MiB and 4,096 entries per Photos session.
Retained reads skip duplicate-cleanup locking when the exact ordinary candidate
does not exist. Existing candidates still receive the full locked checks.
A bounded decoded
thumbnail cache accelerates return visits during the current session. A
current catalogue validator lets WinApp read matching disk thumbnails before
making a binary request. Older servers use photo freshness and authorized
conditional requests. An authorized
current playlist can reuse a cached track with the same SHA-256, size and media
type. Servers returning `no-store` supply media for the current view or
playback. Administrator-only media uses this transient path by default.

Play opens the slideshow in fullscreen. It loops through the full album,
using the authorized server interval when enabled or a five-second default.
The authorized configured soundtrack starts with the presentation. Music
controls can play or pause and choose the previous or next track. Playback
reads a local file and prepares the next track while the current one plays.

Open a gallery or photo's contextual panel with right-click or Control-click
on macOS. Click elsewhere or press Escape to close it. The eye action changes
stored visibility when separately approved. Admin Information shows the
gallery's direct inventory and settings, or the photo's indexed format,
size, dimensions, capture settings and EXIF. Location appears when the
gallery's map policy permits it. JPEG and WebP quality describe the server's
current settings for generated thumbnails. The gallery card also shows its
current local cache coverage. A dotted circle marks unchecked coverage. The
cloud marks online photos, the half circle marks a partial cache, and the
filled circle marks an album with all authorized photo renditions on disk.
The tree and heading update automatically from already loaded photo metadata
and local cache headers. A partial catalogue never claims that an entire
gallery is cached. The heading's cache icon opens the same gallery menu and
explains the symbols on hover.

Windows clips every shared `GlassCard` to its rounded boundary by default,
including Watcher/storage metrics and cards nested on a lighter panel, so the
opaque material's dark outer matte does not cover the content behind its
corners. Resize and dismissal retain the same inline panel. When native
shaping is unavailable, a flat opaque themed surface keeps the controls
readable. The design contract forbids rectangular dark corner blocks on every
rounded surface. Native tests compare all four actual screenshot corners with
the parent on App/Card backgrounds and after resize, alongside region/fallback
checks. No transparent image pixels or operating-system appearance changes
are required.

All action buttons use `ui_theme.Button`; `SmoothIconButton` derives from it.
Both buttons and cards inherit `_RoundedSurface`, which owns clipping, resize
tracking and GDI cleanup once. Native child dialogs use `Dialog`; in-window
dialogs use `OverlayPanel` or `EmbeddedWindow -> DialogSurface -> GlassCard`.
Ranges use `Slider`
and the central `TScale` styles. Selected and placeholder gallery tiles inherit
`LinkedPhoto.TButton`, overriding only state or placeholder typography.
Every ttk style definition lives in `ui_theme.py`. Consumers choose registered
semantic variants and supply behavior/layout. Unknown button skins and custom
slider skins are rejected. The portable library guard refuses raw constructors,
raw derived components and external style mutations; native tests verify actual
inheritance, enabled/disabled behavior, fallback and corner pixels on both
surfaces. Operating-system file/message dialogs keep native appearance.
Unboxed actions and sliders derive their backing from the actual parent surface,
even when a caller supplies an App icon role on a Card. Ranges use a thin line
and round thumb while retaining native input. `MetricCard` shares padding and a
compact Stop action between the equally short Watcher and cache badges.
Icon size inherits a central style token rather than a component-name test;
Watcher and cache share the same metric artwork dimensions.
Gallery tiles on the exact Card matte use their existing opaque material without
reshaping every thumbnail HWND; other parent surfaces still receive clipping.
Both compositions are covered by corner pixels in the native component catalog.

**Preload gallery** reads the selected gallery's direct photos in the
background, including thumbnails and lightbox renditions. Subgalleries are
separate targets. Progress reports photo counts and supports cancellation.
In Qt, hover over a gallery-tree status icon to see its cache state and any
pin or Watcher marker, including a target in a collapsed branch.
Existing verified local bodies are reused. A bounded server `Retry-After`
pauses the job with a cancelable countdown; exhausted retries leave an explicit
retry-later message. Retry continues from available cached bytes.
**Keep preloaded** also retains the successfully prepared entries in a
separate hashed gallery area. They survive ordinary eviction and restarts and
consume neither the ordinary entry count nor its byte quota. Disabling this
preference returns that gallery to ordinary LRU policy, which can evict excess
entries. Cancelling an unfinished preload keeps its completed entries and pin
preference; it does not mark the whole gallery complete.
Viewed Admin thumbnails are cached automatically when the server advertises
the verified media capability and accepts that rendition for caching. They use
the shared thumbnail quota and the verified account namespace. Without that
account's saved preload intent, an unrelated gallery pin cannot move them into
retained storage outside the quota. Explicit preload can additionally retain
full private or draft photos on a supporting server. The gallery,
its complete ancestry and each photo must be verified as non-NSFW. The saved
opt-in and private entries are separated by installation, verified account and
gallery. A fresh authorized catalogue proof can reuse exact matching thumbnail
bytes from that account's cache and decoded LRU without another binary request.
The original observation is valid for at most 60 seconds and is tied to the
current session generation. A full photo displayed from an explicitly
downloaded preload may reuse its hash-verified file while the live catalogue
proof still matches the issuer, verified account, gallery and photo. The full
file's original HTTP response age does not limit this viewer-only snapshot path.
If its proof expires, WinApp refreshes the small metadata page for that photo
group before reuse; it does not fetch the full binary again. Missing or corrupt
files use the normal server read. Authentication, account changes, cancellation,
known refusal and saved-intent opt-out still block reuse. Normal HTTP reads and
explicit preload keep the 60-second body-freshness policy and authorized 200/304
revalidation; the snapshot option is disabled by default outside full viewer
reads. The thumbnail validator never substitutes for the full-image digest.
Same-view prepared details retain their existing 15-second bound. Remote changes
made after the latest page are observed on the next authenticated read, not
immediately during that bounded reuse interval. Full restricted browsing
without saved intent, older servers, NSFW media and other `no-store` responses
remain transient. This uses the existing linking API and grant; it adds no web
capability, offline access or server API change.
A newer authenticated page may confirm the same photo and strong
thumbnail validator while the mounted viewer still holds an older descriptor.
Reuse then uses the actual newer ledger timestamp and epoch; the old descriptor
cannot create or extend authority. Missing, changed or stale ledger rows still
require the server path. This also covers metadata reads performed by background
cache checks and preload workers.
Preloading uses current gallery permissions and never grants offline or
expired-link access. Zero stored photos are reported as unavailable for
preload, with a safe reason, rather than as a partly successful download.
One explicit preload accepts up to 100,000 direct photos as a bounded work
operation; this is separate from the ordinary cache quota.

**Edit gallery** opens the selected gallery in the system browser with the
web Admin editor in its right-side panel. The browser uses its own Admin
login; WinApp credentials are never included in the URL. Older web servers
open their ordinary full-page editor instead.
In Qt, the tree, folder cards and the gallery heading share a menu with icons
and short section headings. **Add subgallery** and **View online gallery** are
the first two actions. Watcher, local cache and editing actions follow in their
own sections. **View online gallery** opens the gallery from that menu in the
default browser. The server uses the browser's Admin session to resolve the
gallery's current address. Older servers open their standard gallery editor.
The add button in the tree toolbar creates a gallery at the site's root.
Use the add button beside the selected gallery's title, a gallery's context
menu or blank photo space to create a subgallery. Each form opens inline.
The first gallery on an empty site opens as soon as the server confirms it.
The tree restores expanded and collapsed branches for each linked site and
account. Use the circular arrow beside the album title to refresh its photos.
While an Admin album is visible, WinApp checks its indexed revision about
every 30 seconds and refreshes when it changes. The current scroll position
and unchanged thumbnail data are retained. Older servers support manual
refresh.

Select photos using the grid controls above or the photo context menu.
Open the context menu to delete one photo or the
selection using the current Admin Photos link. Confirm each batch of up to
64 photos in WinApp. Deletion uses the same permanent file and index
operation as web Admin. If
the server response is interrupted, refresh and review the album before
confirming another deletion.

Admin album counts and bytes describe direct indexed original photo files.
Earlier listing grants show how many photos the current grant can see.
Older servers may require the legacy `media:read` permission or lack the
media route. Current installed Windows click-through and playback acceptance
require separate evidence.

With upload permission, use **Use this gallery for Watcher** from a gallery
context or the Watcher rail menu while Photos is open. WinApp verifies the
exact gallery and uses the existing Watcher folder, local thumbnail pipeline
and finish controls. Photos remains selected; choosing this action does not
switch to Watcher. A small icon display in the shared header shows Watcher
state, the observed accepted-photo count beside a stack-of-photos icon, and
the last scan time beside a clock. A dash means the value has not yet been
observed. Hover for the full gallery, state and queue explanation; no long
status sentence occupies the header. The display sits immediately left of
**Thumbnails**. Its compact **Stop** icon uses the existing safe drain and
report/finalization action, so ordinary capture needs no visit to Watcher.
The Watcher tab remains available through the rail,
with its full controls and preparation/refusal details.
A gallery confirmed by creation or a recovered creation-status response
can use this action immediately, without reloading Photos. A display-only cached
row still needs live confirmation. If the gallery, connection or upload access
changes while its menu is open, Photos keeps an explanation in the anchored
panel and asks you to reconnect or refresh before reopening the action.
Before activating the destination, WinApp checks its accepted import
work against the local upload history. A large existing Watcher history can
be read within the same 256 MiB bound used for state updates. Unverifiable
history or unfinished work for another destination still blocks a change.
The red REC indicator shows active capture. The Watcher rail, header, tray,
Photos tree and cache markers share one pulse state while capture is active.
A small filled red light marks the exact upload gallery in the Photos tree and
at its heading. A hollow light marks a collapsed branch that hides that gallery.
The SimBrief control above the photos is described under
[Optional SimBrief and route maps](#optional-simbrief-and-route-maps-060).
Finish a game to drain its screenshots, or finish a flight to save its
available reports locally. Finishing revokes the temporary capture key and
leaves the website linked. This action requires the server's temporary
Watcher key migration.

To create a root or child gallery in Photos, enter its name and choose
**Create gallery**. The application takes over a confirmed result automatically;
there is no mandatory Done, Continue, Check again or Manage link step. The new
row is immediately usable. A failed request keeps the editable name in the
same anchored form with the ordinary Create action.

Creation evidence is bound to the exact HTTPS issuer, verified Admin account,
normalized title and direct parent. A previous request for another gallery or
account does not block this draft or supply authority for it. Existing matching
legacy evidence is reused in place with its original operation key; unrelated
old evidence is retained. All journal writes still share the profile lease.
When a write reply is lost, the application checks the original key once.
Submitting that same draft again checks its status and, if still unknown,
attempts one same-key resume with the original inputs. It never replaces an
uncertain key with a fresh key. The server still refuses real pending or
reconciliation claims and unsafe or occupied storage. Deduplication needs the
original server ledger; restoring an older database can remove its history.

Gallery creation requires separate `galleries:create` browser consent and
verified server scope storage. Cancelling the form before dispatch prevents
the write; a dispatched request retains its recovery evidence. A confirmed
Photos receipt is consumed locally without asking the user to acknowledge it.
If the context closed or the connection changed before the result returned,
the receipt stays available to recover that same draft.
If cleanup fails, the confirmed gallery remains usable and exact evidence is
retained for recovery. Invalid local records are not deleted automatically.

In Qt, after Watcher stops, Photos can create root galleries and subgalleries
through the current approval while closure of the temporary Watcher key awaits
retry. Choose **Retry** on the Watcher page to finish closing access.

Advanced management still exposes read-only **Check create status** and
explicit **Resume original creation** / **Close unresolved creation** for
legacy profile-wide requests. Resume requires review of the original title
and parent and keeps the same key, issuer and Admin account. Closure requires
explicit review, and removes local evidence only after the server confirms
durable closure of the original key. The server refuses to close a pending
claim. A lost closure reply can be checked by repeating that original action.
Closure does not prove that a worker stopped or that no gallery/files exist;
inspect the original work and storage before using these recovery tools.

Management may retain a completed result for **Use created gallery** or optional
**Dismiss result**; neither is a prerequisite for another Create action.
Selecting it for Watcher and Import independently rechecks the original receipt,
live account and exact gallery under the shared lease before target publication.
This requires separately approved upload permission and an admitted local
profile. A renamed, moved, deleted or unverifiable gallery/directory/sidecar
cannot provide current upload authority and never starts replacement creation.
Validation checks current safe files rather than their original inode.
The server source refuses occupied paths, catalog drift and catalogs larger
than 10,000 rows including the proposed gallery. Slug search checks at most
128 candidates; these limits do not bound elapsed time. A local file flush
does not prove recovery after power loss.
The disposable HTTPS/database run exercised receipt recovery and upload to the
created child. Native Windows mode/receipt tests cover selection and restart.
Installed Windows click-through remains separate.

With upload permission, select an existing gallery and choose **Use for
uploads**. WinApp verifies the account and gallery on the server before
storing the choice separately from the saved API key. For retained Watcher work,
**Continue** verifies and restores that exact gallery when the original account
has live upload approval. Use the gear beside **Upload gallery**, then **Use
saved API key**, to select the saved key explicitly. Newly recorded linked
flight reports are automatically attached to that gallery after its photographs
drain.
Each edition requires an exact checksum receipt before completion; errors
retain local PDFs and pending delivery for Retry. The server must support
delegated report delivery. Older servers fail visibly rather than silently
claiming delivery. Existing explicitly local/finished records stay local.
Independent saved-PDF upload and AI still use the legacy mode.

Linked uploads use a target-specific history and an exclusive local lease.
Use an unredirected profile on a fixed local Windows drive or an
owner-controlled local volume when running WinApp from source on macOS.
Close older WinApp versions that use the same profile. macOS keeps the second
copy of the non-secret selection in a private profile file under a native
workspace lock. A new session after restart requires fresh approval.
An uncertain upload blocks further transfers to that target; review the
server and source files before resolving it. The operating system releases
the current build's native lock when its process exits, so **Retry** can
reopen the same target. An older lock has no verified native owner. Close
all uploaders and review the gallery and sources before archiving that
specific lock. Keep the upload history and any pending transfer evidence.
Watcher source deletion on Windows follows the saved Watcher preference,
including linked captures. Manual import sources and ZIPs are retained. Durability
after a power failure and behavior on non-local filesystems remain unverified.

For exactly one uncertain linked upload, **Check uncertain upload** asks for
the file size in bytes, up to 64 MiB, and checks the stored hash once against the selected
gallery. It does not open the saved local path. A match reports observed bytes,
not confirmation of the original upload or its database registration;
unknown does not prove absence. Both outcomes leave the upload unresolved and
do not delete files, clear the history or retry the upload. Older servers may
not support this optional check.

After stopping the Watcher or Import, inspect the gallery and its original
source. The optional hash check only observes bytes. Select **Review retained
upload…** for the same gallery; the confirmation defaults to **No**. Review
preserves the uncertainty marker, original and ZIP. The same source path or
bytes stay blocked after restart, while other eligible sources can continue in
that gallery. A pending import retains its original target binding.
Qt Review keeps the full decision blocker in its details and uses a separate
short caption while the remote gallery comparison waits for the active upload.

For a durable Watcher FIFO, use **Continue** in Watcher:
the older history-only review does not advance `watch-drain.json`. Its explicit
skip decision retains that uncertainty while resolving only the displayed
queue generation. An inventory observation still cannot acknowledge it.

Linking requests have a 12-second total deadline; an unresponsive system DNS
resolver may still occupy the single transport slot until it returns. Uploads
have a separate size-based deadline. A partially sent request has an uncertain
outcome and is never automatically retried.

All direct linking and media requests identify this client with a truthful
`PHPGalleryUploader` User-Agent. Hosting protection can reject a request without
that header before PHP Gallery receives it. The link dialog, ordinary log and
copied diagnostics distinguish a rejected HTTP response from a server that
explicitly reports linking unavailable. The last linking failure remains in
the diagnostic snapshot even when later upload or simulator events arrive.
Diagnostics contain fixed stage/reason identifiers, HTTP status and a
JSON/HTML/other response classification without hosting-specific exceptions or
copying response bodies or raw headers. Credentials, callback codes,
request handles and raw exception text are excluded.

Use the public website address for linking, including its public subdirectory
when applicable. Internal hosting directories are not part of that address.
On servers with internal path rewriting, PHP Gallery 1.0.1 validates the public
request path against its configured website URL and keeps browser approval
and login returns on that same public mount. Earlier servers can report
linking unavailable in that environment even when classic API upload works.

The separate Windows HTTPS remembrance option uses the legacy offline scope
when offered. That approval expires after 30 days or seven days of inactivity,
whichever comes first. The saved binding identifies the exact issuer, Admin
account and approved scope. The `pgu_` upload key is independent.
If initial linking or secure storage fails after the browser approved it, the
server grant may still exist. Review it through **Manage gallery links**.

On startup, WinApp can restore the previously approved saved link.
**Reconnect saved link** in **Manage link…** can also start restoration.
The client rotates the refresh credential once, checks the current server
identity and scope, and saves the replacement before using the access token.
A cross-process lock and pending marker protect rotation. If the same verified
server explicitly rejects an expired or revoked rolling credential, WinApp
discards that saved credential. Choose **Connect website** to approve a new link
in the browser. Startup leaves browser approval to you. An uncertain response
or storage failure after renewal starts blocks reuse of the old credential.
When completed transport evidence proves that the token request never began,
WinApp verifies the original credential and marker, clears only that unused
fence, and leaves the saved link available for another attempt. A request that
may have reached the server remains fenced and is never replayed. This
pre-dispatch network failure is shown as a passive retry condition; it does not
request new consent. The live session also remains renewable, so a later
authorized operation can retry with the same account and scope.
Use the saved-link recovery controls or request fresh consent for the exact
binding. If native storage is inaccessible before renewal starts, **Connect
website** can use a temporary browser approval while keeping the saved link.
**Unlink** also works when the live session has expired. Local cleanup does not
wait for remote revocation; the old server grant can be reviewed separately
in **Manage gallery links**. Pending originals and destination history remain. Forgetting removes the local binding and credential only; it
does not revoke the server grant, and an active session may continue. Use
**Manage gallery links** for server-side revocation. The secure-storage and
crash-recovery paths have not been qualified on real Windows or after power
loss; the feature remains experimental.

Rolling links keep separate saved bindings for each exact issuer. To replace
the saved account for an issuer, resolve pending work and forget its local
link first. The legacy Windows HTTPS option keeps one shared binding. Local
forgetting leaves the server grant available for separate revocation and
does not affect the saved API key.

Use **Disconnect website** for the current session, or **Manage gallery links**
to open the gallery's owner list and revoke stored grants.
The gallery lists grants associated with the same administrator, including
their original issuers; it warns if its bounded list is incomplete. Approved
codes not yet exchanged are absent from the list and remain valid for at most
120 seconds. A failed or interrupted exchange can leave a grant on the server,
so check the list if its result is uncertain. Revoking a grant does not cancel
other pending attempts. Saved API-key uploads remain independently available
when the user explicitly selects that mode.

### API key insertion and replacement

API-key setup is available from the top connection control, from
**Settings > Connection**, and from the tray menu. The compact dialog keeps
edits
temporary until **Save** or **Save & Test** is pressed. Closing the dialog
cannot
replace a working saved key accidentally. The key is masked by default,
generated
in PHP Gallery Admin, and gallery-scoped; the Windows app does not ask for or
store an Admin password.

If the Settings URL/key fields differ from the saved connection, the app marks
them as unsaved. Upload work may use explicitly saved settings, and API-key
revocation is blocked until the connection fields are saved or restored.

### Connection test

**Test connection** sends a minimal authenticated `inventory` request with no
media files. It verifies endpoint reachability and API-key authorization without
uploading an image.

The API key is masked by default. Reveal and Copy require explicit button
presses. Redacted diagnostics never include the raw key.

### Revoke API key

**Revoke API key...** is available in the connection dialog, **Settings >
Connection**, and the tray menu. Revocation uses the existing saved key to
authenticate an `action=revoke` JSON request through the same upload API used by
connection/inventory operations, so no Admin credential or token ID is required
in the Windows app. If the canonical `index.php?page=upload_automation_upload`
endpoint is rejected by the hosting layer with a non-JSON HTTP 404, revocation
may retry the corresponding `/api/upload` alias as a compatibility fallback. A
gateway 502/503/504 is treated as an ambiguous upstream failure: the client
waits briefly and retries exactly once. If that retry reports that the key is
already invalid/revoked, the desired server state is accepted as confirmed.
Otherwise the local key is retained and the app reports that server revocation
could not be confirmed.

Revoke remains available while authenticated work is active. Choosing it starts
the shared Stop flow: the watcher, its owned UTC synchronizer and flight
recorder
stop, accepted photographs and reports finish, and Revoke additionally stops
other authenticated producers before requesting server-side key revocation.
Accepted manual imports are allowed to finish; other requests must settle before
the revocation call. The UI shows active work and the current phase.

Before the request, WinApp takes the profile-wide upload lease and pairs a strict
read of accepted Import target bindings with the complete job history. It
releases the accepted-work ledger lock before network I/O and keeps the upload
lease through the request. Unfinished jobs bound to the saved key or to a
different legacy endpoint fingerprint block revocation because endpoint aliases
can share one key. Unbound jobs with dispatch evidence, orphaned bindings and
unverifiable history also block. Unbound preflight-only previews and jobs with
verified terminal receipts do not. Resolve the affected work in Import Activity
and retry. Local key removal for **Abandon flight** uses the same profile lease
and evidence check. These local leases coordinate cooperating WinApp processes
using the same profile; they do not prove ownership on another computer.

Unsaved URL/API-key edits must be saved or reverted before revocation. The
request runs off the Tkinter UI thread. Revoke clears the local API key only
after
the gallery confirms server-side revocation; if the request fails, the key is
retained for retry. Closing is blocked while the server response is pending, so
a server-revoked key cannot remain silently stored locally.

Revocation is permanent for that key. To reconnect afterwards, generate a new
gallery-scoped upload automation key in PHP Gallery Admin and insert it with
**Set / replace API key...**.

## Import workflow

The Import tab uses one preflight and queue model for all manual sources.

### Choose files

Select one or more files. Supported image suffixes are discovered, unsupported
selections are reported, and content hashes are compared with local history and,
when a connection is configured, the remote gallery inventory.

### Choose folder

Select a folder. The default is non-recursive. Enable **Include subfolders when
importing a folder** only when recursion is intended.

### Choose ZIP archive

ZIP mode accepts `.zip` only. The archive is inspected and supported media is
extracted to a per-job staging directory under the app data folder.

ZIP preflight rejects or bounds:

- absolute archive paths;
- Windows drive-letter paths;
- `..` parent traversal;
- NUL bytes;
- symbolic-link entries;
- reparse-point-like entries exposed by ZIP metadata;
- archive entry count;
- total uncompressed size;
- individual uncompressed file size;
- suspicious compression ratios.

Unsupported archive entries are not extracted. Supported entries are staged with
collision-safe local names while the original archive-relative name is retained
for diagnostics.

The original ZIP is retained for manual verification, including after legacy
API-key upload confirmation. An older saved deletion preference does not delete
the archive. A stale or unverified prior import needs a new preflight before
its duplicate decisions can be reused.

Original ZIPs and extracted staging directories are retained regardless of age
or upload confirmation for manual review. The legacy age-based staging cleanup
entry point is disabled because age and visible job IDs do not prove that
accepted history was never lost or rolled back.

## Preflight

Selecting a source never starts an upload. Preflight performs discovery, safe
ZIP staging when applicable, hashing, duplicate checks, and local media
capability checks in a background thread.

The review shows:

- supported files found;
- files ready to upload;
- local and remote duplicate candidates;
- estimated accepted bytes;
- unsupported entries grouped by reason/extension;
- unsafe ZIP entries rejected;
- thumbnail mode;
- HEIC/HEIF/DNG local capability;
- target gallery label;
- source deletion policy;
- warnings such as a temporarily unavailable remote duplicate check.

Press **Start import** only after reviewing the summary.

## Durable import jobs

Manual imports use explicit item states stored in `upload_state.json`:

```text
discovered
validating
staged
hashing
queued
uploading
confirmed
skipped_duplicate
skipped_unsupported
failed_retryable
failed_permanent
cancelled
```

Each item stores a stable item id, local/staged path, source label, size,
SHA-256 when known, attempt count, result/error, last update time, local decoder
capability, and a small safe subset of server result data.

Each job stores its source, target gallery label, accepted items, skipped count,
byte totals, timestamps, ZIP staging ownership, and optional source-ZIP deletion
policy.

### Pause and resume

**Pause** stops submission of new work. HTTP requests already in flight are
allowed to complete. A prepared item that has yet to reach dispatch stays at
the head. **Resume** continues from that item.

When a temporary failure is safe to retry, the running Import shows the reason
and any known retry time in its status. The same Import continues automatically
when its retry is due. Pause and Cancel remain available during that wait.

### Cancel

**Cancel** requests an orderly stop. In-flight requests may finish. Items that
did not reach a terminal state are persisted as cancelled so they can be
reviewed or explicitly retried.

### Retry failed

**Retry failed** retries locally available failed, cancelled, or
crash-interrupted items. A permanent item can be retried only because the user
explicitly requested it. Confirmed items are not silently resent.

### Restart recovery

If the app finds an unfinished durable job at startup, it offers to open that
job for review. Recovery never auto-starts an upload. Remote inventory remains
authoritative for uncertain transfers.

If a request fails ambiguously after bytes may have reached the server, such as
a 502/503/504, timeout, or dropped connection, the client performs one fresh
remote inventory check before deciding to retry. Explicit client/authentication
failures such as HTTP 401/403 do not trigger a second inventory request. Routine
inventory and preflight are database-only. Only the narrow ambiguous-failure
reconciliation request asks PHP Gallery for the bounded filesystem fallback,
capped to a small candidate set. If the content hash is already present, the
item is confirmed instead of uploaded again.

## Progress and Activity

The Import and Activity views expose:

- confirmed count;
- duplicate/skipped count;
- failed count;
- cancelled count;
- active count;
- bytes confirmed versus total bytes;
- approximate throughput while a job is active;
- approximate remaining time when enough progress exists;
- per-item state;
- per-item attempt count;
- per-item result or error;
- durable previous job history.

The compact footer shows the latest human-readable event and opens **Activity**
when selected. Activity displays a filtered recent-event list and stores bounded
events separately from the rotating log.

## Thumbnail modes

Manual import exposes two normal choices:

### Server creates thumbnails

This is the default and most compatible mode. The original is uploaded and PHP
Gallery creates derivatives through the existing server pipeline.

### This PC creates thumbnails

When Pillow and the local decoder are available, the client creates responsive
JPG/WebP derivatives locally using bounded worker processes and sends them with
the original. Originals and PHP Gallery validation remain authoritative.

If local decoding or local thumbnail generation fails for one item, that item
falls back to server thumbnail generation. One bad HEIC/DNG decoder result does
not abort the batch.

Thumbnail sizes, thumbnail process count, remote inventory refresh interval, and
ZIP limits are under **Settings > Show advanced settings**. Network upload
concurrency is intentionally fixed to one request per gallery. PHP Gallery
serializes mutations for a gallery under a server-side lock, so parallel upload
requests do not increase write throughput and can instead occupy PHP workers
needed by normal gallery pages on shared hosting.

## HEIC, HEIF, and DNG

The Windows uploader distinguishes three concepts:

1. the suffix is accepted for submission to PHP Gallery;
2. this Python/Pillow runtime can locally preview the file;
3. this Python/Pillow runtime can locally create thumbnails for the file.

A file is not rejected solely because the local machine lacks a decoder when it
can still use the server-thumbnail path. Preflight reports HEIC/HEIF/DNG as
local-decoder capable or server-upload-only on this PC.

Per-file decoder failures are isolated and shown as item capability/result
information.

Large RAW/HEIC conversion stacks are not mandatory dependencies.

## Watch folder

Watch-folder behavior keeps the established safety semantics:

- files present when the watcher starts are ignored;
- only files appearing after start are considered;
- recursion is disabled by default and must be explicitly enabled;
- partially copied files wait until size and modification time remain stable for
  the configured period;
- SHA-256 upload history prevents repeated local sends;
- routine remote inventory checks are database-only and prevent re-sending
  indexed content already present on the gallery;
- transient failures use backoff;
- ambiguous gateway/timeout requests are checked against remote inventory before
  retry, while explicit 401/403 failures are not doubled with an immediate
  inventory call;
- when Pillow can decode a watched JPG/PNG/GIF/WebP, responsive thumbnails are
  generated locally and uploaded with the original so PHP does not stay busy
  generating the full derivative set synchronously; unsupported local formats
  continue through the server path;
- server-side validation remains authoritative.

The **Watcher** screen shows the selected folder path, current status, and the
source-deletion warning. **Choose folder…** saves a folder independently of
the gallery connection. Qt keeps the previously saved path visible while its
background save runs and shows the verified path once saved. **Start Watcher** asks for a folder when one is
missing.
The check icon inspects existing files without uploading or changing upload
history. Folder selection, recursion, stability, simulator metadata, and the
saved deletion setting are also in the Watcher gear sheet, where
**Save watcher settings** and **Cancel** apply.
The sheet does not permit edits while watching; it requires a stop first. Saved
changes apply on the next start, while **Cancel**, Escape, and closing the sheet
restore the opening folder and preference values.
Explicit Settings saves in Tk and Qt use their background configuration owner.
The Watcher sheet closes after verified readback. A refused save leaves the draft available
for correction or retry, and Save and Test waits for the saved generation.
The Tk header's API-key editor uses the same save owner. Save & Test uses the
verified saved credentials, and a failed save keeps the editor draft available.
Tk and Qt keep an explicit Exit or Restart while a Settings save or connection
test is the only blocker. The original command rechecks the current owners
before continuing. If Watcher startup is the only blocker, WinApp requests
cancellation and keeps the original Exit or Restart until that startup settles.
During an ordinary **Finish**, WinApp keeps the requested Exit or Restart and
shows which action will follow successful completion. It acts after releasing
the required owners. A failed, cancelled or replaced Finish leaves WinApp open.
If the gallery used temporary access, WinApp stays open until it confirms that
the access was closed. The existing recovery action remains available while
the result is uncertain.
New conflicting work or a newly selected close action takes precedence.
During final shutdown in Legacy Tk, the window stays responsive while required
workers close. WinApp continues the original exit or restart as soon as they
release. A slow shutdown records the remaining owner in the log.
With close-to-tray enabled, closing the window while an ordinary Exit is
waiting withdraws that Exit. WinApp and its available update stay in the tray.
Tk and Qt retry a temporarily unreadable saved Finish for the same gallery. A
uniquely verified session continues under the existing Finish intent. If the
saved queue is still unavailable when WinApp opens, Photos and local history
stay usable while the original request is checked in the background. After the
initial check, WinApp can keep watching for the exact saved queue of an
identified capture. When it verifies the restored queue, the same Finish
continues in the open window. The current page and open Photos session stay in
place. Watcher restores an out-of-order saved
pending list from the verified FIFO when the same pending photos are present.
Before replacing the
journal, it stores and verifies one copy of the exact damaged bytes for
diagnosis. A missing or unreadable journal keeps the original files and cannot
open a new queue. A membership mismatch requires review. Explicitly stopped,
force-finished and ambiguous work stays available for review.

### Watched source deletion

**Delete uploaded photos from this PC** in Watcher settings is enabled by
default for a new or missing setting. An explicitly saved off choice is kept.
On Windows, Watcher deletes a source only after a successful upload response
and durable local acknowledgement. It opens the current file through a native
handle, verifies the captured file identity and sent bytes, and deletes that
same opened file. A replaced, changed, linked, redirected or busy file stays
on disk with a warning. The native handle refuses simultaneous writers and
replacement during this final check.

An inventory match, an uncertain response or a restart never independently
authorizes source deletion. Files present at startup remain excluded. Manual
import sources and ZIPs remain on disk after confirmation. The Watcher deletion
preference applies only to Watcher captures and does not delete files selected
for Import. Other platforms retain watched sources until a native deletion
owner is available.

Start shows an activity indicator while it verifies the destination and reads
the initial folder. REC appears after the initial exclusion boundary is ready.
Stop and Finish open progress with a preparation message and activity before
loading the pending work. Their subsequent phases describe upload drain and
any reports. A busy indicator does not estimate a completion percentage.

Recent Activity history is saved in bounded batches on one background writer
to `upload_state.activity.json`. An older profile's inline `recent_events`
supplies the initial history. Import jobs, accepted work and receipts keep
their existing ledger and can progress during a held Activity write. An
unreadable Activity file is kept for review and the old inline history can
still be shown.
This avoids repeatedly rewriting a large shared history on the UI thread.
Normal shutdown attempts to flush the buffer within its existing deadline.
A storage failure, expired deadline, forced exit or crash can omit the last
buffered Activity rows; a flush failure is logged and the rotating log is
written immediately. Upload acknowledgements and pending-work records
retain their existing synchronous ownership and durability checks.

## Sync UTC time while watching

**Sync UTC time**, beside the Watch folder actions, is off by default. Tk and Qt
share a local preference that can be changed while Watcher and flight recording
are active. Turning it off immediately blocks new UTC writes. An already
admitted SimConnect call may still finish. The status shows stopping until the
worker exits. The app keeps the chosen state and retries a failed save in the
background. The app carries an unconfirmed OFF through its own relaunch and
continues saving it. When storage is available, the verified choice is used on
the next launch. Turning it on again during the same active capture resumes it
automatically after the previous worker exits. The manager keeps the latest
eligible request and retries a refused startup on the existing lifecycle poll.
Stop, Finish, reset, exit and update clear pending native start requests.
Stopping from the window or tray remembers the saved preference. Closing to
the tray keeps watching and synchronization active. A complete shutdown or
update still checks the prior worker's physical lifetime.

In **MSFS 2020 and MSFS 2024**, the separate SimConnect worker checks every
**10 seconds**, comparing `ABSOLUTE TIME` (seconds since
0001-01-01 UTC) with Windows UTC, including the date. Differences of **60
seconds
or less** cause no write. Larger differences request UTC year, ordinal day of
year (1..366), hour and minute through the four `ZULU_*_SET` events, then
require
fresh absolute-time readback within 60 seconds. The day setter uses the ordinal
day, not the day of month or the zero-based day SimVar.

Correction requires loaded-flight evidence, running/unpaused state, a flight
camera view, normal **1x** simulation rate and **5 seconds** of settled state.
Menus, loading, pause/active pause, replay and non-1x simulation do not admit
writes. Queued flight transitions invalidate prior samples. Each worker owns its
native handle; screenshot location acquisition, imports, uploads and AI remain
independent. A missing simulator waits/reconnects without upload errors.
Activity
and the adjacent status show changes/corrections without a log for every no-op.

Ignored/rejected corrections back off **30 seconds** and suspend after **three**
failed attempts for that connection. A confirmed missing native capability also
suspends that connection. The checkbox stays configurable and the saved
preference survives; reconnection probes capability again for either generation.

The common events and state notifications are documented by the
[2020 SDK](https://docs.flightsimulator.com/html/Programming_Tools/Event_IDs/Miscellaneous_Events.htm)
and
[2024 SDK](https://docs.flightsimulator.com/msfs2024/html/6_Programming_APIs/Key_Events/Miscellaneous_Events.htm).
Those event tables do not specify the ordinal's indexing. The implementation
uses the one-based setter convention, calendar vectors and mandatory readback.
**Live acceptance remains unverified for both simulators**, including exact
day-setter behavior and any effect on the Weather panel's Live Time/Live Weather
selection. No weather-mode event is sent; that alone does not establish observed
UI behavior. Record simulator build, before/after UTC and mode selections in two
separately loaded flights per available generation. Mocks cannot prove this.

## SimConnect metadata

The watcher automatically selects a location strategy immediately before each
watched upload. It reads simulator identity and version from the SimConnect OPEN
handshake; there is no manual MSFS generation selector.

- **MSFS 2024:** the existing `CameraAcquire`, `CameraGetStatus` and
  `CameraGet(WORLD)` path reads the actual camera world position. A request
  failure, unsupported API, exception, invalid response or short timeout falls
  back to user-aircraft position.
- **MSFS 2020:** reads `PLANE LATITUDE`, `PLANE LONGITUDE` and `PLANE ALTITUDE`
  through the classic user-aircraft data-definition API; it does not call the
  newer Camera API. Latitude/longitude use degrees and altitude uses feet.
- **Unknown generation:** available camera exports allow a bounded capability
  attempt; unavailable camera data always leads to an aircraft-position attempt.

Handshake application major versions 11 and 12 identify MSFS 2020 and 2024
respectively. The native server names `KittyHawk` (2020) and `SunRise` (2024),
and explicit simulator generation names, are recognized with consistent version
metadata. Other
or ambiguous identities remain unknown. The server version is separate from DLL
version and camera capability: exporting a function does not prove the server
supports it. See the
[OPEN structure](https://docs.flightsimulator.com/msfs2024/html/6_Programming_APIs/SimConnect/API_Reference/Structures_And_Enumerations/SIMCONNECT_RECV_OPEN.htm)
and
[Asobo's version clarification](https://devsupport.flightsimulator.com/t/documentation-for-simconnect-recv-exception-is-incorrect/13555).
The reported application version is the SimConnect server's internal version,
which can differ from the retail version shown in the simulator's title bar.
The native server names are illustrated in the
[server-version discussion](https://devsupport.flightsimulator.com/t/simconnect-recv-open-reports-different-version-number-to-fs/11727).

One short-lived connection and one shared dispatch loop serve both strategies.
The default total response-wait budget is one second, shared by handshake,
camera and aircraft attempts. Requests are serialized per client, exception
send IDs are attributed to their operation, and aircraft responses must match
the active request and definition IDs. The USER selector passed to a request
is not a requirement that the reply object ID be zero. No old location is reused
for a
later screenshot. Optional screenshot reads run in one process-wide SimConnect
owner, outside the UI thread. DLL discovery/loading, simulator process probing,
the native read and diagnostic snapshot all run inside that owner. The caller
waits at most 1.5 seconds; on timeout the photo proceeds without coordinates
and without an old diagnostic snapshot. A timed-out native owner keeps its sole
slot until the real call returns, so a later photo cannot start a competing
read.

Location is optional: a stopped simulator, unavailable DLL, failed dispatch or
both providers failing leaves upload, thumbnails and confirmed-source deletion
working normally. Logs identify the simulator, provider, actual position source,
fallback and failure reason. **Copy redacted diagnostics** includes the last
acquisition snapshot without opening a new simulator connection. Connections
close after each attempt, so the report distinguishes the last successful
handshake from the current closed transport. Detailed HRESULT/dispatch counters
are retained in diagnostics/debug output. Aircraft packets are bounded by the
40-byte SDK metadata header and three FLOAT64 values. Receive metadata and
dispatch sequence identify request/definition mismatches, short payloads and
invalid coordinates. The primary failure reason precedes the DLL path so path
redaction preserves it; activity messages show one SimConnect marker.
The object-ID filter was a confirmed code bug. The reported FS2020 timeout
did not record its response object ID, so its exact cause and the installed
fix still require a live target-PC retest.

DLL lookup order:

1. valid optional Settings override;
2. `SIMCONNECT_DLL` environment override;
3. `runtime/simconnect/SimConnect.dll` under PyInstaller's runtime root,
   `_internal` in the current installation;
4. source-tree/legacy local DLL locations (including an adjacent EXE DLL if
   present), then common SDK locations.

Normal installed use requires no SDK, manual DLL copying, simulator selection or
SimConnect configuration. The bundled x64 DLL is an unchanged copy of
`winapp/SimConnect.dll` for both supported simulator generations.
Build checks reject missing/wrong-architecture DLLs, missing required exports or
a bundled payload whose SHA256 differs from that source DLL. This Microsoft
native binary is copied unchanged from `SimConnect SDK/lib/SimConnect.dll` in
the official
[MSFS 2024 SDK Core 1.7.3 archive](https://sdk.flightsimulator.com/msfs2024/files/installers/1.7.3/MSFS2024_SDK_Core_Installer_1.7.3.zip).
The 2026-10-23 update replaces the previous 85,504-byte binary with the
84,480-byte SDK copy, SHA256
`b10de7adf4c62e5f66c89dd6d01b64091bbbcec83411cfe191d6b85fbee61d15`.
Both have 117 identical named exports; static PE32+/x64 and all required-export
checks passed without loading the DLL. Neither copy has usable embedded Windows
file-version metadata, so the SDK package version identifies provenance rather
than an invented DLL version. The current
[retail SDK release notes](https://docs.flightsimulator.com/msfs2024/retail/introduction/sdk-release-notes/)
list 1.7.3. Live MSFS 2020/2024 acceptance remains separate from these checks.
The
[Microsoft SDK terms](https://docs.flightsimulator.com/msfs2024/retail/introduction/sdk-eula/)
apply; the project's MIT license does not replace them or establish separate
redistribution permission.

For compatibility with existing gallery servers, multipart fields keep the
historical names `sim_camera_latitude`, `sim_camera_longitude`,
`sim_camera_altitude` and `sim_location_source=simconnect_camera`. The actual
source (`camera_world_position`, `aircraft_position` or
`aircraft_position_fallback`) is recorded internally and in logs. The server API
is unchanged. Aircraft coordinates label the user aircraft, which can differ
from an external/drone camera's position.

## AI metadata worker

AI metadata processing remains optional and disabled by default. It is visually
separated from upload/import actions.

The simple AI tab exposes:

- enable/disable;
- vision backend;
- model version;
- Start;
- Stop;
- current worker/job status.

Detailed model identifiers, object labels, thresholds, semantic prompt, Ollama
URL, and external command are under **Show advanced AI settings**.

In Qt, changed preferences save in the background. **Start** prepares the AI
worker after readback confirms that the saved worker is enabled. A failed save
keeps the typed values available for retry.

### Server-owned job lifecycle

PHP Gallery owns AI work allocation:

- the client asks for one `ai_next_job`;
- the server atomically leases a queued job;
- the worker downloads only the assigned authenticated image asset;
- an accepted heartbeat response for the same job extends the live claim;
- an explicit rejection or ambiguous heartbeat stops the worker from reporting
  either a result or a failure;
- success/failure is returned through `ai_complete`;
- expired work can be reassigned by the server;
- the Windows client never scans the gallery to invent global job ownership.

On a gallery that supports AI claim recovery, WinApp saves the identity of
the current attempt before requesting work. The server can confirm that same
attempt after a delayed reply or restart. If a completion reply is lost, the
worker checks the original outcome and waits for an authoritative result before
claiming further work. An unresolved completion's analysis and image bytes are
held out of the local recovery record. Only a verified live claim permits a
submission. Stop withdraws further admission while the physical request
settles. Ordinary close waits for that owner to finish. A temporary interruption
during the server availability check is retried automatically, honoring any
valid server pause. Older servers continue to use their existing claim and
expiry rules after confirming their capability.

AI worker failures do not cancel watcher/manual upload workers.

### Optional local semantic models

The normal requirements remain lightweight. The optional Transformers path can
install large packages such as PyTorch and Transformers. The UI warns before
starting that installation because package and later model downloads can be
large.

The first semantic model use can populate the current Windows user's Hugging
Face cache.

### External analyzer command

The external command can use:

- `{image_path}`
- `{filename}`
- `{job_id}`

Its stdout is treated as untrusted JSON and parsed/validated by the
client/server workflow. Leave the command empty unless you intentionally use a
local analyzer.

## System tray and shutdown

When tray support is available and close/minimize-to-tray is enabled, the main
window can be hidden without stopping background work.

The tray menu includes:

- Open;
- Open activity;
- Pause/resume current import;
- Start watching;
- Stop watching;
- Start AI metadata worker;
- Stop AI metadata worker;
- Open log folder;
- Exit.

The tooltip reports watcher, import, AI, and current failure counts separately.

**Exit** follows one coordinated shutdown path. It requests worker cancellation,
waits for a bounded period, preserves durable recoverable state, and then exits.
If an in-flight operation does not stop within the timeout and tray support
exists, the UI can keep the process running in the tray instead of forcing it
closed.

Shutdown does not revoke credentials and does not perform extra source deletion.

## Runtime files and migration

Per-user runtime files are normally stored under:

```text
%APPDATA%\PHPGalleryUploader\
```

Important files/directories:

```text
config.json
upload_state.json
watcher.log
watcher.log.1 ...
staging\
```

`config.json` and `upload_state.json` use explicit schema versions. Existing
upload-path/hash/failure history is migrated without invalidating successful
upload history.

Configuration writes preserve fields owned by newer versions and compare the
previous complete file before replacing it. If the configuration is malformed,
unreadable or cannot be verified, the uploader stops before starting work;
preserve the original file and restore a valid backup. A missing configuration
still opens with first-run defaults. Malformed upload-state files keep their
existing `.malformed-*` backup and default behavior. These checks do not exclude
older or unrelated writers, and Windows reparse points and power-loss
durability have not been qualified.

The log uses rotation instead of growing without a bound.

## Dependency installation

Install into the same Python interpreter used to launch the source app; a
different installed app or virtual environment does not supply its dependencies.
Missing ReportLab blocks only new PDF rendering. Missing pypdf does not hide
retained PDFs: page count is shown as unknown until that component is restored.

`install.bat` prepares both backends in the source interpreter and verifies the
Tk and Qt components. From the repository root, choose the manifest for a
CPython 3.14 environment with Tkinter installed:

```bash
# Complete source environment
python -m pip install -r winapp/requirements.txt
# Tk-only or headless environment
python -m pip install -r winapp/requirements-core.txt
# Windows builder environment
python -m pip install -r winapp/requirements-build.txt
```

Select either backend directly from source:

```bash
python winapp/gallery_watch_upload.pyw --gui-backend tkinter
python winapp/gallery_watch_upload.pyw --gui-backend pyside6
```

The core manifest includes Pillow, pystray, ReportLab, pypdf, polib and the
macOS PyObjC bindings where needed. The standard manifest includes the Qt
Essentials and Shiboken6 wheels. `constraints.txt` selects qualified versions
for shared packages. PyInstaller and the Qt pair keep their exact pins in the
manifests that require them. `requirements-benchmark.txt` adds the process
sampler only to measurement jobs. Constraints specify versions without
locking wheel hashes or all platform combinations.

Source repair applies the core or full requirements for the saved backend to
the active interpreter. The frozen EXE uses its bundled runtime for either
backend and gets repaired by the standard setup.

If Pillow is unavailable:

- watch-folder uploads still work;
- manual imports still work with server-created thumbnails;
- local preview/thumbnail capability is reported accurately.

The complete source environment defaults to Qt on supported desktop hosts.
On a source installation with only the core dependencies, use Legacy Tk with
`--gui-backend tkinter`. The Windows tray uses pystray when available.

## UI rendering

The Watcher compares its computed captions, widget options and visibility
against the last values published to the current widgets. The monitor keeps
one Canvas oval and updates its color on a state transition. Activity
continues to record and submit every event in order. One drain batch
publishes its latest footer text, and the Activity table synchronizes
the retained history when its panel becomes visible.
The inline Activity log batches its recent lines while visible and keeps a
bounded tail while hidden. Open log file accesses the existing rotating log.
Flight telemetry and dispatch controls publish when their readouts change.

Import and Activity tables update changed rows while keeping surviving row
selection, keyboard focus and scroll state. Their visible limits remain 1,000
items per item view, 200 durable jobs and 100 filtered recent events. Refreshing
the tables preserves the existing item fields, event filters and explicit job
selection/recovery actions.

During an active Import, the worker saves each required state transition and
verifies the durable readback before publishing a numbered presentation
snapshot. The active job's counters and changed visible rows reach the
selected pane in batches. A background reader prepares the newest history
rows and explicit history selections. Switching panes brings the bounded
detail tables up to date. Retry still checks saved job and destination
evidence before dispatch.

A Photos metadata refresh with the same ordered photo IDs retains its tile
widgets. Changed descriptors still use the existing image invalidation and
fresh-proof rules; membership or order changes retain full reconciliation.
The Lightbox prepares the cropped viewport on a single bounded worker.
It shows BILINEAR previews during interaction and publishes the settled image
with LANCZOS. Tk owns the attached image and retained Canvas items. Fullscreen
exit resolves control geometry before the settled repaint. Switching galleries
or withdrawing access retires the previous source and pending work.
A slideshow interval begins when the current photo or its error is visible.

The [performance protocol](../docs/performance/issue_361_tk_canvas.md) records
baseline evidence, frozen workloads and the required paired comparison.
The [Phase 2 protocol](../docs/performance/issue_434_tk_responsiveness.md)
extends hosted measurement to Watcher polling, durable Import progress and
Lightbox interaction while tracking the Photos renderer in mixed workloads.

### Experimental retained Canvas gallery

Issue #399 provides an experimental Canvas renderer. The persisted setting is
resolved at application startup before any photo viewer is created; the
`PHP_GALLERY_CANVAS_GRID` environment override takes precedence. It keeps a recycled
Canvas item pool for the current admitted viewport; catalogue metadata does
not create one Tk widget or Tcl variable per photo. The existing viewer still
owns media authorization, caches, workers, cancellation and image publication.
The experimental Tk Canvas renderer requires hosted functional and paired performance
qualification. Hover help uses one shared tooltip anchored to the current photo.
Physical display smoothness, installed acceptance and screen-reader parity are
unverified.

The persisted setting `experimental_canvas_gallery_renderer` defaults to Canvas
for new profiles and legacy profiles missing the key; explicit saved False
continues to select native widgets. It is resolved once at startup. The
`PHP_GALLERY_CANVAS_GRID` override takes precedence: absent follows the saved
choice, exact `1` forces Canvas, and exact `0` or any other present value
forces native widgets. The 2026-11-17 owner decision followed a positive desktop
scrolling experience; it does not claim a statistical PASS or general
accessibility qualification. Native widgets remain the explicit fallback. Its
exact label is “Experimental Canvas gallery renderer”; the help is “Use
experimental virtualized Canvas rendering for photo galleries. Requires
application restart.” WinApp saves the choice in the background and shows the
restart hint in the status area after verification. The `PHP_GALLERY_CANVAS_GRID`
override takes precedence: if absent, the saved setting applies; exact `1`
forces Canvas, exact `0` forces native widgets, and any other present value
forces native widgets.

The candidate decoded-PIL LRU is lazy and shared once within the live Photos
session, with a 256 MiB / 4,096-entry limit. The limit is not per viewer or an
RSS cap: conservative four-bytes-per-pixel accounting excludes allocator, Tk and
widget overhead. PhotoImages can be recreated when bounded Tk slots re-admit
viewport items; an eligible shared-PIL hit avoids decode work only. Session
entries survive gallery switches and clear at workspace/session teardown; a
standalone viewer-owned cache clears on close. Disk cache, photo-detail quotas,
validation and TTL are separate and unchanged. A paired capacity experiment is
planned to compare this with 16 MiB / 256 entries; it has not been selected or
run, and no capacity results exist. It does not change the historical G4 NO-GO or provide any capacity
result. Canvas is now default-on for new profiles and missing legacy settings by
the 2026-11-17 owner decision; saved False and the native environment override
remain available. This does not constitute a statistical PASS. See [the issue
399 record](../docs/performance/issue_399_virtualized_canvas.md).


## Source organization

`gallery_watch_upload.pyw` remains the stable compatibility bootstrap and
handles early launch flags before desktop imports. `uploader/launcher.py` owns
CLI dispatch and desktop startup composition. Feature code is grouped under
`uploader/watcher/`, `uploader/imports/`, `uploader/ai/`, `uploader/linking/`
and `uploader/photos/`; the historical flat modules remain only where a real
compatibility consumer still needs them.

Testable redesign services live under:

```text
winapp/uploader/
  config.py
  diagnostics.py
  discovery.py
  media.py
  models.py
  self_update.py
  state_store.py
  update_helper.py
  update_ui.py
```

This keeps versioned persistence, ZIP safety, media capability detection, job
models, and diagnostic redaction independent from Tkinter. `self_update.py` owns
release discovery, verified downloads and download-session storage;
`update_helper.py` owns external installer handoff; `update_ui.py` coordinates
the nonmodal notice and immediate process-exit handoff. The installed update
audit is `qualify_installer_updates.py`; hosted qualification and retained
evidence are described in the repository's `../TESTING.md`.

Watcher configuration policy lives in `uploader/watcher/configuration.py`.
The preferences, update and shutdown settings modules are owned under
`uploader/watcher/ui/settings/`. Flight report implementations are in
`uploader/flight/reports/`, while `uploader/flight_report.py` remains a legacy
navigation/import facade. `uploader/flight_ui.py` retains the `FlightUI`
composition/import entry; its dispatch, report actions, lifecycle, progress and
port behavior lives under `uploader/flight/ui/`.

## Verification

Hosted CI owns routine implementation verification through the central audit.
Finish source, tests and documentation, push the authorized feature branch and
inspect its exact-SHA BASIC and relevant runtime results. Do not run the local
application, audit, lint, tests or generators for routine agent verification.
An explicit local request or an allowed concrete CI diagnosis is required for
the commands below; local results do not replace hosted qualification:

```bat
php scripts/audit.php --profile=quick
php scripts/audit.php --profile=full
```

For release preparation, follow `RELEASE.md` and use the release audit profile
instead. The central runner owns Python tests and syntax validation as well as
PHP regression checks. Read its compact summary first.

Direct Python commands are reserved for an authorized focused diagnosis of a
specific failure. They are not a separate routine test registry. For example:

```bat
python -m py_compile winapp\uploader\update_ui.py
python -m unittest discover -s winapp\tests -p test_update_ui.py -v
```

The tests do not require a live gallery. They cover configuration/state
migration, redaction, URL normalization, file stability, dedup/retry state, ZIP
safety and cleanup, HEIC/DNG capability behavior, durable jobs, pause/cancel
controls, SimConnect-unavailable handling, AI shutdown isolation, tray callback
scheduling, update integrity, cancellation, worker admission and helper
readiness.

For uncertain Watcher recovery, select `watcher-recovery` in **WinApp
diagnostics**. It runs the complete WinApp partitions on hosted Linux and
Windows, alongside source contracts. Windows requires the real Tk fixture and
retains desktop/narrow screenshots. The fixtures include the 81-item uncertain
head and a never-sent new head blocked by older target history. See
`docs/UPLOADER_QUEUE.md` and the recovery section in `TESTING.md` for decision
and evidence boundaries.

The `ui-regression` profile also covers gallery loading progress. Its
desktop/narrow screenshots, cache checks, test-audit results and
gallery-load-progress evidence are tied to the exact event SHA and the immutable
`origin/main` merge base. In the `gallery` profile, `installed_updates` checks
upgrades from published installers on a disposable Windows runner. See
[WinApp diagnostics](../TESTING.md#winapp-diagnostics) for the available profiles.

For a release build, also smoke-test on Windows with the real target gallery,
tray, local thumbnail runtime, optional SimConnect, and any intentionally
enabled AI backend.
