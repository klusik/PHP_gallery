# Compatibility lifecycle and retirement register

**Current WinApp policy:** Qt/PySide6 is the only supported desktop GUI.
The [binding Qt-only policy](WINAPP_GUI_BACKENDS.md#development-and-support-policy)
supersedes all previous Tk maintenance, backend preference and fallback rules.
Older Tk-specific entries below are historical evidence, not authorization
to execute or preserve a retired UI. Preserve data and shared compatibility
contracts; remove discovered retired implementation remnants in the same change.

## Locate a compatibility boundary

Use the relevant record and [retirement evidence](#retiring-a-record). Unknown
adoption never authorizes removal.

- WinApp: [desktop and upgrade recovery](#winapp-desktop-startup-and-upgrade-recovery),
  [linking and legacy uploads](#identity-linking-and-legacy-uploads).
- Server: [legacy route and delivery contracts](#route-1--query-routes-and-clean-url-aliases),
  [failed upgrades](#failed-updater-jobs).
- Release: [retained synchronization receipts](#reviewed-main-ancestry-and-historical-synchronization-receipts)
  and [current release lifecycle](RELEASE_LIFECYCLE.md).

## AI claim recovery

The upload automation controller and shared WinApp AI worker own the optional
restart-safe AI protocol. A status probe can establish version-one support
without claiming a job. A confirmed old server or a confirmed absent optional
migration retains ordinary claims when the local profile has no pending
recovery record. An existing recovery record requires the same credential and
the recovery contract to resolve. Unknown schema or transport results retain
the evidence and deny a new claim. Older companions still use the standard
claim and lease contract on a migrated server. Adoption is unknown. Retain the
older-server path while supported installations can run without the optional
migration. Retirement requires measured usage and explicit compatibility
approval with old-server, migration and restart evidence.

## WinApp Activity history

`JobStateStore` reads legacy inline `recent_events` when no Activity sidecar
exists. On first safe append it seeds the independent bounded sidecar without
changing the old ledger. Predecessors can still read their original inline
history. Current Activity writes belong solely to the sidecar. Retain the
inline reader while supported predecessors may be upgraded. Adoption is unknown.
The focused fixtures exercise older snapshots, malformed sidecar preservation
and real Import writes during a held Activity publication.

## Gallery request observation and report metadata

The public Smart Gallery controller owns the anonymous HTML session-release
boundary. Only a returning anonymous navigation request with an existing CSRF
token and public localization state may close early. First renders, explicit
language and presentation handling, Admin/Viewer and other session state keep
the writable lifecycle to preserve initialization, authority cleanup and late
form or translation state. Both paths retain the PHP session and existing
session handler contract. Keep the writable path for any unrecognized request
or session state permanently. Target-host uptake and latency remain unknown.

Owners: rewrite compatibility in `app/services/app_settings.php` and finalized
Admin Test-run storage. Current copy, activation/recovery/rollback and standalone
server-policy owners advertise pre-mutation invalidation. They discard marker
observations and latch request-wide bypass before actual mutation, including
partial failure; settings resets never clear this activity. Their declarations
alone can belong to ordinary public route closures and permit reuse. Loaded
unmarked owners permanently retain the conservative fallback because older
in-memory code cannot be replaced by loading new bytes. Their prevalence is
unknown. Retirement requires proof that every supported writer advertises and
honors invalidation, plus same-request replacement and failure regression
evidence. The initial exclusion was observed to disable all Smart memo hits
because the ordinary compiled closure included a writer declaration. URL syntax
observation never grants media or account authority. See
[rewrite observation](performance/rewrite-observation.md).

Old retained reports have no compact sidecar. Missing, malformed, oversized,
stale or unavailable summaries permanently retain the authoritative report read,
including current administrator ownership and exact listing order. A summary
publication failure preserves a successfully published full report. No read-time
migration or silent omission is permitted. Retirement needs proof that every
retained report was migrated or expired and explicit owner approval; a release
number is insufficient. Production adoption and savings are unknown, and legacy
histories retain their old decode cost. See
[report metadata](performance/report-summary.md).

Optional domain schema priming retains the original individual inspection path
after metadata/driver failure or an unsupported test executor. Its owner is the
schema inspection service. A single request-local failure flag suppresses only
optional acceleration attempts; schema reset clears it, and no failure is an
absence fact. This fallback is permanently supported until every supported
environment guarantees bulk metadata access. Adoption and target-host support
remain unknown; retirement needs direct environment and regression evidence.
See [domain schema snapshots](performance/domain-schema-primer.md).

## Gallery opening progress

Owners: the native gallery viewer, `GalleryViewOrder` and its compact
`GalleryLoadProgress` presentation controller. Opening progress is shared by
Canvas and native widgets. The existing media-page contract supplies an
exclusive cursor, not an authoritative gallery total. Metadata therefore stays
indeterminate and reports only the cumulative validated photo count. A
newest-first scan reports after each validated page through one coalescing,
generation-fenced count slot drained by the existing Tk event consumer. Counts
never occupy the bounded photo-result queue or delay its final page delivery.
Invalid or cancelled pages add no progress.
An observer failure cannot change the accepted catalogue or its retry policy.

Visible-thumbnail progress uses the current visible descriptors and actual Tk
images. Cached images retain their existing priority while a fresh catalogue
read runs. Once the first resolved visible band contains usable photographs,
the indicator hides for that viewer's lifetime; diagnostic rearming does not
bring it back. An entirely unavailable band remains a failure with the existing
Retry action. These display counts grant no media authority and do not renew
descriptor or cache freshness.

Elapsed and last-progress details appear after ten seconds, without inferring
that a slow response is frozen. A retry countdown describes only a wait already
owned by the transport/viewer. The existing single safe metadata header-timeout
retry remains immediate; metadata quota failures and other terminal reads keep
their manual Retry behavior. Thumbnail transient cooldowns keep their existing
automatic resume, Retry-After and prior-operation completion fences. No new
request, replay, timeout extension or retry limit is introduced by progress.
Unknown retry delays remain unknown in the interface.
The thumbnail session's optional worker observer also reports the existing
internal gateway/timeout retry: positive whole seconds announce a real owned
cooldown, and zero announces its normal expiry. Cancellation and manual deferral
do not manufacture a retry notice. Observer exceptions cannot fail the read.
Wait notices use a separate coalesced slot under the same viewer lock and Tk
consumer; neither progress slot consumes photograph-result capacity.

The controller owns one elapsed/countdown timer plus the native progressbar's
animation, and cancels them on completion, terminal error or viewer close. All
Tk changes occur on the GUI thread. Source/native regression evidence does not
establish installed-client behavior, real-server latency or physical display
smoothness; those acceptance results remain unknown until exercised on the
target installation. Both renderer paths remain supported under their existing
retirement requirements.

## WinApp desktop startup and upgrade recovery

The core source requirements support headless Linux CLI processes. Native
tray integration remains available on suitable desktop hosts. Qt/PySide6 is
the only supported desktop runtime. The launcher ignores legacy
`ui-backend.json` without rewriting or deleting it. It has no toolkit selector,
one-launch backend override or alternate desktop fallback.

The desktop launcher owns bounded, nonce-bound Qt startup and verifies the
shared configuration before handoff. Qt absence or failed initialization
reports a repair/reinstall error; it never starts Tk. Headless CLI operation
remains independent. The Qt launcher can open safe read-only views while
withholding local Watcher and Import writers when accepted-work inspection
fails. An admitted Watcher resumes only with the exact installed update ticket,
verified target, queue and checkpoint. Existing credentials, histories and
durable work must survive upgrades. Retired Tk code is not required for
migration, recovery or compatibility.

The following incident records document earlier versions and their retained
profile safety requirements; old toolkit behavior is not a supported path.

An installed WinApp 2.0.5 report showed the retained-work fallback notice again
after restart. The underlying journal evidence was unavailable. A disposable
profile with an older Watcher marker exercises the same launcher branch while
checking that the original marker bytes survive startup.
An installed WinApp 2.0.6 report recorded an Import refusal while Qt opened
Photos. The exact profile queue records were unavailable. The Qt profile
inspector keeps the same verified dispatch and binding checks for accepted
work. An unbound preflight without dispatch evidence or a queue has no
accepted target to recover, so it remains on disk without withholding the
upload commands.
[WinApp composition and evidence](WINAPP_GUI_BACKENDS.md).

WinApp command Help uses navigation instructions when the native Qt menu owns
its own interaction. Qt macOS retains its system menu and path guidance when
programmatic menu reveal is unavailable. Usage and physical display evidence on the affected Windows and
macOS configurations are recorded with the candidate. A replacement needs the
same successful navigation and cleanup with an actual native display.
[WinApp command discovery](WINAPP_COMMAND_HELP.md)

WinApp 1.8.0 uses a common onedir runtime and the ordinary installer asset
name understood by the published 1.7.1 onefile updater. Setup retains its
registered installation identity and the original profile. An onedir
helper verifies an independent bounded copy of the installed dependencies
outside the target directory. The installer replaces recognized app-local
runtime directories only after the installed owner has released them.
An updater may restart the previous version after a definitive setup failure
only if the complete runtime still matches. A partial or unverified
installation remains stopped for repair.

A Windows upgrade from 2.2.1 to 2.3.0 refused Setup before file replacement.
The verified installer log identified an occupied previous-runtime slot.
The installed launcher matched the current runtime marker, and the previous
directory contained only remnants of Qt plugin cleanup. Setup may preserve
an earlier ordinary directory under a separate name inside the registered
installation after it verifies the current runtime and confirms shutdown.
Unverified current installations, unsafe paths and unavailable preservation
targets keep the refusal. The helper records a bounded result for Support
before its private session is cleaned up. A process that exits during path
inspection is accepted as exited only with native termination evidence.
The installed Windows upgrade check uses published 2.2.1 and 2.1.2 installers
in separate registered locations. The copy of the helper shipped with an older
version can still refuse before Setup opens. Running the verified replacement
installer after closing WinApp uses the same registered path and profile.

The Qt decoded thumbnail cache is scoped to its authorized catalogue.
The normal gallery transport remains the disk-cache owner. A remote decoded
frame can return to the viewport only with independent RAM reuse permission
and current publication proof. Legacy transient reads keep their original
no-reuse policy. Refresh, disconnect and grant expiry retire the old
scene and CPU cache. The CPU budget and visible texture admission remain
bounded by the current Qt owners.

Native offline reconnect keeps the original legacy global or issuer-scoped
rolling hint and the same vault owner. An earlier credential may be rotated
only for its verified installation, account and scope. Explicit reapproval
also requires the saved upload gallery. Where a modern hint owns the same
vault slot, the historical hint cannot replace or purge it. Exceptional
checkpoint recovery uses the Qt launcher without another GUI toolkit.
Current macOS EDR source and lifecycle fixtures qualify bounded decode, screen
capability decisions and SDR fallback. Physical HDR presentation remains a
distinct acceptance condition. [WinApp qualification](WINAPP_GUI_BACKENDS.md).

<a id="experimental-canvas-gallery-renderer-and-native-fallback-historical"></a>

## Linked Photos metadata cache

The separate [Photos metadata-order cache](performance/issue_399_virtualized_canvas.md#current-photos-metadata-order-cache)
retains its four-gallery/10,000-row/60-second bounds, independent media proof,
invalidation and bounded resume rules. No renderer change grants network or
mutation authority.

## Linked flight report delivery and document titles

Owners: delegated upload controller, existing PDF attachment service and WinApp
flight finalization.
New linked sessions require same-gallery PDF receipts through the existing
upload grant. Read-only links and saved legacy keys cannot grant that authority.
The target is reauthorized under the gallery lock. Lost replies use the shared
report identity/checksum reconciliation rather than blind upload replay.

Older servers reject delegated report actions visibly and preserve pending
files. Previously completed/explicitly local plans are not retrospectively
uploaded. This permanent compatibility protects deliberate local retention;
an installed-client/server upgrade and a fresh real-flight acceptance remain
unverified until deployment. The user is manually attaching the incident PDFs.

PDF rename is disk-first: it moves the actual original, updates its index or
OFP manifest and uses that same basename for display, download and ZIP export.
IDs, bytes, provenance and visibility remain intact. Portable filename and
collision checks refuse overwrites; expected-title comparison refuses stale
edits. A failed index/manifest commit restores the prior disk name. A lost
Admin response retains the draft and requires passive reload.

The existing v1 manual index adds `storage_filename` after an explicit rename.
Absent values permanently retain the historical `<id>.pdf` layout; there is no
automatic filesystem migration. Reads, replacement, deletion and storage counts
resolve both layouts through the existing owner. Named OFPs use the existing
`ofp_pdf_file` manifest field; the reader validates a direct portable PDF
basename instead of assuming `simbrief-ofp.pdf`. Regeneration preserves that
name. Named records require the current server readers; older-server downgrade
and power-loss interruption remain unqualified. Normal source tests do not
establish installed adoption or production acceptance.

The WinApp flight report frame owns recovery for an individual element that
cannot fit or split on an empty page. It retains the rendered document with a
localized in-place warning and records the element type in the private PDF
manifest. This permanent guard protects saved and newly recorded flights as
report content grows. The saved recording remains the source for a fresh PDF
revision under the new template. Report usage and reproduction on the affected
installed client remain unverified.

## Native gallery metadata consent and local order

Owners: linked-client scope registration, native media authorization and the
WinApp gallery workspace. Existing read/visibility/delete grants never acquire
`gallery:edit`; current clients request that exact extra permission only when
discovery advertises it and the user approves a new browser request. Older
servers retain their existing browsing and visibility flows; metadata pencils
explain the missing current-server/consent requirement. This compatibility is
permanent while supported installations can have older server/client versions.
Deployment and installed-account adoption remain unknown until acceptance.

The existing local view file retains version 1 with an additive `photo_orders`
map. The additive `folder_formats` and `folder_orders` maps keep independent
folder presentation on this computer. Absent maps preserve oldest-first behavior
and old card-format choices. The local preference owner permanently supports
older version 1 files; no adoption or safe retirement is assumed. Folder covers
use the existing session-authorized thumbnail pool rather than an unscoped cache.
Public proof expiry, private-media authorization, revocation and cancellation
remain enforced; no offline permission is inferred from a saved thumbnail.
WinApp 1.4 uses the additive `cover-v1` photo-page header for a single current
cover descriptor with the ordinary validator/preload policy. A `cover_page:true`
reply must contain at most one photo and no continuation. On an older server,
the absent marker permanently selects the existing catalogue header for that
session after one passive retry; the old small page cannot silently discard
cache proofs and force repeated binary loads. The shelf probes all visible
session-authorized disk entries before starting serial metadata refreshes.
The shared theme draws the folder outside the selected image ratio.

Native title saves now use the shared guarded physical subtree mover under the
same grant transaction and writer lease. Its path model joins that transaction;
description/switch edits retain their existing field-only semantics. Root title,
path hashes and descendant paths change together. Confirmed rollback permits
physical restoration; ambiguous commit/readback or post-commit sidecar failure
does not authorize replay or an invented rollback. Existing `gallery:edit`
consent remains required; no new scope or schema is added. The WinApp catalogue
refreshes after a confirmed title save without discarding the visible editor.
Installed-client/server acceptance and real-host performance remain unverified
until a separate user review and deployment.
Unreadable files use the existing display default but refuse overwrite; a failed
save retains session intent with a visible warning. Both are permanent local
storage failure behavior. Vault scope indices 0–116 retain their original
meaning; new metadata-consent records append afterward. Tests pin both ranges.
No credentials, descriptions or view settings are migrated to the website.

## Administrator release mail

Owners: administrator authentication, translations and the completed updater
lifecycle. Existing nonempty `users.email` values are retained and receive the
default-enabled `release_email_notifications` preference without a migration.
Explicit OFF always wins. The password-reset transport wrapper retains its
enable and sender requirements; general account mail can use PHP's hosting
sender without enabling recovery. SMTP remains explicitly selected, never a
fallback chosen after PHP failure.

The saved `admin_interface_language.<user-id>` is additive metadata. An account
not yet observed by this implementation uses the installation language; a
missing/custom catalog entry uses English. Session-only translation consumers
without account/settings storage remain supported and cannot fail because mail
metadata could not be remembered. These are permanent defaults for absent
history and standalone consumers, not evidence that a schema inspection failed
or a message reached an inbox. Missing/unknown email schema suppresses automatic
mail and the normal reminder. Production adoption, actual hosting transport and
first installed-upgrade delivery are unverified until deployment acceptance.

## Identity linking and legacy uploads

- **Queue compatibility.** Both upload modes use [the durable queue](UPLOADER_QUEUE.md). Preserve version 1 exclusions/cutoff (zero is never a checkpoint); multiple unordered legacy pending paths require review. Version 2 binds generation order, exact target/scope, retry deadlines and the final scan barrier. Both versions accept either Windows separator direction while retaining case and lexical/source/owner checks. Recover reordered v2 `pending` only when verified item records and path counts agree, preserving Finish evidence. Portable reconciliation remains when notifications are unavailable. A changed historical source without a trusted original fingerprint requires review. Installed prevalence and recovery acceptance remain unknown.
- **Upload admission.** Bounded inventory/upload rate families retain authorization, content and global protections; charge atomic per-original work, per-request binding and one unit for older callers. Do not reset existing lock deadlines. Older servers without Retry-After use bounded backoff. An additive pre-storage 503 header or matching hash is never a durable receipt; unknown dispatch remains blocked without one. Preserve strict active nonce/version checks and idle helper tickets without capture continuation. Installed Windows and deployed hosts still need qualification.
- **Idle upgrade.** Bind idle intent before helper launch. An older idle ticket without a matching checkpoint is accepted only after Qt verifies profile admission. Retain the bridge while supported installations issue those tickets. Real installed fix acceptance is open.
- **Browser interoperability.** Use the truthful `PHPGalleryUploader` User-Agent. No provider exception, browser impersonation or relaxation of TLS, redirect, cache, type or authorization checks. Keep separate HTTP/transport and unavailable diagnostics. Classic upload does not prove linking readiness. Connect may default a scheme-less installation host/mount to HTTPS and suggest the saved API address without exposing its key. Keep exact issuer and direct localhost HTTP support; gallery choice follows consent.
- **Retry and observability.** Connect again cancels the previous listener, discards owned events and waits for worker exit before fresh approval. Keep the saved key/target; replace rolling credentials only after issuer/Admin/scope verification. Bounded Security events for request, session, claim, consent and initial exchange require diagnostic admission, log and rate storage. Keep fixed reason/status and attempt/exchange correlation; refresh reporting stays separate and diagnostic failure does not alter the protocol response.
- **Legacy profile and issuer.** A verified unmigrated API-key profile remains eligible for startup, ordinary restart and nonce-bound continuation. Pre-nonce helpers require explicit choice. Match issuer to the raw public request path rather than rewritten `SCRIPT_NAME`; preserve exact origin/mount, scheme requirements, legacy explicit issuer precedence, direct `public/index.php` support and verified public login/consent paths. Owner-only inspection can fall back to a safe public request with invalid issuance settings without granting new authority or changing grant ownership. Real upgraded-client, prevalence and rewritten-hosting acceptance remain open.

[Prior fixture and incident evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L339-L450) retains case-specific Qt/Tk results, response details and recorded unknowns.

**Linking readiness and classic uploads.** [The M1 owner](APP_LINKING_PHASE_0.md#experimental-linking-implementation-and-operating-prerequisites) retains version-1 discovery, exact issuer, separate secret and complete core schema, narrowing only the unavailable optional capability. Hashed request/PKCE needs no new migration. Handle is short-lived and grants no authority; authenticate Admin then bind via CSRF and show consent. Approve/Cancel alone starts one-use loopback. Older identity grants gain no listing; explicit list includes Admin private/unpublished, selection grants no upload, and upload scope is independently approved. Retain gallery-scoped classic `pgu_` auth/response and owner revocation across historical issuers only for the same Admin/database without extending bearer scope. Preserve actual mixed-version behavior until installed/deployed evidence proves retirement. M1 source and the cross-version HTTP pairs are archived below; installed support remains separate.

| Boundary | Compatibility to retain |
| --- | --- |
| Search and chooser | Two temporary expressly approved typeahead bundles fit original scope widths; use existing gallery/tag data. Grant/server absence or >10,000 catalog rows uses paged listing plus local title filter. Retain separate browse/upload/live worker bindings, exact issuer/account/scope checks and targeted expiry/unlink. Address-only recent history in `recent-gallery-links.json` holds ≤20, ranks verified switch first and restores account tree. Saved destination is fallback when older profiles have no browsing history. |
| Vault and renewal | macOS source launch uses login Keychain, suppresses dialogs on existing items, may restore verified transient approval only within original expiry. Inaccessible vault before refresh fence may permit explicit temporary approval without replacing stored credentials or enabling renewal; after attempted fence retain saved-link recovery. Compatible vault rotation is explicit rolling consent, identity-bound Keychain/Windows storage; older clients keep interactive approval. Use [Apple Keychain guidance](https://developer.apple.com/documentation/technotes/tn3137-on-mac-keychains); installed switching/vault prevalence remains unknown. |
| Ordinary Quit | Verified native mode/vault/restart target selection. Without accepted active checkpoint start disconnected; explicit legacy switch only. Credential-free `watcher-restart.json` retains profile/session/nonce/scope/target, filesystem checks and 24-hour age, independent of unchanged updater record. Drain accepted writers and close exact contextual key before capture continuation. On startup restore original issuer/grant and reverify account/gallery, then new contextual access for original FIFO/recorder. Restore partial consumption only while gate closed. Stop/Finish/unlink cancels; terminal/mismatched/expired/uncertain state cannot start new capture. Transient/forced exit requires explicit recovery. |
| Recovery integrity | Exact gallery/account under current approval, current and legacy journals including verified empty v2 before first scan. Keep terminal markers; diagnose failed phase separately from web approval, without secrets/paths/payloads, and retain latest failure and process shutdown phases. Temporarily unavailable checkpoint/gallery verification keeps bounded same-intent retry. Malformed, wrong scope/identity, revoked or cancelled stays terminal. Installed Windows/macOS and simulator acceptance remain open. |
| Profile reset | Missing `flights/watcher-profile.json` retains old shared preferences/destination. Confirmed reset creates isolated profile (supported in 1.5.7+); Qt 2.0.9 explicit Start takes precedence over old recovery and may rebind verified selection. Fresh scan preserves pre-existing files; retire queues/continuations/profile protections under Qt while preserving originals/flight data. No capture before mode readiness. Real provider/OneDrive and installed reset cause remain unknown. |
| Storage UI | Bound card/descendant by actual client and placement surfaces. Current native UI retains desktop/narrow/localized and DPI acceptance separately. Older Tk inset origin and verified 16-pixel overflow are historical, with cache/permission/quota rules unaffected. |
| Linked target | Verified first-run selection initializes settings then publishes separately; old key and URL remain distinct. Check pending work against saved destination even disconnected. Unbound previews own no target; dispatched/missing/corrupt binding blocks. Local unlink invalidates without choosing classic. Created-gallery shortcut requires original receipt lease, fresh exact status, current authority and separate target verification. Preserve lost-response/same-key resume evidence and pending installed/host acceptance. |
| Uncertain upload review | Observe exact source/gallery before operator review. Hash observes bytes without proving request or absence. Default No, retain marker/original/ZIP, block same bytes/path across restart and admit only unrelated eligible work. Review does not resend/delete. Original disposable HTTPS lost-reply fixture checks exact Import+Watcher and positive storage with unknown receipt, not activation. |
| Source deletion | Only Windows verified current successful transfer plus durable ack can delete enabled watched source. Missing/new preference ON, saved OFF stays. Native handle locks writers/replacement, verifies original identity/hash and deletes same opened file. Retain source on failure, uncertainty, remote inventory only, restart/replacement, busy/unavailable handle, manual Import and ZIP. Other platforms retain without path-only unlink; exact candidate disposable fixtures and real installed evidence distinct. |
| Profile storage | Fixed local Windows drive or owned local macOS volume, unredirected profile. macOS private file under native lock for second mode record; missing/mismatched copies refuse. Cannot detect whole-profile rollback/loss. Close incompatible older processes. No cross-process fence of external filesystem changes. |
| Settled state and locks | Per Watcher lifetime retain acknowledged exact path/digest/gallery. Changed bytes or restart recheck; inventory failure or expired grant stops original queue with reason. Retry from verified original binding. Explicit local close settles workers and records abandonment without erasing queue/photos/reports/history/credentials or deleting legacy key editor. V2 lock preserves legacy filename fence and binds OS lock; exact verified reopen after native process exit. Unverified/v1 requires inspection. No implied remote completion, uncertainty repair or power-loss proof. |
| HTTP variation | Same-host direct `http://localhost` with literal loopback endpoints, exact issuer/mount/port. Temporary and rolling grants stay scheme-bound, remote verified HTTPS and legacy offline HTTPS-only. Legacy absolute 30 days/idle seven days, rolling extends both seven days by authenticated use or rotation; retain consumed hashes at least seven days within 4,096 cap. Keep transient old-server approval, expiry/replay fixture and deployed Windows/mixed-version acceptance. Firefox claim requires site-root referrer under exact origin without redirect or path/query. MAMP FastCGI may strip bearer; keep `mod_setenvif` without bypassing controller verification until supported hosts guarantee forwarding. |

[Original fixtures, exact checkpoints and installed reports](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L451-L684) preserve source SHA/runs, local and reported Windows/macOS observations, older v1 lock archive validation and unproven host/device behavior.

[Original unintegrated two-copy mode and admission experiments](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L685-L708) record version-2 spelling, cooperation, loss/rollback limitations and Windows gaps. Use the current verified mode admission and target owners; the archived experiments confer no live permission.

The legacy `--once` path uses ConfigStore mode and the coordinator before scanning. Unavailable vault, ambiguous, linked or first-setup state returns nonzero before scanning; verified legacy and unmigrated legacy remain eligible. The in-process lease covers the scan, not GUI workers or other processes. Recheck mode before inventory/upload endpoint attempts and redirects. The precheck is not atomic with transmission; transport already in flight can finish. Preserve string `--config` spelling before `Path` conversion and check both path owners; `Path` callers provide converted spellings. Unmigrated legacy paths, including UNC, require no v2 binding. Neither spelling nor mode admission proves native file identity or qualifies aliases.

Legacy uploader requests carrying a gallery API key refuse redirects to another
host, an unapproved port, or from HTTPS to HTTP. Same-host redirects on the
same effective port and the standard HTTP-to-HTTPS upgrade remain eligible.
Installations relying on other redirects must update their configured URL;
their prevalence and real mixed-version impact are unknown. Existing direct
API-key uploads remain supported. Windows and deployed behavior require
qualification.

The GUI's legacy workers now use the shared mode owner and captured
configuration. An unavailable or mismatched mode refuses credential-bearing
work; settings changes can be refused while admitted work is active. Legacy
global path/hash history is retained but no longer authorizes a skip for a
different connection. Old jobs with unverified duplicate decisions require a
new preflight. Watched source-photo deletion and legacy source-ZIP deletion are
temporarily disabled; saved preferences are retained. Saved-key Finish now
holds an exact `legacy_revoke` work ticket across positive server confirmation
and its asynchronous GUI acknowledgement. Only that sole current ticket can
atomically become the existing configuration-save reservation. Every HTTP
attempt, including gateway retry, checkpoints the original configuration.
Operation, endpoint/key binding and opaque ConfigStore generation must match
before clearing the key. Ordinary Stop has no revoke authority and keeps the
key; a running Stop cannot be upgraded by toggling a flag. Failed/uncertain
local persistence remains an error without claiming rollback of server revoke
or clearing newer credentials. Restart never reconstructs revocation consent
or treats retained local credentials as proof the server key still works.
Linked revocation remains a distinct lifecycle. These restrictions affect existing users; prevalence
and Windows behavior are unknown. The separate experimental pgu journal is not
integrated and restart after an uncertain transfer is not crash-safe.

The active ConfigStore uses the configuration snapshot primitive for ordinary
loads, saves and migrations. A malformed or unverifiable configuration now
blocks startup instead of becoming defaults; a confirmed missing file retains
first-run behavior. Its 4 MiB document limit, single-link requirement and
positive device/inode checks can reject existing installations; their prevalence
and Windows behavior are unknown. Parent aliases and reparse points have not
been qualified. A readback is not an atomic CAS against older or unrelated
writers and does not establish power-loss durability. This does not integrate
the separate two-record upload-mode foundation or cure its restart fallback.

**Upload acknowledgment.** Require scanner insertion, current target row and observed single-link identity for each fresh original, including auto-rename. The single-image client requires one positive image ID plus `upload_evidence: fresh_insert_v1`. Older delegated servers, unusable inode identity and ambiguous evidence may leave an unresolved write after disk effects; legacy `pgu_` remains unchanged. Leases coordinate only cooperating app writers. Shell/FTP may race selection/move. Inode, size and second-resolution mtime may miss a same-size in-second rewrite; the receipt does not prove byte identity or durability. Mixed-version prevalence and retirement evidence remain unknown.

**Linked gallery creation.** [The linked-create owner](APP_LINKING_PHASE_0.md#experimental-gallery-creation-source) requires approved exact `galleries:create` scope and verified wide storage. Existing grants and classic keys gain no authority. Refuse conflicts, catalog drift, more than 10,000 catalog rows including the proposal, or a slug outside 128 attempts; these are count limits. Retain normal/listed, unscheduled defaults where available. Claim and intent retain ambiguity; status checks current ID/title/parent before target use. A stale UI result or matching gallery fields cannot consume a later receipt. Keep the key private. DB rollback cannot undo filesystem writes.

- Verify reservation migration before folder writes. A pending/malformed reservation globally blocks covered Admin in-place import, discovery moves/unmanaged deletion, picture copies, organizer moves, Trash move/restore, consistency repair/publication, ordinary Admin create and other linked create; unrelated paths can be blocked. On success clear the active path key with gallery and receipt. Picture cleanup needs writer-lease proof; failed organizer moves retain new destinations. Ownership observation and filesystem work are separate. Never clear uncertain/mkdir-attempted reservations (even after client close); manual recovery is not implemented. Proven pre-filesystem failure can atomically close after rollback and reauthorization. Missing storage permits legacy Admin behavior only with consistent reservation history; partial/unknown refuses. Classic uploads remain available.
- Old runtimes, lost-lease writers, unguarded paths, external writers, shared storage with separate DBs and inconsistent restores remain outside the guard. The global `LIMIT 1` bounds returned rows only; completed reservation history and scan cost can grow.
- Stage/read back intents and flush/read back receipts before exclusive publication. Verify identity/link count around publication and cleanup. An unused stage or stale lease can survive a crash; uncertain publication retains evidence. No unrelated-writer fence, Windows/hardlink qualification or crash-durable directory guarantee.
- Photos chooses the exact-request journal via a domain-separated digest of issuer, verified Admin, normalized title and direct parent under the shared profile lease. Keep existing record formats and the matching legacy path/key. Retain unrelated legacy evidence without blocking a new draft.
- Create recovers matching completed results automatically. After a lost reply allow one status read; a later submission of the same draft may resume once with the original key/inputs subject to pending/reservation and current identity guards. Consume confirmed Photos results without extra acknowledgement; cleanup failure preserves success and the key, as does a closed/replaced context. Verify management receipts independently for upload selection/dismissal without blocking other requests. Preserve corrupt evidence and show server ambiguity inline with editable draft. Explicit abandonment stores a permanent key tombstone even with possible filesystem effects; old unknown states must not replay.
- [Original source and test boundaries](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L748-L855) retain the portable and native fixture cases. Actual DB/HTTPS/Windows, installed migration, native power loss, hardlinks and restored ledgers remain outside demonstrated qualification. Keep legacy/manual upload paths.

- **Visibility recovery.** [The linked visibility owner](APP_LINKING_PHASE_0.md#visibility-mutation-recovery-boundary) preserves same-filesystem move/unlink without following descendant symlinks and rejects them in cross-filesystem Trash copies. V2 binds unchanged gallery columns and original/private/target sidecar hashes. Inspect read-only; exact review fingerprint permits eligible sidecar repair and marker retirement after synchronized readback, with no row/revision write. V1 is inspection-only. Each mutation requires approval and fresh confirmation; stale revision/schedule triggers read-only refresh without replay. Older servers lack the optional permission. See [exact candidate, PHP/MySQL HTTPS evidence and scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L856-L945); installed GUI, MariaDB, deployment, external writers and power loss remain unqualified.
- **Media scopes.** Live `galleries:list` Photos requires verified issuer, scope, role, grant and public export. Every ancestor of directly exported non-NSFW photos must be public, listed, normal access and non-NSFW. Retain legacy `media:read` and inline old-server refusal for listing links; `presentation:read` remains explicit. Use a larger configured derivative or existing public rendition if the smallest is missing, under the same byte limit. Separately approved `media:admin` requires live grant, schema and current Admin role, with transient restricted reads. Legacy/public scopes and additional explicit creation/visibility checks remain distinct. Deployment and mixed-version adoption are unknown.
- **Thumbnail batch.** [The wire/rollout owner](performance/issue_362_thumbnail_batch_v1.md) defines read-only bearer POST in existing authority with no new grant. `thumbnail_batch` is default ON only absent a saved 0/1 choice; prior env fallback is ON if unset/1 and OFF if 0/malformed. At most 32 photos, 8 MiB response, 4 MiB each and one buffered image; private/no-store and digest for integrity. Charge N to 600/IP, 3,600/global and 600/account per five minutes. Start at eight, permit sixteen after healthy groups, return to eight on slow/large/exception groups. Admin preload still opts in separately. Preserve single-path fallback for unverifiable originals, older versions and exceptional images, and the feature-off preference. Live FPM/proxy/HTTPS and installed usage remain unknown.
- **Older UI and upload.** Info falls back to direct inventory/descriptor when extended data is absent. Contextual Watcher requires verified key table; linked and classic remain on old servers. Preserve credential-free exact issuer/numeric gallery handoffs: `open_panel=1` opens existing editor drawer after web Admin auth; `open_online=1` resolves the canonical public URL under normal policy after login. Old servers use their ordinary editor. Hints confer no authority. Native/PHP/drawer fixtures and actual installed browser login/rendering are separate; mixed-version adoption unknown.

The native cache keeps its legacy flat object format and public-media admission.
Explicit retained galleries use separate hashed directories in the same cache
owner. They are excluded from ordinary LRU entry/byte limits and its flat scan
budget. Unpinning applies normal quota policy; failed copy preparation retains
the pinned originals. Pinning an unfinished preload preserves its preference
and successfully prepared entries without claiming complete coverage. Retention
never relaxes live-link checks or the default no-store/restricted-media rules.
Local availability is checked from authorized descriptors; it is not offline
authentication. Usage of retained galleries is unknown. Cache/worker fixtures
own quota, restart, failure and cancellation regression; native UI acceptance
is separate from hosted Python qualification.

Ordinary thumbnail bytes now have a separate child pool and independent
configurable shared 4-GiB default/262,144-entry quota; full/detail media and audio retain the main
1-GiB/4,096-entry pool. The canonical process/file lock and gallery pin/private
preload markers remain shared. New retained thumbnail filenames carry a fixed
rendition prefix; legacy unprefixed files are classified only when an exact
authorized thumbnail key is known. Lazy migration retains body, digest and
validation age. Contains/read/revalidate preserve path and no-follow checks.
Unpin capacity planning reserves every destination across both pools and
verifies them together before retained cleanup, so later copies cannot evict
earlier copies from the same conversion. Copy failure retains originals;
cleanup failure keeps the existing marker and remaining retained files for
recovery. Disk layout compatibility remains supported while prior caches exist;
usage is unknown and no older cache file is guessed from its opaque hash.

The Photos viewer uses bounded thumbnail RAM and the verified persistent disk
cache during scrolling. Its thumbnail identity is owned by the issuer/session,
gallery, photo, public eligibility, strong validator and private account.
Proof timestamps and row epochs authorize reuse only under the current session
proof; renewal preserves unchanged content while replacing that proof, and
expired or denied access cannot reuse the entry. Before individual photo reads,
the viewer coalesces expired visible-thumbnail renewal through the existing
bounded metadata-catalogue refresh. Public and eligible non-NSFW Admin media
use this path. Older servers and no-store responses retain their existing
authorized reads, with the existing single revision-interval retry bound
preventing refresh storms. Regression evidence uses synthetic media and isolated
temporary caches; installed-runtime acceptance remains a separate observation.

Preload diagnostics now share the pure Photos formatter with the native viewer.
Listing, local-cache, transfer and verification failures retain safe source and
response facts, and terminal events retain the actual counts. Background
preload facts survive an album change only within their exact approved session.
The host receives queued safe messages without worker calls into Tk. Optional
diagnostic callback failure cannot change the operation's outcome. Cache-policy
refusals expose only finite header decisions and bounded numeric metadata;
raw headers remain excluded. This diagnostic extension preserves the existing
wire protocol, cache admission, authorization and on-disk format. Current
production diagnostics identified repeated Cache-Control fields before image
decoding; their exact values and installed-client acceptance still require a
manual observation.

Native media accepts equivalent Cache-Control directives across repeated or
split fields, with exact cache markers, authorization and Vary checks retained.
Ordinary photo HTTP/cache reads and explicit preload still require private,
must-revalidate and an explicit 60-second age.
Additional ages cannot be shorter than 60 seconds, and never extend the local
60-second freshness cap. Unknown or conflicting directives do not grant disk
storage; existing no-store responses remain transient. Audio normalizes only
its equivalent private/no-cache policy. This permanent interoperability path
supports heterogeneous HTTP response formatting rather than a hosting vendor.
It follows the first-origin-age option with a stricter local cap described in
[RFC 9111](https://www.rfc-editor.org/rfc/rfc9111.html#section-4.2.1).
Production source diagnostics subsequently identified conditional HTTP 304
responses without the required cache marker. The transport still rejects those
responses. When a saved entry caused the conditional read, the media owner may
make one unconditional authorized read, sharing the existing legacy no-store
retry budget. It never accepts the rejected response as authority for cached
bytes. The new response passes the unchanged complete validation; encoding,
authorization, throttling, other failures and cancellation do not enter this
recovery path. This is permanent interoperability support for incomplete
conditional responses, not a server-specific exception. Focused session
regressions cover the retry budget and refusal boundaries; installed recovery
remains subject to manual verification.

**Photos catalogue and viewer.** Follow the [M5 owner](APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source). Keep the ten-page initial burst, then one page every five seconds through the same cursor/worker; errors stop automatic continuation until explicit retry. Cancel session/destroyed work. Bind optional snapshot to verified issuer, account and exact approved scope. Windows user-scoped DPAPI refuses redirected/nonlocal storage; POSIX requires private owned files. Invalid/unavailable evidence is a miss. Use one background reader and serialized latest-pending writer. Merge each successful page and confirmed creation atomically without removing unmounted rows. Clear the optional complete-tree revision for partial snapshots. Only a successful complete pass prunes and records that revision. Drain accepted immutable writes on ordinary exit with original identity, independently of network cancellation. Preserve format and existing snapshots. Toolbar refresh retains viewer selection/expansion, fences late generations and updates current titles/parents. UI batching retains unchanged rows, ordering, late parents, old v1 expansion preferences and current account scope. Cached metadata grants no access. Require fresh confirmation for new upload/create and independent media authorization. Installed performance and crash durability remain open.

- Before display, admit the exact current-session fresh create or recovered-status row for Watcher selection. Keep the current descriptor, live session, upload scope and visible refusal. Cached-only rows or stale/expired results remain ineligible. Platform and mixed-version acceptance remain open. Cancel delayed cache probes at immediate probe and on teardown; the historical Tcl case and separate timeout retain their original scope.
- Optional bounded `galleries:tree-v1` uses current authority and an account/scope-bound revision on the listing route. No new consent, schema or persisted server revision. Negotiate capability; unsupported, malformed, oversized, unavailable or transport failure falls back to paged reads over the prior snapshot. Denied auth/grant, rate limit and cancellation never enter fallback. Unchanged requires the exact retained revision. Log bounded operation/status/reason without titles, URLs or tokens. Keep the old-server path; real HTTP/installed and deployed usage remain separate.
- Tree activity reports actual lifecycle without estimated completion and stops on completion, failure, disconnection or destruction. Restore focus/actions while showing inline tips only after actual pointer hover. Observe missed Leave and clear queued help at dismissal. Installed Windows switching remains manual evidence.
- Grid traffic requests thumbnails only. Selected detail and adjacent reads belong to the open Lightbox. Explicit preload retains its independent thumbnail/detail scope. Close clears speculation and prevents new adjacent reads; fence results of still-running requests. Keep missing-thumbnail fallback, bounded bytes/pixels and matte/LANCZOS output. Give explicit reads and audio priority; a bounded initial thumbnail burst precedes the optional revision probe, which continuous viewport changes cannot indefinitely postpone.
- Coalesce viewport bursts, bound the retained adjacent-row band and release obsolete display work on refresh/teardown. Apply serialized ready results and decoded hits in bounded GUI slices without adding transport concurrency. Preserve foreground priority, exact media/cache/session gates and stale raster release. Resume transient cooldown only after its delay and prior physical completion; 429 stops admission until explicit Retry. Retain old media endpoints including web 1.0.3 without requiring backend additions. Keep bounded observer distinctions for scheduling, allocation, cache/admission, transport/renewal, decode and UI application. Real viewport latency and artifact correction remain unverified.

[Original fixture, hardware and historical Tk observations](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L1021-L1142) retain the exact baseline data and limits; current WinApp remains Qt only.

The same existing web 1.0.3 routes now support an independent public disk-only
thumbnail lane and a byte-bound decoded LRU sized for wide viewports. Owner:
`native_gallery_viewer.py` and the existing `LinkingSession` cache authority.
Private Admin bytes remain in the live-revalidation path. A miss falls back to
the existing serialized reader because stale, absent or ineligible local bytes
cannot establish access; this is permanent older-web support, not a new cache
permission. Visible-first eviction and refusal of full-cache speculative
overscan preserve recent history within 16 MiB/four-byte-pixel accounting and
256 entries. Retained Tk images still cover only the admitted row band.
The session transport may reuse one fully consumed HTTP/1.1 media connection
and verifying SSLContext, retaining both serialization gates. Its 15-second idle
bound is an initial resource policy. One stale borrowed GET can reconnect only
before a response; incomplete/rejected bodies and mutations are not replayed.
Server closure, deadlines and cancellation retain the original close/failure
path, permanently supporting hosts without keep-alive. Socket transfer and pool
epochs prevent a late former cancellation owner from closing a successor.
Explicit thumbnail-only preload covers a direct gallery without recursion,
uses current public cache proofs, yields to foreground demand and respects
429/Retry-After. It does not redefine full preload completion or private access.
Explicit preload now processes thumbnails in a single cache/transport pass;
final verification reuses only exact same-operation file witnesses with safe
ancestry, key/pool, identity, size and mutation-time checks. Publication records
opened-file metadata through the same API as verification, preserving Windows
creation/change-time semantics rather than comparing unlike timestamp sources.
Failed writes and
no-store replies supply no witness. FIFO replaces the existing one-slot gates
without increasing transport concurrency. Nonurgent warm/disk queues no longer
keep foreground yielding active. Listing/checks/waits retain immediate activity
and cancellation; counters distinguish current hits, processed and confirmed
publications. Metadata and thumbnail phase/counter scopes remain separate.
The ordinary pool's SQLite accounting is a rebuildable physical inventory hint,
not access or integrity proof. Dirty intent commits before filesystem changes;
incomplete or changed directory generations recover on a bounded cancelable
worker before quota admission. An inaccessible/corrupt index remains unavailable
and cannot admit ordinary writes. Legacy media files migrate lazily without
deletion or freshness renewal. Unknown installed mixed-version usage requires
continued support; no older file is inferred from its opaque hash. Cooperating
processes use the existing lock and atomic replacements. Arbitrary external
in-place cache edits are outside accounting guarantees. The storage widget uses
physical ordinary files including headers, excludes pins/detail/audio and never
implies offline authorization. The 16-MiB/256-item decoded bound is unchanged.
`photos.info_width` adds a defaulted version-1 layout field; old JSON remains
supported indefinitely. Optional process RAM is Windows working set or macOS
RSS, excluding children; per-process VRAM is unsupported, never a measured zero.
Existing native regressions cover these controls and retain safe aggregate
fixture measurements. Real hosting reuse, installed latency, affected-profile
source build identity and transient Windows scroll repaint remain unknown until
an agreed live test; the isolated settled-render fixture alone cannot retire
the embedded-widget renderer or establish an artifact fix.

**Photos metadata and display.** The thumbnail indicator totals ordinary and typed retained files with matching byte scope; its anchored detail separates ordinary quota and Keep preloaded. Retained statistics use bounded directory-generation observations, with unsafe/changed inventory unknown and authority-free. RAM is current Windows working set or macOS RSS, excluding children/GPU. Recent album metadata may mount within its original 60-second unexpired session proof with fresh server refresh; no client visibility filtering or cache authorization, equal rows renew from the new observation. Larger JPEG fallback uses a smaller decoder raster without changing tile safety. Legacy Watcher title identity needs verified saved upload binding, survives same-mode refresh and clears on credential/mode change; Photos browsing cannot create it. Current labels may use cached game detection; historical artifacts and saved UTC/recording settings keep identity and values, including when controls are hidden.

**Info, selection and decode.** Reuse the metadata owner, permission-filtered groups/formatter and one-minute bounded same-session LRU, invalidated on relevant changes. The single inspector keeps latest only, fences old session/gallery/selection and never fetches a full photo for grid selection. Double-click/Enter open existing Lightbox; fullscreen supports both cases without taking text/command bindings. Preserve selection/range limits and server auth. JPEG/MPO above display target reduces raster before RGB allocation and still enforces the 36-million-pixel cap. Preserve the 4096×3072 input-raster fixture and other-format bounds. Only pixel-budget refusal permits one authorized preview retry; auth, cancellation, throttling and corruption retain refusal. Keep transfer/decompression/render/cache bounds, stage/type/dimensions/bytes/reason without paths or exceptions. Load optional presentation after foreground and bounded first thumbnail work; absence (including 404) or error keeps photos and late results stay fenced. Green preload proves encoded storage, with installed macOS HDR, Windows/Linux boundaries and real latency open.

**Explicit Admin preload.** The [M5 owner](APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source) retains additive `media:admin-preload-v1`, descriptor fields and the fixed binary opt-in header. Preserve public validators and no-store handling; namespace private entries and intent by verified issuer/account. Maintain live generation/target/intent and complete non-NSFW ancestry proof. Verify schema; missing rows, cycles, unknown flags or denied authorization fail closed.

| Path | Proof and retention |
| --- | --- |
| Thumbnail reuse | Exact strong preload ETag inside the original 60-second proof window. Eligible viewed Admin thumbnails may persist in the ordinary account/issuer-bounded pool without a saved full-media opt-in only after a cacheable admin-v1 response plus digest. Thumbnail-only proof cannot authorize full media. Without account opt-in, no gallery pin bypasses quota. No-store/ineligible stays transient. |
| Ordinary full or preload | Require current authorization/context, verified digest and fresh HTTP response age within its 60-second bound. The existing 200/304 path can renew the age. Stale full preload needs revalidation beyond physical verification. |
| Viewer-only full snapshot | Explicit `use_preloaded_snapshot=True` (off by default outside full detail) plus saved full intent and authenticated catalogue proof with age `0 <= age < 60` seconds for exact issuer/account/gallery/photo, with hash-verified body. No body-age renewal or HTTP metadata rewrite. Renew catalogue for that photo group on expiry instead of refetching full body solely for age. Missing/corrupt files use normal read; decoded detail ≤15 seconds. |

Renewal, close, known rejection and opt-out invalidate reuse authority. Remote change after the last page is undetectable before a new authenticated observation. Stale or missing proof requires authenticated catalogue renewal before any saved-version display. Use only a newer real same-account/photo/strong-validator observation, with its epoch and recorded age; caller ages never extend it and removed cursor-range rows invalidate. No extra API, scope, migration or offline access. Keep WinApp 1.0.4/web 1.0.3 restricted transient support where capability is unavailable. Eligible interactive reads may negotiate the verified binary protocol before preload; saved full persistence still requires opt-in. Length/framing/validators and body integrity unchanged. Report bounded refusal stage without headers or response contents.

**Progress and precedence.** Foreground detail/page, then adjacent Lightbox, then grid; stale image work cancels and cancelled gate tickets withdraw without waiting for physical owner. Both preload modes yield before listings and images. Keep one network lane and freshness/byte bounds. Publish cache-confirmed complete-photo counts during transfer then reconcile; ordinary totals need not wait for retained/RAM totals. Adopt an in-flight prefetch for an identical selected image. Keep distinct detail/prefetch counters for cache, 304, body and bytes without identities. Real Windows private preload and macOS cold-load/renewal, recovered snapshot, counts and latency remain open.

[Original installed reports, benchmark samples and retired Tk dispatch/shortcut evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L1193-L1369) retain numbers and platform context. Shared requirements from the old UI remain: no merging/discarding domain events, acknowledgements, revocation or generation checks; live history order survives render coalescing, pending presentation cancels on shutdown, and shortcuts preserve text/command combinations. No additional transport or persistent format follows from the historical UI work.

**Approval and Admin mutations.** Explicit Admin Photos approval may upgrade the same saved rolling binding only after native vault/identity verification. Until then keep public grant permissions and old-server capability. Photo deletion uses approved `media:admin`; recheck live grant, issuer, role and complete batch under writer lease. Accept already-issued `media:delete`. Preserve the four-field visibility/media forms, manual refresh on older servers and revision selector for automatic refresh. [M5](APP_LINKING_PHASE_0.md#current-m5-media-and-presentation-source) owns detail/media. Over 16 MiB, use only an existing eligible display WebP/JPG within the same cap and verification. Otherwise detail is unavailable. Subgalleries default ON, list direct child cards and choose the first authorized direct thumbnail with neutral folder fallback. Keep bounded detail prefetch, original-frame toggle, wheel/trackpad zoom and F/F11 fullscreen controls. Native Qt owns current input/HDR and SDR fallback. [Original renderer, device, MAMP detail and capacity evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L1370-L1556) retains hosted/native gaps; authenticated HTTP and installed HDR still require evidence.

**Photo and audio forms.** Request up to 64 descriptors with `X-PHP-Gallery-Photo-Page: 64`; older servers and requests without the header retain eight and original cursors. Keep hash-only file identities, format and issuer/gallery/image/rendition binding. `X-PHP-Gallery-Photo-Cache: 1` requires `private, max-age=60, must-revalidate` and `Vary: Authorization, X-PHP-Gallery-Photo-Cache`. Refresh matching strong validator age without rewriting bytes; authorize once age expires. An opted-in current catalogue's strong ETag may confirm the matching public thumbnail file. Decoded thumbnails belong to the live session and require current page validation. Old no-store 304 permits one unconditional authorized read; refusal returns no stale body.

Audio requires `X-PHP-Gallery-Track-Cache: 1`, `private, no-cache` and `Vary: Authorization, X-PHP-Gallery-Track-Cache`; fetch the currently authorized playlist, verify `track_cache: true`, exact SHA-256, bytes and MIME before disk reuse. Old/downgraded playlist goes online. Use separate LRU pools, main 4,096 entries/1 GiB and ordinary thumbnail 262,144 entries/4 GiB configurable shared default. Persist no credentials/playlist metadata. Installed playback/deployment usage stays unknown.

**Optional metadata.** Expose coordinates only under effective EXIF map policy and verified GPS schema, with no paths/altitude. Preserve old shape if policy or data/schema is unavailable. Older clients accept optional fields and new clients accept old omission. Separate approved `gallery:read` exposes selected ID, title, revision, stored visibility/access/listing, without inherited access or older-grant expansion. Report an unsupported older server without lowering scope. A read may finish after concurrent revoke once authorized; Windows/HTTPS/DB qualification remains open.

**Legacy linking policy.** Keep explicit issuer/secret overrides in upgrades. Removing issuer may change binding, and removing secret changes pending request/rate keys unless identical bytes are provisioned. Install/update provisions a DB key only without override. Preserve independent `pgu_` credentials and HTTP regression. The scope migration widens four exact binary columns 64→255 B; verified short scopes accept either width per column including partial migration. Unknown metadata refuses. Wide readiness requires all four and grants nothing. DDL is replayable across separate tables; an older exact-width runtime may fail closed and narrowing is unsupported. Preserve stricter metadata wait limits, cap each wait at five seconds and verify restoration. The callback lock ends before recording the runner checkpoint. Actual upgrade/downgrade and mixed-DB adoption remain open.

**Saved-link and uncertain transfers.** Offline rotation requires explicit approval; saved Windows secret belongs to current user Credential Manager, with issuer/account/scope only in binding. Manual reconnect serializes one rotation, identity verification and vault write with lock and pending fence. Failed/unknown write blocks old reuse. Local forget removes credential/binding without remote revoke or mandatory session close; separate legacy key remains. Keep Windows/crash qualification gaps.

Follow [queue recovery](UPLOADER_QUEUE.md). Target-bound history and exclusive lock exclude unrelated records. A successful reply replaces write-ahead uncertainty only for same positive attempt, unchanged source identity/hash, exact prior state and no prior receipt, with one uploaded image, nonnegative scan count, positive image ID and server gallery/`fresh_insert_v1` checks. Unknown/lost replies, hashes and inventory cannot clear it. Permit one explicit dispatch for the same verified FIFO head after inspected source/nonduplicate, consuming approval before dispatch and rechecking target/session/mode/scope/source. No automatic replay/deletion or exactly-once evidence. Linked flight raw data remain local; only explicitly authorized [same-gallery PDF delivery](#linked-flight-report-delivery-and-document-titles) may send retained editions. Never borrow classic AI/PDF credentials. A bounded server evidence probe reports observable file bytes only: present cannot prove registration, unknown cannot prove absence or retry authority. Client use is pending. App leases cannot fence external filesystem changes and cooperative scan budgets only check between calls. Keep real filesystem/proxy/mixed-version/installed Windows and deployment acceptance open.

## Gallery root filesystem aliases

`gallery_filesystem_path_inside_root` keeps configured gallery roots usable
when the operating system resolves an alias, such as macOS `/var` to
`/private/var`. For a missing leaf, it checks the resolved existing parent
against the resolved root; unresolved existing entries and parents outside
the root are refused. This supports existing configurations permanently;
the number using aliased roots is unknown. These observations do not prevent
another process from changing a filesystem ancestor afterward. The
`image_path_symlink_containment_test.php` fixture covers aliases and escape
attempts where symlink creation is available; hosted and live-platform
results must be reported separately.

The Admin tag sidecar repair keeps following symbolic links to existing files
inside the configured gallery root. Targets outside that root, or targets whose
containment cannot be verified, interrupt the repair before its completion
checkpoint. This repair still reads the legacy `gallery_path` configuration
key, while the documented example and operational defaults use `galleries_root`.
When the legacy key is absent, the repair can return without scanning and the
Admin controller can still record its completion checkpoint. The number of
affected installations, their existing checkpoints and usage of the legacy key
are unknown. Do not silently substitute the current root: that could initiate
new bulk writes. A separate transition needs usage and checkpoint evidence,
an explicit repair plan with bounded marker-aware preflight under the shared
writer lease, safe handling of supported links and a retryable completion
checkpoint. No retirement of the legacy path is justified yet. The repair
rechecks target identity and original bytes on a non-truncating write handle.
Unlike the former unrestricted writer, it refuses sidecars with multiple hard
links or an unavailable positive inode identity; in-root symbolic links to a
single-link file remain supported. Prevalence of hard-linked sidecars and
storage without usable inode identities is unknown; retain this safety boundary
until evidence and an equally safe compatibility method justify changing it.
It does not atomically exclude concurrent external filesystem changes, including
edits to the same inode after the comparison. An error or interruption after
truncation can leave partial bytes; decoding and re-encoding the entire JSON
document can change formatting and numeric representation. It does not provide
visibility-marker recovery.

## WinApp native text and display scaling

- **Locale and local layout.** `ui-language.json` retains per-user selection, then reads legacy `flights/preferences.json`, then English. Invalid catalogs open English without erasing choice. Keep website and per-PDF locale independent. Save trusted Photos width, never unmapped/restoring defaults. Invalid geometry falls back to bounded placement without touching credentials or queues. Version-1 `folder_splits` retains canonical decimal-string keys per verified account/site/gallery and 100..800 thousandths in `.view.json`. Older files fall back to automatic compact layout, preserve splits on other updates and never overwrite unreadable/malformed state. Native and portable fixture scopes remain distinct; verified host restore requires no network.
- **Transport and thumbnail policy.** Wait for the single linking worker inside the caller deadline; cancellation/DNS holds admission to physical completion, with no replacement overlap. Keep the saved steady thumbnail limit (default 32 on missing/damaged preference), initial/downshift eight, and single-read fallback for mixed servers. Deployment prevalence and physical timing remain open.
- **Superseded display implementation.** [Original Windows/Tk rendering and scaling evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L1597-L1768) preserves font ordering, clipping, artwork, geometry and native fallback conditions as recorded. Current [Qt runtime](WINAPP_GUI_BACKENDS.md) owns usable native focus/resize and preserves bounded presentation and installed-device gaps. The old implementation gives no Tk execution authority.

## WinApp update process exit

Use [WinApp update flow](../winapp/README.md#updating-the-windows-application). Retain verified download/path/helper readiness/runtime fingerprint/installed version checks. Watcher pauses between acknowledged items and flushes recorder before helper; unresolved activity postpones after 120 seconds. Preserve original profile, exact scope/target/session and file boundary in the one-use checkpoint. Durable consumption precedes worker admission. Stop/Quit, changed scope/target, invalid or ambiguous evidence and unknown upload gain no auto-continuation. The independent game-presence observer gains no checkpoint authority.

| Boundary | Compatibility |
| --- | --- |
| Helper exit and Force Quit | Hold verified handles through running/exiting/exited/unknown states. Exhaustive fresh snapshot and signaled handles establish closure; probe failure keeps installer/session pending. Offer explicit Force Quit after 30 seconds, using registered directory, launcher identity and same Windows account/session/process object, even after reopening termination access. Keep original user and independent elevated occupancy/ownership/replacement checks. |
| Older helper | If it aborts before Setup opens, the verified public installer may run once after closing the uploader over its same installation. A manual install does not authorize auto-resume. Missing intent/nonce permits explicit Resume only after verified version transition, exact installer bytes, fresh helper markers and unambiguous API session without interrupted accepted upload. Preserve credentials/files; Abandon is separate. |
| Setup start and restart | Definitive `ShellExecuteExW` refusal, including UAC cancellation, permits guarded original runtime restart only with entire original fingerprint. Started but unobservable Setup remains fenced. Helper owns normal feedback, Windows owns prompt/elevation. |
| Retained targets and terminal archives | Standalone linked marker stays bound to original target across startup/restart, including awaiting confirmation. The current Qt picker retains explicit review; auto-continuation requires the original verified transfer boundary. Qt accepts old local-only stopped recordings with completed/abandoned plan and exact frozen schema-2 journal, excluding that closed plan from scheduler. Preserve useful old archives; fixture refuses altered/foreign/unfrozen state and carries distinct uncertain upload. |
| Support diagnostics | Keep fixed transport causes/source sites, original failure alongside cleanup warning, and last failure after future success. No credentials in URL, body, raw exception or path. Cleanup warning grants no deletion authority. |

[Original native update evidence and acceptance scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L1597-L1768) preserves exact installed-profile fixtures and gaps. Actual upgrade, rollback, power loss and native display remain independent from hosted/source checks.

## Consistency evidence and imported disk names

Consistency inspection permanently retains explicit unknown/manual findings for
unavailable/refused decoders, ambiguous legacy derivative ownership and content
similarity. A path-derived naming hash is not content provenance. The RGB review
threshold is heuristic; production false-positive/negative rates are unknown.
It never authorizes automatic replacement or orphan deletion. Supported legacy
JPG caches remain recognized even when current generation policy prefers WebP.

Import now rejects conflicting sidecar naming authority, retaining readable
titles only when their sanitized identity agrees with disk. Newly imported
physical leaves are canonicalized through the existing guarded subtree mover;
occupied destinations refuse the import. Existing unrelated legacy discrepancies
remain until explicit consistency repair. Regression evidence is owned by the
consistency model fixture and disposable HTTP import/repair journey; source
implementation does not establish production data health or every codec.
Completed successful repair checkpoints retain a reusable remaining-finding
list. Older completed jobs adopt the same behavior from their server-owned
queue; no fresh photo/disk scan is required. Only confirmed task findings are
removed; manual, unselected and failed work remains. Exported receipts persist.
New batch admission requires the current sequence to prevent delayed replay.
Catalog/source leases still refuse external changes; interruption remains
explicit uncertainty rather than automatic write replay.
Consistency thumbnail repairs permanently require the configured browser
pipeline and supported browser decoders. Missing capabilities or unsupported
RAW/HEIC sources stay explicit failures; no automatic server generation is
permitted. Existing System tools retain their explicit server/browser choice.
Ticket ownership, source checksum, upload acknowledgements and persisted-file
verification protect resume after uncertainty. Hosted HTTP/Node fixtures own
regression evidence; codec prevalence and production throughput remain unknown.
Shared updater error reduction remains available through the lightweight job
reader and native legacy worker includes. References, safe messages, exception
identity and retry classification are unchanged. Only explicit installer owners
acquire the full worker; optional subsystem diagnostics retain unknown values
when that owner is absent. Runtime-plan and discovery-budget regressions protect
both lazy public reads and complete Admin/background loading.

## WinApp gallery title metadata

The authenticated upload inventory response exposes additive `gallery_title`
metadata independently of `gallery_folder`. WinApp keeps the physical identity
for existing consumers and uses the title for presentation. CMS title saves
derive the physical leaf with the existing slug sanitizer and move the subtree.
The root title and path map commit together. A repeated title can use a
numbered sibling on create or rename, and the existing display-title and path
fields carry the two values. An existing compatible suffix remains valid during
subsequent saves, imports and consistency checks. The connection test and
import preflight refresh both values. `GalleryIdentityLabel` retains
the folder leaf when older servers omit the title; installed server-version
usage is unknown, so this compatibility fallback remains supported. A renamed
human-readable title requires the updated inventory API. No schema or access
policy
changes, public-page scraping or additional network requests are introduced.

## WinApp optional game context

`game_presence.py` owns label selection: SimConnect first only with a running
current-account MSFS 2020/2024 process, then offline exact
process rules restricted by `windows_game_processes.py` to the current account's
SID and existing limited query rights. Missing/denied APIs, catalogs or
identities,
unknown games and ambiguous matches permanently retain general game wording;
they never gate watching, reports or key handling. The shared
`windows_game_processes.msfs_running` gate restricts new presence, photo GPS,
recorder and UTC connections to `FlightSimulator.exe` and
`FlightSimulator2024.exe`; denied inspection skips native work silently.
This intentionally excludes other SimConnect-compatible games. Established
recorder/UTC handles keep their native exit handling. Verify live MSFS start/exit and the absence of warnings on target PCs with installed evidence.
The bundled
Discord snapshot is incomplete; profile JSON additions require no app rebuild.
These fallbacks support ordinary games and PCs without SimConnect. No usage
evidence justifies retirement. Hosted fixtures own deterministic behavior.
SimBrief controls follow cached flight detection without
unloading plans, and local abandonment uses matching game/flight vocabulary.
Live simulator transitions and the revised control layout remain manual checks.

## Gallery photo-card format and Display transport compatibility

The physical-gallery photo-card format defaults to the existing responsive
layout (4:3 desktop, square narrow cards). `gallery_grid.php` owns this
permanently supported default: unset or malformed stored/imported metadata
must not change existing galleries. Explicit selections affect photo previews
only; originals, lightbox and cover cards retain their existing behavior.
Both responsive and progressive picture structures consume the same crop slot.
gallery.json/Trash preserve explicit formats and legacy snapshots use default.
Display switches keep the native full-form fallback without JavaScript;
enhanced writes use revision ownership, canonical completion and no automatic
retry after uncertainty. Usage across deployed galleries is unknown. Hosted
format/editor/browser/HTTP regressions own future evidence; BASIC is source
feedback only, and desktop/narrow visual confirmation remains a separate check.
The compact editor owns native disclosure support when the browser lacks the
Popover API. Keep that fallback for ordinary help access; no browser-usage
evidence currently justifies retiring it.

## Lightbox content fit and original-frame support

Owners: `lightbox.js` and `lightbox-zoom-model.js`. Content fit is a
browser-only
enhancement of the existing viewer. Missing Canvas support, denied/tainted pixel
reads and differently framed derivatives permanently use the full frame.
Uncertain edges keep their extent while independently proven borders can fit.
No CORS/access policy or protected-media URL is
changed. Downloads, thumbnails, stored originals and no-JavaScript links retain
their existing behavior. This capability fallback has no planned retirement;
browser/device usage is unknown.

The detector uses at most 256 by 256 sampled pixels (256 KiB RGBA), three-line
minimum bands, at most 30% trim per edge and at least 40% retained per axis.
Each line requires opaque channels at most 20, mean at most 12 and standard
deviation at most 6. Two content lines need at least 35% pixels at level 40 or
above. Matching opposite bands (within two sampled pixels) permit darker
transitions even when neither edge passes that strict test: a dim transition
needs at least 15% pixels at level 24 or above and a level range of at least 12
on each of four lines. The range requirement
retains flat dark fades. With matching bands, at least one edge must pass one
of those transition tests independently. It may corroborate an opposite flat
or sparsely lit edge only when its mean rises by at least 12 byte levels above
the immediately adjacent matte line on each of four content lines. This step
starts at the boundary without the two-line ramp allowance. Two unqualified
mean steps cannot corroborate each other; uniform dim frames, gradual dark
boundaries and unmatched dim edges retain their existing protection.
Up to two dim boundary lines may precede a strict or dim transition window;
those lines remain inside the crop. Decisions
are per edge, so an uncertain natural dark side does not reject valid top/bottom
bands. Text remains visible; an uncertain caption edge can remain in full while
the opposite matte fits. A genuinely black
photographic background may still resemble a matte. The original-frame toggle
remains available even when no matte is found. It retains the session selection
across navigation and resets zoom on a deliberate mode change.

An incomplete axis additionally probes opaque bands with mean at most 4,
retaining the ordinary channel ceiling 20 and deviation limit 6. Matching
independently measured widths (within two sampled pixels) are only a symmetry
hint: each cut must raise the mean at least six levels
above its adjacent exterior line on each of four content lines. At least one
cut must also show 15% pixels at level 12 or above and a range of at least 12
on all four lines, starting at the same boundary without a ramp. This stricter
exterior model localizes the black-to-near-black step that the ordinary band
scan can absorb. Keeping the channel/noise limits while tightening the mean
tolerates isolated compression specks at a blended boundary. No missing or
unequal opposite band is invented, two uniform dim edges cannot corroborate
each other, and the ordinary asymmetric path
remains supported. Sampling, cache and trim limits are unchanged.

When that stricter pair fails and its widths differ, one shared candidate may
retry at the larger measured width. The existing two-pixel tolerance bounds
the refinement; each original band scan must already admit every additional
line under the unchanged opacity, channel, mean and deviation limits. Both
four-line immediate mean steps and the spatial-texture requirement are then
rechecked at the new cut, with no ramp allowance. A gradual brightness ramp,
an excessive width difference or a nonblack intermediate line cannot authorize
this refinement. Independently proven asymmetric edges remain supported.

### Detector evidence and verification

- Keep the 64-rectangle cache free of pixels. Clear it on setup teardown or reload.
- Retain model cases across both axes/orientations: dark/black/transparent and uniform frames, asymmetric and four-sided mattes, subtitles, bright/dim and flat pairs, sparse illumination, compression noise, absent/unequal bands, isolated points and gradual transitions. Keep the 0059 public/local WebP boundary pair, one/two blended lines, excessive depth and nonblack contamination.
- Retain compressed browser fixtures for JPEG and the two synthetic lossy WebP encodings. Exercise fitting/override/zoom/fullscreen/cache and refused pixel reads, including both-layer fades, starfield and flat dark interior.
- [Exact concert and Mass Effect 0078/0079, 0003/0004, 0051–0053 and 0059 observations](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/COMPATIBILITY_LIFECYCLE.md#L1925-L2013) retain preview/original distinctions, crop geometry, timing, media provenance and the captured-HTML/model-substitution limitations. Actual samples remain local diagnostics. No live-installation, hosted FULL, broad dark-scene/encoder, real-phone/low-end, or assistive-technology acceptance follows. Original-frame support remains permanent.

Manual and slideshow transitions retain outgoing crop geometry during loading.
Target geometry is prepared without a visible full-frame intermediate. The
incoming cover overrides global image maxima, which otherwise shrank its
full-source box in fullscreen and misaligned the crop. Both layers now fade,
so exposed old content outside a differently shaped incoming image does not
disappear abruptly. Cancellation restores opacity only for its owning cover;
viewport/map/fullscreen changes and final decode remeasure the target.
Complementary fades now use `plus-lighter` on the incoming cover. Normal
source-over alpha compositing attenuated the outgoing image twice, producing a
25% brightness dip at equal half opacity. Additive light preserves the intended
weighted blend while retaining the exposed-edge fade for different geometries.
The cover now belongs to the transparent, isolated figure containing the live
stage. Isolating only the outer overlay included its background in the additive
blend: an actual local slideshow's opaque cover was about 5 sRGB levels brighter
than the stable image at identical geometry. Removing it caused a second pulse.
The local 37-to-38 sequence was captured before and after this correction with
an empty soundtrack. Its mean end-of-fade color difference fell from about
5 levels to below 0.3 levels; image resampling still differs at individual
edges.
The existing Chromium owner also compares screenshot patches before/after real
automatic cropped-to-original and original-to-cropped handoffs at 1440x900 and
390x844. Its decode acknowledgement gate holds the fully opaque cover for a
capture, then releases the unchanged production commit. The one-level channel
tolerance admits raster rounding without admitting the observed background jump.
The decorated manual 3D carousel permanently retains the outer cover: its
perspective changes fixed-position coordinates and its raised stage would hide
an inner cover. The shared lightbox owner keeps that existing presentation path;
slideshow disables these decorations and uses the isolated figure in every mode.
The CSS lightbox owner permanently retains ordinary opacity compositing in
engines without this blend mode; there is no browser usage evidence authorizing
removal of that fallback. The content-fit browser fixture checks the real
computed blend mode and transparent isolation during manual and slideshow
transitions. Broader GPU and
real-device brightness acceptance remains manual coverage.
The actual local 6-to-7 transition was inspected with the soundtrack explicitly
disabled: outgoing/incoming opacity was about 0.795/0.205 during the blend.
The focused fixture passed manual and automatic transitions, including a narrow
viewport change during the fade. Real-phone performance and broader geometry
corpora remain manual coverage; these local observations do not qualify FULL.

## Retained modal isolation during slideshow

Owner: `public/assets/gallery-modules/public-modal-lifecycle.js`. Reconcile
the intended sibling set across automatic navigation and child-list changes:
unchanged branches retain isolation without writes, removed/moved branches are
restored before new baselines are captured, and new branches are isolated.
Pre-existing inert state and nested editor/map focus remain supported.

The native `::backdrop` matches the opaque `#050505` shell. Keep actual display/GPU acceptance as separate manual coverage.
Touch swipe styling also retains the incoming opacity transition instead of
replacing it with transform-only timing. Existing CSS fullscreen fallback and
image access, decoding, crop and cancellation owners remain supported.

The public UX owner verifies zero retained-background writes, including actual
navigation, cover-like child changes and nested/moved layers. The lightbox
browser owner uses selected public/mobile production styles, not the full
authenticated bundle or generated Theme/custom CSS. It checks shell DOM
geometry/computed isolation every animation frame and compares a corner
backdrop pixel patch at a paused fade and handoff, including trusted manual S
native entry, CSS fallback and touch. Actual Smart Gallery acceptance remains
separate. Local negative/positive browser checks do not replace hosted
exact-candidate qualification.

Reconcile Smart source metadata links without mutation when the source is unchanged.
Fullscreen additionally marks covered page branches to suppress painting with
CSS visibility while preserving layout. Marker restoration is separate from
inert state, protects newer modal paths and native dialog hosts, and runs on
fullscreen class changes, exit and teardown. Native and touch fixtures include populated Smart source links
and explicit background-paint checks alongside existing physical-gallery lanes.

## Lightbox fullscreen exit and split-map lifetime

Owner: `public/assets/gallery-modules/lightbox.js`. Native browser fullscreen
exit can consume Escape without delivering a page keydown. Both that event
and the explicit F/control exit use the same normal-viewer cleanup: dispose
Leaflet and its resize observer, hide split controls, clear fitted-map geometry
and unavailable state, cancel map-photo selection and stop the slideshow.
CSS/mobile fullscreen remains supported; page-delivered Escape leaves that
shell with the same cleanup. M retains independent map toggling.

Split-map payload, Leaflet-load and layout continuations retain a render
generation. Closing the split invalidates their generation, including across
rapid fullscreen exit/reentry, so late completion cannot reopen the pane.
The existing native-refusal CSS fallback is permanent capability support;
supported-browser/version usage remains unknown and no retirement is proposed.
The registered browser fixture covers exit-event cleanup, CSS Escape and
late runtime completion with synthetic media and a Leaflet boundary.
Real browser-chrome Escape, mobile devices and production acceptance require
manual verification; synthetic fullscreen events do not prove those paths.

## Telemetry preference transports

Standalone report delivery keeps its existing Admin-only URL, segment filters,
HTML body and safe suggested filename. Its controller now sends private,
no-store inline HTML so the Reports link remains visible in the browser's new
tab. The former forced-attachment disposition conflicted with that documented
interaction. HTTP clients can still read/save the same HTML response; native
links also work without scripts. Schema failure status/text remains unchanged.

Overview navigation uses existing public photo/gallery URL owners and their
normal access checks. Its telemetry service uses central schema inspection to
verify route/cache-identity columns before the model reads them. Unverified
columns leave ranking names unlinked and preserve the original read-only
counts; do not guess a different public image slug. This remains permanent
support for pre-path installs and transient observation failures; current
deployment/version usage is unknown. The controller owns link preparation.
Daily SVGs and the native daily-data disclosure work without JavaScript.
Missing date rows and absent retained session-day rows remain gaps, while
observed zero counters retain their zero baseline. Independent retention may
leave headline totals without corresponding daily detail.
Preview icons permanently reuse the Images editor's hover/focus/click/Escape
owner and ordinary thumbnail serving. With no script, native photo/gallery
name links remain available; preview enhancement usage is unknown. Opening a
preview requests a bounded derivative and retains existing media protections.

The telemetry controller and `admin-telemetry-workspace.js` enhance one-key
native forms with immediate, authenticated CSRF-protected saves. Confirmed
readback supplies canonical values; unavailable readback, timeout or malformed
completion locks only that form and offers passive reload without write retry.
The unchanged complete-form POST remains supported for existing consumers.
Native scoped Save forms and help disclosures permanently support no-script
and missing-Popover environments. Usage of those environments is unknown; no
retirement cutoff is inferred. Isolated controller/browser fixtures cover the
transport states; real devices, assistive technology and production acceptance
remain separate from hosted qualification. Rollup/purge keeps its explicit POST
and existing storage/service safety boundaries.

## Trash preferences and confirmation support

`admin_trash.php` and `admin-trash.js` own the compact preference form and its
native help disclosures. With JavaScript, the existing authenticated POST/CSRF
settings route saves both switches and numeric fields together, then reads the
canonical Trash fragment so deadline/pause evidence stays aligned. A guarded
refusal returns persisted values. A lost/malformed response or failed follow-up
read locks Trash controls and offers only passive reconciliation; no write is
replayed or presumed rolled back. Existing fresh-retention rearming and schema
guards remain with the service. Restore, purge and Empty Trash keep their
independent confirmations and bounded lifecycle workflows.

Without JavaScript, the classic Save/POST and native help remain permanent
supported transports. Popover enhancement is optional; unsupported browsers
retain readable inline disclosure content. Older-browser/no-script usage is
unknown, so there is no retirement cutoff. Desktop/narrow preview does not prove
real-device, assistive-technology, failure-path or destructive acceptance. The
registered rendering/browser fixtures own isolated regression coverage; hosted
FULL and disposable-installation lifecycle acceptance remain separate evidence.

## Dashboard compact help and action labels

The dashboard views and `admin-dashboard-workspace.js` own the compact
Maintenance Content pilot. Its server-rendered question marks are native
disclosures. JavaScript promotes only their help bodies to native auto-popovers
when supported, preserving Escape/outside-click dismissal and trigger focus.
Absent JavaScript or Popover API support, native disclosures remain usable.
Without JavaScript, explicit Save/POST forms remain the permanent compatibility
transport; enhanced switches save immediately with visible feedback, serializing
each form. Unknown completion blocks further writes until a passive reload and
never replays a possibly completed mutation. JSON refusals reconcile
authoritative
values without bypassing authentication, CSRF, capabilities or GPS schema gates.
The existing domain controllers own both transports; independent GPS override
reset and path regeneration keep their explicit workflows. Canonical factory
metadata is shared with the Settings registry and adds no schema/storage probe.
Older-browser usage is unknown, so no retirement cutoff is inferred.
Local acceptance covers density, help/viewport bounds and Public search
OFF/reload/ON with its original value restored. Hosted fixtures additionally
cover refusal, coupled crawler values and lost responses. No-script paths,
other persistent local settings, real devices and production remain unverified.

## Central Settings contextual help

Settings owns the native light-dismiss help in `admin_settings.php`,
`admin-settings-workspace.js` and `admin-feature-settings.css`. Browsers without
popover support permanently receive inline descriptions and no inert question
marks. This presentation fallback preserves help and native forms without
requiring JavaScript or changing persistence. Usage of older browsers is
unknown;
there is no version-based retirement. Desktop/narrow acceptance covers native
popover positioning, Escape, outside-click dismissal and switch label geometry.
The unsupported-browser fallback and system forced-color rendering have source
review only; real-device and production acceptance remain unverified.

## Admin feature autosave and complete-form support

The feature-policy service permanently supports the complete revisioned Admin
form for direct requests and browsers without JavaScript. Scoped autosave
preserves absent preferences instead of applying complete-form OFF semantics.
Both transports use the same canonical setters, authentication, CSRF and
registry revision. The compatibility owner is `feature_flags/admin.php` and the
Admin Features controller/view; removal would require evidence that supported
non-JavaScript/direct-form consumers no longer exist. Usage is currently
unknown, so support is retained. Factory reset uses new-installation defaults
where declared and changes masters only; no schema or subordinate-setting
reset is introduced. Partial domain failures reconcile persisted health, and a
lost response requires a passive read without automatic mutation replay.
Local acceptance covered save/reload, dependency recovery and factory reset
with the original preferences restored. Hosted PHP/HTTP/browser contracts cover
scoped preservation, adverse requests, fresh defaults and lost-response reads;
production deployment remains unverified until installation.

## Failed updater jobs

Use [the updater owner](AUTOUPDATE.md#recovery-admission) for explicit Admin, FTP, background and Advanced commit recovery. Preserve prior source, preferences, backups, markers and job history. Current updater admits ordinary traffic independently; active pointer, start lock and worker locks serialize installers. [Live file replacement](AUTOUPDATE.md#live-file-replacement) owns intact per-file publication, same immutable package replay and privacy of jobs, backups and migration evidence. Earlier compatibility callers remain supported while mixed overlays can run.

| Boundary | Compatibility, exception and retained proof |
| --- | --- |
| Explicit recovery | Explicit Admin selection and confirmation precede Reset/Finish FTP and same-version overwrite. Reset/Finish FTP and Install stable use the start lock and affected predecessor worker locks. Save the replacement and identical marker receipts before canceling predecessor jobs and switching the active pointer. Ordinary traffic stays admitted. If a legacy host requires reader isolation during external repair, arrange it outside the updater. Same-version stable overwrites declared files. Enabled manifest findings are warnings with relative file/hash or metadata owner/reference, while staging pins actual source bytes and safe paths/required files remain enforced. Preserve `APPLICATION_UPDATE_PACKAGE_INTEGRITY_ENABLED = false` until explicitly enabled; copy hashes, obsolete-file policy and backup/DB proof stay distinct. Forward migration only, no automatic DB rollback or replay over a newer overlay. |
| Retry and stale jobs | Three transient retries with 60/120/240 s backoff and eligible restoration under provider waits. After last failure, cron/eligible visit may release stopped pre-activation ownership after 30 minutes only with original-byte evidence of no live-write intent. Retain all artifacts, checkpoints and receipts. Same validated artifact can resume immediately thereafter, deterministic invalid stays excluded, newer stable can be discovered. After live-write intent keep forward-only ownership. Killed manual slice uses separate ten-minute inspection; ordinary paused job stays with Admin/API. An admitted failed-job retry can finish later slices under original trigger. |
| Identity and compatibility | Full trusted GitHub commit and staged identity for new jobs; optional complete core-policy verification only when enabled. Non-core resources and original snapshots retain raw SHA-256 and canonical package policy. Legacy moving-branch jobs cannot select replacements; `F05D71A153A2` remains non-retryable despite a legacy flag. Legacy manifest reader serves only persisted legacy jobs. Preserve direct CLI English fallback and four Admin catalogs. Lightweight server-policy reconciliation keeps default bootstrap root; full updater passes verified root. |
| Private markers and mixed requests | Preserve `maintenance.lock` and old private marker names outside distributable files. Public admission ignores them; successful responses retire root file if permissions allow. Explicit recovery preserves and can retire remaining accessible private bytes. Later manual overlay takes precedence. Retain early-runtime compatibility for older requests/workers while mixed overlays are supported. |
| First-hop recovery | Publishing code cannot repair an older downloader until it installs it. Use [full forward FTP repair](AUTOUPDATE.md#overwrite-only-ftp-completion) for a stuck old version. Copying updater files, retargeting a job or restoring files cannot establish DB compatibility. Actual production failed checkpoints, live installation data, external writers and supported legacy prevalence remain unverified. |

[Original 0.144.1 and 0.144.4 incident, fixtures and acceptance scopes](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L2162-L2268) retain the CSS/manifest observations, lock/takeover and rename interruptions, old marker paths and real SQL coverage.

## Browser-local Admin navigation

- Owner: the shared Admin chrome view, `admin-navigation.js` and
  `admin-navigation.css`.
- Protected behavior: navigation groups, capability filtering, ordinary URLs and
  keyboard access remain available on desktop and narrow screens. The desktop
  starts expanded; its icon-rail preference stays in installation-scoped browser
  storage. Mobile opening is transient and does not change that preference.
- Permanent fallback: browser privacy policy or quota may reject localStorage
  reads/writes. Keep the current document's choice in memory and fall back to
  expanded on a new document; do not replace this with database persistence.
  Without JavaScript retain visible grouped navigation. When ResizeObserver is
  absent, retain initial and window-resize header measurement. These paths may
  retire only after an explicitly reviewed browser-support-floor change;
  storage-denial and scriptless navigation are permanently supported.
- Regression evidence: production-markup Chromium scenarios cover the rail,
  reload, denied storage, responsive disclosure, focus and sidebar replacement.
  Both desktop states reach their last account action through document scrolling
  without an independent sidebar scroller; the mobile panel remains bounded.
  BASIC does not execute those scenarios; hosted FULL remains the execution
  authority. Real assistive-technology and physical-device usage are unknown.

## Browser-local visitor progress

Initial evidence seeding belongs to the independent migration model, not a new
function on the already included runtime gallery model. A reported live upgrade
failed with reference `F05D71A153A2`, matching the absent runtime seed function;
the packaged source contained that function. The upgrade regression reproduces
the failure with an older loaded model and also
rejects dependence on a previous seed symbol or runtime attachment adapter.
Migration-specific limits and reads remain frozen to preserve pending/replayed
upgrades. This compatibility boundary has no retirement date: old installations
can upgrade directly. Actual hosting recovery remains installation-specific.

Owners: existing gallery/Smart SQL models, gallery lookup policy, public card
controller, shared layout and native visitor browser module. Keep stable
namespaced gallery IDs and a versioned installation path in localStorage; a
future Viewer account must not be confused with the separate Admin identity.
Cross-device/account synchronization remains outside this format.
Root and rewritten public front controllers use the canonical request mount for
the same history key. Windows mount aliases are case-normalized; case-sensitive
hosts retain distinct installation paths. The live localhost journey exposed
and verified the root/public-script alias correction.

Blocked/corrupt/quota-exceeded storage permanently supports volatile tab-local
operation without invented visits or New facts. Web Locks are preferred for
atomic local updates; storage-event union and ordered reset epochs remain the
supported fallback for browsers/profiles without usable locks. Random reset
nonces are local concurrency data, never anonymous visitor identifiers and never
sent to PHP. Neither fallback has a retirement date; deployed usage is unknown.
Optional per-record reset order extends the existing version-one format without
discarding previous visits. A newer branch reset overrides stale direct-open
flags while content baselines still merge monotonically. Later genuine opens
within that reset order are retained. The branch action never creates New or
acknowledges existing New; shared Smart identities affect all their placements.
Missing/unknown index schema and dirty/oversized evidence preserve ordinary
gallery navigation and explicitly omit New evidence. Do not replace an
unavailable
watermark with generic gallery/image modification timestamps or visitor writes.
The public panel also omits technical availability warnings and does not claim
that unknown evidence means no new content. Existing bounded server diagnostics
remain unchanged. Notification-only acknowledgement preserves visit flags and
monotonically advances known baselines. The separate reversible bulk visit
action keeps those baselines, uses ordered record stamps and remains usable
without content evidence; it never clears installation history or reset epochs.
Automated regression sources cover policy, persistence and rendered panel
behavior. Real multi-device, private-browser, touch and assistive-technology
acceptance remains installation-specific; BASIC does not qualify those paths.

## Persistent short presentation links

Owners: existing gallery model, lightbox-settings service, public/Smart
controllers and presentation browser modules. Newly shared links use immutable
gallery-scoped version-one snapshots and globally unique eight-character codes.
The surrogate primary key and full fingerprint remain independent of future
settings fields. Keep explicit decoders for supported document versions; do not
reinterpret stored defaults when adding options. Codes have no automatic expiry
and never grant gallery access. Retain reservations even if a gallery is deleted
so an old code cannot be reassigned.
Canonical URLs start at the application root: `/presentation=<code>`, or
`index.php?presentation=<code>` without rewrite. Destination identity lookup
does not read settings or grant access. Playback retains the compact address.
New/edited/generated gallery URL slugs reserve bare eight-character hex codes
and presentation prefixes, using `gallery-` to disambiguate. Display titles stay
free. Existing persisted addresses are not rewritten during ordinary reads;
future regeneration applies the reservation policy.

Legacy `presentation=1` and `autoplay=1` parameter snapshots remain permanent
support for previously distributed links. Ordinary galleries and legacy links
remain usable before the new migration; short-link creation/resolution refuses
missing or unknown storage. The selectable-URL clipboard fallback remains
supported. Automated fixtures cover persistence, collisions, scope, schema
refusal and asynchronous ownership. Deployment-wide usage, real-phone playback
and assistive-technology acceptance are unknown until manual qualification;
source BASIC does not establish them.
Password/age forms retain the short code and return only to a presentation
bound to the same gallery after the existing grant succeeds. If link storage
fails at that final return, the access controller permanently supports returning
to the ordinary gallery rather than undoing a valid grant. Full installation
acceptance of these protected-gallery transitions remains a manual check.

## Central cache continuation and stop controls

Owner: the existing Maintenance Center and cache registry services, plus the
Maintenance Center browser module. A central job grants at most 32 short cache
slices before later tasks continue. Due/retry dates, original files, pins,
manual preview approval and durable deletion checkpoints remain authoritative.
Legacy single-cycle checkpoints resume by their admitted ID; registry work
resumes by admitted region keys. Both formats remain supported until the
existing cache migration owner proves legacy debt drained. No checkpoint reset
or schema migration is introduced. Running job rows from the earlier executor
have no slice counter; their first updated request starts this bounded allowance
and retains their existing task index and cache journals.

The browser accepts pause/cancel while a step is pending, serializes the control
after that response, and consumes a cancellation flag before stopping. This is
permanent support for persisted running jobs, including jobs surviving service
restarts. The maintenance, registry and asynchronous-control fixtures cover the
decision boundary, disposable deferral/status failure and request ordering.
Live Mac/Apache/MySQL recovery and cancellation acceptance remain unverified.

## Legacy music detachment and unbacked catalog cleanup

Owners: gallery music mutation/repository parts, the music catalog model/service
and Maintenance Center. Catalogued local originals are preserved and verified
centrally before detachment, retaining their logical song identity. Missing or
unverified originals refuse the operation before index publication. A confirmed
pre-catalog schema retains original-only deletion permanently for old supported
installations; unknown or partial schema cannot select that compatibility path.

After relocation, a freshly reviewed maintenance task prunes at most 20 logical
songs per step when no asset row, active gallery reference or dirty-snapshot
reference remains. Album/tag-only metadata may be removed; audio bytes and
registered assets are preserved. Missing/unreadable bytes behind a registered
asset remain a restoration/diagnostic problem rather than proof of disposable
metadata. Existing catalog locking, revision changes and FKs own this operation.
Repository and maintenance fixtures cover retention/refusal, re-add, dependent
metadata cleanup and protected references. The separate Mac report supports the
former legacy removal sequence; recovery of already deleted bytes is unknown
and requires an original or backup. No automatic audio recovery is claimed.

## Public viewer focus, compact geometry and text projection

Owners: the existing public lightbox/map controller, shared public modal
lifecycle, public CSS, description projection and translation services.
The modal stack isolates covered content while preserving its exact prior inert
state, restores openers and gives Escape to the topmost map before the viewer.
Native dialogs retain browser-owned focus. Late work cannot acquire focus in
an unloaded document. Compact mouse/keyboard layouts and actual touch-device
layouts remain supported through the same viewer; no gesture pipeline or media
authorization route is replaced. No-JavaScript links and pagination remain
permanent support.

Public text projection retains authored captions and titles. Filename-derived
alt names use a localized gallery/photo-number fallback without changing stored
metadata or configured visible filenames. Description snippets retain link
labels
and code text while removing rich-text syntax; result rendering still escapes
them. EN/CS/DE/SV cardinal forms use the existing translation helper; catalogs
opt in with cardinal keys while keys without variants retain their base text.

Floating widgets retain configured coordinates and their established in-flow
fallback when primary previews or controls leave no safe space. Theme selection,
typography and backgrounds are preserved; component text uses their foreground
and panel tokens. Real-phone, screen-reader and non-Chromium evidence remains
unknown until the corresponding manual checks are performed. Automated browser
gestures establish deterministic event routing, not physical-device acceptance.

## Visitor scheduler and optional hosting transport

Owner: `request_scheduler.php` with the existing task services and private
maintenance controller. Visitor-triggered scheduling is permanent primary
support for ordinary shared hosting; external cron never becomes a prerequisite.
A site with zero PHP requests has no wall-clock execution guarantee. Unknown
schema/ownership and unreadable receipts fail closed without replacing reliable
state with success. Actual WEDOS/live traffic and worker-pool measurements for
this scheduler transition are unknown until installation qualification.

The existing standalone registration APIs and updater-continuation bootstrap
helper remain supported for legacy CLI/fixture consumers. Production startup
uses only the central entry; retaining these APIs does not register duplicate
callbacks. Their retirement requires a complete consumer audit and regression
evidence. Native POST fallback, query-string routing and explicit token
revocation remain permanent support for no-JavaScript/non-rewrite hosting.
Hosting calls retain a separate 60-second admission window and shared task
locks. They never bypass owner deadlines or affect visitor/manual cadence.
The live-preview pause is browser-local and does not disable work. Its stale
body/visibility behavior and future-only relative labels have regression
coverage; network/ICMP flood mitigation remains the hosting provider's layer.


## Visitor-triggered publication and unchanged access policy

Owners: gallery publication service/model, existing gallery editor writer and
maintenance bootstrap. Confirmed pre-feature schema keeps existing galleries
usable without scheduling; missing/unknown deadline/index storage never permits
automatic publication or explicit schedule writes. This is permanent support
for code-before-migration upgrades, retired only if the installation lifecycle
later proves all requests must have current schema. Deployment prevalence and
live latency evidence are currently unknown.

The enhanced native input uses the browser timezone and previews its exact UTC
transport. No timezone preference is persisted. The server still validates UTC
only. Missing JavaScript/timezone support retains the UTC-labelled native
control as permanent no-JavaScript compatibility, not a guessed server zone.
The browser chooses the earlier repeated autumn hour for a new edit; the UTC
preview exposes that choice. Unchanged stored later occurrences are preserved,
and nonexistent spring wall times fail validation before submission.
Stored private/unpublished galleries retain their current direct-link policy
until execution. Scheduled Publish restores `public + listed`, matching the
owner's clarified requirement that it behave exactly like explicit manual
Publish. The initial unlisted-preserving implementation was superseded: the
manual editor couples unpublished visibility to unlisted, so preserving that
flag prevented ordinary scheduled galleries from ever entering discovery.
Password, NSFW, token and parent access policies are unchanged. An unrelated
unchanged full-form save still preserves independent unlisted state. Existing
PDF
publication markers and the shared zero-wait writer lease remain authoritative.
Unknown schema, ownership errors and invalid PDF children retain their pending
deadline for a later eligible visit. No schedule is imported from sidecars or
restored from a deleted gallery's old deadline.

Work is bounded to 16 candidate identities per eligible visit. Larger backlogs
catch up across visits; a scalar `gallery_publication.scan_cursor` in existing
app settings advances an indexed keyset scan so blocked rows cannot permanently
starve later deadlines. The gallery timestamp remains the sole pending list;
the cursor contains no queued work or independent per-gallery status. Media
requests and requests that do not execute PHP do not trigger publication.
No-traffic time produces no execution. Sidecar failure is reported with a
bounded diagnostic; database visibility remains authoritative, matching the
existing editor sidecar-write boundary. Hosted BASIC is source evidence only;
runtime, migration, browser and deployed behavior need their own qualification.

## Administrator music transport and paged playback

Owners: the existing Music Manager Controller/View, music catalog Service,
shared HTTP response helper and exclusive `gallery-music-player.js` owner.
Administrator playback adds no persisted setting or public player markup.
The public gallery stream wrapper remains supported and delegates to the same
verified-original HTTP responder as the new global Admin preview. Its existing
GET/HEAD, Range, If-Range, private-cache and opaque-missing semantics remain
permanent; no migration of URLs, identity or original files is required.

Album playback retains one bounded catalog page and its global revision.
A changed snapshot stops rather than mixing membership generations. Pause and
seeking preserve the current original; Stop, teardown and editor replacement
invalidate pending Play/page work. Unknown duration disables seeking rather
than estimating. Mute is browser-memory state shared across current-page scopes
and never changes gallery defaults. JavaScript is required for the new controls;
existing no-script editing/upload forms remain supported.

The Admin repeat control cycles All, One and Off, retaining the existing All
default. Current-control state preserves a list's choice when exclusive playback
switches scopes; fresh/replaced markup resets it. Public playlists without the
Admin control permanently retain their repeat-all default. Repeat One restarts
the selected original locally; explicit Next/Previous remain available, and
changing a mode never activates stopped audio or changes a paused cursor.
Existing bounded original-error handling remains supported in every mode;
repeat does not create an automatic retry loop for unavailable files.

Regression owners are the music browser, Admin manager browser, manager request
boundary, public media HTTP and repository database fixtures. Deployed browser,
codec and device usage remains unknown. Silent adapters and muted interface
acceptance are distinct from audible playback qualification. No support path is
being retired.

## Direct album uploads and retained native forms

Owners: the existing global Music Manager Controller/View/browser module,
`music_catalog` Model/Service and `music_repository` Service. Album uploads
retain the existing catalog-song Add control and all gallery upload entry
points. The native multipart form is permanently supported for environments
without JavaScript; its aggregate selection must fit the hosting POST/file
limits. Enhanced uploads send one original per request and retain each canonical
acknowledgment. Unverified responses stop the queue and lock replay until a
passive reload; no automatic retry can duplicate a pending write.

Exact original-byte reuse applies only to explicit upload admission and never
collapses existing manually split/merged catalog identities. Existing MIME,
source-size, schema-readiness and live-gallery quota policies remain owners.
A proven SQL rollback permits deletion only of the attempt-owned, verified,
unregistered original; ambiguous commits retain bytes permanently until the
ordinary storage owner can prove safe cleanup. Songs with zero album
memberships remain catalog entries backed by their central originals.

Regression owners: `music_repository_database_test.php` and
`admin_music_browser_test.mjs`; deployed usage and real network-failure rates
are unknown. The required hosted matrix and silent localhost interface check
must be reported separately from codec/device playback. No fallback retirement
is proposed.

## Shared music originals and live gallery assignments

Follow [live music owners](GALLERY_MUSIC.md#shared-originals-and-live-gallery-playlists) and [storage](../DATABASE.md#gallery-music-storage).

- Preserve bounded non-secret response/Admin log correlation with PHP error log fallback. Missing original and dirty unverified legacy sources differ; never assign unverified bytes. Admin catalogue preview uses verified central/legacy originals through existing GET/HEAD/range, without promoting/assigning. Retain public authority and saved download flags. Chooser dedup cannot merge direct/live-album stored identities. Recheck membership and canonical single-item writes per batch.
- Keep v1 local/v1 revision wire for legacy permission/order/preference edits until central/group adoption switches to v2. V2 stores immutable central originals under `data/music/`, direct references, live groups, ordered source identities and retained cleanup state. No public raw repository endpoint, foreign ID trust, implicit migration or library hash.
- Migrate schema forward without moving media. Selected default-on task after explicit plan approval migrates one verified source per step, retaining track/song ID and cursor on uncertainty. Delete only positively matching owned local bytes. Assignment/removal/Trash cannot delete central assets; back up SQL and both storage owners together. Retain read-only analysis and unmigrated legacy compatibility.
- Keep former `admin-edit-documents`/`admin-edit-images` aliases and old Images hashes to Upload media/PDF or Images, retaining drawer and language. Images preload keeps bounded container and independent tools; artwork/presentation use native guarded settings including disk Save. Mixed selection, PDF opt-in and retry remain under existing owners.
- [Original flags, measurements and fixture scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L2562-L2626) record localhost operation 7, separate Mac report and installed/browser/real deployment gaps. Hosted must cover legacy/v2, live albums, interrupted migration, access, shared file retention, accounting and mounted editor; no deployed retirement evidence.



## Optional public attachment usage projection

Owners: presentation schema policy, gallery attachment-usage reader and worker,
and the existing Maintenance Center attachment owner. Migration
`202610200004_gallery_attachment_usage.php` adds optional derived snapshots for
public PDF/music card counts. A ready empty snapshot means known zero; absent,
unknown or dirty state is not zero and omits that media-kind badge. Public
rendering reads the projection only, applies current visitor access, visibility,
hidden-item and capability rules, and never opens or hashes original files.
Cards place nonzero PDF/music badges in a compact, right-aligned stack below the
photo-count badge; when that badge is enabled, the opened gallery's action bar
places the same counts inline immediately to its left.
Digests are unique per media kind. Existing originals and sidecar indexes remain
authoritative. No usage or deployed-data coverage baseline is assumed.

Supported application mutations mark the affected projection dirty before a
source change and publish a replacement snapshot after successful changes.
Unknown schema blocks the write; confirmed-missing optional schema may omit the
projection. Manual filesystem edits bypass those hooks and require
reconciliation before counts can be trusted. If the durable completion receipt
is absent, the first successful public HTML GET for home, gallery, or Smart
Gallery queues a media-only initial pass after the response through the
authenticated configured-origin `site_maintenance_cron` transport. The
`app_setting` key `gallery_attachment_usage.background_state` stores its cursor
and receipt. Each worker request runs one existing batch of at most 25 galleries
and queues continuation while work remains; later public requests can recover
interrupted or busy work after the bounded lease or retry delay. Only a full
pass without failed galleries records completion. This is one-time bootstrap,
not periodic or broad maintenance. Maintenance Center also provides a
default-selected optional manual legacy reconciliation with a persisted cursor,
at most 25 galleries per step, at most one legacy OFP candidate hash per step
and a 25 MiB hash cap. When an OFP manifest has no valid digest, the worker
stores
`ofp_pdf_sha256` through atomic manifest replacement under the shared persistent
root lock. It also serializes music reads with the private
`.gallery-music/.lock`;
busy locks defer a gallery. Newly created galleries with no source metadata may
receive insert-only ready-empty rows. Analysis does not inspect originals or
write projections. Failed galleries remain dirty and omitted for a later retry;
original PDF/audio bytes are unchanged. Retain this optional projection only as
a cache of authoritative source data; no deployment-wide completion or
performance claim is established.

## Logical music catalog and media-typed tags

Owners: existing physical playlist model/service, logical catalog model/service
and shared tag model/service. Existing JSON indexes remain authoritative for
bytes, visibility, download permission and playlist order. The SQL catalog is
an additional metadata layer; filename-based identity inference remains
unsupported. The explicit repository workflow above is the only audio relocation
owner. The global extension preference defaults OFF when
absent on both new and upgraded installations. Explicit custom titles retain
their text. Older image tags retain IDs, globally unique slugs and assignments.
Missing media schema preserves only the documented legacy image path; unknown
schema never authorizes catalog or typed-tag writes. These are permanent
compatibility policies; no usage evidence supports retiring them. Live hosting,
large-library timing and real-device playback evidence remain unknown until
qualification and deployment acceptance. SQL and filesystem writes cannot
form one transaction, so the physical index remains playback authority and
bounded reconciliation repairs derived links without authorizing stale bytes.

## Quick-tag Escape handling in native fullscreen

Owners: `quick-photo-tags.js` and the public lightbox fullscreen owner. The
observed macOS Chrome workflow allowed native fullscreen to consume Escape
while the quick-tag row was open, bypassing the page handler. In JavaScript
fullscreen, Chrome's Keyboard Lock API can capture Escape while the row is open;
the owner releases the lock when the row closes, and unlocks after any pending
request settles. Safari 26.4 supports
`requestFullscreen({keyboardLock: 'browser'})` for quick-tag-capable viewer
entry; Escape reaches the page while the browser retains a 1.5-second
hold-Escape fullscreen exit and automatically releases the lock on fullscreen
exit or tab switch. See the
[Chrome Keyboard Lock documentation](https://developer.chrome.com/docs/capabilities/web-apis/keyboard-lock)
and
[WebKit's Safari 26.4 notes](https://webkit.org/blog/17862/webkit-features-for-safari-26-4/).

Where the lock is unsupported or rejected, keep native browser behavior:
fullscreen may exit first, which closes the row without automatically
re-entering fullscreen. Do not add a permission-prompt workflow. This fallback
preserves access to browser fullscreen exit and remains supported unless
measured browser coverage and verified alternatives justify retirement. Browser
fixtures exercise the API path and page-dispatched keys, but cannot prove
OS/browser-reserved physical Escape handling. The user reports that ordinary
quick-tag behavior works on Chrome for Mac. The earlier fullscreen Escape
regression is observed; post-fix physical Escape behavior in Chrome and Safari,
and deployed browser usage, remain unknown.

## Deferred lightbox first-photo initialization

Owners: `lightbox-deferred.js` and `lightbox.js`. The deferred entry reveals
the canonical loading shell before importing and setting up the full viewer.
During that interval the overlay can be visible with no committed photo ID;
setup-time photo-order reconciliation must leave that shell alone until the
normal navigation owns the first photo. The production lightbox fixture now
loads through the deferred entry with the real loader markup and covers this
ordering. Its focused Chromium regression passed; the hosted full workflow
remains the qualification authority. Keep the empty-identity guard scoped to
the initial-loading shell so ordinary active-photo reconciliation remains
unchanged.

## Public crawler metadata

Public canonical links, Open Graph URLs and Schema.org URLs serve different
consumers. `ImageObject.url` is the photo's landing page, `contentUrl` is the
image representation and `thumbnailUrl` identifies its preview. A site with
one usable rendition can resolve the last two fields to the same URL.
Retain the explicit X title, description, image and alt properties and the
existing image compatibility tags for legacy consumers.

The Open Graph specification defines `og:image:url` as an alias and
`og:image:secure_url` as an alternate HTTPS URL. The application supplies
one real `og:image` using the configured public origin and the supported
trusted proxy policy. An HTTPS origin therefore produces an HTTPS image
directly. The legacy `itemprop="image"` in the document head had no owning
Microdata item. Image discovery remains available through Open Graph,
JSON-LD and the existing sitemap.
[Open Graph](https://ogp.me/#structured) ·
[HTML Microdata](https://html.spec.whatwg.org/multipage/microdata.html#attr-itemprop) ·
[ImageObject](https://schema.org/ImageObject)

The existing access gate, sitemap selection and original and thumbnail
routes own publication and media access. Public previews can use a generated
WebP or a permitted legacy JPEG. The thumbnail metadata owner supplies
recorded dimensions. Legacy derivatives without recorded geometry can still
appear in JSON-LD with their media URLs. Request handling continues to serve
already available files and the existing authorized original fallback.

## Visitor-started automatic stable-update continuation

Owners: request maintenance, lightweight updater job lookup, deferred updater
background service, and the existing site-maintenance controller/transport.
The first admitted GET/HEAD after the saved discovery interval may create a
stable job; a successful response hands its complete installation to sequential
authenticated HTTP workers. Anonymous visitors and admitted robots share the
same interval as signed-in users. Rejected SEO requests exit before maintenance.
No browser JavaScript or external scheduler is required. Existing 5/15/30/60
minute preferences, disabled discovery, pinned beta code, stage validation,
activation semantics and GitHub backoff remain authoritative.

Request-driven continuation and optional CLI remain permanent fallbacks for
restricted loopback, single-worker development servers, lost handoffs and
hosting termination. A queued or executing lease lasts 120 seconds; failed
dispatch admission retries no faster than thirty seconds. A failed worker stops
the chain and retains the existing sixty-second visitor retry policy. No idle
PHP process waits for a future release. One visit can complete a healthy
installation; no traffic cannot initiate discovery of a later release.
Registered regressions cover real multi-slice cleanup and ticket/lock/recovery
boundaries. Production provider, TLS, host process-pool and activation timing
remain unknown until deployment. No database schema, release assets, manual
updater workflow or recovery data are retired.

## Windows startup, shared profile and tray availability

Owners: `winapp/uploader/windows_startup.py`, `gallery_watch_upload.pyw` and
`installer.iss`. Missing legacy `start_with_windows` preferences default to
true;
explicit false survives migration and upgrades. Only frozen Windows apps own
the per-user Run entry. Source/non-Windows execution permanently remains usable
without registration. Helpers and runtime/version probes retain early dispatch;
`--once` refuses concurrent profile writers. Windows mutex/event ownership is
profile-scoped across sessions and releases on clean exit or process death.

A logon launch withdraws its root before painting. If tray creation is missing,
fails or stays unavailable for five seconds, the launcher restores the window.
This permanently protects access in stripped-down source environments and shell
initialization failures. Retirement requires an alternative visible entry point
that cannot strand the process. Explicit relaunch restores the same window and
preserves current workers; import recovery waits until the window is opened.
Central regressions cover registry fakes, state-admission ordering and tray
fallback; native Windows subprocess cases cover event delivery and crash
cleanup.
Installed logon/UAC/uninstall and cross-session usability evidence is unknown
until manual qualification. No installer, existing profile or previous binary
artifact is retired by this source change.

Integration's `develop-integration.mjs` also owns pre-FULL installer-version
admission. Complete trees compare distributed WinApp inputs against current
main; tests/readme/instructions retain their existing build-impact exclusion.
Runtime changes require a higher numeric X.Y.Z version than main, while multiple
integrations of an already higher upcoming version remain supported. Complete
version blobs are hash-bound; missing/ambiguous evidence blocks instead of
assuming no impact. Selection and final publication recheck main, and retained
execution cannot waive a newer published baseline. Registered negative fixtures
cover same/lower versions, deletion/rename/mode changes and main movement.
Release remains an assembly of protected develop, without a new release gate.
Native installer/autoupdate acceptance remains separate from these policy tests.

## Explicit release-start dispatch

Owners: `begin-release.mjs`, `start-new-release.mjs`, `begin-release.yml` and
`release-qualification.yml` under `.github`. The selected Begin Release
workflow revision and current protected develop source remain independent.
Explicit workflow dispatch permanently supports GitHub's suppression of
GITHUB_TOKEN-created push events. Bot initialization requires server-bound
initiating run/attempt/version and original maintainer permission. Ordinary
push initialization and external-note origin reuse remain supported. Lost
dispatch responses permit reuse of an unmoved ref; active work and advanced
release refs are preserved. Registered real-Git fixtures cover creation,
retry/duplicate suppression, source separation and adverse handoff metadata.
Live first-release dispatch/permissions remain unmeasured until a separately
authorized release. No existing tag, origin, review or published asset is
retired.

## Release-note provider availability and external editorial work

Owners: `.github/scripts/patch_notes_handoff.php`, `patch_notes_ai.php` and
`release-qualification.yml`. External evidence/response support is permanent:
maintainers may use another AI or work without Copilot entitlement. Automatic
requests are capped to one evidence slice plus synthesis by byte/file/context
limits before provider work. A quota or provider failure preserves all source
evidence in a 30-day handoff and reports NOTES_PENDING, without inventing
qualification or publishing an incomplete release. Source hashes and existing
editorial validation protect continuation; filesystem/build failures remain
mandatory. Hosted regression owners cover routing boundaries, complete evidence,
source/response drift and dispatch-origin reuse. Actual provider consumption,
quota exhaustion, first-install GitHub input UI and live continuation acceptance
remain unknown until a maintainer release exercises them. No historical release,
tag, approved tree, asset or source-qualification protocol is retired.

The same owners retain contextual issue references in the canonical prompt and
external bundle. Per-commit changed paths preserve the reference-to-change
context; old style examples and routine release bookkeeping confer no current
issue relevance. Fixed historical references are no longer added to new origin
commits or PR wrappers. Already completed notes and historical commits remain
authoritative; there is no issue-number blacklist. An exact
`NOTES_REVIEW_REQUIRED` model response permanently supports explicit inability
to extract/consolidate evidence or produce grounded notes, including a material
unresolved issue relationship. Existing validation routes it to the same
source-bound JSON handoff. Deterministic fixtures cover signal rejection and
unchanged transport/provenance; live model judgment and use remain unknown until
release acceptance. Retain external support while provider/context limitations
or maintainer editorial review may require it.

## Telemetry storage and historical aggregates

[Telemetry retention and archival](TELEMETRY_0105_REPAIR.md#independent-retention-and-archival) and [the data model](../DATABASE.md#telemetry-storage-lifecycle) own default limits and persistence. Successful public HTML can dispatch a narrowly authenticated telemetry worker at the configured origin. Controller owns token/method, service owns throttling and shared transport, telemetry owns retention. Without response finishing, only bounded transport runs at shutdown, not retention SQL. External cron stays supported for low traffic or no loopback; no traffic means no wake-up. Real HTTP handoff/opt-out fixtures do not establish production TLS or worker-pool impact.

Retain a persisted allowlisted first-target cursor and fair one-batch rounds. Missing/obsolete cursor restarts order only; unavailable settings refuses. Defaults: ten seconds, 5,000 rows × eight per table, five-minute completed interval. Existing runtime overrides, four-second Maintenance Center budget and archival checks remain authoritative. Protect pre-seed independent SQL seven-day retention; unknown reads never permit purge, preserve administrator hourly/daily choices. Unknown metric families keep dimensions until an explicit policy changes. Do not lose totals, photo identity or bot segmentation. Historical daily compaction must not infer lost hourly data. `202610190001_telemetry_compact_indexes.php` coverage includes populated replay, uniqueness, archival idempotence, historical source independence and real rollback. [Original limits/evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L2863-L2901) retain unmeasured production throughput, cadence, savings and DDL lock duration.

## Optional WinApp dispatch and maps (0.6.0)

Use [Flight recording and reports](../winapp/README.md#flight-recording-and-reports)
for the current workflow. `flight_comparison.py` owns additive analysis schema 4;
the report policy owns current template identity. Maintain old JSONL/dispatch
decoding, old PDF bytes and delivery receipts. Optional pressure/Zulu calendar,
parking, navlog speed/wind/stage, schedule, loading/fuel and flight identity stay
unknown when absent. Never substitute host time, latest OFP, fuel mass, block
events or zero deviation. OFP changes affect analysis checksum. Template identity
prevents reusing prior layouts; explicit regeneration keeps earlier editions and
receipts. Existing reservation names and migration labels remain unchanged.

| Compatibility | Retain |
| --- | --- |
| Compared routes and statistics | Match endpoints, one takeoff/landing and complete original intervals for totals. Intermediate actual matches are ordered within 2 NM. Statistical and visual position comparisons are distinct. Only verified duplicate airport endpoint anchors may share a timestamp; keep unique intermediate ordering and original navlog rows. Both transition references are needed for pressure comparison. Preserve weighted/grouped stats and accumulator values under decimation; histogram P95 is approximate with overflow lower bound. Estimated OUT/IN needs stationary parking-brake/motion evidence and cannot identify a stand. |
| Curve alignment | Align through detected takeoff and captured simulator time; convert known kg/lb. Gaps never bridge. For airborne starts lacking trustworthy time alignment, a labelled visual overlay needs two ordered OFP fixes within 10 NM, with no extrapolation across jumps/gaps. Mark missing units/anchors and suppress overlay, never infer delay, passengers or unseen fuel. Keep purple dashed plans distinct from amber recorded-gap interpolation. Older recordings may display labelled AMSL without treating it as pressure altitude, and planned UTC stays labelled if observed UTC is absent. |
| Plan and fixes | Verify and persist SimBrief identity only after explicit successful fetch; archive JSON/XML needs no account. A pending session consumes its staged plan once. Explicit historical selection binds without an extra confirmation; changed sessions reject delayed results. Retain the accepted plan after failed fetch. Optional AIRAC-local SQLite stores exact provider fixes including ambiguity; unresolved airway points stay unresolved. Eviction cannot change bound snapshots. |
| Maps and prior PDFs | OSM TLS, truthful identifying UA, attribution and 7-day cache. Tile requests stay inside the displayed viewport, stop on first provider error and use the 45-second budget. Fit both map extents independently of print DPI. Background raster uses PDF-point geometry at 300 dpi; route/legend/attribution remain vector. Preserve distinct faded overview and full-contrast comparison; missing tiles use labelled route-only fallback. Clamp map latitude only for Web Mercator; preserve raw coordinates. No pilot/gallery credentials in tile URLs. Omit only bounded blocks with jumps ≥50 NM, neighbors <50 NM apart and every block point ≥50 NM from both neighbors. Both maps disclose positions omitted; no effect on raw data, analysis or unbounded relocations. |
| Rendering and filenames | Parent prepares shared backgrounds, retains credentials and joins spawned language workers before delivery or terminal outcomes. Existing launcher `freeze_support` remains. Already atomic editions may finish on cancellation; retain completed files. Startup failure offers visible retry; do not silently serialize. Group revisions by numeric catalog identity descending; legacy mtime numbering remains passive until explicit organization. New names may include flight number and ICAO pair. Preserve stable selection and receipts. |
| Saved flights | Load an already accepted OFP into saved regeneration before worker startup; without a loaded plan keep the saved OFP. Render four local editions without an extra confirmation; preserve next-flight staging and show historical attachment separately. Use owner-positioned, dark-themed identity sheet and inline validation. Keep UTC-aware time/count/name sorting, expansion and multiselection. Missing pypdf gives unknown page counts with access to originals; missing renderer packages give dependency repair. |
| Update helper | Publish typed outcome after durable completion; close automatically only after exact installed version and successful restart. Reboot-required and failed states stay visible; retain privilege and checksum boundaries. |

Owners remain the existing flight SimBrief/navdata/maps/UI/data/report/render
and workflow modules under `winapp/uploader`. The `test_flight_comparison.py`,
`test_flight_simbrief.py`, `test_simconnect_flight.py`, `test_flight_ui.py`
and `test_flight_report.py` scopes preserve duplicate endpoint, rejected
coincident aliases, optional-channel isolation, visual alignment, legacy
decode, names and map density. Render/workflow fixtures cover real child
overlap and cancel/join; helper fixtures cover all three terminal outcomes.
Live simulator/provider/add-on, native Windows, speedup and paper acceptance
remain separate; old-session usage is unknown. Retain compatible decoders and
offline route-only fallback until equivalent supported coverage is established.

[Original report editions, resume anomaly, dependency repair and replay](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#optional-winapp-dispatch-and-maps-060)
records template 7/11 and implementation context, the RJTT–RJFR detached
block and Python 3.14.4 page-count recovery. None qualifies the current build.

## Manual flight PDFs and compact recorder readings (0.5.3)

Follow the [current Flight workflow](../winapp/README.md#flight-recording-and-reports)
and [delivery lifecycle below](#windows-flight-recorder-report-delivery-and-revocation-lifecycle).
Keep Finish below Target gallery at compact widths and wrap recovery into three
columns. Idle API mode shows Begin even with a saved key or browsing link;
game detection changes labels only. Begin opens the existing API connection
owner. Linked mode has its own reconnect. Active, pending and draining
sessions take precedence; preserve manual Import.

Finish uses the existing Stop/drain but explicitly admits PDF/Revoke where
eligible. No second confirmation is needed for that admitted Finish. Keep locally
and Retry retain that process's accepted unsubmitted intent only for the same
saved endpoint/key. Cancel, changed credentials or restart cannot reconstruct
consent. Ordinary Stop retains the key; recorder/report policy may be off and
must not convert Stop into Revoke. Exact Finish progress retires only after
durable key cleanup with no success dialog. Missing takeoff/landing remains
incomplete evidence, not an automatic local-only decision; required receipts
continue to gate Revoke. Local manual render also closes after four successful
editions. Failures/cancel stay visible.

| Owner | Retain |
| --- | --- |
| Selected edition upload | The PDF browser can send selected retained versions/editions under the current saved key, including a replacement after local-only completion. Inventory must prove the confirmed current gallery folder and report capability. The original endpoint/key fingerprint cannot infer the old folder. Require explicit current destination, preserve prior completion/receipt bindings and PDF bytes, and never stop a live flight. Acknowledgements use separate `upload-receipts.json` with exact identity/checksum and status reconciliation. Cancel between editions; join this independent worker during shutdown. Keep bounded action/status/media type/response diagnostics redacted. |
| Local generation | Assign a unique private revision, flat readable name and separate `manual-report.json`. Keep raw data/PDFs/plans/receipts. No transport credentials, implied remote delivery, upload resolution or Revoke. Reject redirected paths and active/unclosed or empty recordings. Stopped incomplete recordings remain labelled. Cancel retains completed files; shutdown/updater drain includes this worker. |
| Catalog and recovery | Journal original source, filename and stable identity in `reports/.metadata/catalog.json` before explicit generation/folder opening flattens older layouts. Browse passively. Keep metadata sidecars separate from raw/session state. Collision retains both files; missing identity fails closed. Retain old layout until compatibility evidence supports retirement. |
| Instrument and fuel data | Background-matched IAS/ALT/V/S uses the existing recorder handle. Expire after three seconds and clear on pause/stop or missing acquisition; UI ticking opens no native handle or file. Only explicit report browser reads checkpoints. Keep old gallons and optional `fuel_weight_kg` (null if absent); volume-only mass uses labelled estimate 0.80 kg/L. Display heuristics default kg, Boeing/PMDG lb, common light GA gallons. Gaps and unavailable rates stay explicit; landing rollout cannot arm rejected takeoff. |

The flight UI/jobs/workflow/recorder owners retain portable local/remote
isolation, bytes and IDs after interrupted journal recovery, cancellation,
passive history and instrument freshness/conversion fixtures. Native one-click
Windows layout, installed upgrade, live simulator and report delivery/Revoke
remain separate; no live-key revocation was performed here. [Original rollout,
template 2 and acquisition evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#manual-flight-pdfs-and-compact-recorder-readings-053).

## Windows flight telemetry definitions and diagnostics (0.5.2)

Both MSFS generations use SimConnect `ABSOLUTE TIME` and load-factor unit
`GForce`; never the RPN `E:ABSOLUTE TIME` or `g`. In
`simconnect_flight.py` and `flight_recorder.py`, retain scoped SDK
operation, variable/units, send ID, parameter index and known code/meaning.
Keep unknown codes and named arguments, core/optional impact and timeout flight/
pause context. Log changed consecutive failure reasons and distinguish connection,
first valid frame and first stored sample. A dependent failure cannot replace the
first cause. Copied diagnostics expose recorder state, sample count and version
without another connection; optional failure remains confined to its signal.
No effect on image-camera location or prior raw recordings.

Portable SDK-rejection fixtures cover both generations. Native installed 2020/2024
and upgrade during active flight remain unverified. Keep both supported paths
and durable recovery; these SDK names need no legacy fallback. A missing
recorder sample cannot be inferred from camera success.
[Original 2024 build, SDK exception 7 and zero-sample evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#windows-flight-telemetry-definitions-and-diagnostics-052).

## Windows uploader dark interface and recording switch (0.5.1)

The shared watcher arms one photo/flight session. An opted-out recorder waits
without opening SimConnect; enabling admits acquisition within that same
session. Pauses preserve existing samples and mark a discontinuity on resume.
The independent report preference decides PDF creation. Stop, Revoke, tray
shutdown and update drain retain their existing owners. Preserve paths,
connection and preferences without schema reset or re-entry.

Portable fixtures cover automatic admission, switch gating, preference
persistence and finalization boundaries. Installed upgrade and real simulator
aircraft/build evidence remain separate. [Former Tk glass, optional-Pillow
controls and native-scroll evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#windows-uploader-dark-interface-and-recording-switch-051)
are historical toolkit behavior. Follow [Qt-only runtime](WINAPP_GUI_BACKENDS.md).

## Media-renamer long original filenames

`media_renamer.php` shares indexed naming policy across planning, preview and execution. Analysis and expansion do no filesystem/hash/derivative work; initial response counters only, expansion ≤50 names. Confirm one account/session/gallery/pattern/revision-bound candidate snapshot in `cache/media-renamer-candidates`: 500 entries/page, ≤32 plans, ≤20,000 candidates and 1 MiB per plan, 30 min TTL. Preserve original sequence (including gaps); reclaim expired/completed with bounded housekeeping. Multi-app shared DB uses conservative writer generation. Missing/expired/drift needs new preview. Direct forms work without JS. Execute ≤15 originals per batch only after fresh path/source/conflict checks.

- **Names and bytes.** Shorten descriptions before numeric identities; long literal-only expansion keeps a digest. Compatible collision-suffixed names still match even if blocker is gone. Keep fixed 83-byte same-directory hash staging name, existing collision cap, sequence, rollback and sidecars, without schema or metadata name scheme. Stage only owned JPG/WebP caches alongside verified originals and remove unsafe stale prospective targets before rename. Publish matching bytes only after persisted exclusive ownership; shared/unverified retains legacy invalidation, locked moves warn, unsafe pre-commit removal aborts. Never decode just to transfer. Collisions and missing originals warn; serving/access unchanged.
- **Reports.** Replace proposed rows with actual outcomes. Keep `cache/media-renamer-reports` denied, opaque account/session-bound IDs, hashes, 24-hour TTL, ≤50 requested detail rows/no-store, atomic publication and nonblocking lease. Collect producer-proven expired files with 50 ms admission; current FS step may finish. Storage failure cannot undo/replay rename. Native paginated read links retain exact report identity.
- **Evidence.** `media_renamer_staging_test.php`, preview/journal and real browser fixtures retain long-name/rollback, upload numbering, bytes and IDs and idempotent second analysis. [Original incidents, 922-file regression and host limits](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3195-L3273) retain the 172/256-byte failure, unknown deployed FS type and open live acceptance. No retirement of old cache handling without proof.

## Attachment masters and accounting snapshots

- **Inspection.** Database maintenance keeps case-insensitive PCRE boundaries for non-ASCII/punctuated identifiers outside its ASCII index. Distinguish same-statement production SQL from tests/lexical references; evidence cannot authorize schema removal and no stale source cache is allowed. [Original 4.71→1.19 s observation and regression](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3276-L3370) leave other-host timing/usage unknown.
- **Photos.** With durable metadata, finish ordinary photo accounting in the source DB pass, retain bounded disk work only for DNG masters. Keep old derivative cursor for pre-metadata schema and already-started jobs without `display_masters_only` until installed and old-job proof. Bind PDO cursor/LIMIT as integers, propagate required aggregate/query failure and reject premature exhaustion rather than reporting empty completion. Native/emulated prepares and photo-free legacy cases have separate proof; production timing remains unknown.
- **Attachments.** [Storage owner](../DATABASE.md#gallery-music-storage) and [accounting](GALLERY_PDF.md#admin-storage-accounting) retain sidecars and bounded first-use import of absent categories, including empty PDF/music/OFP. Subsequent totals use SQL. `tests/admin_storage_statistics_test.php` owns offline-source repeated measurement and insert-if-absent protection. Corrupt/unsafe/unreadable payloads yield explicit partial warnings and preserve independent categories. Never repair originals/index as a reporting side effect.
- **Mutation and recovery.** Keep committed originals/response when optional accounting or advisory revision fails. Log safe owner/category, drop stale derived rows where possible, reimport missing only and require explicit invalidation before measuring out-of-band edits. Complete DB outage may block invalidation; operator recovery needed. Old v2 photo-only job/snapshot is derived and cannot certify attachment coverage or resume as v3. New keys keep prior bytes and require explicit Update all; omitted optional snapshot input contributes zero for legacy callers.
- **Feature transport.** PDF/music independently default ON absent preference, preserve explicit OFF, originals/index/preferences and incomplete-child protection. Historical `media&ofp=1` follows PDF master; generated indexed page photos keep their image semantics. Both attachment features OFF still retain Presentation if Lightbox is ON; all three OFF hides tab and maps old selection to Identity. Real MySQL/MariaDB HTTP plus feature/storage fixtures remain distinct from hosted and installed/library evidence. Retire only when all supported installs have durable attachment coverage, currently unknown.



## Gallery soundtrack browser support

Owners: gallery music service/model, protected controller and
`gallery-music-player.js`. Music is additive, stored per physical gallery and
defaults off. Existing galleries without a music index retain silent slideshows
without loading attachment presentation. There is no SQL migration or change to
existing gallery visibility, password/share or NSFW policy.

Native codec and autoplay support varies by browser. The permanent compatibility
path keeps photos running when optional music is refused, exposes an explicit
Play retry for user-gesture rejection, and skips failed sources with one bounded
pass rather than an unbounded retry loop. Viewer teardown retires pending audio
generations and releases the source. Adopted formats/browser versions and live
device usage are unknown; retain these behaviors until deployed browser and
regression evidence proves a specific support path can be safely retired.
Controlled browser and isolated HTTP fixtures are coverage, not live codec or
installed-host acceptance. See `docs/GALLERY_MUSIC.md` and `TESTING.md`.

The same player owns a permanent serialized metadata fallback when
IntersectionObserver is unavailable: connected duration cells share one silent
reader and ten-second deadlines. Unknown duration remains explicit. Live usage
of this fallback is unknown; retire only with supported-browser/deployment
proof.
The music model also owns permanent v1 compatibility: a missing download flag
means false. New tracks always start locked; bulk permission affects current
tracks only. This prevents old indexes or later uploads inheriting permission.

Public media cards retain native disclosure support while their always-visible
totals use the same authorized rows. An unreadable PDF or audio duration leaves
the full total unknown. The shared PDF metadata owner releases each original
before opening the next; no page rendering or database migration is introduced.
Real-host metadata latency and device coverage remain unknown.

Explicit presentation launches temporarily override default-off music without
changing persisted preferences. Native presentation and its manual music
control also honor the stored presentation music preference when the gallery
playlist defaults to off. Both native paths retain the public playback policy
and the current visible track filter. Deferred activation starts audio in the original
click task; shared-link autoplay can still require the existing Play gesture.
The media-panel copy owner permanently supports denied/unavailable clipboard
access through a selectable URL. Retain these browser capability paths until
deployment and supported-device evidence establishes safe retirement.

## Smart Gallery music and visibility compatibility

Owners: music model/service/controller and existing Smart source/presentation
services. V1 records without `hidden` remain visible, preserving historical
behavior; missing download permission still means locked. New uploads explicitly
start visible and locked. Public view/stream boundaries enforce hidden state,
including anonymous preview; administrator hiding controls remain future work.
No SQL migration or format rewrite is required to read existing indexes.

Smart music uses canonical complete source membership and protected source URLs.
Its own `music_enabled` presentation override is absent/false for existing Smart
galleries. A corrupt source index is omitted read-only by the merge service,
retaining original bytes and other sources. Both paths are permanent supported
behavior; deployed adoption is unknown, so retirement needs explicit stored-data
and supported-installation proof. SHA-256 only proves identical original bytes;
acoustic equality across encodings/tags is unknown and is not inferred from
filenames or duration. Hosted service, actual HTTP/DB and browser owners cover
these boundaries; real codecs/devices and large deployed unions remain manual.

Smart hero media/presentation parity uses the existing source-policy, attachment
controller/view and shared lightbox owners without schema or format changes.
PDF/OFP discovery uses canonical complete matching sources, excludes hidden
documents for all audiences and keeps physical endpoint access checks. Existing
ordinary Smart `music_enabled` defaults remain unchanged; explicit presentation
links snapshot common autoplay/music ON and medium speeds without persisting.
This permanent shared path preserves pagination-independent media, current
source
filter/language in share links and the established activation fallback. Adoption
and large deployed PDF unions remain unknown; no retirement is inferred.

## Compact attachment browser presentation

The physical-gallery presentation settings owner is the existing lightbox
service,
gallery model and guarded editor writer. Nullable version-1 JSON keeps
pre-feature
galleries enabled with autoplay, music and medium timings. Unknown
versions/types render
those compatible defaults. Public reads need no new schema probes; explicit
editor/import writes fail before filesystem effects on missing or unknown
schema.
Older forms preserve the stored field. Sidecars, Organizer children and Trash
retain preferences. Live usage statistics for the new settings are unknown.

New links snapshot all supported playback options. Legacy `presentation=1` links
remain supported and `autoplay=1` is an alias. Invalid values cannot introduce
arbitrary timers or change gallery/media grants. Requested automatic fullscreen
or audible playback refusal now holds the decoded first photo behind black and
offers one Start presentation confirmation, including exclusive links. Its
trusted
click requests shared audio before fullscreen without an asynchronous boundary.
After confirmation the existing viewport fallback protects unsupported native
fullscreen; media failures keep player feedback without a repeated prompt.
The glass player still follows ordinary HUD hiding; Photo/Play can retry later.
Stop/Close/explicit silence cancel it. This permanent shared-player fallback
protects browsers requiring activation; retire only with supported-browser and
deployment evidence that audible autoplay is assured. Required Chromium covers
allowed/refused/muted starts and idle-HUD hiding with controlled audio; real
codecs, Safari and physical devices remain manual acceptance.
Autoplay defaults ON until explicitly changed. Share applets snapshot it
alongside
music, speeds and link-only fullscreen/exclusive choices. Exclusive mode
defaults
OFF, hides controls/metadata/diagnostics when selected, and retains Escape exit;
it grants no access and does not bypass browser sound policy. A one-second
minimum
black opening also waits for first-photo decode, uses the existing slideshow
timer
and never repeats as a gallery item. These are permanent supported behaviors;
live usage statistics and real-device permission behavior remain unknown.

The gallery-only `presentation` query flag is allowed through the SEO guard;
it grants no visitor authority. Public direct links must reach the same gallery
controller in a fresh anonymous session. Desktop native fullscreen rejection
keeps `.is-fullscreen` geometry with `.is-css-fullscreen` stacking rather than
entering a mobile-only CSS shell. This permanent viewer-owned capability
fallback
protects links without user activation. Retire only with supported-browser proof
that native fullscreen is assured. Actual Chromium regressions decode synthetic
images, assert nonzero stage geometry, advance from photo one and close/release
audio after controlled native fullscreen/autoplay rejection. Live browser
policy,
codec and mobile-device coverage remains manual; adoption statistics are
unknown.

Owners: `gallery-media-panels.js`, shared lightbox view helpers and music
player.
Native details is the permanent no-JavaScript and missing-Popover fallback: the
bounded list opens inline while forms keep their original ownership. Optional
Web Animations is feature-detected; missing support closes immediately. User
reduced-motion preference disables both disclosure motion and row-title
scrolling.
ResizeObserver is optional: play/open/resize events still measure title overflow
without it. These paths protect attachment access, keyboard dismissal and
exclusive audio without requiring newer browser APIs.

Live browser adoption and low-end device results are unknown. Required Chromium
covers desktop/narrow popup bounds, toggled row state, single audio ownership,
scroll-preserving replacement and missing-Popover presentation. Native
no-JavaScript use, assistive technology, Safari/mobile and reduced-motion
acceptance remain manual coverage. Retain these capability fallbacks permanently
unless deployed support and regression evidence justify a deliberate retirement.

## Windows flight recorder, report delivery and revocation lifecycle

The flight jobs/workflow/UI/recorder/SimConnect/data/report/delivery owners
under `winapp/uploader` retain shared MSFS 2020/2024 capture. Recording and
reports default on independently, with EN/CS/DE/SV editions and bundled ReportLab
and licensed DejaVu. Missing aircraft/build signals remain unavailable.
Report identity/template invalidates layout reuse while preserving old bytes,
filenames, receipt bindings and analysis. Keep native/printed A4 landscape
acceptance separate.

| Boundary | Compatibility |
| --- | --- |
| Historical readback | Passive pypdf page inspection and local-time render dates. Use marked mtime for legacy missing creation metadata. Preserve exact identities and bytes. |
| Sampled graphics | Plot-only interpolation: at most 5 s in series color and up to 300 s amber/dashed. Longer gaps and hard state transitions separate; never fill telemetry or landing fit. Capture original bounded per-landing/session windows before thinning; legacy analysis lacking raw window falls back to overview, raw reanalysis can populate it. Dense approach through sustained taxi retains all acquired frames at 20 Hz target and returns by observed speed. |
| Transport | Current uploader User-Agent interoperates without challenge solving or relaxed TLS/auth. Negotiate optional protected PDF capability and inherit gallery visibility. Do not replace OFP, transmit telemetry or add schema. Verify stable report identity, language, hash and per-file acknowledgements. Validate action, explicit found/conflict booleans and exact local hashed PDF length for `flight_reports_v1`; refuse ambiguous modified-server replies without multipart retries. Existing `pgu_` and image endpoints remain unchanged. See [linked delivery](#linked-flight-report-delivery-and-document-titles) and [classic API](API.MD#flight-report-status). |
| Receipt and source bounds | A stored receipt is historical, not proof the PDF still exists. Passive status can resolve HTTP 422 after publication; it grants no multipart replay. Saved-file confirmation pins revision/path, not an atomic hash against unrelated writers; the delivery worker later hashes and rechecks. Preserve unresolved sources. |
| Stop and Revoke | Stop coordinates Watcher, its UTC synchronizer and recorder, drains accepted photos and completes required delivery while retaining key. Unrelated AI/Import/preflight stay active. Confirmed Revoke first stops other authenticated producers, then runs the admitted drain and scoped server revoke. Failures preserve data/task; show phase, elapsed, and ETA only for measured work. Restart restores work, never consent: Revoke requires explicit Finish or direct confirmation. Explicit local-only completion is not remote delivery. |

Provider/transport fixtures and BASIC do not qualify
native installed recovery, live cadence, independent MSFS 2020/2024
simulator/aircraft/build, concurrent external file changes or printed/rendered
reports. Keep both providers and local recovery unless separate live evidence
and deployed usage justify retirement.

## Watch-folder UTC synchronization and packaged Python

Owners: `winapp/uploader/simconnect_time.py`, the watcher GUI and updater drain.
The saved `sync_utc_time` field is additive and defaults off for existing
configurations. Both identified MSFS 2020/2024 connections use the common clock
API, separate from per-photo camera/aircraft connections. Missing or
incompatible
simulators preserve the preference and uploads. Three failed corrections suspend
only that connection; reconnection probes capability again. This is permanent
optional-host support, not a reason to remove either simulator generation.

The regression report concerns an MSFS 2024 new-flight UTC mismatch. Adoption
and live behavior of this watchdog are unknown. Native-wire tests cover both
identities, state transitions, date/readback and cancellation. Exact live
day-setter indexing and Live Time/Live Weather effects remain unverified for
both generations; retain the common route until live evidence justifies a
specific adapter. Never substitute accepted HRESULTs for clock readback.

Installer preparation selects x64 CPython 3.14.patch and verifies the actual
frozen interpreter before packaging. Ordinary source execution retains its
existing compatibility; no app version bump accompanies the interpreter check.
Installed release/upgrade acceptance remains separate from build mocks/BASIC.

## Reviewed main ancestry and historical synchronization receipts

[Release lifecycle](RELEASE_LIFECYCLE.md) owns assembly, policy and current reviewed-main synchronization. Schema 4 binds `RECONCILED_FF` to actual reviewed/tagged main merge M, source/tree and original assembly/owner approval. Only fast-forward unchanged selected develop, retain actual ancestry, exact hosted checks, protection and concurrency guards. Equal bytes in a sibling do not qualify; only maintainer changes installed policy.

Retain published `RECONCILED_EQUIVALENT` (observed through v_0.133.3) above its original selected develop with complete tree/authenticated assembly and review, plus original schema linear-Q/receipt readers. Later main FF may descend from their retained result. Reconcile divergence through a reviewed release containing current develop or separately authorized migration. Never rewrite published refs/evidence. New initialization uses protected develop even without prior-Q ancestry, including old manually reconciled Q trees. Old reconciliation assets/test archives are not prerequisites for new source. Early approval uses post-assembly observation and successful Git push establishes publication acknowledgment without redundant cached REST readback.

[Original version-specific receipt evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3624-L3659) preserves observed v_0.133 history and real-Git concurrency/idempotence/identity tests. Live main-following publication still needs reviewed policy and separate human-approved release.

## Gallery title-picture selection compatibility

Owner: gallery cover model/service, editor mutations, sidecars, and the existing
public mutation completion coordinator. `galleries.cover_image_id` remains the
legacy primary reference; nullable `cover_image_ids` adds opt-in Automatic and
ordered multi-photo modes without changing older rows. The protected behavior
is the established single-cover and child-collage output for installations that
have not applied the additive migration or whose row remains `NULL`. Multi-photo
writes fail closed when schema readiness is missing or unknown. Public cards
recheck current image visibility and gallery access; they never trust Admin
selection alone. The writer lease serializes edits, and the public refresh
fingerprint includes ordered selection and uploaded-cover path.

The historical issue/commit records an Admin bulk-route HTTP 500 caused by
missing selectively loaded cover-service declarations; generated runtime plans
must continue to be produced from authored dependencies and qualified by the
hosted workflow. Historical feature adoption is unknown. Keep the legacy path
and access checks indefinitely for existing galleries; retire the compatibility
branch only after explicit installed-schema and deployed-data evidence proves
no supported installation requires it. Regression owners are listed in
`docs/TITLE_PICTURE_SELECTION.md` and `TESTING.md`; browser and hosted
qualification remain separate evidence.

## Owner-selected feature qualification and protected-develop releases (#235)

Use the [installed CI contract](CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract)
and [platform owner map](CI_COVERAGE_REUSE_CONTRACT.md#platform-and-owner-map).
Required Linux/Windows packaging, complete database reports, and separate
advisory macOS remain distinct. Authenticated original workflow bytes determine
retained owner identities; missing jobs never select a more recent contract.

Retain integration schema 1 and release schemas 1–3 readers for immutable
records until supported consumers are proven absent. Usage remains unknown.
New source sealing and protected release ownership follow the
[release qualification boundary](RELEASE_LIFECYCLE.md#qualification-boundary).
Preserve exact Checks IDs and the optional authenticated `matrix_status_id`,
bound to the same SHA, run URL, result and Actions creator. Retain tests for
adverse owners, dispatch refusal, input drift, corruption and release identity.

[Original owner map and incident evidence](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/COMPATIBILITY_LIFECYCLE.md#L3792-L3842) includes runs
40725313291 and 40729700051. Those runs document macOS capacity failure and
original coverage, not macOS adoption or live release acceptance.

## Reviewed untagged dispatcher maintenance merge before 0.132.9

Preserve the version-specific `0.132.9` bridge (PR #230) in `release-origin.mjs`, `start-new-release.mjs` and promotion readers. Main's untagged protected reviewed maintenance merge and immutable v_0.132.8 tag are separate truthful identities. Verify exact merge, human review, immutable workflow blobs, twelve native owners, exact check and complete archive/provider digest. No arbitrary main advancement or version exception; normal origin equality remains for others. [Original one-observed-installation evidence and negative cases](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3705-L3720) retains corruption, PR/review, altered workflow, skipped/duplicate/missing owners and check mismatches. Retire only once permanent 0.132.9 provenance exists and no supported reader/qualification needs the bridge.

## Retired deploy files and installed updater ownership

Owner: `app/release_file_policy.php` and the updater activation/obsolete-file
planner. Historical deploy entrypoints are removed from the repository and new
production inventory. Historical path recognition remains solely to read prior
schema-1 inventory and manifest evidence on supported older installations;
usage is **unknown**. `deploy.bat` and the two scripts under `scripts/` were
updater-owned. Their removal uses the existing trusted installed sidecar or
manifest, guarded activation and rollback. Unknown files must never be deleted
based on a familiar filename. Root `deploy.sh` was outside updater ownership
and is preserved on such installations. `deploy/.htaccess` remains a shipped
security rule protecting historical package directories. No schema migration or
blanket name-based deletion is introduced. This read compatibility is permanent
until supported installed releases no longer need older ownership records;
removal requires migration/installed-consumer evidence. Regression owners are
`production_file_policy_test.php`, `updater_inventory_compatibility_test.php`,
`updater_resumable_state_machine_test.php` and the compact production package
test.

## Admin log clipboard and native text downloads

Owner: `admin-logs.js` and the existing `admin_log_export` controller/service.
The native selected-text copy command is attempted first because the embedded
browser's asynchronous Clipboard API acknowledged writes to its browser-session
clipboard without updating the user's Windows clipboard during #219 acceptance.
The standard asynchronous API remains the fallback when native copying is
absent.
HTTP installations or browsers denying asynchronous Clipboard API access retain
the full diagnostic text in a selectable modal; no successful copy is reported
when clipboard writing fails. Native authenticated TXT links and scoped POST
downloads remain supported without JavaScript. This is permanent support for
ordinary hosting and browser permission policies; usage is **unknown**. Retiring
the manual-copy alternative requires acceptance evidence for supported HTTP and
permission-denied environments. Regression evidence belongs to
`tests/admin_log_export_selection_test.php`,
`tests/fixtures/admin_log_exports.mjs`
and the browser verification in #219. Native HTTP downloads are retained because
Blob URL downloads did not produce a file in the embedded browser; acceptance
verified actual UTF-8 files containing six group events and eleven selected
events in Windows Downloads. Ordinary clipboard and HTTP download support
remains
permanent until supported-browser acceptance proves an equivalent replacement.

## Admin bulk-list Shift selection

Admin bulk lists with item checkboxes support Shift-click ranges within the same
list. Clicking one row and then Shift-clicking another applies the second
checkbox's resulting state to enabled visible rows between them on the current
results page. The range anchor resets when live filtering, paging, or another
row replacement changes the results. Severity filters still determine visible
log rows, and the Selected, This page, and All filtered log export scopes retain
their meanings.

## Independent updater cache reclamation

Owner: updater filesystem/prune cleanup and site-maintenance service.
The existing three-argument `application_update_delete_tree_slice()` API remains
supported with an optional relative cursor and additional result fields.
Existing
updater/CLI callers retain their `removed`, `done` and `elapsed_ms` fields. The
protected environment is PHP 8.1+ shared hosting; cursor-free calls remain valid
for bounded shallow updater work, while the independent GC persists depth state.
This is permanent support for existing callers rather than a timed fallback.
Usage is unknown. `tests/updater_cache_gc_test.php` supplies synthetic safety
and
progress coverage; hosted FULL and production acceptance are distinct gates.

## Develop required-check propagation

Owner: `.github/scripts/develop-integration.mjs`, `integrateDevelop()`.
Integration
[38899855917](https://github.com/klusik/PHP_gallery/actions/runs/38899855917)
passed FULL but GitHub rejected FF one second after creating its required check.
Propagation is the suspected cause; frequency is **unknown**. The narrow retry
retains exact evidence and leases, rejects other/ambiguous errors and is covered
by `tests/develop_integration_test.mjs`. Keep this provider compatibility until
GitHub guarantees immediate enforcement visibility and hosted acceptance proves
safe removal. Feature fixtures do not prove protected installation or live
recovery.

## Retained Actions job inventory provider failures

Owner: `.github/scripts/release-promotion.mjs`, `command()` and `fetchJobs()`.
Release qualification must independently read the complete job inventory of the
exact retained integration attempt. GitHub returned HTTP 502 for the 100-job
page of integration run 38465847308 attempt 2; a complete one-job-page read
returned all 16 jobs. This is a provider read failure, not failed Gallery
runtime
qualification. Usage frequency is **unknown**; the incident is documented in
issue #202.

Only an explicitly classified HTTP 5xx allows one alternate paginated read with
one job per page, on the identical run and attempt. Permission,
missing-resource,
malformed/incomplete evidence and unclassified command errors remain terminal.
The smaller-page read retains total-count completeness, exact check identities
and all mandatory job gates; it cannot authorize writes or accept partial proof.
Regression coverage belongs to `tests/hosted_release_policy_test.mjs`.
Retire the fallback only after supported GitHub retained-job collections have
reliable large-page reads and exact-coverage regression acceptance remains
intact.

## Public iCloud exports and bounded ZIP sources

Owner: `admin-icloud-source.js`, `admin-icloud-download.js`, the existing
browser
uploader and image worker. The observed anonymous Photos sharing protocol can
produce CORS-readable compatible ZIPs for the owner-provided Shared Album. It is
undocumented and may change; strict schema/host/availability failures retain the
explicit manual alternative. No Apple credentials, cookies or Gallery proxy are
introduced. Historical Photos fragments and Shared Album `#/sc,` redirects
remain
separate source inputs. Usage is **unknown**; live Photos Link, physical
large-source
and Safari/Firefox/mobile qualification remain separate evidence requirements.
Retirement of the manual alternative requires those supported-source/client
acceptance proofs; it is not inferred from one successful Shared Album export.

Manual ZIP selections and automatic sources use the existing pull-driven
worker/batcher seam, bounding one original to 64 MiB/the effective server limit
instead of retaining every image. Automatic downloads use OPFS; manual picker
Files are already disk-backed and need no OPFS copy. The former manual
aggregate cap rejected an observed 259.9 MiB screenshot archive before upload;
the preview also incorrectly compared that local source with a 48 MiB PHP
request limit. Manual imports now retain metadata/cursors and exact pending ZIP
batches for retry, preserve mixed-selection order, and inspect all selected
archives before any server write. The inherited ZIP worker owner covers sparse
80 MiB declared-original admission, real worker extraction, mixed order,
integrity skips, exact lost-ACK replay and malformed-later-archive refusal.
These synthetic scenarios do not measure real browser-process memory or prove
Safari/Firefox/physical large-archive acceptance; that usage remains unknown.
Both modes retain 4 MiB directory, 10,000-entry and 2 GiB expanded-data bounds,
and
explicit
ZIP64/multi-disk refusal. Apple's actual exported ZIP appends 205 zero bytes
after
the end record. The shared parser accepts only all-zero suffixes up to 4 KiB,
with unchanged directory/entry/CRC/signature checks; nonzero trailers remain
invalid. Permanent compatibility is justified by ordinary ZIP-library acceptance
and the observed Apple producer; regression fixtures cover both acceptance and
hostile/nonzero/oversized suffix refusal. Tail allocation is at most 69,653
bytes.
Disk files are locked across active/retry work, removed on success/safe failure,
and aged unlocked orphans are reclaimed at the next acquisition. Synthetic
protocol/storage/incremental/replay and existing PDF scenarios run under the
inherited central ZIP owner; BASIC alone does not execute them.

## PDF conversion generations after target loss

Owner: `app/services/gallery_pdf_conversion.php`. Existing v1 markers omit
`render_key` and `generation`; their conversion identity remains the render key
and they remain generation zero. Confirmed replacement of a missing or changed
child creates a new identity while preserving prior markers and their
publication
guards. Empty newer generations advance rather than replacing generation zero.
Legacy-marker usage is **unknown**; preserve this interpretation until supported
installations have an accepted migration. The lifecycle fixture contains
generation-selection, old-marker preservation and empty-orphan assertions;
functional execution remains deferred during BASIC-only implementation.

## Gallery PDF index visibility defaults

Owner: `app/services/gallery_pdf_documents.php` and protected PDF delivery in
`app/controllers/public_media.php`. Existing v1 attachment indexes omit the
manual
`hidden` flag and legacy `ofp_hidden` envelope value; both default to visible to
preserve previously shared documents. New hidden state is enforced for visitors,
including share tokens and anonymous Admin preview. Replacement and index
rewrites
retain those values. Usage of legacy indexes is **unknown**; keep this fallback
while supported installations can contain v1 records without visibility fields.
Retirement requires a verified migration and supported-installation acceptance.
Regression assertions are authored in `gallery_pdf_documents_service_test.php`
and `simbrief_ofp_public_http_test.php`; execution is deferred during BASIC-only
implementation and must not be claimed as verified functional coverage.

## Publication refresh and normal automatic release retirement

- **Pages.** `project-website-dispatch.mjs` verifies latest stable release and Actions Pages, dispatches same workflow only on main in `github-pages`, and has neither Pages write nor OIDC. Main checkout cannot change release run tag ref. Legacy configuration needs explicit owner choice. Owned DevTools capture requires fonts/assets/layout, PNG, viewport width, all six files and route, keyboard, contrast and overflow checks. Preserve wrong-context, superseded/draft and legacy fixture boundaries.
- **Automatic retirement.** Require durable publication bytes, retained native qualification (including schema-3 delta where applicable), immutable tag/tree/parents and owner approval of the exact bot PR. For retained automatic reconciliation, verify exact Q still belongs to protected linear develop, validate the fast-forward and reread both refs and tag identity. If Q is absent, keep `SYNC_PENDING`. Retain valid equivalent-replay receipts. Missing/expired permanent proof stays BLOCKED with original artifact attachment guidance; cleanup publishes no replacement. Verify live deployment and retirement separately from isolated Git fixtures. Retire readers only after all published consumers migrate.

## Policy

Compatibility is a supported behavior when users, installed data, older
clients, host configurations, or documented no-JavaScript flows rely on it.
Keep such behavior until its owner demonstrates the retirement condition below.
An unsupported platform policy may be a retirement candidate without implying
that a corresponding production branch exists.

When adding or materially changing a fallback or compatibility branch, record
in the pull request: its reason, the concrete old behavior/version/environment
it protects, its component owner, and the earliest safe retirement condition.
For high-cost or cross-cutting behavior, add or update a record here. State
“unknown” for unmeasured usage. Do not infer adoption from code, isolated logs
or the earliest Git path. Removal must
include migration and release-note implications where applicable, and a
regression/acceptance proof for the retired scenario. This is review metadata,
not a source parser or a commitment to remove anything on a calendar date.


### CI recovery — retained integration artifact protocol

Preserve immutable origins whose FULL-selected develop advanced outside integration. The [approved CI owner](CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract) uses main-owned maintainer dispatch for the same SHA, with fresh same-run native FULL, real ancestry and explicit no-ref-write proof in schema-1 integration records consumed by `coverage-artifacts.mjs`. No red override or historical-check replacement. Keep origin main/predecessor pins; do not move an older frozen origin to a newer main. [Original fixture and open hosted recovery evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3957-L4009) covers owner/attempt/ref refusal, metadata races and original consumers.

### CI-1 — Local maintainer recovery after CI-first migration

Maintain canonical local diagnosis and generators only for actual GitHub unavailability or explicitly requested environment diagnosis; red/slow CI is not unavailability. AGENTS owns execution, RELEASE and existing scripts own emergency recovery. Local PASS cannot act as hosted approval. Feature commits/push use expressly authorized branch; protected workflows own authorized promotion. Production-host smoke stays manual. `hosted_release_policy_test.mjs` covers missing/stale/red evidence, overrides and branch restrictions. Live write acceptance still needs configured protections and separate approval; usage unknown. [Transition evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L3957-L4009).

### UI-3 — Clipboard exposure and writable FileList availability

- **Reason / protected environment:** Desktop browsers or clipboard sources may
  expose no image files, and older/restricted browsers may not construct a
  DataTransfer or assign an input FileList. Their established chooser/drop and
  ordinary no-JavaScript POST uploads remain usable.
- **Owner:** `admin-upload-selection.js` owns clipboard extraction;
  `admin-upload-queue.js` and `admin-upload-preview.js` own the right-drawer
  local selection, previews and disposal. Existing upload controllers/services
  and the side-panel completion owner retain persistence, progress and security.
- **Evidence:** `admin_upload_clipboard_test.mjs` and the registered
  `admin_upload_clipboard_browser_test.mjs` cover file-only exposure, selection
  preservation on assignment failure, ordinary multipart submission and dynamic
  panel controls. The OS/browser matrix in `TESTING.md` remains manual evidence.
- **Usage:** Clipboard API availability and fallback frequency are `unknown`; no
  new telemetry is collected.
- **Support rationale:** Chooser/drop and no-JavaScript POST remain permanently
  supported input methods. Clipboard input is additive and may never require
  permission polling or a second upload endpoint.

### UI-4: Bounded local miniature fallback

- **Reason / protected environment:** A browser may lack `createImageBitmap` or
  canvas encoding, reject a codec, or receive animated, oversized, unknown or
  metadata-heavy image data. Preview admission must not narrow the existing
  server upload formats or replace the original with a thumbnail.
- **Owner:** `admin-upload-thumbnail.js` owns bounded raster admission and
  serialized decoding; `admin-upload-preview.js` owns format fallback and
  URL/callback disposal. Upload processing, metadata and authorization remain
  with the existing transport/service owners.
- **Evidence:** Registered `admin_upload_thumbnail_test.mjs`, the expanded
  clipboard Chromium fixture, and the real Worker/ZIP operation-key fixture
  cover fallback, original preservation, resource bounds, reset and uncertain
  acknowledgment. Actual OS clipboard/browser results remain in the `TESTING.md`
  manual matrix.
- **Usage:** Decoder support, oversized-image frequency, fallback usage and real
  browser-process memory are `unknown`; no telemetry is added.
- **Support rationale:** A missing local miniature is permanently allowed for an
  otherwise uploadable original. Retirement would require a separate accepted
  browser/format support-policy change, not merely a passing Chromium test.

## Database and migrations

### WIDGET-2 — Public geometry without resize observation

- **Reason / protected environment:** Browsers without `ResizeObserver` must
  still display the original published article and retain viewport/scroll-based
  floating placement. Dynamic control-size invalidation is an additive browser
  enhancement.
- **Owner:** `setupPublicContentWidgets()` in `public-content-widgets.js` owns
  observation and the shared bounded geometry scheduler.
- **Evidence:** The public placement Chromium fixture covers size changes of
  protected controls with observation available; it does not qualify older
  browser engines. Server-rendered and no-JavaScript coverage remain independent
  of this API.
- **Usage:** Browser API availability and fallback frequency are unknown; no
  telemetry is added.
- **Support rationale:** The original in-flow article remains permanently
  supported. Removing the observer guard requires an accepted browser-support
  policy and proof that supported engines provide the API.

### WIDGET-1 — Unsupported persisted source-language metadata

- **Reason / protected scenario:** A restored, older or directly edited
  published widget may have missing or unsupported optional `source_language`
  metadata. Public reads label that content as English so the otherwise valid
  title and body remain visible; current Admin writes still reject unsupported
  codes.
- **Owner:** `public_widget_normalize_public_row()` in
  `app/services/public_content_widgets.php` owns the read fallback.
  `public_widget_normalize()` remains the strict validation path for Admin
  writes.
- **Evidence:** `tests/public_content_widget_public_render_test.php` checks the
  safe fallback label and strict-write rejection. The owned MySQL/MariaDB
  `tests/public_content_widget_db_workflow_test.php` writes an unsupported code
  directly to its disposable row, then verifies the public reader and planner
  keep the content visible with an English label and do not rewrite storage.
  `docs/PUBLIC_CONTENT_WIDGETS.md` defines the visitor-facing language behavior.
- **Usage / introduction:** Unsupported stored values are unmeasured; the
  introduction date of any such rows is unknown.
- **Support rationale:** Keep this fallback while imported, restored or directly
  edited rows can contain optional unsupported language metadata. Retirement
  requires a measured inventory and a documented data-repair policy that
  guarantees those rows cannot silently disappear from public pages.

### UI-2 — Authored metadata language and source-field compatibility

- **Reason / protected scenario:** Existing galleries and photos may have no
  translation row or source-language tag. Gallery fields fall back
  independently;
  an existing photo translation retains blank caption fields. Admin source
  editors must never save a presentation overlay as canonical text.
- **Owner:** `app/services/content_localization.php` and request language policy
  in `app/services/translations.php`. Admin and public browser preferences stay
  independent; explicit language arguments remain supported for existing
  callers.
- **Evidence / tests:** `content_request_language_test.php`,
  `content_localization_model_test.php`, and
  `content_language_workflow_integration_test.php`; investigation scope is in
  `docs/ISSUE_93_LOCALIZATION.md`.
- **Usage:** Missing authored translations and legacy cookie adoption are
  unknown.
- **Support rationale:** Source fallback and explicit language arguments are
  permanent compatibility contracts. Legacy cookie removal would require an
  accepted migration of persisted browser preferences and regression proof.

### UI-1 — Breadcrumb preferences missing on upgraded installations

- **Reason / protected scenario:** Existing galleries and installations have no
  breadcrumb preference. Missing or obsolete gallery values inherit the Theme
  default; missing or obsolete Theme values use the built-in `chevron` style.
  Existing route destinations and server-rendered navigation remain available.
- **Owner:** `app/services/breadcrumbs.php`, the shared view, and gallery/Theme
  settings owners. Physical gallery overrides use existing application settings;
  no optional schema probe or manual migration is required.
- **Evidence / tests:** `breadcrumb_component_test.php`,
  `breadcrumb_gallery_settings_test.php`, `breadcrumb_theme_settings_test.php`
  and the registered `breadcrumb_browser_test.mjs`.
- **Usage:** Preference absence and obsolete identifiers are unmeasured
  (`unknown`).
- **Support rationale:** Missing preferences and unknown style identifiers are
  permanently supported upgrade states. The public gallery helper delegates to
  the shared renderer so existing page composition retains its include contract.

### DB-1 — Legacy migration definition shapes and direct-require runner

- **Reason / protected scenario:** `load_migration_definition()` accepts both
  the historical SQL-list definition and the `{statements, after}` callback
  form. Repair migrations scoped to a PDO and returned an empty list for old
  direct-require runners. This preserves legacy migration consumers while new
  definitions use callback-aware semantics.
- **Owner:** `app/migration_definitions.php` and
  `database/migrations/`.
- **Evidence / tests:** `app/migration_definitions.php`,
  `migration_consistency_test.php`,
  `migration_legacy_runner_compatibility_test.php` (repair files and
  conditional maintenance).
- **Usage:** External direct-require runner adoption is unknown.
- **Earliest safe retirement:** Only after the oldest supported installer or
  updater no longer directly requires migration files, all supported runners
  consume callback-aware definitions, and the direct-require contract is
  explicitly retired. Do not mass-convert immutable historical migrations.

### DB-2 — Applied migration ledger rows with no current file

Updater owner: `updates_jobs/activation.php` with the schema-inspection model.
The c2e2bc77/0.144.3 updater incorrectly required every historical file;
the supplied F8D315905480 job supports this failure path but does not identify
the exact missing file or production ledger. Evidence format 2 preserves all
rows/timestamps and schema, records manifest-proven historical absence as null
and rejects missing declared files. Unversioned saved witnesses retain their
strict original checks; unknown formats refuse. The recovery integration
fixture covers actual historical SQL rows, file corruption, changed ledger and
schema, legacy witnesses and completed rollback. Live upgrade acceptance is
unknown. Permanent support follows the ledger contract; removing the reader
requires proof that no supported stored recovery witness needs it.

Legacy `activate` checkpoints without a first-write receipt require complete
original-byte/backup proof under all three owner locks before pointer release.
New activation intent is persisted before the gate. The fixed Admin controller
also hands off its initial bootstrap lease after authentication and CSRF.
Disposable byte/lock/adverse-state fixtures cover both; real hosting use is
unverified. Retain the old-checkpoint path while deployed unfinished jobs exist.
The public `attempts` field keeps its historical lifetime worker-request
meaning; new labels explain it and runtime waiting is additive. Missing waiting
fields in old jobs default to false. All four catalogs and synchronized
server/browser cards retain support for already stored jobs. Worker failures
gain a private structured receipt and confirmed-log/PHP-log fallback, without
changing public error redaction. The disposable fixture covers logging failure
and absence of secrets; actual hosting PHP-log delivery remains unverified.

- **Reason / protected scenario:** An already-applied `schema_migrations` row
  remains history even when its migration file has been removed; it must not
  reappear as pending work or be silently discarded.
- **Owner:** `app/migration_definitions.php` and
  `app/migrations.php`.
- **Evidence / tests:** `pending_migration_files()` and migration-history
  handling; `migration_consistency_test.php` uses simulated files and applied
  version arrays to cover unknown historical versions, pending files, and a
  fully applied set. It does not insert live database ledger rows.
- **Usage:** Ledger-row frequency is not measured as a product metric.
- **Lifecycle:** Permanent history protection under the current ledger model.
  Reconsider only as part of an explicit, versioned ledger-compaction design
  with backup/upgrade proof; no current removal is planned.

### DB-3 — Duplicate DDL reconciliation on migration replay

- **Reason / protected scenario:** MySQL/MariaDB DDL can partially persist when
  a process stops before recording the migration. Known duplicate-object errors
  are reconciled on replay so the ledger is recorded only after the resulting
  schema is correct, including non-transactional DDL.
- **Owner:** `app/migrations.php`.
- **Evidence / tests:** `apply_migration_statement()` and
  `migration_schema_cache_reset_test.php`.
- **Usage:** Replay events are not an adoption measure.
- **Lifecycle:** Retain for supported MySQL/MariaDB families unless an
  equivalent, equally durable partial-DDL recovery guarantee replaces it.
  A single-engine transaction assumption is not a retirement proof.

### DB-5 — Layout repair before first-install configuration

- **Reason / protected scenario:** `install.php` runs the layout-semantics
  callback before `config.php` and the first administrator exist. The repair
  must
  use the installer PDO for the shared writer lock and the installer-owned
  `galleries/` root rather than assume application bootstrap has run. Configured
  upgrades retain their configured gallery root and legacy/persistent Trash
  roots.
- **Owner:** `gallery_description_layout_compatibility.php` and the canonical gallery edit
  model.
- **Evidence / tests:** `installer_first_install_test.php` exercises config-free
  HTTP installation, busy refusal and retry;
  `gallery_description_layout_compatibility_test.php`
  retains upgrade, fresh-state and interrupted sidecar/database replay coverage.
- **Usage:** Unknown; the issue documents one failed installation.
- **Lifecycle:** Permanent while standalone pre-configuration installation is
  supported. Retirement requires an equivalent tested installation protocol that
  supplies configuration before callbacks without weakening writer exclusion or
  replay.

### DB-4 — Unsupported database-floor and former query-workaround rationale

Use the [database support and retirement contract](DATABASE_SUPPORT.md#compatibility-retirement-handoff) and
`tests/database_engine_contract_test.php` for current MySQL 8.4 and MariaDB
10.11/11.4 workflow representatives. Unsupported-version deployment is unknown.
The [former window-function rationale and floor evidence](https://github.com/klusik/PHP_gallery/blob/15844d92bd314b719efa3d74663974030be8f796/docs/COMPATIBILITY_LIFECYCLE.md#db-4--unsupported-database-floor-and-former-query-workaround-rationale)
describe policy, with no confirmed version-specific runtime branch. Keep Smart
Gallery query and digest index behavior until correctness, performance and
safety review proves a change.

## Transport compatibility

### WinApp HTTP dates in Retry-After

Legacy and linked Gallery transports share `validated_retry_after` in
`winapp/uploader/linking/core.py`. Retain support for all three HTTP-date forms
for compatibility with older servers and proxies. Only `asctime` has implicit
UTC. The existing delay bound and refusal of conflicting headers still apply.
Production use of obsolete date forms is unknown. HTTP permits them for
recipients, so the parser keeps the compatibility path permanently.
[RFC 9110, section 5.6.7](https://www.rfc-editor.org/rfc/rfc9110.html#section-5.6.7).

### HTTP-1 — Explicitly trusted TLS-terminating proxies and HTTPS wrappers

- **Reason / protected scenario:** Shared-hosting proxies may deliver browser
  TLS
  over HTTP to PHP. Core/Admin and Viewer transport use one resolver, accepting
  this topology only with both `security.trusted_proxies` (exact IPv4/IPv6 or
  CIDR)
  and `security.trusted_proxy_protocol_headers`. Client-IP header opt-in remains
  independent. Direct TLS and HTTP installations retain their existing behavior.
- **Owner:** `app/services/client_ip.php::request_transport_is_https()`;
  `app/helpers_request.php::request_is_https()` and `viewer_request_is_https()`
  retain their established caller entry points. Core loads the service lazily
  before session startup without loading Viewer identity or account storage.
- **Migration / safety:** Previously generic Core HTTPS detection accepted
  forwarded protocol from any peer, including a forged direct-client assertion
  (BH-03). Configure the actual proxy scope and protocol header opt-in before
  upgrading a TLS-terminating installation. The proxy must overwrite enabled
  client-supplied headers. Ambiguous or conflicting enabled values cannot prove
  HTTPS. Existing configured HTTPS base URLs are not downgraded by the resolver.
- **Evidence / tests:** `tests/request_https_proxy_test.php` first reproduced
  the
  forged HTTPS assertion, then covers direct transport, exact/CIDR proxy trust,
  IPv6, header opt-in/ambiguity, public URL schemes and Admin cookie Secure
  flags.
  `viewer_authentication_phase06_test.php` retains Viewer policy coverage.
- **Usage:** Proxy topology and wrapper adoption are unknown; no production
  measurement is inferred from source age or test coverage.
- **Support rationale / retirement:** Direct transport, explicitly configured
  proxy hosting and both wrapper entry points are permanent supported contracts.
  Wrapper removal needs complete caller migration and equivalent regression
  coverage. Unrestricted forwarded-header acceptance is unsafe and is retired;
  it is not retained as an implicit configuration fallback.

## Updater and release compatibility

### UPD-6 — Source ZIPs without HTTP Range support

- **Reason / protected scenario:** GitHub's codeload source archive can ignore
  Range and return HTTP 200. Short workers then repeatedly replace the same
  partial archive without reaching extraction. Cached PHP stat results can
  additionally misreport newly written bytes, including resumed completion.
- **Owner:** `updates_jobs/download.php` owns refreshed measurements, bounded
  restart counting and published-archive selection. `updates_filesystem.php`
  recognizes the flat production ZIP and the historical source wrapper.
- **Safety:** Three incomplete full-response restarts select a published asset
  through one metadata request per slice. Its canonical URL, version, original
  full commit, positive size and SHA-256 are required. Raw ZIP digest validation
  precedes extraction regardless of the optional per-file verifier. A retry
  clears old archive receipts and keeps the commit. No request limit is raised.
- **Tests:** `updater_download_transport_test.php` covers both confined transport paths,
  resumed file sizes, short writes, fallback identity and digest refusal,
  evidence preservation and retry. Require exact hosted qualification.
- **Usage / support rationale:** Production frequency and installed-client
  distribution are unknown. Preserve source archives for unpublished snapshots
  and older releases; no matching asset may be inferred from version alone.
  The first hop from an older installed downloader remains operator acceptance
  work. Safe retirement requires a supported upgrade floor and equivalent
  bounded download/identity coverage, not a passing fast-network check.

### UPD-7 — Published stable release identity and retry opportunity (#463)

- **Reason / protected scenario:** A mutable `main`/`master` version marker is
  not proof that a complete stable package was published. A delayed or
  incomplete publication must not create an install job, and repeated
  transient failures must not leave an untouched installation locked behind a
  failed active pointer.
- **Owner:** Update discovery obtains the published latest stable release and
  exact tag-ref identity. Stable jobs pin release and asset ids, canonical
  `production.zip` URL, bytes and provider SHA-256 before transfer; the download
  and package stages verify these values before installation. Newly created
  Advanced commit jobs retain only their selected commit source archive.
- **Safety:** Only a published, non-draft, non-prerelease `v_<version>` release
  with one uploaded canonical asset, positive size and SHA-256 is eligible.
  Annotated refs are peeled to a commit and stable eligibility never follows a
  moving branch marker. Advanced explicit commit installs retain their beta,
  develop and feature source behavior. Three bounded retries preserve the same
  artifact and completed checkpoints while honoring provider waits. After those
  attempts stop, a 30-minute hard-reset window starts at the last failure. Cron
  or an eligible visit may automatically release a stopped pre-activation job
  after that window if it proves no live-write intent began; no Admin click is
  needed and the job, trusted bytes, checkpoints and backups remain. A valid
  same transient candidate may resume immediately from retained bytes and
  checkpoints; deterministic invalid artifacts stay excluded, and enabled
  discovery may find a newer release. Recovery
  after activation or migration intent remains forward-only; migration rollback
  behavior is unchanged. Already persisted jobs keep their saved package and
  checkpoint identity, including the legacy same-commit source-to-release
  fallback where present. No automatic release follows live-write intent; manual
  FTP/repair policies and the separate ten-minute killed-manual-slice deadline
  are unchanged. No new cleanup sweep or updater ownership is added.
- **Evidence / tests:** Tests must cover absent/draft/incomplete metadata,
  publication becoming available later, exact lightweight and annotated tag
  identities, byte/digest and release-version binding, same/older stable
  availability, retry checkpoint retention, provider waits and untouched-state
  release. Numeric cURL transport codes remain bounded retry evidence while
  raw transport messages stay private; 403/429 responses retain their rate-limit
  classification and provider wait headers. No test or hosted qualification
  result is claimed by this record.
- **Usage / support rationale:** Installed-client frequency and host behavior
  are unknown. The 1.8.10 first hop may require a complete published package
  overlay by FTP followed by **Finish FTP update**, preserving configuration,
  media, database contents and backups. This does not prove subsequent
  unattended operation. Keep the stable-release identity and safe-recovery
  contract while automatic updates are supported; retirement requires an
  explicit updater support-floor change and equivalent immutable-source proof.


### FILES-1 — Windows layout-migration sidecar sharing locks

- **Reason / protected scenario:** Windows briefly refused atomic replacement of
  an owned `gallery.json` during the release audit. The existing
  layout-migration
  owner retries the same complete staging file for at most ten attempts with
  nine
  50 ms pauses; other platforms retain one attempt.
- **Owner:** `app/services/gallery_description_layout_compatibility.php`.
- **Safety:** Recheck the original bytes before each retry, refuse concurrent
  edits or persistent storage refusal, never delete the previous sidecar, retain
  its permission-mode behavior, and remove only the owned staging file. A
  staging
  file that inherited read-only mode becomes owner-writable only for cleanup.
- **Evidence / tests:**
  `tests/gallery_description_layout_compatibility_test.php`
  injects a transient refusal, verifies bounded Windows recovery and unchanged
  non-Windows refusal, intervening-edit preservation, read-only refusal and
  staging cleanup; existing rollback and per-document replay cases remain.
- **Usage:** Production sharing-refusal frequency is unknown.
- **Support rationale / retirement:** Permanent support while Windows is
  supported. Removal requires an alternative atomic commit proven with transient
  locks, persistent refusal, concurrent edits and migration replay.


### UPD-4 — Windows updater checkpoint sharing locks

- **Reason / protected scenario:** Windows readers can briefly deny replacement
  of a just-written updater checkpoint. Retry the same complete staging file for
  at most ten rename attempts with nine 50 ms pauses; never delete the prior
  checkpoint to obtain replacement permission. Other platforms use one attempt.
- **Owner:** `app/services/updates_jobs.php` and
  `app/services/updates_jobs/state.php`, the existing updater state persistence
  owner.
- **Tests:** `tests/updater_resumable_state_machine_test.php` covers complete replacement,
  persistent destination refusal, staging cleanup, prior checkpoint preservation
  on Windows read-only refusal, and 620 resumable archive-entry checkpoints.
- **Usage:** Production sharing-lock frequency is unknown.
- **Support rationale / retirement:** Permanent support for Windows file-sharing
  semantics while Windows is supported. Removal requires a replacement atomic
  persistence mechanism proven with transient locks, persistent refusal and
  existing durable-job recovery; no calendar retirement is assumed.

### UPD-1 — Positive manifest ownership bridge for archives without sidecar

- **Reason / protected scenario:** An incoming production-files sidecar may be
  absent in an older supported archive. The updater then accepts only safe
  positive paths owned by the core manifest and recognized guards. A present
  but invalid sidecar fails closed; absence is not treated as arbitrary trust.
- **Owner:** `app/release_file_policy.php` and updater archive
  validation. Oldest supported archive unknown.
- **Evidence / tests:** `tests/production_file_policy_test.php` covers valid
  positive membership, invalid-sidecar refusal, older ZIPs, and unlisted
  paths; `tests/updater_safety_model_test.php` covers updater safety.
- **Usage:** Archive-sidecar adoption is not aggregated.
- **Earliest safe retirement:** After the bridge upgrade window is documented
  and every supported installer/updater archive plus prior ownership state has
  valid positive inventory. Do not substitute a calendar date for the
  supported-upgrade floor.

### UPD-2 — Incoming schema-1 companion membership for installed readers

- **Reason / protected scenario:** The installed pre-WinApp reader validates
  every incoming production path before the replacement reader is activated.
  Listing newly distributed WinApp sources in the base list prevents those
  installations from updating. The additive `companion_files` field keeps the
  base readable while current packaging includes the reviewed companions;
  neither reader grants CMS updater ownership to companion files.
- **Owner:** `app/release_file_policy.php` and
  `scripts/generate_production_files.php`.
- **Evidence / tests:** `tests/updater_inventory_compatibility_test.php` uses
  trusted frozen installed-reader functions to reproduce error reference
  `385BCD5058D6`, validate the real incoming inventory and compare archive
  activation scopes. `tests/production_file_policy_test.php` covers both
  schema-1 layouts, optional-field validation, disjoint package lists and
  private-state/updater-ownership refusal; real deploy regression retains
  companion sources in folder/ZIP packages.
- **Usage:** Supported installed-reader adoption is unknown. One supplied
  online failure reports version 0.119; this is not an aggregate usage metric.
- **Earliest safe retirement:** Only after the supported installed-updater
  floor explicitly excludes the old reader, deployments have a verified
  migration path and incoming archive qualification covers that new floor.
  Existing archives without the optional field remain readable. Never obtain
  compatibility by executing PHP supplied in an incoming archive or granting
  companions authority over installation-owned state.

### UPD-5 — Additive companion resources for installed validators

- **Reason / protected scenario:** The reported 0.135.1 to 0.136 update stopped
  before activation with `C35BC3B622B0`. Its installed companion-aware reader
  rejects the new DejaVu font/license in `companion_files` before a replacement
  validator can run. Testing only the current and pre-companion readers missed
  this schema-generation boundary.
- **Owner:** `app/release_file_policy.php` and
  `scripts/generate_production_files.php`. Schema 1 adds optional
  `companion_resource_files`, strictly limited to reviewed non-updater
  resources.
  Stable companion entries remain in the original field. Current readers also
  retain the original published resource placement. No installed-version
  dispatch, incoming-code execution or weaker path/ownership checks are added.
- **Evidence / tests:** `updater_inventory_compatibility_test.php` uses a frozen
  trusted 0.135.1 reader to reproduce the exact failure and accept additive
  resources with unchanged CMS activation ownership. It retains the existing
  pre-companion fixture. Policy regressions reject malformed, unsafe, duplicate,
  unordered or updater-owned resources. The real folder/ZIP builder checks full
  font/license bytes, with mandatory Linux/Windows package coverage and
  independent advisory macOS coverage under current owner contract 4.
- **Usage / retirement:** The supplied production failure confirms this reader
  generation remains deployed; aggregate adoption is unknown. Preserve the
  additive format until supported installed readers no longer validate the old
  field with its historical allowlist. Direct-upgrade mechanics do not establish
  arbitrary historical database/hosting acceptance. Published 0.136 assets stay
  immutable; the corrected inventory needs a newly authorized release.

### UPD-7 — WinApp catalogs in the production inventory

- **Reason / protected scenario:** The translated WinApp source in production
  packages needs its three gettext catalogs. The published 1.5.7 updater reads
  `companion_resource_files` with an exact font/license allowlist.
- **Owner:** `app/release_file_policy.php` and
  `scripts/generate_production_files.php` put the exact catalog paths in
  optional `companion_locale_files`. Older readers consume the fields they
  recognize. The catalogs are distribution assets outside CMS activation.
- **Evidence / tests:** The real folder and ZIP builder checks catalog bytes.
  Updater compatibility fixtures exercise a new package against the retained
  reader and the published resource constraint, including refusal if a catalog
  is written into the old resource field.
- **Usage / retirement:** Installed reader adoption is unknown. Retain the
  additive list while upgrades from readers with the font/license allowlist
  are supported. Retirement requires a documented newer updater floor and a
  verified upgrade path for installations on that floor.

### UPD-8 — WinApp backend files in the production inventory

- **Reason / protected scenario:** The packaged WinApp source entry point and
  build command depend on split requirements, the Qt Quick scene and onedir
  build inputs. Older CMS validators check their companion fields before
  activating an update.
- **Owner:** `app/release_file_policy.php` and
  `scripts/generate_production_files.php` admit the reviewed paths through
  optional `companion_backend_files`. The CMS updater still activates the
  existing updater subset, and WinApp Setup retains its own version and files.
- **Evidence / tests:** `production_file_policy_test.php` exercises exact path
  and field validation. `production_package_test.php` checks production folder
  and ZIP bytes. `updater_inventory_compatibility_test.php` checks a new
  inventory against the retained installed readers and their activation sets.
- **Usage / retirement:** Installed reader adoption is unknown. Keep the
  additive field while compatible upgrades from those readers are supported.

### UPD-3 — Windows checkout line endings in production inventory verification

- **Reason / protected scenario:** Git may convert the checked-in JSON inventory
  to CRLF on Windows. Comparing those bytes with generated LF text must not
  reject an otherwise identical reviewed production list.
- **Owner:** `scripts/generate_production_files.php` through
  `production_files_inventory_content_matches()`.
- **Evidence / tests:** `tests/production_file_policy_test.php` accepts CRLF
  conversion and still rejects actual content changes. The generator normalizes
  only CRLF to LF; membership, path safety and manifest hashes keep their
  existing strict checks.
- **Usage:** Windows checkout adoption is unknown.
- **Permanent-support rationale:** LF and CRLF are supported Git checkout
  representations. Retire normalization only if support for CRLF checkouts is
  explicitly ended and supported Windows build/packaging environments prove
  canonical LF handling. This is not an archive-integrity normalization rule.

## Translations and language preference

### I18N-1 — PHP catalogs when a language JSON pack is absent

- **Reason / protected scenario:** `translation_load_language()` reads the
  maintained JSON pack first and uses the matching PHP dictionary only when
  that JSON file is absent. A present malformed JSON pack does not silently
  switch formats; it resolves to empty catalog data.
- **Owner:** `app/services/translations.php` and
  `app/lang/`.
- **Evidence / tests:** `tests/translation_catalog_consistency_test.php`
  validates maintained catalogs. `tests/translation_catalog_chunks_test.php`
  exercises large canonical packs, last-duplicate-key semantics, native JSON
  formatting, malformed input, cache invalidation and absent-JSON PHP fallback.
- **Usage:** Format fallback adoption is unknown.
- **Earliest safe retirement:** Only after supported packages and upgrade
  scenarios guarantee every supported JSON pack, the product owner explicitly
  ends PHP-catalog compatibility, and an absent-pack regression is replaced by
  a documented fail-safe.

The translation service privately caches bounded chunks to avoid oversized PHP
hash tables on public requests. Maintained one-member-per-line JSON uses native
per-value decoding; minified or multiline editable JSON permanently retains the
native whole-document reader. The optimization never accepts invalid JSON or
silently changes to PHP when JSON is present. Bulk dictionary consumers retain
their complete return shape. Pack metadata discovery does not retain dictionaries
for otherwise unused languages. Canonical metadata discovery retains only keys
and the language display name, releasing other values after native parsing;
explicit lookups still use request caching. Production formatting adoption is
unknown; keep both formatting paths while editable packs are supported.

### ADMIN-MAINT-1 — Historical Overview maintenance links

Owner: Admin dashboard/Maintenance Center controllers and dashboard
workspace JS.
System tools now owns the former Overview maintenance groups. Saved query links
redirect before loading dashboard data; fragment-only bookmarks use the
controller-rendered destination in browser JS. Already-open older clients retain
the authenticated deferred endpoint and its diagnostics. Without JavaScript,
fragment-only links land on Overview and the Maintenance Center menu remains
available. Adoption is unknown, so these small navigation adapters remain
permanent while historical Admin URLs are supported. The deferred-controller
fixture covers guards and redirect work exclusion; the HTTP gallery workflow
covers all three native tabs and a legacy redirect. Desktop/narrow IAB review
uses 6.1-terra. No new root menu item or storage migration is introduced.

### I18N-2 — Canonical English and key fallback

- **Reason / protected scenario:** `t()` resolves the active catalog, canonical
  English, caller default, then key so incomplete translations do not erase
  visible labels or break older callers.
- **Owner:** `app/services/translations.php` and
  `app/lang/en.json`.
- **Evidence / tests:** `tests/translation_catalog_consistency_test.php`
  checks English keys and four maintained catalogs.
- **Usage:** Missing-key frequency is not reported as product adoption.
- **Lifecycle:** Permanent user-facing fallback contract; no removal planned.

### I18N-3 — Legacy shared Admin language cookie/session mirror

- **Reason / protected scenario:** Admin language preference resolution
  preserves the `cms_admin_language` session value, dedicated Admin cookie,
  older shared `cms_language` cookie, and a `cms_language` session mirror.
  Public language preference remains separate and current.
- **Owner:** `app/services/translations.php` and
  request
  language/session bootstrap.
- **Evidence / tests:** `tests/public_language_preference_test.php` and
  `tests/session_context_test.php` cover Admin/Public separation, mirrors,
  reset, and diagnostics.
- **Usage:** Existing cookies/session values are not counted.
- **Earliest safe retirement:** Stop emitting the shared alias first; preserve
  readers through at least the one-year cookie max-age and supported-session
  horizon, then expire/migrate stored Admin preference while preserving it.
  Never merge the Public dedicated preference into this alias.

## Core runtime and session contracts

### CORE-3 — Maintenance Center full-bootstrap task consumers

- **Reason / protected scenario:** CLI/test consumers that load the complete
  bootstrap already have Maintenance Center subsystem dependencies and may call
  task steps without a request kernel loader. Selective HTTP routes inject one
  for each separate analysis/execution request.
- **Owner:** `app/services/maintenance_center.php` and its analysis/execution
  workers; HTTP injection belongs to
  `app/controllers/admin_maintenance_center.php`.
- **Evidence / tests:** `tests/maintenance_center_test.php` covers
  phase-specific
  module selection, controller injection and loading before task callbacks;
  `scripts/runtime_dynamic_dependencies.php` registers the reviewed loader.
  A localhost `media.deep_verify` analysis failed when assigned the site worker,
  which omitted the thumbnail summary service. Both phases now defer to the
  existing thumbnail owner. The isolated runtime-module fixture verifies all
  five thumbnail adapters without a full-bootstrap fallback.
- **Usage:** Full-bootstrap consumer adoption is unknown.
- **Earliest safe retirement:** Migrate all supported CLI/test consumers to an
  explicit loader and prove their include contracts before removing the optional
  null-loader path. Never replace selective HTTP loading with umbrella loading.

### CORE-1 — Two-argument ModuleLoader construction

- **Reason / protected scenario:** An optional `null` third file-order argument
  preserves historical two-argument construction for consumers using a
  dependency-first manual plan. The official bridge supplies the compiled
  third order.
- **Owner:** `app/runtime/ModuleLoader.php`
  and `app/runtime/bridge.php`.
- **Evidence / tests:** `tests/runtime_kernel_test.php` covers two-argument
  construction and composed plans.
- **Usage:** External constructor usage is unknown.
- **Earliest safe retirement:** After all in-repository consumers use the
  explicit order and the project publishes an intentional unsupported-API
  boundary for external consumers. Do not infer external non-use from local
  search results.

### CORE-3 — Module validation lifetime and optional opcode caching

- **Owner:** `app/runtime/ModuleLoader.php` and the existing early Test Run
  trace.
- **Protected behavior:** Complete composed-plan shape/path/graph validation
  remains per loader/request, including unselected modules. A physical path is
  checked once per `load()` preflight, before includes, and checked afresh when
  another unloaded module selects it in a later load. No persisted validation
  receipt, APCu, file cache or extension-dependent fallback is introduced.
- **Ordering/failure:** Canonical layer/lexical order is checked linearly;
  file completion counters retain the dependency-first completed prefix, even
  if independent branches finish in a different order or a later include fails.
  `require_once`, selective roots and the legacy two-argument API remain.
- **Updates/concurrency:** Request-local preflight sets have no shared writers
  or invalidation races. Existing activation gates protect partial deployment.
  Server OPcache invalidation is still the hosting operator's responsibility;
  disabled timestamp validation requires reset/restart during deployment.
- **Evidence/usage:** `runtime_kernel_test.php` covers shared files, scope,
  missing/replaced paths, cycles and canonical/partial completion. The targeted
  disposable HTTP benchmark separates opcode-cold and warm requests; production
  hosting adoption and real traffic performance remain unknown.
- **Lifecycle:** PHP 8.1 and hosting without optional cache extensions are
  permanent support. No cache requirement or retirement date is introduced.

### CORE-2 — Flat session keys and domain-owned semantics

- **Reason / protected scenario:** `app/session_context.php` centralizes
  flat-key get/set/remove access while preserving the existing key names,
  inactive-CLI seeded values, and unrelated sibling keys. Translation,
  Navigraph cache/OAuth, gallery access, NSFW acknowledgement, and flash keep
  domain semantics in their owning services.
- **Owner:** `app/session_context.php` plus each
  domain session owner.
- **Evidence / tests:** `tests/session_context_test.php` and
  `tests/request_session_helpers_test.php`.
- **Usage:** Key-level usage is repository-observable; external session
  consumers are not measured.
- **Lifecycle:** Established current state contract; no removal planned.
  Redesign requires a versioned namespace, dual-read/migrate-on-write or an
  explicit expiry window, and key-by-key compatibility regression coverage.

## Media and routing

### MEDIA-1 — Responsive and progressive thumbnail renderers

- **Reason / protected scenario:** `responsive` provides complete server
  responsive markup and no-JavaScript behavior; `progressive` provides a
  real small first image and bounded near-viewport sharpening. The selected
  gallery setting accepts both permanent values and normalizes invalid values
  to progressive.
- **Owner:** `app/services/public_thumbnail_rendering.php`,
  responsive HTML helpers, and progressive browser modules.
- **Evidence / tests:** `tests/public_thumbnail_rendering_model_test.php`,
  `tests/progressive_thumbnail_renderer_test.mjs`, and the renderer browser
  fixture.
- **Usage:** Configured mode is measurable; aggregate visitor traffic by mode is
  unknown.
- **Lifecycle:** Both machine values and pipelines are permanent supported
  behavior. Keep semantic image markup, alt text, authorization, and no-JS
  behavior in both. No removal planned.

#### Retired responsive sizing script

The [#413 source audit](https://github.com/klusik/PHP_gallery/issues/413) found
`data-responsive-thumbnail` only in JavaScript consumers. Supported installation
customizations use Theme settings and CSS. Use of the marker in privately
modified PHP templates is unknown. The script's imports, Admin fragment hooks
and asset revision entry were removed together. Responsive
selection uses the server-rendered `picture`, `srcset` and `sizes` attributes
on initial navigation and after fragment replacement. The progressive renderer
owns its observer lifecycle. Hosted candidate preparation refreshes updater and
package inventory for the removed file.

### MEDIA-2 — JPEG compatibility derivatives alongside WebP

- **Reason / protected scenario:** Legacy JPEG derivatives remain available
  alongside WebP for consumers that cannot use WebP. The indexed cleanup
  inventory deletes only registered legacy JPEG derivatives, not originals or
  WebP files.
- **Owner:** `app/services/thumbnail_compatibility.php` and thumbnail format/
  metadata services.
- **Evidence / tests:** `tests/thumbnail_compatibility_model_test.php` and
  `tests/thumbnail_format_metadata_consistency_test.php`.
- **Usage:** Inventory count/bytes are measurable; actual served-format need
  is unknown.
- **Earliest safe retirement:** Only after the indexed legacy inventory is
  empty and supported consumers demonstrate that JPEG derivative demand is
  absent. Keep explicit non-destructive inventory and cleanup until then.

#### Legacy derivative URLs

The public image and thumbnail controllers continue to resolve existing
derivatives for supported legacy URLs, including opt-in JPEG. For #609, ordinary
public GET and HEAD use existing files through the same visibility and geometry
checks. Missing files use the existing unavailable response or display
derivative fallback. Scheduled maintenance and admitted warmup own background
generation. The administrator GET repair path remains for an already authorized
legacy request. Usage of missing legacy variants on production installations is
unknown. Keep the existing URL forms and access checks until supported clients
and usage evidence justify retirement.

### MEDIA-3 — Header-first MIME detection with fileinfo compatibility fallback

- **Reason / protected scenario:** Common JPEG, PNG, GIF, and WebP media is
  identified from its image header before fileinfo is consulted. PHP 8.5.11's
  fileinfo libmagic path allocates a 7 MiB read buffer even for a tiny image.
  The existing fileinfo path remains for supported `image/*` formats such as
  SVG, BMP MIME aliases, and legacy files whose headers are not in the common
  fast-path set; file extensions do not establish image identity.
- **Owner:** `app/services/dng_derivatives.php`.
- **Evidence / tests:** `image_source_mime_for_derivatives()` and
  `image_public_display_file()`; `tests/image_decode_pipeline_test.php` covers
  JPEG content with a misleading extension, supported raster MIME values,
  SVG fallback, and rejection of non-image content.
  Upstream PHP 8.5.11 defines the
  [7 MiB read bound](https://github.com/php/php-src/blob/php-8.5.11/ext/fileinfo/libmagic/file.h#L471)
  and
  [allocates that buffer before reading the file](https://github.com/php/php-src/blob/php-8.5.11/ext/fileinfo/libmagic/magic.c#L201).
- **Usage:** Per-format media requests and fallback rates are not measured.
- **Lifecycle:** Keep header inspection for recognized raster content and the
  fileinfo compatibility path for other formats and historical MIME aliases.
  Reconsider the fallback only after every supported legacy image format has
  a tested, trustworthy alternative MIME detector; do not replace content
  detection with extension-based guesses.

### MEDIA-4 — Previously emitted SimBrief PDF query URLs

- **Reason / protected scenario:** Earlier OFP View/Download actions emitted
  `index.php?page=media&id=GALLERY_ID&ofp=1`. Bookmarks, saved HTML, and
  unmodified clients may continue using this overloaded image/PDF route.
  Current actions use `gallery_ofp_pdf` with a gallery ID and a same-origin
  URL derived from the actual mount path so visitors on host aliases or
  non-root installations do not cross origins for PDF.js.
- **Owner:** `app/controllers/public_media.php` retains the legacy dispatch;
  `app/controllers/public_gallery_controls.php` authors current links;
  `app/services/simbrief_ofp_attachments.php` enforces the shared gallery
  authorization and local-file integrity policy.
- **Evidence / tests:** `simbrief_ofp_public_http_test.php` exercises anonymous,
  authenticated and denied legacy/current delivery on root/subdirectory
  `index.php` routes. `public_media_authorization_contract_test.php` covers
  the actual password, token, NSFW and visibility policy.
- **Usage:** Unknown; no measurement of historical PDF URL usage is available.
- **Support rationale / retirement:** Keep the old query branch until existing
  links can be migrated or a versioned retirement with real hosted evidence
  is approved. Both routes must remain equally protected; the compatibility
  route must never become a public static-file bypass.

### MEDIA-5 — Original gallery PDFs and converted page destinations

- **Reason / protected scenario:** General PDF attachments use a gallery-local
  stable document ID and same-origin protected route while retaining original
  PDF bytes. Their index is separate from the SimBrief OFP manifest so manual
  documents and OFP imports do not overwrite one another. Conversion supports
  either a reserved private child or PNG pages appended after existing photos. A
  source-bound reserved PDF child cannot be made public or unpublished until its
  conversion is complete; incomplete or cancelled work must first be finished or
  safely reconciled. This guard applies only to the reserved PDF child and
  leaves append targets and existing JPG page galleries unchanged.
- **Owner:** `app/services/gallery_pdf_documents.php` owns original documents;
  `app/services/gallery_pdf_conversion.php` owns resumable conversion state;
  source-gallery `.gallery-pdf-conversions/` sidecars hold markers for both
  private-child and append targets. `app/controllers/public_media.php` retains
  gallery access checks and the legacy OFP PDF-delivery route. The former
  `simbrief_action=convert_pdf_pages` browser request returns HTTP 409 with a
  reload prompt; the server-rasterizer helper remains only for CLI/test
  compatibility consumers and is not called by browser actions.
- **Ordinary upload default:** The browser document workflow attaches only the
  original PDF unless the administrator explicitly checks the Advanced
  conversion
  option. Missing controls also mean attachment only, so an older form cannot
  silently create a private child. The operation retains that choice across
  retries; acknowledged originals are not attached again. This opt-in policy is
  permanent, and existing separately launched document conversion remains
  supported.
- **Evidence:** The document service fixture covers exact bytes, stable
  identity,
  explicit replacement/deletion confirmation and digest changes. Hosted
  qualification, browser device coverage, and live deployment authorization
  remain pending for the exact candidate.
- **Usage:** Per-document route and conversion-destination usage is unknown; no
  usage measurement is collected.
- **Support rationale / retirement:** Keep the existing OFP manifest and
  `media&ofp=1` resolver for stored OFP files and historical links. Keep the
  original PDF alongside generated PNGs in both destination modes. Photo ZIP
  exports and gallery-migration transfers do not enumerate manual-document
  sidecars; full filesystem backups must include the hidden document and
  conversion directories. No document-specific import/restore workflow exists.
  Revisit
  these contracts only after stored IDs/markers and historical links have a
  measured migration path and replacement hosted evidence.

### ROUTE-1 — Query routes and clean URL aliases

- **Reason / protected scenario:** Query routes remain the canonical
  compatibility form. Pretty/clean path mapping is a convenience when rewrite
  rules are available.
- **Owner:** `app/bootstrap/routing.php`, dispatcher, and
  URL producers.
- **Evidence / tests:** `tests/route_reference_integrity_test.php`,
  `tests/public_media_url_rewrite_test.php`,
  `tests/public_media_version_routing_test.php`, and the HTTP-entry fixture
  from #78.
- **Usage:** No aggregate route-form metric is collected; existing access logs
  may provide local evidence.
- **Lifecycle:** Query routing is permanent. Removing clean paths requires an
  explicit public-URL breaking policy and proof for generated/bookmarked URLs.

## WinApp, upload, and downloads

### WINAPP-RECOVERY — Uncertain FIFO heads and retained stops

- **Reason / protected scenario:** Installed WinApp 1.1.1 encountered an
  ambiguous linked HTTP 503 after queue sequence 443; sequence 444 blocked
  80 later accepted photos. A gallery ordinal or matching image does not prove
  that operation committed. Folder inspection changed displayed dry-run labels;
  a durable queue reset was not established by the incident evidence.
- **Owner:** `watcher/queue.py` retains source generations and explicit
  dispositions; `watcher/recovery.py` coordinates leased, head-specific decisions.
  Watcher marshals consumer decisions; the shared recovery dialog and FlightUI
  expose Resume, safe skip, retained stop and Hide.
- **Compatibility:** Existing v1/v2 journals retain target, session, cutoff and
  admission order. Recovery never upgrades an observation into a receipt or
  automatically replays an unknown operation. A skip retains the source and
  reviewed uncertainty separately from upload success. Durable decision intent
  permits repair after linked-history publication but before queue publication.
  An explicit retained stop prevents unattended resumption of that capture.
  Optional source and acknowledgement timestamps absent in older v2 journals
  remain unknown. The queue and preview owners retain exact generation/hash
  validation without requiring the newly recorded timestamp field; installed
  1.1.1 journals require this compatibility until their retained work drains.
- **Evidence / limits:** Deterministic fixtures model 81 accepted pending
  sources and compare persisted journal bytes around read-only inspection.
  In installed 1.1.1, the operator confirmed that Stop Watcher, Keep files
  locally, history review, reconnect, Start and a newly created screenshot
  restored uploads. This closes the old session and does not prove the earlier
  uncertain operation failed. It is compatibility evidence for the prior-result
  blocker; the new workflow must preserve the current session instead.
  Hosted Windows UI evidence is distinct from installed-client and production
  acceptance. Server 503 cause, cross-version usage, power-loss behavior and
  non-local filesystem durability remain unknown. No server receipt endpoint or
  exactly-once retry guarantee is introduced.
- **Retirement:** Keep legacy journal readers and conservative unknown handling
  until deployed pending work is proven drained and all supported consumers use
  an equivalent receipt-bound recovery protocol. Unknown usage is not removal
  evidence.

### WINAPP-FORCE-FINISH — Terminal capture and bounded Exit

- **Reason / protected scenario:** In installed 1.1.2, the operator observed
  zero queued / 206 confirmed photos while an empty Finish waited for a live
  Watcher. Its 300-second timeout was followed by another automatic Finish, and
  normal Exit refused to close the app. Queue refresh was the reported trigger;
  its direct responsibility for starting Finish was not established by the log.
  The historical HTTP 503 does not prove a current failed transfer.
- **Owners:** `watcher/queue.py` persists terminal force-finish intent;
  `flight_jobs.py` retains capture-plan abandonment; the app owns dispatch,
  worker generations, diagnostics and shutdown; FlightUI owns scoped drain and
  the explicit Force finish action.
- **Compatibility:** Existing journals default to their previous nonterminal
  behavior. A terminal session retains accepted originals, pending sources,
  receipts, uncertainty and the original cutoff, and cannot auto-resume through
  refresh, recovery, timeout or restart. A live request retains physical leases
  until actual termination. Local closure is not upload success, server
  cancellation or credential revocation. New capture uses a new session.
- **Evidence / limits:** The installed incident establishes a repeated empty
  wait and blocked Exit. Hosted fixtures exercise scoped drain, durable restore,
  publication failure, late transport events, preserved sources, normal Exit
  and native desktop/narrow controls. Installed 1.1.3 acceptance, real ambiguous
  server responses, power loss and non-local filesystem durability remain
  unverified until separately exercised.
- **Retirement:** Terminal records are permanent recovery evidence. Retain
  backward defaults and conservative unknown-result handling until deployed
  journals are proven drained; unknown usage does not authorize removal.

### WINAPP-CAPTURE — Automatic interruption recovery and gallery edits

- **Reason / evidence:** The installed 1.4.0 report offered Force finish without
  a Finish worker, so the host refused publication before writing anything.
  Browser identity, tree and media reads still succeeded while the selected
  upload target was unavailable. A Windows AppHangB1 event confirms a hang during
  the reported repeated rename session; its precise originating stack is unknown.
- **Owners:** `LinkingSession.apply_gallery_edit` reconciles one explicit field
  intent using fresh authorized reads and bounded revision-conditional writes.
  A definite conflict may retry once. An unknown response may retry only with an
  unchanged complete baseline/revision, fencing a late original commit. Changed
  unknown state never authorizes replay. Text remains editable without manual
  reload and the native context worker serializes repeated editor openings.
- **Capture policy:** `FlightUI` can reverify the exact pending binding off Tk
  after a Finish error. If access is unavailable, the original queue stays
  resumable. Continue uses the existing authority and exact target. Interrupt
  records a retained stop before releasing the Finish waiter. The live request
  retains its lease until it ends. The retained cutoff, order, originals and
  uncertain results remain intact. Independent PDF operations retain their
  own workflow.
- **Compatibility / retirement:** Existing durable terminal records and raw
  once-only edit snapshots remain supported permanently. An interrupted queue
  stays resumable and retains its dispatch safety and authority checks. Hosted tests
  cover repeated rename, conditional replay fences, workerless recovery and
  native desktop/narrow rendering. Installed upgrade, power loss, real server
  interruption and reproduction of the original AppHang remain separate coverage.

### WINAPP-IMPORT — Manual source retention

- **Reason / protected scenario:** A confirmed manual Import must retain its
  selected original regardless of the saved Watcher-only source-deletion
  preference. The manual FIFO reuses the Watcher transport consumer, so it must
  pass a private config snapshot with deletion disabled without mutating the
  saved preference or changing Watcher behavior.
- **Owner:** `ManualUploadThread._run_fifo_import` in
  `winapp/gallery_watch_upload.pyw` owns the Import-specific consumer config;
  Watcher continues to own confirmed capture deletion.
- **Evidence / limits:** Current source behavior was observed to delete one
  selected Import original after confirmed upload while the saved Watcher
  deletion preference was enabled. The tracked source asset was restored from
  the clean source revision. The focused FIFO regression requires confirmed
  terminal state and retained original bytes; the existing Watcher fixture
  remains the positive deletion control. Installed-client prevalence and
  cross-version behavior are unknown; hosted regression results are required.
- **Retirement:** Keep manual-source retention independent while Import shares
  the Watcher consumer. Reconsider only after a distinct Import-owned transport
  and compatibility evidence establish the same contract.

### WINAPP — Optional discovery and mixed-version upload compatibility

- **Reason / protected scenario:** A newer WinApp must retain manual upload
  using its existing gallery-scoped `pgu_` key against older supported Gallery
  installations, including those without discovery. Older uploaders must retain
  the same authenticated upload API when the Gallery server is newer. Discovery
  is an optional read and must not become a prerequisite for upload, change
  saved connection settings, or alter the existing upload authentication.
  Unknown/error and unsupported discovery do not prove which server version is
  installed and do not erase the saved configuration.
- **Owner:** The discovery route and runtime dispatcher own the server response;
  `winapp/uploader/server_discovery.py` and the connection dialog own the
  optional client check. Existing upload controller/service/model and uploader
  transport continue to own gallery-scoped upload authentication and behavior.
- **Evidence / limits:** Discovery and current-version upload regressions are
  defined in the disposable server HTTP workflow and WinApp tests; their
  presence alone does not prove an exact-candidate FULL or real mixed-version
  upload. Actual supported older version floors, deployment usage and
  cross-version live upload evidence are unknown. Record exact client/server
  versions, upload outcomes and environment when qualification is performed.
- **Retirement:** Preserve manual API-key setup and upload compatibility in both
  directions until an explicit compatibility policy identifies supported
  versions, real usage and verified migration/replacement evidence. Discovery
  availability alone is not sufficient evidence for retiring either path.

### WINAPP-1 — Query-first upload API and narrow clean-route fallback

- **Reason / protected scenario:** Canonical query POST is tried first because
  some hosting WAFs mishandle clean routes. The clean route is retried only on
  a non-JSON 404; Gallery JSON 404, authorization failures, network failures,
  and transient statuses do not cause route retry. Revocation has its own
  bounded 502/503/504 retry and already-revoked reconciliation.
- **Owner:** `winapp/gallery_watch_upload.pyw` and
  Gallery upload controllers.
- **Evidence / tests:** `winapp/tests/test_redesign.py` covers canonical-first,
  multipart 404, revoke 404, JSON 404, transient behavior, and reconciliation.
- **Usage:** Local warning logs exist; aggregate alias adoption is unknown.
- **Earliest safe retirement:** Retire only the alternate route after target
  hosting and the supported client floor guarantee the canonical route. Keep
  query-first and status-classification contracts unless that contract is
  deliberately redesigned.

### WINAPP-4 — Explicit offline flight abandonment

- **Protected scenario:** Deleted galleries and externally revoked keys can
  reject inventory/report delivery and final revocation with HTTP 401, even
  when no sessions are pending.
- **Owner:** `winapp/uploader/flight_ui.py` stops producers and binds the local
  decision; `flight_workflow.py` persists abandonment after workers settle;
  `gallery_watch_upload.pyw` persists removal of the captured saved key.
- **Contract:** Explicit confirmation permanently supports leaving a connection
  without network availability. It retains recordings, photograph sources, PDFs
  and existing receipts. It abandons unresolved delivery/import bindings and
  clears only the local saved key. It neither requests nor claims server
  revocation. A submitted revocation must settle first. Timeout/persistence
  failure retains recovery and the key; a new connection cannot inherit consent.
- **Evidence / retirement:** Central WinApp workflow/UI/app regressions cover
  empty plans, worker barriers, saved receipts, local persistence and stale
  bindings. Exact-candidate hosted runtime and installed Windows acceptance
  remain separate qualification. Deployment adoption is unknown. Keep this
  explicit local escape while users can delete galleries or revoke keys outside
  the companion; removal requires an equally offline accepted replacement.

### WINAPP-5 — Official SimConnect SDK runtime refresh

- **Owner / supported behavior:** The app and installer share one
  unmodified x64 native runtime with existing 2020/2024 transport, camera and
  aircraft fallback owners. The runtime uses the official MSFS 2024
  SDK Core 1.7.3 `SimConnect SDK/lib/SimConnect.dll`; its complete source URL,
  size and SHA256 are retained in `winapp/README.md`.
- **Admission / evidence:** For replacement, verify ZIP CRC, MSI
  File/Component/Directory mapping, static PE32+/x64 and required exports before
  installing. A file without usable version metadata cannot establish a DLL
  version. Require independent simulator and installed-app acceptance.
- **Lifecycle:** Preserve both generations, optional overrides and bounded
  camera-to-aircraft fallback. A package refresh alone never establishes live
  compatibility or retires supported behavior. Microsoft's SDK terms remain
  distinct from the repository's MIT license.

### WINAPP-2 — Installer Python selection and matching windowless launcher

- **Reason / protected scenario:** Installer startup finds a supported Python
  runtime (`python`/`py`) and pairs the selected interpreter with its matching
  `pythonw.exe` shortcut so the GUI launches without a console.
- **Owner:** WinApp installer/launcher scripts.
- **Evidence / tests:** `winapp/tests/test_redesign.py` loads the `.pyw` entry;
  current evidence found no automated installer BAT/shortcut creation test.
- **Usage:** Installed shortcut/runtime adoption is unknown; test coverage gap
  is explicit.
- **Earliest safe retirement:** Only when the supported installer/runtime and
  deployed shortcuts no longer depend on this selection contract and a focused
  installer acceptance test proves the replacement.

### WINAPP-3 — Batch wrapper PATH-based `pythonw` entry

- **Reason / protected scenario:** `run_gallery_watcher.bat` remains a
  separately supported launcher that invokes `pythonw` through PATH; this may
  coexist with installer-created shortcuts that bind a particular runtime.
- **Owner:** `winapp/run_gallery_watcher.bat` and WinApp launch documentation.
- **Evidence / tests:** `winapp/tests/test_self_update_smoke.py` checks the
  startup prefix; direct wrapper activation adoption is not measured.
- **Usage:** Unknown.
- **Earliest safe retirement:** Only after support documentation and deployed
  scripts/shortcuts no longer advertise or call the wrapper, with replacement
  launcher evidence on supported Windows installs.

### UPLOAD-1 — Client-side thumbnail negotiation for the local WinApp uploader

- **Reason / protected scenario:** WinApp uses local Pillow derivatives and
  transmits thumbnail IDs with server-side batch work disabled to avoid
  shared-hosting thumbnail CPU bursts. Unsupported HEIC/HEIF/DNG, missing
  Pillow, or local conversion failure remains server-owned.
- **Owner:** `winapp/uploader/media.py`,
  `gallery_watch_upload.pyw`, `upload_automation.php`, and browser upload
  service.
- **Evidence / tests:** `winapp/tests/test_redesign.py` covers local thumbnail
  and multipart behavior; `tests/browser_upload_settings_test.php` and
  `tests/browser_upload_zip_worker_test.mjs` cover the server path.
- **Usage:** Local warnings may be logged; aggregate client adoption and
  fallback rates are unknown.
- **Earliest safe retirement:** Only after supported deployed clients and all
  accepted formats have a validated replacement, and shared-hosting server
  processing constraints are acceptable. Keep server fallback for unsupported
  formats and local failures.

### DOWNLOAD-1 — Server ZIP generation, immutable cache, and direct/no-JS path

- **Reason / protected scenario:** The server may create and reuse an
  authorized immutable artifact; progressive browser streaming remains the
  modern client path while direct and no-JavaScript requests remain supported.
  Cache health is checked before manifest/build, and every request is
  authorized before artifact reuse. Optional cache failure leaves progressive
  availability intact.
- **Owner:** `app/services/download_artifact_cache.php`,
  download controllers, and `public/assets/gallery-download.js`.
- **Evidence / tests:** `tests/gallery_download_controller_test.php` covers
  early legacy-capability 503 and progressive availability;
  `tests/gallery_download_service_test.php` covers legacy manifest bounds,
  and `tests/gallery_download_manifest_test.php` plus
  `tests/gallery_download_client_test.mjs` cover manifest and client paths.
- **Usage:** `media.download.served` logs are observable but are not a product
  adoption metric for legacy/direct clients.
- **Earliest safe retirement:** Only after the direct/no-JavaScript contract is
  explicitly ended, usage is measured and acceptably low, and an authorized
  replacement remains safe. Do not remove the server fallback because cache
  generation is optional or unhealthy.

## Visual CSS resize across a scriptless preview frame

- **Reason / protected environment:** During a native drag over the scriptless
  preview iframe, hosted Chromium delivered a trusted held pointer move to the
  parent overlay after handle capture was lost. The active gesture must continue
  only through the existing pointerId-guarded transaction while the parent
  overlay shields hit testing; the implementation does not assume a specific
  browser cause for capture loss.
- **Owner:** `public/assets/gallery-modules/theme-visual-css-resize.js` owns the
  existing resize transaction, temporary overlay shield, one overlay
  move/up/cancel listener set, capture attempt, cancellation and restoration. It
  does not add a second pointer pipeline or alter public-page interaction
  outside an active drag.
- **Evidence:** `tests/theme_visual_css_resize_model_test.mjs` covers the
  bounded transaction model; `tests/theme_visual_editor_browser_test.mjs`
  exercises native pointer movement, transient preview, commit and Escape
  restoration. The
  [W3C Pointer Events capture algorithm](https://www.w3.org/TR/pointerevents3/#setting-pointer-capture)
  keeps capture pending until subsequent event processing and requires the
  capture element to be in the pointer's active document. The
  [W3C cross-iframe capture issue](https://github.com/w3c/pointerevents/issues/493)
  documents unresolved boundary behavior; the `TESTING.md` browser matrix is the
  manual evidence owner.
- **Usage:** Unknown; no gesture or browser telemetry is collected.
- **Lifecycle:** Permanent while resize handles are parent-owned and the public
  preview remains in an iframe. The shield must be enabled only for an active
  transaction and restored on every commit, cancel, capture failure, frame
  teardown and workspace cleanup path.

## Visual-preview audience fallback for inaccessible galleries

- **Reason / protected scenario:** An administrator may switch the visual
  workspace to Anonymous while its current gallery requires a password, is
  private, or otherwise fails the ordinary visitor grant. Redirecting only the
  authenticated visual preview to the nearest accessible ancestor or Home keeps
  the workspace useful without rendering the denied gallery document or
  changing normal visitor access behavior. A listed password-gated child may
  remain as a normal locked, no-cover card under the existing public-listing
  policy; private children stay omitted.
- **Owner:** `app/controllers/public_gallery_page.php` selects the destination;
  `app/services/gallery_access.php` walks ancestors and applies the canonical
  no-administrator-bypass visitor policy; the visual editor HUD displays the
  fixed `visual_notice=anonymous_fallback` token as generic localized copy;
  `app/services/seo_request_guard.php` retains it through Home canonicalization
  only alongside the exact visual-preview and anonymous-audience markers.
- **Evidence / tests:** `tests/public_visual_preview_workflow_test.php` covers
  the real HTTP redirect for password-gated and private galleries,
  nearest-ancestor and Home fallback, cyclic ancestry, preserved
  preview/audience/notice markers across canonicalization, no-store behavior,
  locked listed-child rendering, private-child omission, and the unchanged
  ordinary-visitor password gate. `tests/gallery_workflow_browser_test.php`
  exercises the actual authenticated Admin browser flow from the protected
  signed-in gallery to Anonymous, checking the ancestor URL, preview/audience
  markers, generic notice, unchanged CSS draft and Admin URL, zero mutation
  requests, and Back restoration of the signed-in gallery. Separately,
  `tests/theme_visual_editor_browser_test.mjs` uses a controlled synthetic
  iframe redirect to verify draft/history retention, notice display, and token
  removal from later navigation.
- **Usage:** Unknown; the product has no counter for audience-toggle
  fallbacks.
- **Lifecycle:** Permanent while the visual editor offers an Anonymous
  audience toggle and gallery navigation. Retirement requires an explicit
  replacement UX that preserves access enforcement, draft state, and a clear
  explanation when the selected gallery is unavailable.

## Installed CSS and separate public manual overrides

Keep separate preset/upload `public/assets/custom.css` and final optional `public/assets/custom-overrides.css`. Ordinary Theme/skin/reset preserves manual edits and historic defaults. Absent, invalid-transport or unreadable override omits public layer; bounded Admin error and browser syntax recovery. Keep native explicit clear/CSRF POST/redirect.

[Visual editor](LIVE_VISUAL_CSS_EDITOR.md#existing-owners-and-boundaries) owns authorized exact origin/mount navigation, separate background context, public asset URL from `asset_url()` (both `SCRIPT_NAME` and `SCRIPT_FILENAME`), marked GET/HEAD inheritance and fail-closed `@import` inspection before layout. Preserve old non-preview URLs across repo-root/`public/`/subdirectory hosting. [Composite save](LIVE_VISUAL_CSS_EDITOR.md#session-model-and-editing-contract) retains CSS-only `custom_css_overrides_save($text, $revision)` and `css_override_action=save`, with explicit global keep/replace/remove plus opaque background revision. CSS lock precedes global writer. Preserve gallery fallback/source/cover values, allow first upload on verified empty and disable only image operations on unknown readiness. An unavailable preview stays disabled with bounded reason while ordinary editing remains live.

[Original fixture scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L5213-L5279) records exact fixture owners, real route `base.css` parity, failed-write isolation and installed usage unknown. Retain proven fallback permanently until expressly approved migration covers supported stored CSS, clients and deployment layouts with accepted evidence.



## Retiring a record

For changed fallbacks, record the reason, protected behavior and environment,
owning source, and retirement condition or permanent-support rationale.
Record high-impact regression and usage evidence, marking unknown prevalence
explicitly. Verify supported versions and actual usage before requesting
authorized retirement.

Do not delete a compatibility path because its record is old or its branch is
not visible in a local search. The owner should update this entry with the
proof that meets its retirement condition, identify migration and release-note
effects, add or adjust the regression/acceptance evidence, and link the change
that removes the behavior. Permanent records may remain as architectural
contracts rather than accumulating expiry dates.

## Release provenance schema v1 and v_0.125 legacy predecessor

Schema-v1 origins remain immutable and supported, including v_0.126. Keep extended tag/Q/tree identities in separate proof, never rewrite the origin. The v_0.125 legacy pin binds its actual annotated tag and identical published/Q tree with **UNKNOWN_LEGACY** coverage; it cannot grant writes, qualify another predecessor or authorize publication. `release_origin_test.mjs` and `linear_release_graph_test.mjs` retain the legacy proof. Direct CLI release notes default to explicit tag; hosted supplies verified release-side SHA/tree. CLI usage unknown.

A tagged but unpublished predecessor may need its original schema-3 FULL integration and BASIC release-delta archives with authenticated native payload/provider pairs via `coverage-artifacts.mjs`. Freeze the exact historical identity and refuse missing/expired/corrupt/foreign/red evidence without reusing the current release's proof. Keep while tagging can precede manual release publication. [Original v_0.132-after-v_0.131.1 observation and fixture specifics](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L5297-L5385) preserve original scope.

<a id="historical-release-evidence-after-automatic-lifecycle-simplification"></a>

## Retained release evidence readers

Retain schema-v1 origins, annotated/lightweight tag proof, digest-checked
assets and original linear reconciliation, including v_0.126 and v_0.125.
Remove readers only after all retained releases and fixture-equivalent
original-byte replacements are verified. No legacy omission implies approval.
Follow the [current release lifecycle](RELEASE_LIFECYCLE.md) for initialization,
qualification and reviewed merge. Keep cleanup pending until authoritative CI
and durable transfer proof establish completion.

## Completion before the workflow reaches default main

Keep main-dispatchable `release-promotion.yml` registration plus exact-Q ref for first automatic completion before workflow rollout. No untagged main commit/manual bootstrap form. Preserve bounded asynchronous owner review and idempotent dispatch; retire bridge only after supported defaults subscribe and equivalent single-approval recovery is proven. Live acceptance pending despite feature and real-Git fixtures.

An installation-token result may omit `bypass_actors` for both protected branches. Distinguish hidden from visible empty or malformed/nonempty. Server enforcement remains authoritative. Independently verify visible identity, active target, effective checks/review/history and current principal bypass. Never claim hidden membership was checked. Retire only with GitHub's guarantee for the token scope plus live/negative proof.

## Visual CSS availability and synchronous draft helpers

- **Reason / protected environment:** Shared hosting can fail an optional ES
  module or supply an unrelated configured public origin. Server-rendered
  availability keeps Manual CSS usable with disabled/blocked JavaScript; caught
  optional workspace loading preserves synchronous Theme form operations.
- **Owner:** Core request helpers own mounted preview URLs; Theme customization
  owns optional loading; `theme-visual-editor-support.js` owns availability and
  synchronous background File/operation helpers. The workspace retains the
  historical `restoreVisualEditorBackgroundFile` and
  `setVisualEditorBackgroundOperation` exports for direct consumers.
- **Permanent support rationale:** Keep native Manual CSS/Theme form submission
  and visible uninitialized state when JavaScript is unavailable. Keep helper
  re-exports until every direct consumer is migrated and regression evidence
  proves removal preserves the include/import contract.
- **Regression evidence:** Custom CSS rendering, preview asset URL and HTTPS
  proxy PHP fixtures; the visual editor browser fixture exercises missing
  optional dependencies, setup failure and intact draft/Theme controls.
- **Usage / introduction:** Production incidence and direct-export usage are
  unknown. This availability contract is authored for #182; the actual original
  production trigger remains unverified until deployment is checked.
<a id="historical-integration-digest-bootstrap-evidence-superseded-for-new-installs"></a>

## Retained bootstrap and authority-update readers

The release lifecycle retains an owner-only repair bounded to the installed
main identity `7dcfadf153b1c941fd81edee43272f8accb475a1`. Require actual
develop → immutable origin → exact source overlay ancestry, narrow repair
scope and independently verified unchanged main/predecessor pins. Preserve the
unpublished 0.127.3 origin `d4f9abd7` and metadata bytes across branch deletion.
Never regenerate that origin. Schema-2 native job identities require fresh
complete FULL/release proof. Readers ignore only additive recovery provenance.
Inherit no schema-3 coverage. The exact-authority guard disables the repair
after new main installation. Remove executable preparation only after pending
origins drain and immutable marker/qualification readers are retained or
migrated. Keep original release artifacts and evidence byte-for-byte.

<a id="staged-ci-authority-update-compatibility"></a>

The installed integration workflow disables the CI-authority-update dispatch
path. Retain readers for `authority_update` and `inherited_basic` records. Bind
them to exact W*, S and existing sealed evaluator/manifest scope. Preserve
unchanged scanner closure, trusted inherited BASIC and complete FULL evidence
per the authentic origin. These records grant no present dispatch, ref-write,
recovery, publication or review authority. Follow the
[installed CI policy](CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract).

## Unchanged WinApp release attachments

Owner: `.github/scripts/release-draft-assets.mjs`. CMS-only releases retain the
original installer/update-metadata pair from the pinned published predecessor
when shipped WinApp inputs and the independent version are unchanged. Provider
SHA-256, byte size, metadata installer hash and the already authenticated
predecessor receipt/tag protect this download/update compatibility. Missing
proof
fails closed. Usage is unknown until a future approved production release.
`tests/support/release_draft_assets_scenarios.mjs` covers fresh artifacts,
reuse, changed-source
refusal, version mismatch and corruption. Permanent support is required while
clients discover the companion through each release's assets; retirement
requires
migration of that discovery contract and supported-client acceptance evidence.

## Interrupted GitHub release transfers

Ready-draft automatic cleanup is owned by
`.github/scripts/release-draft-retirement.mjs`. It requires a schema-4
synchronized
completion with the retained complete byte inventory. Historical schema-1--3
completions and published/manual retirement keep their existing approval and
publication controls; automatic cleanup skips unsupported/incomplete completion
instead of inventing proof. The manual retirement path remains supported for
retained historical refs. Usage of automatic cleanup is unknown until the first
production release containing this change. The registered retirement fixture
exercises real leased deletion, active/open dependencies, changed assets, lost
responses and retries without a branch. Live GitHub deletion permissions remain
unperformed coverage. Removing the manual compatibility path requires proof that
all retained historical refs were retired through their existing controls.

Owner: `.github/scripts/release-completion.mjs` and
`.github/scripts/release-draft-assets.mjs`. A failed create response may follow
a
successful server write. Read-only inventory reconciliation preserves that
draft,
manual edits and any publication without a duplicate POST. Binary transfers
retry
at most three times for the documented temporary HTTP/process categories;
uploaded
bytes and mutable draft/tag identities are checked before every upload retry.
Permission, integrity and conflict failures remain terminal. The existing
central
`release_draft_test.mjs` exercises CLI headers, absolute upload URL, original
input
bytes, cleanup, bounded recovery and publication/conflict refusal. Production
complete upload usage is **unknown** after the observed v_0.127.5 transport
failure
and manual publication. Retain recovery while GitHub responses may be
interrupted;
retirement requires an accepted replacement preserving create-only idempotence,
original bytes and published-release immutability.

## Admin Images background preparation (#202)

The gallery editor owns the complete ordinary/no-JavaScript table fallback.
Drawer `panel=1` responses defer Images through the same authenticated route and
canonical row renderer. Retain the full-page path for supported browsers without
scripting and direct Admin navigation; usage is unknown. Retirement requires a
replacement that preserves all row actions, keyboard/accessibility and accepted
no-JavaScript journeys.
`thumbnail_readonly_existing_response_file(..., exactOnly)`
defaults to false so existing visual-preview nearest-derivative fallback remains
compatible. The editor's explicit `existing_only=1` opt-in protects read-only
300px preload; ordinary media loading and generation keep their current owner.
Evidence owners and live acceptance limits are in
[ADMIN_IMAGES_PRELOAD.md](ADMIN_IMAGES_PRELOAD.md).

## Manual cache diagnostic logging (#212)

[Original #212 host report and local diagnostic evidence](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L5502-L5551) keeps provider-reported disk usage and distinguishes it from measured ownership.

- [Cache maintenance](CACHE_MAINTENANCE.md#manual-run-diagnostics) owns the additive worker-lock/checkpoint-age observation. Preserve old `ok`/job readers and explicit unavailable probes. Reads neither create locks nor alter leases. Retry retains the last redacted failure separately; old jobs need no synthesized history.
- Ordinary routes retain traffic-driven maintenance. Explicit cache actions and passive update reads must reach their existing controller authorization/CSRF without advancing updater work first. `cache_transport_maintenance_test.php` verifies exemptions and ordinary dispatch. Browser fixtures retain failed-phase counters and safe owner-provided errors.
- Clipboard and legacy selection/copy work under denied API and HTTP, with real failure reporting. Existing authenticated Updates status and locked pre-activation stop retain panel completion and direct/no-JS POST. Retire fallback only after accepted access on every supported host/browser.
- Retain the void best-effort log API and the diagnostic consumer's explicit insertion receipt. Store 26-character request-ID prefix in the old column and full 32-character ID in searchable JSON. `cache_cleanup_diagnostics_test.php` covers width refusal, insertion, safe failures and redaction. Removing the bridge requires a qualified migration for every supported installation. Installed usage is unknown.

## Floating navigation shell refresh (#208)

`admin-mutation-completion.js` preserves the grouped Top/Down shell as a direct
child of the listing frame. Its existing single-Top fallback protects already
mounted pre-update public markup and remains owned by the Admin mutation
coordinator. Usage is unknown. Retirement requires proof that supported page
renderers and custom layouts all emit the grouped shell and accepted live
fragment-refresh journeys no longer require the old shape. The production
Theme-width browser fixture verifies repeated grouped-shell refresh, stable
button identities and retained gallery cards; exact-candidate hosted integration
also owns the real application visibility/delete/restore journey.

## Contextual updater and bounded cache leases (#212)

Use [cache maintenance](CACHE_MAINTENANCE.md#automatic-visitor-opportunities-and-optional-scheduler-monitoring) for current admission and cleanup. Compatibility cases:

| Owner/path | Retain and verify |
| --- | --- |
| Cache journals | Original schema-1 state/journal, approved manual cursor, stable lease buckets/checkpoints and existing lifecycle API. Settled counters default to zero on old in-flight cursors; completed old states have zero pending, while new cycles persist complete counters. Never reset detached debt. Reject corrupt state, including crash after detachment before commit. Public/passive owner stays lightweight and explicit roots load the single collector. Fixture root override is shared with updater only when explicitly set; real declarations and random isolated installation own at-risk tests. |
| Cron and automatic chain | Existing provider URL-only schedulers retain GET-token under site maintenance auth without logging tokens. Prefer header or POST and retire GET only after deployed migration evidence. External cache-only retains no thumbnail chain. Separate authenticated POST/header chain uses committed single-use tickets, a live lock and bounded hops on generic configured-origin hosting. Invalid/absent absolute `base_url`, unavailable transport or insufficient runtime refuses chaining but leaves short visitor work/optional external workers. Socket write alone is not arrival. Single-worker `cli-server` (always on Windows) allows short visitor work only. Hosted serial and two-worker HTTP fixtures own authentication/partial deletion/OFF and owned process cleanup, not deployed adoption. |
| Preview succession | Supersede an idle unapproved preview after 15 min without manual inventory activity, expose the new scheduled ID and refuse old IDs. Approved plans/detached cursors have no idle expiry. Keep production scheduler configuration separate from fixture evidence. |
| Backups and terminal jobs | Retire age-only backup/orphan-running-job pruning. Preserve pending migration of legacy payloads, latest successful rollback, active/source and selected beta refs; recheck under updater locks. On Windows, release only the terminal child worker handle before rename while holding start lock. Terminal payload readers do not mutate and retry/rollback use start lock. |
| Producer and consumer locks | Reclaim under 256 stable buckets and check any legacy full-identity lease until all earlier producer owners exit and supported callers migrate. Collisions conservatively delay cleanup. Inherited BASIC runner unchanged. |
| Audit reports | Native completion requires matching JSON and final in-run Markdown footer. Subsequent publication must be outside subtree; interrupted/owner-only, absent/truncated Markdown and custom in-subtree publication stay protected. Schema-1 without `source` still requires recognized profile/environment/status plus native run path and final footer. Downloaded exports may have Markdown outside export and retain the complete JSON contract. Locally observed old reports need migration/removal before retiring the reader. |
| Age fallback | Registered legacy browser profiles and versioned release working copies without creation markers use a persisted one-time filesystem age anchor for 24-hour retention. ctime is no portable birth-time authority. Preserve fresh/pinned exemptions, new native creation evidence, existing historical roots and exact expiry; later writes do not renew it. Retire only after root migration/removal and supported producers record creation. Initialize new category counters without rewriting approved previews; old observations remain until fresh scan. |

[Original fixture evidence, adoption limits and retirement criteria](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L5566-L5665) remain available. Deployed usage is unknown unless specifically observed above.

### Visitor cache opportunities and strict central ownership

- **Unavailable capacity probe.** [The cache lifecycle owner](CACHE_MAINTENANCE.md#automatic-visitor-opportunities-and-optional-scheduler-monitoring) admits unknown/unavailable/throwing capacity only through committed checkpoints and bounded journals, without assuming free bytes. Known-low space refuses admission and actual write failure stops work. The observed shared-host issue and real-process fixture that disables the probe retain partial coverage, protected-data and OFF assertions. Keep while generic supported hosting cannot guarantee the native probe.
- **No response finish.** Admit 40 ms at shutdown when FastCGI/LiteSpeed response finishing is unavailable, possibly adding latency. With finishing, 120/600 ms timeslices still occupy the PHP worker. Actual HTTP and disposable visitor fixtures exercise budgets, contention and resume metrics. Retain generic PHP 8.1+ fallback until unsupported hosts leave the support contract.
- **Central ownership.** Strict `maintenance_center_model_mutation_owner(true)` refuses unknown before visitor mutation; nullable callers retain observation semantics. Seed preference insert-if-absent, preserve explicit OFF. Translate old 900/3600-second due markers to 30-second completion/observation anchor and keep unfinished/approved cursors. Numeric blocked-directory count describes partial coverage; actual blocking uses independent retry. Timer waiting occupies a worker; no arrival/cron/provider guarantee. Independent scheduling may recover after all hosting processes terminate.

[Incident source, hosting confirmation and fixture scope](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/COMPATIBILITY_LIFECYCLE.md#L5668-L5712) distinguish deployed screenshots, unavailable original exception trace and unknown installed progress.

## Cache registry transition and standalone previews

The cache lifecycle service preserves pre-registry JSON manual/automatic plans,
committed queue fences and detached deletion payloads until their original owner
drains them. Usage is unknown. The DB registry starts afterwards and retains the
last legacy observation as historical until regional coverage is available.
Invalid legacy state fails closed. Explicit manual previews and database-free
standalone fixture consumers keep the historical API; production automatic
workers require the migrated registry and refuse unavailable evidence. Removal
requires proof that no deployed unfinished legacy jobs remain and supported
standalone consumers have migrated. Regression owners:
`cache_lifecycle_scheduler_test.php`, `cache_lifecycle_registry_test.php` and
the real autonomous HTTP fixture. New regional work never restarts its root scan
merely because a work opportunity or process restart occurred.

See [workspace identity and expiry](CACHE_MAINTENANCE.md#capacity-and-throughput)
for the current lease and conservative legacy age rules.

## Historical flat download and updater archive ownership (#212, #220)

Owners: cache lifecycle policy/storage, the existing download producer and HTTP
stream boundary. Production screenshots confirm native flat gallery ZIPs with
40/64-hex signatures and older updater ZIP snapshot names remain deployed; exact
installation-wide adoption is unknown. Older cleanup only classified these
bytes,
while positive eligibility covered newer metadata-backed artifacts. Permanent
historical support now requires native path plus ZIP/header or source-snapshot
proof, stable physical identity and producer/serving leases. Completed download
ZIPs keep the existing seven-day lifetime from payload modification, independent
of permission-change ctime. Native abandoned partials retain six-hour
inactivity.
The updater keeps current installed code and a two-copy recovery window, with
active/selected/unknown recovery protected independently. No age-only general
backup/original deletion is restored. Retire this recognition only after
deployed
historical payloads are migrated/drained and all supported producers use
explicit
metadata. `cache_lifecycle_test.php` covers real ZIP shapes, expiry, active
leases,
unknown content and retained copies; exact hosted FULL and production acceptance
remain separate gates. Existing API fields retain their meanings; the optional
manual `operation` evidence separates current progress from historical totals.


## Consistency scope and large catalogs

Owner: gallery consistency service and its model/controller/browser workspace.
The first implementation decoded each source and used one HTTP request per
photograph. Local report evidence contains 41 name findings and 119 missing
variants among 44 groups; the user reports 40,000 production photographs.
Names-only analysis now excludes source-catalog reads and all physical I/O.
File/header mode excludes original checksum/pixel verification explicitly; deep
content mode remains opt-in and preserves unavailable-decoder findings.
Affected sources still capture hashes for repair admission. Batches amortize
request overhead and count only completed observations, with a time admission
limit. Fixed-size SHA-256 path keys bound repeated long-path storage; integer
owners avoid repeated string IDs. Existing in-flight unscoped session jobs
retain path-key and deep-content behavior until replaced by a new analysis.
Retain that session adapter while such checkpoints may exist; adoption is
unknown. New scope, queue and no-write fixtures accompany the existing actual
HTTP repair postconditions. Live 40,000-photo throughput is unmeasured.

Completed old reports reconstruct preview values from their captured catalog,
without rerunning media analysis. Browser proposals apply only selected existing
ancestor spellings; a single child repair preserves unselected existing parents.
The real HTTP nested fixture compares the shown child path to the actual folder,
while the Node preview fixture covers parent/child selection combinations and
strict sibling-prefix boundaries. Both retain separators and hierarchy.

## Rolling WinApp access and local recovery

Day-v1 discovery explicitly promises a 24-hour sliding access deadline after
successful authenticated API use, alongside the existing seven-day rolling
refresh window. All authenticated routes share the existing authentication
service. Native JSON, media, conditional reads and streamed thumbnail batches
advance the client deadline only after real accepted network responses.
Local cache reads and failed operations do not manufacture server activity.
The original 900-second exchange/refresh hint is retained for older clients;
new clients adopt one day only after an authenticated day-v1 response. Older
servers keep their existing renewal behavior. No schema, scope or credential
format changes are needed. This compatibility path remains supported while
older installed clients exist; target-host acceptance is still unverified.
An idle running Watcher uses bounded empty inventory checks for its exact key;
other live idle sessions use identity checks. Valid capture activity slides its
one-day key expiry, but cannot revive an expired/replaced/revoked generation.
An unconfirmed credential rotation closes usable session state without replay.
Explicit Connect clears that local credential before fresh browser consent;
Unlink also removes expired saved links without requiring a live bearer.
Local removal preserves queued originals and exact destination history and is
independent of best-effort server revocation. The original installed failure's
precise transport/storage cause is unknown from the supplied diagnostic report.
## WinApp in-window shell and support reports

The Windows companion's native File/Edit/View/Tools/Help menu and embedded
panels, including file/folder selection, keep secondary workflows in the
existing root while preserving background jobs. Informational notices use a
dismissible, scrollable, nonblocking strip with a 32-item queue and an omitted-
notice count; they do not take focus or a grab. Confirmations and text/integer
input remain modal and wait for a response. Independent progress panels defer
until the current input/decision panel closes, while admitted background work
continues. During an input panel, non-edit menu actions and navigation shortcuts
are suppressed, but ordinary
text editing remains available. Directory listings run on a bounded worker.
Synchronous input continuation must preserve the
existing owner revalidation before any protected action.
EmbeddedWindow inherits the central DialogSurface/GlassCard appearance and
uses central Button controls, including notices and file selection. It adds
panel-stack behavior without a separate style or corner implementation.
Capture progress retains the existing nonmodal OverlayPanel and fixed footer for
Continue and Interrupt. These inherited paths permanently
share the same native clipping and flat fallback owner; installed acceptance
of this rebased combination remains unknown until exercised on Windows.
The support report is built offline from allowlisted settings/runtime facts,
the current diagnostic snapshot, and at most the final 64 KiB of the existing
application log. Missing/unreadable log sections and tail truncation are
reported explicitly; if the byte boundary cuts a log line, the partial first
line is dropped and marked. Credential fields including bearer and quoted JSON
values, URL credentials/query/fragment, local paths and recognized identity or
coordinate fields are filtered. URL host/path remain useful context. These
filters reduce accidental disclosure but cannot guarantee anonymization;
no raw configuration file or photographs are attached. Preview before sharing
remains part of the user workflow. Copy and Save are explicit local actions,
with no automatic transmission.

This shell consolidates the Windows interface and gives users a reviewable
support artifact without changing server access or job ownership. Retain the
existing owner checks and background workers as the behavior boundary. Usage
prevalence, installed-source acceptance, and real Windows narrow-layout review
are unknown; hosted source/native coverage does not establish installed
behavior. Keep these compatibility paths while supported installations may
use them, and require installed Windows acceptance before claiming release
qualification.
