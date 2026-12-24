# WinApp stabilization evidence (issue #458)

**Historical evidence:** The Tk/Qt transition and Qt-first acceptance criteria
below describe the pinned versions and their original qualification. They
are not current support or implementation instructions. WinApp is Qt-only;
remove discovered retired Tk remnants in the same change and preserve shared
behavior, historical results and upgrade data under the binding
[Qt-only policy](WINAPP_GUI_BACKENDS.md).

## Scope and evidence labels

This document records the source audit at immutable `develop` baseline
`9779d8a8e44a810109eab6fc78568d571bddfce6` and the implementation that was
already present at `84d52c41adb4ca9ba0579b35c5fd971a40d14112`, the third
feature commit above the pinned base. Later changes are recorded below. The audited
release was CMS `v_1.8.8` with WinApp `2.0.8`. WinApp `2.0.9` is the
integration candidate for #458 and #459.
The immutable history includes [merged PR #456](https://github.com/klusik/PHP_gallery/pull/456)
at `ea7ef7d41673d601c80d48825b4cec74963c99c3`, followed by the 1.8.8 release
commits. The installed checkpoint below authenticates both public predecessors.

`Source confirmed` means the cited control flow exists; it does not mean a
physical hang was reproduced. `Fixture authored` means a test exists but has
not necessarily run. `BASIC` means only hosted source/declaration checks
passed. `Implemented` is reserved for the narrow behavior covered by changed
source; it is not runtime qualification. No local test, audit, lint, install,
FULL qualification, real MSFS run, merge or release is claimed here.

The issue's six implementation comments are the starting evidence:
[kickoff #7310077472](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7310077472),
[updater admission #7310170207](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7310170207),
[A0 lock edges #7310247454](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7310247454),
[batch 02 #7310938243](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7310938243),
[batch 03 #7311564121](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7311564121), and
[UTC contract #7311600478](https://github.com/klusik/PHP_gallery/issues/458#issuecomment-7311600478).
They describe prior source inspection and implementation claims; comments are
not a substitute for exact-SHA behavioral CI.

## Findings and wait/release edges

Baseline source observations at `9779d8a8`. Each link preserves its exact
source lines, direction, release owner, status and residual evidence. These
observations alone establish neither production occurrence nor deadlock.
Use the [wait/owner map](#current-source-wait-for-and-publication-map) and
[finding-to-test crosswalk](#finding-to-test-crosswalk) for the later reviewed
boundaries. Retired Tk paths are historical.

| Finding | Investigated boundary | Original evidence |
| --- | --- | --- |
| WLA-001 (P0) | Stop dispatch vs native UTC transmit | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L47) |
| WLA-002 (P1) | One physical UTC owner through close | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L48) |
| WLA-003 (P1) | Linked transport start failure and retained slot | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L49) |
| WLA-004 (P1) | Qt read-lane admission and terminal delivery | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L50) |
| WLA-005 (P1) | Cache lock and independent foreground reads | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L51) |
| WLA-006 (P0) | Configuration/vault ownership and off-GUI save | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L52) |
| WLA-007 (P1) | Legacy body/inactivity and ambiguous responses | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L53) |
| WLA-008 (P1) | AI heartbeat ownership and teardown | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L54) |
| WLA-009 (P1) | Bounded SimBrief provider requests | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L55) |
| WLA-010 (P1) | Report transport and receipt reconciliation | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L56) |
| WLA-011 (P1) | Activity persistence vs accepted work | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L57) |
| WLA-012 (P1) | Bounded full-job publication and identity checks | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L58) |
| WLA-013 (P1) | Photos construction/start/disposal boundaries | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L59) |
| WLA-014 (P1) | Optional cache contention and authorization | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L60) |
| WLA-015 (P1) | Catalogue writer and process exit | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L61) |
| WLA-016 (P0) | Off-GUI updater/ordinary-close preparation | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L62) |
| WLA-017 (P1) | Download partial-file writer and verified handoff | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L63) |
| WLA-018 (P1) | Worker start refusal vs admitted live owner | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L64) |
| WLA-019 (P1) | Recorder close and exact terminal checkpoint | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L65) |
| R-001 (investigation) | Stable fair-gate ticket across polls | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L66) |
| R-002 (investigation) | Replaceable capture projections vs lossless events | [Pinned finding](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WINAPP_STABILIZATION.md#L67) |

## Current-source wait-for and publication map

This map records source-level ownership and acquisition order.
It complements the wider historical inventory in
[`WATCHER_LIVENESS.md`](WATCHER_LIVENESS.md#ownership-and-lock-graph). A held
resource or nested lock is not, by itself, evidence of a deadlock. The arrows
below describe observed acquisition or dependency order; a caller deadline,
poll, cancellation flag, or queued GUI callback does not release a physical
owner. Exact hosted execution and physical OS/provider behavior remain separate
acceptance evidence.

| Owner path | Observed wait/order and reverse-path review | Boundary and remaining unknown |
| --- | --- | --- |
| Qt mode and config (`mode_coordinator.py`, `config_snapshot.py`, Settings owners) | `GuiModeOwner._lock` serializes work admission and explicit save. Save enters `ModeCoordinator._gate`, reserves transition admission, then holds the vault transaction while the sole `ConfigStore.mode_transaction` performs fresh checks, save, and readback. Presentation reads the immutable cached view without these locks. In the reviewed owner path, config/vault work does not re-enter the GUI owner or start transport. | Config/vault publication is authoritative and can synchronously wait on local storage. No inverse cycle was established in these paths; bootstrap and secondary preferences still need separate held-owner coverage. |
| Linked transport and renewal (`watcher/workers/watcher.py`, `imports/manual_upload.py`, `linked_upload.py`, `linking/core.py`, `credential_store.py`) | Import acquires the profile `UploadPipelineLease`, then its GUI admission and exact `LinkedTargetLease`; Watcher prepares the target lease before its worker acquires the profile pipeline lease. Both lease acquisitions fail fast. `LinkingSession` serializes per-session requests and the process fair transport gate admits one physical HTTP worker. Rolling credential renewal uses the credential-store mutex through token exchange and vault commit. Transport-slot release follows actual worker/socket completion, even if a waiting caller withdraws or times out. | These are physical/process-wide and cross-process fences, not GUI busy flags. DNS/native transport can outlive caller observation. The distinct lease acquisition phases do not wait on one another; source review found no transport callback that takes the mode/config save path while holding the transport gate. Physical DNS/TLS/server completion remains unknown. |
| Watcher recovery and journal (`watcher/workers/watcher.py`, `watcher/queue.py`, `state_store.py`) | The consumer's logical `_recovery_gate` serializes head consumption against recovery decisions; `WatchQueueStore.lock` protects in-memory queue transitions. Complete journal RMW then takes `accepted_work_owner` (process state mutex followed by the native profile/files owner), publishes and reads back before changing the committed projection. The producer uses the same queue/journal owner for durable admission. `ActivityWriter` uses its separate Activity-only lock and does not take the accepted-work owner. | These locks serialize different state and do not prove a cycle. The reviewed accepted-work owner does not call back into the Watcher recovery gate. A blocked filesystem operation can retain the queue and cooperative owner; review/retry remains fail-closed and sources remain retained. |
| Optional Activity and caches (`state_store.py`, `gallery_media_cache.py`, `gallery_catalogue_cache.py`) | `ActivityWriter` drains its bounded memory queue on a daemon thread and publishes under `_activity_history_owner`; it never owns accepted Import or Watcher work. Media cache publication holds its process RLock and cooperative filesystem owner across cache I/O; catalogue cache has its own single writer. | Activity/cache data is optional projection or optimization. A slow cache can serialize cache users, but is not accepted upload authority. A stalled file provider can delay that owner; exact provider recovery is not inferred. |
| Native reads and UTC (`qt_read_lane.py`, `simconnect_time.py`) | `QtReadLane` reads the terminal slot under a short lock, releases it, and then calls the GUI receiver. The UTC worker's stop and per-setter gates cover admission only. Native open, write and close keep the physical connection after those gates are released. | A generation fence withdraws presentation while the original worker continues to own its I/O. A stop request withdraws future setters while the physical connection drains. |
| Flight finalization and recorder (`flight_ui.py`, `flight_recorder.py`, `flight_jobs.py`, `flight_workflow.py`) | Flight UI holds a `WorkspaceLease` for the flight workspace. Recorder writes samples and checkpoints under its recorder/checkpoint owner; report-enabled finalization waits for recorder exit and exact terminal `session.json` readback before analysis. `FinalizationWorker` owns its own progress RLock and does remote delivery outside the completion-file publication. `SessionPlan.save` now requires file fsync and exact reload; saved-report sidecar publication requires fsync/readback after status-reconciled delivery. | Recorder terminal readback is a logical completion witness; the current recorder writer does not fsync its metadata/sample writes, so this does not establish power-loss durability. Native SimConnect close can outlive the 15-second caller wait; session/queue ownership stays retained. Remote commit after a lost response is resolved only by stable report status, never blind replay. |
| AI worker and server claim (`ai/worker.py`, `app/models/ai_image_analysis.php`) | The worker observes heartbeat exit before releasing its mode admission. Server heartbeat, queue selection, and failure lock the job rows. Success locks the parent image before the job and metadata. Reset locks affected parent images in ascending order before the job and metadata rows. | The job-only paths never acquire a parent-image lock. A lost reply leaves the old worker without proof of a live claim. The server can only reassign an expired claim and refuses later writes by the old token. |
| Updater and GUI event boundary (`qt_update.py`, `qt_capture.py`, `qt_application.py`) | Qt updater runs installer verification/checkpoint callback on its update lane and returns through queued events. Watcher/Import/AI/Flight owners are quiesced or checkpointed before install/restart; continuation uses the flight workspace lease and a fresh exact reload. | Callback delivery controls presentation, not physical owner exit. Timeout/cancel leaves accepted owners and sources retained; no GUI queue event proves a worker stopped. Native tray/taskbar outcome, process termination under a stuck provider, and actual installer handoff remain external acceptance boundaries. |

## Persistence authority and repair inventory

“Accepted” below means the artifact participates in resuming or refusing
accepted work; it does not mean every host has demonstrated power-loss
durability. Optional projections and temporary files cannot promote work to
accepted authority. Current source evidence was reviewed for this checkpoint;
the new flight sync/readback behavior and the full candidate still require the
exact hosted selector result.

| Domain | Accepted authority and publication owner | Optional/non-authoritative material and safe repair | Retained unknown |
| --- | --- | --- | --- |
| Watcher | `watch-drain.json` is the binding/session/FIFO/source and disposition journal. `WatchQueueStore._publish` holds queue state plus `accepted_work_owner`, enforces the existing byte envelope, requires file sync, atomically replaces, and reads back the complete row before changing live state. | Activity history, health snapshots and fixed temporary siblings do not authorize a queue item or successful upload. Recovery reopens the exact journal and refuses divergent/corrupt rows; it does not treat a stale `.tmp` as current. | Directory-entry durability and failures that jointly roll back journal plus its external evidence are not proved. A blocked filesystem call can retain the owner. |
| Manual Import | `upload_state.json` is the accepted job/history ledger (source identity, attempts and receipts); `flights/import-bindings.json` binds each accepted ID to its exact non-secret target fingerprint. Writers share `accepted_work_owner`, enforce existing size bounds, require sync and read back. Admission publishes the binding first, then the job ledger; a split leaves a conservative orphan binding/recovery blocker. | `ActivityWriter` sidecar and legacy history are optional display/seed material, never accepted-work authority. Recovery never infers a missing row from a stale `.tmp`, preview or current in-memory job. | The cooperative lock excludes only participating implementations in this profile. Joint loss/rollback of both ledgers and filesystem/provider power-loss behavior are not attested. |
| Flight recorder | `session.json` records recording state and sample count; `samples.jsonl` holds raw telemetry. A terminal record is accepted for report analysis only after native close, worker exit, exact terminal metadata readback, and a fresh terminal-checkpoint verification. | Progress snapshots, plots and rendered PDFs are not a substitute for the terminal recorder checkpoint. Interrupted `.tmp` metadata is not a terminal marker. | Recorder metadata replacement and sample append flush but do not fsync; terminal readback proves current bytes, not power-loss durability. Native driver close may never return. |
| Flight plan and report delivery | `completion.json` preserves the captured binding, requested editions, completion/abandonment decision and verified receipts. `SessionPlan.save` validates exact terminal receipts before replacing the current plan, requires file sync and checks exact `SessionPlan.load` equality. An available `WorkspaceLease` is checked around the write. The saved-PDF `upload-receipts.json` bounds reads and synchronized publications to 1 MiB and verifies the same binding, revision, language, hash and attachment receipt. | A rendered PDF or a stale temp file cannot acknowledge delivery. Retry checks the stable remote status after interrupted local receipt publication. A present local receipt permits status reconciliation only. | Oversized, malformed or conflicting sidecars retain their original bytes for Review. Directory fsync and availability of a live Gallery after an ambiguous delivery still need provider evidence. |
| Restart/update continuation | `watcher-continuation.json` records the profile-bound update nonce, exact session/target/scope and phase; `watcher-restart.json` is a distinct ordinary-restart checkpoint. `WatcherContinuation.save/load` run under `WorkspaceLease`, enforce the existing 16 KiB bound, require file sync, validate profile/nonce/identity and exact reload. | UI readiness, worker callbacks and staging siblings are not continuation authority. A cancelled, expired, changed or consumed nonce cannot be reconstructed from a temp file; resume requires explicit same-target checks and current owner evidence. | Directory fsync, provider-level persistence, and successful real installed updater/OS handoff remain unproven by source or synthetic fixtures. |

The workflow selector is exact and already installed. The central registry
constant `AUDIT_WINAPP_WATCHER_LIVENESS_TEST_IDS` in `scripts/audit_winapp.php`
is an explicit fixed list, not discovery of all WLA-related tests. It includes
transport observation/lost-reply, recorder terminal checkpoint, explicit
photo-only drain, held/retired UTC and recorder ownership, Qt Watcher drain,
and report/lease regressions. It does not imply tests for every issue item or
the proposed 100-toggle native lifecycle sequence. Verify the constant against
the candidate before dispatch; it can drift independently of prose.

On feature ref,
`profile=ui-regression` invokes central `winapp-partitioned` on Windows and Linux
(all discovered inventory, fourteen serial partitions including two native
viewer slices and two native restart subgroups). Physical MSFS and installed
predecessor compatibility have their own acceptance procedures.
`profile=watcher-recovery`, `watcher_liveness=true` selects
`php scripts/audit.php --suite=winapp-watcher-liveness` on native Windows Qt; the
selector is an exact registered selection, not the complete inventory. Use it
for focused native liveness only after confirming the tests are actually in
that suite on candidate. The workflow's `watcher_capacity_benchmark` is a
separate opt-in benchmark and does not qualify reliability. Each runtime run
below records its exact source checkpoint and evidence scope.

<a id="initial-source-qualification"></a>

<a id="open-criteria-at-the-a84-checkpoint"></a>
<a id="remaining-acceptance-under-qt-first"></a>

[Source and prior acceptance evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#initial-source-qualification).

## Open native and provider acceptance

[Original Qt-first dispositions and retained acceptance items](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WINAPP_STABILIZATION.md#remaining-acceptance-under-qt-first)
describe the former dual-runtime policy. Review outstanding shared reliability,
persistence, diagnostics, recovery and native lifecycle criteria against
current Qt ownership. Real Windows tray, SimConnect, removable/cloud storage,
opaque network provider and prolonged fault behavior still need physical or
provider evidence where not already qualified. Preserve original test identities
and leave unsupported outcomes unclaimed. Apply the current
[Qt-only development policy](WINAPP_GUI_BACKENDS.md#development-and-support-policy).

## UX acceptance for current Qt recovery paths

| User goal and mental model | Interaction and authority | Native acceptance |
| --- | --- | --- |
| Keep browsing the current album after a brief connection failure. The open Lightbox still represents the selected photo. | Retry the same read automatically after the bounded wait and actual transport release. Keep the selection, viewport and authorized Lightbox photo. A different album or changed permission takes precedence. | One fixture refresh starts the observation. Recovery requires zero repeat commands, dismissals or confirmations. An added row changes the photo's position while the same Lightbox frame stays open. Switching albums cancels the previous retry. |
| Open Manage link once and keep using the window while the app checks the selected connection. | Load saved mode, active target, vault and binding on the existing read lane. An exact selection can publish the dialog. A replacement discards the old result. A separate action still owns granting or removing access. | Hold the vault open, observe a native event-loop heartbeat and one preparation, then release and check the same dialog. Replace the saved mode during a second held read and expect zero dialogs or grant actions. |
| Apply, disconnect or forget the connection shown in Manage. | Verify the captured mode, target and hint on a worker. Close before admission withdraws the check. Apply keeps the chosen issuer and scope. An admitted write retains its physical owner. Exit or Restart waits for the exact link writer when it is the sole blocker. | Hold the mode, binding or removal provider and observe a heartbeat. Close or change authority during preflight and require zero effects. A stable choice gives one browser handoff or exact removal. Forget asks once. Exit and Restart settle after release with zero repeat clicks. |
| Approve Admin Photos access for the current site while retaining the selected upload gallery. | Prepare the prior mode, target and hint outside Qt. After browser approval, the published scope uses the dedicated vault transaction and the original same-target commit callback. Mount only the verified result for the current Photos view. | Hold the prior mode provider and close the approval dialog before admission. Require zero browser or vault work. During a stable commit, hold the vault provider and require a heartbeat, no change to the original target before release and one matching commit after it. |
| Reapprove the saved upload connection and keep using the current Photos view. | Check the exact saved account, gallery and permissions before browser consent. Recheck after the browser returns and before credential publication. Quit withdraws pending preparation or waits for the admitted write. | Hold the binding read and the credential write independently and observe a heartbeat. Close before admission or replace the target before the browser returns and require zero credential or target changes. A stable approval permits one matching write and one same-gallery activation. |
| Open the first Photos connection and leave before consent when no connection exists yet. | Admit the exact issuer from the connection form. If the user exits while the native vault is still being checked, fence the late result before sending the authorization request. | Use the native Connect control and submit once. Hold the provider and observe a native heartbeat. After Exit and the held read releases, require no authorization request, browser, exchange or credential write. |
| Open Watcher and see the saved recording and report settings. | Use the verified startup snapshot when available. Otherwise, load the saved choices off the event loop and enable edits after verification. Brief sharing refusals receive one cancellable retry. | Hold the first read and keep Qt responsive, with zero preference writes. Check exact settings after release, close or replace the view before a stale result can publish, and refuse defaults if the saved file disappears during retry. |
| Reconnect the same securely saved gallery with one command. | Verify the dialog's bound mode, target and hint off the event loop. The existing grant owner performs its own fresh authorization when reconnecting. | Hold the binding read and observe a heartbeat with one accepted click. A changed binding keeps the dialog available and admits no reconnect. |
| Keep Import paused across restart, then resume the same files in their original order. | Persist explicit Pause and use the same presentation after verified temporary storage recovery. A separate optional preference writer keeps the last verified value effective until its replacement is read back. | Run two Qt processes. Require zero attempts before one explicit Resume. While the resumed response and preference writer are both held, visit Photos and Activity and measure unchanged FIFO evidence. One verified preference completes independently. |
| Keep the current Photos view when a saved Import becomes readable. | Recheck a recognized temporary read off the event loop. Verify the current saved target and paused FIFO before updating the Import page. | Hold verification while Qt services a heartbeat. Release it and observe the original paused Import with Photos still selected, original state intact, and no new upload command. |
| Let an already running Import continue after interruption. | Verify the persisted active intent, original gallery, FIFO and source bytes. Advance an exact saved receipt locally. A confirmed Cancel stays canceled and a saved Pause awaits Resume. | Restart after the receipt write and require zero replay of the first file. The next unsent file proceeds once, with zero prompts or repeated commands. A dispatch marker without a receipt keeps the whole remaining queue for Review. A late verified result keeps the open Qt page and selection. |
| Check what an update is waiting for while leaving the updater in charge of the operation. | Show the animation in the update dialog. Keep fixed phase and age, the latest observed stage, and the last safe failure in the existing read-only Support report. | Hold discovery and the exact installation checkpoint. Read cached evidence without releasing either worker. Keep one install command and zero launches before the checkpoint completes. |
| Choose the interface or language for the next launch while keeping the current window usable. | Use the same local preference writer outside Qt. Keep the saved effective value until exact readback. A verified write can offer Restart or Later. The existing restart owner protects active capture, and the update gate retains exclusive handoff. | Hold and transiently refuse each preference write. Verify a heartbeat, one internal retry and the exact saved value after release. Later leaves the same running backend and language. Cancel switches the next-launch backend back through the same verified writer. |

Qt Import records running intent once the authorized Start owns a durable FIFO.
Successful completion and confirmed Cancel leave distinct terminal evidence.
Cold recovery requires one exact running record with the same binding, FIFO
order and source hashes. A durable receipt for the original attempt advances
the head locally. Between the pre-dispatch write and an authoritative receipt,
the result remains in Review. A crash before Cancel commits leaves an
unconfirmed decision. Older records without a run witness remain in Review.

## UTC switch during active capture

The maintainer reproduced the switch returning to ON during a live Watcher
and flight recording on installed WinApp 2.0.8, Qt/PySide6, Windows 11 and
MSFS 2024. The private support report records repeated connections and
verified clock corrections on the affected installation. The Qt
`DesktopCapture.set_utc_sync` previously stopped the current UTC request,
then sent a full configuration save through `GuiModeOwner.save` and
`ModeCoordinator.save_and_rebind`. Active upload admission correctly refused
the configuration transition. The rollback then restored UTC demand.
The Tk switch used the same guarded save path on shared configurations.

`watcher/utc_preference.py` now owns the runtime choice for both adapters.
OFF withdraws admission at once. The existing UTC manager drains a call that
has already been admitted and keeps the physical handle until exit. A quicker
OFF/ON sequence can start the newest request once the old handle closes.
The save worker owns a separate, bounded one-boolean file in the local flight
workspace. The file is synced and read back before the save is confirmed.
It uses an independent lease. Protected upload settings and mode transitions
continue through their original admission owner. Watcher, flight recording
and the accepted photo queue keep their existing lifetimes.

The existing GUI polls drive one preference writer. A failed save keeps the
latest runtime choice and reports a passive condition while the writer retries.
A workspace-specific OFF marker in the process environment carries a pending
disable through the app's controlled relaunch. The new process retries the
save and can use the new file on later starts. A legacy configuration supplies
the initial default when the file is absent. A process killed before the
local write succeeds cannot pass an unsaved choice to a later independent
launch. The hosted regressions inject disk and native call failures. Live
SimConnect acceptance of the candidate requires the actual simulator.

The exact checkpoint passed [BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46726600539),
[recovery contracts and 220 focused tests](https://github.com/klusik/PHP_gallery/actions/runs/46726646070),
[both desktop regressions](https://github.com/klusik/PHP_gallery/actions/runs/46726708146),
and [18 predecessor install scenarios](https://github.com/klusik/PHP_gallery/actions/runs/46727539960).

<a id="pinned-pre-change-workload"></a>

[Original pinned pre-change workload](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#pinned-pre-change-workload).

<a id="first-local-follow-up"></a>

## UTC, transport ticket and updater ownership

- **WLA-001/002:** Keep one physical UTC owner and latest eligible demand.
  Stop fences later setters; an admitted native call retains ownership through
  return and close. Resume eligible demand only after real exit.
- **R-001:** Linked cancellation polls retain one fair-gate ticket within the
  total deadline. Physical slot and completion evidence still apply. The
  virtual-clock fixture proves ticket continuity; production starvation is unknown.
- **R-002:** Replace stale queue projections for the same capture. Preserve
  ordered explicit completions and log events. This does not bound that backlog.
- **WLA-016:** Prepare durable updater/ordinary-close checkpoints off the GUI
  under the command fence. Require writer quiescence and verified continuation.

[Pinned evidence and exact limits](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/WINAPP_STABILIZATION.md#first-local-follow-up) retains the pinned native hold, 100-toggle,
Tcl, paused-consumer, worker-rotation and refused-start fixtures. The
checkpoint needed a corresponding Qt transmit journey, additional synchronous
close/admission inventory and real simulator evidence.

<a id="persistence-cache-and-legacy-transport-follow-up"></a>

## Persistence, cache and legacy transport

- **WLA-011:** Bound Activity under its own cooperative sidecar owner. Preserve
  legacy history as read-only seed/fallback. Corruption stays local to Activity;
  Import can commit and verify its ledger while the sidecar writer is held.
- **WLA-005/014:** Foreground full-photo reads can bypass a contended cache.
  Keep explicit preload, cache receipts, content and permission proof, and the
  single physical linked slot. The held thumbnail-fsync fixture covers this.
- **WLA-007:** Bound legacy metadata reads and stream assets within the file
  envelope. Check a monotonic body deadline in bounded slices and tighten
  supported socket timeouts. A wrapper's blocking read can outlive that
  deadline. Refusal can leave a mutation unknown. AI neither assumes rollback
  nor submits a contradictory result after a lost reply.
- **WLA-006:** The owning Settings form delegates its exact draft to the
  asynchronous configuration owner. Only a verified save closes the form or
  starts its requested connection test; failure retains the draft. Fence
  conflicting writes, close, restart, update and applicable Watcher reset while
  pending. AI Save/Start reads fresh state, writes exact changed fields and
  prepares a worker only after an enabled configuration reads back. Secondary
  preference and bootstrap holds still need coverage.
- **WLA-015:** Optional catalogue persistence uses one process-wide daemon,
  one latest pending snapshot and atomic replace. A provider stall can leave
  staging unused. Preserve the last complete catalogue and do not let an
  optional write retain process exit; the held-fsync process fixture checks it.

[Pinned evidence and exact limits](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/WINAPP_STABILIZATION.md#persistence-cache-and-legacy-transport-follow-up) retains the
original per-dialog and retired frontend observations.

<a id="safe-recovery-and-provider-follow-up"></a>

## Startup recovery and bounded provider handling

- **A5, Watcher journal.** A transient I/O error after synchronized atomic
  replacement permits one exact verification read under the same cooperative
  owner. Divergent evidence remains unconfirmed. Restore stages the literal
  comparison row until validation is complete. A failed restore cannot
  authorize an empty initialization. Read-only inspection exposes the validated
  projection while keeping the literal comparison base private to future
  verified writes. No TeX manual impact for these internal storage checks.
- **A5/A8, mixed restart fixture.** A real optional Activity write is held
  while a real Import job and a verified Watcher projection advance. One
  interrupted readback occurs after durable publication of the exact retry
  row. The original source and Finish cutoff cross physical Watcher owner
  replacement, with one injected terminal confirmation and a strict read of
  the completed journal. The harness observes the worker's action counts.
  The original 13-wave, ambiguous lost reply and native GUI cases remain
  separate. No TeX manual impact for this hosted-only evidence extension.
- **A8.4, unattended native restart.** The native fixture holds Activity
  and interrupt a retry-row read after synchronized publication. The first
  owner exits with one receipt and a durable Retry-After at the FIFO head.
  The fixture reverses the two pending paths on disk, leaving the ordered item
  records intact. The second owner restores the original file hash before the
  next upload and resumes the same Finish. A later inventory request loses its
  response and retries before its first upload. The fixture checks terminal
  receipts, original hashes, wire request order and native action counts.
- **A8.5, native restart after a lost upload reply.** The loopback server stores
  the first multipart original and drops the reply. A matching inventory
  observation leaves it uncertain. The real Review and Skip action records the
  first row's disposition while the next row continues to an exact receipt.
  This journey also exercises a held Activity sidecar and a transient queue
  readback failure. No TeX manual impact for this hosted-only case.
- **A6, Qt ordinary startup Finish.** When profile inspection offers a
  recoverable capture, the existing Qt command lane inspects exact saved
  work. The validated session, binding and positive cutoff must still match
  when the existing DesktopCapture finalization owner admits it. Ordinary
  inspection retries transient reads under the original verified binding.
  Both backends keep the verified startup Finish waiting for a durable decision
  on an uncertain head within the existing drain deadline. Later FIFO work
  can then submit and complete under that same finalizer.
  Explicit capture actions and shutdown withdraw the retry before a short
  synchronized admission claim. A claimed operation remains observed as the
  existing owner. Prepared updater or backend-restart continuation keeps
  precedence. Work requiring a new
  grant, stopped work and ambiguous candidates remain in Review. Portable
  tests exercise durable candidate selection. The Qt timer fixture covers
  the owner retry and presentation boundary with injected results.
- **WLA-007, AI JSON failure.** Known pre-dispatch DNS/refusal can return to
  polling. An opaque connection reset, malformed reply, or lost response
  cannot authorize a repeated claim or contradictory completion.
- **WLA-008, AI close.** The worker waits for the physical heartbeat before
  releasing its mode admission. Qt waits for actual worker exit on explicit
  close. A native Qt fixture drives that shell path using a real held thread.
  Tk's bounded process teardown can leave an outstanding server claim. The
  server returns expired claims to the queue. Safely resolving an ambiguous
  request across process exit requires authoritative claim-status evidence in
  the server protocol. No TeX manual impact for the internal test addition.
- **WLA-009, SimBrief.** A single 20-second monotonic budget covers at most
  two identical provider GET attempts. Only transient transport or HTTP
  429 and 502–504 outcomes retry. A valid Retry-After uses the shared delta or
  HTTP-date parser, and the next attempt must fit the same fetch budget.
  The existing 4 MiB body cap remains. A generic blocked resolver or wrapper
  can still outlive its caller; a provider refusal or invalid body is terminal.
  No TeX manual impact for the provider's internal retry budget.
- **WLA-010, Flight Delivery.** Response-body reads use the existing 64 KiB
  limit and one monotonic 180-second budget. A truncated or late response
  goes through the existing report-status reconciliation. The original PDF,
  expected checksum and receipt identity remain authoritative. DNS, headers,
  and sends retain their existing socket behavior.
- **WLA-019, recorder release.** Failed native close keeps the same handle
  and fences sampling and reopen. Shutdown retries that handle with bounded
  delay. The recorder publishes `recording_ended` after close and terminal
  checkpoint readback. A report that depends on that recorder waits for it;
  photo-only drain does not. Fixtures use simulated native release.

<a id="runtime-recovery-follow-up"></a>

## Runtime recovery and owner coordination

- **A6.2/A6.9, Import status.** Tk follows the [same cached FIFO-head status](UPLOADER_QUEUE.md)
  as Qt, including Pause/Cancel precedence, durable retry history and one
  Activity warning per unchanged condition.
- **A6.3, Import controls.** Qt sends Pause, Resume and Cancel to
  the shared worker. The last pre-dispatch check precedes the write-ahead
  marker. Withdrawal preserves the original and retry budget. Resume retains
  the FIFO head; an admitted request owns its receipt path.
- **A6.3/A2.5, deferred close.** See the exact Settings, Watcher startup and
  Finish rows under [Automatic recovery decisions](#automatic-recovery-decisions).
  Qt Settings supplies the command generation and save outcome; refusal
  keeps the draft. Tk re-enters the verified checkpoint via its event pump.
  For either frontend, startup awaits terminal cancellation acknowledgement;
  ordinary Finish shows the pending close action inline.
- **A1.3/A1.4, preferences.** Both startup switches submit just their field to
  Settings. The background owner registers with Windows after verified local
  readback. Save refusal restores the old choice; registry failure preserves
  the saved choice and reports a distinct error. Hosted fixtures hold both
  adapters. Language, backend and thumbnail batch changes use a synced staged
  file and exact destination readback. A late replace error can settle on
  verified bytes; one transient read error allows one more read. Divergence
  refuses without a second replace. No change conveys upload or credential
  authority. Both Settings frontends preserve the thumbnail draft and prior
  effective value if the bounded sharing-refusal retry fails.
- **A1.3/A1.6, Settings lanes.** Tk keeps one freshly verified, explicit
  gallery selection through workspace verification, remote read, retained-work
  checks and publication. The mode owner rejects a superseded view, and
  presentation waits for the result. Qt's Watcher folder picker starts with
  the cached path, submits one field and changes its label only on verified
  readback; a held-writer fixture checks refusal and UI responsiveness. Qt's
  connection label reads the immutable mode snapshot; the read lane checks
  the current mode together with the authenticated test. A held-mode fixture
  rejects legacy test admission from stale API-key presentation. Both
  frontends coalesce repeated API-key selection behind one physical Settings
  writer; upload and installer work remain fenced until readback. Tcl
  callbacks and Qt Activity remain responsive. After a successful explicit
  Tk connection test, Settings validates the accepted endpoint spelling and publishes its route
  under the same deferred-close path. The endpoint updates after readback and
  any newer unsaved edit survives. These internal lane moves have no TeX
  manual impact.
- **A2.2.** The shared Finish regression holds a real recorder in native
  close. Analysis waits for its verified terminal checkpoint. The same Finish
  proceeds on release and leaves an empty session without a rendered report.
- **A2.3.** A verified empty AI queue response permits a later poll. A failed
  claim can retry after evidence that it never reached dispatch. On a
  recovery-capable server, the exact durable attempt lets the worker reconcile
  a prior claim that commits after a status read. A submitted completion keeps
  its original direction until authoritative status resolves it. An explicit
  old-server capability refusal preserves the established legacy protocol when
  no pending recovery attempt exists. A temporary capability outage stays
  passive and retries under one cancellable owner.
- **A6.7 and A1.5.** The existing Tk and Qt updater dialogs animate an
  indeterminate indicator during verified installation preparation. The byte
  progress bar remains reserved for downloads. Terminal handoff, failure and
  shutdown clear the animation through the existing UI owners.
- **A6.7, UTC Support.** Both reports show effective versus pending UTC,
  actual writer, elapsed time and next delay from cached facts without sidecar
  or simulator I/O. No TeX manual impact.
- **A5.1/A6.2, Activity isolation.** One delayed attempt reuses the whole
  optional snapshot after filesystem denial without duplicating events.
  Accepted-work storage and report finalization remain independent.
- **A3.3, retry clocks.** Apply the [queue retry contract](UPLOADER_QUEUE.md#rate-limits-and-automatic-continuation).
  This includes safe inventory refusal with valid HTTP 503 Retry-After.
  Fixtures move wall time both ways and check status and FIFO order. Reject
  duplicated/folded hints; accept all three HTTP-date forms, including
  fixed-width asctime in implicit UTC. [RFC 9110 §5.6.7](https://www.rfc-editor.org/rfc/rfc9110.html#section-5.6.7).
- **A5.2/A5.4, ledger envelopes.** Apply the [accepted-work publication
  contract](UPLOADER_QUEUE.md#ownership-and-durable-admission). The repeated
  large-Import fixture measures full snapshot bytes and compares exact
  histories across fresh store and binding owners.
- **A4 and A6.** The active Qt Photos viewport retains its rendered
  thumbnails across a typed temporary read failure. `GalleryThumbnailRetry`
  owns the validated server delay, physical release witness and bounded backoff.
  Qt asks it for the next wake and uses its native timer to resume
  missing thumbnails. Consecutive temporary failures increase the local wait up
  to thirty seconds. Gallery ownership changes retire stale retries. An
  unclassified error retains its existing safety boundary.
  In Qt, the Lightbox retains the gallery's pending thumbnail retry while the
  foreground detail uses its own lane. Transient empty grid geometry during
  visibility or scroll restoration preserves the last mounted viewport. The
  gallery and workspace owners still retire data on actual ownership changes.
  No TeX manual impact for automatic recovery within the existing Photos view.
- **A4.2 and A6.2.** Qt refresh keeps mounted catalogue rows and selection
  for the same live session and gallery. A verified read-only catalogue throttle
  uses the shared retry policy and rechecks the exact authorization after its
  delay and lane release. Changing the gallery or session clears the prior rows.
- **A5.** The flight session plan, saved report receipts and restart checkpoint
  now require file synchronization and exact readback at their publication
  owners. A failed local receipt save preserves report identity for the same
  status-first recovery on the next attempt.
- **A5.4 and A5.5.** The report renderer reuses only a regular, non-redirected
  PDF at the recorded output path. A redirected path is replaced in the report
  workspace after rendering. The external source remains intact. Separately,
  an Import job's confirmed receipt repairs its lagging queue journal on the
  next worker entry, with the original path, target and attempt kept intact.
  The saved outcome must have a dispatched attempt, matching source digest
  and verified one-item receipt. A missing receipt or inventory-only duplicate
  leaves the original and pending journal untouched for review.

### Journal storage interruptions and recovery evidence

- The Watcher reads the named local journal and repair witness through a stable
  regular-file handle. It rejects offline, redirected, multiply linked or
  replaced entries before accepting their contents. An older forensic copy
  cannot authorize upload if the primary is truncated, malformed or missing.
- Disk exhaustion before witness publication leaves the literal damaged journal
  in place. A denied primary replace leaves the verified witness and exact
  original sources intact. A replacement owner rechecks membership and all
  dispositions before restoring order and the saved retry deadline.
- An exact active-capture scope identifies which absent journal to recheck for
  the original Finish. Positive authorization still requires the live journal,
  saved session, binding and verified cutoff. Tk keeps one exact plan and
  source-scope witness past its initial window. Qt can briefly retry full profile
  admission off the event loop for up to two seconds before its first window.
  If that interval elapses, the same observer continues in the open Qt shell
  with one reader and monotonic delays growing from two to thirty seconds.
  The existing Photos view, Activity and Settings widget remain live. Once the
  exact current profile verifies, the shell mounts Watcher and Import and
  passes the pinned Finish session and cutoff to the existing command owner.
  If the original linked target has no live session, the command owner can
  restore only the same saved grant and must verify the saved Finish again
  before dispatch. A revoked or replaced grant leaves the exact queue retained.
  An explicit close withdraws an unadmitted result. A changed binding or scope,
  an ambiguous session or retained Stop keeps the original available for review.
- After a synchronized replace, Import and continuation can re-read the
  complete intended row once under the original accepted-work owner. A
  divergent row remains unconfirmed. This path publishes no second write or
  new nonce. An explicit Import Pause is a separate revision of the accepted
  job. Legacy records without that intent keep the existing Review path.
  At Resume, a known temporary primary, binding or FIFO read refusal causes
  another observation of the same job from the original profile. It does
  not clear Pause or admit a transfer. The worker must still revalidate
  the exact job before it can dispatch.
- An unreadable or missing Import primary can be repaired only if independent
  current evidence identifies the complete accepted source list and order,
  exact destination and scope, and every dispatched item's attempt and
  outcome. If an interruption occurs between the write-ahead dispatch marker
  and confirmed receipt, the mark alone cannot resolve the outcome. Keep
  originals and the remaining state in Review. Apply the same proof standard
  to a missing continuation nonce or lost terminal recorder checkpoint.
- The disk and permission fixtures inject the fault in private workspaces.
  They establish byte and ownership behavior at the corresponding seams.
  Windows provider callbacks, removable and network disconnects, and Cloud
  Files recall require disposable mounts on the corresponding real host.

[Original retired toolkit fixture paths and edge cases](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#automatic-recovery-decisions).

## Automatic recovery decisions

| State and authority | Automatic action | Condition for awaiting review |
| --- | --- | --- |
| Source temporarily unavailable or unchanged FIFO head refused before dispatch | Retain exact generation and retry on the existing cadence, honoring the durable Retry-After floor | Source generation, destination, or accepted order can no longer be proved |
| Response lost after dispatch | Reconcile only an exact supported operation or report receipt, with source, target and identity preserved | A matching receipt for the exact source generation, target and operation identity releases that item. Otherwise retain it for Review; a timeout or later successful retry is not proof that the first dispatch failed |
| Watcher, Import job or continuation replace synced but first read failed | Re-read under the same cooperative writer and adopt only the complete intended row | Persistently unreadable or divergent evidence retains its bytes and blocks mutation |
| Read-only projection differs from literal journal | Present verified normalization and compare the next write with the literal file | Malformed original evidence prevents a new empty baseline |
| Version-two Watcher pending paths appear out of order | Confirm identical path counts, sync and read back the exact damaged journal into one bounded `.watch-drain-repair-witness` in the session, then restore and verify the FIFO order | A temporary witness or publication failure leaves the primary retryable. Changed membership or invalid item/order evidence blocks repair. The witness carries no replay authority |
| Pending startup Finish with proven original binding and single session | Retry transient inspection with one reader. Qt keeps observing an exact armed missing journal after the window opens and admit the same verified Finish once | Explicit interruption, force finish, target or scope change, or multiple possible sessions |
| Accepted Import at restart | Passively restore the exact accepted job, original binding, source selection and journal; never infer work from Activity history or a temp file | Retry is available only after exact binding/source/order validation. A missing order is recoverable only from an untouched one-file predecessor; otherwise retain the job for Review. A confirmed receipt may repair the journal only when it matches the exact accepted item |
| Explicitly paused Import at restart | Restore the job and pause without starting an upload. One Resume retries a recognized temporary read refusal in the job state, binding or FIFO. Each attempt releases its mode lease before retrying. The admitted worker revalidates the original scope, sources and order | Missing or divergent journal, binding, scope or receipt retains the pause. Abandoned preparation, stale workers and ordinary Retry have no authority to clear it |
| Import-only profile verification refused at Qt startup | Leave Photos and local history available. Re-observe the saved job, run intent or pause revision, binding and FIFO without opening another page | A divergent or unreadable authority cannot admit the job. A verified pause still awaits explicit Resume |
| One previously running Import can be verified at Qt startup | Continue the original FIFO under fresh owner admission. Reconcile exact durable receipts locally before dispatching provably unsent sources | Confirmed Cancel, explicit Pause, missing run witness, changed source or target, and unresolved dispatch retain their existing safe states |
| Legacy accepted upload with an uncertain dispatch | Retain the accepted source and block automatic replay | Release only after Review records a matching exact receipt or an explicit user disposition for that item. Local timeout, process restart, or a later server response without matching identity does not release it |
| Legacy AI claim or completion response is ambiguous | Withdraw further claims and keep the mode owner for any live heartbeat | A restart alone cannot establish the previous result. The legacy server's current claim and expiry still govern it |
| Accepted Import temporarily waiting on its current head | Show cached reason and retry time and recover under the same worker | Pause or Cancel retains precedence. An ambiguous upload opens the existing review path |
| Report delivery reply lost | Query status using the exact report ID, original checksum and size. Adopt a verified receipt | Unresolved upload preserves the local PDF and original delivery identity |
| Installer or ordinary restart checkpoint | Retain active writers until drain and durable exact continuation verify | Unconfirmed nonce, old live owner, or failed publication holds handoff |
| Explicit Qt Restart or Exit while its Settings operation remains active | Keep one request and observe readiness for the exact Settings generation. After verified completion, re-enter normal close admission | A failed save, replaced generation or competing owner invalidates the request. A later explicit close choice supersedes the earlier one. Provider and installed acceptance need separate evidence |
| Explicit Qt Exit or Restart during Watcher startup | Request cancellation of that exact startup. Re-enter ordinary close after its terminal acknowledgement | A newer startup generation or another conflicting owner requires fresh admission |
| Explicit Qt Exit or Restart during ordinary Finish | Retain the latest explicit close choice and proceed when the same finalizer completes and releases its owners, including verified closure of its temporary Gallery access | A failed, cancelled or replaced finalizer, or a competing write owner, withdraws the deferred close. An unresolved key keeps the existing scoped retry or review reachable |
| Explicit Qt Exit or Restart while only the UTC handle is draining | Retain the latest close choice, keep the event loop responsive and resume ordinary close after the exact UTC reservation releases | A changed UTC demand or reservation, a paused recorder still holding its native handle, or another admitted owner requires fresh close admission |
| Explicit Qt Exit or Restart while a link command is writing | Wait for that exact credential owner to release. Re-enter ordinary close once if it was the sole blocker | A competing writer or another link generation invalidates the pending close. Pending permission checks can be withdrawn before any credential write is admitted |
| Confirmed Qt Watcher Reset while a UTC setter still owns its call | Withdraw further corrections. Leave the event loop available while the Reset command waits for native release, then clean only the owned queue | A live writer continues to own its operation. Screenshot originals remain available across the exact Reset |
| Qt Flight preference readback after a choice or Watcher Reset | Read the flight settings on the same command lane. An unreadable result keeps the last known choices visible with one inline status | Other Watcher completions use their cached presentation. Preference publication and recorder authority remain with their current owner |
| The current UTC preference is not yet durable | Keep the latest explicit runtime choice, retry its local sidecar on one writer and clear the pending condition after exact readback. Support reads the timing without touching the sidecar | A controlled restart carries pending OFF. A cold launch after forced loss can only observe durable evidence |
| Thumbnail batch preference hits a proven temporary file lock | Retry the same latest choice on one local writer. Verify it before making it effective | After the bounded attempts or a permanent refusal, leave the draft editable and keep the last verified value in use |
| Qt next-launch interface choice hits a proven temporary file lock | Keep the prior verified value and save the exact new choice off the event loop. Retry without an extra confirmation. Let the existing restart owner apply it after readback | Keep the draft available on permanent refusal. Existing Exit, Restart and installer handoff retain priority |
| Qt close granted while optional Activity is writing | Observe the existing bounded flush budget on the Qt timer and recheck close admission before retiring the writer | A newly conflicting protected owner can still refuse closure. Activity remains writable if closure is refused |
| UTC/recorder close or admitted AI heartbeat still physical | Stop new work and retain the current resource owner while unrelated work uses its own path | The dependent action remains pending while native or network release is unknown |
| Linked credential no longer fresh | Use supported refresh under the exact existing issuer, account and scope | Expired or revoked consent requires explicit authorization |
| Temporary saved-link discovery or refresh failure | Qt uses one bounded safe retry after physical release. Refresh retries the original grant only after proven no dispatch and rollback of its local rotation fence | A dispatched refresh with an unconfirmed outcome stays fenced. New consent remains explicit |
| AI claim or completion reply lost on a recovery-capable server | Read status for the exact saved attempt. Reissue only the same supported claim request. Once a completion has been attempted, observe its result until the original lease resolves | Missing protocol support, changed credential scope or unverifiable local or server state holds the previous attempt. Stop withdraws further admission |
| Contended optional Photos cache or Activity sidecar | Read through the existing authorized path or continue accepted-work storage under its separate owner | If current authorizing evidence is unavailable, the request remains fenced |
| Visible thumbnails partially loaded when a temporary read fails | Keep admitted pixels and retry missing visible rows on one backoff timer after the prior request retires. Honor valid Retry-After | Unknown server pause, unclassifiable response or expired authority remains fenced |
| Qt album reads temporarily fail while the same gallery is open | Keep that gallery and retry after the monotonic delay and physical release. Preserve current selection and still-authorized Lightbox content | An album or session replacement withdraws the old retry. Refused authorization and unclassified responses require their existing scoped actions |
| Qt Lightbox opens while the same gallery has a pending thumbnail retry | Serve the selected authorized detail independently. Keep the existing thumbnail deadline and physical-release witness, and resume the original retry when the Lightbox closes | Leaving the gallery or changing the session invalidates its saved retry. An old detail result cannot replace the current photo |
| Stale UI generation or late worker callback | Ignore or dispose obsolete presentation while preserving the original physical outcome | A live mutating owner may release only after its own confirmed completion |
| Import completion event is lost or its mailbox is full | After physical worker exit, use the worker's cached terminal outcome for the exact accepted job and generation. Apply the same completion or durable Pause presentation as the delivered event | Absent or mismatched terminal evidence keeps the accepted work available for review |
| Operator requests deletion, abandonment, or new authority | Preserve the current sources, accepted queue and existing grant while awaiting the existing scoped decision | Execute only the confirmed action for the exact object, destination and account |

### User decisions and retained work

The following decisions use the existing Watcher Review, Import history,
Flight report, connection, and update surfaces. Each decision applies to the
identified item or operation. Unrelated admitted work is available while its
own authority permits.

| Condition that needs attention | Evidence or decision that releases it | Work preserved while waiting |
| --- | --- | --- |
| Watcher or Import sent a photo and lost the reply | Adopt the exact server receipt when available. Review can acknowledge, retain or resolve the identified item according to the existing upload rules. Explicitly choosing a disposition applies only to that item. | The original bytes, destination, accepted order and dispatch evidence. |
| The available journal cannot prove accepted membership, order or identity | Restore only from a matching durable queue, exact receipt or verified recoverable journal. Use Review for entries whose disposition still requires a decision. A new baseline requires the existing explicit reset or discard action. | The damaged evidence, original files and unresolved queue. |
| The Watcher or Import account, target or source generation differs from its accepted binding | Verify the original scope or use its existing scoped review and selection workflow. An unrelated local credential, visible gallery or same filename cannot satisfy ownership. | The accepted binding, original selection and any confirmed receipts. |
| Temporary gallery access closure or credential rotation has an uncertain result | Observe supported exact status or leave the original access fenced. When another authorization is necessary, ask once for the exact site and granted scope through its existing connection action. | Existing consent and accepted work. Scoped local cleanup remains available when its prerequisites are verified. |
| Another process or native owner still holds the exact write or capture boundary | Wait for physical release. The other process can finish or release its own work. The observer retains the original admitted command where it can verify its scope. | The existing owner, its actual write authority and the dependent work. |
| Report delivery has no verified remote receipt, or its recorder is still releasing | Continue a verified report after its terminal recorder checkpoint. The existing Flight report choices can keep a local report or decline further delivery when permitted. | Session samples, local draft or PDF, and report delivery identity. |
| An update cannot prove its checkpoint, trusted installer or helper handoff | Wait where the current owner is only draining. A failed verification leaves the existing update or recovery surface available after revalidating its inputs. | The running app, its installed version and accepted capture or upload work. |
| The user asks for an irreversible deletion, abandonment or force finish | Confirm the named action on the identified work. The existing recovery surfaces describe the consequence and keep safe alternatives available. | The previous accepted state and originals until that scoped action is confirmed. |

## Adjacent entry points reviewed

| Entry point | Ownership and verification | Open boundary |
| --- | --- | --- |
| Command-line `--once` | `launcher.run_once` obtains fresh legacy admission, acquires the profile lease and upload pipeline, then checks retained folder overlap before scanning. The `test_once_*` cases cover startup refusal, retained overlap, failure release, fresh request admission and physical pending transport. A still-live transport keeps the mode and profile authority while the CLI reports the wait once. | The CLI has its own resumable queue and receives no GUI pending command. A provider whose request cannot return still holds that queue's write admission. |
| Tk and Qt close, restart, and close-to-tray | Close-to-tray is a separate explicit choice. Tk `shutdown.py:close` and Qt `qt_application.py:closeEvent` keep the known Settings, Watcher startup or Finish generation and recheck it after physical release. Optional window geometry uses the shared `AsyncLayoutWriter`, which publishes behind its separate profile lease. Ordinary close observes the last submission on the GUI loop and seals the old writer before handoff. | The optional close wait is bounded. An already leased write can finish before its successor publishes. Queued old samples are withdrawn. A missing optional layout never grants or affects accepted-work authority. |
| Tk and Qt UTC toggle and protected Settings save | Tk `watcher.py` and Qt `DesktopCapture.set_utc_sync` give OFF directly to the shared runtime preference. The worker must release native ownership before the latest ON can start. Readback refusal leaves the explicit runtime choice pending. Both backends keep identity and vault changes under `GuiModeOwner.save` and `ModeCoordinator.save_and_rebind`. | A cold launch after forced process loss can use only a durable preference. Non-UTC Settings callbacks and installed simulator acceptance need separate coverage. |
| Tk and Qt installer preparation | Tk `UpdateController` and `QtUpdater` use their existing checkpoint owner before the closed-process handoff. A failed, cancelled or stale worker cannot launch the helper. The installer remains tied to its verified size, digest and source. | Installed handoff is qualified for the documented predecessor pairs. A held optional window-layout write and real OS/provider release require separate evidence. |
| Qt foreground detail, thumbnails and preload | Active reads retain their physical `QtReadLane`. The presentation generation can withdraw results and keep one replacement request. Foreground detail can use its authorized transport without the contended optional thumbnail cache. Native fixtures verify stale-photo rejection, callback failure and saturated data delivery. | Work sharing one active lane or authenticated issuer capacity waits for that owner. The independent detail path still obeys permission and rendition checks. |
| Qt preload start is refused before thread entry | Retry the same gallery, grant and retention choice once under the shared Photos limit. If entry already occurred, observe the exact worker through its terminal snapshot | Repeated refusal settles with one inline status. Prior entry consumes the existing admission and is never retried |
| Import startup, receipt repair and explicit Pause | `inspect_gui_profile_work()` distinguishes a preflight draft, a bound accepted job and an unknown target or FIFO. `ManualUploadThread.request_persistent_pause()` fences the next dispatch. Tk and Qt restore a saved pause and expose Resume for that exact job. The accepted-work owner clears the pause only after it verifies the saved revision, binding, scope and FIFO. | Startup cannot infer a Pause from a legacy record. A matching durable receipt can repair a lagging journal head. Ambiguous or changed evidence retains the original work for Review. |

## Persistence evidence and recovery boundaries

| Owner | Authority at recovery | Boundary and remaining proof |
| --- | --- | --- |
| Flight Recorder | Canonical `session.json` and complete chronological `samples.jsonl` for the same session. Complete rows can be ahead of the canonical sample count. Report analysis requires the recorder's separately verified terminal checkpoint. | A newer `session.json.tmp` remains a witness. Native release and storage durability across power loss need physical evidence. |
| Flight Report delivery | The saved session plan and `completion.json`, the original edition identity, the PDF hash and size, and the target-bound receipt in `upload-receipts.json`. A matching remote status can recover an interrupted local receipt publication. | Cached PDFs and staging files carry the original bytes. Only an exact receipt acknowledges delivery. A different or absent status for a previously acknowledged edition holds delivery for Review. Live provider recovery requires separate evidence. |
| Accepted Import and its FIFO | `upload_state.json` and the durable target-bound record in `flights/import-bindings.json`. A confirmed per-item result can repair the exact dispatched head only with the same original, digest, attempt and target. | Activity history, an inventory duplicate and in-memory progress cannot authorize another dispatch. Process-loss durability after real removable-storage disconnection needs physical evidence. |
| Ordinary and updater continuation | Separate `WatcherContinuation` records under the profile workspace lease. Exact session and target, original mode and consent, nonce and readback establish one-use resume admission. | A progress event or staging file leaves the original retained. Installed process replacement and external helper handoff remain part of the installed qualification. |
| AI recovery intent | Verified local attempt identity and submission phase plus the server's exact credential-bound record and per-key admission floor. Use the matching credential and recovery protocol while a record remains unresolved. Completion leaves a non-secret local witness until the server confirms the result or expiry. | Unknown outcomes block new claims. A newer active job, a locally assumed timeout or an unsupported server cannot release the old attempt. Client uses the same legacy mode only when no recovery record exists. |

No TeX manual impact for exercising the recorder publication boundary. The
fixture checks restart against the unchanged persistence protocol.
No TeX manual impact for the adjacent-entry review and the new assertions for
the existing Photos and Import recovery behavior.
The restart fixture interrupts readback only in the stage that receives its
planned HTTP 429. The unattended stage then restores the saved retry record,
repairs the projection, and observes the separate dropped inventory response.
The deadline and all source, wire-order and intervention assertions remain in
force. No TeX manual impact for timing the injected storage refusal.
The native Tk review fixture also collects closed widget cycles on its GUI
thread. Windows run 46819529149 observed later finalization spending its
dispatch deadline in the destructor of variables left by earlier Tk scenes.
The new cleanup keeps the same test inventory and timeouts. [Runner evidence](https://github.com/klusik/PHP_gallery/actions/runs/46819529149).
No TeX manual impact for distributing the existing liveness registry across two
hosted runners.
No TeX manual impact for the cancelled-startup event-batch fixture. It checks
the existing Tk close behavior without adding a control or procedure.

## Runtime resource ownership

These are source envelopes and the observations available from the registered
fixtures. A service, filesystem or native call can still hold its existing
owner beyond a caller deadline.

| Resource | Current envelope and owner | Observations and remaining evidence |
| --- | --- | --- |
| Tk Watcher and Activity delivery | `TkCaptureEventQueue` keeps one replaceable current-worker queue projection. Its lossless control FIFO has no size cap. `TkEventPump` owns one pending drain and processes at most 64 items or 8 ms of work between items per turn. | The paused-consumer fixture offers 1,000 projections, checks one remains and verifies control order. Lossless backlog age over a virtual day is unmeasured. |
| Qt Watcher and read delivery | `CaptureEventMailbox` has 256 entries and reserves 16 from presentation observations. `QtReadLane` retains one current and one replacement request, four buffered data values and a separate terminal result. | Native Qt drained 256 queued events after three virtual days with a heartbeat. The oldest measured event was 259,200 seconds old. The Import workload separately samples the application's read lanes and their owned queues. |
| Qt Import and AI events and snapshots | `QtImport` and `QtAI` each use a 64-entry event queue and a native polling timer. The Import worker publishes a latest presentation snapshot, with row patches tied to the exact job, generation and revision. | The endurance run measures the Import event high-water and age along with the live and durable work counts. AI is observed while idle. |
| Qt timers and Photos retention | Capture, Import, AI, Photos and the shell keep their timers attached to their Qt owners. Photos caps its decoded thumbnail cache by entry count and retained bytes. The viewport and metadata caches use separate owners. | The endurance samples count application-owned timers and measurable cache entries. Qt's internal signal backlog and platform allocations require separate instrumentation. |
| Photos view callbacks and retry timers | Tk workspace retries own one `after` callback for catalogue paging. The connected view's scope and generation guard each retry. A view teardown withdraws its callbacks and timers. | The native Tk fixture samples callback count and registry bytes during five reopen cycles and checks for surviving Tcl commands, callbacks or views after teardown. This measures toolkit registration memory. |
| Native integrations and executors | UTC and the flight recorder retain the actual simulator owner until it exits. Linked mutations retain the serialized session and primary transport owners until physical completion. Independent eligible reads use fixed admission capacity. | Hosted barriers cover held native writes, recorder close and held network phases. The Import endurance report samples Python and native thread counts, the Qt pool and descendant processes while both fixture faults are active. Real simulator reconnect still needs the installed provider. |
| Optional Activity and catalogue writes | `ActivityWriter` keeps one worker with a queue bounded by the selected history count. The persisted Activity sidecar allows at most 5,000 events and 64 MiB. `GalleryCatalogueWriter` keeps a current and coalesced pending write for snapshots bounded to 10,000 rows and 8 MiB each. | The held-write and process-exit fixtures preserve accepted-work storage and complete snapshot bytes. Orphan staging-file counts across repeated process loss are unmeasured. |
| Accepted Watcher and Import bytes | `WatchQueueStore` retains accepted entries in an exact, bounded journal and at most one bounded diagnostic witness per repaired session. The accepted Import store has a separate 256 MiB read/modify/write envelope. | The Watcher capacity case records serialized journal bytes at 19,900 generations. The repeated Import fixture separately measures retained history and write amplification. Profile-wide storage consumption with long-lived archives remains unmeasured. |

The mixed Watcher workload advances 10,805.5 virtual seconds and records
durable acknowledgements, original bytes and the interval from transport
release to the final acknowledgement. At its existing wave boundaries the
fixture also samples the oldest pending original, time since a terminal
disposition, unconsumed worker events, added threads and child processes.
These are measurements of the fixture's queue without a GUI consumer.
`WatchHealthSnapshot` separately derives the live UI's progress age and
blocking owner from cached facts. The six virtual Import days and navigation
checkpoints provide separate measurements. The native Tk and Qt restart
children record callback or timer counts, worker counts, and owned profile
bytes across six completed navigation cycles. The Qt resume fixture also holds
the exact active Import response while an independent Settings writer retries.
Photos and Activity sample live owners, timers, widgets and profile bytes while
both are held. Support projects cached Import phase ages at two virtual days
without advancing the real retry or event-loop clocks. FIFO bytes and dispatch
count stay stable until the fixture releases the request.
The same resumed Qt Import then holds two pre-send inventory failures for its
last original. It records Settings and Photos heartbeats, the exact retry
marker, the same Import owner, the pending FIFO and the actual dispatch count.
The existing navigation snapshots continue to measure timers, workers and
profile bytes after the Import settles.

For A7.1 the separate native Qt endurance stage starts one reviewed six-file
Import and provokes one pre-send inventory failure per file. A held Activity
write overlaps the retry rounds. The existing journal and consumer clocks
advance six virtual days while Qt event dispatch and physical thread waits
keep their real clocks. The artifact records real queue admission and drain,
the last verified progress, the preserved order, worker and child counts,
retained profile bytes and the observed user commands. The measurement covers
those controlled faults in the disposable Windows runner. Physical network,
storage and simulator behavior still require their respective providers.

The first hosted run exposed Qt Import workspace and Activity wiring after
the return from the startup recovery guard. The common attachment method now
mounts the panel and connects its signals when Import is available at launch
or becomes available during profile recovery. The hosted workload requires a
visible Start control in the actual workspace and an observed Activity append.
[First hosted reproduction](https://github.com/klusik/PHP_gallery/actions/runs/46930763395/job/143638439426).

No TeX manual impact. The fix restores the documented Import workspace and
the test exercises it through GitHub Actions.

The [Windows workload in run 46807958882](https://github.com/klusik/PHP_gallery/actions/runs/46807958882/attempts/1)
measured up to three extra threads, zero child processes, 61 buffered
worker events and 44 pending originals. The 54,636-byte peak journal held
52 terminal dispositions and 39 verified receipts with zero duplicate
dispatch. The oldest waiting original reached 9,005 virtual seconds.

## Finding-to-test crosswalk

The [exact finding-to-test mapping](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#finding-to-test-crosswalk)
records all case names and excludes later qualification. The 205-selector
Windows replay at `f59498d09c439bb2ab977ad71d1254724a1b4a03` preserves its
selector manifest as `winapp-selected-ids.json`. [Focused replay](https://github.com/klusik/PHP_gallery/actions/runs/46690549713/attempts/2).

| Finding | Scoped observation | Remaining scope |
| --- | --- | --- |
| WLA-001 | Held UTC transmit and native Qt heartbeat | Full entry-point parity and physical MSFS. |
| WLA-002 | Single physical owner through held native open/close and delayed start refusal | Simulator and driver behavior is external. |
| WLA-003 | Post-admission start error and ambiguous loopback upload retain ownership | The global physical gate is an intentional mutation and credential fence. A held resolver can delay another session. |
| WLA-004 | Construction failure, stale callbacks, bounded mailbox and independent terminal publication | A live predecessor can still retain its lane. |
| WLA-005 | Authorized full detail bypasses optional filesystem contention | The authorized network path still observes physical transport contention. |
| WLA-006 | Explicit Settings save with responsive event loop | Complete bootstrap, secondary preferences and held vault parity are open. |
| WLA-007 | Bounded legacy response, ambiguous claim stops polling, no contradictory completion | Platform DNS, blocked headers and opaque wrappers can outlive body observation. |
| WLA-008 | Physical heartbeat retains AI mode owner | Process exit requires server-side claim evidence to resolve the last request. |
| WLA-009 | SimBrief shared deadline and eligible GET retry | Provider I/O is injected. |
| WLA-010 | Slow report reply with exact receipt reconciliation | Only a verified target/report/checksum outcome authorizes a result. |
| WLA-011 | Held optional Activity while accepted Import publishes and reads back | Optional history still follows its independent capacity policy. |
| WLA-012 | Journal admission reserve and malformed-read fence | Long Import history growth and complete crash-boundary coverage remain open. |
| WLA-013 | Disposed Qt Music callback guarded; native Tk detail/slideshow passed | Tk Photos worker and callback fault coverage is partial. |
| WLA-014 | Authorized full detail bypass and rendition boundary | Thumbnail/batch eviction, authorization and exact media proof retain their existing owners. |
| WLA-015 | One coalesced latest catalogue slot and process exit despite optional write | Interruption can retain the sole in-progress staging file. |
| WLA-016 | Held workspace check during Tk close and updater progress | Held cancellation and all configuration/layout/vault stages remain open. |
| WLA-017 | Responsive cancel and retained exact `.part` writer | A physical provider/OS stall can still outlast the caller. |
| WLA-018 | Updater post-admission start error and delayed refused linked target | Other start paths have their own ownership contracts. |
| WLA-019 | Recorder retained through failed close and dependent report waits for checkpoint | A persistent native failure retains the dependency. |
| R-001 | Synthetic ticket competition, stable ticket and preloads yield | Production starvation and accepted-upload reorder were never established. |
| R-002 | Paused Tk consumer; replaceable snapshots coalesce without control reorder | Bounding the generic lossless stream needs explicit producer semantics. |

## HTTP owner boundaries

The table records source limits, not provider or installed-runtime qualification.
“Socket” means a connect/read inactivity timeout unless the row says the code
also enforces a monotonic total. “Caller” is the operation that may give up
waiting; “physical” is the owner that still holds a socket, file or process.

| Owner and source | Socket, caller and total time | Size and retry | Cancellation and physical completion |
| --- | --- | --- | --- |
| Linked control, identity, token refresh and gallery requests (`linking/session_lifecycle.py:_request`, `linking/transport.py:_request_json`, `offline_linking.py:rotate_offline_access`) | Socket inactivity: 8 s per operation. Transport total: 12 s including fair global-slot admission, DNS, TLS and response. Session admission: up to 20 s before renewal and request. An expired session renews before the protected request, so the two transport budgets can be sequential. Offline refresh then verifies identity using a second request; there is no aggregate refresh-plus-identity deadline. | Default JSON 8 KiB; gallery list 192 KiB; complete tree 4 MiB; picker 512 KiB; gallery edit 512 KiB; upload/inventory response 4 MiB. Offline refresh and identity each use the 8 KiB default. | Linked caller cancellation/deadline is polled every 100 ms and closes the tracked socket best effort. Once admitted, the daemon worker retains the global slot until the request physically finishes; DNS resolution has no direct cancellation. Session renewal uses the session-wide close event. Offline refresh is protected by a durable rotation fence. |
| Linked gallery inventory (`linking/session_gallery.py:inventory`) | Separate 30 s monotonic workflow cutoff checked before and after each batch. Each started request still has session admission up to 20 s and a 12 s transport total, plus any required renewal; after workflow expiry no later batch begins and late results are rejected. | Request ≤2 MiB; up to 5000 candidates; batches of at most 8 matches and 128 MiB declared candidate bytes; response ≤4 MiB. | The operation event is passed into each linked request. Any admitted physical worker keeps its slot until completion, even if the 30 s workflow has returned. |
| Linked native media (`linking/session_media_access.py:_media_read`, `linking/media.py`) | Same 20 s session admission, 8 s socket inactivity and 12 s transport total; a containing operation deadline can tighten these bounds. Thumbnail groups use a 32 s operation deadline and at most two attempts for eligible transient pre-frame failures. | Binary media ≤16 MiB; thumbnail batch response ≤8 MiB, image item ≤16 MiB, streamed in bounded 8 KiB slices; metadata has route-specific caps. | Viewer cancellation revokes result publication and closes the tracked socket best effort. The worker keeps the global physical slot until actual completion. Batch retry stops after delivered frames or cancellation. |
| Linked upload (`linking/transport.py:_upload_deadline_seconds`, `linking/transport.py:_run_linking_transport`, `linked_upload.py`) | Socket inactivity: 180 s. Whole transport deadline is exact multipart body length / 32 KiB/s plus 30 s setup grace, floored at 180 s and capped at 24 h; global-slot wait is included. | Source file ≤32 GiB; exact multipart length; JSON response ≤4 MiB. No automatic mutation replay. | Cancellation/deadline returns the caller and closes the tracked socket best effort; the admitted worker retains the global slot until physical completion. A retry requires exact outcome evidence. |
| Legacy Gallery API and refresh (`http_transport.py:_gallery_key_open`, `post_json_resolved`, `post_binary_to_file`, `RemoteInventorySession.refresh`) | Default socket inactivity: 180 s, with caller overrides. Body reads have a separate monotonic deadline equal to the supplied timeout and check each ≤64 KiB slice; exposed sockets are tightened to remaining time. DNS, request send, response headers, opaque blocking wrappers and filesystem writes have no encompassing deadline. A route fallback can consume a fresh request/body budget for a second endpoint. Refresh uses `min(180, max(10, refresh interval))` per request; there is no combined refresh workflow deadline. | JSON and error body ≤4 MiB; legacy binary response uses the existing 32 GiB transfer limit. Upload request uses its existing file envelope. | No generic cancellation signal or physical-completion event; calls are synchronous within their worker. Watcher single-dispatch avoids legacy endpoint fallback. A pre-dispatch failure is distinct from an ambiguous post-dispatch mutation; legacy manual inventory reconciliation is a separate explicit operation. |
| Legacy AI claim, completion, heartbeat and asset (`ai/worker.py`, `ai/heartbeat.py`, `http_transport.py`) | Claim, completion and failure-report calls use 60 s socket/body limits; heartbeat uses 30 s; assigned asset download uses the legacy 180 s default. These are per-request limits, not an aggregate job deadline. | JSON ≤4 MiB; asset response ≤32 GiB, streamed to a file in bounded slices. | Stop prevents new claims, not a current HTTP operation. A missing completion reply retains the server claim and does not report success again. The heartbeat is stopped and joined; while it remains alive the AI worker retains its mode lease. |
| Local AI providers (`ai/image_analysis.py:analyze_with_ollama`, `analyze_with_external_command`) | Ollama uses a 1800 s socket inactivity timeout; no monotonic total is enforced, so a slow body can take multiple socket intervals. The external analyzer subprocess has a 1800 s process timeout. | Ollama response ≤4 MiB; non-streamed provider result. External command stdout is parsed as JSON after process completion; no separate output-size cap is enforced here. | Provider calls are synchronous in the AI worker. Stop does not interrupt an active Ollama read; subprocess timeout bounds the external command. |
| Optional AI package installation (`ai/dependencies.py`, `watcher/runtime.py:install_dependencies_for_current_runtime`) | Runs pip as a child process with no timeout configured. | Captured combined stdout/stderr has no explicit size cap in these call sites. | No cancellation/physical-completion contract is supplied by these helpers; a blocked package-manager process can retain its caller. This is separate from Gallery HTTP transport. |
| SimBrief provider GET (`flight_simbrief.py:fetch_dispatch`, `_read_simbrief_response`) | Shared 20 s monotonic budget covers at most two attempts, retry delay and response reads. `urlopen` gets remaining time and exposed socket read timeout is reduced to remaining time per ≤64 KiB read. DNS or a wrapper read without an exposed socket can outlive the budget until it returns. | Body ≤4 MiB. At most one identical retry for eligible 429/502/503/504 or transport failures. Any accepted Retry-After still fits the same budget. | Synchronous call with no cancellation event or separate physical-completion owner. |
| Flight Delivery (`flight_delivery.py:_perform_request`, `deliver_report`) | Connect and socket operations use 180 s inactivity. Standard `read1` response handling also enforces a 180 s monotonic body deadline. Status, upload and reconciliation calls each receive fresh budgets; no overall delivery deadline. | PDF ≤25 MiB, sent in 64 KiB chunks; response ≤64 KiB. Ambiguous upload is reconciled by exact report identity and checksum. | Synchronous HTTP call; `before_request` checks admission before each request but cannot cancel one already in progress. No separate physical-completion event. |
| Updater (`self_update.py:_open`, `_json`, `find_update`, `download_update`) | Discovery shares 120 s across API pages, the digest manifest and validation. Installer download shares the greater of 180 s or the published size at 32 KiB/s plus 30 s. Each open and exposed socket read uses the smaller of 30 s and remaining time. Partial reads and staging verify the same cutoff before promotion. | Metadata ≤4 MiB by default. Same-release manifest ≤64 KiB. Installer ≤1 GiB and must match published size and SHA-256. | Download cancellation is checked before work, between 128 KiB reads and before finalization. Opaque native calls can return late. The updater keeps its `.part` file and physical owner until that work returns and cleanup completes. |
| Optional OpenStreetMap tile render (`flight_maps.py:render_map`) | Shared monotonic render deadline of 45 s. Each tile's open and body share the earlier of the 3 s tile deadline and remaining render budget. Bounded body reads reduce the exposed socket timeout to the remaining time. DNS, TLS and opaque header reads can return late, and late responses are discarded. | Each tile ≤1 MiB and must decode as a 256×256 image. The retained tile cache is capped at 64 MiB. | Synchronous map render with no cancellation event. The first provider fault prevents later network requests for that render. Cached tiles remain usable. |

This inventory makes A3.1's source accounting explicit. It does not qualify
provider stalls, operating-system cancellation, installed-owner behavior or
real-host throughput; those require the separate fixture and runtime evidence
tracked by the relevant criteria. No TeX manual impact: this is maintainer
qualification evidence, not user-facing operation or architecture guidance.

## Installed flight and report acceptance

Retain current provider/recorder/workflow/report/delivery fixtures, including
`test_simconnect_flight.py`, `test_flight_workflow.py`,
`test_flight_report.py` and `test_flight_delivery.py`. Installed Windows
and live simulator are separate. On MSFS 2020/2024 inspect final approach and
rollout through 100 ft AGL, the 20 Hz capture target, normal cadence after
15 kt for ten seconds, go-around, unknown speed, pause/disconnect and empty
native drain. Check camera/location and UTC independently of recorder success.

Under Qt check all four completion rows and reachable actions at 390×560.
Verify the successful three-second countdown at a monotonic rounding boundary.
The [original synthetic overlay captures](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#flight-completion-overlays-and-pdf-titles)
are prior fixture evidence, not proof of current native fit or physical flight.

Print or inspect a fixed closed flight copy in EN/CS/DE/SV: 297×210 mm A4
landscape, fonts/line clipping, chart axes, wind, gaps and footer. Preserve
actual source cadence in sparse touchdowns; unavailable fits stay unavailable.
Check live Windows compact/resized IAS/ALT/V/S, report browser, Ctrl/Shift
selection, explicit Finish with reports off, local generation/cancel,
replacement-key upload and passive status after a lost response. Prior PDFs,
receipts and an unrelated ongoing flight remain intact. Wrong target,
unsupported capability and failed/revoked key are separate cases. For
confirmed offline abandonment use a disposable deleted target/key, actual
inventory 401, retain files through restart and save a new connection.
Repeat without pending sessions and with active upload/recording workers.

Standalone Stop affects only its capture/UTC/recorder, preserves API key,
and leaves unrelated AI/Import/preflight active. Confirmed Revoke drains other
authenticated producers and requires original consent. Do not use a live user
key for tests. Keep live provider, aircraft/build, exact native upgrade and
printed acceptance open until recorded. [Original full flight matrix](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#flight-recording-and-report-delivery).

<a id="hosted-checkpoints"></a>

## Hosted qualification evidence

Require exact-source owned reports from each required lane. Failed/incomplete
attempts, missing IDs and historical predecessor checks do not qualify a
candidate. [Original scoped pass/failure and upgrade evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#hosted-checkpoints).

UTC Stop closes setter admission at the worker fence. An already admitted
setter can reach the native call while draining. No later setter or competing
physical writer can enter. The Qt fixture observes the command worker's Stop
after the click. In held-response receipt tests, release the response after
retained Stop and lease assertions, or during cleanup. Keep individual event
loop watchdogs and production transport deadlines.

Coalesce only replaceable Watcher snapshots. A bound on terminal, upload,
receipt, refresh or Activity events requires producer classification and
pressure coverage before changing delivery semantics.

### Retained acceptance limits

- Use authenticated supported predecessor installers with independent profiles,
  active capture and the exact frozen candidate. Verify profile/setup readback,
  native migration and protected qualification. [Original predecessor
  selection and release identities](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WINAPP_STABILIZATION.md#retained-acceptance-limits).
- Verify both MSFS 2020/2024 with version-specific installed evidence. Sample
  totals and adjacent errors without per-flight version do not prove physical
  acceptance. Synthetic capacity, restart and installer fixtures do not qualify
  live throughput, long Import history, application rendering or native
  provider stalls.
