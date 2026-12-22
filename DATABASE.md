# PHP Gallery Database Documentation

The owned schema is `database/migrations/`; `app/migrations.php` runs the
validated chain. Use the [engine contract](#database-engine),
[migration system](#migration-system), [authoring rules](#migration-authoring-guidelines),
[schema safety policy](docs/AGENT_SCHEMA_POLICY.md), and
[persistence ownership](#mvc-persistence-ownership).

| Task | Canonical contract |
| --- | --- |
| Store new data or migrate an existing installation | [Database support](docs/DATABASE_SUPPORT.md), [authoring](#migration-authoring-guidelines), [upgrade and replay](#migration-system) |
| Route queries and transactional writes | [Persistence ownership](#mvc-persistence-ownership), [entity relationships](#entity-relationship-overview), [integrity rules](#data-integrity-rules) |
| Admit protected writes or legacy schema | [Inspection and refusal](docs/AGENT_SCHEMA_POLICY.md), [security capabilities](#phase-9-securityauthentication-schema-capabilities) |
| Work on specialized data | [Viewer security](docs/VIEWER_SECURITY_FOUNDATIONS.md#database-model), [music](docs/GALLERY_MUSIC.md), [Cooperative galleries](docs/COOPERATIVE_GALLERIES.md#ownership-and-entry-points), [retention and cache](docs/CACHE_MAINTENANCE.md) |
| Recover interrupted writes and run maintenance | [Audit and cleanup](#administrator-database-audit-and-cleanup-policy), [operation keys](docs/ADMIN_OPERATION_KEYS.md), [test routing](TESTING.md#start-here) |

## Admin rename catalogue revision

The Admin media renamer uses `app_settings.gallery_writer_catalogue_revision`
as an opaque installation-wide write generation. The first confirmation
creates the key under the existing gallery writer lease. Acquiring gallery
write ownership replaces an initialized generation before the writer can change
files or catalogue rows. This also covers the editor reservation and inline
edits to image titles or ordering. A generation may advance for unrelated
gallery work. The renamer compares it with the exact gallery title and folder
path using indexed point queries. It only carries its own generation forward
after a confirmed physical batch. The key uses the existing table and DML
privileges. Catalogue writes made outside the application need a fresh preview.

## Request-local metadata acceleration

The music catalog, music repository and public attachment-usage readiness owners
optionally prime table/column snapshots from their existing requirement maps
when called. They still execute every ordinary readiness check; no capability
or unavailable schema becomes available merely because batching was attempted.
The original gallery startup primer and its table bound remain unchanged.

A failed optional bulk attempt disables further optional priming for that
request. Individual inspection keeps its available/missing/unknown semantics,
and the existing schema reset clears the acceleration failure together with
schema facts. This creates no schema object, migration or saved setting. See
[domain schema snapshots](docs/performance/domain-schema-primer.md).

## Linked gallery creation reservations

Migration `202611050001_linked_gallery_create_reservations.php` adds an InnoDB
table binding a linked-create claim and normalized target to a durable
reservation. The unique nullable active path hash prevents two active claims
for the same exact target; a successful gallery and receipt transaction changes
the reservation to completed and clears its active hash atomically. A caught
failure proven to precede the first filesystem attempt may instead commit an
owned claim tombstone and `no_effect` reservation together after a verified
rollback and renewed ownership. Pending or invalid reservations are retained,
including after ordinary abandonment. No bearer or original operation key is
stored.

Covered Admin imports, ordinary gallery creation and another linked create
refuse while any reservation is unresolved. Exact metadata and transactional engine are required; a
confirmed absent table retains the pre-migration Admin path while new linked
creation is refused. This legacy path assumes no reservation history was lost
by an inconsistent database-only restore. The global check uses `LIMIT 1` for
its result, not a time or rows-scanned bound; completed history may grow.
Database leases coordinate only cooperating writers on the same database.
Old runtimes, connection-loss races, unrelated filesystem writers and backups
with mismatched database/filesystem state are outside this guard.

## Native gallery metadata edits

Separately consented `gallery:edit` uses existing `galleries.title`,
`description`, `nsfw_enabled`, `access_listing` and `edit_revision`; it creates
no schema objects. The existing live-grant transaction and gallery writer
lease protect one selected-field update. A stale revision changes no stored
field. A native title edit uses the shared physical subtree move, including
numbered siblings for a duplicate title. It commits the title and relative
paths together through the gallery mutations model. Other metadata edits use
`gallery_model_update_fields`. Sidecar publication and content invalidation
follow commit. Failure there remains explicitly unconfirmed to WinApp.
Local order/card-format preferences never enter SQL.

## Explicit media consistency reports

Gallery consistency adds no table or migration. Its model reads physical gallery
identities, paged source rows and thumbnail metadata. Names-only leases omit
source-row queries entirely; the other scopes include source membership. The
controller stores the
report and sequential repair receipts in the authenticated PHP session; exports
exclude raw catalog/access fields. Repairs require conclusive ownership and
thumbnail metadata schema readiness before any target mutation and reuse the
existing scanner/mover/metadata models. Disk-derived import titles and canonical
folder paths preserve the existing gallery IDs and descendant relationships.
See [report scope and repair admission](docs/GALLERY_CONSISTENCY.md).

## Gallery content evidence, without visitor records

`202610250001_gallery_visit_content.php` adds three derived tables:
`gallery_visit_content_state` holds the singleton generation/revision lease;
`gallery_visit_content_members` holds current node/item/authorization-lane
membership and its addition revision; `gallery_visit_content_pending` retains
explicitly changed scopes awaiting publication. None stores visitor identity,
history, sessions or local acknowledgements. Gallery/source IDs stay internal
until filtered through current visitor authorization.

The migration initializes historical content transactionally through the SQL
model on the migration-owned PDO connection. Subsequent content mutations
preserve existing membership revisions, remove vanished members and mint new
revisions only for new membership/availability. Publication checks its generation
and preserves unrelated scopes. Browser GETs never repair or write these tables.
Missing/unknown schema or unfinished evidence retains gallery navigation while
New information is explicitly unavailable.
An oversized seed or unfinished attachment snapshot leaves the derived index
dirty without blocking the core upgrade. SQL/schema failures still propagate
through normal migration recovery. After resolving data readiness, an explicit
maintainer operation can load `app/models/gallery_visit_content_migration.php`
and the Smart query compiler, then retry `gallery_visit_migration_model_seed($pdo)`
on the same explicit connection; page views never perform this repair.
The migration-owned model is independent of `galleries.php` already loaded by
an older updater request. Its initial admission limits and attachment SQL are
frozen with the migration rather than delegated to changing runtime adapters.
Completed seeds remain unchanged; unrecorded failed migrations replay normally.

## Scheduler observations

### Configuration Audit snapshot and acknowledgements

Migration `202612190002_configuration_audit.php` creates a singleton
`configuration_audit_state` row and `configuration_audit_acknowledgements`.
The singleton stores generation/publication state, attempt and success times,
duration, outcome, content revision, summary counts and one sanitized JSON
snapshot (bounded to 128 KiB). It is replaced transactionally only when its
SHA-256 content revision changes. A fresh bounded app-settings projection is
limited to 1,024 rows and 4,096 bytes per value; oversized audited input is
reported unavailable and an over-capacity inventory fails the pass. Evaluation
has a two-second monotonic work budget and fails as a whole rather than
publishing partial results. One
nonblocking database advisory lock admits evaluation. If configuration changes
during a pass, its output is discarded and the prior published snapshot stays
available. Failures likewise preserve the prior success and record failed
freshness.

Acknowledgements have one `(actor_id, finding_id)` row, current safe finding
fingerprint, creation time and optional UTC expiry. The account foreign key
cascades on user deletion. Seven-day expiry is based on server time; permanent
acknowledgements have a null expiry. Changed snapshot fingerprints and expired
rows are pruned, with expired cleanup limited to 256 rows per pass. These
tables store current state, not an audit history or one row per scheduler tick.
The migration uses ordinary InnoDB tables and does not rebuild existing gallery
tables.

Updater recovery reads the complete bounded migration ledger, including
`applied_at`, and actual column/index definitions without changing them.
Versioned evidence distinguishes intentionally retired migration files using
the installed manifest from missing/corrupt declared files. Historical rows
remain intact and non-pending; no migration or schema change is introduced by
this updater repair. A finalized runtime commits only after forward migrations
complete; its isolation window closes before physical cleanup. Subsequent public
traffic therefore cannot be treated as an untouched automatic rollback window.
Old saved evidence retains its original comparison
contract; absent historical evidence is never reconstructed as a past DB fact.


Cron Overview reuses domain-owned app settings and telemetry settings/job rows;
it adds no scheduling table or migration. The telemetry model reads only the
latest `telemetry.maintenance` attempt by descending ID, preserving unknown or
missing-schema evidence. Coordination tickets/dispatch receipts are bounded
private cache state, never an alternative source for domain completion. The
independent `host_next_at` scalar limits authenticated optional hosting calls
before domain observations; it does not throttle visitor/manual scheduling. See
[visitor scheduler ownership](docs/REQUEST_SCHEDULER.md).


## Scheduled gallery publication

Migration `202610230001_gallery_scheduled_publication.php` adds nullable
`galleries.scheduled_publish_at DATETIME` and its
`idx_galleries_scheduled_publish_at` index. Values are UTC; `NULL` means no
pending publication. The gallery rows themselves are the pending list, with
no queue, repeating status or job table. Ordinary migration privileges suffice.
Interrupted column/index DDL uses the existing duplicate-DDL replay owner.

The indexed `<=` comparison admits at most 16 identities per visit. Successful
transitions atomically set `visibility = public` and `access_listing = listed`,
matching explicit manual Publish, clear the deadline,
update `updated_at` in the existing application clock and increment
`edit_revision`. Exact deadline/revision guards and the common writer lease
prevent stale work overriding rescheduling, cancellation or deletion. Scheduling
publication is explicit intent to restore public discovery at the deadline;
password, NSFW, tokens and inherited access remain unchanged. An unrelated
unchanged full editor still preserves independently stored unlisted state.
Manual publication clears pending intent.
Confirmed missing storage disables scheduling until migration; unknown
inspection never authorizes it. Both the deadline column and index must be
verified before visitor work. Schedules stay database-owned; gallery sidecars
retain the resulting visibility and existing access settings, rather than
silently importing an old pending deadline into a different installation.

This document describes the database schema used by PHP Gallery as of
application version 1.15.6. Version 0.97 adds the recoverable gallery-trash
state machine through migrations `202609070001_gallery_trash_bin.php` and
`202609070002_gallery_trash_state_machine.php`; Versions 0.96.1 through 0.96.6
introduced no schema changes. The source of truth remains the migration files in
`database/migrations/`, but this file summarizes the final model and the purpose
of each table.

Version 0.108 adds
`database/migrations/202609250001_gallery_creation_preferences.php`. Its one new
table stores optional per-administrator SimBrief and source-language defaults
for later gallery editing; it does not alter gallery rows, visibility, media
ownership, or the existing creation replay ledger. The table uses ordinary
`CREATE TABLE IF NOT EXISTS` DDL, InnoDB and `utf8mb4`, and requires only the
installation's normal migration/table-creation authority. The application can
still create a name-only gallery before this optional migration, but an explicit
request to remember defaults needs verified table and column readiness.

Version 0.105 adds three integrity structures. Migration
`202609200001_gallery_image_move_journal.php` records durable image-move intent
and recovery state; `202609200002_gallery_edit_revision.php` adds the
application-owned `galleries.edit_revision` concurrency value; and
`202609200003_admin_operation_keys.php` stores actor-bound replay outcomes for
gallery creation and classic uploads. The edit-revision migration is a
column-only alteration: it creates no trigger, routine, function, or
server-global setting and requires no `SUPER`-style privilege. A retry after an
interrupted attempt that already added the column is accepted and records the
migration normally.

Visibility marker recovery adds no migration or database object. Its v2 marker
binds the edit revision, unchanged gallery columns and exact original, private
and target sidecar hashes. The read-only inspection command can return a
review fingerprint for eligible current evidence; the explicit reconcile
command uses that exact fingerprint to repair and read back the sidecar, then
retire the marker. Recovery does not update the gallery row or revision. V1
markers remain inspection-only. Real disposable HTTPS PHP/MySQL 8.0.44
interruption recovery was observed. The linked visibility readiness gate
remains false; MariaDB and deployed behavior remain unqualified.

Version 0.104.1 introduces no schema migration, table, column, index, or
stored-data conversion. Title completion reads existing gallery metadata through
bounded keyset queries and performs normalization in the service layer; it adds
no persisted normalized-title storage. Disposable workflow databases belong only
to isolated test fixtures, not to the installation's application schema.

Version 0.120 adds no schema migration, table, column or index. Its database
changes are support-policy documentation and direct disposable engine regression
coverage; existing schema inspection and interrupted-DDL replay semantics remain
unchanged.

The WinApp `media:read` and `presentation:read` scopes reuse existing linking
authorization and public-media policy. The four exact rolling presentation
bundles require the existing 255-byte scope columns on requests, codes,
grants, and refresh families, plus current refresh and presentation storage.
Renewal retains the exact approved scope, including upload or metadata search
when consented. Existing bundles retain their original permissions and storage
requirements.

The separately approved WinApp `media:admin` bundles reuse the same scope
columns and existing grants. Admin gallery inventory and photo descriptors
read indexed image and gallery metadata. Photo visibility changes fence the
live grant and current photo state before updating the existing visibility
field. No additional gallery, photo or cache table is required.
Explicit Admin preload also reuses those grants. It requires verified existing
NSFW schema and non-NSFW flags for the photo, gallery and complete ancestry;
unknown schema or incomplete ancestry refuses persistence. Its optional
capability, response fields and account-bound local cache introduce no migration
or additional server-side authorization scope.

## Gallery music storage

See [attachment and presentation ownership](ARCHITECTURE.md#gallery-music-ownership)
and the [music contract](docs/GALLERY_MUSIC.md) for admission, playback, HTTP,
migration and maintenance. These are storage boundaries; DDL remains in the
tracked migrations.

| Migration | Storage and verification |
| --- | --- |
| `202610170001_gallery_presentation_settings.php` | Nullable `galleries.presentation_json` v1: launcher, autoplay (ON), music and slow/medium/fast interval/transition. Bad/missing/unknown uses previous enabled/music/medium. Reads reuse the row without new probes; verify schema before editor filesystem effects and advance edit revision atomically. Legacy forms preserve data without marker. Sidecars, folder imports, Organizer children and Trash retain supported values. Ordinary ALTER, existing duplicate-column replay. Lazy `presentation_gallery_settings` uses same schema/Lightbox gates. Link-only fullscreen/exclusive are independent. |
| `202610240001_presentation_links.php` | Auto-increment surrogate ID, unique eight-character lowercase hex code and full SHA-256 fingerprint, `gallery_kind` (gallery/smart), stable `gallery_id`, versioned canonical `settings_json`, UTC `created_at`; index kind/ID. Fingerprint binds kind/ID and autoplay/music/fullscreen/exclusive/interval/transition/language/Smart source. Gallery names/paths are not encoded. Preserve stored v1 decoder; new fields require explicit version/default policy. |
| `202610190001_gallery_attachment_storage.php` | Derived `gallery_attachment_storage` with `(gallery_id, kind)` primary key (PDF/music/OFP), including empty category, count, bytes and warning. FK cascade; restore/import leaves absent categories to bounded import. Original sidecars stay authoritative. |
| `202610200004_gallery_attachment_usage.php` | Derived `gallery_attachment_usage_state` and `gallery_attachment_usage_items` store ready/dirty and visible recorded digests or live album links. FK cascade; generic cleanup disabled, physical optimization manual. Never infer physical storage totals from this projection. |
| `202610200001_tag_media_types.php`, `202610200002_music_catalog.php` | Same tag IDs/slugs/visual relations. `tags.media_type` defaults image with music and reserved PDF; do not broaden globally unique slug semantics. Shared tag owner prefixes non-image slugs. |
| `202610200003_music_repository.php` | `music_repository_assets`: immutable 32-hex ID, song ID, original filename/title, MIME, `byte_size`, SHA-256 and optional stable old origin. `music_track_instances.asset_id` references the shared original; `music_gallery_album_links` derives gallery/assignment/album usage. Site sidecar remains selection authority. |

Presentation-link insert-only identity uses both unique indexes to arbitrate
concurrent inserts and bounded deterministic collision retries. Reuse matching
fingerprint, never repoint codes; no automatic expiry. The polymorphic target
has no cross-table FK, reserved codes survive deletion and never grant access.
Store no passwords, tokens or paths. No probe from ordinary listing.
`presentation_links_schema_status()` requires columns and both indexes for
explicit sharing/resolution; missing/unknown fails and is visible in lazy
System Health. Root lookup discovers only target identity before normal
authorization and exact-scope snapshot load.

Attachment writers publish derived storage totals after committed originals.
Update all imports once by insert-if-absent (concurrent writer wins) then sums
SQL. Missing table fails report, not silent zero/rescan. `feature_flag.gallery_pdf_documents.enabled`
and `feature_flag.gallery_music.enabled` use `app_settings`, default ON fresh
or missing legacy; preserve explicit OFF without deletion.

Manual totals `admin_storage_statistics_cache_v3` and job cursor
`admin_storage_statistics_job_v3` supersede historical derived keys. Run
Update all after upgrades. Supported mutations bump advisory
`gallery_attachment_storage_revision` to stale totals/jobs; optional failure
cannot fail a committed upload. On failed writes invalidate the derived row if
possible, log gallery/kind, explicitly reconcile if invalidation cannot persist.
Invalidate affected rows after out-of-band edits before Update all; repeat
refresh trusts SQL. [Accounting repair](docs/GALLERY_PDF.md#admin-storage-accounting)
operates separately from originals.

Badge state is ready-empty (known zero) or absent/dirty (unknown). Omit a
media-kind badge if schema or any access-eligible descendant's snapshot is
unready. Count each digest once per kind, retain current authorization,
visibility, hidden-item and capability predicates. Reads never inspect/hash
originals. Before source mutation mark affected projections dirty and publish
replacement if possible. New galleries without PDF/music/OFP metadata may
insert ready-empty states for both kinds without replacing concurrent state.
Use shared persistent `.simbrief-ofp-upload.lock` and private
`.gallery-music/.lock`; busy defers. The [bounded one-time worker and explicit reconciliation](ARCHITECTURE.md#gallery-music-ownership)
retain the readiness criteria, cursor, 25-gallery and 25-MiB single-OFP bounds.
When missing/invalid, save `ofp_pdf_sha256` by atomic manifest replacement
within its lock, never modify original bytes. Failed galleries remain dirty
and retryable. Analysis is passive. Projection-specific maintenance never
changes other music tables' policy.

Gallery selections are in denied `.gallery-music/index.json`, with ordered
references/metadata, optimistic revision, slideshow music and per-track
download (both default false; absent old download fields stay locked).
`app/models/gallery_music.php` owns atomic writes; service validates/lifecycles.
V1 local originals remain supported; V2 adds repository IDs, live assignments,
source order and recoverable local cleanup. Back up full sidecars, SQL and
`data/music/` together. No forward DDL moves existing files.

Image/Gallery tag filters use direct `image_tags`/`gallery_tags` over the same
image vocabulary; counts/order depend on assignment. All keeps unassigned
image tags and music. Non-Admin `admin_tag_rows()` callers keep full visual
default. Documents reserves PDF UI, adds no editable/assignable tags, migration
or link table.

`music_songs` holds optional title overrides. The `music_track_instances`
primary key `(gallery_id, track_id)` survives inactive links; filename/digest are descriptive,
never substitute identity. `music_albums` holds separate hierarchy/order,
`music_album_songs` ordered reusable membership, and `music_song_tags` existing
taxonomy links. `music_catalog_state` serializes writes by optimistic revision.
`music_catalog_dirty_galleries` records work omitted from direct-usage counts
until reconciled. No audio bytes in SQL. Live album membership is read from
`music_album_songs`, not copied into instance snapshots. Merge/split keeps
shared identity. Gallery/assignment removal cannot delete assets.

Album ingestion shares existing schema without a gallery row. Exact SHA-256/size
reuses a central song or promotes clean active legacy identity. Do not merge old
logical identities automatically. Asset registration and ordered membership share
catalog revision transaction; composite membership allows multiple albums,
no repeated relation. Empty memberships do not delete songs/originals.
Read-only Admin paging checks catalog revision both before/after and pins it
across a bounded continuation. Preview verified central/current legacy source
without promoting or assigning. Playback state stays browser-only.

Central writes need independent, complete repository readiness; confirmed
absence retains legacy reads/eligible old-index operations. Partial/unknown
cannot authorize copy/upload/link changes. Normal forward migrations repair
schema; no request DDL and no rollback that drops tables/sidecars. Maintenance
moves one verified original per checkpoint with file/index journal. Removing
a local catalogued selection first verifies central registration and keeps song
ID. Post-migration cleanup only for unbacked songs with no active/dirty track
reference; FK cleanup removes inactive links/album/tags but no bytes. Missing
or unreadable original still protected if asset exists. Count each registered
central original once plus local/pending-cleanup physical copies.

Local Trash may save `music_catalog_refs` track/song identities. New gallery IDs
on restore require rebind of verified existing track/song references; obsolete
references get fresh local identities. Foreign archives grant none. Keep
bounded Admin index reconciliation without rewrites, public metadata projection
for requested tracks only and supported forward repair via migrations. Restore
one SQL/sidecar/repository snapshot or reconcile remote metadata against local
gallery/track identity; never import remote logical IDs as authority.

## Cache lifecycle regions

Migration `202610150001_cache_lifecycle_regions.php` creates
`cache_lifecycle_regions` with stable SHA-256 `region_key`, safe relative path
and owner, last service/successful completion, indexed next-due/retry times,
failure count, discovery generation, missing-since and drained state. Bounded
JSON columns retain the authoritative working checkpoint, compact current
finding and last completed measurement. Fixed discovery/root-file rows avoid
per-file registration; the receipt row retains actual confirmed removals across
cycles and tombstone retirement. Checkpoint and receipt writes commit in one
model-owned transaction. Runtime workers never issue DDL.

There are at most 4099 admitted rows, including three internal identities. A
complete readable root discovery can mark drained absent directories; partial
scans cannot. Seven-day tombstones are pruned in batches of at most sixteen only
after their private journals have been retired. Repeated checks update the
existing row. Missing or corrupt DB/checkpoint evidence is unverified and never
becomes an empty successful inventory. Existing unfinished legacy JSON plans
stay recoverable until drained;
[cache maintenance](docs/CACHE_MAINTENANCE.md#persistent-rotating-regions)
describes the authority and recovery boundary.

## Database Engine

Database version status is maintained separately from schema inventory. PHP
Gallery's
directly tested server/PHP representatives, legacy best-effort guidance,
unsupported
historical versions, and unqualified newer lines are defined in
[Database support](docs/DATABASE_SUPPORT.md). A `+` suffix must not be read as
qualification for every later server series. PHP 8.1 remains a source/runtime
compatibility floor and does not imply a database test combination.

### Public content widgets (#126 / #170)

Migration `202610100001_public_content_widgets.php` creates the empty
`public_content_widgets` table (InnoDB/utf8mb4). Each row has a random
32-character stable identifier, optional title, bounded Markdown content,
draft/published/disabled status, home/gallery/all page scope, normal-flow or
floating mode, seven flow slots, preset/custom viewport anchor, X/Y in 0..1000
permille, bounded pixel width, mobile flow fallback, card/minimal appearance,
ordering, source language, a positive monotonic revision and UTC timestamps. The
compound status/scope/order index supports bounded public reads. No rows are
seeded and no public layout is changed by applying this migration alone.

The service `app/services/public_content_widgets.php` validates one complete
semantic draft, including supported link destinations and mode/position
combinations. The model `app/models/public_content_widgets.php` owns all SQL,
conditional revision updates and transactional ordering. The Admin controller
handles authenticated, CSRF-protected widget mutations and preview. Public
Home/Gallery controllers prepare published widget plans after existing access
checks, and the shared view renders escaped markup. Public reads fail closed to
an empty plan if widget storage is unavailable. Existing Theme settings do not
own these rows. The explicit source language field does not imply that
translated widget variants are implemented yet.

### Multilingual content

Migration `202608150001_multilingual_content.php` adds nullable
`content_language` tags to `galleries` and `images`, plus `gallery_translations`
and `image_translations`. Existing titles/descriptions are not copied or
reclassified; null means the source language is unspecified. Translation tables
use owner/language unique keys and cascading foreign keys. Nullable title and
description fields permit independent fallback, and rows with both fields blank
are removed.

Base fields remain the compatibility/source representation. Additional-language
rows never affect slugs, filesystem paths, ordering, visibility, passwords, NSFW
policy, or media authorization. Gallery sidecars may contain validated
`content_language` and `translations` data; unsupported language keys are
ignored by persistence normalization.

Version 0.111 adds no schema migration. Setup Wizard writes reuse existing
`app_settings` and `telemetry_settings` rows, with separate ordered row locks
and a database transaction. Missing or unknown required settings storage refuses
apply; `base_url` remains filesystem configuration with reversible-save
compensation.

Migrations target MySQL or MariaDB through PDO MySQL. They use InnoDB tables,
foreign keys, unique keys, transactions, and `utf8mb4`; transactional workflows
also depend on `SELECT ... FOR UPDATE`. Several maintenance and replay-safe
workflows use server-level `GET_LOCK()` advisory locks. Required disposable
MySQL
and MariaDB CI runs cover these paths; see
[Database support](docs/DATABASE_SUPPORT.md)
and [Testing](TESTING.md) for the exact evidence boundary.

The initial voting schema declares a `CHECK` constraint on vote values. MySQL
versions before 8.0.16 parse but do not enforce `CHECK`, so application-side
vote
validation remains required. The anonymous-telemetry migration uses `JSON`
columns and telemetry reports use `JSON_VALID`, `JSON_EXTRACT`, and
`JSON_UNQUOTE`. MariaDB's `JSON` type is a `LONGTEXT` alias with JSON
validation;
the application relies on these shared SQL operations, not identical storage
formats. The required direct MariaDB row exercises migration and reporting SQL.

Migration replay is deliberately portable. MySQL and MariaDB differ in support
for `ALTER TABLE ... IF NOT EXISTS`; `app/migrations.php` treats recognized
duplicate-object DDL errors as safe replay after an interrupted migration. Do
not
replace this path with an engine-version guess or assume all DDL is
transactional.

Default table options used by migrations:

```sql
ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

The database connection is configured in `config.php` and opened by
`app/database.php` through the shared `db()` function.


## MVC Persistence Ownership

Application persistence is owned by `app/models/`. SQL strings, PDO calls,
schema-facing reads/writes, and row mapping for feature code must remain in
Model modules. Services orchestrate those model APIs and may apply domain
policy, but they do not construct SQL or access PDO directly. Controllers and
Views have no application persistence authority.

This ownership is mechanically enforced by `scripts/check_mvc_boundaries.php`;
the reviewed MVC baseline is zero occurrences as of 2026-09-14.
Infrastructure-level schema migration and connection code remains in
`database/migrations/` and `app/database.php` and is not a bypass for feature
persistence.

## Migration System

The runner records successful migrations in its automatically created ledger:

```sql
CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(64) NOT NULL PRIMARY KEY,
    applied_at DATETIME NOT NULL
)
```

Updater recovery adds no table or migration. Private checkpoints retain fresh
bounded actual column/index definitions and the complete migration ledger,
queried by `app/models/schema_inspection.php`. Equality is necessary but does not
prove data compatibility: post-activation restoration also requires cooperative
runtime isolation, an open unused observation window, proven zero migration
effects and complete verified original files. Migration intent is durable before
runner invocation; an interrupted callback can commit DDL without a ledger row.
Only not-started intent or a completed zero-work runner receipt is admitted.
Unknown/oversized metadata, changed schema, ordinary runtime use and missing old
proof refuse automatic file rollback. No migration or application data is
reversed. After a safe rollback the next stable discovery may skip the failed
release; blocked jobs still permit availability checks. See
[recovery and manual repair](docs/AUTOUPDATE.md).

The standalone `install.php` runner executes the complete chain before writing
configuration or creating the administrator. The layout-semantics repair
acquires
the canonical gallery-writer advisory lock on the runner's explicit PDO
connection;
acquisition and release use that same connection, without opening the configured
application database. Its transaction/checkpoint and sidecar replay markers
remain
unchanged. A refused or failed callback is not recorded, so a retry resumes
pending
migrations. This repair requires no new migration, trigger or elevated server
role.

Use migrations for all schema changes. The runner reads timestamped PHP files
from `database/migrations/` in lexical order. It loads and validates the whole
pending set before `apply_migration_statement()` executes its SQL. Current
definitions carry `statements` and an optional `after` repair callback; legacy
statement lists remain supported. Run the callback before recording the ledger
row. Recognized duplicate-object DDL remains replay-safe under the engine
contract. The runner automatically creates the migration ledger when absent.
For cache invalidation and preloaded-runtime callback tests, see the
[schema policy](docs/AGENT_SCHEMA_POLICY.md#migration-cache-invalidation).

Discover the complete installed migration sequence from
[`database/migrations/`](database/migrations/) in lexical order. The
[previous annotated inventory](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/DATABASE.md#migration-system)
preserves historical migration purposes, compatibility changes and no-route/
no-table-rebuild distinctions. It is an evidence snapshot; new migrations
extend the source sequence. Use named contracts below for active table families.

Non-obvious transitions in that sequence:
- Thumbnail metadata compaction preserves source geometry and removes only
  verified legacy objects while introducing transactional cleanup audit.
- Viewer foundations are dormant schema/storage work; activation remains in
  the owner-gated Viewer HTTP and transactional security contracts.
- Visibility, lightbox-mode and GPS defaults retain legacy semantics and
  explicit fallbacks. Progressive thumbnail preference retains responsive as a
  selectable renderer and advances the content revision on default migration.
- Updater web-server policy reconciliation is idempotent and only runs on the
  first compatible transition. Description layout conversion is replay-safe
  across data, sidecars, Smart Gallery JSON and Trash snapshots without new
  columns. Gallery ordering opt-in preserves the off default.
- Shared audio adds typed tags, revisioned catalogues and immutable originals
  without changing existing tag IDs, slugs or assignments.

## Entity Relationship Overview

```text
users
  -> user_gallery_creation_preferences.user_id (one row per administrator; ON DELETE CASCADE)
  -> image_votes.user_id
  -> admin_logs.user_id
  -> admin_operation_keys.actor_id (logical actor identity; no cascading foreign key)
  -> password_reset_tokens.user_id
  -> gallery_upload_tokens.created_by_user_id
  -> navigation_data_accounts.user_id
  -> user_openai_text_settings.user_id
  -> admin_remember_tokens.user_id
  -> user_google_accounts.user_id
  -> duplicate_photo_ledger_pairs.user_id
  -> duplicate_photo_ledger_galleries.user_id
  -> viewer_invitations.created_by_admin_user_id (nullable, SET NULL on admin deletion)

viewer_invitations
  -> viewer_registration_requests.viewer_invitation_id (nullable, unique)

viewer_registration_requests
  -> viewer_registration_verification_tokens.viewer_registration_request_id (CASCADE)

viewer_accounts
  -> viewer_email_verification_tokens.viewer_account_id
  -> viewer_password_reset_tokens.viewer_account_id
  -> viewer_remember_tokens.viewer_account_id
  -> viewer_sessions.viewer_account_id
  -> viewer_security_events.viewer_account_id (nullable, SET NULL on account deletion)
  -> viewer_favourites.viewer_account_id
  -> viewer_collections.viewer_account_id
  -> viewer_collection_share_tokens.created_by_viewer_account_id (nullable)
  -> viewer_passkeys.viewer_account_id

viewer_collections
  -> viewer_collection_items.viewer_collection_id
  -> viewer_collection_share_tokens.viewer_collection_id

galleries
  -> galleries.parent_id
  -> images.gallery_id
  -> gallery_image_move_journal.source_gallery_id / destination_gallery_id (logical recovery identities; no cascading foreign keys)
  -> gallery_tags.gallery_id
  -> zip_archives.gallery_id
  -> picture_game_votes.gallery_id
  -> gallery_upload_tokens.gallery_id
  -> gallery_flight_maps.gallery_id
  -> image_ai_analysis_jobs.gallery_id
  -> duplicate_photo_ledger_galleries.gallery_id

images
  -> galleries.cover_image_id
  -> image_votes.image_id
  -> image_tags.image_id
  -> picture_game_votes.image_a_id
  -> picture_game_votes.image_b_id
  -> picture_game_votes.winner_image_id
  -> image_ai_metadata.image_id
  -> image_ai_analysis_jobs.image_id
  -> duplicate_photo_ledger_pairs.image_id_low
  -> duplicate_photo_ledger_pairs.image_id_high
  -> viewer_favourites.image_id
  -> viewer_collection_items.image_id

tags
  -> gallery_tags.tag_id
  -> image_tags.tag_id
```

## Core Tables

### `users`

Stores admin users.

Important columns:

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `username` | Unique admin username. |
| `email` | Optional unique email used for login/password reset and administrator release announcements. Saving a new address sends a version sample without verification. |
| `password_hash` | Password hash created by PHP password functions. |
| `role` | Currently `admin`. |
| `created_at`, `updated_at` | Audit timestamps. |

Related services/controllers:

```text
app/controllers/admin_auth.php
app/services/auth_persistence.php
app/services/google_auth.php
app/services/auth_throttle.php
```

### Temporary administrator support grants

The `admin_support_grants` table stores only the SHA-256 invitation and session
hashes, the permanent `users.id` owner, creation-time UTC expiry, redemption
state and revocation. An atomic conditional `UPDATE` establishes the sole
redeemer. `admin_support_grant_events` references the grant with
`ON DELETE CASCADE` and records issuance, acceptance, bounded normal use,
revocation and expiry without plaintext bearer authority.

Grant/session identity is separate from persistent login and never introduces a
new `users` row. Owner-page cleanup removes at most 50 expired grants beyond
the 90-day audit retention threshold per visit. Authentication and authorization
fail closed while the new schema is absent. See
[Temporary administrator support access](docs/TEMPORARY_ADMIN_ACCESS.md).

### Viewer identity and security foundation tables

Use the [Viewer database model](docs/VIEWER_SECURITY_FOUNDATIONS.md#database-model) for exact schema and the [Viewer concurrency contract](docs/VIEWER_SECURITY_FOUNDATIONS.md#concurrency-and-database-integrity) for lock order. `current_user()` is the Admin principal from `users`; `current_viewer()` uses separate Viewer state and cannot satisfy an Admin access check.

| Boundary | Invariant and owner |
| --- | --- |
| Durable identity | `viewer_accounts` uses binary-unique `normalized_email`, native password hashes and versioned lifecycle state. `viewer_account_state.state_key` is the lazily ensured singleton. Under its `SELECT ... FOR UPDATE` lock, reconcile authoritative counts, enforce `max_viewer_accounts` and commit activation/deletion with the count. Every durable lifecycle state consumes capacity. See [final lifecycle](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-07-final-lifecycle-and-content-authorization-boundary). |
| Activation and provisioning | Re-lock verified, short-lived activation staging/invitation. Commit verified active identity at `security_version=1`, binary email uniqueness, staging deletion and both counters together. Direct Admin provisioning uses the same durable namespace and locked cap, with verified email and an active temporary credential (`must_change_password=1`, no completed `password_changed_at`). Default `0` preserves prior accounts. Replace the hash, clear the flag, timestamp, bump the version and revoke older authority atomically before normal session/remember issuance. Reset also clears the flag. See [Admin provisioning](docs/VIEWER_SECURITY_FOUNDATIONS.md#pre-phase-3-administrator-provisioned-viewer-accounts). |
| Staged email change | `viewer_email_change_requests` stores a version-bound hashed capability with random selector, candidate and normalized email, expiry and consumed/cancelled state. Serialize bounded replacements on the account lock. Inspection is read-only. Re-lock account/request and recheck expiry, state, version and binary uniqueness on final confirmation. |
| Credentials and rate state | Store hashes for independent session/verification/reset tokens and remember verifiers. Preserve version-bound resets and sibling invalidation, atomic remember rotation, account-lock admission and oldest `(created_at, id)` eviction. Default cap is 10 active sessions and 10 active remember credentials per account, excluding expired/revoked rows. Bound rate subjects under the bucket row and index by `(bucket, subject_hash)`; store keyed fingerprints. Keep security-event fingerprints keyed, context bounded and retention indexed. See [authentication and request security](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-06-authentication-and-request-security-boundary). |
| Content references | Favourite `(viewer_account_id, image_id)` and item `(viewer_collection_id, image_id)` keys prevent duplicates; item `position` orders membership. Preserve bounded plain-text collections, hashed share authority and request-time permission on each canonical image. Passkeys store public material plus a unique fixed SHA-256 credential ID hash for compatible indexing. |
| Deletion graph | Account removal locks/recounts under the capacity singleton; cascades to its own Viewer state including email-change staging, and explicitly revokes its active shares on other collections first. Collection deletion cascades to items/shares and image deletion to Viewer media references. Security events detach with `ON DELETE SET NULL`. Viewer cleanup never cascades to `images` or `galleries`. |
| Registration staging | `viewer_registration_requests` has unique binary normalized email and nullable unique invitation relation. Store no password, only hashed verification authority, send counters, HMAC metadata and bounded indexed expiry/state. `viewer_invitations` binds target email via HMAC, retains creator/state/expiry and hashes the invitation. Verification only marks staging `email_verified`. Lock/reconcile `viewer_registration_state` for `max_pending_registration_requests` and bounded cleanup. See [pending registration](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-05-pending-registration-boundary). |
| Resend migration | `202608200001_viewer_registration_verification_tokens.php` adds unique hashed child authority with request/expiry indexes and `ON DELETE CASCADE`, without changing the existing primary request hash/expiry. Verify children only after `sent_at` confirms handoff. Bound child creation by request lifetime and cap, prune expired rows, and remove all siblings after verification. See [resend and recovery](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-42-first-party-verification-resend-and-recovery-hardening). |
| Anti-automation and diagnostics | No new storage in Phase 4.3/4.4. Use existing HMAC-backed `viewer_automation_ip` and `viewer_automation_subnet` limiter buckets via `viewer_rate_limit_consume()` and bounded session nonce replay state. Never persist proof/challenge secrets or raw email/IP. `viewer_security_operations.php` queries only authoritative bounded state (including `(event_key, created_at)` and indexed bucket windows); no generic telemetry copy, writes, consume/reset, reconciliation or maintenance. Ignore old limiter rows unless `locked_until` is still in the future. See [anti-automation](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-43-first-party-adaptive-anti-automation-gate) and [security operations](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-44-viewer-registration-security-operations-and-phase-4-closure). |

### `galleries`

Primary gallery metadata table. A gallery corresponds to a folder on disk and
can have a parent gallery.

Important columns:

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `parent_id` | Parent gallery id, nullable. |
| `folder_path` | Gallery folder path relative to gallery root. |
| `folder_path_hash` | SHA-256 style hash used for unique lookup. |
| `slug` | Legacy/simple slug. |
| `url_slug` | Clean URL slug. |
| `url_path` | Full clean URL path for nested galleries. |
| `url_path_hash` | Hash for unique clean path lookup. |
| `title` | Display title. Multiple galleries can share it and keep distinct physical and public paths. |
| `description` | Public description. |
| `gallery_date` | Optional manual gallery date or date range start. |
| `gallery_date_end` | Optional manual gallery date range end. `NULL` means the gallery has a single date or no manual range end. |
| `cover_image_id` | Optional linked image used as cover. |
| `cover_image_ids` | Optional ordered JSON image-ID list. `NULL` preserves legacy cover behavior, `[]` selects Automatic composition, and a nonempty list stores up to four direct photos. The first ID remains mirrored in `cover_image_id`. |
| `cover_image_path` | Optional path-based cover override. |
| `sort_order` | Admin/public ordering. |
| `visibility` | `unpublished`, `public`, or `private`. Some compatibility code knows about older `draft`. |
| `picture_game_enabled` | Enables picture comparison game. |
| `gps_map_enabled` | Nullable EXIF/GPS display override. `NULL` inherits `app_settings.exif_gps_maps_default_enabled`, `1` forces EXIF/GPS map and coordinate display on for the gallery branch, and `0` forces it off. |
| `voting_enabled` | Enables image voting. |
| `show_filenames` | Shows filenames in public UI. |
| `newest_uploads_first` | Opt-in automatic direct-photo ordering, default `0`; a changed scan sorts by `images.created_at DESC, images.id DESC`. |
| `description_layout` | `vertical` (photo above text) or `horizontal` (photo beside text), nullable for inheritance; legacy explicit values are converted by the semantics migration. |
| `count_badge_visibility` | `show` or `hide`, nullable for inherited/default behavior. |
| `lightbox_browsing_mode` | `single`, `picture_strip`, or `3d_carousel`, nullable for inherited Theme behavior. |
| `grid_columns`, `grid_rows` | Optional per-gallery grid dimensions. |
| `grid_use_for_subgalleries` | Whether child galleries inherit grid settings. |
| `nsfw_enabled` | Marks gallery as restricted/sensitive. |
| `thumbnail_min_size`, `thumbnail_max_size` | Optional thumbnail size bounds. |
| `access_mode` | `normal` or `password`. |
| `access_listing` | `listed` or `unlisted`. |
| `access_password_hash` | Password hash for protected galleries. |
| `access_share_token` | Legacy/display share token. |
| `access_token_hash` | Hash used for token lookup. |
| `access_token_expires_at` | Optional token expiry. |
| `background_source` | `upload`, `existing`, `collage`, or null. |
| `banner_image_path` | Gallery banner asset path. |
| `logo_image_path` | Gallery logo asset path. |
| `separator_image_path` | Gallery separator asset path. |
| `edit_revision` | Unsigned application-owned concurrency value. Supported gallery model updates increment it explicitly; complete editors submit the exact value they rendered. |
| `created_at`, `updated_at` | Audit timestamps. |

### `gallery_image_move_journal`

Durable recovery evidence for image moves between physical galleries. One row is
created before target files change and is retained independently of the gallery
rows so unrelated deletion cannot erase an unresolved move.

Important columns:

| Column | Meaning |
| --- | --- |
| `operation_id` | Random 32-character hexadecimal primary identity. |
| `source_gallery_id`, `destination_gallery_id` | Logical gallery identities used for ownership and bounded diagnostics. They intentionally have no cascading foreign key. |
| `state` | Move lifecycle such as `prepared`, `moving`, `db_committed`, `finalized`, `rolled_back`, or `needs_reconciliation`. |
| `database_committed` | Set in the same transaction as image ownership and cover changes; browser-response delivery is never treated as commit evidence. |
| `manifest_json` | Private versioned recovery manifest containing relative source/destination identities and file evidence. It is not exposed by Admin diagnostics. |
| `last_error_code` | Nullable allow-listed recovery category rather than a raw exception or filesystem path. |
| `created_at`, `updated_at` | Lifecycle timestamps used by bounded pending-state inspection. |

The `gallery_image_move_journal_pending` index supports state/age inspection.
Source and destination indexes support gallery-scoped ownership checks.
Confirmed missing or unknown journal schema blocks a new image move before file
mutation; it does not fall back to an unjournaled move. Recovery is explicit
through `scripts/reconcile_image_moves.php` and retains unverifiable files.

### `admin_operation_keys`

Durable replay protection for administrator gallery creation, classic upload,
and combined create/upload. A row binds one administrator, one random operation
key, one operation kind, and one semantic payload. It is not a title/filename
uniqueness table and does not prevent intentional duplicates started with a
fresh key.

Important columns:

| Column | Meaning |
| --- | --- |
| `actor_id`, `key_hash` | Composite primary identity. The actor is reauthenticated on every retry; plaintext operation keys are not stored. |
| `operation_name` | Closed workflow kind, separating create, upload, and combined operations. |
| `payload_hash` | Hash of normalized semantic fields and streamed file identities. |
| `owner_hash` | Internal claim-owner identity used to prevent a second worker from taking active work. |
| `state` | Durable `pending`, `completed`, or `needs_reconciliation`; linked create also uses `abandoned` as a permanent key tombstone. |
| `response_json` | Nullable bounded canonical mutation response returned unchanged after current authorization and result-ownership checks. |
| `created_at`, `updated_at` | Claim and lifecycle timestamps. |

The exact primary-key order and uniqueness are inspected before claims are
accepted. Confirmed missing or unknown storage refuses the operation before
target work; requests never create or repair the ledger themselves. Uncertain
rows are retained for explicit `scripts/reconcile_admin_operations.php`
investigation instead of being expired, stolen, or rerun automatically.
Explicit linked-create abandonment retains the original fingerprint and never
deletes the ledger row or claims that filesystem effects are absent. Exact
storage readiness is required; older runtime versions may classify the new
state as unknown and refuse replay. No schema migration is introduced.

### `user_gallery_creation_preferences`

One optional row per administrator supplies pre-filled values when that
administrator edits or creates a later gallery. It is not a site-wide setting
and does not copy secrets, access rights, or a particular gallery's metadata
into new galleries.

| Column | Type and meaning |
| --- | --- |
| `user_id` | `BIGINT UNSIGNED` primary key and foreign key to `users.id`; `ON DELETE CASCADE` removes the preferences with the administrator account. |
| `simbrief_pilot_id` | `VARCHAR(32) NOT NULL DEFAULT ''`; remembered numeric/account Pilot ID. |
| `simbrief_pilot_name` | `VARCHAR(80) NOT NULL DEFAULT ''`; remembered pilot name. |
| `content_language` | `VARCHAR(16) NOT NULL DEFAULT ''`; selected source-content language, accepted only from supported language codes. |
| `created_at`, `updated_at` | Non-null SQL datetimes for row creation and the latest preference update. |

The model uses an insert-or-update on `user_id` and preserves values whose
Remember checkboxes were not selected. Choosing the single visible SimBrief
identifier for a new default updates its matching slot and clears the alternate
slot so later prefill is unambiguous. Reads return empty defaults when storage
is confirmed missing or inspection is unknown; they do not treat an unknown
state as permission to write. Explicit Remember requests are validated and
require confirmed available storage before any new-gallery mutation or editor
save. If persistence fails after a successful gallery save or creation, the
gallery remains saved and the administrator receives a warning about the
defaults. Applying the migration does not rewrite existing gallery descriptions,
OFP files, translations, or user preferences in other tables.

### `gallery_trash_entries`

Durable state-machine record for recoverable administrator deletion of gallery
subtrees. One row
represents one selected root and survives deletion of the corresponding live
`galleries` rows. It
has no foreign key to `galleries` by design.

Important columns:

- `trash_token`: random 32-character hexadecimal identity and storage-directory
  key.
- `status`: lifecycle state (`preparing`, `trashed`, `restoring`, `purging`,
  `restored`, `purged`, or
  `broken`).
- `original_folder_path` / `original_parent_folder_path`: stable restore
  location metadata.
- `subtree_gallery_count`, `image_count`, `byte_size`: bounded Admin display and
  audit counters.
- `snapshot_version`, `snapshot_json`: versioned durable restore metadata. The
  JSON is `LONGTEXT`
  because large gallery subtrees can contain many image metadata records;
  finalized restore/purge
  paths may clear it after it is no longer needed.
- `trash_relative_path`: project-relative persistent storage identity. Current
  entries use
  `data/gallery-trash/<trash_token>`; early development entries under
  `cache/gallery-trash` are
  resolved only for backward-compatible recovery.
- `deleted_by_user_id`: nullable audit attribution with `ON DELETE SET NULL` to
  `users`.
- `deleted_at`, `purge_after`: local application timestamps matching
  `now_sql()`. `purge_after` is
  inert while automatic purge is disabled.
- `operation_started_at`, `last_error_code`: crash-reconciliation metadata for
  transitional/problem
  states.
- `restored_at`, `purged_at`: terminal lifecycle timestamps.

The Trash feature itself defaults on. Retention-based automatic purge is an
independent app setting
and defaults off. Manual restore and permanent deletion do not depend on
automatic purge being
enabled. Existing rows and payloads remain available if the Trash feature is
disabled.

### EXIF/GPS Display Defaults

The global default is stored in `app_settings.exif_gps_maps_default_enabled`.
Missing values are treated as enabled (`1`), so scanned EXIF/GPS data is visible
unless a gallery branch explicitly opts out.

The per-gallery value is stored in `galleries.gps_map_enabled` after migration
`202606060001_exif_gps_default_display.php`:

| Value | Meaning |
| --- | --- |
| `NULL` | Inherit from the closest parent override or the global default. |
| `1` | Force EXIF/GPS map and coordinate display on for this gallery branch. |
| `0` | Force EXIF/GPS map and coordinate display off for this gallery branch. |

Admin dashboard settings use `cms_admin_exif_gps_settings()` to change the
global default and optionally reset all gallery overrides to `NULL`. Gallery
editing uses the same storage normalization through
`gallery_gps_map_storage_value()`, so full-page editing and side-panel editing
resolve the same effective state through `gallery_effective_gps_map_enabled()`.

### Lightbox Browsing Mode Settings

The Theme default is stored in `app_settings` under
`theme_lightbox_browsing_mode`. Accepted values are `single`, `picture_strip`,
and `3d_carousel`; invalid stored values are normalized back to `single` by
`app/services/gallery_lightbox_mode.php`. The older `strip` value is accepted as
a legacy alias and normalized to `picture_strip`.

The per-gallery override is stored in `galleries.lightbox_browsing_mode`. `NULL`
means inherit the Theme default. Non-null values currently support:

| Value | Meaning |
| --- | --- |
| `single` | Use the legacy single-image lightbox for this gallery. |
| `picture_strip` | Use the picture-strip lightbox for this gallery. |
| `3d_carousel` | Use the layered 3D carousel lightbox for this gallery. |

`gallery.json` sidecars may also contain `lightbox_browsing_mode`. The import
path stores only valid explicit values; inheritance remains `NULL`.

Important indexes and constraints:

| Name | Purpose |
| --- | --- |
| `galleries_folder_path_hash_unique` | Ensures one DB record per filesystem folder. |
| `galleries_slug_unique` | Legacy slug uniqueness. |
| `galleries_url_path_hash_unique` | Clean URL uniqueness. |
| `galleries_parent_id_foreign` | Parent gallery relation, sets null on parent delete. |
| `galleries_cover_image_id_foreign` | Optional cover image, sets null on image delete. |
| Parent/visibility/order indexes | Efficient gallery listing and tree rendering. |

### `images`

Stores metadata for files inside galleries.

Important columns:

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `gallery_id` | Owning gallery. |
| `relative_path` | File path relative to gallery folder. |
| `relative_path_hash` | Hash for stable lookup. |
| `filename` | Basename shown or used in admin. |
| `url_slug` | Clean image URL slug. |
| `title` | Optional image title. |
| `description` | Optional image caption/description. |
| `width`, `height` | Pixel dimensions. |
| `mime_type` | Detected MIME type. |
| `file_size` | Source file size. |
| `modified_at` | Source file modification timestamp. |
| `checksum_sha256` | Source checksum when known. |
| `exif_taken_at` | EXIF capture datetime. Admin gallery-date suggestions aggregate the minimum and maximum value across a gallery and all descendant galleries, either globally or scoped to a selected gallery branch. |
| `exif_camera_make`, `exif_camera_model` | Camera metadata. |
| `exif_lens_model` | Lens metadata. |
| `exif_focal_length`, `exif_aperture`, `exif_exposure_time`, `exif_iso` | Exposure metadata. |
| `gps_lat`, `gps_lng`, `gps_altitude`, `gps_extracted_at` | GPS metadata. Public display is controlled by the global EXIF/GPS default and the nearest non-null gallery `gps_map_enabled` override. |
| `sort_order` | Order inside gallery. |
| `visibility` | `draft`, `public`, or `private`. |
| `nsfw_enabled` | Image-level restricted flag. The migration creates it as `NOT NULL DEFAULT 0`. |
| `thumbnail_min_size`, `thumbnail_max_size` | Optional image-level thumbnail bounds. |
| `thumbnail_source_identity_version` | Derivative naming: existing photographs retain `0` (verified unique legacy stem); new inserts default to `1` (complete relative-path digest). |
| `created_at`, `updated_at` | Audit timestamps. |

Migration `202609300001_thumbnail_source_identity.php` adds the naming marker
with
default `0` for existing rows, then changes the insertion default to `1`. It
does
not read, regenerate, rename or delete image files, and preserves thumbnail
metadata
generations. New ingestion requires verified marker storage; legacy derivative
reads
also verify ownership across all images in the gallery, including protected
images.
The additive `idx_images_gallery_filename` index supports bounded collision
candidate
lookups. Creating this database index may take time on large installations; the
migration performs no image processing.

Important indexes and constraints:

| Name | Purpose |
| --- | --- |
| `images_gallery_path_hash_unique` | Ensures one image row per gallery/path. |
| `idx_images_gallery_filename` | Bounds thumbnail ownership candidates by gallery and filename. |
| `images_gallery_id_foreign` | Cascades image rows when gallery is deleted. |
| `images_visibility_sort_index` | Public gallery rendering. |
| `images_gallery_url_slug_index` | Clean image URL lookup. |
| `images_gps_gallery_index` | Map data queries. |
| `images_gallery_nsfw_visibility_index` | Public filtering with NSFW state. |
| `images_thumbnail_bounds_index` | Thumbnail override queries. |

NSFW Guard readiness requires both `galleries.nsfw_enabled` and
`images.nsfw_enabled`. A successful inspection that confirms either column is
absent identifies a pre-feature or incomplete migration state. An inspection
failure is reported separately as unknown and does not authorize public media
delivery or an NSFW setting change. This diagnostic policy adds no table or
migration of its own.

Schema capability answers are cached only for the current PHP request. The
migration runner therefore invalidates that cache after schema-changing
`CREATE`, `ALTER`, `DROP`, and `RENAME` statements, after the migration ledger
table bootstrap, and after successful migration repair callbacks. This matters
when one Admin, installer, updater, or CLI process inspects a column before a
migration and validates it again afterward. Data-only migration statements keep
the cache because they cannot change table, column, or index availability.

### Phase 9 security/authentication schema capabilities

[Linked client compatibility](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads), [linking prerequisites](docs/APP_LINKING_PHASE_0.md#experimental-linking-implementation-and-operating-prerequisites) and [upload budgets](docs/UPLOADER_QUEUE.md) own transport. Preserve these storage invariants:

- **Catalogue:** Reuse the paged listing's authorized grant/user/gallery query. Compute revision from the current ordered identity projection plus verified issuer/account/scope. Recheck authority before an unchanged response. No table, migration or persistent revision counter.
- **Credential persistence:** Store hashed access in `app_link_grants`. Only explicitly approved offline scope creates one `app_link_refresh_families` row per grant and hashed generations in `app_link_refresh_tokens`. Lock rows for rotation/replay revocation, cascade grant deletion and retain replay evidence. Rolling use/rotation advances absolute/idle deadline and current hash expiry to seven days. Prune rolling consumed hashes only after seven days, maintain exact retained `issued_count` and preserve the 4,096 cap. Legacy keeps its original 30-day absolute deadline, seven-day idle window and all consumed hashes until deletion. Missing/unknown refresh schema refuses issuance/rotation. Windows refresh qualification remains open.
- **Install and handoff:** `app_link_requests` retains hashed claim and PKCE. The short-lived request handle grants no access. `202611050002_app_linking_installation_key` seeds the fixed-key independent 256-bit secret via explicit PDO, preserving the first key on replay. Runtime reads only. Exclude from diagnostics and protect backups. Existing explicit `app_linking_secret` wins. Require verified issuer/core schema and bind scheme, authority and mount. A verified direct localhost HTTP issuer supports temporary and explicitly approved rolling consent. Legacy offline consent requires HTTPS. Unknown optional storage disables its operation only. Classic `pgu_` credentials stay in `gallery_upload_tokens`.
- **Capture keys:** `202611060001_app_linking_watch_keys` binds hash and UTC expiry to `(grant_id, gallery_id)` with cascading FKs. Require live grant plus temporary key for keyed inventory/upload, expire after 24 hours, delete only matching hash on confirmed finish and replace only own row on next capture. Refuse missing/unknown schema. No browser-link or classic-token ownership changes.
- **Upload admission:** Reuse Viewer limiter tables with installation-key HMAC subjects. Inventory and originals use independent fixed families plus combined pre-auth guard, with grant/account/gallery, account, IP and global scopes. Charge original work units atomically, requests for binding/inventory, one-unit default for old callers. These families use 60-second windows/locks and exact window-end retry. Keep other policies separate. Desktop v2 journal adds no server schema.
- **Linked gallery creation:** Explicit scope consent and verified wide storage. Prepare `admin_operation_keys`, lock user/grant and commit the gallery plus receipt in one caller-owned transaction. Verify exact storage/uniqueness, refuse catalog drift, touch only the new URL, bound to 10,000 rows including new gallery and 128 slugs. Set and read back normal/listed, schedule null and unpublished visibility where supported. Receipt status checks current ID/title/parent. Retain operation identity for uncertain filesystem effects. Live DB and concurrent-revocation qualification remain open.
- **Scope-width replay:** Widen exact `VARBINARY(64) NOT NULL` to `VARBINARY(255) NOT NULL` for `scope` on all four request/code/grant/refresh-family tables. Preflight every definition, retain bytes and replay partial DDL. Short scopes accept either verified width; independent all-wide readiness grants no scope. Unknown/incompatible metadata refuses. Old exact-64 runtimes may refuse upgraded tables; no narrowing/downgrade. Deploy compatible code before updater migration.
- **DDL contention:** Limit each callback metadata-lock wait via `lock_wait_timeout` to five seconds without raising stricter values, including zero. Restore and verify a changed session setting. This does not bound execution of a statement, total DDL, or other database work. The callback advisory lock releases before the runner records the version, so the runner owns checkpoint concurrency.

Security policy must distinguish a database object that is **confirmed absent**
from an object whose metadata **could not be inspected**. The shared inspection
service therefore returns `available`, `missing`, or `unknown`; aggregate
capabilities preserve individual requirements and apply `unknown > missing >
available` precedence.

| Capability | Database requirements | Confirmed missing behavior | Unknown behavior |
| --- | --- | --- | --- |
| `gallery_access` | `galleries.access_mode`, `access_listing`, `access_password_hash`, `access_token_hash`, `access_token_expires_at` | Legacy compatibility only when all five columns are absent | Public access/listing policy and related mutations fail closed |
| `gallery_visibility` | `galleries.visibility`, plus definition support for `unpublished` | Historical enum vocabulary uses `draft` for canonical unpublished | Storage/public policy is refused until the enum can be inspected |
| `gallery_share_token` | `galleries.access_share_token` | Generation/display-token use unavailable; validating hash may still be revoked | Generation/use unavailable; validating hash may still be revoked when core access schema is verified |
| `auth_persistent_login` | `admin_remember_tokens` | Ordinary PHP-session login continues without durable browser token | Token issue/use is refused; session authentication remains independent. A valid remember cookie is retained for retry, but grants no identity until a fresh schema check succeeds. |
| `auth_user_email` | `users.email` | Username-only login/account compatibility remains available | Email identity/recovery operations are not guessed as absent |
| `auth_password_reset` | `password_reset_tokens` and `users.email` | Reset issue/consume requires migration | Reset issue/consume is temporarily refused |
| `auth_external_identity` | `user_google_accounts` | Google link/login storage requires migration | Linked-account lookup/login/link/disconnect is temporarily refused |

The gallery-access legacy rule is intentionally stronger than aggregate
`missing`. A partially applied password-protection migration can report
`missing` while some access columns already exist and contain protection state.
`gallery_access_schema_is_confirmed_legacy()` therefore requires every one of
the five core access columns to be confirmed absent before the application may
substitute historical `normal`/`listed` behavior.

Persistent-login restoration parses the selector/verifier format before any
schema lookup, so absent or malformed cookies do not query `information_schema`.
An unknown schema result or transient token-table query failure never restores
an identity and preserves a syntactically valid cookie for a later bounded
recovery probe. A verified missing table remains session-only compatibility;
it does not authenticate from an old schema cache. Verified invalid, expired,
wrong-role, or revoked credentials continue to be cleared under the ordinary
token policy.

`access_share_token` is not part of that five-column core decision because it is
optional encrypted/display storage for the raw share token. Authorization is
validated with `access_token_hash` and `access_token_expires_at`. Generation and
use of a current share token require the applicable schema to be verified.
Revocation is deliberately stricter in the safe direction: when the core hash
columns are verified, the application clears the validating hash even if
`access_share_token` is missing or unknown. Clearing the hash invalidates every
copy of the link and avoids making revocation dependent on optional display
storage.

The visibility compatibility check uses the trusted column-definition helper,
not a broad SQL exception fallback. A successful metadata result that proves the
`visibility` definition lacks `unpublished` identifies the historical `draft`
vocabulary. An exception produces `unknown`; it never selects `draft` merely
because inspection failed.

Authentication tables contain credentials or credential-derived state. Schema
health output and logs may expose only validated table/column identifiers,
normalized capability names, bounded status/error categories, and request
correlation IDs. They must never include password hashes, reset/share token
values, remember-login cookies, OAuth client secrets, CSRF values, DSNs, raw
SQL,
or raw database exception messages.

### Phase 10 destructive/ingestion schema capabilities

[Destructive and ingestion policy](docs/AGENT_SCHEMA_POLICY.md#destructive-and-ingestion-workflows) owns the structured three-state guard in `app/services/mutation_schema_policy.php`. These capabilities inspect existing schema before writes and file operations. They add no migrations.

| Capability | Database requirements | Confirmed missing behavior | Unknown behavior |
| --- | --- | --- | --- |
| `mutation.gallery_delete` | `galleries.id`, `folder_path`, `cover_image_id`, `parent_id`, `updated_at`; `images.id`, `gallery_id` | Core deletion requires migration; optional dependency cleanup skips only objects independently confirmed absent | Refuse before row or filesystem deletion |
| `mutation.gallery_move` | Gallery id/path/hash/parent/cover/update fields; image id/gallery/path/hash/order/update fields | Require current core schema; optional tag propagation may skip only proven absence | Refuse before move/copy/path mutation |
| `mutation.duplicate_photo_ledger` | Both duplicate ledger tables and their user/entity/timestamp fields | Ledger UI reports migration requirement and does not write | Refuse ledger writes as temporary inspection failure |
| `mutation.upload_ingestion` | Gallery target id/path and image identity/path/hash/filename/order/timestamps | Require current ingestion migration | Refuse before uploaded source is committed to gallery |
| `mutation.upload_automation` | Full `gallery_upload_tokens` issuance/authentication shape | Require migration for token creation/auth/use | Refuse token creation/auth/use |
| `mutation.gallery_migration` | Core target gallery/image identity, path, and timestamps | Core migration required; confirmed absent optional imported metadata is omitted | Pause resumable migration before target mutation |
| `mutation.mobile_webdav` | Full `mobile_webdav_upload_tokens` credential/authentication shape | Require migration for create/auth/upload | Refuse create/auth/PUT |
| `mutation.thumbnail_metadata` | Core `image_thumbnail_variants` identity, geometry, file-state, status, and timestamps | Confirmed absent table preserves documented file-only derivative compatibility | Refuse derivative/metadata mutation before file changes |
| `mutation.database_maintenance` | Inspectable `schema_migrations` table state | Confirmed absence may be handled by migration/repair bootstrap | Refuse cleanup/repair mutation |
| `mutation.application_update` | Inspectable `schema_migrations` table state | Confirmed absence is allowed because activation can bootstrap/apply migrations | Refuse before active application files are replaced |

The upload-ingestion capability deliberately contains only core registration
columns that every accepted source needs. Optional image metadata remains
compatibility-aware at the service that owns that metadata. Gallery migration,
for example, probes each optional destination column before copying source
metadata into it. A confirmed missing optional field is omitted. An inspection
failure is `unknown` and stops the import instead of producing a partially
registered image.

Thumbnail writes have a second compatibility preflight because old installations
may not have `image_thumbnail_variants` at all. If the table is confirmed
absent,
the established derivative-file-only mode may continue. If the table exists,
`thumbnail_metadata_preflight_write_schema()` also checks optional variant
columns
`derivative_version`, `gallery_id`, and `thumbnail_rel_path`, plus optional
source
geometry/status columns `images.display_width`, `display_height`,
`exif_orientation`, and `thumbnail_metadata_refreshed_at`. Missing optional
fields
are omitted from writes; unknown fields block the derivative mutation before a
thumbnail is generated, replaced, or deleted.

On variant reconciliation, `checked_at` records the last persisted filesystem
observation and `updated_at` the last persisted variant metadata change.
`created_at` records the first insertion in the row's lifetime. Observing an
unchanged variant leaves all three fields alone. Use maintenance cycle
coverage and failure counters to determine when the inventory was checked.
Historical timestamps can reflect the earlier routine refresh behavior.

Upload-token revocation uses narrower capabilities than token issuance:

- `mutation.upload_automation_revoke` requires `gallery_upload_tokens.id`,
  `gallery_id`, `active`, and `revoked_at`, allowing an existing API key to be
  disabled even when unrelated issuance/authentication fields are missing;
- `mutation.mobile_webdav_revoke` requires the WebDAV credential `id`, which is
  sufficient for the existing credential-delete operation.

This is a security-tightening exception, not a general partial-schema fallback.
If the columns required for revocation cannot themselves be inspected,
revocation
is refused rather than guessed.

Use the structured inspector for converted mutation paths. The old boolean helpers remain for unconverted compatibility callers. Apply the [bounded refusal schema](docs/AGENT_SCHEMA_POLICY.md#destructive-and-ingestion-workflows) to `database.mutation_schema_refused`; exclude SQL, raw DB exceptions, DSNs, credentials, API/WebDAV secrets, filenames and upload/migration/updater paths.

### Phase 11 optional presentation/reporting schema capabilities

Use the [optional presentation/reporting policy](docs/AGENT_SCHEMA_POLICY.md#optional-presentation-and-reporting). `app/services/presentation_schema_policy.php` reports available, confirmed missing, unknown or disabled against existing migrations. Allow omitted persistence only for the audited absent-schema legacy paths below. Unknown reads may omit an optional surface only when safe and access-preserving, with diagnosis in System Health. Unknown never authorizes a fallback write. Disabled features avoid inspection.

Organizer capture-date grouping checks `images.exif_taken_at` internally without its own Health card. Cosmetic `presentation.link_favicon_cache` omits cache on missing and omits with diagnostics on unknown.

| Capability | Database requirements | Confirmed missing behavior | Unknown behavior |
| --- | --- | --- | --- |
| `presentation.gps_exif` | `galleries.gps_map_enabled`; image EXIF/GPS date, camera, lens, coordinate, altitude, direction and source columns | Omit GPS/EXIF map presentation | Omit optional map, log degraded state, show System Health warning |
| `presentation.gps_override` | Nullable definition of `galleries.gps_map_enabled` | Use global/default map behavior | Do not save/guess a per-gallery override; surface unknown |
| `presentation.flight_map` | `gallery_flight_maps` route/source/saved-route fields | Omit stored route map or route persistence | Omit read-only map; refuse dependent DB write |
| `presentation.flight_navdata` | `flight_map_nav_points` identity/location/source/search fields | Omit local navigation dataset | Omit read results; refuse DB-dependent navdata mutation |
| `presentation.image_voting` | `galleries.voting_enabled` plus complete `image_votes` shape | Hide voting / require migration for vote writes | Hide optional UI but return operational failure for vote write |
| `presentation.picture_game` | Voting requirements, `galleries.picture_game_enabled`, complete `picture_game_votes` shape | Hide game / require migration for stored pair and vote state | Core gallery continues; game route/write is unavailable |
| `presentation.lightbox_override` | `galleries.lightbox_browsing_mode` and supported definition tokens including `picture_strip` and `3d_carousel` | Use inherited/global lightbox mode; legacy gallery creation/import may omit the unavailable column | Safe display may fall back; submitted, sidecar-imported, or organizer-inherited override persistence is refused rather than silently discarded |
| `presentation.openai_text` | Core `user_openai_text_settings` profile/endpoint/model/prompt fields | OpenAI profile persistence unavailable | Settings write is refused as schema unavailable |
| `presentation.openai_image_input` | `user_openai_text_settings.allow_image_input` | Preserve old text-only settings behavior | Do not guess/persist image-input setting |
| `presentation.ai_image_analysis` | `image_ai_metadata` and `image_ai_analysis_jobs` identity, queue, lease, result and timestamp fields | AI metadata UI/queue unavailable until migration | Read-only metadata may be omitted; worker/queue mutations return bounded unavailable response |
| `presentation.ai_claim_recovery` | InnoDB `image_ai_claim_attempts` with exact identity, scope, state and unique attempt index and `image_ai_claim_recovery_clocks` with a per-key clock floor | Confirmed absence preserves the existing AI protocol. Recovery requests require the migration. | Unverifiable recovery storage refuses recovery admission. |
| `presentation.simbrief_route_map` | Same stored route-map requirements as flight maps | SimBrief draft may continue without route persistence | SimBrief draft may continue; only optional route DB write is omitted and diagnosed |
| `presentation.navigation_cache` | Complete `navigation_data_cache` cache-key/provider/payload/expiry fields | Perform lookup without persistent cache | Incidental cache write/read may be skipped; unknown is diagnosed |
| `presentation.navigation_account` | Complete `navigation_data_accounts` provider/account/token/expiry fields | Proven old install may use session-only OAuth state | Unknown account storage is not treated as legacy; persistence is refused |
| `presentation.telemetry_reporting` | Telemetry settings, sessions, events, hourly/daily aggregates, DB query metrics and job-run tables | Telemetry report is unavailable; maintenance may no-op on proven pre-telemetry install | Dashboard/export distinguish outage from migration; rollup/purge refuse silent success |
| `presentation.admin_gallery_report` | Known report dependency tables including galleries/images/tags/votes/settings/log/telemetry/navigation/flight-map/AI tables | Omit only report sections whose dependencies are proven absent | Keep report operational where safe, mark unavailable sections, never export raw database exception text |

`schema_inspection_column_nullable()` is part of the final observation API. It
queries `information_schema.COLUMNS.IS_NULLABLE` through the same validated,
request-cached executor boundary as table/column/index/definition inspection.
The
GPS override capability uses this to distinguish the intended nullable
per-gallery
override shape from a schema that cannot safely represent inheritance.

The presentation health registry is lazy. Calling
`presentation_schema_health_definitions()` builds resolver metadata only and
performs
zero database metadata queries. `admin_presentation_schema_health_statuses()`
checks
feature flags first, resolves enabled capabilities only, and reuses the
request-local
cache. The voting aggregate has ten first-use metadata requirements and performs
no
additional metadata queries when re-evaluated within the same PHP request.

#### Intentional dynamic Admin-report inventory query

`admin_gallery_report_exact_database_table_counts()` still queries
`information_schema.TABLES` directly for the active database. This is
intentional
and is not an existence-policy bypass. The Complete Admin Gallery Report must
enumerate every base table present at runtime, including future/plugin tables
whose
names are not known in advance. Named-object helpers cannot express that dynamic
inventory. Failure produces generic report-unavailable text and never includes
raw
SQL or the database exception message in the exported report. All known optional
report section dependencies use structured schema inspection.

#### No Phase 11 migration

No new schema objects are introduced by the policy conversion. Existing
migrations
remain the source of truth for the optional tables and columns above. A
`missing`
result therefore means either an older installation or pending migration, while
an
`unknown` result is an operational metadata-inspection problem and must not be
fixed
by guessing or applying migrations blindly.

### `duplicate_photo_ledger_pairs`

Stores administrator-confirmed/reviewed image relationships that should not be
offered again by the Duplicate Photo Detector. The pair is canonicalized so the
smaller image id is always stored in `image_id_low` and the larger in
`image_id_high`.

| Column | Meaning |
| --- | --- |
| `user_id` | Administrator who owns the review decision. |
| `image_id_low` | Smaller image id in the canonical ignored pair. |
| `image_id_high` | Larger image id in the canonical ignored pair. |
| `created_at` | When the pair was added to the ledger. |

Primary key `(user_id, image_id_low, image_id_high)` prevents duplicate
decisions for the same administrator. Indexes
`duplicate_photo_ledger_pairs_low_index` and
`duplicate_photo_ledger_pairs_high_index` support cleanup and lookup by either
referenced image. Both image foreign keys and the user foreign key use
`ON DELETE CASCADE`, so ledger rows disappear automatically when their owning
account or either referenced image is deleted. Ledger rows filter future result
pairs; image deletion is a separate explicit detector action delegated to the
normal gallery image-deletion service.

### `duplicate_photo_ledger_galleries`

Stores exact-gallery suppression rules for the Duplicate Photo Detector. A rule
applies only to the stored `gallery_id`; it deliberately does not imply
descendants. This keeps a parent gallery and any nested child gallery
independently reviewable from the left/right comparison controls.

| Column | Meaning |
| --- | --- |
| `user_id` | Administrator who owns the review decision. |
| `gallery_id` | Exact gallery whose photos should be omitted from duplicate pairs for this administrator. |
| `created_at` | When the gallery rule was added. |

Primary key `(user_id, gallery_id)` keeps each exact-gallery rule unique per
administrator. Index `duplicate_photo_ledger_galleries_gallery_index` supports
lookup and cascade cleanup by gallery. User and gallery foreign keys use
`ON DELETE CASCADE`. **Clear ledger** deletes rows from both ledger tables only
for the authenticated administrator.

These tables are created by
`database/migrations/202608080001_duplicate_photo_ledger.php`. No changes are
made to the `images` matching metadata columns. Existing checksum and EXIF data
remains the detector evidence source.

### `tags`

Reusable tag records.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `name` | Human-readable tag name. |
| `slug` | Unique URL-safe slug. |
| `description` | Optional tag description. |
| `created_at`, `updated_at` | Audit timestamps. |

### `gallery_tags`

Many-to-many relation between galleries and tags.

| Column | Meaning |
| --- | --- |
| `gallery_id` | Gallery id. |
| `tag_id` | Tag id. |

Primary key is `(gallery_id, tag_id)`.

### `image_tags`

Many-to-many relation between images and tags.

| Column | Meaning |
| --- | --- |
| `image_id` | Image id. |
| `tag_id` | Tag id. |

Primary key is `(image_id, tag_id)`.

### `app_settings`

Key-value storage for mutable runtime settings.

Public tag-page presentation uses scalar settings in this existing table:
tag_page_gallery_grid_columns, tag_page_gallery_grid_rows, and
tag_page_gallery_description_layout. Missing values inherit the global
pagination dimensions and Theme gallery-card layout, so no schema migration is
required.

| Column | Meaning |
| --- | --- |
| `setting_key` | Primary setting key. |
| `setting_value` | Text value, often scalar or JSON depending on helper. |
| `updated_at` | Last update timestamp. |

Use `app/services/app_settings.php` to access this table.

Administrator release mail adds no table or column. The canonical
`feature_flag.release_email_notifications.enabled` preference defaults to `1`
unless explicitly saved otherwise. `admin_interface_language.<user-id>` stores
the last administrator interface language for sessionless version announcements.
The existing `password_reset_transport`, sender and SMTP settings are shared
delivery configuration; the password-reset enable switch remains independent.

The canonical optional-capability policy reuses this table and introduces no
schema migration. Capabilities using the default storage adapter persist
explicit administrator choices as `feature_flag.<capability>.enabled`; missing
keys fall back to the registry default. Existing domain-owned masters are not
copied into that namespace: Gallery Trash continues to use
`gallery_trash_enabled` plus its independent purge/retention settings, public
thumbnail self-healing continues to use `thumbnail_background_warmup_enabled`,
and Development Diagnostics continues to use `dev_mode_enabled`. Remote Favicon
Discovery uses the explicit scalar key `remote_favicon_discovery_enabled`. The
one-time fresh-install seeder records `feature_capability.fresh_defaults_seeded`
after initializing declared fresh defaults; it never overwrites an explicit
pre-existing value.

Capability OFF does not delete related rows or files. Smart Gallery
definitions/attachments, Trash entries and purge preferences, authored
translations, duplicate-review ledger data, tags, Viewer Account data, and other
persisted optional subsystem state remain in their existing tables/storage so
OFF -> ON is reversible. Route/UI gating is application policy, not a schema
mutation.

Public language configuration uses four independent keys in this table.
`public_language` stores the site-wide public interface default.
`public_language_selector_enabled` controls whether visitors may override that
default and is treated as enabled (`1`) when missing.
`public_language_selector_languages` stores the site-wide ordered availability
list containing a non-empty subset of the maintained `en`, `cs`, `de`, and `sv`
codes; missing, malformed, or empty values fall back to all four.
`public_language_selector_design` stores normalized JSON containing the selected
five-preset design, browser-visible elements, layout choices, and safe
per-preset visual overrides; colors accept validated hex values or the literal
`transparent`, and missing or malformed content falls back to Classic with flags
and codes enabled. Basic Settings writes merge preset/flag changes into this
document so detailed Theme overrides are retained. These keys configure whether,
what, and how viewers may choose, but never store an individual viewer's choice.
That personal preference is persisted only in the viewer's browser cookie and
mirrored in the request session. The viewer settings require no migration and do
not change which catalogs administrators may select or edit.

`public_thumbnail_rendering_mode` stores the site-level selected-gallery
photo-card renderer. `app/services/public_thumbnail_rendering.php` accepts only
`responsive` and `progressive`; missing or invalid values normalize to
`responsive`. It is a scalar runtime setting and requires no dedicated schema
migration.

Browser-side uploads store their mutable admin configuration in `app_settings`
through `app/services/browser_uploads.php`. Current keys are
`browser_upload_enabled`, `browser_upload_default_worker_count`,
`browser_upload_max_worker_count`, `browser_upload_hard_worker_cap`,
`browser_upload_batch_size_policy`, `browser_upload_zip_size_threshold_ratio`,
`browser_upload_max_items_per_batch`, `browser_upload_max_zip_batch_bytes` and
`browser_thumbnail_rebuild_source_chunk_bytes`. Values are normalized
defensively at read time, with worker counts clamped to 1 through 32, the ZIP
threshold ratio clamped to 0.10 through 0.95, ZIP item count clamped to 1
through 64, the absolute ZIP upload batch cap clamped to 1 MB through 128 MB,
and the browser-assisted thumbnail rebuild source-download chunk clamped to 16
MB through 3 GB. The browser uses the smallest effective upload limit from PHP
upload settings, the configured ratio, and the absolute ZIP cap so shared
hosting does not need to parse very large browser-prepared upload packages in
one request. The source-download chunk setting is larger by design because it
streams originals from the server to the browser and does not pass through PHP
multipart upload limits.

`theme_favorite_gallery_ids` stores the optional top-navigation shortcuts as a
JSON array of up to three entries. Numeric entries are gallery IDs, and the
`home` token represents the main gallery page. The value is resolved by
`app/services/favorite_galleries.php`; duplicate entries, missing galleries and
unavailable public rows are ignored defensively.

### Centralized Settings and schema behavior

The Admin Settings hub does not introduce a table, column or migration. Scalar
global settings continue to use their existing storage, primarily
`app_settings`, while telemetry continues to use `telemetry_settings` and
user/account integrations keep their existing account-specific tables.
`app/services/admin_settings_registry.php` is application metadata, not
persistent configuration.

The hub does not rename keys or copy values. Missing and invalid values are
still resolved by the owning service. In particular, tag landing-page grid keys
inherit global pagination values, tag landing-page card layout inherits the
global Theme card layout, the public thumbnail renderer falls back to
`progressive`, and the lightbox default falls back to `single`. Per-gallery
overrides remain in the `galleries` schema and are not flattened into global
settings.

Sensitive values such as `password_reset_smtp_password`, site-maintenance cron
tokens, OpenAI keys and upload API keys are never copied into a second table or
rendered as raw central summaries. The central page stores no secret shadow
values. Existing optional migrations still gate the specialized subsystem that
owns them. For example, the central EXIF/GPS checkbox is editable only when the
existing per-gallery EXIF/GPS override schema is ready.

See `docs/ADMIN_SETTINGS_INVENTORY.md` for the key-by-key storage and migration
classification.

## Voting and Game Tables

### `image_votes`

Stores direct image votes.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `image_id` | Voted image. |
| `user_id` | Admin user id if logged in. |
| `visitor_hash` | Anonymous visitor hash. |
| `vote` | `-1` or `1`. |
| `created_at`, `updated_at` | Audit timestamps. |

Uniqueness prevents duplicate votes per image/user or image/visitor.

### `picture_game_votes`

Stores side-by-side comparison votes.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `gallery_id` | Gallery where comparison occurred. |
| `image_a_id`, `image_b_id` | Compared images. |
| `winner_image_id` | Winning image or null. |
| `voter_hash` | Anonymous visitor hash. |
| `created_at` | Vote timestamp. |

## Downloads

### `zip_archives`

Caches generated ZIP archives by scope and content signature.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `scope` | `gallery` or `all`. |
| `gallery_id` | Gallery id for gallery-scoped archive. |
| `file_path` | Generated ZIP path. |
| `content_signature` | Signature of archive content state. |
| `created_at`, `updated_at` | Audit timestamps. |

## Admin Logs and Diagnostics

### `admin_logs`

Structured admin/system log table.

Important columns:

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `user_id` | Admin user when available. |
| `level` | Legacy level: `info`, `warning`, `error`. |
| `category` | `system`, `gallery`, `media`, `upload`, `thumbnail`, `update`, `security`, `database`, `telemetry`, `admin`, `other`. |
| `severity` | `debug`, `info`, `notice`, `warning`, `error`, `critical`. |
| `status` | `todo`, `doing`, `done`, `waiting`. |
| `status_updated_at` | Last status change. |
| `event_key` | Stable event identifier. |
| `subject_type`, `subject_id` | Optional affected entity. |
| `request_id` | Per-request diagnostic id. |
| `route_name` | Route active when event was logged. |
| `fingerprint` | Deduplication or grouping hash. |
| `http_method` | HTTP method. |
| `is_ajax` | Whether the request was AJAX-like. |
| `message` | Human-readable message. |
| `context_json` | Structured context. |
| `resolved_at`, `resolution_note` | Resolution workflow fields. |
| `created_at` | Log timestamp. |

Browser-linking events in the Security category use the existing table.
Their JSON context stores the stage, classified outcome, HTTP status, and
when available the registered scope, loopback IP family and short attempt
or exchange reference. Authentication codes, tokens, handles, session IDs,
CSRF values, verifier text and request bodies are excluded. The log service
can use an already-resolved Admin ID or explicitly record an anonymous event.
A browser GET that simply opens the pairing page without a live request is
ordinary navigation and produces no individual warning. A submitted claim
without the session-bound handle remains a classified refusal. A confirmed
single-gallery move to Trash retains its individual `gallery.public_trashed`
audit receipt with informational severity and completed status only when the
service reports its durable entry, rows, and files accounted for; partial or
uncertain outcomes remain reviewable.

Admin logs remain the live operational history. Generic database cleanup
excludes them. The existing age and grouping indexes support bounded retention
and list queries. Archive mode selects a historical calendar day and captures
its date bounds and high-water ID. Each published segment identifies its exact
row IDs and fingerprints. The model locks and rechecks the represented live
rows before deleting them in an InnoDB transaction. A surviving archived row
that changed after the snapshot blocks that segment's deletion. A retry can
recognize rows already removed. Existing verified daily ZIPs retain their
compatibility path.

The existing `admin_log_retention_days` setting and its saved values still
control the live cutoff. Archive mode is the default. The separate
`admin_log_retention_mode` setting enables direct expiry only when an Admin
explicitly saves that policy. `admin_log_archive_cleanup_enabled` and
`admin_log_archive_retention_days` independently govern completed archive
expiry. The policies use the existing settings table. Checkpoints, export
artifacts, and segment cleanup receipts live in protected filesystem state.
The [archive recovery guide](docs/ADMIN_LOG_ARCHIVE_RECOVERY.md) describes the
operating and compatibility contracts.

## Authentication and Account Security

### `password_reset_tokens`

Stores hashed password reset tokens.

Expected columns from migration:

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `user_id` | User requesting reset. |
| `selector` | Public selector for token lookup. |
| `token_hash` | Secret token hash. |
| `expires_at` | Expiration time. |
| `used_at` | Completion time. |
| `created_at` | Creation time. |

### `auth_rate_limits`

Stores login and reset throttling attempts.

Expected use:

| Column concept | Meaning |
| --- | --- |
| subject/action identifiers | Hashes of visitor or normalized login subject. |
| counters/timestamps | Attempt count, window and lockout state. |

Use `app/services/auth_throttle.php`; do not query this table directly from
controllers.

### `admin_remember_tokens`

Stores durable login tokens.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `user_id` | Admin user. |
| `selector` | Cookie selector. |
| `token_hash` | Hash of remember token secret. |
| `user_agent_hash` | Optional browser binding hash. |
| `created_at` | Token creation. |
| `last_used_at` | Last successful restore. |
| `expires_at` | Expiration. |
| `revoked_at` | Manual or logout revocation. |

### `user_google_accounts`

Stores linked Google identities for admin login.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `user_id` | Linked local admin user. |
| `google_sub` | Stable Google subject identifier. |
| `email` | Google email claim. |
| `email_verified` | Google email verification flag. |
| `name` | Google display name. |
| `picture_url` | Google profile image URL. |
| `linked_at` | Link creation. |
| `last_login_at` | Last Google login. |
| `updated_at` | Last account update. |

One local user can have one linked Google account in the current schema.

## Upload Automation

### `gallery_upload_tokens`

Stores hashed gallery-scoped API upload tokens.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `gallery_id` | Target gallery. |
| `token_hash` | Hash of API token. |
| `label` | Optional human label. |
| `active` | Whether token can be used. |
| `created_by_user_id` | Admin creator. |
| `created_at` | Creation timestamp. |
| `last_used_at` | Last successful use. |
| `revoked_at` | Revocation timestamp. |

## Gallery Description Favicon Cache

### `link_favicon_cache`

Stores one bounded favicon-discovery result per normalized hostname. `status` is
`ok`, `missing`, `failed`, or `blocked`; `icon_file`, `mime_type`, `source_url`,
`content_sha256`, and `fetched_at` describe only a validated successful local
cache
entry. `last_attempt_at`, `retry_after`, and `updated_at` bound refresh
frequency.
The database never stores downloaded response bodies, request headers,
credentials,
or cookies. Cached image bytes live under the internal gallery favicon directory
and
are served only through validated generated filenames.

## Telemetry Tables

Overview photo rankings read verified image slugs and gallery public paths in
their existing bounded joins. If optional path columns cannot be verified,
the same count/duration queries retain null route metadata and readable names.
Daily charts combine eligible finalized daily rows with hourly rows at the
window boundaries. Session-day counts still come from canonical session rows.
The image-byte column includes original and thumbnail traffic. Total media bytes
also include downloads.

Telemetry is intentionally anonymous/bucketed. Use telemetry services instead of
direct writes.

### `telemetry_settings`

Stores telemetry preferences and limits. Public collection and the SQL observer
share a bounded bulk snapshot for the current PHP request. Transactional reads
use the live connection so the Setup Wizard can compare locked values. Writes
invalidate the snapshot. Maintenance reads retention and checkpoints directly
under its own lock and rejects malformed retention.

The compact Admin workspace changes one allowlisted key per scoped request
through the existing telemetry settings service and confirms the persisted
scalar by reading it back. Missing/unknown storage refuses writes; unavailable
readback does not establish success or rollback. Complete-form compatibility,
retention bounds and the separate explicit rollup/purge action remain supported.
No telemetry schema or migration is added by this presentation change.

### `telemetry_sessions`

Stores anonymous session hashes and coarse session metadata. It is the canonical
source for unique-session counts. `page_view_count` is retained as session-local
state and historical rows may contain legacy semantics from before telemetry
semantics version 2; report-wide canonical page-view totals come from the
explicit
`public.page_views` aggregate metric instead.

### `telemetry_events`

Stores detailed browser observations and optional server transfer detail.
Browser ingestion validates each event before storing the ordered raw rows,
session deltas and hourly samples in one transaction. A successful response
acknowledges the committed count. A failed or ambiguous transaction returns an
unconfirmed result. A new POST is a new delivery because the protocol has no
per-event replay identity.

Successful thumbnail, original and download transfers update the same hourly
metric as before. Enable **Detailed media transfers** to also keep individual
records for troubleshooting. Historical raw rows continue to age out under the
existing policy. The client occurrence timestamp is used for raw diagnostics,
while sessions and hourly totals use server receipt time. Late browser beacons
therefore leave finalized days closed.

Common concepts:

| Concept | Meaning |
| --- | --- |
| event name | Normalized event type. |
| session hash | Anonymous visitor/session identifier. |
| gallery/image references | Optional entity references. |
| media variant | Original/thumb/thumbnail variant, including newer thumbnail variants. |
| context JSON | Sanitized diagnostic context. |

### `telemetry_hourly_metrics`

Aggregated hourly metrics. The table has one intentionally wide shared key, but
new
writes apply metric-specific dimension normalization before the upsert.
Irrelevant
dimensions are stored at neutral values rather than multiplying rows for report
dimensions that are never queried. `device_type` remains available where
required
for all/non-bot-classified/bot-classified report segmentation. Unknown future
metric
families retain their supplied dimensions until an explicit normalization
contract
is defined.

### `telemetry_daily_metrics`

Aggregated daily metrics produced from hourly rows. The daily trend uses
finalized whole-day archive buckets outside the hourly retention window for page
views, photo views and seconds, client errors, image bytes and total media bytes.
Hourly rows supply the current day and the partial first day. Reports display
the coverage limit when the first day is outside hourly retention. Rolling
rankings, performance distributions, cache breakdowns and metric totals still
use their existing hourly sources. Unique sessions always use session storage
within its own retention.

### `telemetry_db_query_metrics`

Aggregated database query timing and fingerprint metrics. The central PDO
observer
stores only bounded operation/table/route/timing/row-count/fingerprint
dimensions,
buffers equivalent executions per request, and suppresses observer recursion.
Raw
SQL, bound values, DSNs, credentials, and database exception messages are not
telemetry fields.

**Lightweight** is the default SQL diagnostics mode. It stores counts, durations,
slow queries and failures by route and operation. **Full diagnostics** also
stores normalized fingerprints and table groups and uses more database space.
Excess fingerprint groups use lightweight totals. **Off** pauses SQL collection.
Exports show the retained detailed share alongside totals from both active modes.

The `202612190001_telemetry_lightweight_defaults.php` migration seeds
`telemetry_database_fingerprints_enabled=0` and
`telemetry_media_detail_enabled=0` in one statement. The SQL mode also uses
the existing `telemetry_database_enabled` setting. An installation missing
the two detail settings uses the same defaults before the migration. The seed
preserves collection consent, privacy, sampling, retention and history. Replaying
it preserves explicit values saved since the upgrade. The Setup Wizard uses the
same telemetry settings for the master switch and SQL collection.

### `telemetry_job_runs`

Tracks telemetry maintenance and rollup jobs.

### Telemetry storage lifecycle

[Telemetry retention and archival](docs/TELEMETRY_0105_REPAIR.md#independent-retention-and-archival) owns the scheduling, batch ceilings, rotating cursor, hour/day checkpoint and worker admission. Each independent table advances at most one batch per round under the shared deadline. Preserve hourly deletion's archival gate, the separate four-second Maintenance Center budget, token-authenticated visitor dispatch, central-owner refusal and optional cron when there are no visits.

SQL query fingerprints have independent retention
(`telemetry_database_retention_days`):
seven days by default, configurable from one to 90 days. Upgrades seed this new
setting without overwriting an explicit value. Missing pre-migration settings
use
the same default; unavailable or invalid settings stop destructive maintenance.
Hourly (90-day default), daily (730-day default), raw-event and session
retention
remain independent. Database diagnostic reports cover only their retained
window.

Telemetry hourly, daily and SQL aggregates use an unsigned BIGINT physical
primary
key and retain their original composite identity as a UNIQUE key. Secondary
indexes therefore reference the short physical identity. The migration rebuilds
these three tables and preserves measurements; allow temporary disk space and a
DDL maintenance window on large installations. Interrupted multi-table upgrades
replay through the existing duplicate-DDL migration handler.

Daily archival neutralizes browser, OS, viewport, country and referrer
dimensions
for known metric families; current reports obtain browser mixes from sessions.
It preserves photo/gallery identities, routes, media/cache breakdowns, traffic
segments, counts, sums and extrema. Unknown metric families retain all
dimensions.
A durable `telemetry_daily_compact_after` cursor compacts historical daily data
one date per transaction, including dates whose hourly source has expired.
Existing maintenance day/time budgets bound admission; one SQL statement may
outlast the PHP admission deadline. A failed date never advances its cursor.
Archival replaces complete daily windows transactionally, preventing stale
legacy
keys from duplicating totals on refresh. Compaction uses connection-private
InnoDB temporary storage and does not change the hourly archival checkpoint.

The latest provisional refresh records its source signature after the daily
transaction commits. Each accepted hourly observation increases the signature's
sample or event count. Repeated slices can reuse an unchanged daily result.
Additional hourly writes require another refresh. An interruption before the
signature update can repeat an atomic replacement safely. Archival advances
its checkpoint only after the stable daily result is durable.

Logical deletion makes InnoDB pages reusable; it does not promise an immediate
reduction in the hosting provider's allocated-size estimate. Physical database
optimization remains an explicit administrator operation. Production savings and
lock duration must be measured after deployment; no fixed saving is guaranteed.

### Telemetry storage diagnostics

The authenticated telemetry export may query `information_schema.tables` for the
six telemetry data tables and combine those sizes with exact row counts,
oldest/newest timestamps, seven-day growth, counts beyond configured retention,
and bounded hourly metric dimension cardinality. The export includes event-name
and source groups, archival and compaction checkpoints, the last maintenance
outcome, and the engine's reusable tablespace estimate. Shared tablespaces may
report the same free space for more than one table. The export also records
request-local
SQL execution timings for fixed report query families and may run sanitized
`EXPLAIN`
probes for a fixed source-owned subset of representative report queries. Timing
and
optimizer-plan evidence is never persisted to telemetry storage and never
includes
SQL text, bound values, result payloads, or raw database errors. The runtime
snapshot
is captured before EXPLAIN probes so diagnostic overhead does not contaminate
the
reported query timings. A completed-day rollup consistency probe separately
compares
`sample_count`, `event_count`, and `value_sum` per metric between hourly and
daily
storage while excluding the current partial day. Missing or mismatched daily
data is
reported explicitly and blocks any future long-window source switch. This is
read-only operator evidence for index/retention decisions. It is not a migration
and
must not automatically change table structure or retention policy.

## Maps, SimBrief and Navigation Data

### `gallery_flight_maps`

Stores resolved route data for a gallery flight map.

| Column | Meaning |
| --- | --- |
| `gallery_id` | Primary key and gallery relation. |
| `map_source_type` | Currently `flight_path`. |
| `route_text` | Original route text or parsed route source. |
| `resolved_points_json` | Resolved route points. |
| `unresolved_points_json` | Waypoints that could not be resolved. |
| `point_count` | Number of resolved points. |
| `resolved_at` | Last route resolution time. |
| `created_at`, `updated_at` | Audit timestamps. |

Background editor navigation-data checks can complete unresolved saved manual
routes using the existing columns. The model updates only when the captured
source type, route text, resolved/unresolved point JSON, and `updated_at` still
match, so a newer edit or deletion survives. Completion preserves captured
coordinates and SimBrief OFP geometry; writes require verified flight-map
schema. This workflow adds no schema migration or storage field.

### `flight_map_nav_points`

Local navigation point table.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `ident` | Waypoint/NAVAID/airport identifier. |
| `kind` | Point type, default `waypoint`. |
| `region` | Optional region. |
| `latitude`, `longitude` | Coordinates. |
| `source` | Dataset source. |
| `cycle` | AIRAC or data cycle. |
| `created_at`, `updated_at` | Audit timestamps. |

Unique key: `(ident, kind, region)`.

### `navigation_data_cache`

Caches provider or local lookup results.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `cache_key` | Unique cache key. |
| `ident` | Requested identifier. |
| `kind` | Point type. |
| `source` | Source/provider. |
| `cycle` | Dataset cycle. |
| `payload_json` | Cached lookup payload. |
| `expires_at` | Optional expiration. |
| `created_at`, `updated_at` | Audit timestamps. |

### `navigation_data_accounts`

Stores linked navigation provider credentials.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `user_id` | Owning admin user. |
| `provider` | Provider name, default `navigraph`. |
| `access_token_cipher`, `refresh_token_cipher`, `id_token_cipher` | Encrypted token values. |
| `token_expires_at` | Token expiry as Unix-style integer. |
| `scope_text` | OAuth scope text. |
| `claims_json` | Identity claims. |
| `subscription_json` | Subscription or package details. |
| `package_cycle`, `package_status`, `package_format` | Provider package metadata. |
| `package_checked_at` | Last subscription/package check. |
| `connected_at`, `updated_at` | Audit timestamps. |

## AI Metadata Tables

### `image_ai_metadata`

Stores generated image analysis metadata.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `image_id` | Source image. |
| `model_name`, `model_version` | Generator identity. |
| `source_checksum_sha256`, `source_file_size`, `source_modified_at` | Source freshness tuple. |
| `metadata_json` | Structured metadata. |
| `searchable_text` | Text included in public/admin search. |
| `generated_at` | Generation timestamp. |
| `created_at`, `updated_at` | Audit timestamps. |

Unique key: `(image_id, model_name, model_version)`.

### `image_ai_analysis_jobs`

Queue table for image analysis workers.

| Column | Meaning |
| --- | --- |
| `id` | Primary key. |
| `gallery_id`, `image_id` | Target gallery and image. |
| `job_key` | Unique idempotency key. |
| `model_name`, `model_version` | Requested generator. |
| source freshness fields | Detect whether metadata is stale. |
| `state` | `queued`, `claimed`, `succeeded`, `failed`, or `cancelled`. |
| `claim_owner`, `claim_token_hash`, `claim_expires_at` | Worker lease. |
| `claimed_at`, `heartbeat_at` | Worker progress timestamps. |
| `progress_percent`, `progress_message` | User-visible progress. |
| `attempt_count` | Retry count. |
| `available_at` | Earliest retry time. |
| `completed_at` | Completion timestamp. |
| `last_error` | Last failure. |
| `created_at`, `updated_at` | Audit timestamps. |

### `image_ai_claim_attempts`

Stores the authenticated outcome for one restart-safe AI queue claim. The
unique `attempt_hash` makes repeated admission for the same attempt idempotent,
including an empty queue response. The InnoDB transaction commits the claim
and its attempt record together.

| Column | Meaning |
| --- | --- |
| `id`, `attempt_hash` | Internal row ID and unique SHA-256 of the opaque client attempt. |
| `upload_token_id`, `gallery_id` | Exact API credential and gallery scope. |
| `worker_id`, `model_name`, `model_version`, `lease_seconds` | Original normalized worker, model and requested lease. |
| `job_id`, `claim_token_hash` | Assigned job and hash of its scoped bearer. Empty attempts have no job. |
| `state`, `retain_until` | Transactional state and bounded resolution horizon. The worker can observe expiry through its exact claim. |
| `created_at`, `updated_at` | Creation and last change timestamps. |

The original API key and claim bearer stay out of the table. Recovery also
requires current API-key authentication and matching stored scope. Pruning
follows admission and lease bounds. Its per-key admission floor keeps a retired
attempt fenced through a backward server clock change. The old queue schema
remains supported when this additive migration is absent.
Recovery against a revoked key is refused under its existing token lock.
Revocation relies only on the token record. Expired attempt rows for a key
without recent traffic may remain until its next eligible request or deletion;
deleting the key cascades both recovery tables.

### `image_ai_claim_recovery_clocks`

One row per upload credential preserves the earliest admissible attempt epoch.
Claim and status admission serialize on this credential's row. Advancing its
`floor_epoch` and pruning old attempts preserves the expiry decision after
those attempt rows are gone. The `updated_at` timestamp records the last
advance. Deleting the associated upload credential deletes its clock row.

## OpenAI User Settings

### `user_openai_text_settings`

Stores per-user OpenAI API configuration.

| Column | Meaning |
| --- | --- |
| `user_id` | Primary key and user relation. |
| `enabled` | Whether OpenAI assist is enabled. |
| `api_key_cipher` | Encrypted API key. |
| `api_key_hint` | Short display hint. |
| `model` | Selected model. |
| `allow_image_input` | Whether image input may be sent to OpenAI. |
| `created_at`, `updated_at` | Audit timestamps. |

## Administrator Database Audit and Cleanup Policy

The Admin database-maintenance inspection dynamically audits every table in the
active schema. The source registry is [`database_maintenance_table_policies()` and `database_maintenance_cleanup_rules()`](app/services/database_maintenance.php). The tables below summarize explicit admission and key protection. Additional tables discovered at runtime are `unknown/unclassified` and protected until an explicit ownership and deletion policy exists. A high row count, old timestamp,
NULL value, or large allocation is never sufficient evidence for deletion.

The structured audit is cached at
`cache/admin-database-maintenance-report.json`. It includes table and column
metadata, keys, foreign keys, migration history references, broad code
references, separately scoped production/test SQL references, cleanup
candidates, reasons, confidence, and table-specific policies. Obsolete-column
confidence is based on same-statement production SQL evidence, not a
repository-wide word match.

Use the defaults below for every listed table:

- Physical optimization is manual and separate from logical cleanup.
- Cleanup is disabled unless the mode is **automatic**. Only listed,
  high-confidence predicates admit automatic removal. No generic orphan
  or age rule applies where the cell is empty.
- Duplicate handling is report-only unless a deterministic identity/rule
  is listed. An identity by itself does not authorize removal.

| Automatic table | Sole admitted orphan or retention predicate | Identity / protection |
| --- | --- | --- |
| `gallery_tags`, `image_tags` | Missing gallery/image or tag parent | Composite link key |
| `image_votes`, `picture_game_votes` | Missing image for image vote, missing gallery or referenced image for pair vote | Existing user/visitor vote key or gallery/voter/image-pair key |
| `zip_archives` | Gallery-scoped row with missing gallery | Content signature lookup; no age purge or ZIP file deletion |
| `gallery_upload_tokens` | Missing gallery | Unique token hash; revoked credentials preserved outside separate credential policy |
| `gallery_flight_maps` | Missing gallery | Gallery primary key |
| `image_ai_metadata` | Missing image or deterministic duplicate | Image/model/version identity, keep lowest ID; no age purge |
| `image_ai_analysis_jobs` | Missing gallery or image | Unique job key; completed jobs have no generic age purge |
| `image_thumbnail_variants` | Missing image or deterministic duplicate | Metadata only, image/size/format identity, keep lowest ID; report unsupported sizes/formats |
| `navigation_data_accounts` | Missing user | User/provider identity; expiry does not remove account |
| `navigation_data_cache` | Explicitly elapsed expiry or deterministic duplicate | Unique cache key, keep lowest ID |
| `admin_remember_tokens` | Missing user, expired or explicitly revoked | Unique selector |
| `password_reset_tokens` | Missing user, expired or used | Unique selector |
| `auth_rate_limits` | Generic cleanup: last attempt older than 24 hours and no live lock | Bucket/subject-hash identity |
| `mobile_webdav_upload_tokens` | Missing user or gallery | Unique path token; preserve disabled credentials |
| `user_google_accounts` | Missing user | Separate uniqueness of user ID and Google subject |
| `user_openai_text_settings` | Missing user | One row per user |

Protected content and state:

- Keep galleries, images, taxonomy (including unused tags), Admin accounts and workflow ledger decisions. The duplicate detector and FK cascades own ledger removal; there is no generic duplicate rule for ledger rows.
- Preserve imported `flight_map_nav_points` under navigation refresh. Keep `maintenance_jobs` as Maintenance Center history and preserve unknown/compatibility `app_settings` unless a dedicated migration proves removal.
- Attachment owners reconcile `gallery_attachment_usage_state` and `gallery_attachment_usage_items`. Generic maintenance cannot discard dirty generations. Originals and sidecars remain authoritative, and gallery deletion cascades.
- Preserve `admin_logs`, immutable `database_maintenance_audit_log`, `telemetry_settings`, `telemetry_job_runs`, current `schema_migrations` and legacy `migrations`. Admin log retention requires separate explicit policy.
- Retention for `telemetry_sessions`, `telemetry_events`, `telemetry_hourly_metrics`, `telemetry_daily_metrics` and `telemetry_db_query_metrics` belongs to [telemetry maintenance](docs/TELEMETRY_0105_REPAIR.md#independent-retention-and-archival).

### Cleanup confidence and execution

Only `high` confidence rules enter the generic cleanup runner. Current
categories are proven parent orphans, deterministic logical duplicates with the
lowest numeric ID retained, and temporary/authentication state whose real expiry
columns or application retention logic declare it expired. Every action supports
dry-run, explicit Admin confirmation, bounded batches, persisted resumable
state, idempotent retry, before/after accounting, and a visible failure state.

Each live batch first selects a deterministic primary-key identity set, then
deletes exactly that bounded set inside a transaction. Before commit, the same
transaction writes the operation ID, rule, table, reason, identifier columns,
every removed row identity, and deleted count to
`database_maintenance_audit_log`. An audit insertion failure or identifier-count
mismatch rolls back the deletion. The general `admin_logs` entry is secondary
and is not relied upon for audit integrity.

The workflow does not delete filesystem media, thumbnails, ZIP files, galleries,
images, accounts, audit history, telemetry, migration history, imported
navigation datasets, or unknown tables. Audit-log and telemetry retention remain
separate policies and controls.

### Thumbnail metadata special handling

`image_thumbnail_variants` stores metadata only. It does not store thumbnail
image bytes. Inspection groups rows by `size_px`, `format`, and `status`,
compares sizes with `thumbnail_sizes()`, accepts the production formats `jpg`
and `webp`, reports unsupported combinations, and never deletes unsupported
variants automatically. Generic cleanup may remove only rows with a proven
missing `images` parent and deterministic duplicate logical rows keyed by
`(image_id, size_px, format)`. Physical table optimization is separate from
logical row cleanup.

The only repository-proven obsolete schema objects are the legacy pre-compaction
columns `gallery_id`, `thumbnail_rel_path`, `source_width`, `source_height`,
`source_mime_type`, `source_file_size`, `source_modified_at`,
`source_checksum_sha256`, `source_exif_orientation`, and `source_exif_json`,
plus `image_thumbnail_variants_gallery_index` and
`image_thumbnail_variants_gallery_id_foreign`. The 2026-07-25 repair migration
copies source geometry and orientation to `images` first, checks every object,
drops only objects still present, validates the compact result, and creates the
transactional cleanup audit table when absent. Historical migrations are
unchanged.

### Statistics and physical storage

`ANALYZE TABLE` is a selected-table action that refreshes optimizer statistics.
It does not reclaim table files. `OPTIMIZE TABLE` is a different selected-table
action with a separate `OPTIMIZE` confirmation. Before that confirmation, the
Admin workflow can generate a selected-table dry-run plan showing operation
type, allocated bytes, reclaimable-byte estimate, engine, and warnings without
executing any table statement. It may lock or rebuild tables and may be
expensive on shared hosting. `information_schema.DATA_FREE` is an engine
estimate, not a guaranteed number of bytes that the hosting filesystem will
return. Inspection and logical cleanup never invoke `OPTIMIZE TABLE`. Schema
repair also has a fresh, non-mutating dry-run that reports the pending migration
and exact legacy objects before any DDL is applied.

## Maintenance Center Job State

### `maintenance_jobs`

Maintenance Center analysis checks the migration ledger without creating it.
`pending_migrations_exist()` treats a missing `schema_migrations` table or
inspection failure as pending work; only `run_migrations()` /
`run_migrations_bounded()` create migration storage. This release adds no schema
migration.

`maintenance_jobs` stores the bounded durable state for the browser-driven Admin
Maintenance Center. It intentionally uses one job row with bounded plan/state
JSON instead of a high-cardinality per-step ledger.

Important columns:

- `actor_id`: administrator that owns the review/execution surface.
- `status`: explicit state-machine value such as `analyzing`, `ready`,
  `running`, `paused`, `completed`, `failed`, or `cancelled`.
- `phase`: current analysis/execution task identifier.
- `plan_json`, `plan_hash`: immutable reviewed plan and its SHA-256 binding.
- `state_json`: bounded task checkpoints, activity, warnings, execution metrics,
  and final verification report.
- `app_version`, `schema_revision`, `registry_revision`: stale-plan protection
  inputs.
- `progress_done`, `progress_total`, `progress_percent`: server-authoritative
  weighted progress.
- `cancel_requested`: cooperative cancellation flag checked before the next
  bounded operation.
- `lock_key`: nullable durable central mutation claim. The unique index permits
  many historical rows with `NULL` while allowing at most one active `central`
  owner.
- `error_category`, `error_message`: bounded operator-safe failure evidence
  without raw SQL, credentials, paths, or traces.

The application acquires a short-lived MySQL advisory lock only while advancing
one specific job request. That lock is not the durable ownership mechanism.
Running and paused jobs retain the unique `central` claim across browser reloads
and disconnected requests. Automatic site maintenance checks that claim before
mutation and yields when it is present.

Normal Maintenance Center retention removes old terminal rows in bounded
batches. The table is registered as known Maintenance/system state in
database-maintenance policy: generic logical cleanup does not infer ownership,
while manual/central physical maintenance still passes through the ordinary
protected-table eligibility checks.

## Data Integrity Rules

1. `galleries.folder_path_hash` identifies a folder uniquely.
2. `images.gallery_id + images.relative_path_hash` identifies an image uniquely
   inside a gallery.
3. Deleting a gallery cascades images, gallery tags, ZIP archive rows, upload
   tokens, flight maps and AI jobs.
4. Deleting an image cascades image tags, votes, picture-game references and AI
   metadata/jobs.
5. Deleting a user sets some historical references to null but cascades private
   account token/config rows.
6. Mutable runtime options belong in `app_settings`, not in `config.php`.
7. New schema changes should be added through new migrations only.
8. Legacy compatibility code may still contain `db_table_exists()` or
   `db_column_exists()` guards where a boolean fallback is explicitly harmless.
   These helpers return `false` after inspection errors and therefore must never
   authorize security, authentication, destructive/ingestion, or
   optional-feature writes. Security/authentication callers use explicit
   three-state access policy, destructive/ingestion callers use
   `app/services/mutation_schema_policy.php`, and converted optional
   presentation/reporting callers use
   `app/services/presentation_schema_policy.php`. New schema-sensitive code must
   choose the appropriate structured policy instead of adding another ambiguous
   existence guard.

## Common Query Patterns

### Public gallery listing

Uses `galleries` filtered by parent, visibility, access listing and sort order.
Related services include `gallery_lookup.php`, `gallery_display.php` and
`pagination.php`.

### Gallery detail page

Loads one gallery by clean path or slug, then loads child galleries, image rows,
tags, thumbnail metadata, vote state, manual date range and optional
map/lightbox data.

### Public search

Searches gallery titles/descriptions/tags and image
titles/descriptions/filenames/tags/searchable AI metadata depending on context
and settings.

### Sitemap

Uses public gallery and image rows plus derived filesystem timestamps. Current
sitemap freshness logic is in `app/services/public_paths.php`.

### Thumbnail maintenance

Uses `images` and filesystem-derived thumbnail inventory. Thumbnail files are
derived artifacts and should be regenerated rather than treated as source truth.

## Smart Galleries and editorial ratings

Migration `202608140001_smart_galleries.php` adds `smart_galleries` and nullable
`images.editorial_rating`. Definitions contain title, unique slug, description,
versioned `rules_json`, rule version, enabled/public state, allowlisted sorting,
and timestamps. No image membership is duplicated. The public index covers
`(enabled, visibility, title)`; the rating lookup index covers
`(editorial_rating, gallery_id, visibility)`.

Rule version 1 contains `version` and `root`. Nodes are boolean groups (`AND`,
`OR`, or single-child `NOT`) or conditions containing an allowlisted
field/operator/value. The maximum depth is five and maximum condition count
is 50. Missing stable references and malformed/unknown versions fail safely.

Migration `202608140002_smart_gallery_placement.php` introduces the `unlisted`,
`root`, and `gallery` listing modes. Migration
`202608140003_smart_gallery_multiple_placements.php` adds the
`smart_gallery_placements` junction table and migrates existing single-parent
assignments. Each `(smart_gallery_id, gallery_id)` pair is unique; deleting
either record removes its junction rows through foreign-key cascades. A
gallery-mode Smart Gallery may be attached beneath any number of physical
galleries.

Migration `202608170001_smart_gallery_presentation.php` adds nullable
`smart_galleries.presentation_json MEDIUMTEXT`. The JSON document is versioned
separately from `rules_json`; version 1 stores only Smart Gallery presentation
overrides. Supported normalized keys are `grid_columns`, `grid_rows`,
`pagination_enabled`, `thumbnail_min_size`, `thumbnail_max_size`,
`thumbnail_rendering_mode`, `card_layout`, `metadata_visible`,
`lightbox_enabled`, `lightbox_browsing_mode`, `slideshow_enabled`,
`music_enabled`, `download_enabled`, and `voting_enabled`. Missing, malformed,
unknown-version, or invalid values are treated as absent so current Theme/site
defaults remain authoritative. An override-free document is stored as
`{"version":1}`.

Smart Gallery music adds no SQL table or source-membership copy. The existing
version-1 presentation JSON accepts `music_enabled` as an independent boolean
override (absent means false). Physical sidecar indexes retain original tracks,
visibility and download permission; the music model maps missing `hidden` to
false and missing `downloadable` to false without rewriting existing records.
The public source union is derived from canonical grouped photo membership and
visitor access, not persisted into Smart rows.


Migration `202608170002_smart_gallery_attachment_ordering.php` extends the
canonical `smart_gallery_placements` junction rather than adding a parallel
relationship table. `placement ENUM('top','bottom') NOT NULL DEFAULT 'bottom'`
preserves the previous below-content behavior for every existing row.
`placement_order INT NOT NULL DEFAULT 0` stores per-parent order, and the
`(gallery_id, placement, placement_order, smart_gallery_id)` index supports
deterministic grouped reads. The existing composite primary key
`(smart_gallery_id, gallery_id)` continues to prevent duplicate attachment
instances under one physical parent while allowing the same Smart Gallery under
multiple parents.

The new placement/order columns are a mutation boundary. Read paths can safely
treat a pre-migration junction row as `bottom`/`0`, but Admin attachment
replacement or placement/order updates require the structured mutation-schema
capability to be conclusively available before deleting or inserting any
relationship row. Unknown or missing schema therefore cannot cause a partial
attachment rewrite.

`presentation_json` is intentionally nullable and is not included in the base
Smart Gallery schema-readiness requirement. This preserves read/write
compatibility while the additive migration is pending during an update. Once the
column exists, saves and duplicates persist it. Public behavior remains safe
before the column exists because effective presentation falls back to Theme/site
defaults.

Smart Gallery result membership remains derived at query time. No new
membership, lightbox-manifest, or download-manifest table is introduced. Counts,
paged rows, lazy lightbox windows, and downloads use the same compiled
rule/access query and stable image-id tie breaker.

## Migration Authoring Guidelines

For numeric or Boolean placeholders compared with SQL literals, use
`bindValue(..., PDO::PARAM_INT)` where required and preserve the strict real-driver
fixture. `execute(array)` may bind integers as strings; SQLite distinguishes
a string bind from a numeric literal even when MySQL/MariaDB coerces it.

Use this pattern for future migration files:

```php
<?php

declare(strict_types=1);

return [
    "ALTER TABLE galleries ADD COLUMN example_flag TINYINT(1) NOT NULL DEFAULT 0 AFTER updated_at",
    "ALTER TABLE galleries ADD KEY galleries_example_flag_index (example_flag)",
];
```

Rules:

1. New migration filenames must start with a timestamp, for example
   `202606040001_mobile_webdav_upload_tokens.php`.
2. Do not edit old migrations unless fixing a syntax error before release.
3. Keep statements independent when possible.
4. Include indexes in the same migration when the new query pattern needs them.
5. Manual gallery date ranges use `gallery_date` plus nullable
   `gallery_date_end`; do not replace the start column because older installs
   and sidecars depend on it. EXIF suggestions only read `images.exif_taken_at`
   and then persist approved values back to these gallery date columns through
   the shared `gallery_date_save_range()` writer. Date-range labels must use an
   en dash (`–`) when rendered for visitors, editor suggestions or admin review.
6. Do not insert environment-specific data.
7. For sensitive values, store hashes or encrypted ciphers, never raw tokens.

## Phase 1.0 Viewer Account HTTP Use

Reuse [the Viewer foundation tables](#viewer-identity-and-security-foundation-tables) without additional DDL. [Reachable account HTTP](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-10-reachable-http-boundary) exposes Admin invitation metadata/staging status without hashes. Invitation creation conservatively checks durable capacity without admitting an account. Keep scanner-safe verification before short-lived activation authority, existing PHP-mail/SMTP after mail-abuse admission, and the plaintext remember verifier only in the dedicated cookie. Use `viewer_registration_activate_verified()` and its locked recount.

## Phase 1.1 Viewer Favourites Use

Reuse `viewer_favourites` from `202608180001_viewer_security_foundations.php`. Under the account lock verify active security version, count and enforce `max_viewer_favourites_per_account`. Composite uniqueness backstops races. Remove only the current Viewer reference. Store no permission snapshot, password, share token, visibility or media URL; resolve current source access before rendering. See [Favourites](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-11-reachable-favourites-boundary).

## Phase 1.2 Viewer Account Lifecycle HTTP Use

Reuse `202608180004_viewer_account_lifecycle_foundations.php` without new DDL. The [transactional Viewer lifecycle](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-07-final-lifecycle-and-content-authorization-boundary) owns password/version rotation, read-only email inspection and serialized confirmation, and account deletion. On confirmation, update durable and normalized email, increment version, consume the eligible request and cancel competitors atomically. Replay or stale confirmation cannot change email again. `viewer_account_delete()` revokes applicable shares, records a bounded event and deletes Viewer-owned state, preserving galleries, images, Smart Galleries, gallery share links and Admin authority.

## Phase 2.0 Private Viewer Collections Use

Reuse existing collection/item tables without new DDL. Scope every lookup/mutation by authoritative `viewer_collections.viewer_account_id`. Lock account to enforce `max_viewer_collections_per_account`; lock owned collection to enforce `max_viewer_items_per_collection`, assign bounded positions and normalize reorder atomically. Keep composite uniqueness and one-way cascades. Store canonical image references/order only, without cached access or media credentials. A retained reference after access loss discloses no protected metadata. The [private collection boundary](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-20-reachable-private-collection-boundary) does not expose description or shared authority.

## Phase 2.5 Admin Viewer Security Controls

- Scheduled cleanup deletes eligible expired rows before recount under the corresponding capacity or limiter lock. Preserve timestamps for unchanged counters and atomic singleton bootstrap.
- Suspend/restore locks the Viewer row, rotates security version, revokes sessions/remember/shares created by the Viewer, invalidates resets and durable verification, and cancels pending email changes. Restore cannot resurrect revoked authority or clear a temporary-password obligation.
- Sign out everywhere revokes sessions, remember and reset authority via a version bump. Preserve lifecycle, password/hash flag, collections, items, favourites and share capabilities. Apply schema checks independently of the Viewer frontend switch. Preserve canonical media and Admin state. See [Admin security controls](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-25-administrator-viewer-account-security-controls).

## Phase 3.0 Collection Share Storage Use

Reuse `viewer_collection_share_tokens` and its collection/state, creator/state and expiry indexes. Lock account, owned collection and unrevoked shares in one transaction. Revoke prior unrevoked rows, then store one unique hash with 30-day expiry. Never persist plaintext/URL/display copies, title or source authorization. `last_used_at` is best-effort exchange telemetry. Revocation does not delete content. Suspension revokes created shares, restore never clears revocation, and sign-out-everywhere leaves shares alone. Inspect share readiness separately from `viewer_collections_schema_status()`; refusal affects sharing only. See [unlisted read-only sharing](docs/VIEWER_SECURITY_FOUNDATIONS.md#phase-30-unlisted-read-only-collection-sharing).

## Cooperative galleries foundations

Migration `202609270001_cooperative_galleries_foundations.php` adds
`cooperative_identity` (singleton installation identity), `cooperative_albums`
(opaque identities referencing local galleries), `cooperative_peers` (separate
hashed inbound/encrypted outbound credentials and pairing state), and
`cooperative_groups` (bounded JSON aggregate plus optimistic storage revision).
These tables are separate from ordinary API keys. Album mappings cascade on
gallery
deletion; an ID reused by a new gallery receives a different public identity.
Missing/unknown schema refuses authority operations; revocation has a narrower
verified dependency set. See
[integration details](docs/COOPERATIVE_GALLERIES.md).

Migration `202609270002_cooperative_pairing.php` adds `cooperative_pairings`,
with a
stable numeric ID, unique public invitation ID, unique peer ID,
role/state/revision,
Unix-second expiry, hashed bootstrap authority, context-bound encrypted recovery
payload,
attempt/backoff/error metadata and UTC update timestamp. No plaintext key is
stored.
Local transactions lock pairing before peer; delivery runs after commit. Fresh
pairing
replaces a revoked lifecycle with a new invitation while retaining its numeric
ID and
increasing revisions. Minimal local revocation depends only on verified
invitation mapping
and peer identity/state/revision/inbound hash, not recovery ciphertext
availability.


## Gallery title-picture selection storage

Migration `202610140002_gallery_cover_image_ids.php` adds nullable
`galleries.cover_image_ids` for ordered direct-photo selection. `NULL` means the
gallery has not opted into the new composition mode and preserves its historical
`cover_image_id`/child-gallery behavior. JSON `[]` records an explicit Automatic
choice. A nonempty JSON list records up to four owned direct-photo IDs in
selection order. The first selected ID is mirrored to `cover_image_id` for
existing readers and foreign-key behavior. No second cover table is introduced.

Selection writes require conclusive schema readiness before updating either
column. The gallery editor writer lease serializes changes; direct ownership is
rechecked while the lease is held, and a missing, moved, nested, or foreign
photo aborts the whole write. Gallery sidecars additionally store selected
gallery-relative filenames so ZIP import can remap them after image IDs are
rebuilt. See [the selection contract](docs/TITLE_PICTURE_SELECTION.md) for
public access filtering and mode behavior.

## Physical-gallery photo-card format storage

Photo preview formats use the existing `app_settings` table, with the stable
key `gallery_photo_card_ratio.<physical-gallery-id>`. Values are `default`,
`16:9`, `21:9`, `4:3`, `1:1`, `4:5` and `9:16`; there is no new schema column.
Absent/invalid stored values retain historic responsive crops. Explicit invalid
editor values are rejected before an edit lease or target mutation. Omitted
fields preserve saved state. gallery.json and Trash metadata carry
`photo_card_ratio`; legacy metadata defaults safely and subtree deletion removes
the old ID's setting before recovery writes the restored ID's value.

## Gallery-card orientation compatibility

The semantics migration delegates persistence to
`app/models/gallery_description_layout_migration.php` and orchestration to
`app/services/gallery_description_layout_compatibility.php`. Required
`app_settings`, `galleries` (including revisions), Smart Gallery JSON and Trash
snapshots are read before filesystem mutation; stored documents and sidecars are
preflighted before replacement. Required storage failure refuses conversion
rather than being treated as optional absence.

Established installations swap explicit historical orientations and retain the
old effective global default if none was saved. Nullable overrides remain
inherited; fresh installs keep the corrected vertical default. The transactional
`gallery_description_layout_semantics_version=2` checkpoint and independent
document `description_layout_semantics_version` markers prevent double
conversion on retry. Converted gallery values advance edit revisions and public
content revision.

Feature plans reuse existing feature/revision columns and locked snapshots; no
plan table is created. Password quick access changes only existing password
hash/access mode after verified schema/revision checks.
`admin_legacy_upload_navigation_enabled` uses `app_settings`, default `0`.
Uploads and mobile connections retain their original storage and distinct
issuance/revocation policy.

## Automatic cache preference lifecycle

Migration `202610140001_automatic_cache_cleanup.php` inserts
`feature_flag.automatic_cache_cleanup.enabled=1` into existing `app_settings`
only when absent. It runs through ordinary installation/update migrations and
leaves explicit ON/OFF unchanged on replay. No new table, duplicate domain
switch
or cron registration is introduced. The canonical capability declares fresh ON;
the existing fresh-default seeder preserves explicit preferences. The installer
fixture checks installation ON, missing-preference upgrade ON and replay after
explicit OFF against its own disposable database.

Rolling WinApp authentication extends the live access deadline by 24 hours and
both refresh-family deadlines by seven days in the same existing locked
transaction. It never revives an expired or revoked grant. Valid use of a
contextual Watcher key extends that exact generation by one day; a stale key
cannot replace or renew the current generation. No schema change is required.
