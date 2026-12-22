# Replay-safe create and classic upload

Project: PHP Gallery  
Author: Rudolf Klusal

## Request contract

Generated empty-create, existing upload and create-with-upload forms carry an
enabled hidden `operation_key` marked `data-admin-operation-key` (32 random
bytes as 64 lowercase hex). This is intent identity; ordinary auth and CSRF
precede claim and replay, on every request. Same actor/key/kind/payload replays
the exact completed response and IDs. A freshly authenticated session for the
same Admin may retry with current CSRF; another actor cannot obtain the result.
New key means deliberate work, with normal suffix selection and no title or
filename deduplication.

`admin_new_gallery` POST and classic `admin_upload` existing/new require keys,
including empty combined create. Upload preferences and prepared ZIP batches
retain their independent admission/replay owners. Missing/malformed key is
409 `operation_key_required` before target work, without old-client bypass.
Read the generated key with `GalleryWorkflow\Http::operationKey()`; preserve
it for retry and use a freshly rendered key for a new intent. Completed replay
rechecks gallery, parent and uploaded image ownership. Missing/relocated
results refuse rather than recreate or substitute by title.

## Ownership and durable lifecycle

Controllers normalize, enforce auth/CSRF, prepare views and own HTTP reason
mapping. `admin_operation_keys` service owns semantic fingerprint, admission,
safe result and reconciliation; only its model uses ledger SQL/advisory locks.
Controllers require the service, which loads model, inspector and central
constants without another top-level runtime root.

Migration `202609200003_admin_operation_keys.php` adds InnoDB uniqueness on
`(actor_id, key_hash)`. Verify table, required columns and named PRIMARY, then
freshly read exact database index definition: actor_id followed by key_hash,
sequence 1/2, NON_UNIQUE 0 and SUB_PART null for both. Read at most three rows
(including wider-index lookahead). Unrelated, reordered, prefixed, nonunique
or wider definition is unavailable; incomplete metadata/query failure is
unknown. Both refuse as `operation_storage_unavailable` before lock/claim.
Keep generic inspector semantics. Never bootstrap/repair from requests or
expose native errors/definitions. Privileged concurrent DDL still requires
normal coordinated maintenance.

One non-waiting connection lock serializes each database/actor/key. Atomic
insert
preserves any previous claim without overwriting it. Pending is durably
committed
before target work; claims and completion must not join a target transaction.
Target operations may use their own transactions while the advisory lock
remains.

| Retained state | Retry behavior |
| --- | --- |
| No row, lock acquired | Insert an owned pending claim and execute once. |
| Another connection owns the key | Refuse operation_pending; do no target work. |
| Completed, same binding | Revalidate references; return the original stored envelope. |
| Same key, different operation/payload | Refuse operation_payload_conflict. |
| Old pending or needs_reconciliation | Refuse; never reclaim or execute replacement work. |

Create, classic upload and combined create/upload have distinct operation kinds.
Fingerprints include normalized creation fields and parent, existing-upload
target, thumbnail choice and accepted file sequence. Each file contributes its
submitted name, actual size and streamed SHA-256 digest. Temporary paths, client
size claims, CSRF, credentials, sessions, source-page URLs and presentation-only
flags are excluded. Only the final hash is stored, not plaintext input or a
recoverable multipart body.

Completion is projected, validated and durably stored before JSON output or the
no-JavaScript redirect. Both initial output and replay use that same value:
the canonical ok/message/mutation/panel/contexts/fallback envelope plus bounded
identities, URLs and counts. Raw processing events and native errors are
replaced
by safe typed diagnostics and compatible translated summaries, not silently
removed from the first response. Credential-shaped fields and unrecognized URL
parameters are
rejected. Canonical query-mode public_path URLs are supported. A posted source
URL
contributes only bounded positive gallery_page/photo_page values or an approved
clean pagination suffix of that exact canonical gallery, never an arbitrary
path.
Mutation responses are private and no-store.

Immutable ADMIN_OPERATION_* limits live in app/policy_constants.php: 32 bytes of
key entropy, 256 files per classic operation, 1 MiB fingerprint serialization
and
256 KiB durable response JSON. These are not upload-size or image-decode
settings.

Classic upload holds the global gallery writer lease from before creation/file
mutation through ingestion, optional thumbnails and ledger completion. Combined
upload verifies ingestion and thumbnail metadata prerequisites before creation.
The three service facades store_uploaded_gallery_images(),
store_uploaded_gallery_cover() and store_uploaded_gallery_branding_asset() also
take reentrant leases for other callers, holding them through their complete
scan/sidecar/persistence bodies. Their _owned functions are internal, not
alternate
entry points. Parent-owned creation wrappers take nested leases. Completed
replay
takes no mutation lease.
Every upload storage body reloads its gallery with find_gallery(id, true) under
the lease. The classic controller also replaces its pre-claim cached row after
acquiring ownership, before using mutable paths or preparing result metadata.

### Partial-success feedback

The canonical upload_diagnostics list carries closed codes scan_failed,
thumbnail_failed, rename_warning and rename_failed, with count, filenames and
filenames_omitted. Filename lists contain at most 32 UTF-8 image basenames of at
most 255 bytes; path/URL/control-bearing entries are withheld and counted.
The ordinary filenames result is similarly validated, up to 256 names, with an
explicit filenames_omitted count. Numeric diagnostic counters are capped at
1,000,000. These bounds are centrally owned ADMIN_OPERATION_* constants.

Existing classic UI consumers retain their shapes:

- scan_failed_filenames and thumbnail_failed_filenames contain safe names.
- rename_warnings, rename_failures and thumbnail_errors are string arrays
  containing generated translated summaries, never original exception text.
- upload_events contains at most seven generated summary/issue events with
  code, count, filenames and message. The existing progress log can display
  message without new JavaScript wiring. Raw elapsed times, context and native
  event messages are not copied.

All seven diagnostic messages have EN/CS/DE/SV translations. First delivery and
replay carry identical stored diagnostics, including the original language;
replay does not regenerate translations. Older completed rows retain exactly
what was originally stored: missing historic diagnostics cannot be
reconstructed.

## Interrupted operations and retention

There is no automatic expiry, deletion, retry timer, lease stealing, or
transition
from pending back to new. Deleting a completed row would allow an old key to run
again, so ordinary cleanup must not remove these rows. Pending/ambiguous rows
are
retained indefinitely until explicitly investigated. This version has no pruning
job or web reconciliation UI; the operator CLI below supplies counts and
actions.

An exception after admission marks needs_reconciliation when possible. If that
update cannot be acknowledged, the earlier durable pending row still blocks
replacement execution. If completion committed but its acknowledgement was lost,
failure handling never overwrites completed; a later retry can recover its
result.

This is replay protection, not an atomic filesystem/database transaction or a
physical create/upload journal. Interrupted ingestion may leave files/rows
without enough evidence to reconstruct success. The image-move journal remains
separately owned and must not be used to infer upload completion. This ledger
never deletes originals or guesses success from similar names or elapsed time.

Explicit recovery requires:

1. Preserve the original key, actor and row, and verify the worker has stopped.
2. Establish the original effects using trustworthy independent catalog,
   filesystem and diagnostic evidence. Check exact IDs, bytes, parent ownership,
   sidecars, derivatives and partial work. Take the usual verified backup before
   separately authorized corrective maintenance.
3. Only after establishing the exact successful result, a trusted maintenance
   caller may invoke admin_operation_reconcile_completed(actorId, key,
   payloadHash, response). This unrouted service verifies binding and
   references,
   excludes a live worker and attaches a bounded original canonical response.
   It never reruns work. The caller must prove physical completion; a hash-only
   ledger cannot establish it.
4. Leave the row blocked if evidence is insufficient. There is no clear-key-and-
   retry shortcut. Use a fresh key only for a consciously separate intent after
   resolving the prior outcome.

Services expose domain reasons, not HTTP fields. The controller maps invalid
payload to 422, unavailable storage/unknown outcome to 503, and required key,
pending, changed payload, reconciliation and unavailable original result to 409.
All eight admin.operation.* reasons are translated in EN/CS/DE/SV JSON catalogs.
Native database exceptions and credential data must not appear in them.

### Operator CLI

Run these commands only from the intended installation, using its normal trusted
maintenance account. Help does not load configuration. Listing and inspection
are
read-only; they do not apply migrations or repair missing storage.

~~~text
php scripts/reconcile_admin_operations.php --help
php scripts/reconcile_admin_operations.php --list
php scripts/reconcile_admin_operations.php --list --after=ACTOR:KEY_HASH
php scripts/reconcile_admin_operations.php --inspect=ACTOR:KEY_HASH
php scripts/reconcile_admin_operations.php --inspect-linked-create < /private/linked-create-evidence.json
~~~

The linked-create inspection reads bounded private JSON from standard input,
not command arguments. Use a permission-restricted file outside the web root,
containing exactly `actor_id` (integer), `issuer`, `operation_key`, `title`
and `parent_id` (integer or null) from the original intent. Do not paste it
into a command line, logs or a ticket. The command derives the normal
issuer-bound key and semantic fingerprint and returns only `matched` and the
observed ledger `state`; absent or mismatched evidence returns unknown. Even a
matched completed state is not a current gallery receipt. This read-only check
neither establishes that a worker stopped nor authorizes retry, replacement,
file deletion or any reconciliation mutation.
The input must be compact canonical UTF-8 JSON as emitted by PHP
`json_encode` with `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`;
duplicate or escaped object keys and other encodings are refused. The existing
application bootstrap may update its updater runtime bookkeeping; the ledger
inspection itself is read-only.
Outer whitespace is accepted; whitespace within the encoded object is not.

The list returns exact pending, needs_reconciliation and unknown counts, up to
50 metadata rows and next_cursor. Pass a returned cursor unchanged to inspect
later pages. Inspection identifies the actor, key_hash, payload_hash, operation,
state and timestamps. It does not reveal the worker ownership hash, request
payload, credentials, original response body or paths. These operation/payload
digests are correlation identifiers, not authentication credentials.

After independently proving the original effects, prepare a private UTF-8 JSON
evidence file outside the web root. Its only top-level keys are actor_id
(integer),
key_hash, payload_hash and response. Copy both 64-character hashes and the actor
from inspection. Prefer an independently retained original canonical success
receipt as response. If no receipt exists, an operator must establish and
construct the exact result; neither the CLI nor a matching title proves success.

For illustration, a verified empty-gallery creation receipt has this shape.
Replace every illustrative ID, hash, URL and postcondition with verified
original
values. Placeholder hashes deliberately fail validation.

~~~json
{
  "actor_id": 12,
  "key_hash": "REPLACE_WITH_INSPECTED_64_CHARACTER_KEY_HASH",
  "payload_hash": "REPLACE_WITH_INSPECTED_64_CHARACTER_PAYLOAD_HASH",
  "response": {
    "ok": true,
    "message": "Original gallery creation independently verified.",
    "mutation": {"type": "gallery.create", "entity": "gallery", "action": "create", "entity_ids": [321]},
    "panel": {"workflow": "gallery-edit", "refresh_url": "/index.php?page=admin_edit_gallery&id=321", "keep_open": true},
    "contexts": [{
      "type": "gallery_index",
      "gallery_id": null,
      "render_url": "/index.php?page=home",
      "render_mode": "preserve_view",
      "postcondition": {"type": "gallery_membership", "gallery_id": 321, "parent_gallery_id": 0, "present": true, "count": 8}
    }],
    "fallback": {"redirect_url": "/index.php?page=admin_edit_gallery&id=321&created=1"},
    "gallery_id": 321,
    "parent_gallery_id": 0,
    "gallery_url": "/index.php?page=gallery&public_path=verified-gallery"
  }
}
~~~

Upload receipts additionally need the verified image_ids and original upload
counters/filenames. Classic upload uses mutation type image.upload with image
entity IDs; combined creation/upload uses gallery.create_with_upload with the
original gallery ID. Preserve the original affected contexts, panel and
fallback.
Use the shapes produced by app/helpers_mutation.php; do not invent identities,
inflate counts, mark partially completed physical work successful, or put SQL,
native exception messages, credentials or source-system paths in the evidence.

~~~text
php scripts/reconcile_admin_operations.php --complete="/private/verified-operation.json"
php scripts/reconcile_admin_operations.php --complete="/private/verified-operation.json" --apply
php scripts/reconcile_admin_operations.php --inspect=ACTOR:KEY_HASH
~~~

The first command is a dry-run: validated_only means the document, retained
binding and current references passed checks, not that physical completion was
proved. After independent verification, --apply changes only the selected
pending/needs_reconciliation row to completed and stores its safe response.
Both paths refuse an active key owner, changed fingerprint or invalid result.
The CLI prints status and stable result IDs, not the response body. Repeated
apply
refuses instead of overwriting completed; inspect its state after an uncertain
acknowledgement. A retained browser key can then replay the original result
after
normal authentication/CSRF checks. No command creates, uploads, deletes rows,
expires keys, rolls back files or automatically retries work.

The reusable admin_operation_pending_report() service is available for a future
Admin health adapter, but this slice does not wire a dashboard query. Counts are
currently requested only by explicit operator inspection.

## Browser and form integration

[Drawer intent retention](ADMIN_PANEL_LIFECYCLE.md#createupload-intent-retention)
owns `admin-operation-keys.js`, original form/File retention, first and later
chunk keys, confirmed rotation, fresh CSRF and prepared-batch boundaries.
Native POST and `new FormData(form)` carry the key. Preserve it in custom
multipart reconstruction, including create before prepared upload. Prepared
ZIP session/batch IDs remain independent.

Unknown requests block replacement work and key rotation. Retained exact
intent is separate from text drafts and does not add login/CSRF refresh or
cross-document recovery. Native replay restores the original success redirect.
Failure keeps a valid key, without full text/file recovery. Use the same
semantic fields/files. A fresh form never resolves a prior unknown operation.
[Original import and pending browser evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/ADMIN_OPERATION_KEYS.md#browser-and-form-integration)
records the earlier integration checkpoint.

Create views consume parent_picker_html prepared by the discovery controller
using render_gallery_parent_picker(prefillParentId). They call no picker service
and no longer build full-catalog parent selects. Existing create form-model
construction does not materialize a gallery catalog for this purpose.

## Verification and parent registration

tests/admin_operation_keys_test.php runs real controllers, service and model
against isolated SQL/auth/domain seams. It covers mandatory keys, current
auth/CSRF, actor/payload binding, original responses, deliberate duplicates,
temporary-path-independent hashes, changed bytes, combined preflight, writer
lifetime, missing/unknown schema, interrupted work, lost acknowledgement and
explicit reconciliation. It renders actual no-JavaScript create fields and
checks the bounded picker. This is not real database crash/concurrency evidence.

tests/upload_writer_ownership_test.php runs all three real upload facades and
their lock model with missing-gallery/isolated SQL seams. It checks entry
exclusion, failure release and reentrant ownership, not successful
cover/branding
replacement.

tests/admin_operation_keys_http_test.php uses the strictly owned disposable
workflow runner. It checks actual rendered keys, authenticated create/classic/
combined HTTP replay, durable JSON, reauthentication, original hashes,
deliberate
duplicates, another database connection owning the operation/global writer lock,
old pending retention and no-JavaScript redirect replay. It does not inject TCP
disconnects, kill an uploading worker, or prove simultaneous mutating workers.
Without the explicit fixture it reports SKIP (BLOCKED when required), not PASS.

tests/admin_operation_diagnostics_test.php verifies preserved legacy UI shapes,
safe filenames and omissions, four-language message registration, rejection of
raw diagnostics and identical replay after a language change.
tests/admin_operation_maintenance_test.php verifies model-backed bounded
listing,
counts, cursor inspection, evidence bounds, dry-run, explicit apply, worker
exclusion and indefinite retention with isolated SQL seams.
tests/admin_operation_primary_key_test.php exercises the real bounded model read
and service admission against independent named-object/definition fixtures. It
covers integer/string metadata, missing/unknown inspection, unrelated/reordered/
prefixed/nonunique/extra-column PRIMARY definitions and fresh reinspection after
a cached named-index observation. Refusals must attempt neither locks nor
claims.
This is not a real MySQL malformed-table fixture or concurrent DDL experiment.

Ordinary PHP discovery owns all six cases. `scripts/audit_registry.php` already
registers the HTTP fixture with a 180-second timeout. The side-panel create
fixture submits a real key and checks exact replay. Node create-server checks
claim/replay/durable-completion order and detached-panel guard.

[Original isolated, CLI-help and quick4 evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/ADMIN_OPERATION_KEYS.md#verification-and-parent-registration)
retains scope, SKIP and outstanding integration at that checkpoint. Evaluate
current exact-source browser, disposable HTTP and configured CLI dry-run/apply
separately. Keep central audit, migration and manifest ownership.
