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

All baseline source links below are pinned to `9779d8a8`. The call/release
column records the source-observable boundary; none of these alone establishes
a deadlock or an occurrence in production.

| Finding | Baseline source and directional edge | Release/owner and status at `84d52c41` | Evidence and residual |
|---|---|---|---|
| WLA-001 (P0) | [`simconnect_time.py:569-656`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/simconnect_time.py#L569-L656): GUI stop -> `UtcSyncWorker.stop` -> `write_lock`, also held over native transmit. Tk/Qt call paths: [`watcher.py:2036-2081`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/ui/watcher.py#L2036-L2081), [`qt_capture.py:2879-2883`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_capture.py#L2879-L2883), [`desktop.py:2143-2157`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/desktop.py#L2143-L2157). | Source-confirmed synchronous wait; native transmit return releases the lock. UTC changes are not in this feature diff. | Requires held-transmit GUI heartbeat reproduction in Tk and Qt, then verify stop intent fences future writes while the actual writer remains owned. Real SimConnect stall is not reproduced. |
| WLA-002 (P1) | [`simconnect_time.py:855-901`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/simconnect_time.py#L855-L901): cancelled worker remains retained for drain, but manager can admit another start. | Existing test `test_manager_retains_cancelled_workers_for_update_drain` explicitly expects two alive workers after off/on; historical expectation, not proof this is safe. UTC contract is proposed only. | Need intentionally replace with held open/transmit/close, 100 toggle, single physical owner, coalesced latest intent, failed start and actual-exit automatic resumption checks. |
| WLA-003 (P1) | [`linking/core.py:550-644`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/linking/core.py#L550-L644) -> [`transport.py:751-963`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/linking/transport.py#L751-L963): ticket/global physical slot and DNS may outlive caller deadline. | Batch 02 changes worker-entry admission only. A start exception after target admission now retains worker/slot ownership; source+fixture in `test_app_linking.py` around `test_transport_start_exception_retains_admitted_worker`. | Authored, execution unconfirmed. DNS, HTTP deadline, retry, and uncertain mutation outcomes remain unqualified; no physical DNS cancel is claimed. |
| WLA-004 (P1) | [`qt_read_lane.py:106-286`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_read_lane.py#L106-L286): one active physical read and one pending; a nonreturning predecessor blocks that lane. | Batch 02 tightens construction/start admission and retains an admitted terminal result. | New construction/start failure tests in `test_qt_backend.py`; exact runtime result not yet observed. A genuinely stuck read still occupies its lane. |
| WLA-005 (P1) | [`gallery_media_cache.py:907-1016`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/gallery_media_cache.py#L907-L1016), [`1122-1295`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/gallery_media_cache.py#L1122-L1295): process-wide RLock spans filesystem work. | No cache-lock change in feature diff. | Source-confirmed serialization only; held fsync and independent pool/read behavior require deterministic fixture and physical owner proof. Do not label deadlock. |
| WLA-006 (P0) | [`mode_coordinator.py:414-549`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/mode_coordinator.py#L414-L549), [`928-1013`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/mode_coordinator.py#L928-L1013), [`config_snapshot.py:376-431`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/config_snapshot.py#L376-L431): mode owner lock/gate -> vault/config transaction, save/readback. Tk settings [`preferences.py:634-666`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/ui/settings/preferences.py#L634-L666); Qt [`qt_settings.py:1335-1381`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_settings.py#L1335-L1381). | Synchronous authoritative save path. `presentation_view` is lock-free and display-only. No branch change. | Inverse lock acquisition and held filesystem/vault operation must be checked before alleging a cycle. Need actual UI heartbeat and unrelated safe action while held. |
| WLA-007 (P1) | [`http_transport.py:319-433`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/http_transport.py#L319-L433), [`536-568`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/http_transport.py#L536-L568): legacy socket timeout/read behavior includes an unbounded response-read path. | No legacy HTTP implementation change. | Held/slow-drip/oversized response fixtures and actual response-size protocol budgets outstanding; provider-specific physical abort remains unknown. |
| WLA-008 (P1) | [`ai/worker.py:301-385`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/ai/worker.py#L301-L385), [`qt_application.py:2089-2117`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_application.py#L2089-L2117), [`qt_ai.py:585-634`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_ai.py#L585-L634): heartbeat teardown and Qt exit dependency. | No AI lifecycle change in feature diff. | Need held heartbeat, claim/receipt reconciliation and stale-result proof; server expiry/rejection is external and must be verified before resume. |
| WLA-009 (P1) | [`flight_simbrief.py:348-368`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/flight_simbrief.py#L348-L368): SimBrief transport; exact wider call path still needs inventory. | No change. | Source location only; timeout, retry, response bound and provider-stall behavior require adjacent-path audit and fixtures. |
| WLA-010 (P1) | [`flight_delivery.py:205-310`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/flight_delivery.py#L205-L310): report delivery transport and outcome boundary. | No change. | Keep delivery identity, exact receipt and ambiguous-commit safety; no automatic replay without authoritative non-commit/idempotency evidence. |
| WLA-011 (P1) | [`state_store.py:463-503`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/state_store.py#L463-L503), [`934-1022`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/state_store.py#L934-L1022), [`1232-1358`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/state_store.py#L1232-L1358): accepted-work state and Activity share persistence/lock paths. | Existing physical file/lease owner, atomic replacement/readback are safety barriers. No change. | Need inverse lock-order inventory and held Activity write test; cannot infer accepted-work loss. Preserve bounded read envelope and receipts. |
| WLA-012 (P1) | [`manual_upload.py:265-285`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/imports/manual_upload.py#L265-L285) -> `JobStateStore.save_job`; bounded state read [`state_store.py:588-604`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/state_store.py#L588-L604). | Full-job durable persistence and size/identity refusal are existing ownership contracts. No change. | Growth/compaction is investigation only; no threshold breach or unsafe recovery is reproduced. Need crash/publication-boundary and restart fixtures before any storage redesign. |
| WLA-013 (P1) | [`photos/tk/viewer/queue.py:148-252`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/photos/tk/viewer/queue.py#L148-L252), [`1538-1616`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/photos/tk/viewer/queue.py#L1538-L1616), [`catalogue.py:1964-2061`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/photos/tk/workspace/catalogue.py#L1964-L2061): Tk worker start/delivery paths. | Start exception and stale/closed-view behavior require owner-by-owner audit. No Tk Photos change in feature diff. | Tests must cover construction, start-before-entry, admitted start-then-raise, callback failure and disposal; current UI selector coverage is broader but does not prove each injected edge absent an authored fixture. |
| WLA-014 (P1) | [`gallery_media_cache.py:907-1016`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/gallery_media_cache.py#L907-L1016) plus Tk/Qt consumers. | Optional cache lock spans filesystem work; cache is display metadata, not accepted upload state. No change. | Investigate lock-held I/O and exact pool sharing. Keep cache-miss authorization, pinning, eviction and publication semantics; do not delete data to pass a fixture. |
| WLA-015 (P1) | [`gallery_catalogue_cache.py:551-618`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/gallery_catalogue_cache.py#L551-L618): optional cache writer is non-daemon. | No bounded shutdown policy change. | Held write/exit test outstanding. Need actual thread exit/atomic publication proof; cannot equate timeout with cancellation. |
| WLA-016 (P0) | [`shutdown.py:191-272`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/ui/settings/shutdown.py#L191-L272) -> [`updates.py:1076-1151`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/ui/settings/updates.py#L1076-L1151): GUI close/restart synchronously prepares checkpoint/stop before bounded joins. Qt updater [`qt_update.py:224-268`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/qt_update.py#L224-L268) also captures checkpoint before gate begin. | Batch 01/03 improve worker admission only; synchronous preparation has not been moved. | Held lease/file/vault/continuation barriers with GUI loop and no installer launch remain open. No restart-responsiveness claim. |
| WLA-017 (P1) | [`self_update.py:1165-1260`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/self_update.py#L1165-L1260): updater download/handoff path. | Tk worker-entry fence implemented narrowly; download/cancel ownership unchanged. | Exact `.part` writer remains owner through physical completion; test held flush/cancel, hash/size/URL and no incomplete launch. Installed predecessor scenarios are not established by branch BASIC. |
| WLA-018 (P1) | [`update_ui.py:519-576`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/update_ui.py#L519-L576): baseline busy flag preceded worker construction/start; lost pre-admission failure could strand UI/gate. | Narrow Tk updater and linked transport/Qt read-lane admission fixes in feature source. | `test_update_ui.py` construction/pre-start/post-admission cases and Qt/link transport cases are authored. Batch BASIC passed exact SHAs; no runtime qualification. Do not generalize to every Tk worker. |
| WLA-019 (P1) | [`flight_recorder.py:967-995`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/flight_recorder.py#L967-L995), [`simconnect_flight.py:1153-1192`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/simconnect_flight.py#L1153-L1192): terminal checkpoint waits for native close. | Existing exact report dependency is intentional; photo-only drain is separate. No native change. | Test held close with UI heartbeat and report dependency; retain report barrier until verified terminal checkpoint or supported incomplete recovery. Real SimConnect close stall unknown. |
| R-001 (investigation) | [`linking/core.py:575-632`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/linking/core.py#L575-L632): repeated timed acquisition may create new tickets; worker finally releases physical slot. | No FIFO violation currently established. Batch 02 concerns worker admission, not fairness. | Sustained preload/read backlog fairness test is still needed. Do not claim starvation or change ticket policy absent reproduced unfairness. |
| R-002 (investigation) | [`watcher/ui/app.py:194-203`](https://github.com/klusik/PHP_gallery/blob/9779d8a8e44a810109eab6fc78568d571bddfce6/winapp/uploader/watcher/ui/app.py#L194-L203): Tk event queue appears unbounded. | Potential growth only; no observed production backlog and no queue policy change. | Virtual sustained producer/consumer imbalance must prove growth and preserve all terminal events/receipts if coalescing replaceable progress. |

## Current-source wait-for and publication map

This map records source-level nesting reviewed for the current A0.2 checkpoint.
It complements the wider historical inventory in
[`WATCHER_LIVENESS.md`](WATCHER_LIVENESS.md#ownership-and-lock-graph). A held
resource or nested lock is not, by itself, evidence of a deadlock. The arrows
below describe observed acquisition or dependency order; a caller deadline,
poll, cancellation flag, or queued GUI callback does not release a physical
owner. Exact hosted execution and physical OS/provider behavior remain separate
acceptance evidence.

| Owner path | Observed wait/order and reverse-path review | Boundary and remaining unknown |
| --- | --- | --- |
| Tk/Qt mode and config (`mode_coordinator.py`, `config_snapshot.py`, Tk/Qt Settings owners) | `GuiModeOwner._lock` serializes work admission and explicit save. Save enters `ModeCoordinator._gate`, reserves transition admission, then holds the vault transaction while the sole `ConfigStore.mode_transaction` performs fresh checks, save, and readback. Presentation reads the immutable cached view without these locks. In the reviewed owner path, config/vault work does not re-enter the GUI owner or start transport. | Config/vault publication is authoritative and can synchronously wait on local storage. No inverse cycle was established in these paths; bootstrap and secondary Tk preference owners still need separate held-owner coverage. |
| Linked transport and renewal (`watcher/workers/watcher.py`, `imports/manual_upload.py`, `linked_upload.py`, `linking/core.py`, `credential_store.py`) | Import acquires the profile `UploadPipelineLease`, then its GUI admission and exact `LinkedTargetLease`; Watcher prepares the target lease before its worker acquires the profile pipeline lease. Both lease acquisitions fail fast. `LinkingSession` serializes per-session requests and the process fair transport gate admits one physical HTTP worker. Rolling credential renewal uses the credential-store mutex through token exchange and vault commit. Transport-slot release follows actual worker/socket completion, even if a waiting caller withdraws or times out. | These are physical/process-wide and cross-process fences, not GUI busy flags. DNS/native transport can outlive caller observation. The distinct lease acquisition phases do not wait on one another; source review found no transport callback that takes the mode/config save path while holding the transport gate. Physical DNS/TLS/server completion remains unknown. |
| Watcher recovery and journal (`watcher/workers/watcher.py`, `watcher/queue.py`, `state_store.py`) | The consumer's logical `_recovery_gate` serializes head consumption against recovery decisions; `WatchQueueStore.lock` protects in-memory queue transitions. Complete journal RMW then takes `accepted_work_owner` (process state mutex followed by the native profile/files owner), publishes and reads back before changing the committed projection. The producer uses the same queue/journal owner for durable admission. `ActivityWriter` uses its separate Activity-only lock and does not take the accepted-work owner. | These locks serialize different state and do not prove a cycle. The reviewed accepted-work owner does not call back into the Watcher recovery gate. A blocked filesystem operation can retain the queue and cooperative owner; review/retry remains fail-closed and sources remain retained. |
| Optional Activity and caches (`state_store.py`, `gallery_media_cache.py`, `gallery_catalogue_cache.py`) | `ActivityWriter` drains its bounded memory queue on a daemon thread and publishes under `_activity_history_owner`; it never owns accepted Import or Watcher work. Media cache publication holds its process RLock and cooperative filesystem owner across cache I/O; catalogue cache has its own single writer. | Activity/cache data is optional projection or optimization. A slow cache can serialize cache users, but is not accepted upload authority. A stalled file provider can delay that owner; exact provider recovery is not inferred. |
| Native reads and UTC (`qt_read_lane.py`, `simconnect_time.py`) | `QtReadLane` reads the terminal slot under a short lock, releases it, and then calls the GUI receiver. The UTC worker's stop and per-setter gates cover admission only. Native open, write and close keep the physical connection after those gates are released. | A generation fence withdraws presentation while the original worker continues to own its I/O. A stop request withdraws future setters while the physical connection drains. |
| Flight finalization and recorder (`flight_ui.py`, `flight_recorder.py`, `flight_jobs.py`, `flight_workflow.py`) | Flight UI holds a `WorkspaceLease` for the flight workspace. Recorder writes samples and checkpoints under its recorder/checkpoint owner; report-enabled finalization waits for recorder exit and exact terminal `session.json` readback before analysis. `FinalizationWorker` owns its own progress RLock and does remote delivery outside the completion-file publication. `SessionPlan.save` now requires file fsync and exact reload; saved-report sidecar publication requires fsync/readback after status-reconciled delivery. | Recorder terminal readback is a logical completion witness; the current recorder writer does not fsync its metadata/sample writes, so this does not establish power-loss durability. Native SimConnect close can outlive the 15-second caller wait; session/queue ownership stays retained. Remote commit after a lost response is resolved only by stable report status, never blind replay. |
| AI worker and server claim (`ai/worker.py`, `app/models/ai_image_analysis.php`) | The worker observes heartbeat exit before releasing its mode admission. Server heartbeat, queue selection, and failure lock the job rows. Success locks the parent image before the job and metadata. Reset locks affected parent images in ascending order before the job and metadata rows. | The job-only paths never acquire a parent-image lock. A lost reply leaves the old worker without proof of a live claim. The server can only reassign an expired claim and refuses later writes by the old token. |
| Updater and GUI event boundary (`watcher/ui/settings/shutdown.py`, `watcher/ui/settings/updates.py`, `qt_update.py`, `qt_capture.py`, `qt_application.py`) | Tk shutdown/update captures the request on Tk, runs checkpoint/lease/continuation preparation on its worker path, and returns via generation-fenced `after` callbacks. Qt updater runs installer verification/checkpoint callback on its update lane and returns through queued events. Watcher/Import/AI/Flight owners are quiesced or checkpointed before install/restart; continuation uses the flight workspace lease and a fresh exact reload. | Callback delivery controls presentation, not physical owner exit. Timeout/cancel leaves accepted owners and sources retained; no GUI queue event proves a worker stopped. Native tray/taskbar outcome, process termination under a stuck provider, and actual installer handoff remain external acceptance boundaries. |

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
photo-only drain, held/retired UTC and recorder ownership, Tk/Qt Watcher drain,
and report/lease regressions. It does not imply tests for every issue item or
the proposed 100-toggle native lifecycle sequence. Verify the constant against
the candidate before dispatch; it can drift independently of prose.

On feature ref,
`profile=ui-regression` invokes central `winapp-partitioned` on Windows and Linux
(all discovered inventory, fourteen serial partitions including two native
viewer slices and two native restart subgroups). Physical MSFS and installed
predecessor compatibility have their own acceptance procedures.
`profile=watcher-recovery`, `watcher_liveness=true` selects
`php scripts/audit.php --suite=winapp-watcher-liveness` on Windows Tk/Qt; the
selector is an exact registered selection, not the complete inventory. Use it
for focused native liveness only after confirming the tests are actually in
that suite on candidate. The workflow's `watcher_capacity_benchmark` is a
separate opt-in benchmark and does not qualify reliability. Each runtime run
below records its exact source checkpoint and evidence scope.

## Initial source qualification

The initial source batches covered specific admission races: updater
construction and pre-entry refusal,
an admitted updater retaining its own terminal, linked transport retaining its
slot after target entry, and Qt read lane retaining its admitted buffered
terminal. Runs `46639896741`, `46644693608` and `46648971883` passed the source
and qualification jobs at those checkpoints. Later sections record the actual
hosted runtime, installed updates and database qualification.

Windows installed updates use the separate `gallery` profile. The outstanding
real MSFS acceptance from #455 remains separate from the native fixture runs.
Injected barriers can establish owner and event-loop ordering under controlled
conditions. Real simulator, driver, filesystem and provider release still
requires evidence from those systems.

## Open criteria at the A8.4 checkpoint

This inventory records the starting point at
`d3a643b41dd49ca3e87004a9638cacfb42d7313f`, with 19 of 57 criteria checked in
#458. `Evidence pending` denotes an existing owner whose remaining acceptance
needs a specific test. `Partial` denotes an existing path with uncovered
behavior or callers. `Missing` denotes a missing deliverable. `Blocked`
identifies an external or authorization dependency. Checks still require
proof from the applicable hosted or physical owner.

| Criterion | Status | Existing evidence and remaining work | Owner |
| --- | --- | --- | --- |
| A0.2 | Documented | The current map records actual acquisitions, reverse-path review and physical release. BASIC and Recovery source contracts pass at `6653db3d5ee0fbc0957269d423f716b4b812d97c`. | Evidence |
| A0.3 | Partial | The [pinned replay](https://github.com/klusik/PHP_gallery/actions/runs/46855205090) kept the immutable runtime and reproduced both the missing durable Tk Import Pause and the refusal to restore an otherwise intact reordered Watcher projection. The held native vault choice and physical provider losses have no comparable pre-fix reproduction. | Evidence |
| A0.4 | Reviewed | The adjacent-entry review records Tk, Qt, updater and CLI admission, cancellation, stale results, persisted intent and physical cleanup. The implementation and device coverage gaps remain with their corresponding criteria. | Evidence |
| A1.2 | Partial | The native Tcl fixture drives Watcher Stop during a held UTC transmit. Qt measures held-call Reset, tray Exit and Restart with simulator bindings injected, and holds the exact updater checkpoint while the window continues responding. Installed integration with real native simulator and shell delivery remains separate. [Focused results](https://github.com/klusik/PHP_gallery/actions/runs/46889998379) | Shell |
| A1.3 | Partial | Qt shows the verified Watcher folder and reads link authority, the initial Flight preferences, target labels and report destination off the event loop. Manage link, direct saved-link reapproval and Admin scope promotion check the original mode, target and binding on workers. Both shells give explicit saved API-key choices to Settings. The initialized Tk picker verifies its original view before committing. Full first-setup and creation entry points retain separate qualification. | Shell |
| A1.4 | Shared Settings and Qt controls verified in hosted fixtures | Both runtime Settings owners verify readback and retain editable drafts. Native Qt tests cover temporary backend and language writes and a permanent language refusal. The last verified value stays effective. Matching noncritical Tk preference UX is deferred. Shared Flight preferences require synchronized publication and exact readback on the same local owner. [Focused Settings results](https://github.com/klusik/PHP_gallery/actions/runs/46882125492/job/143463660963) | Shell |
| A1.5 | Partial | Both GUI toolkits prepare the ordinary Watcher checkpoint and optional placement writes off the event loop. A held optional geometry write leaves both native event loops live. A coalescing writer uses a dedicated shared lease, and the outgoing app seals queued samples before handoff. Physical storage and installed acceptance remain separate. | Shell |
| A1.6 | Partial | Both Settings fixtures exercise a held saved API-key callback under the real event loop, and both checkpoint fixtures keep the writer exclusive. Qt can open Activity while either callback is held. Acceptance against a held actual provider remains open. | Shell |
| A2.1 | Verified in hosted fixtures | UTC coalesces rapid requests through held open, transmit and close and reconnects only after physical release. The recorder retains its real owner through failed native close. Live simulator behavior still requires the installed candidate and native provider. [Native](https://github.com/klusik/PHP_gallery/actions/runs/46807957118) | Native lifecycle |
| A2.2 | Verified in hosted fixtures | The Qt and Tk native cases keep Import preflight, gallery browsing and Activity available during a held recorder release. The shared battery confirms photo-only drain can proceed and report-dependent Finish waits for the recorder's terminal checkpoint. [Qt](https://github.com/klusik/PHP_gallery/actions/runs/46807957118) · [Tk case](https://github.com/klusik/PHP_gallery/actions/runs/46809472015) | Native lifecycle |
| A2.3 | Verified | The exact hosted native suite verifies the physical heartbeat, old-server refusal, passive retry, and two real Python processes recovering one committed attempt. The two database engines exercise the exact authenticated claim and its admission floor. Provider waits can still retain a live physical call. [Native](https://github.com/klusik/PHP_gallery/actions/runs/46807957118) · [Database](https://github.com/klusik/PHP_gallery/actions/runs/46807958341) | AI |
| A2.5 | Partial | Both shells retain the ordinary close through Settings, Watcher startup or Finish and contextual key cleanup. The Tk fixture keeps the same close intent across a full event batch. Qt observes the exact UTC drain and any pending optional Activity on the event loop. Physical tray and SimConnect release still require their actual hosts. | Shell |
| A3.2 | Partial | Updater discovery shares one cutoff through manifest validation. Installer download uses a size-based overall deadline and only promotes a complete verified file. Optional map bodies share the render cutoff and each tile's absolute read budget. Opaque native, DNS and header calls can still return late and retain their real owner. | Transport |
| A3.3 | Partial | Photos and the shared Watcher/Import FIFO vary repeated retry delays while keeping valid Retry-After as a floor. A live FIFO uses the same scheduled duration on the monotonic clock. SimBrief spreads independent safe GET retries within the single invocation deadline and keeps validated Retry-After. Wider native retry-presentation clearing remains open. | Transport |
| A3.8 | Verified | The 331 selected hosted cases include DNS, TCP, TLS, headers, body and slow drip, an interrupted upload and a lost reply, response caps, renewal and independent issuer admission, Retry-After, and installer cancellation. [Exact evidence at `64eeb9ae`](https://github.com/klusik/PHP_gallery/actions/runs/46794553618) | Transport |
| A4.1 | Verified in hosted fixtures | Tk and Qt can give the selected Lightbox photo a separate worker while a thumbnail worker is physically alive. The same workspace keeps one latest replacement and drops obsolete detail results. The authenticated request gate retains its fair admission order. [Native](https://github.com/klusik/PHP_gallery/actions/runs/46864989067) | Photos |
| A4.2 | Partial | Qt read-lane and updater worker entry are covered. Tk Photos can retry a proven refusal for a page, detail, thumbnail or explicit preload. When a current selected detail worker dies without a terminal result, it retains the grid and reports one scoped result after observing physical retirement. The other callback owners still need equivalent native termination evidence. | Photos |
| A4.4 | Verified | The shared authorized full-detail path delivers exact bytes while optional thumbnail fsync is held. Priority and cancellation remain bounded by the authenticated read owner and the existing rendition proof. [Native](https://github.com/klusik/PHP_gallery/actions/runs/46807957118) | Photos |
| A4.6 | Verified in hosted fixtures | The exact suite covers held cache synchronization with a progressing foreground read, stuck thumbnails and replacement details, late results, full mailboxes, callback exceptions, and successful retry after proven worker-entry refusal in the same window. [Native and shared cases](https://github.com/klusik/PHP_gallery/actions/runs/46864989067) | Photos |
| A5.2 | Measured | The separate Import fixture measures history, write amplification and safe publication refusal within the existing envelope. Production histories near the full limit need observation. | Persistence |
| A5.3 | Partial | The recorder reopens dense rollout only from verified chronological samples and marks the restart gap. Watcher validates journal identity before using any projection. Import and continuation verify a synchronized publication by exact readback. The durable authorities and remaining independent proof are recorded below. | Persistence |
| A5.4 | Partial | Watcher verifies its local file identity and preserves the exact damaged bytes before repairing a projection. Disk exhaustion, denied replacement, truncated or malformed input, and redirected/offline journal entries have deterministic fixtures. Physical network, removable and cloud-provider behavior requires its own volume and provider. | Persistence |
| A5.5 | Partial | Verified Watcher order, retry deadlines, and exact report receipts recover safely. Saved-report recovery preserves malformed or conflicting receipt bytes and checks that a confirmed receipt still identifies the same remote attachment. Import job and continuation readback require the complete intended row. Recovering a missing or unparseable primary requires independently committed current evidence for every accepted source, dispatch and outcome. | Persistence |
| A5.6 | Partial | Tk and Qt can continue observing the exact armed capture after the initial startup window while Photos and Activity stay usable. Finish requires the restored journal and verified binding, scope and cutoff. Both restore an explicit Import pause and wait for Resume. Newly accepted Qt Imports record running intent and confirmed Cancel separately. Qt can continue a verified interrupted Import in its original FIFO without moving the open page. The shared worker adopts exact durable receipts and requires Review for older or ambiguous jobs. | Persistence |
| A5.7 | Partial | Native mixed restart holds Activity. Queue repair fixtures cover process interruption, disk exhaustion and denied replacement before exact fresh-owner repair. Import and continuation fixtures cover a lost read after successful synchronization. Provider-backed disconnection and a crash at each accepted-work publication seam remain open. | Persistence |
| A6.1 | Partial | The automatic-recovery table below records known decisions. Complete the matrix and implement remaining safe re-entry and stale-terminal recovery. | Recovery |
| A6.2 | Partial | Watcher exposes retry reason and deadline. Check duplicate notifications, normal clearing, Import and provider-specific waits. | Recovery |
| A6.3 | Partial | The exact Finish completes without another click. Ordinary Exit or Restart can wait for that Finish in both shells. Continue checking other accepted Stop, Exit and Restart paths. | Shell |
| A6.4 | Verified | The installed Tk/Qt switches preserve the active continuation. The shared and native recovery fixtures reject stopped, cancelled and overlapping work and verify the exact saved scope and session. The installed predecessor scope is documented below. | Shell |
| A6.5 | Verified in hosted fixtures | Tk and Qt restore the exact saved issuer, account and scope after a proven pre-dispatch failure. Independent local Photos preferences remain available. No browser consent is opened. A genuinely required new grant uses the existing scoped reapproval action. The credential fault is injected at the provider boundary. [Native and shared cases](https://github.com/klusik/PHP_gallery/actions/runs/46811774270) | Credentials |
| A6.6 | Verified | The automatic-recovery and retained-work tables record the evidence for replay, scope change, protected writers, and genuine decisions. Both native shells exercise the retained upload Review with the originals intact and unrelated Activity available. [Native](https://github.com/klusik/PHP_gallery/actions/runs/46807957118) | Recovery |
| A6.7 | Partial | Watcher Health exposes cached owner and retry facts. Both Support reports include Import phase age and physical release, plus the latest UTC preference choice, writer lifetime and retry timing. Qt Support shows the profile recheck scope, age, physical observation and next check without consulting the blocked filesystem. Further providers need equivalent cached evidence. | Recovery |
| A6.8 | Partial | A8.4/A8.5 count actual Tk/Qt actions. Native Import records one Pause, one Resume, and zero prompts across restart. Tk tray Exit records one action while a held upload settles. Held-checkpoint updater fixtures count native action admission in Tk and Qt. Installed updater entry and the remaining tray journeys need equivalent accounting. | Shell |
| A6.9 | Partial | Activity and Review remain reachable in the ambiguous Watcher journey. Tk Photos coalesces consecutive identical diagnostic summaries for one exact session and generation while retaining evidence of recurrence after recovery. Photos use a scoped inline retry and one timer. Combined non-modal escalation across cache, updater and external provider waits still needs evidence. | Recovery |
| A7.1 | Hosted workload | The native Qt fixture measures one Import across six virtual days of repeated network failures while an independent Activity write is held. It records live and durable queue depth, oldest pending age, last useful progress, worker and process counts, and retained profile bytes. The separate Watcher and Qt mailbox workloads retain the capture-side pressure evidence. Physical provider observations remain separate. | Endurance |
| A7.3 | Partial | Repeated UTC starts and existing restart journeys execute. Both native Import restart children cycle Settings, Photos and Activity after a verified preference retry. In the same Qt journey, two interrupted inventory reads exercise durable retry and live page navigation before the last original is sent once. Simulator reconnect and prolonged system-level flapping still need an installed provider. | Endurance |
| A8.3 | Integration gate | Require exact hosted checks for WinApp 2.0.9, including installed upgrades from the published 2.0.8 predecessor in both backends. Record the results in #458 and #459. | Qualification |
| A8.6 | Maintainer documentation updated | The owner map, verification guide, WinApp README, queue contract and four manual sources describe the current guarantees. The draft PR carries provisional patch notes. | Documentation |

## Remaining acceptance under Qt-first

The [development and support policy](WINAPP_GUI_BACKENDS.md#development-and-support-policy)
sets the remaining scope for #458. The original issue and the evidence above
retain the historical findings. Parts can have different owners under a single
criterion. Keep deferred Tk parts visible in evidence and leave their
unimplemented work unchecked.

| Category | Treatment |
| --- | --- |
| Shared mandatory | Repair the owning subsystem and prove safety at its shared boundary. Keep both supported adapters compatible. |
| Qt mandatory | Implement and qualify Qt reliability, lifecycle, diagnostics, unattended recovery and user-facing behavior. |
| Tk critical maintenance | Maintain data protection, authorization, responsiveness on critical paths, regressions, shared compatibility and safe updates or backend changes. Keep the existing hosted regressions. |
| Tk legacy deferred | Record safe UI, UX and automation differences. They can remain open without blocking stabilization. |
| External/manual acceptance | Record the required provider, installation, release authorization, or hardware and keep it separate from hosted fixture evidence. |

| Open criterion | Remaining work and qualification |
| --- | --- |
| A0.3 | **Shared mandatory** retain immutable pre-fix reproductions for reachable shared faults. **Qt mandatory** reproduce reachable Qt lifecycle and held-vault seams. **External/manual acceptance** compare actual simulator or provider interruptions when the corresponding host is available. |
| A1.2 | **Qt mandatory** combine the same native owner hold with Reset, restart, tray and updater lifecycle actions. **Tk critical maintenance** cover freezes or unsafe Stop, Reset and handoff behavior where found. **Tk legacy deferred** equivalent controls and routine visual progression. |
| A1.3 | **Shared mandatory** keep mode and vault authority in verified command owners. **Qt mandatory** keep link commands off the event loop and recheck the original authority at publication. Direct saved-link reapproval covers the original target, stale browser replies and Exit before or after credential admission. First Photos Connect covers withdrawal during the held native provider on the normal entry point. Created-gallery qualification retains the existing command and linked receipt checks. **Tk critical maintenance** handle authorization, regressions and critical blocking paths. **Tk legacy deferred** modernization of safe legacy picker and presentation paths. |
| A1.4 | **Shared mandatory** verified atomic local preferences and protected credential transactions with retained ownership. **Qt mandatory** held-file language/backend controls and retained drafts passed. **Tk legacy deferred** matching routine preference UX and new held-file parity fixtures. |
| A1.5 | **Shared mandatory** fence restart and installer handoff with the original continuation and physical writers. **Qt mandatory** cover complete asynchronous preparation and recovery in normal entry paths. **Tk critical maintenance** retain safe update and backend-switch preparation. |
| A1.6 | **Qt mandatory** verify independent UI actions during held configuration, vault and continuation operations. **Shared mandatory** verify exact release, protected work and original bytes. **External/manual acceptance** fault observation against the actual provider and native host. **Tk legacy deferred** additional noncritical UI parity runs. |
| A2.5 | **Qt mandatory** exercise the full safe close, restart, tray and updater lifecycle. **Tk critical maintenance** preserve accepted work and physical release during exit, upgrade and fallback. **External/manual acceptance** observe installed lifecycle with actual SimConnect and Windows tray delivery. |
| A3.2 | **Shared mandatory** bound body and caller deadlines and retain actual physical release witnesses for opaque operations. **External/manual acceptance** verify the behavior of providers that keep DNS, TLS, headers or native calls pending beyond caller deadlines. |
| A3.3 | **Shared mandatory** preserve server floors, monotonic retries, bounded jitter and receipt safety. **Qt mandatory** verify passive status clearing across affected providers. **Tk legacy deferred** matching noncritical retry presentation. |
| A4.2 | **Qt mandatory** qualify lost completion, disposal, stale results and repeated admission on remaining owners. **Shared mandatory** retain active physical authority until release. **Tk critical maintenance** fix missing results when they freeze the app, strand critical work or create a regression. **Tk legacy deferred** optional viewer-owner modernization. |
| A5.3 | **Shared mandatory** inventory and repair derived state using exact verified commits and receipts. Reconstruct a lost primary only with independent current evidence. **Qt mandatory** keep the exact retained work available during recovery. |
| A5.4 | **Shared mandatory** support safe handling of local filesystem faults and fail closed on missing identity. **External/manual acceptance** use disposable removable, network and cloud-placeholder storage to measure real detach and recall. |
| A5.5 | **Shared mandatory** require exact FIFO, source generation, binding, receipts, continuation and retry evidence for repair. **Qt mandatory** keep partial evidence available for scoped Review. **Tk critical maintenance** preserve originals and block ambiguous replay. |
| A5.6 | **Shared mandatory** persist running, confirmed Cancel and finished intent with the accepted job. Verified automatic continuation requires the original binding, source identity and FIFO. A write-ahead dispatch marker without a matching durable receipt remains a Review boundary. Older rows without a run witness remain in Review. **Qt mandatory** re-observe recognized temporary reads while the same authority remains current, continue one verified running Import and keep Resume explicit for a saved Pause. **Tk critical maintenance** preserve accepted work and already qualified recovery. **Tk legacy deferred** an additional Tk startup presentation for automatic continuation. **External/manual acceptance** interrupted Windows storage and installed restart with the original native provider. |
| A5.7 | **Shared mandatory** test the remaining publication and crash boundaries. **Qt mandatory** verify visible continued progress through a held optional owner. **External/manual acceptance** capture actual storage-provider detachment and restoration. |
| A6.1 | **Shared mandatory** document the state and authority matrix and retry or reconcile only where safe. **Qt mandatory** clear stale presentation and keep the original intent through the full journey. **Tk legacy deferred** matching low-risk presentation or recovery conveniences. |
| A6.2 | **Qt mandatory** qualify one passive retry state and its clearing for the remaining provider waits. **Shared mandatory** keep bounded backoff and stable retry identity. **Tk legacy deferred** additional noncritical retry indicators. |
| A6.3 | **Qt mandatory** finish the verified Stop, Exit and Restart paths through their safe intermediate states. **Shared mandatory** retain exact owner release, receipts and accepted-work cleanup. **Tk critical maintenance** preserve close, updater and transition safety. |
| A6.7 | **Qt mandatory** add cached provider and installer phase timing and actual liveness at selected support boundaries. **Shared mandatory** keep diagnostics read-only, scoped and redacted. **Tk legacy deferred** additional diagnostics presentation. |
| A6.8 | **Qt mandatory** count necessary and avoidable interactions in actual Qt journeys. **Tk critical maintenance** preserve current native regression and installed transition coverage. **Tk legacy deferred** equivalent noncritical interaction counts. **External/manual acceptance** actual shell tray and native provider acceptance. |
| A6.9 | **Qt mandatory** combine held cache, updater and provider recovery, proving one scoped condition, reachable recovery and bounded retry activity. **Tk critical maintenance** fix a regression that freezes the app or strands accepted work. **Tk legacy deferred** matching noncritical attention and escalation polish. |
| A7.1 | **Shared mandatory** measure queue age and bytes and retain resource bounds across long faults. **Qt mandatory** observe the native window, queue owners and recovery actions across overlapping Import and Activity faults. **Tk legacy deferred** an equivalent new native endurance suite. **External/manual acceptance** long-running behavior across physical simulator, storage and network providers. |
| A7.3 | **Qt mandatory** combine repeated settings, Photos, Import and network recovery with measured native lifecycle observations. **Shared mandatory** preserve bounded ownership across repeated faults. **Tk legacy deferred** additional composed native cycles. **External/manual acceptance** real MSFS reconnect. |
| A8.3 | **Shared mandatory** qualify the exact 2.0.9 candidate through protected FULL and the installed 2.0.8 predecessor journeys. **Qt mandatory** qualify current native Qt behavior. **Tk critical maintenance** retain existing native and installed switch, upgrade and fallback checks. |

No TeX manual impact from the prioritization and product methodology alone.
They govern future work and leave the documented runtime entry points intact.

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

### Pinned pre-change workload

Run 46782989868 kept all WinApp runtime bytes from
`9779d8a8e44a810109eab6fc78568d571bddfce6` and substituted only the current
workload fixture from `092dbe42d84a4283fb30894f30d40f88c3906c29`. The pinned
audit selected 144 cases and passed all of them. Its mixed Watcher workload
covered 10,805.5 virtual seconds, 52 accepted originals, 39 confirmed upload
receipts, 52 terminal dispositions and zero duplicate dispatches. All originals
were byte-exact. The queue peaked at 44 pending entries and 54,631 journal
bytes. These observations establish a baseline for behavior already present
before #458. The older registry did not select the newer combined restart
scenarios or the UTC preference, Settings and Import regressions.
[Pinned baseline proof](https://github.com/klusik/PHP_gallery/actions/runs/46782989868).

## First local follow-up

- **UTC, WLA-001 and WLA-002.** The shared manager retains one physical
  connection owner and the latest eligible capture demand. Stop revokes future
  setter admission through a short critical section. An admitted native call
  keeps ownership until return and close. Tk and Qt's lifecycle polls can
  resume eligible demand after real exit. Fixtures hold native open, transmit
  and close, send 100 rapid toggles across both physical barriers, and inject
  failed startup. The held-transmit
  fixture schedules the real Tk toggle and a Tcl heartbeat. A corresponding
  Qt journey and real simulator evidence are still required.
- **Linked transport, R-001.** A request now keeps the same fair-gate ticket
  during cancellation polling within its total deadline. The existing physical
  slot and request completion evidence remain in force. A virtual-clock
  regression checks ticket identity across poll boundaries. Whether production
  request admission ever starved remains unknown.
- **Tk events, R-002.** A paused consumer previously accumulated one queue
  projection for every producer publication. In the exact current capture,
  a newer projection replaces the queued one. Explicit completions and log
  events retain their order and are not size-limited by this change. A synthetic
  paused-consumer fixture and a worker-rotation fixture exercise both paths.
- **Tk checkpoint, WLA-016.** Updater and active ordinary close now prepare
  the durable checkpoint off Tk, behind the corresponding command fence. The
  helper still requires actual writer quiescence and the verified continuation.
  Existing updater and continuation fixtures cover a held preparation and
  refused worker start. Other synchronous close/admission work remains to be
  inventoried and qualified. The Qt checkpoint callback already runs off GUI.

See the issue for exact hosted workflow results for subsequent commits.

## Persistence, cache and legacy transport follow-up

- **WLA-011.** The Activity writer holds an independent cooperative lock over
  its bounded sidecar and leaves accepted work in the old ledger. Legacy
  history is read-only seed and fallback. Snapshot corruption remains scoped
  to Activity. A held publication fixture verifies that a real Import job can
  commit and read back its original ledger while the sidecar writer remains held.
- **WLA-005 and WLA-014.** Foreground linked full-photo reads in both toolkits
  can bypass a contended local cache. Explicit preload, cache receipts, content
  and permission proofs and the single physical linked slot retain their
  ownership rules. The held thumbnail-fsync fixture covers the cache boundary.
- **WLA-007.** Legacy metadata reads are bounded. Asset writes stream under
  the Gallery file envelope. Bounded slices check a monotonic body deadline
  and tighten a supported socket timeout. Legacy wrappers can still outlive the
  deadline during a blocking read. A refused response can leave the mutation
  outcome uncertain. AI claim and completion stop without assuming rollback
  or submitting a contradictory completion after a lost reply.
- **WLA-006, Qt explicit form save.** The Settings window delegates the exact
  draft to its authoritative configuration owner. Only its completed, verified
  result can close the form or continue a requested connection test. Tk Save,
  Save and Test, and the Watcher settings sheet now persist through their
  captured background owner. Tk marshals the result to the owning form and
  fences update, close, restart and Watcher reset while the save is pending.
  The Tk header credential editor submits its own form snapshot to the same
  owner. Failure preserves the modal draft. Save & Test uses the exact verified
  saved configuration. Secondary preference and bootstrap paths still need
  held-owner coverage.
- **WLA-006, Qt AI preferences.** Save and Start use the existing asynchronous
  Settings owner for a fresh read and an exact changed-field write. Start
  prepares its worker only after verified readback of an enabled configuration.
  A failed save preserves the typed draft. The write owner keeps conflicting
  settings, close, restart and update fenced until completion. No TeX manual
  impact for this scheduling change to the existing settings workflow.
- **WLA-015.** Optional catalogue persistence uses one process-wide daemon
  writer, one pending latest snapshot and atomic replace. A provider stall can
  leave the current staging file unused at exit. The last complete catalogue
  remains available and a held optional write cannot retain process exit.
  The isolated process fixture holds the writer during fsync and verifies its
  prior committed catalogue after exit.

## Safe recovery and provider follow-up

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
- **A8.4, unattended native restart.** The Tk and Qt fixtures hold Activity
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
- **A6, Tk startup Finish.** A transient inspection error retries through
  the existing Tk flight poll for up to 60 seconds, with a two-second delay.
  Only one inspected binding and generation can admit its uniquely verified
  Finish. The restored worker provides live Review for the exact head.
  Explicit action cancels the startup offer. An invalid journal or ambiguous
  session identity stays available to review.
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
- **WLA-016, Tk updater identity.** Installation inspection now runs inside
  the admitted handoff worker before Watcher checkpoint preparation. Source
  mode offers the existing cached verified installer through Tk without
  pausing Watcher. A real Windows registry or lease stall has separate
  acceptance coverage. No TeX manual impact from moving the inspection.
- **WLA-019, recorder release.** Failed native close keeps the same handle
  and fences sampling and reopen. Shutdown retries that handle with bounded
  delay. The recorder publishes `recording_ended` after close and terminal
  checkpoint readback. A report that depends on that recorder waits for it;
  photo-only drain does not. Fixtures use simulated native release.

## Runtime recovery follow-up

- **A6.2 and A6.9.** The current Tk and Qt Import status observes cached facts
  for its exact FIFO head. It shows the retry reason and known deadline, then
  clears after progress. Pause and Cancel keep their own presentation. A
  repeated unchanged fault retains its durable retry history and one Activity
  warning per condition.
- **A6.3.** Both frontends send Pause, Resume and Cancel to the shared Import
  worker. It observes Pause and Cancel again at the last pre-dispatch checkpoint,
  before the write-ahead mutation marker. Withdrawal preserves the original and
  avoids spending a retry. Resume keeps the original FIFO head. An already
  admitted request retains its owner through the normal receipt path.
- **A6.3 and A2.5.** Qt retains an explicit Exit or Restart while its Settings
  write or connection test is the only blocker. Settings publishes the exact
  command generation and save outcome to the shell. Readback permits the
  original close admission. A failed save preserves the editable draft.
  A newer close choice supersedes the earlier one. Changed Settings work
  or a new competing owner cancels the queued action.
- **A1.3 and A1.4.** Both startup switches submit only the requested preference
  to the existing Settings writer. Windows registration finishes in that same
  background work after verified local readback. A refused save restores the
  last verified choice, while a registry failure leaves the newly saved choice
  and a distinct visible error. Separate hosted fixtures hold both adapters.
- **A1.4.** Saving the language, selected backend or thumbnail batch requires a
  synced staged file and exact destination readback. A verified late replace
  error can settle the same choice. A transient read error allows one more
  read. Divergent bytes remain a refusal with no repeated replacement. These
  preferences cannot grant upload access or modify protected credentials.
- **A1.4.** A thumbnail batch choice uses the local preference writer in both
  Settings frontends. A proven temporary sharing refusal gets a bounded retry
  for the same choice. A terminal refusal keeps the draft selectable. The
  verified saved size remains effective until the new selection is read back.
- **A1.3 and A1.6.** Tk keeps one freshly verified, explicit gallery choice in
  the picker while the Settings worker publishes it for an initialized profile.
  Workspace verification precedes the remote read. The Settings worker checks
  the retained-work ledger and the mode owner rejects a superseded view.
  Presentation waits for the result. No TeX manual impact for moving existing
  validation and protected publication off Tk.
- **A1.3 and A1.6.** The Qt Watcher folder shortcut displays the cached saved
  path when it opens the picker. It submits the one selected field to Settings
  and updates the label from verified readback. The native fixture holds the
  writer while Qt responds and checks that refusal preserves the old path.
- **A1.3 and A1.6.** The Qt Settings connection label reads the immutable
  mode snapshot. The current mode check and authenticated test run together on
  the read lane. The fixture holds the mode owner and verifies that a stale
  API-key presentation cannot authorize the legacy test.
- **A1.3 and A1.6.** Choosing the saved API key in Tk and Qt uses a physical
  Settings writer. Repeated selection leaves one request pending. The writer
  keeps competing upload and installer work fenced until the mode reads back.
  Tcl still dispatches callbacks and Qt can open Activity while publication is
  held. No TeX manual impact for
  moving the existing authorized mode choice off the event loop.
- **A1.3 and A1.6.** When an explicit Tk connection test verifies a working
  endpoint spelling, the Settings worker checks the accepted connection and
  saves its route. The existing deferred close can follow the same write.
  The saved endpoint becomes visible after readback and a newer unsaved edit
  stays available. No TeX manual impact for moving the route write off Tk.
- **A6.3.** Tk keeps one ordinary Restart or Exit through the same Settings
  wait. The existing event pump resumes the normal checkpoint against the
  verified saved generation. Failed saves, conflicting newer work, and
  explicit Stop invalidate the deferred intent.
- **A6.3 and A2.5.** Tk and Qt retain one Exit or Restart during cancellable
  Watcher startup. The shell asks the current start owner to cancel and waits
  for its terminal acknowledgement. Ordinary close rechecks the remaining
  owners before acting. A new startup generation invalidates the old close.
- **A6.3 and A2.5.** Both shells retain one ordinary Exit or Restart behind
  the exact admitted Finish. Inline text names the pending action. The shell
  waits for successful completion and physical release before re-entering
  normal close admission. A failed, cancelled or replaced Finish withdraws it.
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
- **A2.3 and A2.5.** Tk can retain an ordinary restart while only the exact AI
  worker remains active. Its Stop request prevents new claims, and the shell
  observes physical release before closing. A newer explicit Exit replaces the
  pending Restart. Existing backend-switch and updater admission still apply.
- **A6.7 and A1.5.** The existing Tk and Qt updater dialogs animate an
  indeterminate indicator during verified installation preparation. The byte
  progress bar remains reserved for downloads. Terminal handoff, failure and
  shutdown clear the animation through the existing UI owners.
- **A4.2 and A6.9.** If the Tk updater physically exits without a result, its
  event-loop poll issues one existing failure status and clears preparation.
  An admitted worker that raises a process-level exception also emits a
  sanitized outcome. Both keep the verified offer available and suppress
  automatic installer replay. No TeX manual impact for recovering the
  existing update dialog when its worker ends unexpectedly.
- **A6.7.** Tk Support diagnostics can immediately show or copy the cached
  report during a held log read. One optional reader adds the redacted log
  excerpt to the matching panel generation. Existing manual text already
  describes immediate support access during a held optional read.
- **A6.7.** Both Support reports can distinguish the effective UTC choice
  from pending persistence without opening the sidecar or contacting the
  simulator. They report the actual writer, time since the choice and the
  next retry delay while the save is outstanding. No TeX manual impact for
  adding these fields to the existing technical diagnostics.
- **A5.1 and A6.2.** An optional Activity snapshot denied by the filesystem
  gets one delayed publication attempt under its existing owner. The retry
  reuses the complete snapshot without adding events twice. Both accepted-work
  storage and report finalization remain independent of this optional writer.
- **A3.3.** A verified server retry, including a safe inventory refusal with
  a valid HTTP 503 Retry-After, uses the current owner's monotonic timer.
  The existing saved wall deadline covers restart. Focused fixtures cover
  forward and backward wall-clock changes, status projection and FIFO order.
  The Retry-After parser also accepts the three HTTP-date representations with
  the same bounds, including the fixed-width `asctime` date with implicit UTC.
  Duplicated and folded hints remain invalid. [RFC 9110, section 5.6.7](https://www.rfc-editor.org/rfc/rfc9110.html#section-5.6.7).
- **A5.2 and A5.4.** Complete accepted-work ledger publishers check the
  encoded UTF-8 envelope before replacement and require file fsync. An
  over-limit or unflushed write keeps the previous readable ledger. The
  existing binding-first ownership fence remains available after refusal.
  The repeated large-Import fixture measures full snapshot bytes and checks
  exact retained histories across a fresh store and binding owner.
- **A4.2 and A4.6.** Tk catalogue admission preserves an already-started
  worker through a late start exception. A refused start clears its own
  admission so the same workspace can retry. The native fixtures check
  obsolete generation handling and the terminal result of the actual owner.
- **A4 and A6.** The active Photos viewport in Tk and Qt retains its rendered
  thumbnails across a typed temporary read failure. `GalleryThumbnailRetry`
  owns the validated server delay, physical release witness and bounded backoff.
  Both frontends ask it for the next wake and use their native timers to resume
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

## Automatic recovery decisions

| State and authority | Automatic action | Condition for awaiting review |
| --- | --- | --- |
| Source temporarily unavailable or unchanged FIFO head refused before dispatch | Retain exact generation and retry on the existing cadence, honoring the durable Retry-After floor | Source generation, destination, or accepted order can no longer be proved |
| Response lost after dispatch | Reconcile only an exact supported operation or report receipt, with source, target and identity preserved | A matching receipt for the exact source generation, target and operation identity releases that item. Otherwise retain it for Review; a timeout or later successful retry is not proof that the first dispatch failed |
| Watcher, Import job or continuation replace synced but first read failed | Re-read under the same cooperative writer and adopt only the complete intended row | Persistently unreadable or divergent evidence retains its bytes and blocks mutation |
| Read-only projection differs from literal journal | Present verified normalization and compare the next write with the literal file | Malformed original evidence prevents a new empty baseline |
| Version-two Watcher pending paths appear out of order | Confirm identical path counts, sync and read back the exact damaged journal into one bounded `.watch-drain-repair-witness` in the session, then restore and verify the FIFO order | A temporary witness or publication failure leaves the primary retryable. Changed membership or invalid item/order evidence blocks repair. The witness carries no replay authority |
| Pending startup Finish with proven original binding and single session | Retry transient inspection with one reader. Both shells can keep observing an exact armed missing journal after the window opens and admit the same verified Finish once | Explicit interruption, force finish, target or scope change, or multiple possible sessions |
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
| Explicit Tk Restart or Exit while Settings is the only blocker | Keep one request and observe the current Settings generation in the existing event pump | Proceed only when that generation committed successfully and remains current, with no competing owner. Failed save, replaced generation, explicit Stop, or conflicting work invalidates the pending action |
| Explicit Tk or Qt Exit or Restart during Watcher startup | Request cancellation of that exact startup. Re-enter ordinary close after its terminal acknowledgement | A newer startup generation or another conflicting owner requires fresh admission |
| Explicit Tk or Qt Exit or Restart during ordinary Finish | Retain the latest explicit close choice and proceed when the same finalizer completes and releases its owners, including verified closure of its temporary Gallery access | A failed, cancelled or replaced finalizer, or a competing write owner, withdraws the deferred close. An unresolved key keeps the existing scoped retry or review reachable |
| Explicit Qt Exit or Restart while only the UTC handle is draining | Retain the latest close choice, keep the event loop responsive and resume ordinary close after the exact UTC reservation releases | A changed UTC demand or reservation, a paused recorder still holding its native handle, or another admitted owner requires fresh close admission |
| Explicit Qt Exit or Restart while a link command is writing | Wait for that exact credential owner to release. Re-enter ordinary close once if it was the sole blocker | A competing writer or another link generation invalidates the pending close. Pending permission checks can be withdrawn before any credential write is admitted |
| Confirmed Qt Watcher Reset while a UTC setter still owns its call | Withdraw further corrections. Leave the event loop available while the Reset command waits for native release, then clean only the owned queue | A live writer continues to own its operation. Screenshot originals remain available across the exact Reset |
| Qt Flight preference readback after a choice or Watcher Reset | Read the flight settings on the same command lane. An unreadable result keeps the last known choices visible with one inline status | Other Watcher completions use their cached presentation. Preference publication and recorder authority remain with their current owner |
| The current UTC preference is not yet durable | Keep the latest explicit runtime choice, retry its local sidecar on one writer and clear the pending condition after exact readback. Support reads the timing without touching the sidecar | A controlled restart carries pending OFF. A cold launch after forced loss can only observe durable evidence |
| Thumbnail batch preference hits a proven temporary file lock | Retry the same latest choice on one local writer. Verify it before making it effective | After the bounded attempts or a permanent refusal, leave the draft editable and keep the last verified value in use |
| Qt next-launch interface choice hits a proven temporary file lock | Keep the prior verified value and save the exact new choice off the event loop. Retry without an extra confirmation. Let the existing restart owner apply it after readback | Keep the draft available on permanent refusal. Existing Exit, Restart and installer handoff retain priority |
| Qt close granted while optional Activity is writing | Observe the existing bounded flush budget on the Qt timer and recheck close admission before retiring the writer | A newly conflicting protected owner can still refuse closure. Activity remains writable if closure is refused |
| Legacy Tk ordinary close after Stop has been requested | Observe required writers on one UI timer and complete the original Exit or Restart after physical release | A slow writer keeps the close pending and its owner is logged once. The existing close-to-tray action can withdraw a draining ordinary Exit. Explicitly retained Force Finish transport keeps its separate bounded exit policy |
| Legacy Tk AI start with edited settings | Verify the captured configuration on the existing Settings worker before requesting fresh AI mode admission | A failed save keeps the draft. Explicit Stop or a pending Exit withdraws AI launch while the Settings owner finishes its transaction |
| UTC/recorder close or admitted AI heartbeat still physical | Stop new work and retain the current resource owner while unrelated work uses its own path | The dependent action remains pending while native or network release is unknown |
| Linked credential no longer fresh | Use supported refresh under the exact existing issuer, account and scope | Expired or revoked consent requires explicit authorization |
| Temporary saved-link discovery or refresh failure | Both shells use one bounded safe retry after physical release. Refresh retries the original grant only after proven no dispatch and rollback of its local rotation fence | A dispatched refresh with an unconfirmed outcome stays fenced. New consent remains explicit |
| AI claim or completion reply lost on a recovery-capable server | Read status for the exact saved attempt. Reissue only the same supported claim request. Once a completion has been attempted, observe its result until the original lease resolves | Missing protocol support, changed credential scope or unverifiable local or server state holds the previous attempt. Stop withdraws further admission |
| Contended optional Photos cache or Activity sidecar | Read through the existing authorized path or continue accepted-work storage under its separate owner | If current authorizing evidence is unavailable, the request remains fenced |
| Legacy Tk local cache status probe cannot construct or start | Restore the current snapshot to the existing coalesced timer. Keep a worker that entered before the error until its result drains | Replaced session, cancelled generation or disposed workspace invalidates the probe |
| Tk Photos read worker cannot construct or start | Retry once after a proven refusal while the same view and read remain authorized. Both thumbnail transports keep the pending rows and use the shared viewport retry | After the second confirmed local refusal, the existing scoped retry becomes available. A worker that already entered remains the exact result owner |
| A current Tk detail worker retires without reporting | Keep the mounted grid and publish one scoped retry action after observing physical exit and draining queued outcomes | An obsolete selection or closed view withdraws the error. A new read still uses the current detail's exact authorization |
| Tk updater worker retires without completing its visible phase | Settle the preparation indicator once and preserve the verified offer. Leave checkpoint cleanup on its original path | A missing result gives no authority for automatic installation or helper launch |
| Visible thumbnails partially loaded when a temporary read fails | Keep admitted pixels and retry missing visible rows on one backoff timer after the prior request retires. Honor valid Retry-After | Unknown server pause, unclassifiable response or expired authority remains fenced |
| Qt album reads temporarily fail while the same gallery is open | Keep that gallery and retry after the monotonic delay and physical release. Preserve current selection and still-authorized Lightbox content | An album or session replacement withdraws the old retry. Refused authorization and unclassified responses require their existing scoped actions |
| Qt Lightbox opens while the same gallery has a pending thumbnail retry | Serve the selected authorized detail independently. Keep the existing thumbnail deadline and physical-release witness, and resume the original retry when the Lightbox closes | Leaving the gallery or changing the session invalidates its saved retry. An old detail result cannot replace the current photo |
| Stale UI generation or late worker callback | Ignore or dispose obsolete presentation while preserving the original physical outcome | A live mutating owner may release only after its own confirmed completion |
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
| Tk Photos catalogue, thumbnails and detail | `photos/tk/workspace/catalogue.py` owns the current request and snapshot. `NativeGalleryQueueMixin` retains actual workers through late starts and cancellation. While a thumbnail batch retires, there can be one selected detail worker and one pending replacement. Disposal withdraws timers and stale results. | Page, refresh and prefetch retain their existing shared viewer owner. Remote requests still share the fair authenticated session gate, and a pending thumbnail retry still needs its physical release witness. |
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
| AI recovery intent | Verified local attempt identity and submission phase plus the server's exact credential-bound record and per-key admission floor. Completion leaves a non-secret local witness until the server confirms the result or expiry. | A newer active job, a locally assumed timeout or an unsupported server cannot release the old attempt. Client uses the same legacy mode only when no recovery record exists. |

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

The table maps the historical source paths above to observed behavior in the
205-selector Windows replay on `f59498d09c439bb2ab977ad71d1254724a1b4a03`.
Test names below are in its `winapp-selected-ids.json` artifact. The last column
identifies where the focused evidence stops. [Focused Windows replay](https://github.com/klusik/PHP_gallery/actions/runs/46690549713/attempts/2).

| Finding | Current evidence and representative hosted test | Residual scope |
| --- | --- | --- |
| WLA-001 | Implemented and exercised with a held native transmit and Qt heartbeat in `test_stop_returns_while_native_transmit_is_held` and `test_capture_utc_stop_stays_responsive_during_native_write`. | Full entry-point parity and physical MSFS. |
| WLA-002 | Implemented single physical owner, held native open/close, and refused delayed starts in `test_manager_retains_owner_through_held_native_open_and_close` and `test_manager_start_failure_fences_late_worker_entry`. | Simulator and driver behavior is external. |
| WLA-003 | Tested original slot retention after start raises and ambiguous loopback upload in `test_transport_start_exception_retains_admitted_worker` and `test_loopback_upload_lost_reply_keeps_one_ambiguous_dispatch`. | The global physical gate is an intentional mutation and credential fence. A held resolver can delay another session. |
| WLA-004 | Tested construction failure, stale callbacks, bounded mailbox and independent terminal publication in `test_read_lane_construction_failure_recovers_admission` and `test_read_lane_terminal_is_independent_of_full_data_mailbox`. | A live predecessor can still retain its lane. |
| WLA-005 | Verified optional filesystem lock bypass for authorized full detail in `test_foreground_detail_bypasses_held_thumbnail_cache_lock`. | The authorized network path still observes physical transport contention. |
| WLA-006 | Verified explicit Settings persistence while the event loop remains active in `test_write_runs_off_tk_and_result_updates_only_on_delivery` and `test_runtime_settings_save_keeps_qt_responsive_and_guards_storage`. | Complete bootstrap, secondary preferences and held vault parity are open. |
| WLA-007 | Verified bounded legacy response, stopped polling after ambiguous claim and no contradictory completion in `test_legacy_response_limit_stops_without_route_replay` and `test_ambiguous_ai_success_completion_is_not_reported_again`. | Platform DNS, blocked headers and opaque wrappers can outlive body observation. |
| WLA-008 | Verified retained AI mode owner during a real held heartbeat thread in `test_ai_worker_retains_active_state_until_heartbeat_returns`. | Process exit requires server-side claim evidence to resolve the last request. |
| WLA-009 | Verified a shared SimBrief deadline and eligible GET retry in `test_simbrief_total_deadline_stops_a_slow_drip` and `test_simbrief_retries_one_transient_get_within_shared_deadline`. | Provider I/O is injected. |
| WLA-010 | Verified a slow report reply that requires exact receipt reconciliation in `test_slow_response_body_reconciles_without_upload_replay`. | Only a verified target/report/checksum outcome authorizes a result. |
| WLA-011 | Verified optional Activity isolation while Import saves and reads back its accepted job in `test_held_activity_sidecar_does_not_block_real_import_save`. | Optional history still follows its independent capacity policy. |
| WLA-012 | Existing reserve and malformed-read fences exercised by `test_admission_reserve_keeps_room_to_acknowledge_existing_head` and `test_failed_restore_cannot_authorize_empty_initialization`. | Long Import history growth and complete crash-boundary coverage remain open. |
| WLA-013 | Reproduced a late disposed Qt Music menu and verified its guard in `test_gallery_music_popup_allows_hide_after_native_disposal`. Native Tk detail/slideshow passed `test_page_detail_manual_slideshow_and_close`. | Tk Photos worker and callback fault coverage is partial. |
| WLA-014 | Verified shared full-detail bypass and its rendition boundary in `test_foreground_detail_bypasses_held_thumbnail_cache_lock` and `test_pixel_limit_fallback_uses_only_authorized_thumbnail_once`. | Thumbnail/batch eviction, authorization and exact media proof retain their existing owners. |
| WLA-015 | Verified one bounded latest catalogue slot and process exit while an optional write is held in `test_writer_coalesces_process_wide_behind_one_daemon` and `test_held_optional_save_does_not_keep_process_alive`. | Interruption can retain the sole in-progress staging file. |
| WLA-016 | Verified a real held workspace check during Tk close and updater progress in `test_ordinary_close_keeps_tcl_responsive_during_real_lease_verification` and `test_checkpoint_preparation_does_not_block_updater_poll`. | Held cancellation and all configuration/layout/vault stages remain open. |
| WLA-017 | Verified responsive cancel and exact `.part` writer retention in `test_cancel_while_download_fsync_is_held_waits_for_worker_completion`. | A physical provider/OS stall can still outlast the caller. |
| WLA-018 | Verified updater post-admission start exceptions and delayed refused linked target in `test_worker_start_exception_after_admission_keeps_owner` and `test_transport_failed_start_fences_delayed_target`. | Other start paths have their own ownership contracts. |
| WLA-019 | Verified same recorder retained through failed close and the report checkpoint dependency in `test_native_close_failure_retains_recorder_until_release_is_confirmed` and `test_report_drain_requires_live_recorder_terminal_checkpoint`. | A persistent native failure retains the dependency. |
| R-001 | Reproduced ticket competition synthetically. Verified stable ticket and later preload backlog with `test_transport_keeps_its_fifo_ticket_across_cancellation_polls` and `test_foreground_stays_ahead_of_sustained_preloads`. | Production starvation and accepted-upload reorder were never established. |
| R-002 | Reproduced growth of replaceable current snapshots when the Tk consumer pauses. Verified coalescing without control reorder in `test_tk_capture_queue_coalesces_snapshots_without_reordering_controls`. | Bounding the generic lossless stream needs explicit producer semantics. |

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

## Hosted checkpoints

The immutable comparison base is `9779d8a8e44a810109eab6fc78568d571bddfce6`.
`83ea6072c5664ea65e8040e718f061bec2ed37bb` passed BASIC. Its focused pool
reported 167/168 and identified a Qt navigation fixture that began already
on the destination page. Broad Windows and Linux reports each found the
same four failing or errored fixture IDs in catalogue and redirect tests.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46672270975),
[focused](https://github.com/klusik/PHP_gallery/actions/runs/46672360942),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46672361264).

`fd10f2d0c56230068b19cad06938471ff8a039a3` recorded 187 successful test
callbacks with zero skips, errors or failures in the Windows Tk/Qt JSON.
The central validator rejected the selector order, and BASIC and recovery
source contracts found incomplete SimBrief fixture declarations. The
checkpoint remains unqualified even though the fixture bodies ran.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46676052441),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46676086011).

`1c8909935a9efc9b367cd961e0a3e50f32689836` passed BASIC and recovery
source contracts. The validated Windows Tk/Qt report contained 190 passes
in 194 selections, including held UTC Stop in Qt and native recorder close.
Four failing/error fixture IDs concern HTTP framing setup, two prepared
updater-gate tests and the restarted workload. Broad Linux also caught a
stale localized Settings command fixture. These runs do not qualify the SHA.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46678106378),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46678156721),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46678154379).

The same SHA built the frozen Windows installer. The installed-update report
authenticated both predecessors and observed the active Tk-to-Qt restart in
the same flight session with both source hashes and the exact queue preserved.
It failed profile comparison at `roaming/upload_state.activity.json`, the new
optional Activity sidecar. Later journeys in the installed matrix were not
established by that run. [Installed update diagnostic](https://github.com/klusik/PHP_gallery/actions/runs/46678156296).

Stop linearizes at the UTC worker's write-admission fence. One setter
admitted before Stop may still reach the native call while draining. This
fence admits no later setter or competing physical writer. The Qt fixture
observes the command worker's Stop, following the UI click. No TeX manual
impact for the internal duplicate-close fence and fixture corrections.

`36c58a30622b50dca11df6ca5c8681174463924d` passed BASIC and the recovery
source contracts. The Windows Tk/Qt report contained 195 passes in 197
selections. The restarted exact-Finish workload, held ordinary workspace
lease, and sustained foreground/preload admission cases passed. The two
exceptions were an incomplete updater progress fixture and a real late Qt
Photos hide event after native disposal of its Music menu. The Photos close
path now checks native popup liveness before acting. No TeX manual impact for
the disposal guard because popup actions and presentation are unchanged.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46680671572),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46680714512).

All 18 Windows installed journeys passed on this same SHA with a frozen
2.0.8 candidate and authentic 1.7.1 and 2.0.0 predecessors. The report
includes exact active Tk-to-Qt and Qt-to-Tk continuations, linked backend
switching, profile preservation, installer refusal and recovery. The result
covers this SHA and these predecessor versions. [Installed update diagnostic](https://github.com/klusik/PHP_gallery/actions/runs/46680707493).

That run's mixed discovery/transport workload covered 10,805.5 virtual
seconds. It accepted 52 originals, confirmed 39 upload receipts, preserved
all 52 originals byte-for-byte, recorded 52 terminal dispositions and zero
duplicate dispatches, and persisted completion. The separate restart workload
retained the original cutoff and one ambiguous dispatch. These fixtures use
injected transport and do not count operator prompts or establish one combined
restart-to-confirmed-upload journey on the live service.

`dc956c2a27aeabb80638bb9c418549a091b94f5c` adds Qt ordinary startup Finish
and the native popup guard. Linux broad regression reported 1,688 passes,
309 skips and zero failures or errors. The focused Windows report recorded
201 passes in 202 selections. Its only failure was the Qt startup test's
cleanup calling a method absent from the capture view. BASIC and recovery
source contracts found one incorrect constructor return annotation. The
follow-up uses the actual view cleanup and restores the constructor annotation.
In Windows broad discovery, the native Tk viewer partition timed out before
publishing its report. The remaining partitions reported 1,745 passes and
124 skips. Its child log identified a full-detail fixture which called a
fake session lacking the authorized cache-bypass keyword. The native viewer
fixtures now follow the production signature and retain their original
assertions and partition budget. No TeX manual
impact for the internal admission arbitration and fixture cleanup.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46684964669),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46685021653),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46685019190).

`d16903696642a0b591d3c36817462d40eb24edec` passed BASIC, the recovery source
contracts and 203 of 203 focused native Tk/Qt regressions with zero skips.
It adds the synchronized Qt Finish admission/cancel ordering and verifies
the real Qt startup timer fixture. The issue's independently covered
criteria A1.1, A3.5, A3.6, A3.7, A4.3, A4.5 and A5.1 have evidence links.
The focused PASS cannot replace the complete Windows partition report.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46687163355),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46687204693).

`29e53afd5dc1a94dcffe49b1c69cf5d0b8581319` passed BASIC, the recovery source
contracts and 204 of 204 focused selections, including the previous Tk Photos
timeout case. Both broad profiles reported all 1,998 expected IDs. Linux
reported 1,689 passes and 309 skips. Windows reported 1,872 passes, 125 skips
and one assertion failure. The pixel-limit fixture now expects cache bypass
only for full detail and still compares every authorization and cancellation
input between its full and thumbnail requests. No TeX manual impact for this
test expectation correction. [BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46688513382),
[focused and source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46688552399),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46688552209).

The first native run on `f59498d09c439bb2ab977ad71d1254724a1b4a03` caught
the Tk loopback server returning its own HTTP 504 while the test was still
checking Activity, passive Review and durable retained Stop. The positive
receipt fixture used an individual UI step's watchdog for the entire held
server response. The Tk and Qt fixtures now release the response after the
retained Stop and lease assertions, or during cleanup. Individual event-loop
watchdogs and the production transport deadlines still apply. No TeX manual
impact for the internal test synchronization change.
[First native run](https://github.com/klusik/PHP_gallery/actions/runs/46690549713/attempts/1).

A same-SHA retry of the native job passed all 205 selections with zero skips.
BASIC and recovery source contracts passed. The broad reports contained all
1,998 expected IDs on each OS, with 1,873 passes and 125 skips on Windows and
1,689 passes and 309 skips on Linux. Both reported zero failures or errors.
The frozen 2.0.8 installer passed 18 journeys with authentic 1.7.1 and 2.0.0
predecessors. This checkpoint predates the subsequent fixture and runtime edits.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46690511882),
[focused retry](https://github.com/klusik/PHP_gallery/actions/runs/46690549713/attempts/2),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46690548193),
[installed](https://github.com/klusik/PHP_gallery/actions/runs/46690549558).

On `552c2726650b59d597120a4f7342214557dcfd1d`, BASIC, recovery source and
all 209 focused tests passed. The complete Linux partition identified an
untranslated credential draft message in all three catalogs. The correction
adds those translations and localizes the stale connection refusal.
No TeX manual impact for matching the existing localized dialog behavior.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46696155497),
[focused](https://github.com/klusik/PHP_gallery/actions/runs/46696197863),
[partitions](https://github.com/klusik/PHP_gallery/actions/runs/46696201588).

The separate hosted Watcher capacity case passed on the same SHA. It exercised
1,000, 5,000, 10,000 and 19,900 synthetic source generations. At 19,900,
the 17,747,062-byte journal restored in 5.96 s and replacement plus strict
readback took 3.00 s on that runner. An isolated Tk timer observed a longest
active gap of 635 ms. Long repeated Import history, application rendering and
provider throughput need separate evidence. [Capacity run](https://github.com/klusik/PHP_gallery/actions/runs/46696378669).

Watcher's snapshot burst is verified against the paused Tk consumer. Lossless
control backlog remains unbounded. The existing tuple stream combines
terminal, upload, receipt, refresh and Activity messages across producers.
`EventDeliveryMixin` uses these tuples for both Activity history and control
presentation. Further bounds require explicit producer classification before
the events reach Tk, followed by pressure tests for both delivery policies.
Live provider and native host behavior, installed 2.0.8-to-2.0.9 migration, and
protected FULL require separate measurements.

Robert reported successful use of WinApp 2.0.7 with MSFS 2020. His complete
flight export was outside the analyzed archive. The maintainer used WinApp
2.0.7 with MSFS 2024. The maintainer's export review recorded 8,665 valid
telemetry samples, 148 of 148 confirmed photographs in the journal, a completed
session, and four valid language editions of the PDF report. All four PDF
hashes matched their manifests and receipts. These are reference results for
WinApp 2.0.7. A later support report captured by installed 2.0.8 in Qt contains
a retained log entry with the same 8,665 samples and adjacent SimConnect
dispatch and open errors. The retained tail has no per-flight WinApp version
marker. Physical simulator acceptance for installed WinApp 2.0.8 and the
WinApp 2.0.9 #458 candidate remains open.

Hosted installed qualification now admits the published WinApp 2.0.8 common
onedir setup from Gallery release `v_1.8.8` as an authenticated predecessor for
a higher tracked target. Its two helper journeys use independent Tk and Qt
profiles, active capture, the exact frozen target, and retained profile and
setup readback. At that report, the tracked target was 2.0.8, so it recorded
`NOT_APPLICABLE` for this migration. The current 2.0.9 candidate requires a
new exact 2.0.8-to-2.0.9 run.

At `71d0239d97771aa6ff4817c026af6fa484a3c2bf`, both PHP database jobs and
BASIC passed. The native log recorded individual Tk and Qt updater indicator
passes and the Tk context owner pass. The native run reported catalogue and
recorder fixture failures, a Tcl teardown error, and the unchanged process timeout.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46756445182),
[database](https://github.com/klusik/PHP_gallery/actions/runs/46756487508),
and [native diagnostic](https://github.com/klusik/PHP_gallery/actions/runs/46756492320).

At `6653db3d5ee0fbc0957269d423f716b4b812d97c`, BASIC and Recovery source
contracts passed. The shared thumbnail retry, both Tk tests, and the Qt
partial-viewport retry passed individually. The grouped native run remained
incomplete after a Qt held-recorder fixture and the owner deadline. The
repeated Import fixture preserved three jobs of 1,000 items. It published 14
snapshots totaling 21,709,904 bytes and ended with a 1,923,968-byte ledger
within the existing 256 MiB envelope. All three target bindings survived.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46762180984),
[Recovery source contracts](https://github.com/klusik/PHP_gallery/actions/runs/46762204310/job/143053473777),
and [native evidence](https://github.com/klusik/PHP_gallery/actions/runs/46762204310/artifacts/15547852859).

At `dbced1e1b0b01dd5f649aacfe3a03c093e2ff0f5`, the native child reported
268 passes with no skips or failures. The parent rejected the order of three
Offline Linking selectors. Both zero-interaction restart journeys produced
their full result, and the Tk support reader, Tk Settings wait and Qt held
recorder cases passed individually. BASIC, Recovery source contracts and
both PHP database jobs passed. [Native evidence](https://github.com/klusik/PHP_gallery/actions/runs/46763864164/artifacts/15548372407),
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46763831695), and
[database](https://github.com/klusik/PHP_gallery/actions/runs/46763862897).

On `0c3e1e994bb4d4cb3b9df189747727592019007e`, all four process restart
journeys passed. Both safe retries confirmed two receipts with zero actions
after restart. Both lost replies retained one original and confirmed the
next receipt after explicit Skip. Tk used no confirmation prompt. Qt used one
confirmation for Skip. No unexpected prompts or duplicate commits were
recorded. Both backends verified the same finalizer and recovered the
injected startup permission failure. All four journeys verified the source
hashes and the terminal session plan. The native suite reported 217 passes
in 218 selections. The one failure passed a Boolean in place of a predicate
to the Qt AI settings fixture. [Native process evidence](https://github.com/klusik/PHP_gallery/actions/runs/46715207703).

At `d34a7cdbc86c913bfda146611bcfbd27fb9ce7b1`, BASIC, Recovery source
contracts and both database profiles passed. The focused run retained all
363 unique canonical IDs in order, with zero skips, failures or errors after
repeating one Windows Qt group on the same SHA. The earlier attempt recorded
an access violation during interpreter finalization. The broad regression
proved the complete eleven-child union of 2,134 IDs on both platforms.
Windows reported 1,983 passes and 151 environment skips. Linux reported 1,787
passes and 347 environment skips. The frozen installer passed all 18
predecessor journeys in its applicable matrix. The 2.0.8 common-onedir
migration remained inapplicable because the tracked target is still 2.0.8.
[BASIC](https://github.com/klusik/PHP_gallery/actions/runs/46811750772),
[focused](https://github.com/klusik/PHP_gallery/actions/runs/46811774270/attempts/2),
[broad](https://github.com/klusik/PHP_gallery/actions/runs/46811776730),
[database](https://github.com/klusik/PHP_gallery/actions/runs/46811775517),
[installed](https://github.com/klusik/PHP_gallery/actions/runs/46811775622).

On that SHA Tk and Qt each verified all three original photographs, restored
the damaged pending projection under an exact byte-for-byte witness while
Activity remained held, and completed the same saved Finish with three
receipts. Each backend observed a dropped inventory reply followed by a
successful response. Both recorded zero retained items, duplicate commits,
additional actions, confirmations or unexpected prompts. The ambiguous
upload-response case separately retained one exact original in each backend.
[Restart artifact](https://github.com/klusik/PHP_gallery/actions/runs/46811774270/artifacts/15572135356).
