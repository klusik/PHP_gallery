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

[Historical path-by-path wait inventory](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/WATCHER_LIVENESS.md#wait-and-nonterminal-state-inventory)
retains the original timed slices, owner predicates, release conditions and
recovery consequences. The later
[wait-owner checkpoints](#wait-owner-checkpoints-at-the-historical-review)
records the reviewed owner families and named evidence. The
[durable queue contract](UPLOADER_QUEUE.md) owns current runtime behavior.

Keep FIFO retry and explicit review bound to the exact authoritative head.
An active recovery intent defers periodic reconciliation until its owner
exits. Deferred and incomplete scans never update last-complete time/generation
or authorize Finish. A blocked, uncertain, auth-required, retry-wait or
stabilizing head stays first. Never authorize ambiguous replay. Accepted work
can proceed independently of new discovery only with trustworthy persistence
and captured authority. Partial scans preserve startup exclusions and admit
safe observations durably. A previously inaccessible source may receive a
later sequence. Unobserved does not mean missing. Finish needs a complete,
covered reconciliation.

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

[Exact historical wait-owner inventory](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/WATCHER_LIVENESS.md#wait-owner-checkpoints-at-the-historical-review)
records each surface's predicate or wait, protected resource, affected
operations, cancellation limit, release/readback witness and named test. It
covers capture and shell admission, startup and recursive discovery, capacity
handoff, producer retirement, FIFO and Review, transport and journal completion,
Settings/Photos/Flight, cached Health and diagnostics, AI and simulator owners,
mailboxes and optional workers, profile and credential leases, updater and exit.
Current Watcher policy remains with [the Qt audit](#qt-audit-for-483),
[the queue](UPLOADER_QUEUE.md), and the [acceptance ledger](WATCHER_LIVENESS_RECONCILIATION.md).

A wait slice bounds observation only. Retain the physical owner until actual
exit, and require exact readback at every durable publication boundary. Passive
Review and Health do not infer lease release or transport completion. Source,
synthetic, installed and physical provider evidence remain distinct.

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

See the [77-row reconciliation register](WATCHER_LIVENESS_RECONCILIATION.md)
for owner-specific status and exact qualification limits. For original source,
focused, broad and installed result identities and failure chronology, consult
the [pinned hosted evidence](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WATCHER_LIVENESS.md#interim-hosted-evidence)
and [PR #456](https://github.com/klusik/PHP_gallery/pull/456). No checkpoint
qualifies later source.

### Latest hosted attempt (not qualified)

Historical `e791727c` passed BASIC/source contracts but its
[native report](https://github.com/klusik/PHP_gallery/actions/runs/46542546081)
returned 104 passes, 5 failures and 35 errors in 144 selected cases. Preserve
the [original diagnostic](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WATCHER_LIVENESS.md#latest-hosted-attempt-not-qualified).

### Last fully qualified feature checkpoint

The former `11d66fc7` scoped feature checkpoint and later `f876a662` feature
evidence are indexed in the [reconciliation register](WATCHER_LIVENESS_RECONCILIATION.md).
The [historical run sequence](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WATCHER_LIVENESS.md#last-fully-qualified-feature-checkpoint)
retains the original aggregation and incomplete/failed runs.

### Paired rolling-workload replays

Pinned [measurements and provenance](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WATCHER_LIVENESS.md#paired-rolling-workload-replays)
record fixture SHA, baseline/candidate replay pairing, source retention, receipt
and duplicate counts, callback timing, and installed-update limitations. The
paired results are synthetic observations, not live-host or throughput proof.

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

The [original change evidence](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/WATCHER_LIVENESS.md#change-evidence)
retains past run identities and corrections. Current initial discovery remains
fail-closed; partial recursive discovery requires a proved initial baseline.
Preserve durable FIFO, incomplete-scan freshness barriers and the Finish gate.
Slow recovery reads happen outside the journal lock followed by exact snapshot
revalidation. Existing owners include `winapp/tests/test_watch_queue.py`,
`test_flight_watch_drain.py` and `test_watch_recovery_integration.py`.

All four maintained TeX source editions now include the user-visible lifecycle
and capacity handoff guidance. This Markdown records the internal
recovery/discovery contracts and evidence limits; it does not replace those
manual sources.
