# WinApp Watcher Liveness

## Qt audit for #483

The 9 December 2026 WinApp 2.2.1 report records 49 confirmed uploads in
the original capture. The last was at 02:15:51 local time. No further
upload attempt appears before Start at 03:51:06, although the flight
recorder continued. Start stopped the original capture and recorder. The
replacement excluded 37 files present at its first scan and uploaded a
new file at 03:51:38.

The report was made at 03:52:01. Its empty queue, scan time and 0.1-second
heartbeat age describe the replacement. They do not establish the old
producer phase, how many of the 37 files it admitted, or the cause of the
gap. The original owner stopped promptly at 03:51:06. That does not rule
out an earlier temporary filesystem, ownership or transport stall.

| Strength | Finding |
| --- | --- |
| Recorded behavior | The Start command could replace an active capture, then build exclusions for a new session. |
| Confirmed source defect | The producer uses `waiting` between scans. Both health classifications omitted it from normal phases. |
| Confirmed source defect | The producer supervisor ran within the consumer loop and acquired the journal lock. A consumer waiting for physical completion or a stalled journal could prevent supervision. |
| Confirmed source defect | The notification poll did not distinguish a failed rearm from a usable Windows change notification. Periodic discovery still works when the poll returns. |
| Reproducible boundary | A blocked filesystem operation or physical transport can outlive a caller deadline. A new writer cannot safely take over until the previous one actually exits and the durable result is verified. |
| Unconfirmed hypothesis | The original capture may have missed discovery, paused admission or stalled later in the FIFO. Its pre-restart state is absent. |

Routine `waiting` between scans is healthy when the heartbeat and verified
scan are recent. Heartbeat, phase age and discovery progress have distinct
anchors. Repeated attempts cannot extend the verified scan age. A stale
producer remains visible in the list of conditions when an active transport
or an exact pending decision is shown as the primary state.

Windows notifications are hints. Periodic discovery establishes identities
within the original folder, and the producer admits eligible generations via
the durable journal. A complete scan is separate from a heartbeat, and a
partial scan may admit safe observations without proving absence. Publication
uses the queue's journal lock and accepted-work owner. The producer's scan
lock precedes journal work. The consumer coordinates the oldest item under
the recovery gate, with exact source evidence and authorized destination.
It records dispatch before transport. It advances on a verified terminal
result and deletes an original only after a positive durable acknowledgement
and revalidation of that source. Review of an uncertain transfer uses the
same gate and cannot authorize a different target or infer a receipt from a
hash alone.

The previous stabilizations at `ea7ef7d4` and `00b055d2` established the
receipt, physical completion and active source safeguards. Their historical
qualification is separate from the current Qt candidate. The earlier toolkit
and replay details below are retained as evidence from their original versions.
The UTC Support discrepancy and Gallery Playback read warnings are tracked in
[#484](https://github.com/klusik/PHP_gallery/issues/484) and
[#485](https://github.com/klusik/PHP_gallery/issues/485).

### Same-session progress and recovery

| Checkpoint | Evidence |
| --- | --- |
| Producer heartbeat and phase | The producer updates a monotonic heartbeat as it returns to its loop. Scan start and phase age identify an operation that has entered but has yet to return. |
| Completed and successful scan | A returned attempt records completion, including an incomplete or failed scan. Successful enumeration requires complete coverage of the original source folder. These observations do not imply durable admission. |
| Verified scan and admission | A scan advances the verified checkpoint only after reconciliation against the original session and its accepted-work journal. Partial discovery can admit safe observations but cannot invalidate an absent file or settle Finish. Admission tracks new durable generations separately. |
| Journal and consumer | The journal records publication after readback. The consumer records milestones for a particular FIFO head across stability, preparation, inventory, dispatch, receipt and terminal disposition. Revisiting the same stage or waiting on an active request does not advance that milestone. |
| Current owner | Health retains separate evidence for the producer, journal, consumer, transport, lifecycle and leases, including waiting time and the next safe action. A new stage or recently uploaded file does not erase another owner's stall. |

Monotonic checkpoints and ages drive liveness and retry. Wall timestamps help
match scans, admissions, journal writes and upload results to the support log.
An empty queue is healthy while full scans keep completing.

The capture's producer supervisor runs independently of the upload consumer,
the recovery gate and journal I/O. It observes bounded cached facts, records
the original incident before acting and wakes discovery in the same capture.
If the consumer health check raises, the supervisor records a bounded exception
category and still checks the producer.
If the producer actually exits, the supervisor can replace it within the
same Watcher and wait for a fresh verified scan before marking recovery
complete. Periodic discovery also covers unavailable Windows notifications.
The Qt status uses the active recovery owner to distinguish folder watching
from upload processing. It keeps the recovery caption while the replacement
scan runs, even after the producer heartbeat becomes current again.
Local retry backs off after repeated failures. An unreadable root is retried.
A different physical root is refused until the original folder is restored or
the user explicitly reviews the capture and chooses a new source. The Watcher
keeps accepted FIFO order, original startup exclusions, the saved destination
and scope, and the recorder. Refresh uses the same wake path. Saved retry
deadlines and unresolved upload outcomes continue to govern dispatch.

Before a new capture becomes active, a transient folder or storage failure
retries under the same armed owner. After the first complete source scan,
any retry of its journal publication uses that same exclusion set. If exact
readback cannot establish the original baseline, the saved capture needs
review before another boundary can be established.

If an operation remains physically active, the Watcher preserves its owner
and reports the wait. There is no safe timeout-based takeover for a Python
thread inside a filesystem call or for an in-flight upload. A future isolation
boundary for a provider that demonstrably wedges would put bounded, read-only
enumeration in a separate process. The Watcher would still validate the
returned generation, root identity and coverage before any admission. Moving
journal or transport writes would additionally require physical exclusion and
durable evidence of the original write or remote request outcome. That design
does not follow from a timeout alone.

When starting after interruption, the saved journal and the original physical
folder witness must establish one compatible open session before Start can
continue it. If the evidence leaves multiple possible queues, an overlapping
capture or uncertainty about scope, the application retains the work and
offers review. A user-selected change of gallery in Photos has a separate
route. It stores the previous capture's cutoff, waits for its physical writer,
and keeps earlier work bound to its original target.

Support shows the current cached health and a bounded history captured before
recovery. The history includes the original session and owner generation,
phase and elapsed facts, safe counters, event states, recovery strategy and
result. Stack evidence is limited to allowlisted application code locations.
The active journal is outside the diagnostics lock order. A separate local
lane saves up to 32 incidents per profile to `watcher-incidents.json`. Support
can show the in-memory snapshot immediately during a storage outage, and it
can enrich the report with verified prior records after storage responds.

Current qualification runs the feature's focused native Watcher profile for
the 840 × 620 and 1920 × 900 workspace renders and the existing receipt and
restart regressions, including the 37-photo Qt run. Complete native discovery
also exercises direct Start continuation, source replacement, held-journal
Refresh and incident history. The endurance fixture uses the real Qt event
loop and recorder with synthetic gallery and SimConnect boundaries. Physical
stalls on the original filesystem, simulator and production site require
evidence from those systems.

### Regression coverage

| Fault or user action | Reproduction and checked outcome |
| --- | --- |
| 1–4. Healthy waiting, hours without arrivals, stale heartbeat and unfinished scans | `test_watch_health` exercises the reported 0.1-second waiting snapshot, advances a controlled clock through healthy scans, and ages the heartbeat or verified scan independently during an active capture. |
| 5–8. Lost Windows notifications, polling, filesystem errors and incomplete scans | `test_watch_queue` injects wait and rearm failures, an unreadable root and partial subtree coverage. Partial admission keeps the final scan barrier pending. The native Qt recovery case finds arrivals using polling with notifications silent. |
| 9–12. Journal write failure, producer exit, live HTTP and late physical completion | `test_watch_recovery_integration` fails readback after publication and fences recovery by fault revision. `test_uploader_fifo` fails producer starts and controls physical exit. `test_watch_health` and `test_app_linking` distinguish a live transport from caller timeout and reject a late dispatch. |
| 13. Lost upload response | `test_qt_lost_reply_retains_exact_head_after_restart` retains the uncertain head across a native restart. `test_consumer_fault_cannot_be_cleared_by_producer_or_replay_dispatching_head` exercises a failed uncertainty write while the producer safely admits the next item. |
| 14–16, 18, 20, 22. Recorder continuity, baseline, 37 arrivals, Refresh, original incident and Qt responsiveness | `test_watcher_qt_loop_recovers_producer_and_preserves_outbreak_fifo` pins the same active capture, original exclusions, recorder and UTC owner across a producer exit. It refreshes during a held recovery scan and sees the original incident settle while Qt keeps processing events and the first confirmation is held. All 37 sources are uploaded in sequence. |
| 17, 19, 21. Repeated failures, stale Start and held journal | `test_supervisor_retries_dead_starts_and_retains_live_stalled_owner` checks bounded backoff and one wake for the same stalled owner. The Watcher continuation and native Photos cases fence repeated or stale Start. `test_refresh_and_incident_capture_do_not_wait_for_held_journal` keeps both paths available during a held journal lock. |
| 23–24. Explicit target change, no replay and source retention | `test_photos_watcher_transfers_only_its_confirmed_temporary_authority` checks the explicit Photos handoff. The continuation cases reject unverified cutoff or an unrelated target. FIFO, linked upload and Qt endurance cases retain original files without confirmed receipts and check the exact upload sequence. |

## Historical audit

**Historical audit and implementation evidence:** This record describes the
pinned pre-2.2.0 source and later checkpoints. Tk owners, backend switches,
fallbacks and test invocations in this record are retired. For current
implementation and removal of discovered remnants, follow the binding
[Qt-only policy](WINAPP_GUI_BACKENDS.md). Preserve the shared safety invariants
and original evidence; do not restore obsolete GUI paths.

## Pinned baseline and scope

This audit starts from `160c18c4f0969ba4d652880a2dfcf39f2c9c8852`, observed
on 2026-11-30 on `develop` and the authorized feature branch. The prior scoped
feature validation was WinApp `2.0.7`; it was not protected FULL. The current
patch-only integration candidate is WinApp `2.0.8` (`winapp/VERSION`). Hosted
evidence recorded here applies to 2.0.7 and does not qualify 2.0.8. A new
profile selects PySide6 by default (`uploader/gui_backend.py:DEFAULT_GUI_BACKEND`);
Tkinter remains the legacy backend and persisted selection/fallback can choose
it. Both use the shared Watcher and queue owners. These are static fault-path
findings, not evidence that a reported incident was caused by any one path.

The primary safety boundary is durable accepted FIFO work and its exact target,
source generation, and receipt. A deadline expiring does not prove that its
transport stopped or that a server write did not commit. Safe read-only review
must remain available while mutation authority stays with the true live owner.

The ownership graph and first wait table below are a historical inventory of
that pinned source. The table from that stabilization records reviewed
owners, resources, cancellation limits, release evidence, safe responses and
named tests. It does not claim that every reachable filesystem/native call has
a finite bound or that a hosted fixture proves behavior on every real provider.

## Ownership and lock graph

```text
DesktopCapture / Tk Watcher UI
  -> continuation and session admission
  -> UploadPipelineLease (profile compatibility fence)
  -> GuiModeOwner (in-process operation admission)
  -> linked target lease (linked capture)
  -> WatcherThread producer -> strict initial discover / partial periodic discover
       -> queue.reconcile / _publish
  -> WatcherThread consumer -> _recovery_gate
       -> source stat/hash -> remote inventory -> upload transport
       -> WatchQueueStore.lock -> accepted-work owner
       -> durable publication
  -> transport physical completion (may outlive caller deadline)

Recovery coordinator -> _recovery_gate -> WatchQueueStore.lock (exact head capture)
  -> slow local receipt/source verification outside journal lock
  -> journal revalidation -> durable intent and decision publication

Flight workflow -> GUI admission -> finalization worker
  -> capture drain (photo worker + recorder) -> analysis/PDF
  -> optional report delivery or legacy revoke -> local cleanup acknowledgement

Optional screenshot location -> process-wide SimConnect read owner
  -> isolated simulator probe + DLL/native read + diagnostics copy
  -> bounded caller result; the physical slot remains held until real completion
```

The order above describes the observed paths, not a blanket order all code may
acquire. The consumer holds `_recovery_gate` across its head pipeline, including
source checks, inventory and physical upload. A recovery decision acquires the
same gate fail-fast, captures its exact head under the journal lock, performs
slow source/receipt checks after releasing the journal lock, and revalidates the
exact head, target and snapshot before durable intent and publication. This
keeps producers able to use the journal during a slow local review read. Worker
retirement closes admission to new decisions and waits for an already admitted
decision before releasing its leases. Queue publication
uses the journal lock and accepted-work ownership and performs durability work.
Any further narrowing must preserve the exact source, target, generation,
transport and receipt witness at the mutation point. Startup has a separate ordering detail:
`configure_drain()` acquires the linked target lease before `WatcherThread.run()`
acquires the profile pipeline and GUI-mode token. Import and preflight acquire
the profile pipeline before mode and linked target. Native lease acquisition
is fail-fast, so the evidence is cross-scope contention/order rather than a
blocking lock-acquire deadlock; preserve that property while narrowing actual
resource conflicts.

## Wait and nonterminal-state inventory

| Owner/path | Wait or blocking predicate | Scope and release condition | Deadline and current recovery consequence |
| --- | --- | --- | --- |
| `WatcherThread.run` retained-stop publication | `_retained_stop_publication_done.wait(0.25)` polling slices | Consumer waits for the admitted publisher's durable terminal result | No overall deadline; each slice refreshes the lock-free lifecycle projection, while worker leases remain held. |
| `WatcherThread.run` force-finish publication | `_force_finish_publication_done.wait(0.25)` polling slices | Consumer waits for force-finish publication result | No overall deadline; each slice refreshes lifecycle state, while queue progress and leases remain held. |
| Continuation admission | `_continuation_gate` loop and event wait | One resumed worker waits for durable nonce consumption or stop/pause | 15 seconds; records retained-work error and exits. |
| Producer | directory change signal and strict initial / partial periodic discovery calls | Producer-owned scan and durable queue reconciliation | Timed polling, but a filesystem call itself can remain blocked. Initial uncertainty stays fail-closed. After a proven baseline, safe observed candidates may be admitted; incomplete scans do not advance completeness/generation or permit absence judgments/Finish. Failure is categorized and retried. |
| Consumer head and recovery decision | Consumer holds `_recovery_gate` for source checks, inventory and upload. Recovery decisions acquire it fail-fast, capture the head under the journal lock, then perform slow local receipt/source checks without the journal lock and revalidate before intent. | One exact head, its captured target/mode and the physical request owner | Recovery cannot mutate while consumer owns the gate. A slow decision read can delay lease retirement, but producers remain able to acquire the queue journal lock. |
| Watcher shutdown | producer `join()` | Producer thread must return from filesystem work | No timeout; worker retains leases while waiting. |
| Watcher shutdown | `_pending_transport.wait()` | Real admitted request must physically finish | No timeout; leases remain held after a caller deadline. This protects against a competing writer but can make shutdown unbounded. |
| Watcher producer shutdown | `producer.join(timeout=0.25)` in a repeated liveness loop | Producer must return from `scandir`, identity/stat checks and durable reconciliation | No overall deadline or filesystem cancellation; `producer_exit` is projected while leases remain held. |
| Watcher lease retirement | `_recovery_gate.acquire(timeout=0.25)` in repeated slices after retirement admission | Any already-admitted consumer/recovery decision must leave the shared gate before native leases release | No overall deadline; new recovery mutations refuse after retirement begins, and `recovery_decision_exit` is projected during an existing owner. |
| Watch queue publication | Journal `RLock`, accepted-work owner, atomic temporary write, required fsync, replace and exact readback | One complete queue transition or admission batch | No operation deadline; failures fail closed and retain sources. A syscall/provider stall can hold the journal lock. |
| Consumer error recovery | `finished.wait()` after upload exception | Wait for actual transport termination before classifying outcome | No timeout; FIFO head and consumer remain held. |
| Manual Import | shared pending transport `wait()` | Accepted FIFO transport completion | No timeout; Import can remain blocked behind a live or stuck request. |
| Linked transport | One FIFO ticket per wait, short worker-entry fence and caller deadline | Physical transport slot belongs to the admitted worker through actual completion | Cancellation polling preserves the waiting ticket. Timeout or cancellation withdraws it. An admitted worker keeps the slot and its actual result through physical completion, including when its start wrapper raises. |
| Flight finalizer | worker drain to `FINALIZATION_DRAIN_SECONDS` | Accepted photo queue and recorder quiesce before report work | 300 seconds; timeout must preserve sources and report state. UTC is stopped separately and has no photo/report write authority. |
| Flight recorder | `join(FLIGHT_FINALIZE_WAIT_SECONDS)` | Native SimConnect recorder stops and checkpoints | 15 seconds; a live recorder may outlast finalization observation. |
| Desktop capture drain | waits for worker/recorder and cancellation polling | One exact flight finalization/drain operation | Shared 300-second deadline; cleanup/retry remains separate. A retired UTC reader does not block photo/report drain. |
| UTC manager / SimConnect | native call, stop/join behavior | Optional time correction owner | Native calls may not be interruptible; UTC remains part of lifecycle exit/update safety but is not a photo/report writer. |
| Optional screenshot SimConnect | process-wide slot; finite caller wait | Isolated simulator probe, DLL resolution/loading, native read and diagnostics copy; slot releases only after real completion | 1.5-second caller bound; timeout/busy returns no coordinates or diagnostics, while later reads cannot overlap the stuck owner. |
| Saved session and continuation | journal validation, target binding, nonce, backend/update handoff | Exact session, folder boundary, queue, target and cutoff | Invalid evidence refuses admission and retains work; recovery must not broaden scope. |
| Tk Watcher UI admission | linked Start rejects while manual/preflight worker references are alive | UI command gate spans Watcher and Import | Admission check itself is short; stale worker references can reject safe capture commands without indicating a live writer. |
| Qt shell command guards | `other_writer_busy()` combines Import, Settings storage/connection tests, Flight reports, Photos mutations and updater | App-level capture and shell commands | Predicate is not a lock wait, but unrelated active work can make safe commands unavailable until every listed owner is idle. |
| Qt capture mode display | `DesktopCapture.snapshot()` reads the immutable cached `GuiModeOwner.presentation_view()` | Repaint-only legacy/linked labels; cache may be one Settings generation old | Lock-free display read; all commands still require the exact verified `view()` and admission checks. |
| Qt read lane | `_active` is set before `Thread` construction; a short entry fence arbitrates failed start versus task admission; results use the lane's event delivery | One Qt read and its completion projection | Refused construction/start clears admission and fences late entry. An admitted task retains ordered completion even if the start wrapper raises after entry or exit. Held I/O and missing delivery remain separate lifecycle concerns. `test_qt_backend.py` covers the start boundaries. |
| Qt Settings and Photos | storage/connection reads and Photos query/maintenance use `QtReadLane`; mutations have separate busy checks | Per-view worker plus profile/network resources | A view switch does not establish worker termination; only actual owner completion should release its resource. |
| AI and updater | AI worker and update gate have independent busy/checkpoint owners | AI processing and restart/update handoff | Update asks Watcher for a durable checkpoint; failures must retain queue state and leave a retry/cancel route. No lock cycle is established by this inventory. |
| Qt capture event delivery | `DesktopCapture.events` is bounded; `DesktopCapture.emit()` calls blocking `put()` | Capture worker-to-GUI status and lifecycle events | If GUI consumption stalls and the queue fills, worker status emission can itself block. Event overflow/backpressure needs a safe bounded policy and must not drop terminal/receipt evidence. |
| Tk event delivery | command scheduling and generation fences route worker results to the UI thread | One view generation and its queued callback | Shutdown/update joins use remaining-deadline joins; stale generation results are ignored. Callback backlog must not release writer authority before actual worker completion. |
| AI heartbeat | `ai/worker.py` polls heartbeat teardown in one-second joins and reports a retained request | The exact AI worker keeps its mode lease until the heartbeat physically returns | The poll is observation only; HTTP/socket deadlines do not prove DNS/native transport completion or cancel the request. A stuck request can still retain the worker indefinitely. |
| Settings credential save | explicit connection/mode changes use accepted-work and mode-owner fences | Profile credential, binding and active writer state | Preserve exact admitted target and refuse ambiguous/malformed ownership; this is a real configuration mutation dependency. |
| Photos preload | speculative media preloading is deferred while an active consumer owns the Photos view | Optional cache/read optimization | Not a writer dependency; its failure or cancellation should not block Watcher upload or Finish. |

The worker's normal queue retry is FIFO-preserving. An active in-process recovery
intent defers periodic reconciliation rather than reporting a successful fresh
scan; the next producer pass retries after the intent owner exits. A deferred
scan does not change the journal's complete-scan timestamp/generation or
authorize Finish. A blocked, uncertain,
auth-required, retry-wait or stabilizing head remains the head; retry or review
must not authorize replay of an ambiguous write. Accepted work is independent
of new discovery only where queue persistence and captured authority remain
trustworthy. Partial periodic discovery admits only safe observations in
durable order. It neither changes initial exclusions nor treats an unobserved
path as missing. An inaccessible source receives its own later admission
sequence when a later complete scan can safely observe it. Finish requires a
complete covered reconciliation.

## Queue transition and recovery-action summary

This table maps persisted item states and owner phases to their normal next
step and safe operator action. It summarizes current source behavior; it does
not assert that every transition has a separate fixture or that later feature
source is hosted-qualified.

| State or phase | Normal transition and evidence required | Safe operator action and refusal boundary |
| --- | --- | --- |
| `observed` → `stabilizing` → `preparing` → `inventory` | These are the four pre-dispatch `WATCH_QUEUE_STATES` stages after producer admission. Stability verifies the current source generation; preparation can fail locally before any request; inventory obtains target-bound duplicate evidence. A transient pre-dispatch error becomes `retry_wait`; incomplete discovery is a separate producer barrier, not a head success. | Keep FIFO order. Refresh/retry the same retained generation and verified target. Explicit skip is available only for eligible source, stability or preparation failure and still requires current-head/source checks. `test_uploader_fifo.UploaderFifoTests.test_thumbnail_failure_is_retryable_without_any_upload`, `.test_safe_retry_trace_is_a_a_b_c`, `.test_unstable_head_prevents_every_later_request`. |
| `dispatching` and transport phases | Linked transport publishes slot/setup, DNS, connect, TLS, request, headers and body observations; `slot` alone is not physical entry. Legacy HTTP retains the same queue head/physical owner and durable result classes, but does not publish every linked subphase. | A known pre-dispatch failure retries only after physical owner exit. Positive rejection uses its exact rejection policy; 429 persists Retry-After. A post-dispatch lost/opaque response remains `uncertain`; timeout never authorizes replay. `test_app_linking.LinkingTransportTests.test_transport_observer_reports_live_phase_and_completion_event`, `.test_json_header_timeout_keeps_its_observed_transport_step`, `test_uploader_fifo.UploaderFifoTests.test_lost_upload_reply_blocks_resend_and_b_even_after_force`. |
| `retry_wait` | Durable `next_retry_at` gates the ordinary head. Backoff is 5, 10, 20, 40, 80, 160, then 300 seconds; a valid positive `Retry-After` can extend it and survives restart. Invalid or absent server timing does not erase the local retry schedule. | Review exposes retained Skip only for local pre-dispatch source, stability, or preparation retry (including a stabilizing head), after rechecking exact session/head/source generation/target and confirming no physical request, saved intent, or earlier unresolved marker. A rate-limited head keeps its durable deadline and same-head retry; Skip cannot bypass the wait. `test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_retry_after_validation_survives_queue_restart`, `test_watch_recovery.WatchRecoveryTests.test_rate_limited_upload_cannot_be_skipped`. |
| `auth_required` | A positively rejected linked bearer is expired without replaying the rejected request; only an exact no-store invalid-token response proves that rejection. Opaque/post-dispatch outcomes remain unknown. Legacy API-key work stays under its profile fence and cannot be refreshed by linked authorization. | Reconnect explicitly to the saved linked identity/target, or restore the same legacy credential through its own authorization path. If authorization is unavailable, retain/review; never switch gallery or mode silently. `test_app_linking.LinkingTransportTests.test_only_exact_refresh_error_is_a_definite_rejection`, `test_watcher_continuation.WatcherContinuationTests.test_linked_resume_does_not_retry_revoked_gallery_authority`, `test_mode_windows_native.GuiModeOwnerTests.test_gui_mode_owner_restart_needs_explicit_same_gallery_reconnect`. |
| `uncertain` | A post-dispatch result without exact receipt stays unresolved. Confirmation requires exact remote evidence; one-photo approval rechecks source generation and binding and is consumed at dispatch. | Review the exact receipt or make the explicit one-photo approval. Never retry automatically, delete the original, or waive a prior unresolved marker. `test_watch_recovery.WatchRecoveryTests.test_missing_receipt_live_transport_and_target_mismatch_block`, `test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_exact_receipt_mismatch_and_live_transport_refuse_confirmation`, `test_uploader_fifo.UploaderFifoTests.test_lost_upload_reply_blocks_resend_and_b_even_after_force`. |
| `blocked` | A definitive source/identity/permission or policy failure remains on the FIFO head. A pre-dispatch thumbnail/local error can retry; a missing-source retry can be explicitly skipped; a rate limit and live/ambiguous request cannot. | Inspect the fixed reason and available actions. Retained Skip revalidates exact session/head/source generation/target and is unavailable while a physical request, saved recovery intent, or earlier unresolved marker remains. Otherwise retain and resolve. `test_watch_recovery.WatchRecoveryTests.test_missing_source_retry_can_be_explicitly_skipped`, `.test_stabilizing_source_can_be_skipped_only_without_live_transport`, `.test_rate_limited_upload_cannot_be_skipped`. |
| `acknowledged` / `skipped` | Acknowledgement follows exact confirmed receipt and durable publication; skip is a durable disposition, not an upload receipt. | Source deletion follows only confirmed acknowledgement and configured deletion policy. Skipped source remains retained; a later generation at the same path is a new item. `test_watch_recovery.WatchRecoveryTests.test_81_items_skip_retains_source_and_advances_only_head`, `.test_new_generation_at_skipped_path_is_admitted_after_old_skip`, `test_watch_queue.WatchQueueTests.test_order_survives_rescan_metadata_change_and_restart`. |
| `retained_stop`, `finish`, `force_finished`, update pause, recovery intent | Session intent is separate from the eleven item states. Retained Stop resumes only by explicit action; Finish requires complete cutoff scan; Force Finish is terminal; update continuation uses exact nonce and readback. Multi-document recovery intent is repaired idempotently before producer admission. | Do not infer completion from caller timeout or UI disappearance. Retain sources/leases until exact durable readback and physical exit. Malformed/unreconstructable intent stays review-only. `test_watch_queue.WatchQueueTests.test_finish_waits_for_last_writer_and_fresh_reconciliation`, `.test_stop_and_retain_survives_restore_until_explicit_resume`, `.test_force_finish_is_durable_idempotent_and_retains_pending_evidence`, `test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_unresolved_intent_shows_retained_status_without_impossible_actions`. |
| Prior linked unknown marker | `prior_upload_review` blocks cross-item progression without reordering. Durable dispatch evidence, not attempt count alone, distinguishes possibly sent work from safe local retries. | Review that exact prior marker. A never-dispatched later head resumes in original sequence only after safe review; a possibly committed write is never automatically waived. `test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_earlier_unknown_blocks_then_reviews_and_sends_same_head_once`, `.test_multiple_unknown_markers_review_distinctly_and_keep_source_blocked`, `test_uploader_fifo.UploaderFifoTests.test_prior_linked_uncertainty_review_resumes_same_never_sent_head`. |

Named behavior owners include `test_watch_recovery.WatchRecoveryTests` for
receipt confirmation, interrupted publication, prior uncertainty, stale
snapshots, local-source skip and retained resume; `test_uploader_fifo` for
never-sent later-head recovery; and `test_watch_recovery_ui` for actionable
state projection. Legacy/linked server identity remains asymmetric: linked
receipts are bound to issuer/account/gallery and live scope, while legacy
destination identity is conservatively protected by profile-wide ownership.

## Integrated A0 wait inventory

The first wait table above is a historical `160c18c4` snapshot. The table below
is the consolidated current-source inventory for reviewed Watcher, Import,
transport, desktop, Flight, AI and supporting owner paths. It separates
admission predicates from waits, identifies the protected resource and affected
operations, and records cancellation, deadline, release evidence, safe action
and named fixtures. A poll slice bounds observation only. A caller deadline
does not cancel an OS/provider/native operation or prove that its writer ended.
The table enumerates the reviewed reachable wait and admission owner families
for this workstream, including the shared queue, transport, UI, Flight, AI,
leases, continuation and updater paths. The owner/site and safe-response audit
is complete for the identified paths; host-specific outcomes remain acceptance
limits rather than missing audit rows. A named test records deterministic
coverage, not a pass on a later unqualified feature SHA. Physical filesystem,
native-call and live-server results remain explicitly unproven below.

## Wait-owner checkpoints at the historical review

| Surface / owner | Wait or admission predicate | Resource and affected operations | Cancellation and deadline | Release or readback proof | Safe response and named evidence |
| --- | --- | --- | --- | --- | --- |
| Tk Watcher and Import commands | Start checks live worker/preflight references; Import Start and profile actions use owner-scoped guards. These checks are predicates, not waits. The compact **Review pending uploads…** action is projected from the exact current worker's cached `queued_count`; it does not inspect the journal or wait for transport. | Profile pipeline, GUI mode and exact linked target; Watcher Start/Stop/Review, Import dispatch, credential/mode changes. | Rejection itself has no wait deadline. Startup preparation cancellation sets an Event and fences its generation; it does not terminate an in-flight filesystem call. | A new Watcher generation is admitted only after the prior live owner/preparation exits and its current-generation result is consumed. Review enters the existing exact-head owner and keeps that head retained while the physical request is active. | Show the exact blocker and scoped safe action; do not treat a stale reference as a live writer. `test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_startup_filesystem_wait_is_event_held_and_cancellable`, `.test_cancel_after_durable_startup_receipt_never_starts_watcher`, `.test_primary_start_allows_cold_binding_to_reach_async_preflight`, and `test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_real_transport_keeps_tk_activity_review_and_retained_source`. |
| Tk linked Watcher startup validation | `_start_watcher()` reads Tk form values on Tk, captures expected mode/target and language, then calls `capture_linked_target_for_watcher_start()` in the generation-bound preparation worker for local profile/workspace identity checks. | Exact linked target, workspace/profile, mode snapshot and new Watcher generation; affects Start responsiveness and the authority bound to the prepared session. | The UI remains responsive and cancellation fences publication, but cannot terminate an in-flight provider/filesystem call; no total provider deadline. | The worker returns its result, and Tk applies it only for the current generation after exact target/mode revalidation. A first-setup refusal returns to explicit Connect; no draft config or fallback target is published. | `test_watcher_inspection_integration.WatcherInspectionIntegrationTests.test_startup_filesystem_wait_is_event_held_and_cancellable` holds the linked workspace check, cancels before publication, and verifies the owner/config remain intact. This source change still needs exact hosted qualification; real provider stalls remain external. |
| Qt capture and shell admission | `capture_command_busy()`, `capture_command_block_reason()`, `other_writer_busy()` and related guards combine active Import, Settings mutation/storage, Flight reports, Photos mutations, updater and capture state; they are predicates, not OS lock waits. | Operation-specific profile/target/mode authority; affects Start, Finish, recovery decisions, Photos/Settings writes, report delivery and restart/update. Read-only lane activity is not itself a writer. | No general deadline; refusal remains until the actual owner changes. A view switch does not cancel its worker. | Each owner must publish its own completion; presentation state alone cannot clear the writer fence. | Show the exact owner/reason and scoped next action while preserving real conflicts. `qt_application.py::capture_command_block_reason()` supplies localized reasons; selected Qt backend tests exercise resource-specific guards. |
| Qt/Tk folder inspection | Tk startup preparation and Qt `_folder_inspection_lane` run source enumeration and pending-work inspection away from the GUI thread. | Read-only folder/provider operation; affects the current Start generation only, not queue mutation or accepted FIFO work. | Tk cancellation and Qt lane close fence results; neither cancels a provider call. No total provider deadline. | The worker returns and its ordered/current-generation terminal result is consumed. | Keep the GUI responsive, ignore stale results and do not start from a cancelled result. Named Tk cases are above; Qt inspection wait has no real-provider-return proof. |
| Watcher initial/periodic discovery | Strict initial discovery and partial periodic scans may block in enumeration, stat/identity or provider access; completeness is a predicate tied to covered scan evidence. | Producer scan, durable source admission, absence judgments and Finish/final scan. | No filesystem-call deadline or safe thread cancellation. Incomplete scans preserve a checkpoint and reason; polling is observation only. | Producer returns; completeness advances only after the full covered pass and queue reconciliation; Finish rechecks under scan/journal order. | Initial boundary fails closed; after a trusted baseline, admit only safe observed subtrees and retain the incomplete barrier. `test_watch_queue.WatchQueueTests.test_strict_discovery_refuses_an_incomplete_initial_boundary`, `.test_partial_discovery_reports_unavailable_root_as_incomplete`, `.test_partial_queue_admission_withholds_final_scan_barrier`, plus redirect/ancestor-identity cases. Real provider stalls remain external. |
| Active capture scope and capacity handoff | Pre-arm the exact-root witness before the initial baseline. On capacity refusal, publish the profile registry or the exact-session fallback. Legacy Tk uses retained witnesses in its overlap check. | Physical source identity, path, recursion, destination, scope and exact session. The original FIFO keeps its owner. | The new scope requires verified publication and readback. | Normal closure requires verified completion or exact pristine evidence. Qt factory reset retires the Watcher registries after its writers settle. | Existing `test_watch_queue.WatchQueueTests` overlap, force-finish and fallback cases preserve their strict checks. `test_flight_watch_drain.WatchDrainTests.test_qt_start_rebinds_retained_capture_and_excludes_initial_files` verifies the separate Qt Start boundary. |
| Watcher producer retirement | `producer.join(WATCHER_OWNER_WAIT_POLL_SECONDS)` repeats in 0.25 s slices without a total deadline. | Producer thread owns scan and reconciliation; affects Finish, close, lease retirement and next Start. | Join timeout only repeats observation; it does not cancel `scandir`, stat or journal I/O. | Actual producer return, followed by observed `producer_exit`; profile/target/mode leases remain held until then. | Keep source and queue intact and show the producer phase. `test_flight_watch_drain.WatchDrainTests.test_partial_scan_in_progress_cannot_complete_finished_queue` covers the completion barrier; no never-returning provider fixture. |
| Consumer head and recovery decision | Consumer holds `_recovery_gate` over the current head; recovery mutation admission is fail-fast, then slow source/receipt checks occur outside the journal lock and exact state is revalidated. | One FIFO head, captured target/mode, queue mutation and physical request; can affect Review mutation and retirement but not passive snapshot. | No total consumer/read deadline. A caller decision cannot cancel an already-held read; retirement waits for admitted decisions. | The gate owner exits, then intent/decision publication receives exact head, source, target, transport and journal readback. | Passive Review stays available; unsafe mutation refuses during a live/unknown request. `test_watch_recovery_integration.WatchRecoveryIntegrationTests.test_held_source_read_keeps_journal_available_and_rejects_stale_head`, `.test_lifecycle_wait_projection_does_not_take_journal_lock`, `test_watch_recovery.WatchRecoveryTests.test_passive_snapshot_ignores_gate_and_mutation_fails_fast`. |
| Watch queue durability | Journal lock, serialize, temp write, fsync, replace and exact readback can block in filesystem/provider I/O; this is an actual wait, not an admission predicate. | Accepted FIFO, receipt/decision/cutoff publication and producer reconciliation; callers may wait while holding shared queue authority. | No operation deadline. Cancellation cannot safely interrupt a syscall or undo a replace whose reply/readback was lost. | The persistence operation returns; exact readback distinguishes confirmed publication from unknown/failed write. | Fail closed, retain originals and mark publication unknown; never infer rollback. `test_watch_queue.WatchQueueTests.test_lost_readback_after_replace_keeps_call_unconfirmed`, `.test_hard_limit_uses_exact_pretty_utf8_journal_bytes`; provider stalls and all syscall phases remain untested. |
| Retained Stop / Force Finish publication | Worker polls admitted publication completion in `WATCHER_OWNER_WAIT_POLL_SECONDS` slices; publisher performs durable journal work. | Exact session cutoff, retained source/head and worker/transport leases; affects Stop, Force Finish, Finish and restart. | No overall publication deadline; cancellation of a caller does not cancel the publisher. | Publisher returns success/failure after exact durable readback; both outcomes reach lifecycle projection. | Keep original session open on failure; no false completed state. `test_watch_health.WatchHealthTests.test_publication_wait_exposes_phase_age_and_failed_outcome`, `test_watcher_continuation` publication callback/lost-wake cases, and `test_watch_force_finish.WatchForceFinishTests.test_late_ack_retains_source_and_real_leases_until_transport_returns`. |
| Linked and legacy physical transport | Linked transport has slot/setup/DNS/connect/TLS/request/headers/body and completion; Watcher/Import wait on the real completion event after caller return. Legacy transport retains a physical owner but does not expose the same detailed phase telemetry. | One request/source/head, profile `UploadPipelineLease`, linked target lease, accepted FIFO and possible server mutation. | Caller has socket/setup/inactivity and operation deadlines, but the physical owner can outlive them. Stop/cancel requests cannot kill an active Python/network owner. | Only the request's physical completion event retires transport ownership; dispatch-start and receipt remain independent facts. A worker-entry witness separates caller-side slot admission from actual transport activity; phase age remains visible while waiting for the slot. | Known pre-dispatch failure may retry after physical exit; post-dispatch ambiguity remains unknown and never replays automatically. `test_upload_transport_recovery.UploadTransportRecoveryTests.test_subprocess_owns_profile_and_target_until_release`, `test_watch_health.WatchHealthTests.test_linked_transport_phase_age_and_dispatch_certainty_are_independent`, `test_watch_health.WatchHealthTests.test_pre_dispatch_attempt_has_no_receipt_beside_prior_success`, `test_app_linking.LinkingTransportTests.test_transport_observer_reports_live_phase_and_completion_event`, `test_watch_recovery_ui.WatchRecoveryNativeUiTests.test_transport_active_keeps_local_review_and_disables_mutations`. Live server/proxy commit-then-error and stuck host DNS/TLS remain external. |
| Manual Import transport | Import observes the shared pending request in 0.25 s slices; a live/cancelled/stale view is not proof of request completion. | Shared accepted FIFO, profile pipeline, mode and target authority; affects Import completion and any competing Watcher writer. | No total wait deadline; a caller wait does not cancel physical transport. | Same transport completion event signals actual exit before its leases can release. | Preserve FIFO and source; no competing writer. Covered by the held-owner/import transport and process-ownership cases above; a permanently stuck server remains external. |
| Capacity handoff and pre-baseline guard | An explicit Qt Start stops the previous writer, retires old continuations and establishes a new initial baseline. The original journals and protection evidence remain available for recovery. | New source observations use the exact newly selected destination. The initial scan excludes pre-existing files. | The prior writer retains its physical ownership until it exits. The new source and registry must pass their own storage checks. | Profile-registry readback clears the matching fallback. A failed overflow publication retains the old scope and original files. | `test_watch_queue.WatchQueueTests.test_unreadable_capacity_handoff_fails_closed` preserves strict inspection behavior. The fresh Qt regression verifies that a historical overlap and saved pending work leave the new capture available. |
| Qt Settings, Photos and Flight reports | Storage/connection/profile reads run in view-owned `QtReadLane`s; Photos/Flight mutations and uploads use explicit busy predicates. | Local cache/config reads, thumbnail/profile state, report workspace, or an exact target mutation; only corresponding owner should block its conflicting operation. | Lane close cancels delivery/fences stale generations, not running I/O; no universal I/O deadline. Mutation gates remain until terminal owner completion. | Read lane returns and consumes its ordered terminal; mutating owner verifies its own final result. | Keep unrelated read-only Review and other safe operations open. Named coverage includes `test_qt_backend.QtBackendTests.test_capture_admission_ignores_independent_preparation_and_read_owners`, `.test_profile_settings_save_only_changes_to_the_existing_owner`, `.test_storage_settings_measure_shared_pools_and_preserve_a_failed_quota`, `.test_local_flight_report_holds_workspace_and_preserves_previous_editions`, and `.test_photos_watcher_transfers_only_its_confirmed_temporary_authority`; no claim is made for unrelated OS/provider calls. |
| Cached Watcher health | `health_snapshot()` reads worker-owned cached facts; projection is pure and does not take journal/network locks. | No writer resource; reports Watcher, discovery, transport, receipt, retry, lifecycle and simultaneous condition status. | No wait deadline; uses monotonic elapsed values and owner-supplied wall deadlines. | Worker updates fact/onset/phase; projection never releases ownership. | Distinguish blocker age from no-progress, active/verified-idle/unknown/not-applicable transport, receipt state and safe scoped actions. `test_watch_health.WatchHealthTests.test_owner_ages_and_simultaneous_conditions_remain_distinct`, `.test_transport_idle_and_unknown_are_explicit_states`, `.test_caption_and_tooltip_localize_all_owner_details`. Slot-wait age is reported separately from physical activity; caller-side slot admission is not evidence that a transport worker started. |
| AI heartbeat and mode lease | On shutdown, worker observes heartbeat teardown in one-second joins and repeats without a total deadline while HTTP may remain live. | AI request and its profile/mode work lease; affects mode changes and shutdown/update admission, not Watcher FIFO. | Join timeout is observation only; no safe cancellation of a blocked HTTP/native call. | Heartbeat and request actually exit; then AI worker releases its mode lease. | Keep owner/action visible and do not release mode lease on failed UI notification. `winapp/tests/test_redesign.py` has the failed-notification/retained-owner regression; real stuck server behavior remains external. |
| Flight drain, recorder and UTC | Photo/report finalization observes a 300 s drain deadline; recorder join is 15 s; native UTC/SimConnect calls may not return. | Accepted photo queue, report plan, recorder checkpoint and separate UTC owner; report-enabled finish requires live recorder terminal readback, photos-only bypasses report checkpoint gate. | Drain/recorder deadlines bound callers, not the physical native owner. UTC is stopped separately and is not a photo/report writer. | Exact queue drain and report checkpoint readback; recorder must physically exit; UTC owner releases its own slot. | On timeout retain session/sources and allow safe retry; do not let retired UTC block photo-only report drain. `test_flight_watch_drain.WatchDrainTests.test_report_drain_requires_live_recorder_terminal_checkpoint`, `.test_retired_utc_reader_does_not_hold_photo_report_drain`, `.test_slow_optional_simconnect_read_does_not_hold_screenshot_upload`. Live MSFS remains unverified. |
| Optional screenshot location | Process-wide SimConnect owner has a 1.5 s caller wait; native probe/DLL call has no safe cancellation proof. | Optional GPS/location/diagnostics only; must not own or block screenshot photo upload. | Caller timeout returns without coordinates; stuck native owner keeps its slot until actual return. | Slot releases only when native owner returns; late results are discarded. | Proceed without stale coordinates and prevent overlapping native probe. Named synthetic case above; MSFS 2020/2024 acceptance remains external. |
| Tk callbacks and Qt mailbox | Tk schedules generation-fenced events; Qt capture uses bounded lossless control events and replaceable observations. Queue backpressure or callbacks can delay presentation. | GUI event/result delivery; terminal receipt/lifecycle correctness depends on current owner, not visual callback alone. | Event waits/callback delivery do not terminate owner; Qt mailbox is bounded and may block producers for control events. | Current generation consumes owner-scoped terminal event; stale payload cannot clear a newer worker. | Preserve terminal control events, fence stale generations and keep worker authority until physical exit. Named tests cover start failure, stale-generation release, cancellation, full-mailbox receipt progress and held-owner tray hide/restore. Native tray service behavior remains a separate OS acceptance boundary. |
| Activity writer, Import history reader and Lightbox raster worker | Activity writer waits indefinitely while queue is idle; Import reader and raster worker wait on Conditions while idle; active local reads/raster work can outlive close request. | Local activity history, Import history projection and optional raster cache; none owns Watcher photo upload authority. | Close signals/notifies; caller join is bounded where provided but running filesystem/decode work may return later. | Activity flush or failure; reader/raster thread actual exit; stale results disposed. | Keep these local owners from blocking Watcher mutations after quiescence; do not infer active read termination from closed view. Their owner-local tests cover their wait/release contracts; a filesystem/decode operation that never returns remains external. |
| Profile/mode/target leases and credentials | Native workspace/target lease acquisition and mode-owner admission are fail-fast checks; release waits only through actual admitted owner teardown. | Profile-wide legacy compatibility fence; exact linked target fence; mode/credential snapshot and mutations. | Acquisition itself has no wait deadline; teardown joins may have caller deadlines while a live physical owner persists. | The owner releases only its own verified marker after admitted work ends; credential/mode write requires the current exact binding and readback. The health projection reads immutable lease diagnostics already cached by the live owner; it performs no marker, configuration or native-lock probe. | Show role, fixed stage/reason and held age only after successful native acquisition and verification. Unknown, changed, inaccessible and unverified evidence is not reported as idle or as proven contention; never remove arbitrary markers or switch targets to escape. `test_flight_jobs.FlightJobsTests.test_workspace_lease_excludes_an_independent_python_process`, `test_linked_upload.LinkedUploadTests.test_target_lease_refuses_competing_owner_and_preserves_replacement`, `.test_older_lease_is_never_stolen`, `test_watch_health.WatchHealthTests.test_cached_lease_owner_stage_reason_and_held_age_are_projected`. The lease projection test passed on e791, but that overall native run was red; the current combined candidate still needs exact qualification. |
| Immediate support snapshot and optional report | Qt current-owner summary and copy use cached scalar state; optional settings/config/log sections are collected separately on the existing read lane. Tk's Watcher snapshot reads cached health with a fail-fast journal check. | Diagnostic text only; no queue, credential, mode or target mutation authority. | Immediate projection has no filesystem/network/journal wait. Optional full report remains lane-owned and may finish later. | Snapshot is copied once on explicit action; optional report becomes visible only after its own result returns. | Keep paths, account identifiers and secrets out of the fixed live summary; distinguish last scan from last confirmed upload and render cached lease owner/stage/reason/age without probing the lease. `test_support_report.SupportReportTests.test_live_snapshot_uses_only_fixed_cached_owner_fields`, `test_watcher_continuation.WatcherContinuationTests.test_watch_diagnostic_uses_cached_health_while_journal_lock_is_held`, `test_watch_health.WatchHealthTests.test_cached_lease_owner_stage_reason_and_held_age_are_projected`. Current additions await exact hosted qualification. |
| Updater checkpoint and Tk/Qt restart/close | Update waits up to `UPDATE_CHECKPOINT_TIMEOUT_SECONDS` (120 s) for captured workers and saved-session proof; ordinary shutdown uses a shared five-second caller deadline. Close/restart are predicates as well as result-delivery waits. | Prior Watcher/Import/AI/Flight/recorder and durable continuation owners; affects install, backend switch, tray exit and relaunch. | Cancellation/timeout does not kill uninterruptible owner; keep-running path may retain app/process state. | Exact checkpoint/continuation nonce plus owner exit/readback; only then install/relaunch and admit next generation. | On timeout/refusal leave old owner/session intact and expose retry/cancel/keep-running. Installed 18/18 checkpoint journeys include Tk↔Qt handoff; selected native tests separately cover restart waiting and shell hide/restore while transport is held. A native OS tray/taskbar outcome is not claimed. |

## Existing regression coverage

- `winapp/tests/test_watch_recovery_integration.py` constructs the real linked
  Watcher, linked state, queue, recovery coordinator and leases with synthetic
  credentials/transport. It covers FIFO preservation, uncertainty, receipts,
  target replacement and decision fences. A new bounded regression holds the
  real consumer recovery gate and observes whether passive `snapshot()` can
  finish.
- `winapp/tests/test_flight_watch_drain.py` loads the `.pyw` owner without
  opening Tk and uses durable per-test queue/session files. It covers accepted
  work, update continuation, cutoff, source retention and restart. A new
  regression injects producer discovery failure after work is accepted and
  requires the real consumer drain to acknowledge that accepted item. A held
  optional SimConnect owner must not block screenshot upload, and a retired UTC
  worker must not block photo/report drain. Report-enabled finalization also
  requires a matching live recorder's terminal checkpoint readback; photos-only
  plans do not wait for report checkpoint proof.
- `winapp/tests/test_flight_ui.py` exercises the Tk finalization callback that
  writes the captured Watcher cutoff off the UI thread. Its held-cutoff fixture
  verifies requested versus durable progress without releasing the finalizer.
- `winapp/tests/test_redesign.py` holds the AI heartbeat after its first bounded
  observation and verifies that failed GUI notification does not release the
  active mode owner before physical request completion.
- `winapp/tests/test_simconnect_flight.py` holds one synthetic native owner past
  the bounded caller wait, then proves a second request cannot take the process
  slot or receive late coordinates.
- `winapp/tests/test_watcher_continuation.py`,
  `test_watch_recovery.py`, and `test_watch_recovery_ui.py` cover continuation,
  recovery policy and UI projections; focused coverage does not by itself prove
  the complete A0 lock/wait inventory or native installed behavior.
- `winapp/tests/test_watch_health.py` covers distinct owner and progress ages,
  simultaneous conditions, transport/receipt state, truthful working-versus-
  stalled classification and the localized Tk/Qt summary/detail formatter.
- `winapp/tests/test_watcher_inspection_integration.py` holds startup filesystem
  inspection with Events and checks cancellation, durable receipt, cold binding
  and that no stale result starts a Watcher.
- `winapp/tests/test_watch_queue.py` checks physical-root capacity markers,
  overlapping scope, unreadable registry refusal and session-fallback closure
  until the matching profile marker reads back.

No local test or desktop execution was performed. Exact hosted pre-fix workflow
runs: A0 baseline fixtures on `709fe2a739e43e49827136831b01c61f038554b6`
[46444765806](https://github.com/klusik/PHP_gallery/actions/runs/46444765806),
and A10 fixture on `72a94e0d769ded0585bbdfe72db3df962a9d31c6`
[46446400382](https://github.com/klusik/PHP_gallery/actions/runs/46446400382).

## Interim hosted evidence

### Latest hosted attempt (not qualified)

Candidate `e791727cf189e56e3a2a2947ef89c8c97b7d005a` passed central BASIC and
source contracts. Its exact focused native report [run 46542546081](https://github.com/klusik/PHP_gallery/actions/runs/46542546081)
ran 144 selected cases and reported 104 passed, 5 failed and 35 errors. It is
not a qualification result. The report includes a support snapshot expectation
that incorrectly inferred a current receipt from a historical success; health
was corrected to keep pending receipt certainty separate. It also exposed a
test harness missing the Watcher diagnostic static helper, several lease
release/flight fixture errors owned outside this health batch, and other
continuation failures. Those exact results remain red; the health correction
and harness repair require a later hosted run. Do not infer qualification from
the earlier `11d66fc7` result.

Earlier candidate `a7ede889` passed BASIC/source contracts but its focused
native report completed only 103 of 138 selected cases. It exposed a
`NameError` in the health projection (`transport_phase_age` was referenced
outside its definition scope), causing errors across Health, support and UI
projection cases. The projection scope was corrected afterward; e791 included
that correction but remains unqualified for the separate failures above.

### Last fully qualified feature checkpoint

Candidate `11d66fc7c8d3a8d800393e281827454ce37254b9` was the last feature
candidate with exact hosted BASIC, source-contract, focused, broad, benchmark
and installed evidence. BASIC passed in [run 46519753876](https://github.com/klusik/PHP_gallery/actions/runs/46519753876);
source contracts and the strict 107/107 Tk/Qt liveness selection passed in
[run 46519753664](https://github.com/klusik/PHP_gallery/actions/runs/46519753664).
The Windows/Linux broad partitions passed in [run 46520201776](https://github.com/klusik/PHP_gallery/actions/runs/46520201776):
Windows 1,791 PASS / 115 SKIP; Linux 1,609 PASS / 297 SKIP; each platform
reported 10 complete partitions and 1,906 distinct names with no failures or
errors. PHP regression passed 414 with 27 skips; import policy found no issues
across 382 files. The exact-base capacity benchmark passed in
[run 46520208359](https://github.com/klusik/PHP_gallery/actions/runs/46520208359),
and the frozen installer plus installed Tk/Qt journeys passed 18/18 in
[run 46520385157](https://github.com/klusik/PHP_gallery/actions/runs/46520385157).

The paired historical synthetic workload preserved and acknowledged all 52
byte-exact originals, recorded 39 receipts and 13 duplicate dispositions, and
dispatched no duplicate. A separate `11d66fc7` fixture run observed outage
detection of 0.379 ms, fixture-controlled recovery of 0.113 s, and passive
callback latency of 0.563 ms during held transport. Its workload file SHA was
`fecd2404d1a5bfd970673c24e56031f81f312ac0b615ddbb2e899f3322ad2f7d`, different
from the historical paired fixture SHA
`27024e97b4cbaf595033f4dd6bb9b39279f42a298bd1b43f31a89772b06ad570`; treat
those metrics as a separate observation, not a paired comparison or live
throughput. The capacity benchmark covered 1,000 / 5,000 / 10,000 /
19,900 generations; at 19,900, verified restore took 9.81 s, durable publish
and readback 4.62 s, reconciliation 6.25 s, idle head selection 2.16 s and
selection while publish was held 4.52 s. The exact checkpoint and artifacts
are also summarized in [Draft PR #456](https://github.com/klusik/PHP_gallery/pull/456).

A follow-up exact-base hosted benchmark at `b6311dc8d04550f97e08dc62d8b7c3e01367f9f3`
([run 46525557298](https://github.com/klusik/PHP_gallery/actions/runs/46525557298),
base `160c18c4f0969ba4d652880a2dfcf39f2c9c8852`) directly timed
`discover_watch_sources_partial` over synthetic PNG metadata files, separately
from journal creation/publication/reconciliation. All requested 1,000 / 5,000 /
10,000 / 19,900 files completed: source scan 0.119 / 0.609 / 1.324 / 2.513 s;
the 19,900-file sample reported complete discovery. It does not measure image
decoding, network work, full Tk rendering, live-gallery throughput or stalls in
real filesystem providers.

Later source changes are separate candidates and do not inherit these results.
The 54d22ba3 hosted BASIC attempt found a single declaration-shape finding in
the loopback test handler; its argument documentation and native type have
since been corrected. The same candidate's selector had a class-name mismatch,
which desktop corrected before the next focused run. Those repairs still need
their own exact hosted evidence. No protected integration, release, or
production acceptance is implied.

The implementation is being carried in the open [Draft PR #456](https://github.com/klusik/PHP_gallery/pull/456), based on immutable comparison base `160c18c4f0969ba4d652880a2dfcf39f2c9c8852`. Historical checkpoint [`a08adfc19380a0daf7721a48e9d3516ab137e21f`](https://github.com/klusik/PHP_gallery/commit/a08adfc19380a0daf7721a48e9d3516ab137e21f) had a focused Windows result of 74 passed, 3 failed and 3 errors out of 80 selected cases in [run 46486916503](https://github.com/klusik/PHP_gallery/actions/runs/46486916503), and the broad Linux WinApp partition recorded 1,582 passed, 4 failed, 5 errors and 296 skips in [run 46486915059](https://github.com/klusik/PHP_gallery/actions/runs/46486915059). Later checkpoint [`39fc960adb9f946a876d3ed6ae4f47d7b05d829a`](https://github.com/klusik/PHP_gallery/commit/39fc960adb9f946a876d3ed6ae4f47d7b05d829a) had a native selection of 93 cases: 85 passed, 4 failed, 4 errors and no skips in [run 46493163685](https://github.com/klusik/PHP_gallery/actions/runs/46493163685). BASIC [run 46493127813](https://github.com/klusik/PHP_gallery/actions/runs/46493127813) reported one `return.type` declaration finding in recovery source, now corrected in the current candidate; the same native batch exposed a missing Qt `QSizePolicy` import and invalid Flight/Tk fixture assumptions, also corrected in the current source. These red checkpoint results do not qualify the current candidate. Exact final evidence remains linked from the [Draft PR](https://github.com/klusik/PHP_gallery/pull/456). Earlier candidate results below are interim and do not qualify subsequent heads. The 77-row [reconciliation register](WATCHER_LIVENESS_RECONCILIATION.md) keeps per-case status tied to named evidence.

At exact feature candidate `5740f35f7ada8a177dbd8676877f54bc6527cb9b`,
central BASIC passed in
[run 46465696381](https://github.com/klusik/PHP_gallery/actions/runs/46465696381).
The native Qt selection passed 42/42 in
[run 46465733176](https://github.com/klusik/PHP_gallery/actions/runs/46465733176),
with screenshot artifact ID `15400312760` attached to that run.
Broad Windows/Linux partitions passed in
[run 46465731078](https://github.com/klusik/PHP_gallery/actions/runs/46465731078).
The exact candidate's synthetic workload replay is
[run 46465735375](https://github.com/klusik/PHP_gallery/actions/runs/46465735375);
it is baseline workload evidence and not a throughput or live-server claim.
The selected native run exercised the focused recovery-marker and capacity
fixtures referenced by reconciliation rows 36 and 39. All these results are
interim at 5740f35f and do not qualify later source changes.

Candidate `434653fa4eac77800ffde6a6cf3d182c2cef7c06` is based on the pinned
source and is interim, not final qualification. Its focused Windows Tk/Qt
liveness selection passed 39/39 in
[run 46459114784](https://github.com/klusik/PHP_gallery/actions/runs/46459114784).
Central BASIC passed at the same candidate in
[run 46459070638](https://github.com/klusik/PHP_gallery/actions/runs/46459070638).
The broader Linux and Windows WinApp regression partitions passed in
[run 46459121250](https://github.com/klusik/PHP_gallery/actions/runs/46459121250);
the Linux report recorded 1,560 passed and 290 skipped. That run did not run the
separate focused liveness selection or complete recovery partitions.

The unchanged-runtime replay used baseline `42f7cf122bfacad3d6bcd94d661db061f8478994`
and the identical candidate workload fixture at
[run 46457482992](https://github.com/klusik/PHP_gallery/actions/runs/46457482992).
Its proof records candidate fixture SHA256
`ba2a0afb15dc5a77aea1dce14d26cb1a68a3e755a268f2a2d19e13ede72c8ff9`, confirms
the uploader runtime and all other tracked bytes matched baseline, and verifies
the fixture hash after the run. The expected baseline workload fault was
`accepted_head_blocked_until_discovery_recovery`: 4 sources were accepted and
acknowledged, 3 confirmed upload receipts were recorded, 0 duplicate
dispatches occurred, and all 4 originals remained. The passive recovery
callback took 3.043 seconds and did not complete during the held transport.

At candidate `434653fa`, the same mixed synthetic workload accepted, journaled
and acknowledged all 4 sources, recorded 3 confirmed receipts, dispatched 3
times with no duplicate dispatch, and retained all 4 originals. Its passive
callback completed during the held transport in 0.338 milliseconds. This is
evidence about the injected local/transport fixture only; the durations are not
a live-server throughput guarantee.

The fixture-only pre-fix checkpoint at
[run 46461562136](https://github.com/klusik/PHP_gallery/actions/runs/46461562136)
confirmed two remaining faults before their runtime changes: the A7 hard
item-cap refusal prevented the accepted head's `scan_once()` upload, and the A8
Qt receipt path blocked in the UI event queue's `put()` after its acknowledgement
was already durable, before the producer wake could be delivered. The test
observed that the wake did not fire until the bounded queue had space. These red
results exercised test-only changes over the unchanged runtime. They do not
qualify the subsequent fixes.

### Paired rolling-workload replays

Two later Windows replays used the same workload fixture SHA-256
`27024e97b4cbaf595033f4dd6bb9b39279f42a298bd1b43f31a89772b06ad570` and
recorded the same totals: 52 admitted, 39 unique confirmed receipts, 13
duplicate-byte dispositions, zero duplicate dispatches, and 52 byte-exact
originals retained. The unchanged-runtime replay used test harness
`42f7cf122bfacad3d6bcd94d661db061f8478994`, whose runtime bytes match pinned
baseline `160c18c4`; run [46481969252](https://github.com/klusik/PHP_gallery/actions/runs/46481969252)
observed the passive callback take 3.066 seconds and complete only after held
transport release. The `5740f35f` candidate replay in
[run 46482926466](https://github.com/klusik/PHP_gallery/actions/runs/46482926466)
passed with its callback completing in 0.486 ms while transport remained held.
These paired synthetic observations demonstrate the fixture's passive callback
behavior; they are not throughput or live-server claims and do not qualify the
current PR head.

The E checkpoint workload artifact from [run 46493163685](https://github.com/klusik/PHP_gallery/actions/runs/46493163685)
separately recorded 52 admitted and acknowledged sources, 39 confirmed
receipts, 13 duplicate dispositions, zero duplicate dispatches, all 52
originals preserved byte-exactly, and a persisted completed queue. Its passive
recovery callback latency was 0.0003749 seconds during held transport; the
discovery outage was detected in 0.0003051 seconds and recovered in 0.0935442
seconds. The last acknowledgement followed transport release by 9.6027371
seconds. This artifact confirms only the synthetic workload observation. The
same run's native 85/4/4/0 aggregate remains red as stated above.

At historical checkpoint `21b17516bd004e1ffa1c4e6dfb3b8b7656a6d5ea`,
BASIC passed in [run 46496353374](https://github.com/klusik/PHP_gallery/actions/runs/46496353374),
the focused native selection passed 93/93 in
[run 46496405547](https://github.com/klusik/PHP_gallery/actions/runs/46496405547),
and the broad Windows/Linux partitions passed in
[run 46496405917](https://github.com/klusik/PHP_gallery/actions/runs/46496405917).
The broad Linux report recorded 1,596 passed and 296 skipped; Windows recorded
1,778 passed and 114 skipped. Linux Python import policy passed with zero
findings across 380 source files, and PHP regression passed 414 with 27 skips.
The hosted installed-update attempt
[46496406831/attempt 1](https://github.com/klusik/PHP_gallery/actions/runs/46496406831/attempts/1)
passed 16 of 18 stages. Authentic upgrades and active Tk/Qt backend switches
preserved the exact queue and source. Two linked journeys failed: the linked
switch fixture began in its default Qt backend while expecting Tk, and a
separate-profile shared-executable orderly-close journey also failed; whether
the second failure cascaded from the fixture mismatch is unproven. Attempt 2
was cancelled early after the deterministic fixture mismatch was identified.
The follow-up fixture now seeds Tk before the linked journey. These results are
historical checkpoint evidence; exact final evidence remains linked from the
Draft PR and no current-head qualification is claimed here.

## Remaining bounded scope

| Area | Verified boundary and remaining gap | Owner and safe handling |
| --- | --- | --- |
| A0 inventory | The consolidated current-source table identifies the reviewed wait/admission owners, resources, cancellation and release evidence, safe response, and named tests. Row 24 records the repaired Tk linked-target/workspace probe and the remaining physical provider/deadline limits. Physical host/provider outcomes remain unproven. | Shared WinApp owners; preserve each current lease and durable record. Tk form values stay on Tk; only immutable captured inputs enter the generation-bound preparation worker. |
| A3 physical operations | Synthetic held transport and heartbeat fixtures prove that caller observation does not release the writer/mode fence. Real stuck DNS/filesystem and uninterruptible native calls were not exercised or made safely cancellable. | Transport, filesystem, simulator and AI owners; keep the exact live owner fenced, expose retained state and do not claim cancellation or terminate threads. The 11d66 checkpoint is qualified; subsequent 54d source/test-selector repairs need fresh hosted qualification. |
| A7 discovery and capacity | The hard count and byte limits stay fail-closed and do not evict history. An item-cap refusal is admission degradation, leaves the scan generation unchanged, retains the unaccepted file and allows already accepted FIFO work to drain. Partial scans may admit safe candidates from proven subtrees in durable order, while completeness, freshness, absence judgments and Finish remain withheld until a full covered scan. Initial capture remains strict and all-or-error. The current source adds a persistent physical-root capacity handoff and a pre-baseline overlap guard; a failed registry publication retains an exact-session fallback and blocks ordinary closure until registry readback. | `uploader/discovery.py`, `watcher/queue.py`, `watcher/workers/watcher.py`; inaccessible source evidence is summarized by fixed category/count, with bounded relative-path details local to the scan result. A later successful full reconciliation is required before Finish can complete. The selected checkpoint evidence and current-candidate qualification boundary are recorded in the reconciliation register. |
| A10 legacy/revoke identity | The current source pairs a strict `ImportBindings` read with a complete `JobStateStore` snapshot under `accepted_work_owner`. Unfinished current-key jobs, differing legacy endpoint fingerprints, unbound dispatch history, orphan bindings and unreadable history block revoke and local key removal. A differing endpoint fingerprint is not proof of a different API key. Strict terminal-success history and unbound preflight-only previews do not block. The profile-wide `UploadPipelineLease` is held through the actual revoke request or local key removal; the accepted-work lock is released before network I/O. These changes are not yet hosted-qualified, and the lease only coordinates cooperating pipelines using the same local profile. | `ImportBindings.legacy_revoke_blockers`, `DesktopCapture`, and Tk `ProgressMixin`; localized blocker reasons direct the operator to Import Activity. The GUI revoke ticket remains process-local, so do not claim cross-process protection from that ticket. |
| Qt Import independent admission | `QtCapture.blocks_import_admission()` uses the exact command lane, live Watcher photo worker, finalizer, and credential cleanup flags. The aggregate `QtCapture.busy()` still protects shutdown and report actions. A recorder or UTC reader alone does not lock Import; lifecycle changes re-evaluate the gate. | Implemented in the follow-up source; exact-head hosted qualification is pending. The shared Import lease and pending-flight checks remain authoritative at dispatch. |

The item-cap behavior and monotonic 429 health projection have follow-up
fixture-first changes after candidate `434653fa`; those later source changes
need their own exact-SHA qualification before these interim results can be
attributed to them.

## A9/A10 investigation notes at the historical review

The continuation owner is `WatcherThread.configure_drain()` plus
`admit_continuation()` and `_run_owned()` in
`winapp/uploader/watcher/workers/watcher.py`; the desktop host owns the
15-second nonce gate and worker-start lifecycle. Existing tests cover exact
folder/cutoff history, gate admission, update pause and source retention. The
remaining A9 review should exercise missing/malformed saved state, worker-start
failure, cancellation during nonce admission, backend/update handoff and the
distinction between a durably consumed nonce and merely displayed readiness.
`winapp/tests/test_watcher_continuation.py` already covers the consumed-marker
gate, nonce/profile mismatch, bounded continuation timeout, ordinary restart
isolation, key handoff after admission, cancellation and update continuation
errors. Treat those real-owner tests as the primary A9 evidence; add a fixture
only for a specific missing transition exposed by hosted fault injection.

Flight capture is owned by `DesktopCapture` in
`winapp/uploader/watcher/desktop.py`; report analysis, delivery and optional
legacy revoke are owned by `FinalizationWorker` in
`winapp/uploader/flight_workflow.py`; native acquisition and checkpointing are
owned by `FlightRecorder`. The photo/report drain includes the photo worker and
recorder matching a report-enabled, non-abandoned plan under a 300-second
policy, while recorder stop/finalize has a separate 15-second join. That exact
live recorder must re-read the terminal metadata checkpoint before analysis.
Photo-only and abandoned plans complete without opening telemetry files;
restored report-enabled sessions retain the existing saved-session analysis
path. Tk Finish requests and verifies its cutoff through the existing
background finalization owner so a held journal does not block its UI thread.
UTC is stopped but does not write photos or reports, so a retired UTC reader no
longer holds this scoped drain. UTC remains part of exit/update lifecycle
safety. Review must preserve accepted photo receipts, recorded samples, exact
destination authority and safe revoke ordering. The hosted installed-update
fixture exercised authentic upgrades and backend switches, but no interactive
user-installed application smoke or live simulator was exercised.

Legacy Revoke and local abandonment use `ImportBindings.legacy_revoke_blockers()`
to pair the binding ledger and `JobStateStore.inspect_jobs_for_target_change()`
under the existing accepted-work owner. The pairing is a fresh historical
snapshot, not a lock held across transport. Only unbound jobs with no dispatch
evidence are treated as preflight previews; old unbound jobs with verified
terminal success are also harmless. Any unfinished bound job blocks, including
one whose endpoint fingerprint differs, because a legacy fingerprint includes
the endpoint and cannot rule out the same key under an alias. Missing bindings
for dispatched jobs, orphan bindings and unverifiable snapshots fail closed.
`UploadPipelineLease` serializes cooperating same-profile upload workers and is
held across the revoke request and local key removal. The mode/revoke ticket is
still process-local; the profile lease is the cross-process physical pipeline
fence. Optional screenshot metadata now calls
`SimConnectLocationClient.current_location_snapshot()` from
`sim_camera_metadata_fields()` and passes `msfs_running()` into the isolated
owner. The process-wide lane keeps DLL discovery/loading, native reads and the
lock-taking diagnostics copy under one physical owner. Its 1.5-second caller
deadline returns no coordinates or diagnostics; the slot stays occupied until
the real operation exits. Startup no longer performs DLL path discovery ahead
of this deadline. Hosted Windows pre-fix run
[46448970098](https://github.com/klusik/PHP_gallery/actions/runs/46448970098)
at `d66e3acc` reached the held native call and failed with
`Optional SimConnect read blocked screenshot upload.` The corrected synthetic
behavior is covered by the 39/39 Windows liveness selection at interim
candidate `434653fa` above. This does not establish behavior against an
interactive user-installed application smoke or live simulator. The hosted
installed-update fixture does not exercise SimConnect. `test_flight_watch_drain.py` verifies the
Watcher upload proceeds without stale coordinates and a concurrent request
cannot start another physical read; `test_simconnect_flight.py` verifies the
bounded caller and physical slot retention.

## Change evidence

The complete 77-row source/evidence/gap register is linked in
[Watcher liveness reconciliation](WATCHER_LIVENESS_RECONCILIATION.md). Its rows
are partitioned by admission, FIFO/discovery, desktop/flight and cross-cutting
owners. Statuses are scoped to the evidence named in each row; a narrow
implemented invariant does not by itself satisfy a different row's named
behavior or external acceptance boundary.

Historical checkpoint `a08adfc19380a0daf7721a48e9d3516ab137e21f` produced 74 passed, 3 failed and 3 errors among 80 selected cases in [run 46486916503](https://github.com/klusik/PHP_gallery/actions/runs/46486916503); its broad Linux partition had 1,582 passed, 4 failed, 5 errors and 296 skips in [run 46486915059](https://github.com/klusik/PHP_gallery/actions/runs/46486915059). Neither report qualifies the feature. Subsequent source and fixture corrections—including the attempts/retry and held-Finish fixtures and the incomplete-scan completion gate—require exact-candidate hosted evidence. The implementation carries partial recursive discovery only after a proven initial baseline, durable FIFO admission, incomplete-scan freshness barriers, and recovery decisions that perform slow local reads outside the journal lock before exact snapshot revalidation. The initial boundary remains fail-closed, and Finish remains unavailable while discovery is incomplete. Targeted behavior fixtures are in `winapp/tests/test_watch_queue.py`, `winapp/tests/test_flight_watch_drain.py` and `winapp/tests/test_watch_recovery_integration.py`. No local tests, audits, builds or desktop runs were performed. Earlier hosted results and paired workload observations above apply only to their stated SHAs and fixture bytes; they do not qualify later heads.

All four maintained TeX source editions now include the user-visible lifecycle
and capacity handoff guidance. This Markdown records the internal
recovery/discovery contracts and evidence limits; it does not replace those
manual sources.
