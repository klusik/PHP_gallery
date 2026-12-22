# WinApp Watcher Liveness

<a id="qt-audit-for-483"></a>

## Same-capture liveness

Use original-capture evidence before interpreting a gap. A replacement
owner's empty queue, scan time or fresh heartbeat cannot prove which stage
stalled in the predecessor or how many sources it accepted. Replacement
must not silently turn prior sources into startup exclusions. [Original
incident and scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WATCHER_LIVENESS.md#qt-audit-for-483).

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

<a id="historical-audit"></a>
<a id="pinned-baseline-and-scope"></a>

## Ownership and lock graph

Qt capture and continuation own GUI admission. The Watcher producer's scan
gate precedes journal publication; strict baseline and partial ongoing scans
use the same durable owner. The consumer keeps the recovery gate over the
oldest item and physical dispatch. Journal publication holds the journal and
accepted-work owners through durable readback. The Flight finalizer drains
the admitted photo/recorder work before analysis/PDF and the authorized
delivery or revoke. Optional screenshot metadata has its own process-wide
SimConnect lane. [Exact original wait/ownership graph](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WATCHER_LIVENESS.md#ownership-and-lock-graph).

These are the owned paths; preserve each established acquisition order. The consumer holds `_recovery_gate` across its head pipeline, including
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

Use the [queue owner](UPLOADER_QUEUE.md#head-only-transfer-contract) for
durable behavior and [review](UPLOADER_QUEUE.md#explicit-uncertain-head-review).
This is a state/action summary. It claims no per-transition or later-SHA PASS.

| State or phase | Normal transition and evidence required | Safe operator action and refusal boundary |
| --- | --- | --- |
| `observed` → `stabilizing` → `preparing` → `inventory` | These are the four pre-dispatch `WATCH_QUEUE_STATES` stages after producer admission. Stability verifies the current source generation; preparation can fail locally before any request; inventory obtains target-bound duplicate evidence. A transient pre-dispatch error becomes `retry_wait`; incomplete discovery is a separate producer barrier, not a head success. | Keep FIFO order. Refresh/retry the same retained generation and verified target. Explicit skip is available only for eligible source, stability or preparation failure and still requires current-head/source checks. |
| `dispatching` and transport phases | Linked transport publishes slot/setup, DNS, connect, TLS, request, headers and body observations; `slot` alone is not physical entry. Legacy HTTP retains the same queue head/physical owner and durable result classes, but does not publish every linked subphase. | A known pre-dispatch failure retries only after physical owner exit. Positive rejection uses its exact rejection policy; 429 persists Retry-After. A post-dispatch lost/opaque response remains `uncertain`; timeout never authorizes replay. |
| `retry_wait` | Durable `next_retry_at` gates the ordinary head. Backoff is 5, 10, 20, 40, 80, 160, then 300 seconds; a valid positive `Retry-After` can extend it and survives restart. Invalid or absent server timing does not erase the local retry schedule. | Review exposes retained Skip only for local pre-dispatch source, stability, or preparation retry (including a stabilizing head), after rechecking exact session/head/source generation/target and confirming no physical request, saved intent, or earlier unresolved marker. A rate-limited head keeps its durable deadline and same-head retry; Skip cannot bypass the wait. |
| `auth_required` | A positively rejected linked bearer is expired without replaying the rejected request; only an exact no-store invalid-token response proves that rejection. Opaque/post-dispatch outcomes remain unknown. Legacy API-key work stays under its profile fence and cannot be refreshed by linked authorization. | Reconnect explicitly to the saved linked identity/target, or restore the same legacy credential through its own authorization path. If authorization is unavailable, retain/review; never switch gallery or mode silently. |
| `uncertain` | A post-dispatch result without exact receipt stays unresolved. Confirmation requires exact remote evidence; one-photo approval rechecks source generation and binding and is consumed at dispatch. | Review the exact receipt or make the explicit one-photo approval. Never retry automatically, delete the original, or waive a prior unresolved marker. |
| `blocked` | A definitive source/identity/permission or policy failure remains on the FIFO head. A pre-dispatch thumbnail/local error can retry; a missing-source retry can be explicitly skipped; a rate limit and live/ambiguous request cannot. | Inspect the fixed reason and available actions. Retained Skip revalidates exact session/head/source generation/target and is unavailable while a physical request, saved recovery intent, or earlier unresolved marker remains. Otherwise retain and resolve. |
| `acknowledged` / `skipped` | Acknowledgement follows exact confirmed receipt and durable publication; skip is a durable disposition, not an upload receipt. | Source deletion follows only confirmed acknowledgement and configured deletion policy. Skipped source remains retained; a later generation at the same path is a new item. |
| `retained_stop`, `finish`, `force_finished`, update pause, recovery intent | Session intent is separate from the eleven item states. Retained Stop resumes only by explicit action; Finish requires complete cutoff scan; Force Finish is terminal; update continuation uses exact nonce and readback. Multi-document recovery intent is repaired idempotently before producer admission. | Do not infer completion from caller timeout or UI disappearance. Retain sources/leases until exact durable readback and physical exit. Malformed/unreconstructable intent stays review-only. |
| Prior linked unknown marker | `prior_upload_review` blocks cross-item progression without reordering. Durable dispatch evidence, not attempt count alone, distinguishes possibly sent work from safe local retries. | Review that exact prior marker. A never-dispatched later head resumes in original sequence only after safe review; a possibly committed write is never automatically waived. |

Linked receipts bind issuer, account, gallery and live scope. The legacy
profile-wide fence conservatively protects destination identity.
The [original transition-to-test mapping](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/WATCHER_LIVENESS.md#queue-transition-and-recovery-action-summary)
retains exact test IDs and observations. See the [reconciliation ledger](WATCHER_LIVENESS_RECONCILIATION.md)
for per-case disposition and limitations.

<a id="integrated-a0-wait-inventory"></a>
<a id="wait-owner-checkpoints-at-the-historical-review"></a>
<a id="existing-regression-coverage"></a>
<a id="interim-hosted-evidence"></a>
<a id="latest-hosted-attempt-not-qualified"></a>
<a id="last-fully-qualified-feature-checkpoint"></a>
<a id="paired-rolling-workload-replays"></a>

Use the [current source ownership map](WINAPP_STABILIZATION.md#current-source-wait-for-and-publication-map)
and [regression guide](#regression-coverage). [Original wait-owner inventory](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WATCHER_LIVENESS.md#wait-owner-checkpoints-at-the-historical-review)
and [exact evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/WATCHER_LIVENESS.md#interim-hosted-evidence) retain individual
owners, clocks, outcomes and required release witnesses. A wait slice bounds
observation. Keep exact physical owner through release and durable state
through verified publication.

## Remaining bounded scope

| Area | Verified boundary and remaining gap | Owner and safe handling |
| --- | --- | --- |
| Admission inventory | Verify exact owner/resource, cancellation and release witness, bounded observation, safe action and current tests. Physical host/provider outcomes remain unproven. | Preserve original lease and record. Only immutable captured inputs enter generation-bound preparation. |
| Physical operations | Synthetic held transport/heartbeat covers retained fences. Actual stuck DNS, filesystem and native calls need independent evidence. | Transport, filesystem, simulator and AI keep physical ownership and expose retained state. Never treat observed timeout as cancellation or terminate the writer thread. |
| Discovery and capacity | The hard count and byte limits stay fail-closed and do not evict history. An item-cap refusal is admission degradation, leaves the scan generation unchanged, retains the unaccepted file and allows already accepted FIFO work to drain. Partial scans may admit safe candidates from proven subtrees in durable order, while completeness, freshness, absence judgments and Finish remain withheld until a full covered scan. Initial capture remains strict and all-or-error. The current source adds a persistent physical-root capacity handoff and a pre-baseline overlap guard; a failed registry publication retains an exact-session fallback and blocks ordinary closure until registry readback. | `uploader/discovery.py`, `watcher/queue.py`, `watcher/workers/watcher.py`; inaccessible source evidence is summarized by fixed category/count, with bounded relative-path details local to the scan result. A later successful full reconciliation is required before Finish can complete. The selected checkpoint evidence and current-candidate qualification boundary are recorded in the reconciliation register. |
| Legacy revoke identity | The current source pairs a strict `ImportBindings` read with a complete `JobStateStore` snapshot under `accepted_work_owner`. Unfinished current-key jobs, differing legacy endpoint fingerprints, unbound dispatch history, orphan bindings and unreadable history block revoke and local key removal. A differing endpoint fingerprint is not proof of a different API key. Strict terminal-success history and unbound preflight-only previews do not block. The profile-wide `UploadPipelineLease` is held through the actual revoke request or local key removal; the accepted-work lock is released before network I/O. The lease coordinates cooperating pipelines in the same profile. Exact hosted results remain candidate-specific. | `ImportBindings.legacy_revoke_blockers`, `DesktopCapture`, and the Qt finalization presentation; localized blocker reasons direct the operator to Import Activity. The GUI revoke ticket remains process-local, so do not claim cross-process protection from that ticket. |
| Qt Import independent admission | `QtCapture.blocks_import_admission()` uses the exact command lane, live Watcher photo worker, finalizer, and credential cleanup flags. The aggregate `QtCapture.busy()` still protects shutdown and report actions. A recorder or UTC reader alone does not lock Import; lifecycle changes re-evaluate the gate. | Verify exact-candidate admission independently. The shared Import lease and pending-flight checks remain authoritative at dispatch. |

<a id="a9a10-investigation-notes-at-the-historical-review"></a>

## Continuation and flight finalization

The continuation owner is `WatcherThread.configure_drain()` plus
`admit_continuation()` and `_run_owned()` in
`winapp/uploader/watcher/workers/watcher.py`; the desktop host owns the
15-second nonce gate and worker-start lifecycle. Existing tests cover exact
folder/cutoff history, gate admission, update pause and source retention. Exercise missing/malformed saved state, worker-start
failure, cancellation during nonce admission, backend/update handoff and the
distinction between a durably consumed nonce and merely displayed readiness.
`winapp/tests/test_watcher_continuation.py` already covers the consumed-marker
gate, nonce/profile mismatch, bounded continuation timeout, ordinary restart
isolation, key handoff after admission, cancellation and update continuation
errors. Treat those real-owner tests as the primary continuation evidence; add a fixture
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
path. Qt Finish uses the existing background finalization owner so a held journal
does not block its UI thread. Stop UTC without extending the scoped photo/report
drain for an unrelated retired UTC reader. Exit/update still requires its
lifecycle fence. Preserve accepted receipts, recorded samples, exact
destination authority and safe revoke ordering. A hosted installer test does
not replace interactive installed smoke or live simulator evidence.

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
of this deadline. Use current synthetic isolation fixtures and separately establish installed
Windows and live simulator behavior. `test_flight_watch_drain.py` verifies the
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

Initial discovery remains
fail-closed; partial recursive discovery requires a proved initial baseline.
Preserve durable FIFO, incomplete-scan freshness barriers and the Finish gate.
Slow recovery reads happen outside the journal lock followed by exact snapshot
revalidation. Existing owners include `winapp/tests/test_watch_queue.py`,
`test_flight_watch_drain.py` and `test_watch_recovery_integration.py`.

All four maintained TeX source editions now include the user-visible lifecycle
and capacity handoff guidance. This Markdown records the internal
recovery/discovery contracts and evidence limits; it does not replace those
manual sources.
