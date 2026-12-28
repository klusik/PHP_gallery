<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/ADMIN_PANEL_LIFECYCLE.md
Module Type: Maintainer Guide
Purpose: Document drawer ownership, text recovery, keyboard focus and create/upload intent retention.
Responsibilities:
  - Define client integration boundaries, scoped regression evidence and remaining recovery limitations.
Author: Rudolf Klusal
-->

# Admin panel lifecycle

Author: Rudolf Klusal

The reusable Admin drawer is modal. Initial loading, ordinary gallery text
drafts
and keyboard focus share the same open intent. Server authorization, persistence
and conflict detection still belong to the Controller -> Service -> Model path.

## Ownership

`admin-side-panel.js` selects workflows, mounts prepared HTML and submits
existing
forms. `admin-panel-lifecycle.js` owns open/close generations, initial-GET
cancellation, focus and background isolation. `admin-panel-drafts.js` owns the
allowlisted text recovery state. Immutable browser limits and selectors are
documented in `admin-panel-policy.js`.

| Event | Ownership rule |
| --- | --- |
| Open A, then B | B aborts A's initial GET and increments the open generation. |
| A completes after B | A cannot replace body, heading, source URL, status or focus, even if transport ignores abort. |
| Close while loading | Close invalidates the load and pending opening animation. Its exit timer has its own generation check. |
| Close, then open C | Earlier GETs, animation frames and close timers cannot affect C. |
| A mutation completes after changing context | Its public contexts still reach the canonical coordinator; only its originating open intent may affect the drawer. |
| A mutation GET races another save | Both the open guard and the existing coordinator completion guard must accept it. |

The canonical `admin-mutation-completion.js` remains the sole owner of public
refreshes, retries, postcondition checks and mutation ordering. The new open
scope
does not cancel a submitted write. An aborted initial GET or suppressed panel
callback does not imply that a server mutation was undone.

Submission handlers capture a panel guard before awaiting and associate it with
the response through a WeakMap, preserving the canonical envelope unchanged.
Detached forms still send successful results to public synchronization; they do
not dispatch a bubbling success event into a newly mounted form.

Edit and auxiliary mutations share the multipart POST transport in
`admin-side-panel.js`. It retains form fields including CSRF, sends the
activated submitter and AJAX flag, and adds the panel flag for mounted forms.
Edit forms prefer their prepared action override. Auxiliary forms use their
rendered action. Trusted rendered actions keep their path, query and fragment
on the active installation origin, including host aliases. Cross-origin
overrides and redirects are refused. The transport returns the HTTP response
and JSON decoding outcome. The handlers classify refusals and unconfirmed
saves, update their own UI and pass confirmed mutations to the coordinator.
Standalone auxiliary submissions retain native POST behavior.

Independent modules that emit document-level mutation events must carry the
originating guard in `detail.panelOwner`, captured before their asynchronous
work:

```javascript
import {captureAdminPanelOwner} from './admin-panel-lifecycle.js?v=20260920-panel-lifecycle-v1';

const panelOwner = captureAdminPanelOwner(form.closest('[data-admin-side-panel]'));
// Perform the existing explicitly requested mutation and preserve its result.
document.dispatchEvent(new CustomEvent('php-gallery:auxiliary-mutation-success', {
    detail: {result, panelOwner, refreshPanel: true},
}));
```

The same field is supported by `php-gallery:admin-image-order-saved` and
`php-gallery:metadata-organizer-applied`. Image reordering captures the guard
before its POST, and metadata organizer captures it before the first batch/paint
yield and carries it through final completion. The guard stays outside the
canonical result and does not create a second retry/completion workflow.
A connected form/button event can infer
its originating drawer when delivered; a document event without an owner cannot
refresh whichever workflow happens to be open. Capturing the guard only after
the request finishes does not establish ownership.

## Text recovery

Allowlist only ordinary gallery create/edit `title` and `description`. Key edit
drafts by verified gallery and create drafts by opening parent. Retain the key,
two strings and non-credential revision only; never form, URL, CSRF, password,
share/API token, files or access state. Use only enabled hidden
`expected_edit_revision` or `edit_revision`. Compare exact strings, accepting up
to 128 ASCII alphanumerics or `._:-`; missing/malformed/oversized requires
review. Keep concurrency preconditions separate from secrets.

Bound per-document memory at eight drafts and 262,144 UTF-16 units combined,
without eviction or truncation. Full capacity keeps the form and requires Keep
editing or explicit discard before replacement. Reload/navigation destroys
memory; no browser storage. Show inline unsaved status and offer Keep editing,
Keep draft and continue or Discard and continue without submission. Return loads
fresh server HTML. Explicit Restore text affects only the allowlisted controls
and keeps fresh CSRF/revision; mismatched/unavailable revision requires review,
never automatic resend or stale-write bypass.

Only matching submitted text/entity/revision in a successful ordinary save
acknowledges a draft. New typing and unrelated mutations never clear it.
Validation/auth refusal retains it; reopen and deliberately restore after
reauthentication.

The complete editor's successful POST also returns top-level `edit_revision`:
a positive decimal string from the just-saved row captured under the server's
write ownership, not a subsequent refresh GET. The client advances the existing
enabled hidden revision control synchronously, before dispatching mutation
completion. This keeps the same form usable for a second explicit save while an
older editor GET is pending. It neither creates a revision field nor changes
title, description, privacy controls, CSRF fields or other server values.

Acknowledgment requires the original connected form, exact revision control,
mounted baseline, gallery identity, open generation and latest submission to
still agree. Decimal comparisons use `BigInt`, avoiding Number rounding;
missing,
malformed, equal or regressing response revisions never advance the
precondition.
Only corresponding retained draft metadata advances with it, preserving text
typed while the POST was pending. Detached, superseded or reopened forms cannot
borrow this response's revision. Another writer advancing the row after that
save
still makes the next stale POST fail: no latest/conflict row is auto-merged and
no
write is automatically retried. See
[the server concurrency contract](GALLERY_EDIT_CONCURRENCY.md).

Before and after a mutation refresh GET, dirty text is checked again. When it
exists, the drawer keeps its current form and notice; the old callback is not
queued for later replay. Public synchronization proceeds independently. To
review
fresh server fields, keep the draft, reopen the editor, then restore text
deliberately. A preserved dirty editor is not evidence that its non-text fields
or
revision reflect the latest server state; its revision may only have advanced to
the row acknowledged by its own successful save.

## Create/upload intent retention

`admin-operation-keys.js` owns the browser's non-credential create/upload intent
identity. The original enabled hidden `operation_key` must contain 64 lowercase
hexadecimal characters. The module never substitutes CSRF/session/batch
identifiers
or silently generates a missing server form key. The shared browser-only
`admin-panel-policy.js` owns 32-byte random
key generation, the explicit non-credential scalar comparison allowlist and the
1,048,576 UTF-16-code-unit comparison limit. This comparison is not a second
server fingerprint, authentication policy or persistence ledger.

The original key covers request one; each subsequent classic one-file
request gets a distinct retained random key. Replay the same ordered keys and
File objects, aggregating canonical responses and reusing the confirmed
create-with-upload target. Filenames cannot infer success. There is no classic
timer. Empty and prepared bootstrap create forward the original key; the
prepared owner retains session ID, batch indexes and exact ZIPs once server
work may begin. Bounded automatic retry applies to prepared batches only.
Explicit retry reuses their original server acknowledgements; preparation
failure before server work cleans owned packages.

Rotate only the original connected form after confirmed entire sequence.
Reject changed input; network, busy/auth, incomplete envelope, detached form
or unrelated refresh never rotates. A new deliberate submission after success
may repeat bytes under a fresh intent. Unknown work stays with the original
key/scalars/File references and inline guard, which blocks close/context and
unrelated mutation refresh until confirmation. It does not submit, display a
browser modal or merge server settings. Restoring same input is not clearing
the key and starting over.

Keep keys/scalars/multipart/auth state out of browser storage. Existing prepared
IndexedDB packages remain independent. Intent association is document-local;
reload/navigation cannot resolve unknown work, and reselecting equal bytes
does not prove original File identity. Read fresh current CSRF for each
request while excluding CSRF from comparison; reauthentication provides that
value without adding a login/refresh owner.

`tests/admin_operation_keys_browser_test.mjs` reuses the confined Chromium
runner
with `tests/fixtures/admin_operation_keys.html`. It drives actual create/classic
handlers and real prepared worker/ZIP packaging against a synthetic
payload-bound
ledger. It checks lost acknowledgments, per-chunk replay, deliberate duplicates,
current-CSRF forwarding, changed file/thumbnail refusal, incomplete envelopes,
concurrent submission suppression, detached completion and inline guard focus.
It is not SQL/HTTP authentication, physical disconnect or cross-document
recovery
evidence. Register it with `browser => true`, `timeout => 60`; the parent owns
central audit and real-server integration.

## Modal keyboard behavior

Opening immediately focuses the persistent Close control during loading, marks
background body siblings inert and observes newly inserted siblings. Loaded
content receives its first visible eligible control. Errors focus the
direct-page
recovery link. Tab/Shift+Tab use the current rendered controls, including
disabled
fieldset, hidden, inert and tabindex handling. A loading/empty body can always
fall back to Close or the dialog itself.

Window-level key handling lets title completion and destination pickers consume
their own Escape/Tab events first. An expanded legacy picker is also observed
before its target handler closes it, because that handler did not cancel Escape.
An unclaimed Escape asks the same inline draft guard used by the Close button.
The draft guard is an inline notice, not another modal or browser confirmation.

An explicitly opened nested native `<dialog>` (such as the historical SimBrief
pre-dispatch review) belongs to the drawer root instead of being appended as a
new `<body>` sibling. Otherwise background isolation makes the inputs inert and
the drawer's `focusin` guard steals their focus. Native top-layer rendering
avoids
clipping by the scrolling drawer. While this dialog is modal, native Tab and
Escape take precedence over drawer-level key handling: Escape closes the review,
not its parent drawer. When the editor is standalone the dialog may be appended
to `<body>` normally.

Accepted body replacement restores an equivalent visible control by id/name, or
chooses a meaningful current control. Closing restores the connected opener or a
visible replacement action/main landmark. Temporary landmark focusability lasts
until blur; removing tabindex immediately would discard focus in Chromium.
Previously inert background nodes retain their exact prior attribute values.
The closing drawer itself is inert during its exit animation.

## Regression and integration

`tests/admin_panel_lifecycle_browser_test.mjs` serves the production browser
modules and `tests/fixtures/admin_panel_lifecycle.html` from a confined loopback
server. It uses a fresh Chromium profile, native DevTools Tab/Shift+Tab/Escape,
real DOM focus and controlled delayed fetch results that deliberately ignore
abort.
It requires Chromium and Node 22+ native WebSocket support. It does not load
PHP,
the checkout's configuration, any database, or gallery/media data. Only its
exact
owned browser profile is deleted during cleanup.

Covered cases include reversed initial responses, close/reopen timing, dirty
context guards, explicit restore, revision review, secret-field exclusion,
failed
saves, edits during POST/GET, unrelated mutations, detached completion, repeated
dynamic saves, memory-cap refusal, nested title/picker keys, inert restoration,
removed openers and unchanged document/URL. It also exercises real reorder and
metadata-organizer emitters with delayed responses, current-owner refreshes,
opaque revision comparison, and bulk moves using an enabled hidden parent,
explicit root or legacy select. Its ordinary-editor POST stub enforces exact
revision equality. It covers synchronous revision acknowledgment before a held
GET, successful sequential saves on the original form, stale-writer refusal,
in-flight text/privacy preservation and detached/superseded acknowledgment
guards.
This fixture's responses are synthetic;
it does not prove authentication, persistence or database conflict behavior.

The fixture uses minimal layout CSS and Chromium on one host. Product-stylesheet
visual review, Firefox/WebKit, mobile/touch and screen-reader review remain
separate acceptance work. Existing disposable PHP/browser workflow tests and the
central full audit remain necessary integration evidence.

The current `scripts/audit_registry.php` declares required browser mode with
120 seconds for `admin_panel_lifecycle_browser_test.mjs`. For changed module
bytes, update the complete [revisioned import/re-export chain](../AGENTS.md)
including the `admin-side-panel.js` re-export in `admin-operations.js` and its
parent imports. Check source contracts that bind import versions. Shared direct
and re-export imports must use one revision per image-reorder, metadata
organizer, browser upload, draft and operation-key module identity.
[Original cache and fixture registration history](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/ADMIN_PANEL_LIFECYCLE.md#regression-and-integration)
retains superseded literal versions and timeout.

The bulk new-gallery move submission accepts either an enabled canonical hidden
`new_gallery_parent_id` input or the legacy select. It preserves the exact
string
value, including root `0`, and ignores disabled no-JavaScript fallback controls.
See [the bounded picker contract](GALLERY_PICKER.md). The server remains the
destination validation and mutation authority.

All new browser copy has an English `i18n` fallback. Translation catalogs should
provide these keys under `admin.side_panel`:

| Suffix | English fallback |
| --- | --- |
| `close` | Close |
| `draft_unsaved` | Unsaved title or description. Text is kept only while this page remains open. |
| `draft_capacity` | Draft memory is full. Keep editing or explicitly discard before leaving this form. |
| `draft_review` | A text draft is available. Review the current server values before restoring; the server revision has changed or cannot be verified. |
| `draft_available` | A text draft is available for this gallery. Restore it only when ready to review and save. |
| `draft_restore` | Restore text for review |
| `draft_discard` | Discard draft |
| `draft_keep_editing` | Keep editing |
| `draft_keep_continue` | Keep draft and continue |
| `draft_discard_continue` | Discard and continue |

The notice reuses `.notice` and `.button.secondary`; `.admin-panel-draft`,
`[data-admin-panel-draft]` and `[data-admin-panel-draft-action]` are the
explicit
style/test hooks. Catalog, stylesheet and entry-import integration are
independent
of the lifecycle modules' fallback behavior.

## Storage statistics inspector

Existing Database and Files metrics open a single modal outside replaceable
overview content. Overview rendering makes no inspector requests. The dialog
owns bounded history, request cancellation, keyboard and focus return. Its
controls use shared dialogs, tabs, disclosures, buttons and tables. Scoped
browser preferences retain the selected table subview, page size, sorting,
approved numeric filters, named presets, column visibility/order/width and
fullscreen. Record data and free-text filter literals are not persisted.

Database drill-down reads live estimates and the explicit table/column policy
governs record access. Stable current primary-key metadata is verified before
querying rows. Only an explicit count request performs a full count. Admitted
schemas expose structured definitions and copyable engine DDL when literal
and default checks pass. Related rows use physical constraints or the
documented gallery hierarchy. Incoming relationships are loaded on demand.

File chart totals are cached; matching lists are bounded live or indexed
views. Sources and existing thumbnail variants link to their owning gallery
or original. Physical verification and image preview are explicit operations
with confined paths and no thumbnail generation. DNG lists show candidates
because display masters are not separately indexed. Attachments use stored
gallery indexes or the central music catalog. Physical verification is
limited to the chosen indexed item.

Current-page exports use the bounded projection. Filtered CSV and JSON spool
whole records from an unbuffered query and stop at either 10,000 rows or
20 MiB, with an explicit limited-result state. Diagnostics use executed-query
observations without additional SQL. SQL timing covers the recorded PDO
execution window and does not include physical file reads, formatting or
network transfer. Full administrator authorization and CSRF are verified
independently on each request. Delegated support sessions cannot inspect.
