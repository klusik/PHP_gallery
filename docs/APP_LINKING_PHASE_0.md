<a id="browser-approved-client-linking-phase-0-inventory"></a>

# Browser-approved client linking

<a id="completion-milestones-2026-11-05"></a>

## Upload, creation and visibility

Review, creation handoff and visibility changes each keep their own
authorization, identity and recovery. Use the actual installed capability
and [native verification](#native-linking-and-photos-acceptance).
[Exact original scoped evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#completion-milestones-2026-11-05).

<a id="current-m2-unknown-upload-review"></a>

### Unknown upload review

For one current unknown upload, inspect the gallery and original source before
review. The optional server hash probe observes matching bytes only; it does not
confirm registration or prove absence. The explicit review prompt defaults to
No. Review preserves the uncertainty marker, original file and ZIP, and the
same source path or bytes remain blocked after restart. Other eligible sources
can continue. Review never resends or deletes the unknown source.

Current Watcher recovery keeps the original target binding when its grant
expires or the app restarts. Explicit local closure preserves queued sources
and unknown-transfer markers. The v2 target lock retains the older
compatibility fence and can reopen only with its matching native file lock.
V1 markers still require inspection. The older test names and outcomes in the
evidence tables describe their original candidate; a released client lock
cannot establish the result of an in-flight server operation.

Supported linked profile topology is a single ordinary directory on a fixed
local Windows drive with compatible WinApp processes. Admission refuses
redirected ancestors, UNC and non-fixed drives; older clients must be closed
before using the same profile. Native file/credential and lease checks are
cooperative, and this path check observes the profile at admission time.

Keep the frozen synthetic `tests/fixtures/pgu_legacy_wire_contract.json`
sequence for mixed legacy clients/servers. Preserve inventory, real multipart
upload, scanning, thumbnail and exact original verification.
[Original mixed-version evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#current-m2-unknown-upload-review).

<a id="current-m3-creation-handoff"></a>

### Gallery creation handoff

A lost creation reply preserves the original intent and requires exact status
receipt. An unstarted request resumes only explicitly with the same key.
The shortcut requires target readiness and the current receipt lease. Saved
key and receipt remain independent of target publication. Installed click-through
is separate from [exact fixture evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#current-m3-creation-handoff).

<a id="current-m4-visibility-recovery"></a>

### Visibility authorization and recovery

The client offers visibility only when the server advertises it. Each change
requires explicit browser approval and fresh confirmation before applying.
A stale revision or scheduled publication conflict refreshes read-only
without mutation replay.

Its v2 marker
binds the original edit revision, unchanged gallery columns and the exact
original, private and target sidecar hashes. The default operator command
`php scripts/inspect_gallery_visibility.php --gallery=ID` is read-only and
returns a review fingerprint only when the current row and sidecar evidence
match. An explicit
`php scripts/inspect_gallery_visibility.php --gallery=ID --reconcile=FINGERPRINT`
may repair only the sidecar selected by that exact current fingerprint; it
retires the marker only after synchronized replacement and readback. Recovery
does not update the database row or its edit revision. Historical v1 markers
remain inspectable but cannot be reconciled automatically. No schema migration
or change to the legacy `pgu_` path is involved.

Verify public/private/unpublished, fresh GET, password/unlisted/NSFW
preservation, stale revision, scheduled conflicts and interruption before and
after commit. [Original exact visibility fixture](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#current-m4-visibility-recovery)
does not qualify installed GUI, MariaDB or deployed use.

Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
Author: Rudolf Klusal
Tracking issue: https://github.com/klusik/PHP_gallery/issues/345

## Status and scope

<a id="current-m1-implementation-state"></a>

### Browser approval and initial connection

Version-1 discovery verifies the exact trusted issuer, independent crypto
secret, full core schema and readiness of optional capability owners. If core
linking is not ready it returns `available: false`; unknown optional storage
hides only that operation. The existing gallery-scoped `pgu_` path remains
independent. The native client POSTs to the exact discovered issuer and receives
`handoff_version: 1`, a random short-lived 128-bit non-authorizing Base32
`request_handle`, and the exact issuer's
`index.php?page=app_linking_start&request_handle=...` URL, with a 300-second
expiry. This reuses existing hashed claim/PKCE storage and adds no migration.

The browser saves the handle in session state and redirects to the fixed start
route without the query before ordinary Admin login. After login, a CSRF
protected request binds the handle to the current session and shows explicit
consent for the exact scope and expiry policy. The bearer lasts up to 15
minutes. Compatible normal links request rolling consent, with a seven-day
window. The separate legacy offline option retains its 30-day absolute and
seven-day idle limits. Only Approve issues a one-use code; Cancel returns
a denial to the native listener. A current session may redisplay the same
consent; duplicate, mismatched, cross-account, expired or replayed handles
fail. The handle alone
never authorizes or provides credentials. The client verifies discovery, opens
the browser, validates issuer/state/callback, and exchanges the existing code.
Listing consent is visible and selected by default; clear it for identity-only
access. A listing-capable connection loads its first page without selecting a
destination. Request handles can appear in the initial access log; responses
use no-store and no-referrer. Access and refresh tokens stay out of URLs.

Installed Windows and deployment need separate verification. The
[exact consent/loopback/HTTPS evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#current-m1-implementation-state)
retains its browser trust and owner-waiver scope.

### Discovery route contract

The public canonical query route is
`<installation-base>/index.php?page=app_linking_discovery` and requires no
rewrite rules or Admin session. GET returns version-1 JSON with the current
availability decision; HEAD returns matching representation headers without a
body. Other methods
receive 405 and `Allow: GET, HEAD`. Responses use
`Content-Type: application/json; charset=utf-8`, `Cache-Control: no-store`,
and `X-Content-Type-Options: nosniff`. There is no clean-URL requirement.

The response never includes credentials, identities, gallery lists, internal
feature settings or database configuration. Availability requires the
verified exact issuer, independent linking secret, complete core schema and
ready optional capability owners. Unknown optional storage hides only its
operation. The gallery-scoped `pgu_` upload credentials and POST upload
semantics are unchanged. Discovery is not authentication.

The ordinary runtime dispatcher owns route selection; the public HTTP controller
owns the response. The normal generated runtime plan is required, and the
route does not initiate visitor maintenance. Real deployment and exact-candidate
qualification remain separate from source and fixture coverage.

## Existing owners to inspect

| Concern | Existing source or contract |
| --- | --- |
| Browser Admin authentication and CSRF | `app/controllers/admin_auth.php` |
| Existing gallery-scoped upload authentication | `app/controllers/upload_automation.php` |
| Upload-token persistence | `app/models/upload_automation.php` |
| Existing token schema | `database/migrations/202605160001_upload_automation_tokens.php` |
| Gallery-creation safety | `app/services/gallery_creation_safety.php` |
| WinApp legacy configuration | `winapp/uploader/config.py` |
| WinApp integration and UX | `winapp/README.md`, `winapp/AGENTS.md` |
| Schema/migration readiness | `docs/AGENT_SCHEMA_POLICY.md`, `DATABASE.md` |
| UI design | `docs/ADMIN_DESIGN.md` |
| Compatibility | `docs/COMPATIBILITY_LIFECYCLE.md` |

These are entry points, not proof that they are the complete domain ownership
chain. Inspect callers, services, models, dispatch, current auth identity and
the upload transport before selecting extension points.

<a id="boundaries-for-the-next-implementation-increment"></a>
<a id="next-review-checkpoint"></a>
<a id="phase-0-handoff"></a>
<a id="phase-01-verified-server-discovery-design-checkpoint-2026-11-03"></a>
<a id="source-level-ownership-findings"></a>
<a id="earlier-security-design-notes"></a>
<a id="decision-and-implementation-gate"></a>
<a id="phase-02-runtime-preparation-blocker-2026-11-03"></a>
<a id="phase-02-implementation-after-preparation-approval"></a>
<a id="proposed-next-linking-increment-security-design-only"></a>
<a id="proposed-client-and-callback-registration"></a>
<a id="consent-scope-and-code-exchange"></a>

[Original design evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#boundaries-for-the-next-implementation-increment).

### Implementation and verification gates

Qualify exact prepared source with disposable database concurrency and HTTP, root and mounted installs, supported loopback families, wrong issuer/state/PKCE, invalid redirect and expired/replayed codes, simultaneous exchange, rollback/lost reply, CSRF, cancellation/session/account/support boundaries, schema refusal, scope/role/revocation, leakage and legacy uploads. Verify native Windows callback/storage and consent on desktop and narrow separately. Authorization and CI follow installed policy. [Original checkpoint](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/APP_LINKING_PHASE_0.md#implementation-and-verification-gates).

<a id="authorization-start-redirect-confidentiality-review"></a>

## Browser handoff trust boundary

Cross-origin redirects can forward a fragment or a POST body before application control. A preflight does not close the race. Redirect refusal does not establish trusted TLS terminator, browser/worker or request-body logging behavior. The implemented handle flow below supersedes exploratory transports. [Original checkpoint](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/APP_LINKING_PHASE_0.md#authorization-start-redirect-confidentiality-review).

<a id="pairing-code-candidate-under-review"></a>

[Earlier pairing-code design](https://github.com/klusik/PHP_gallery/blob/b602cee01d2b0057641f25db076913c7e029ca86/docs/APP_LINKING_PHASE_0.md#pairing-code-candidate-under-review).

<a id="experimental-linking-implementation-and-operating-prerequisites"></a>

### Linking protocol and operating prerequisites

Discovery reports current installation readiness for identity, gallery listing,
delegated uploads and opt-in client refresh. Watcher and Import integration
requires the prepared runtime, admitted configuration and applicable platform
qualification. Scoped test evidence does not authorize deployment or changing
capability gates.
The independent scope-capacity migration expands the four linking scope
columns to 255 binary bytes without rewriting grants. Existing short-scope
checks accept either verified width during migration; the separate wide-ready
check requires all four columns and does not grant any new scope. Interrupted
DDL can be replayed, but older runtime code requiring exactly 64 bytes may
refuse widened storage. Actual database upgrade and downgrade coverage remains
unqualified.
The callback limits each metadata-lock wait to at most five seconds, preserves
any stricter existing value and verifies restoration when it reduces the
session timeout. It cannot bound total DDL time.
Its advisory lease ends before the migration runner records the version, so
it does not itself serialize competing checkpoint writers.
The earlier fragment-based start proposal is superseded; this flow does not
claim RFC 9126 interoperability.

The client pushes the request without following redirects. Remote galleries
use verified HTTPS. An installation saved as literal `http://localhost` can
issue temporary and rolling access on direct loopback. PHP checks both socket endpoints,
the exact configured port and mount, and the absence of forwarding headers.
The native HTTP transport connects only to numeric loopback addresses
returned for `localhost`. This uses the browser's special-use localhost
name and keeps the issuer scheme in the existing exact binding.
[RFC 6761, section 6.3](https://www.rfc-editor.org/rfc/rfc6761.html#section-6.3).
Legacy offline consent requires HTTPS. Rolling access also works for the
verified direct localhost issuer. A macOS restart can still reuse an
unexpired temporary bearer for the exact issuer.
The system browser receives a short-lived handle, which the start endpoint
stores in the session before redirecting to a clean URL. After ordinary Admin
login the browser binds the handle automatically and shows the requested access
for explicit approval or denial. Browser
claim, consent and revocation use CSRF-protected same-origin `fetch` with
redirect refusal. They explicitly use the site root as the referrer, so
Firefox sends the exact Origin and omits the page path and query from Referer.
The linking document keeps `Referrer-Policy: no-referrer` for navigation,
including the loopback return.
The server consumes the attempt once, binds
it to the session and Admin. The controller owns the active session, CSRF check
and pending claim ID; the service receives the verified identity explicitly and
the model retains atomic claim/consumption. This requires the session handler's
exclusive request lock. A same-origin browser response carries the
approved code or denial, `state` and `iss` for navigation to the exact
registered loopback callback, without an HTTP 3xx. The client checks the
issuer and state and exchanges an approved code with PKCE S256. On macOS,
an identity-verified temporary listing bearer may be saved in the user's
Keychain up to its original 15-minute deadline. Before publishing a restored
session, the client checks the exact issuer, approved scope and Admin ID
against the server. Revocation or expiry requires fresh approval. Rolling access requires explicit approval of the exact
`rolling_access offline_access` bundle. Older servers use temporary access. The identity scope leaves
uploads to their separate grant or existing `pgu_` key.
The distinct `link:identity galleries:list` scope explicitly authorizes a
bounded list of all galleries visible to an ordinary Admin, including private
and unpublished galleries. It provides IDs, parent IDs and titles, not disk
paths or mutation authority. Each page rechecks the active bearer, issuer,
grant, scope and current role in the same database read. A previously issued
identity-only grant gains no listing access.

An optional `galleries:tree-v1` discovery capability uses that same authority
on GET `app_linking_galleries&tree=1`, with an optional lowercase SHA-256
`revision` query value. It is exclusive of the page cursor and search POST.
The exact complete envelope is
`{version:1,revision,unchanged:false,galleries:[{id,parent_id,title}]}`;
the exact unchanged envelope is `{version:1,revision,unchanged:true}`.
Both are private no-store JSON. One authorized SQL statement reads at most
10,001 rows, including lookahead; a complete tree permits at most 10,000 rows
and 4 MiB of encoded response. Overflow returns 503
`temporarily_unavailable`, never a truncated complete result. The digest
includes version, issuer, verified account, exact approved scope and ordered
identities; it is not a grant. Current grant/account/scope is checked again
before either reply. Revision comparison saves transfer, not the current
server-side catalogue read. The full-tree byte bound applies even when a
known revision could otherwise produce a small unchanged reply. Missing
capability, unsupported mode or unavailable optional data leaves the original
50-row listing protocol available without a new scope or migration.
The client requests this mode only after negotiating its exact capability.
A local last-complete snapshot provides display/navigation metadata while
fresh data loads; IDs do not authorize media or mutations. The snapshot is
bound to verified issuer, account and exact scope, validated and protected
with user-scoped Windows DPAPI or private POSIX ownership. Complete writes are
serialized and atomic off Tk. Invalid optional replies retain that snapshot
and fall back to ordinary pages; only a complete fresh result can remove old
rows. Authentication failure, cancellation and throttling stop the request.
An unchanged response must match the exact saved revision. Existing version-1
tree expansion preferences remain readable; version 2 also stores the last
explicit freshly confirmed gallery selection for that account.

When discovery offers `galleries:search`, the basic native link requests the
search bundle with or without upload access. If discovery also advertises
`rolling_access`, the bundle includes the rolling suffix. The same consent
discloses metadata search, including private and unpublished galleries.
The picker sends its expression and continuation ID in a bounded form POST
to `app_linking_galleries`. Queries use the public parser and rank names
including one-edit title matches ahead of descriptions and gallery tags.
Results contain only gallery IDs, parent IDs, titles, depth and up to four
ancestor titles. The server rechecks live authority in the catalog query.
The search cap is 10,000 galleries, with an explicit limited reply above that
size. Existing GET clients and basic grants keep paginated listing.

A gallery selection alone is only
a local preference; the distinct `gallery:upload` scope explicitly permits
upload to all ordinary Admin galleries, including private and unpublished
galleries. The server resolves the selected physical target and rechecks live
authority before mutation. The linked Watcher and Import paths exist in source,
but linked upload target selection is temporarily disabled until safe mode
restoration after restart is integrated and qualified. Listing, details,
gallery creation and receipt acknowledgement remain available; the legacy
`pgu_` upload workflow remains separate. The guard does not affect an older or
already running process. Runtime and cross-version behavior remain unqualified.
For a delegated upload, the server confirms a newly inserted image row for each
original, verifies its final gallery path and observed file identity after any
automatic rename, and rechecks the live feature and grant before returning
success. Missing or ambiguous evidence returns a generic unavailable response;
the original may already exist on disk and must not be replayed automatically.
The client accepts one uploaded original only with one positive image ID and
the exact `upload_evidence: fresh_insert_v1` acknowledgement. An older linked
server cannot provide this evidence; a reply after sending remains unresolved
and must not trigger an automatic retry. This marker is a server assertion,
not a separate cryptographic proof.
These observations do not exclude unrelated filesystem writers or guarantee
durability. Revocation or expiry after the initial check can occur after a
file has been stored; a later refusal does not roll the file back. The legacy
`pgu_` path and its response remain unchanged.
The separately requested and consented `gallery:read` permission adds a
selected-gallery detail request to the identity and listing bundle. Upload
and `offline_access` remain separate choices. Its bounded response contains
only ID, title, revision and the stored visibility, access mode and listing
mode. These are explicit stored values, not effective inherited access; no
filesystem path is returned. Old grants gain no read permission, and an older
server may not support the request. The client reports unsupported or
unavailable without automatically downgrading and leaves the legacy `pgu_`
path available. The detail query checks the live grant, issuer, scope, token,
expiry and Admin role while reading. A read already past that check can finish
after a concurrent revocation; revocation cannot retract an in-flight result.
Real Windows, deployed HTTPS and database execution remain unqualified.
The four exact read bundles are:

- `link:identity galleries:list gallery:read`
- `link:identity galleries:list gallery:read gallery:upload`
- `link:identity galleries:list gallery:read offline_access`
- `link:identity galleries:list gallery:read gallery:upload offline_access`

Claim codes, callback values, verifier, cookies, access tokens and request
bodies must not be logged or included in URLs except for the specified
one-time loopback callback. A lost response is ambiguous and must not cause
blind replay; begin a fresh attempt.

The four exact basic rolling bundles combine gallery listing with optional
search and upload, followed by `rolling_access offline_access`. Their four
presentation counterparts insert `media:read presentation:read` immediately
before the renewal suffix. Discovery advertises `presentation:rolling` only
on verified rolling transport with current wide scope, refresh, and
presentation storage. That marker is a discovery capability. The browser
shows the exact presentation permission before consent, and renewal preserves
the approved bundle. Previously issued links keep their original scope. When
secure storage is unavailable, a new link can use temporary presentation on a
server advertising the marker if the link does not also request search.
On successful
authenticated use or rotation, both existing family deadlines advance to
seven days from that use. The active refresh token inherits those deadlines.
Legacy `offline_access` bundles retain the 30-day absolute limit and
seven-day inactivity limit. Rotation updates the hashes transactionally and
revokes the family and grant when a retained consumed hash is replayed.
Rolling families can prune consumed hashes after seven days, when the
consumed credential would already have expired. The family retains a
maximum of 4,096 hashes. Legacy families retain all hashes until deletion.
WinApp saves the approved refresh credential in Windows Credential Manager
or macOS Keychain. The local binding keeps the non-secret issuer, account ID
and exact scope. Startup can attempt the same saved link. A
cross-process lock and durable pending fence cover one refresh, live identity
validation and verified replacement storage. A definitive expired or revoked
rolling-refresh rejection from the same verified issuer discards the affected
saved credential. An explicit Link action can then start the normal browser
approval flow. Startup leaves approval to the user. An uncertain outcome or
storage failure blocks reuse and requires review. Explicit local forget removes the
saved credential and binding without revoking the server grant; the active
session may remain valid. Server-side revocation remains available separately.
Rolling links keep one saved binding per exact issuer. The legacy Windows
HTTPS option keeps one shared binding. Resolve outstanding work and forget
the local binding before replacing a saved account for the same issuer.
Review or revoke the previous server grant separately.
Neither the Windows integration nor its recovery after crash or power loss has
been qualified on real Windows; source support does not establish durability or
production readiness.

The linked Watcher and Import source capture the exact issuer, Admin and
gallery, keep separate local history, and use a target-specific exclusive lock.
An uncertainty marker is persisted before sending; an ambiguous outcome keeps
the source and must not be automatically retried or deleted. A stale lock is
never stolen automatically. After
closing all uploaders, reviewing the gallery and sources, and preserving the
recovery JSON, a user may manually remove the specific stale lock. Correct local
filesystem exclusivity is assumed; network filesystems and sudden power loss
are not qualified. Linked flight data stays local and does not implicitly send
AI work or PDFs through a saved legacy key.

Routine delegated inventory uses the database checksum only to select indexed
originals. A positive match is returned only after the current authorized
gallery and both database leases are rechecked and each selected direct regular
file is opened and hashed with stable observed identity and the requested
size. The existing response fields and `matched_by` value remain unchanged;
`inventory_evidence: "verified_file_v1"` identifies the new response. A missing,
changed, redirected, inaccessible or over-budget indexed original makes the
entire request return HTTP 503 `inventory_unknown`. An empty checksum index
still returns an empty inventory; it is unindexed, not proof of file absence.
The `pgu_` inventory path is unchanged.

The indexed lookup is direct-only: rows with a slash in `relative_path` are
not candidates, even if a nested original exists in the gallery tree. Such a
row may therefore remain unindexed for this response and a fresh upload can
create another copy. An anomalous selected path containing a backslash, or a
selected symbolic link or multiply linked file, cannot be verified and returns
`inventory_unknown`. The database selects one representative per checksum; an
unverifiable representative remains unknown even if another copy may exist.
This is not complete deduplication of nested or unusual filesystem layouts.

One delegated response verifies at most 8 distinct positive matches, at most
64 MiB per file and 128 MiB in total, with a two-second monotonic budget checked
between filesystem calls. An operating-system call can block beyond that
budget. The linked client batches requests and rechecks each source before a
skip. These checks describe observed bytes, not a permanent guarantee against
unrelated filesystem writers or power loss. The database fingerprint does not
establish that an original file is unchanged.

The experimental delegated inventory accepts `deep_check: true` for exactly one
candidate and returns `action: "recovery"` and `result: "present"` or
`"unknown"`, without a server filename or filesystem path. The service scans
only bounded direct regular image files under the authorized gallery, holds the
existing gallery and global writer leases and rechecks the current feature,
bearer, role, issuer, scope and target. It refuses symlinks and compares file
identity and metadata around the read. `present` means that matching SHA-256
bytes were observed during this probe; it does not prove that the original
upload completed or that the image is registered. `unknown` includes absence,
limits, unsafe paths and incomplete or failed reads, and is never evidence of
failure or permission to retry. The client can explicitly request this
observation for exactly one uncertain marker and a user-supplied size up to
64 MiB. It does not open the recorded local path, clear the marker, retry or
delete anything. The user must inspect the gallery and source before deciding
what to do. The scan checks a two-second monotonic budget between filesystem calls, but
cannot interrupt a blocked operating-system call. External local filesystem
changes are not atomically excluded by application writer leases, so observed
bytes can change after the probe. This source remains unqualified.

The delegated endpoint bounds request sizes and file counts, but PHP or the
web server can parse multipart data before application code executes. Configure
consistent proxy, web-server and PHP body, upload and temporary-storage limits
upstream; application checks cannot undo pre-parser resource consumption.

Normal installation and application updates provision the installation key in
`app_link_installation_key`. The configured website address
(`base_url`) supplies the canonical authority and exact mount. The request
must match that address. HTTPS can use direct transport or the existing
trusted proxy policy. Literal `http://localhost` requires direct loopback on
both endpoints and rejects forwarded requests. Discovery reads readiness without provisioning anything.

The public request path, including its exact case and configured mount,
confirms the installation address. An internal rewrite's `SCRIPT_NAME` can
identify a private hosting directory and is not used as the public issuer.
Both supported front-controller entrypoints (`index.php` and
`public/index.php`) remain valid at that exact mount. Linking start, login
return and consent form paths are generated from the verified issuer.
Owner-only grant inspection can still use the safe current public request
path when issuance configuration is unavailable; it never learns authority
from that path or relaxes account, CSRF, transport or ownership checks.

Keep nonempty legacy `app_linking.issuer` and `app_linking_secret` overrides
for installations already using them. They take precedence independently and
malformed overrides fail closed. Independent keys for state encryption,
session binding and rate-limit subjects are derived from the selected 256-bit
secret. All nodes serving one installation must read the same durable key.
Include the database in the protected backup. Loss or rotation invalidates
pending requests and session bindings and starts new rate-limit subject
buckets. Issued authorization codes, grants and `pgu_` keys retain their
own lifecycles. Owner revocation uses its narrower schema and remains
independent of the linking key and rate limiter.

The database must support the linking migrations and transactional
InnoDB row locking. The PHP session handler must provide the exclusive request
locking assumed by the claim and consent transitions. Trusted proxy settings
must resolve the actual client address and HTTPS status without accepting
arbitrary forwarding headers. The TLS terminator, reverse proxy, web server,
APM/WAF and application are inside the trust boundary: they must not capture
request bodies or internally forward sensitive requests to another authority.
`fetch` redirect refusal only stops browser-followed HTTP redirects; it does not
prevent an upstream proxy from forwarding or logging a body. An untrusted
service worker controlling the page, browser extension, injected script or
compromised endpoint can expose data; the page refuses an already
controlling service worker but that check is not a complete race-free isolation
mechanism. Audit the deployment and real browsers before enabling it.

The Admin account page links to an owner-only grant list and revocation.
Ownership is the authenticated ordinary Admin account ID in the shared
application database; the same account can manage its grants across stored
issuers/mounts and sees each original issuer. Support sessions cannot use this
path. Bearer authentication and bearer revocation remain bound to their exact
issuer. A bounded list reports explicitly when additional rows were omitted;
visible grants remain revocable. Approval creates an authorization code, not a
grant; successful exchange atomically consumes the code and creates a grant and
bearer-token hash. Approved authorization codes not yet exchanged are not
listed and can remain usable for up to 120 seconds. Revoking a grant never
cancels other pending attempts. A configured issuer is not required to
revoke an existing owned grant, but HTTPS, an authenticated ordinary Admin,
CSRF and the narrower verified owner-revocation schema remain required.

No mixed-version upload result is inferred from this design. Preserve existing
API-key uploads in both directions and verify real mixed-version combinations,
Windows behavior, local callback, database races, proxy/browser security and
rendered desktop/narrow UI before claiming support. No PDF, installer, FULL
workflow or release publication is authorized by this implementation.

The native HTTPS transport uses a 12-second overall request deadline and
best-effort interruption of an active socket. A resolver stuck in the OS may
outlive that deadline and retain the single transport slot until it returns;
its late result cannot start a request. An interrupted exchange has an
uncertain result and must not be automatically replayed. These protections
remain subject to the required platform and end-to-end qualification.

<a id="experimental-gallery-creation-source"></a>

### Linked gallery creation

The separate `galleries:create` scope is implemented for explicitly registered
bundles after verified wide-storage readiness. Existing listing, read and
upload grants do not acquire creation authority. The source uses a narrow owner under the gallery writer
lease and a caller-owned database transaction. It inserts the new unpublished
gallery and assigns its canonical URL without repairing or rewriting other
galleries. It refuses occupied paths, incompatible schema, catalog drift and
catalogs exceeding 10,000 rows including the new row. Slug search checks at
most 128 candidates. Neither count limit is a deadline; database and filesystem
operations may still wait.

The linked owner creates the new sidecar exclusively and rechecks the root,
parent, new directory and sidecar identities and bytes before committing. An
existing sidecar or final link is refused; failed work is retained for
reconciliation rather than deleting possibly foreign objects. These checks do
not atomically exclude changes by unrelated filesystem writers.

Before any linked-create folder write, a separate grant-checked transaction
durably records the operation and normalized target reservation. The final
gallery and receipt transaction marks that reservation completed and clears its
active path identity. While any reservation is pending or invalid, both Admin
in-place import owners, discovery photo moves and unmanaged-folder deletion,
picture-manager copies, metadata-organizer moves, moving galleries to Trash and
Trash restoration,
consistency repairs and browser consistency publication, ordinary Admin creation and another
linked create refuse; completed reservations
do not block. Discovery holds the shared writer lease from the reservation check
through its filesystem work and follow-up scan. Picture-manager compound creation
holds the lease through copying and any cleanup; it skips destructive cleanup
when ownership cannot be confirmed. Trash restoration checks before claiming
its entry; moving a subtree to Trash checks before sidecars or movement.
Metadata-organizer batches retain the lease and preserve a newly
created destination after a failed or uncertain move for explicit review. These checks are
not atomic filesystem fences. This is global rather than
path-matched, so no
filesystem case, Unicode or symlink equivalence is assumed. The query bounds its
returned row count, not elapsed time or completed history scanned. Unknown or
partial reservation schema refuses; confirmed pre-migration absence preserves
legacy Admin behavior, assuming no reservation history was lost in a DB-only
restore. Linked creation itself requires the migrated table. There is no
automatic cleanup of uncertain pending reservations, including after an abandon request.
Old runtimes, already-running workers after a lost DB lease, other mutations,
external filesystem writers, independent databases and inconsistent backups
are not protected by this same-database guard. The legacy `pgu_` upload path
is unchanged. A caught failure before the first mkdir attempt may close its
claim and release the active reservation only after confirmed transaction
rollback, both original leases and renewed grant verification; the tombstone
and `no_effect` state commit together. Any mkdir attempt, crash or uncertain
ownership retains pending. Real database concurrency and recovery remain
unqualified.

The unintegrated `upload_mode.py` foundation validates two copies of an
explicit mode record and compares the reviewed generation before publication.
Version 2 binds the record to an exact, validated lexical Windows config path;
this does not establish filesystem identity or resolve aliases and reparse
points. A separate in-process admission owner tracks parent and child work and
refuses a mode transition while registered work remains active.
The coordinator and the ConfigStore mode port add full-snapshot
comparisons and a single-writer anchor update. A string passed as `--config`
retains its original spelling before `Path` conversion; the port verifies that
spelling and both selected path owners remain consistent. Existing `Path`
callers retain only their already-converted spelling. The two-record resolver
allows verified unmigrated legacy profiles without imposing the v2 lexical path
restriction; a v2 binding requires that restriction. Worker integration must
retain admission through each request. These lexical checks do not establish
Windows filesystem identity or rule out aliases and reparse points.
The current target verifier checks exact issuer, account and scope, reads live
identity twice and verifies the selected gallery with one bounded page.
`--once` keeps its legacy-only owner admission before scan. Uninitialized,
linked, uncertain or unavailable-vault profiles refuse before scanning;
verified unmigrated legacy (including UNC) remains eligible. Recheck each
inventory/upload attempt and redirect; an in-flight call can still finish.

Qt's linked selection and Watcher actions verify the exact target before
publishing mode and opening capture. Missing access cannot silently activate an
old API key. Accepted imports retain their original target. The creation
shortcut first reconciles the exact same-key server receipt, then independently
verifies issuer, Admin account, upload scope and created gallery. The original
owner-bound event is rejected if the dialog, session, scope, receipt or
verified gallery changed. Under the journal's existing profile-wide receipt
lease, an accepted callback must ask the host to publish and activate the
exact target using the existing mode coordinator; a local target alone never
confirms mode publication. If publication is unconfirmed, the local target is
cleared and neither the old target nor the manually saved API key is
automatically restored. The server continues to authorize each request.

Actual admission follows current mode/target and receipt owners. A fresh
receipt does not authorize the current gallery by itself and a checked target
does not prove durable mode commit. Native cross-process, interrupted publication
and deployed DB/HTTPS qualification remain separate. [Original narrower
prototype gates](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#experimental-gallery-creation-source).

- A crash can interrupt publication between the config anchor and Windows
  vault record, or between durable publication and in-process activation.
  Matching records after restart still require explicit fresh verification;
  inconsistent or missing evidence must remain disconnected or unavailable.
- An outstanding creation intent, accepted import, linked-upload state lock or
  live legacy/mixed-version worker may survive a process crash or run in a
  different process. Local mode admission does not form an operating-system
  work fence across those processes.
- Native Windows Credential Manager mutex/SID behavior, profile path aliases,
  reparse points, directory durability and recovery after power loss require
  platform-specific inspection. Two simultaneous lost or rolled-back copies
  of mode evidence cannot be proven safe by this local protocol.
- Qualify event cancellation after each server request, stale receipt and
  gallery data, lost or changed grant, parallel uploader instances, interrupted
  mode publication and restart with pending imports on a disposable Windows
  profile and HTTPS installation before enabling either gate. Keep upload
  sources and unresolved evidence for explicit operator recovery.

A focused native Windows regression fixture exercises the real Credential
Manager mode record, a subprocess terminated immediately after its vault
write, restart with the config anchor still absent, and matching persisted
records returning only `linked_disconnected`. A fresh GUI mode owner is
also exercised against the real native vault and snapshot store: startup
stays disconnected, explicit same-gallery reactivation can use the live scoped
session, and changed scope or unavailable vault evidence cannot admit legacy.
The test snapshot adapter does not implement the production cross-process
ConfigStore lease and does not prove unrelated writers are excluded.
The fixture also checks mismatched
records, competing native metadata mutex owners, and a target lease retained
after an abrupt uploader-subprocess termination. These tests run only on an
isolated Windows runner with a disposable config path and refuse an occupied
fixed vault namespace. A crash simulation with `os._exit` is not a power-loss
durability test; successful cross-process coordination between cooperating
current-version instances does not fence legacy, noncooperating or concurrent
different-profile writers.

The coordinator's fixed Windows credential namespace
is not safe for multiple profiles. The compare-and-publish check depends on
all relevant processes holding cooperating metadata and work-admission leases;
older or unrelated writers can bypass them. Simultaneous loss of both copies
cannot be distinguished from an unmigrated legacy profile, and restoring both
to the same older generation cannot be detected from these records alone.
Windows APIs and Windows tests have not been exercised for this foundation.
The separate experimental pgu upload journal is not connected to runtime.
Crash-lock recovery, partial-history loss and binding the record to the exact
sent bytes remain unresolved. Its presence does not make legacy replay safe
after a crash; incomplete or ambiguous outcomes retain their sources.

Before sending, the client writes and verifies a complete non-secret intent in
an exclusive temporary file, then publishes it without replacing an existing
pending key. An interruption can leave an unused temporary file or a stale
profile lease; the latter can block further work. Windows filesystem behavior
and directory-entry durability after power loss remain unqualified.
Before publishing a new intent or checking a retained one, the client requests
the current server identity and requires its account to match the selected or
saved account. Unavailable or changed identity refuses the action.
The separate completed receipt follows the same staged principle: under the
profile lease the client exclusively creates a temporary file, writes, flushes
and reads back the complete receipt, then publishes it without replacing an
existing receipt. It checks file identity and link count before and after
publication and removes only a staging entry it can still identify as its own.
An uncertain publication or cleanup retains the pending intent and any
published receipt. A restart may inspect the retained receipt and recheck the
same operation with the server; explicit acknowledgement remains required.
These observations do not atomically exclude unrelated filesystem changes,
and real Windows behavior, hardlink semantics and directory durability after
power loss remain unqualified.
The server keeps
a separate operation claim bound to the installation, client and Admin. A
completed database receipt and new gallery row share a commit. Filesystem
writes are not part of that transaction: an interrupted or ambiguous result
must not be treated as a failed creation or automatically retried. Explicit
status lookup may retrieve a completed receipt, while an unknown result does
not establish absence. After confirming the original title and parent, the
client can explicitly resume the original request with the same operation key,
issuer and account. A missing claim can then be created once; an unresolved
existing claim is not taken over. This does not automatically create a
replacement or prove that an unknown operation had no filesystem effects.
An explicit abandon request instead binds the original key and normalized
input to a permanent server tombstone, preventing any later create with that
key. The unconfirmed status message points to both explicit original-request
resume and closure after reviewing the gallery and storage. It closes an absent
claim or a worker-marked `needs_reconciliation` only
under the operation and gallery writer leases; `pending`, mismatched and
unknown states remain unavailable. An existing completed claim returns its
ordinary current status. Abandonment does not prove absence, delete files or
stop unrelated filesystem processes; an uncertain reply retains the intent.
The client retains a validated receipt until explicit
acknowledgement. Its local receipt handle binds the displayed gallery to a
domain-separated fingerprint of the original issuer, account, operation key,
title and parent. Before acknowledgement or selecting the gallery, the client
checks that this is still the same operation; an old UI result cannot consume or
select a later receipt even when both display the same gallery. The operation
key is not displayed. This local binding does not replace the server status
check. After that network check, the client rechecks the bound local receipt
and applies the target while retaining its profile lease; it does not perform a
network request while holding that local handoff. The server state can still
change after its last status response, and unrelated local filesystem writers
are not atomically excluded. The synchronous lease and local receipt checks run
on the Tk thread, so a slow filesystem can delay the interface. If the target
change notification fails, the internal target and gallery are restored, but a
preflight may already be invalidated or the displayed state may be stale. Real
Windows behavior remains unqualified. Before
using a saved receipt as an upload target, it asks the
server for status again and requires the same result, separate upload
permission and the existing target-change guard. The server verifies that the
receipt's original ID, title and parent still match the stored gallery. A
renamed gallery yields unknown; a moved, deleted or unverifiable reference can
produce a safe unavailable response. Neither permits an automatic replacement
creation. A missing, redirected or unverifiable gallery directory or sidecar
also prevents a completed status. This checks the currently observed objects,
not whether their inodes are the original ones. The receipt is not a live
gallery detail.
New access fields are normal and listed where present, and a present scheduled
publication field is explicitly null and read back. Local flushes do not prove
persistence after power loss. External local filesystem changes are not
atomically excluded.

Real database migration and concurrency, HTTPS integration and Windows
credential, filesystem and recovery behavior remain unqualified. Do not rely
on this experimental workflow in a deployment until its security review and
exact-candidate qualification are complete. The existing manually configured `pgu_` upload path remains
separate.

### Visibility mutation recovery boundary

The separately approved `gallery:visibility` bundles are enabled on the exact
candidate recorded above. Older servers do not advertise this permission, and
the client does not synthesize it. Each mutation requires explicit browser
approval and fresh confirmation. A conflict refresh is read-only and never
replays the mutation. The source owner holds the gallery writer lease and a
live grant transaction, compares the selected revision, refuses an active
scheduled publication, and preserves other gallery columns. Its v2 marker
binds unchanged columns and exact original, private and target sidecar hashes.
It probes file and directory synchronization, persists the marker before
staging conservative `private` visibility, and preserves all other sidecar JSON
bytes. Missing or failed synchronization refuses the operation. Successful
calls to `fsync` alone do not qualify power-loss safety on a particular
filesystem.

The read-only inspection command can issue a review fingerprint for current
eligible evidence. Supplying that exact fingerprint to `--reconcile` permits
only the matching sidecar repair and retires the marker after synchronized
replacement and readback; it does not write the database row or revision.
Version-1 markers remain inspectable but are not automatically reconciled.
[Exact recovery fixture](#visibility-authorization-and-recovery) retains both
sides-of-commit checks and separate installed/deployed evidence.

The marker and bounded observation helpers are not a general import fence:
existing imports, cached discovery, branch moves, Trash, copy and other sidecar
writers do not become coordinated by the visibility permission. Older runtime
versions do not advertise the new permission; stale cached input or an
older/incomplete backup may also omit its protection. The visibility mutation
and its explicit recovery are qualified only within their current owner.
Database commit and filesystem replacement remain separate. Lease and path
checks cannot atomically exclude unrelated filesystem writers or a lost database
connection; replacement also needs assessed ACL and extended-metadata policy.

<a id="current-m5-media-and-presentation-source"></a>

### Linked Photos, presentation and playback

The native photo endpoints accept the active gallery listing grant for media
already eligible for public export. The legacy `media:read` suffix is still
accepted. The shared policy admits only direct non-NSFW photos whose gallery
and ancestors are public, listed, normal-access and non-NSFW. The separate
`media:admin` capability adds explicit browser consent for restricted,
unpublished and NSFW gallery and photo reads. It requires an active
administrator grant on the current installation. A photo must still belong
directly to the selected physical gallery. Older grants retain their original
scope. Rolling Admin Photos bundles can carry the supported presentation,
creation, visibility, search and upload permissions, with their own readiness
and authorization checks. The connected-applications page identifies Admin
photo access and combined gallery and photo visibility by name.
Gallery information returns direct indexed inventory.
Admin-only `gallery_info` and `photo_info` selectors extend Information on
demand. They keep the original `info` response available to earlier clients.
The server binds photo details to the requested physical gallery, returns
opaque refusal for a nonmatching photo, and sends bounded JSON with no-store.
The projection includes indexed dimensions, MIME type, capture and EXIF data.
GPS follows the gallery's map policy. The optional JPEG and WebP quality
values describe current server thumbnail generation settings.
An explicit Admin Photos upgrade can replace a saved native binding after
the app verifies the same issuer and administrator account. It compares the
exact prior hint under the binding lock before publishing the newly approved
scope and vault credential. An earlier Windows global hint moves to the
per-issuer rolling location. A selected upload destination receives the new
scope through its existing mode owner. If publication fails, the client
restores the prior credential and hint while its generation still matches.
Photo visibility also requires the visibility permission and the previously
observed value. The server binds the change to the current grant, gallery,
photo and stored visibility. An uncertain response requires a fresh read.
The write uses the fixed `POST index.php?page=app_linking_media` query.
Photo and presentation reads require their existing GET/HEAD selectors.

The Admin `kind=revision` selector returns a no-store hash of the indexed
direct photo count, newest image ID, newest update and total bytes. It uses the
same gallery authority as Admin photo listing and reads no thumbnail files.
The aggregate is a change hint. A changed revision triggers a photo catalogue
refresh, and the circular arrow can request a refresh directly.

Permanent photo deletion uses the current saved `media:admin` grant.
Previously issued grants with the exact historical `media:delete` scope
remain valid. Discovery advertises deletion with the existing core deletion
schema. The fixed POST accepts `action: delete`, one positive `gallery_id`,
and a unique JSON array of 1–64 positive `image_ids`. It returns
`deleted_ids` on confirmation.
Under the gallery writer lease, the server rechecks the exact live issuer,
bearer, Admin role and scope, then validates every direct photo before calling
the same deletion owner as web Admin. A stale batch is refused as a whole.
An unknown outcome requires a fresh read; clients must not blindly retry.

An explicit contextual Watcher start uses the already approved upload scope.
The client generates a `pgw_` key for the selected gallery. `watch_open` and
`watch_close` on the existing inventory POST send its SHA-256 hash, and
keyed capture requests carry the key in `X-PHP-Gallery-Watch-Key`. The server
requires the exact live grant and gallery, with a 24-hour key expiry. It
rechecks keyed upload authority at the existing commit boundary. Close
matches only its original hash and can be repeated after an uncertain reply.
The temporary key lives in memory during capture. Closing it leaves the
browser link available to Photos. The feature uses the verified
`app_linking_watch_keys` schema and existing upload capability.

Before requesting a capture key, destination admission checks accepted import
work under the existing local owner. The full `upload_state.json` snapshot
uses the same 256 MiB ceiling for admission and read-modify-write. The previous
16 MiB admission ceiling rejected a healthy Windows Watcher history before
gallery verification even though the state writer could still process it.
Admission still rejects unreadable or ambiguous evidence and protects pending
work bound to another target. The separate import-binding ledger and linked
target history keep their own bounds.

Watcher startup exposes a preparation phase before reading the initial folder.
The folder exclusion scan runs in the worker, and REC indicates that the initial
boundary is ready. Stop and Finish present a populated activity view while
preparing the existing drain workflow.

On Windows, the Watcher deletion preference also applies to linked captures.
A fresh successful transfer response and durable acknowledgement precede
native same-handle source deletion. Captured identity, size and digest must
match, and the handle excludes concurrent writers and replacement during the
check. Failure retains the source with a warning. Neither inventory matches
nor uncertain/restarted work independently authorize deletion. Manual import
sources and ZIPs retain the existing policy. Other platforms keep their sources
until an equivalent native owner is available.

Photo metadata uses eight-item pages by default. WinApp can request up to 64 with
`X-PHP-Gallery-Photo-Page: 64`; older servers ignore this header.
Responses cap each binary at 16 MiB and use existing live
grant checks, verified issuer transport and ETag/Range support. Photos and
thumbnails have a separate five-minute quota of 600 requests per IP and
3,600 globally. Thumbnails fit the scene after matte detection. On HTTP 429, Photos reports
the limit and pauses speculative work until Retry. Thumbnail requests can use other
configured renditions or the existing public display file under the same
limits. Explicit `presentation:read` remains required for settings and up to
32 visible MP3/WAV tracks under the public playback policy. The consent text
discloses the local playback copy of authorized music. Native display uses
the AppKit HDR surface on compatible macOS setups and Pillow/Tk SDR elsewhere. Audio
playback uses a local file with WinMM or the macOS system player. Both use
the current schema. A server with the older scope requirement can return
an unavailable photo response to an ordinary listing link.

Photo descriptors may also include a latitude/longitude pair when the selected
gallery's effective EXIF map policy is enabled and the GPS schema is available.
This reuses the public map disclosure policy and includes no path or altitude.
Missing coordinates, disabled maps, or missing/unknown GPS schema leave the
existing descriptor shape unchanged. The WinApp accepts older server responses
without coordinates, and older clients tolerate the additive fields. Deployed
server/client combinations and use of this metadata remain unknown.

The embedded Photos workspace shows direct child folders above the selected
gallery's photos when its default-on Subgalleries switch is enabled. A folder
cover uses the first authorized direct thumbnail. A neutral folder represents
absent or denied media. Photos keeps listings in memory and uses the current
link grant. Photo metadata appends to the scrollable grid. The viewport
drives thumbnail requests and the same looping sequence drives manual
navigation and the slideshow. Adjacent details are prepared in bounded
memory. The grid and default lightbox fit share black-bar detection. The
lightbox offers an original-frame toggle, wheel and trackpad zoom, and F or
F11 for fullscreen. Moving the pointer reveals controls briefly. The
presentation action enters fullscreen, advances through the album and starts
the configured authorized soundtrack. Contextual gallery and photo actions
use the same live session and main window.

The optional binary cache applies when a photo or thumbnail request includes
`X-PHP-Gallery-Photo-Cache: 1` and passes the live grant and public-photo
policy checks. A cacheable 200 or authorized
304 carries `X-PHP-Gallery-Photo-Cache: 1`,
`Cache-Control: private, max-age=60, must-revalidate`, and
`Vary: Authorization, X-PHP-Gallery-Photo-Cache`. WinApp stores validated
bytes and their SHA-256 ETag under a digest of canonical issuer, gallery,
image and rendition. After 60 seconds, a matching authorized 304 refreshes
validation metadata while retaining the bytes. An opt-in catalogue page can
include the current strong ETag of an existing public thumbnail up to 128 KiB.
The server computes proofs only for materialized thumbnails.
WinApp can reuse the matching verified local bytes immediately. Ordinary
Admin-only media receives `no-store` and is excluded from persistent media
reads and writes. On an older server that
returns `no-store` to a conditional request, WinApp retries once without
the validator and accepts only a validated 200 body.

The additive `media:admin-preload-v1` discovery capability permits a separate,
explicit Admin Photos preload without introducing a scope or schema change.
Current descriptors carry strict `preload_eligible` and optionally
`preload_thumbnail_etag`; the public `cache_eligible` and `thumbnail_etag`
contract is unchanged. Eligibility requires a non-NSFW photo and a complete,
cycle-free, non-NSFW gallery ancestry with verified NSFW schema. Missing or
unknown ancestry/schema refuses persistence. Private binary requests use the
fixed `X-PHP-Gallery-Preload: admin-v1` header alongside the existing photo-cache
opt-in. After live grant, current Admin role and exact photo/gallery checks,
the server confirms that header and a strong validator; conditional 304s pass
the same authorization. Unrecognized preload headers fail closed.

WinApp persists explicit preload intent and private cache identities under
the canonical issuer, verified account, gallery, photo and rendition.
Eligible interactive Admin thumbnails may use the ordinary account-bound pool
without full-media opt-in after the server's cacheable admin-v1 response and
digest. Reuse requires the exact strong thumbnail ETag within the live
catalogue proof. Without account opt-in, a gallery pin cannot bypass quota.
Ordinary full reads and explicit Preload still require verified bytes and
fresh HTTP validation. Unrecognized or no-store responses do not authorize
persistence.

The Qt full viewer may explicitly select a saved, hash-verified full snapshot
when the same live Admin account has saved full intent and authenticated
catalogue proof for that exact photo younger than 60 seconds. If the proof
expires, recheck authorization via the photo's catalogue page before reuse.
This may display the saved version without another binary request; it never
renews the HTTP body age or rewrites validation metadata. After restart the
new session needs its own live proof. Missing or corrupt files use the ordinary
authorized read. Cancellation, changed authority, expired or revoked links and
NSFW ineligibility never authorize offline fallback. See [Compatibility's
preload policies](COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads). Retained gallery
pins and unpinned quota retain their existing policy. A bounded valid
`Retry-After` delays explicit preload with cancelable progress; retry exhaustion
retains completed entries within the existing server limits.

The same cache holds track bytes under a digest of issuer, gallery, track ID
and SHA-256. An authorized playlist advertises persistence with
`track_cache: true`. A full authorized track response can opt in with
`X-PHP-Gallery-Track-Cache: 1` and `Cache-Control: private, no-cache`.
A current authorized playlist must match the track ID, digest, size and
format before disk reuse. WinApp plays the selected verified local file and
prepares the next track. The cache caps storage at 4,096 entries or 1 GiB and
evicts least-recently-used entries under capacity pressure.

Verify matching copy and 44 px controls at desktop and narrow widths, and
independently qualify real browser HTTPS, installed native audio and protected
FULL. Use actual same-gallery denial, paged reads, ETag/Range, authorized WAV
and disabled-music refusal. No-output-device is an explicit SKIP, never an audio
PASS. [Original scoped render and media evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source).

The gallery edit owner contains an isolated filesystem-fence prototype with a
fixed disabled admission gate. It opens only an already provisioned lock file,
checks its directory and single-link inode and never rewrites or deletes it.
It is not acquired by gallery writers and offers no current protection. Before
any activation, all writers and imports need a compatible shared lock order;
legacy and linked uploads currently acquire per-gallery database locks before
the global writer, and legacy completion and derivative generation extend beyond
both leases. The linked path generates derivatives inside its callback. Any
future fence must cover the complete use case without changing the legacy upload
response.
Mixed runtime versions, unrelated filesystem clients, lock-file replacement,
cross-host flock semantics and power-loss behavior also require explicit
deployment controls and qualification. The prototype does not itself establish
any of those properties.

The operator command
`php scripts/inspect_gallery_visibility.php --gallery=ID` requires verified
schema, an owned lease, the current gallery row and recognizable marker and
sidecar state. Without `--reconcile`, it returns no hashes or filesystem paths,
refuses uncertainty, and does not repair or remove anything. With the exact
current `--reconcile=FINGERPRINT`, it can repair an eligible v2 sidecar and
retire its marker after readback; the database row and revision remain
unchanged. Version-1 markers are inspection-only. The command does not start a
session. Its standard bootstrap can create
`cache/updates/runtime-use.lock`, update `runtime-used.json` during a rollback
window, and migrate or clean an updater activation marker; read-only here
refers to gallery database rows, visibility marker and sidecar. Current
visibility admission follows the [advertised capability and explicit approval](#visibility-authorization-and-recovery); the earlier disabled state belongs to qualification history.

The source contains a separately disabled discovery checkpoint phase that
reuses the existing `step` polling request to check marker absence over batches
of candidate rows. Each step admits at most the existing discovery batch limit
and examines at most 4096 directory entries, including dot entries. Exhaustion
while a single candidate still needs observation returns an error; continuing a
single wide directory across requests is not implemented. Partial rows are not
published. A completed preview is only a snapshot: its marker observations can
become stale and cached image counts remain nonauthoritative. Existing completed
jobs can enter the phase once, and subsequent status reads do not restart it.
This disabled preview does not enforce the final import guard, does not protect
other writers. Real interruption, concurrency and filesystem qualification
remain separate from the visibility capability and its own evidence.


## Native linking and Photos acceptance

Keep portable controller/loopback, actual browser consent, native Windows/macOS
and installed candidate observations distinct. Run the existing
`test_offline_linking.py`, `test_qt_link_management.py`,
`test_linking_scope_controls.py`, `test_linked_create.py` and
`app_linking_gallery_create_owner_test.php` owners as applicable. Include
revoked/wrong-account/current-gallery rechecks, a held provider and a held
vault publication. Close must withdraw unadmitted work; a real admitted
credential writer retains exact owner and is observed through release.

- **Connect and restore.** Fresh and saved classic-key profiles, signed-in and
  signed-out Admin, direct localhost and HTTPS at the expected mount, same
  address on retry. Cancel before request and at consent. A failed launch or
  HTTPS refusal retains its editable address. Confirm approval, gallery list,
  narrow Use for uploads, account/target/key readback, startup Photos return,
  Watcher and Import destination, and Disconnect preserving classic settings.
  Pair two real sites on installed Windows, reopen on the second, then switch
  using saved approval for the first.
- **Photos.** At minimum and normal width check parent/children, empty/denied
  and photo-free parents, bounded paging, album switches during pending reads,
  same-window detail/fullscreen F/F11/Escape, crop/zoom and first-to-last
  navigation before all metadata arrives. Real Windows/macOS must keep native
  focus, persisted tree/sash width through delayed mapping and resize, and
  source/installed outcomes separate. Keep current macOS installer/device,
  HDR and audio output evidence independent of fixture SKIPs.
- **Private preload.** Verify ordinary cache vs retained/Keep-preloaded
  quotas, controls and counts with failure/retry/cancel. Match opened-file
  identities, timestamp kinds and body hash, including same-size corruption.
  Keep mixed 64/legacy 8 row paging, 265/564-photo and 100/3,072-entry fixture
  slices separate. On installed macOS verify a saved full body with authenticated
  same-account catalogue renewal and zero extra full GET; newer thumbnail
  proofs, old full bytes and normal HTTP freshness remain distinct. Real
  rendition, latency and foreground/Watcher contention need separate evidence.
- **Creation and visibility.** Keep exact receipt and complete authorization
  rechecks, no inferred prior identity, and scoped no-replay restoration. Real
  MariaDB, installed Windows, deployed HTTPS, external writers, concurrent
  revoke, hardlinks and Windows/power-loss directory durability remain open.

For deployed CGI interoperability check MAMP Apache `mod_fastcgi` without
`mod_rewrite`: the installation's `.htaccess` forwards the genuine
`Authorization` header; similarly named fields grant no authority. Verify at
least 125 photo/thumbnail and conditional GETs in one window without exhausting
metadata/listing budgets, then separately exhaust the photo bucket and check
429, bounded Retry-After, explicit Retry and invalid/anonymous admission.
Registered `app_linking_database_test.php` and origin browser fixtures cover
scoped database/loopback and browser proofs; they do not prove that host's
forwarding or live authorization.
[Original discovery/rate/HTTPS cases](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#link-discovery-rate-and-https-fixtures).

[Original linking/discovery evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#public-app-linking-discovery),
[Photos cache evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#photos-preload-media-cache-and-storage-proof) and
[creation/visibility evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/TESTING.md#linked-creation-visibility-and-media-authority)
retain full fixture IDs, limits, diagnostic counts and exact proof boundaries.

<a id="historical-continuation-evidence"></a>

<a id="continuation-5-concurrent-process-in-flight-http-and-restart-safety-qualification"></a>
<a id="evidence-exact-candidates-and-diagnostic-classification"></a>
<a id="concurrent-process-and-mixed-version-safety-matrix"></a>
<a id="http-request-lifetime-and-destination-custody"></a>
<a id="crashrestart-and-persistence-matrix"></a>
<a id="windows-vault-namespace-and-filesystem-qualification"></a>
<a id="minimum-next-security-steps-and-activation-conditions"></a>
<a id="continuation-6-durable-provenance-and-cross-process-ownership-qualification"></a>
<a id="exact-commits-and-platform-qualified-results"></a>
<a id="precisely-narrowed-protections-and-unresolved-boundaries"></a>
<a id="remote-request-identity-what-a-minimal-solution-would-need"></a>
<a id="diagnostic-triage-and-next-checkpoint"></a>
<a id="continuation-7-cross-process-accepted-work-and-image-operation-identity"></a>
<a id="current-transaction-boundaries-with-evidence-and-limits"></a>
<a id="ten-recovery-cases-what-can-and-cannot-be-concluded"></a>
<a id="proposed-minimal-image-operation-protocol-not-implemented"></a>
<a id="cooperative-cross-process-transaction-proposal-not-implemented"></a>
<a id="continuation-7-qualification-ledger"></a>
<a id="continuation-8-measured-native-lock-and-upload-operation-boundaries"></a>
<a id="actual-local-ownership-topology-and-competing-writers"></a>
<a id="actual-php-image-upload-commit-boundary"></a>
<a id="mixed-version-server-fencing-and-cutover-limits"></a>
<a id="continuation-8-evidence-and-remaining-qualification"></a>
<a id="continuation-9-native-diagnostic-qualification-and-blocked-transaction-proof"></a>
<a id="windows-evidence-corrections-and-limits"></a>
<a id="additional-local-provenance-and-owner-findings"></a>
<a id="additional-php-image-transaction-findings"></a>
<a id="continuation-10-implementation-first-accepted-work-owner-and-physical-windows-profile-identity"></a>
<a id="source-level-changes-not-yet-runtime-qualification"></a>
<a id="explicit-proof-limitations-and-remaining-blockers"></a>
<a id="continuation-11-monotone-accepted-work-rmw-source-preservation-and-mixed-version-fencing-design"></a>
<a id="new-source-level-safeguards"></a>
<a id="cross-file-crash-boundary-and-impossible-local-proofs"></a>
<a id="windows-physical-ownership-qualification-still-required"></a>
<a id="php-per-image-operation-design-source-justified-not-implemented"></a>
<a id="mixed-version-php-and-legacy-pgu_-fencing"></a>
<a id="qualification-and-activation-state"></a>
<a id="continuation-12-immutable-local-provenance-retained-sources-and-scoped-history-rmw"></a>
<a id="production-changes-implemented-in-this-continuation"></a>
<a id="local-rmw-crash-and-rollback-qualification-boundaries"></a>
<a id="windows-physical-ownership-not-a-blanket-mutex-guarantee"></a>
<a id="php-source-audit-and-unimplemented-per-image-operation-protocol"></a>
<a id="mixed-version-deployment-and-activation-blockers"></a>
<a id="continuation-13-cooperating-history-refusal-exact-upload-provenance-and-remaining-transaction-blockers"></a>
<a id="changes-implemented-with-deliberately-narrow-guarantees"></a>
<a id="local-ledger-crash-corruption-and-rollback-matrix"></a>
<a id="windows-filesystem-ownership-partial-identity-not-a-path-fence"></a>
<a id="php-per-image-idempotence-source-findings-and-required-server-protocol"></a>
<a id="mixed-version-php-deployment-and-legacy-compatibility"></a>

<a id="source-retention-activation-and-qualification"></a>

## Source custody and mixed-version acceptance

Keep manual Import originals and ZIP staging under their accepted owner. Age,
cancellation, terminal history, SHA match or inventory cannot authorize
automatic deletion. Thumbnail scratch has a separate owner. Uncertain replies
cannot authorize same-operation replay or a changed gallery, account or key.

Current local lease and status behavior proves cooperation and observed evidence
only. Qualify Windows profile aliases and SID/session/ancestor identity,
noncooperating and older writers, jointly absent or rolled-back ledgers,
partial filesystem effects, real HTTP completion and mixed PHP deployments
separately. Do not infer server pre-effect claim, atomic image/row/receipt,
authenticated status or cross-file crash guarantees from local completion.
Current capability stays with the verified source owners and exact candidate.
[Original topology, candidate and transaction evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/APP_LINKING_PHASE_0.md#historical-continuation-evidence).
