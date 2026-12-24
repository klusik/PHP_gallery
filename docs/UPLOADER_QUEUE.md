# Durable uploader queue

The supported desktop workflow is to connect once, start capture, leave the
application running and press Finish once. A temporary inventory/network failure
does not end capture or create a new session. Both delegated and API-key uploads
use the same FIFO consumer. ZIP import still extracts locally; each request
carries one original and its optional thumbnails.

During a running Import, the inline status in Qt shows the current
FIFO retry reason and any known deadline from cached owner facts. The same
worker continues when retry is due. Clearing the wait restores ordinary
progress and preserves explicit Pause and Cancel. A repeated unchanged
transport fault updates the durable attempt and Health deadline while Activity
keeps one warning for that head and condition.

## Ownership and durable admission

`winapp/uploader/discovery.py` owns cheap local discovery. Windows change
notifications wake its one producer; a one-second reconciliation scan also
covers missed events and platforms without notifications. The producer continues
during thumbnail preparation, HTTP, renewal and retry waits. It never hashes
unfinished sources or starts network operations.

The startup exclusion boundary uses the strict complete-scan entry point: if
the root or any recursive subtree is unreadable or redirected, startup remains
uninitialized and no partial set becomes `initial_sources`. During an already
verified session, recursive reconciliation can return safe candidates from
accessible ordinary subtrees together with `complete=false`, fixed failure
categories/counts and a bounded set of local relative-path details. Symlink
directories remain excluded by the existing traversal policy. A recursive
junction or unreadable subtree makes the scan incomplete; the producer does
not traverse it. Safe candidates are durably appended in their observed batch
order, so a source hidden in an inaccessible subtree may receive a later
sequence when it becomes visible. Partial scans do not revise startup
exclusions, infer that any accepted source is missing, or advance the last
complete scan time/generation. Finish waits for a later complete covered scan.
Capacity and journal-publication failures remain separate fail-closed results.

`winapp/uploader/watcher/queue.py` extends `state_store.py` atomic publication.
Session `watch-drain.json` version 2 contains the exact target binding and scope,
original folder/recursion and startup exclusions, ordered source generations,
next sequence, explicit cutoff, retry state, last failure and completion barrier.
Import queues additionally retain the exact accepted path selection. They reuse
the existing accepted-job and destination ledgers.

An explicit Import Pause closes dispatch admission for the next source. The
current request can settle under the existing writer. Once it settles, the
accepted job records Pause, its revision, and the original thumbnail choice.
The worker releases its mode and upload pipeline before the GUI offers Resume.
Startup restores the saved pause passively. Resume requires the original binding,
scope, source selection, and verified FIFO. Only the exact accepted-work owner
can clear that revision. Regular Retry has no authority over a paused job.
Older records without a pause field retain their existing Review behavior.

Every publisher of the accepted `upload_state.json` snapshot validates its
encoded byte size against the existing 256 MiB read/write envelope before
replacement. The destination binding uses its existing 16 MiB envelope. Both
accepted files require the temporary file to sync before publication and the
owner verifies the saved evidence by readback. A refused primary publication
after a verified binding retains the binding fence and previous readable state.

A verified version-two Watcher journal can recover the saved `pending` order
from its ordered `items` when the pending paths and their occurrence counts
agree. Read-only inspection uses the recovered order and preserves the file.
The writable owner compares against the exact saved row, synchronizes the
repaired projection and verifies it by readback before resuming the queue.
Missing or unexpected paths, invalid item identities and unverified ordering
block recovery. Explicit Import retains its strict journal validation.

Optional Activity history has its own bounded `upload_state.activity.json`
and cooperative file owner. New Activity writes leave the accepted-work
ledger untouched. Existing inline `recent_events` is safe read-only seed or
fallback data. Receipts, attempts and target binding continue to come from
their authoritative ledgers. A stalled or unverified Activity write leaves
those authoritative operations independent.

Every item has an opaque stable ID, immutable session sequence, path/generation
signature, byte size, capture/birth/first-observed clock evidence and a nullable
hash represented by the empty string until known. State transitions require
file fsync, atomic replacement and exact readback before acceptance or
acknowledgement is reported. A stale writer cannot replace newer Finish or
acknowledgement evidence. Disk/readback failures preserve sources and pause
progress while the same owner retries discovery/recovery. Journals are bounded
at 32 MiB and 20,000 generations; exhaustion is a visible block, never eviction.
Admission warns at 24 MiB or 15,000 generations. New source admission also
reserves 64 KiB below the byte ceiling for an existing head's durable state
transition. Capacity refusal retains the unaccepted source and reports
admission degradation; it does not mark the journal corrupt or claim a fresh
final scan. Existing accepted work can continue while its transitions remain
inside the unchanged hard ceiling. The limit is a safe refusal boundary, not
automatic compaction: users must Finish, review, or close retained history.
The 20,000-generation refusal covers both a new path and a changed generation
whose prior bytes have explicit one-use approval. A refused batch is not
published as a completed scan: its scan generation and checkpoint stay at the
last durable observation. The source remains on disk, outside the accepted FIFO,
and must be reconciled again after capacity is made available. Item-cap refusal
is an admission condition, so the consumer may continue already accepted work;
it is not a journal-integrity failure. If a final scan cannot admit every
eligible source, Finish remains incomplete and requires another safe review or
session boundary. Reconciliation currently publishes a batch atomically; it
does not checkpoint a partially scanned subtree when a later candidate reaches
capacity. A partial recursive discovery batch is also atomic: it can admit only
the exact candidates that were observed safely, while retaining the previous
complete scan time/generation as the Finish witness. If publication or capacity
fails, no candidate from that batch is reported accepted.

A capacity refusal also writes one compact profile-owned witness per physical
capture root. It binds the old target/scope, root path and device/file identity,
recursive setting, session ID and retained session directory; it contains no
per-photo inventory. The persistent profile record is published under the
accepted-work owner in `capacity-handoffs/`, outside queue cleanup. Ordinary
Finish, abandon and journal retirement do not remove it. Before a fresh session
captures its initial exclusion baseline, a background check blocks the same or
overlapping physical scan scope across target changes. A different folder
remains available, but a pre-populated folder is treated as historical content
at startup. After reviewing the exact old session and preserving all accepted
or uncertain originals, start Watcher on a separate empty folder and wait for
its ready baseline before moving positively never-admitted overflow originals
there. Alternatively, select only positively never-admitted originals in the
authorized normal Import flow after the old writer's protection permits it. A
missing, malformed,
redirected or over-limit handoff registry blocks startup for review; the
application never treats its unknown sources as pre-existing exclusions.
If the persistent profile record cannot be confirmed, the exact old session
keeps a session-local fallback witness. Ordinary retained closure refuses
while that fallback remains. A successful registry readback clears the matching
fallback; if both overflow publications fail, the separately pre-armed active
root witness still guards cross-session overlap, and the old session stays open
for review while already accepted FIFO work remains eligible.

Every GUI capture session also pre-arms one bounded exact-source witness in
`active-capture-scopes/` after its empty journal shell is durable and before
the worker can discover or baseline a source. The witness binds the physical
root identity, lexical path, recursive policy, target/scope and exact session;
it does not enumerate photographs or change FIFO/capacity limits. If the
witness cannot be published and read back, startup stops before the first
baseline, so the plan shell has admitted no photographs and an overlapping
fresh session cannot silently absorb them. A matching original session can
continue. Stop, Force Finish, retained closure, and abandonment leave the
witness in place; a different, non-overlapping folder remains available. The
sole empty-startup exception is an exact pre-baseline shell with no scan,
initial boundary, accepted row or transport: after its journal is durably
force-closed and its exact plan is read back abandoned, that session's own
active witness can be retired. Any changed or uncertain shell keeps the guard.

The active witness is retired only after the exact journal proves an unforced,
empty completed photo cutoff with verified order and a complete post-cutoff
scan. Report generation or delivery is not part of this photo-scope proof.
A live clean Finish carries the selected root's identity from its verified
complete scan and uses the same durably published queue snapshot plus exact
plan to retire the marker. It does not probe an external source provider or
reload the full journal while holding capture/transport ownership. After
process loss or when that proof is unavailable, the next overlapping Start
checks completion outside the profile lock, then rereads the marker under its
owner before removing it. An unreadable or mismatched marker remains a blocker.
The separate permanent capacity witness is never removed by clean photo
completion. Older binaries that do not read `active-capture-scopes/` cannot
provide cross-binding protection after downgrade; the current version must
retain and inspect this evidence for safe continuation.

Newly discovered batches use a valid Steam local timestamp embedded after the
game prefix, otherwise native birth time, otherwise first observation. Equal
times use the normalized path and signature as deterministic tie breakers.
Modification time detects changes but never changes accepted order. A late old
file appends after already accepted/transferred work: neither this queue nor
filesystem events can prove an unseen absolute chronology or a wrong source
clock. Birth time can change during cloud restoration; a recognized capture
clock within the original interval can establish pre-cutoff eligibility.
On platforms without birth time, an unchanged pre-cutoff metadata-change time
can prove prior existence; it never becomes an ordering clock. A successful final
scan cannot prove files that remain invisible until after the interval is sealed.

The server appends inserted images through `sort_order`; automatic renaming uses
gallery order. FIFO therefore preserves observed admission order into those
append operations. A user's selected gallery sort/filter can display another
order. This change never reorders existing gallery contents.

Startup exclusions remain protected. Optional original fingerprints are read
by one read-only daemon owner while the consumer is idle. The consumer never
waits for this optional stat/hash/stat; it alone merges a completed result
against the exact committed startup signature. A stuck helper is not replaced
or joined during shutdown. Discovery and accepted-head processing continue
independently.
Changed same-path content becomes a new generation. Restored confirmed bytes
are deduplicated within the destination. A changed historical source whose
original bytes were never fingerprinted blocks for review rather than silently
uploading old content. A partially written accepted source retains its sequence
while its signature changes. Once dispatch begins, its source generation is
immutable and replacement content receives a later position.

## Head-only transfer contract

The photo operation protocol carries one original per logical operation.
The client saves the operation ID, target, original identity and requested
derivative policy before asking the authorized server to reserve that ID.
The shared Watcher and Import FIFO selects this protocol for linked and API-key
targets that advertise it when the request uses the server's original and
derivative path without camera fields or client thumbnail attachments. Other
workloads continue through their existing upload and recovery path.
Reservation and status use the existing inventory entry point for linked
access and the existing JSON upload API for API keys. Reservation is allowed
for an intent that has never been dispatched. An upload or status request
never creates a missing reservation. Retain the same ID across transport
failure and restart. Missing receipt evidence leaves an unknown outcome.
If Import persisted the exact receipt before its FIFO acknowledgement, the
same item is settled from the verified saved receipt without another request.

An accepted Import with an intact running journal preserves pre-dispatch slots
whose sources are temporarily unreadable. The exact ordered consumer waits
for availability and verifies the recorded generation and digest before any
send. Changed sources and ambiguous legacy sends still require review.

The capable wire format uses a separate multipart field, `operation_image`.
Older upload handlers cannot accept it as an ordinary original if server
capability changes after reservation. The client must retain its exact
operation and refuse a downgrade to an independent legacy POST after
dispatch. A legacy unknown result retains the existing review barrier.

The database admits one immutable operation under its authorized principal,
approved scope, gallery root and request fingerprint. A server-verified file
size and SHA-256 bind the original without prohibiting distinct operations
that intentionally upload the same content. The server records the staged
file's device and inode before publishing it under the existing gallery
writer. Replay can use the original verified stage or published original.
Absent or conflicting filesystem evidence cannot authorize a replacement.
The image row and receipt ID commit together in InnoDB. Postprocessing
observes the same committed image. A replay returns the original receipt and
leaves deliberate photo deletion intact. The operation ledger has no
application expiry or cascade that can turn an old ID into a new mutation.

The existing linked target lease remains in place. A common native
`UploadPipelineLease` additionally serializes Watcher, import, recovery and
one-shot work in both modes within the canonical uploader profile. This is
deliberately stronger than a per-target local fence. Other computers/profiles
are outside that local proof; the server independently retains its gallery
mutation lock. A mode ticket alone is not a single-consumer lock.

The scheduled `--once` path uses the same profile pipeline lease and checks the
retained exact-root witnesses before its one-shot scan can create a baseline or
admit work. An overlapping or unverifiable witness stops the command with a
fixed review instruction; a distinct non-overlapping root remains usable. This
prevents a one-shot command from forwarding originals under another binding or
silently converting an older unresolved source scope into pre-existing content.

Only the oldest unresolved item may hash/prepare its transfer, query inventory,
open an HTTP connection or upload. B cannot start any network stage while A is
unstable, missing, unreadable, waiting, unauthorized or unknown. Imports no
longer perform batch remote duplicate preflight; the accepted job's current
head performs that check. Local ZIP extraction and local preview are retained.

A retained Import uses its job's original ordered journal. If the journal is
missing, a started job may recover its order only for a single source with
verified pre-dispatch history. A malformed journal or a missing order for an
attempted or ambiguous job leaves the files and accepted job for review.

| State | Permitted next action |
| --- | --- |
| observed / discovery | Consumer validates the exact source, then moves it through stability and preparation. Later items remain queued. |
| stabilizing / stability | Wait for this generation to remain unchanged. Review may explicitly Skip this retained head only after revalidating the exact session, head, source generation and target, with no physical transport, pending saved recovery intent or earlier unresolved marker; the original stays retained. |
| preparing / hash or preparation | Retry safe local work. A failure enters retry wait; no server request has begun. |
| inventory / inventory | Query only this FIFO head. Transient failures retry the same head; an inventory retry wait cannot be skipped to evade a server limit. |
| retry_wait / source | Retry the same path when available, or explicitly Skip the exact missing head while retaining its source history. |
| retry_wait / stability or preparation | Retry local pre-dispatch work, or explicitly Skip the retained head when no HTTP status/transport evidence exists and exact session/head/source/target checks pass with no live transport, pending saved intent or earlier unresolved marker. |
| retry_wait / inventory or upload (including 429) | Preserve the durable absolute deadline and retry the same head after restart. A valid Retry-After is honored; absent or invalid hints use bounded local backoff. Skip is unavailable; a long server wait is not proof of failure. |
| auth_required | Reconnect the exact linked target/account when available, or explicitly Skip this exact head when no earlier blocker or live transport remains. Legacy mode cannot silently adopt linked refresh behavior. |
| blocked / prior_upload_review | Inspect and explicitly review the exact earlier uncertainty first, including after restart. Review marks only that exact earlier marker as reviewed; its original remains retained and it is not acknowledged. The current head may then resume its own ordinary FIFO checks; Skip is unavailable while the earlier blocker remains. |
| blocked / source or known server refusal | Keep the exact bytes for review; an explicit Skip may advance the queue if no earlier blocker or live writer exists. |
| uncertain / upload or recovery | A request with unknown outcome is never resent automatically. Confirm only an exact durable receipt, make a one-head explicit duplicate-reviewed approval, or explicitly Skip; each publication rechecks the exact session, target, source and idle transport. |
| dispatching / upload | The physical request owner retains the mutation fence through actual completion. A restart turns the incomplete dispatch into uncertainty; a caller deadline does not imply cancellation. |
| acknowledged / skipped | Terminal history is retained. Only this disposition permits the following sequence to start its pipeline. |

Session-level intent adds a second gate around those item transitions:

| Session condition | Admission and consumer behavior | Supported recovery |
| --- | --- | --- |
| Active, no cutoff | Admit safely observed generations and process one FIFO head. | Refresh is a local scan request; it does not reset retry, uncertainty or order. |
| Finish cutoff, not completed | Admit only positively eligible pre-cutoff sources; continue accepted FIFO work and require a complete fresh scan after the last item transition. | Retry safe heads, review exact blockers, or use Force Finish if graceful completion cannot proceed. |
| Retained stop | Preserve cutoff and every accepted row; producer/consumer do not resume or dispatch. | Explicit Continue validates the saved session/target and safe head before clearing retained stop. |
| Force finished | Terminal admission and dispatch fence; pending outcomes and source files remain unchanged. | No resume or recovery mutation. A later Start is a new session and baseline. |
| Completed | Durable final barrier has passed; no more admission or item transition. | Start a new session if capture is needed. |
| Startup boundary not captured | The initial folder boundary is unknown; this session cannot safely resume as active capture. | Retry a complete initial scan or use the authorized local-close path; never promote a partial set to exclusions. |

Qt retries transient reads of the single original Finish in the same
bound workspace. An exact active-capture scope permits rechecking an absent
journal. If Qt's first-frame budget ends while the journal is unavailable,
Photos and local history open and one background reader keeps checking the
original profile with increasing delays. Upload commands become available in
the same window only after the current binding, scope, session and Finish
cutoff verify. Finish continues once, while the visible workspace stays open.
The Finish command can restore the same previously approved linked account
and gallery when needed. It verifies the journal again before dispatch.
Closing the shell or changing the saved authority withdraws automatic admission.
A malformed journal, competing session, explicit stop or force finish leaves
the saved work for review. If an exact resumed
Finish holds an uncertain head, Review acts on the live owner. A durable
decision can unblock the same Finish within its foreground drain deadline.
If the journal's pending projection has only changed order, validate its
membership against the exact durable items and FIFO. Preserve a bounded,
byte-exact repair witness before publishing and verifying the restored order.
Without matching membership or complete authority, retain the saved work for
review. The reader verifies that the local journal and witness are stable
regular files with one link. Refused reads leave the saved queue and originals
intact. One transient I/O error after a synchronized atomic journal replace
permits a strict second read while the same owner is held. The intended full
row has to match. Failed restore or mismatched readback grants no evidence for
a new empty queue.

Linked mode binds the queue to the verified issuer, account, gallery and scope;
receipt confirmation and prior-uncertainty review use that exact linked history.
An exact linked reconnect may restore authorization without switching the
target. Legacy mode keeps its conservative serialization and does not claim
linked receipt or refresh semantics; ambiguous post-dispatch outcomes remain
uncertain. A malformed legacy order is retained for review and cannot be
renumbered into a new FIFO.

These actions always address the exact current head snapshot. Stale generation,
target, mode, receipt, attempts, saved retry deadline or live-transport evidence
disables mutation and requires a fresh review. Recovery details show the exact
durable head attempt count and saved wall-clock retry deadline. That saved value
is evidence from the journal. Watcher Health reports the live monotonic
deadline when the current owner has one. An interrupted cross-file decision
is repaired idempotently from its durable intent before queue processing; if
the intent cannot be reconstructed, retain it for read-only support and use
only the existing confirmed local-close workflow when its exact ownership
checks permit closure.

Capacity is a queue-level admission condition, not a terminal item state. The
near-limit warning gives the operator time to drain or review history. At a hard
limit, new or changed generations remain on disk and accepted rows retain their
order and receipts. If a finished scan cannot admit all eligible candidates,
Finish remains incomplete. There is no automatic history eviction or
compaction; the supported handoff is to drain/review the queue or explicitly
close the exact retained session locally, preserving unresolved rows and
original files. A malformed or unowned journal is not eligible for this
handoff.

Thumbnail/preparation errors before dispatch are retryable. Write-ahead markers
are created after local preparation, immediately before HTTP dispatch. Linked
transport also completes authorization renewal and connection setup before this
write-ahead boundary; legacy urllib transport cannot prove its connect phase
separately and therefore treats an unclassified failure after dispatch as unknown.
Its typed DNS and connection-refused failures establish no-send and remain
automatically retryable; a generic timeout cannot establish that boundary.
Transport diagnoses retain status, phase, validated Retry-After, whether dispatch
may have begun, and the actual worker-completion event. A caller timeout never
releases an unfinished transport's ownership. Cleanup of a confirmed source or
temporary thumbnail directory cannot turn its acknowledgement into uncertainty.

Inventory failures are safe to retry because they do not store originals.
An exact application 429 refusal is pre-storage rejection. New authenticated
admission also emits `X-PHP-Gallery-Upload-Phase: rejected-before-store-v1` so
its bounded 503 storage/readiness refusal can be distinguished from an ambiguous
post-store failure. Generic upload timeouts, connection resets and proxy
502/503/504 remain unknown if dispatch may have begun. A hash match or inventory
absence does not prove the original operation ended. The durable photo protocol
resolves these outcomes by exact operation receipt. Legacy `client_upload_id`
only correlates parts within one request.

## Rate limits and automatic continuation

Previously inventory and upload both consumed 60 requests/IP and 600 globally
per 300 seconds, with a 300-second lock. Thirty inventory/upload pairs consumed
the entire IP budget. This is application policy, not evidence of a hosting
provider's limits.

The cost-specific policy uses 60-second windows and 60-second locks:

| Operation | Grant/account/gallery | Account aggregate | IP | Global |
| --- | ---: | ---: | ---: | ---: |
| Inventory | 120 | 240 | 240 | 600 |
| Upload (binding requests; aggregate originals) | 60 | 120 | 120 | 120 |
| Combined pre-authentication admission | — | — | 240 | 600 |

The account/gallery identity is server-verified before authenticated budgets are
charged. Subjects are installation-key HMACs; raw grants, accounts and addresses
are not stored by the limiter. Existing public linking, code exchange, media,
content-size, permission and readiness protections retain their own policies.
The global upload budget caps expensive storage at 120 originals/minute rather
than using a very large catch-all allowance.
The binding limits request bursts. Account/IP/global upload buckets atomically
charge every submitted original, preserving the server's existing multipart
capability without letting a 100-original request count as one storage unit.
Inventory and pre-authentication buckets count requests. The desktop's one
original per request makes both unit counts equal for its current pipeline.
Already recorded locks retain their original deadline until natural expiry;
deployment never clears limiter history to make a queue pass.

A 45-image session uses 45 upload and 45 inventory requests, two Watcher-key
control requests, two additional safe head checks, one renewal and one identity
read: 96 requests across their respective buckets. Two such clients sharing an
IP use 90 upload requests, 94 inventory requests and 188 requests in combined
admission; renewal/identity use separate existing budgets. These are admission
budgets, not measured production throughput or a hosting-capacity guarantee.

Actual limiter refusals propagate their remaining lock time. Exact window-end
comparisons permit the retry instead of creating another lock at the same
timestamp. A validated server hint takes precedence, with the five-second local
minimum preventing aggressive polling. Missing/invalid hints use exponential
5–300 second backoff. Attempts have no terminal count: intent survives repeated
limits, restart and sleep/wake. No inventory is repeated during a known wait.
For a live 429 or another safe retry with a validated Retry-After, the current
owner uses a monotonic deadline. A forward or backward system clock change
leaves the live wait duration intact. Health projects that same deadline to
local time. A restarted owner uses the persisted wall deadline as its retry
evidence.
Speculative Photos preload/adjacent prefetch yields while the pipeline is
waiting or blocked; explicit browsing remains available.

At startup, Qt retries a refused Import worker start only while the same
prepared thread has no native identity and remains admissible. It uses
monotonic backoff and cancels pending start on explicit exit or restart. Once a
thread has entered, its own completion and durable job evidence govern recovery.

## Finish, refresh and recovery

Finish persists its first cutoff, retains the same queue and keeps reconciling
eligible pre-cutoff sources, including unfinished writers. Completion requires
no unresolved item, the stability grace, and a successful scan generation newer
than the last item transition. Empty `pending` or a stale frozen snapshot alone
is insufficient. Photo retry waits are not terminated by the older 300-second
finalization timeout. On restart, a verified, unambiguous same-target Finish
continues automatically. Screenshot Finish evidence never creates new legacy
Revoke authority; the existing post-restart confirmation rule remains separate.
Linked reports remain local; legacy report delivery retains its receipt owner.

The compact refresh icon requests immediate local reconciliation. Repeated
requests coalesce. An active upload completes normally; a live owner is never
replaced merely because progress is old. A safely stopped owner can resume its
original journal after target/lease validation. Refresh does not clear retry or
unknown markers, change target/scope, reopen capture after Finish, reset history,
or upload the initial snapshot.

After restart with no live worker, the same icon opens passive recovery for the
saved target. The panel reports the next matching session's recorded unresolved
count and first filename. **Continue** verifies the saved issuer, account and
gallery before handing the session to the existing scoped drain. Missing access
leaves recovery available while the user reconnects that account.
The recovery view reads only the latest readback-confirmed in-memory journal
projection, so it remains available while a producer or consumer owns slow disk
work. A decision is still authoritative only after a fail-fast acquisition of
the mutation gate and revalidation of target, scope, leases, head and physical
transport. A busy writer or unfinished/unknown transport rejects the decision
without changing the journal; the original owner keeps its leases until the
transport's actual completion event.

Known server waits keep the exact head and durable wall deadline. The live
monotonic timer controls their duration until restart. A refresh still observes
that wait. Ordinary Skip is unavailable for a rate-limited head.

While an in-process recovery decision owns a durable intent, the periodic
producer defers reconciliation without treating the intentional pause as a
corrupt journal or a complete fresh scan. It does not advance scan time or
generation, clear the intent, infer absence, or satisfy Finish. The producer
retries after that exact decision exits; if the process ends first, ordinary
restart repair owns the retained intent.

An inactive matching session can also be closed locally after confirmation.
The Watcher owner takes the existing pipeline and target leases, checks the
flight workspace and persists the terminal journal marker before closing its
completion plan. It keeps the recorded item states, receipts and local files.
If the journal closes first and the plan write fails, the next **Continue**
leaves that plan in recovery and local closure can be retried. An empty v2
journal interrupted before its initial scan is eligible for closure only.
Unverifiable ownership or an unreadable plan remains visible for diagnostics.

**Watcher factory reset…** records a Watcher-only pending fence before stopping
the capture and disabling new dispatch and late source deletion. In-flight
requests retain their actual worker ownership until they settle. After the
writers stop, the reset retires capture completion plans, clears Watcher and
one-scan FIFO journals and deletes both restart records. An unreadable local
completion plan is kept outside normal queue discovery for support. The
dedicated profile retains the default settings and requires explicit
destination selection. Shared upload outcomes, Import queues, Activity logs,
source files and saved reports remain available. If the app exits or a write
fails before readback, the pending fence blocks new Watcher work and lets the
reset resume. The log gives the waiting phase, failure reason or verified
defaults and removal counts.

Version-one recovery preserves the recorded cutoff; zero remains open rather
than becoming the last checkpoint time. Multiple pending paths in the old set
format have no provable FIFO order and block for review. A frozen old queue
without a cutoff is also unverifiable. No historical completed queue is migrated
just by installing source code.

For both journal versions, Windows recovery accepts `/` and `\` as alternate
separator spellings of the same recorded folder. Comparison otherwise remains
lexically exact, including case and dot components; POSIX retains its exact
original spelling. This reader compatibility does not change destination,
scope, session, source containment, recursion or FIFO verification.

Active update continuation retains its exact one-use nonce and version checks.
Idle helper tickets explicitly omit capture continuation on restart, so a stale
checkpoint is not misreported as an active-session mismatch.

Diagnostics retain current head ID/sequence, counts, producer/consumer state,
last scan/progress, retry deadline and an independent last failure beyond the
Activity tail. Refresh requests, coalescing and outcomes are recorded without
credentials or nonce values.

The recovery log distinguishes completion-plan and journal reads, missing
upload approval, gallery verification, queue admission, local leases and the
two local closure writes. For example, `initial_scan_incomplete` identifies a
capture that lacked a verified startup boundary, and
`plan_terminal_write_failed` identifies failure after the queue closure step.
The retained support summary includes the latest outcome and the prior
failure. Source locations contain only module/function/line, and linking HTTP
facts come from the existing fixed response fields. Process markers provide
the last recorded launch or intentional teardown stage for each process ID.

### Explicit uncertain-head review

Once a review decision is durably saved, the existing Watcher owner completes
its local publication automatically. Transient write failures wait with bounded
monotonic backoff. While the exact decision is pending, the FIFO cannot advance.
A conflicting owner, changed source or missing authorization still preserves
the complete saved decision for review.


**Resume…** and **Force Continue…** open the same head-specific review;
**Review pending uploads…** exposes retained work after restart. The review
compares the retained local generation with an authorized remote preview for
the bound target. A remote observation is labelled separately from an exact
persisted upload acknowledgement. Missing media, permission failures and absent
receipt evidence remain explicit unknowns. A thumbnail, gallery ordinal,
matching hash or inventory absence cannot confirm an upload.

Qt Watcher progress opens the same review via **Force Continue…** when the
current head requires a decision and the transport has ended. The unknown
result has its own heading. A known blocker, such as missing authorization or
a missing source, shows its reason. A scheduled transport retry keeps waiting
until its deadline. The local preview and decision controls are available while
the optional remote read completes. Closing the evidence view cancels that
read. Both desktop backends use the same linked-target and receipt owner.

**Confirm already uploaded (receipt)** requires the exact durable acknowledgement
for that head. **Skip photo** is a separate explicit decision: it records
`skipped_by_user`, retains the local source and uncertainty history, and counts
the item separately from successful uploads. No unknown operation is resent by
either action. **Photo is OK — upload** records the user's confirmation that
they checked the displayed source and it is not a duplicate. It authorizes only
the same current head to enter the ordinary FIFO upload path. The server's
existing duplicate checks still apply; the client does not create a receipt or
override server decisions. The exact target, session, mode, scope, source hash
and generation are rechecked off the GUI thread before dispatch. The previous unknown
attempt remains in history. The approval is consumed once before dispatch; a
later ambiguous result requires another user decision. The existing physical
transport must end before this head can proceed; the review action does not
start a parallel request. **Cancel / Keep pending** leaves the head unchanged.
Closing or cancelling review keeps the item pending. Each new blocked head
requires its own decision.
After an explicit decision is submitted, **Hide (saving decision…)** only hides
its progress; the already authorized durable publication completes normally.
It does not imply cancellation or rollback of that decision.
Preview evidence scrolls vertically in a short window; the decision and close
controls remain visible below the viewport.

After a worker restart, **Continue** explicitly releases a safe
head for the same session even when no retained-stop flag was recorded. It
preserves the retry deadline and never resumes an unresolved dispatched head.

Recovery validates the current target, mode, session, item identity and source
generation under the existing pipeline and linked-target ownership. Decisions
are serialized with the consumer. A durable decision intent precedes linked
history review and the final queue transition; restart repairs that same intent
idempotently before any later item can transfer. A stale dialog cannot resolve
a replacement head. Readback failure remains unresolved rather than being
treated as successful publication.

Older version-two journals lack the optional source `modified_ns` and
`disposition_at` observations. Missing timestamps remain unknown; they are not
invented during restore. Preview validates the existing generation signature,
the opened file identity and any recorded content hash. A missing optional
timestamp alone does not invalidate an otherwise exact retained 1.1.1 source.
Unknown legacy generations still cannot supply a fabricated preview.

**Inspect folder (read-only)** reports filesystem findings separately from the
accepted queue. It does not invoke queue refresh, change startup exclusions,
cutoff, session, accepted items, hashes, receipts or status. Folder file counts
are not pending-upload counts.

Finish exposes known blocked states as **Needs attention** and keeps **Hide**
available. **Interrupt** records the first cutoff and an explicit
retention decision, stops admission and preserves accepted work for review.
It does not revoke access, acknowledge an unknown upload or delete sources.
A transport that has not actually ended retains its owner; UI cancellation
cannot admit a competing writer. A bounded UI wait reports that retained owner
instead of claiming successful completion. A stopped journal requires explicit
review/resumption rather than automatically restarting capture.
Ownership remains held while the retained cutoff is being published and read
back. A failed publication keeps the consumer paused under that ownership;
another writer cannot enter through an uncommitted stop.
After a failed Stop save, explicit recovery also restarts reconciliation so
Finish can obtain its required fresh final scan under the original cutoff.
The save failure alone never resumes capture or transfers.
The immediate stop intent also suppresses optional source deletion for a late
successful response; the real acknowledgement is retained without discarding
the original the operator chose to keep.

### Force finish and operation ownership

Startup can finish publishing the local plan after a durable Force Finish
queue marker when one pending plan, target and scope match exactly. The
existing workspace and upload leases fence this repair. It reuses the saved
force timestamp, leaves the admission cutoff and original bytes in place,
and does not dispatch photos or resume flight analysis. Missing, changed or
competing evidence remains available for review.

**Force finish** closes logical capture/finalization even when graceful Finish
times out or a worker does not return. It stops new admission and dispatch
immediately and publishes a durable, terminal `force_finished` decision for the
original queue and capture plan off the GUI thread. It retains the first cutoff,
all pending generations, original files, dispositions and unknown-upload
history. It never changes unresolved items to uploaded, skipped or successfully
completed. Older journals without the terminal fields retain their previous
behavior. Refresh, recovery, timeout and startup cannot resume this old session;
a deliberate new Start uses a new session and startup boundary.

Publication must not wait on the consumer's network-held recovery lock from the GUI thread.
The UI leaves finalization only after the durable terminal intent is verified;
a failed save stays visible with processing paused. Late events are bound to
their original worker/session and cannot recreate an abandoned Finish or clear
another operation's state. Diagnostics distinguish terminal logical state from
a still-live physical request, and identify the current Finish plans and worker
queue rather than attributing an old failure to current work.

A dispatched request retains its physical pipeline/target leases until it
actually ends. A late validated acknowledgement may record real success without
deleting the retained original or dispatching the next item. No concurrent
writer is admitted through a UI reset. Normal Exit after the durable decision
is bounded and may terminate remaining process work; a terminated request keeps
its unknown outcome for later explicit review. Force finish does not revoke
credentials, erase an upload journal or promise server-side cancellation.

Normal Finish evaluates its captured plan directories and their verified final
scan, pending items and transport ownership. A live unrelated Watcher is not
accepted work for that operation. An empty count before the required final scan
does not prove completion. Automatic Finish continuation is restricted to its
original nonterminal session and cannot repeatedly finalize an empty operation.

Manual uploads to the same target do not repair a pending Watcher journal.
Unresolved matching work requires explicit review under the shared pipeline
fence, even when the operator can see an apparently matching remote image.

An earlier target-scoped unknown can block a new session's first, never-sent
head before inventory or upload. The review identifies the earlier operation
separately. An explicit prior-operation review preserves that unknown source
and permits only the new head's first dispatch; it never acknowledges or skips
the new source as if the older receipt belonged to it. Repeated relinking and
local file deletion do not clear this retained evidence. In older clients,
history-only **Review retained upload…** refuses active background work and
cannot reconcile an already uncertain Watcher head. **Keep files locally…**
deliberately closes the old session; it is distinct from the new retained stop,
which keeps the queue recoverable within that session.

The operator confirmed temporary installed-1.1.1 recovery by Stop Watcher,
Keep files locally, Review retained upload, reconnect, Start Watcher and a
new screenshot created after Start. That observation establishes renewed
new-source uploads only. It does not resolve the earlier upload or recover
the old FIFO, and is not the supported 1.1.2 recovery workflow.

Capacity recovery follows the [profile witness and separate-folder
contract](#ownership-and-durable-admission). Overlap refusal precedes plan
creation. Factory reset may retire the session-local fallback and leaves the
persistent profile witness in place.

## Installed Watcher acceptance

Use the approved Admin upload link and disposable watched folder. Add a
synthetic source after REC, verify exact gallery and checksum, then Finish and
check drain, temporary-key closure, and continuing Photos access before choosing
another gallery. Repeat delayed startup, Stop/interruption during preparation
and Finish with a substantial existing ledger. Never admit preexisting sources.
Check native same-file deletion after acknowledgement and explicit-off
retention, changed/replaced, hardlink/reparse and native-open failure. Inventory
skip or uncertainty must keep originals. This does not qualify ZIP/Import
deletion or another platform.

Manual Import's real preflight/consumer fixture keeps a confirmed imported
original even when the shared Watcher deletion setting is enabled. Verify the
preference remains enabled; do not extend Watcher's exact-snapshot deletion
authority to Import or ZIP.
[Original mode/continuation fixture](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#import-mode-admission-and-owned-continuation).

Use `test_watch_recovery_integration.py`, `test_qt_backend.py` and
`test_watcher_restart_native.py` for current scoped test coverage. Verify
uncertain Finish with both distinct preview images at 420×390, wrapped
unbroken IDs, no horizontal scrollbar, vertical access above fixed actions,
and no receipt confirmation based on comparison alone. Native render artifacts
are `watcher-review.png` and `watcher-review-narrow.png`. Source/seam
report PASS gives no power-loss, hung-provider, installed or deployed proof.
[Original recovery and writer acceptance](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#watcher-uncertain-head-recovery).

## Verification boundary

Central WinApp discovery owns `test_watch_queue.py` and `test_uploader_fifo.py`;
the existing database fixture exercises actual limiter admission and exact
release times. Fixtures use isolated sources and controlled clocks, including
the synthetic 22-image outage case. Ordinary feature BASIC checks source syntax
and declaration documentation; it does not execute these runtime regressions,
qualify the installed Windows application, establish production deployment,
or explain unrelated Photos 503 responses without server evidence.

The opt-in hosted `winapp-watcher-capacity` diagnostic builds synthetic journals
and isolated directories of small valid PNG files at 1,000, 5,000, 10,000 and
19,900 entries without sending network requests. It reports fixture creation
time separately from the production discovery owner's metadata scan, then
reports journal bytes, verified restore, durable publication/readback,
one-generation reconciliation, idle and publication-contended consumer head
selection, combined-benchmark Python allocation peak and optional process
working set. The scan observation does not decode image contents; fixture
creation and discovery are distinct reported durations. The historical Tk
probe counted callbacks before publication entry, while the atomic write was held,
and through readback; it also reports the longest active callback interval. The
synthetic root runs beside the real background serializer and publisher. This
measures event-loop dispatch and passive snapshot responsiveness, not full
application rendering or a GUI service-level objective.
The benchmark runs only when explicitly selected and is excluded from ordinary
discovery and baseline replay.
