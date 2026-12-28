# General gallery PDF documents

**Admin → Features → Gallery PDF documents** owns originals, tables/viewers/downloads and browser conversion independently of music. Fresh installations and upgrades without a value default ON; preserve explicit OFF. OFF rejects stale, OFP and prepared-page actions before target work and denies dedicated/legacy delivery. Retain originals, indexes, markers and preferences, indexed page photos and incomplete-child publication guards. SimBrief metadata/routes may update without fetching PDF or erasing an earlier original's reference. OFF omits only its own Upload media section; mixed entry and admitted types remain available. Neither disabled PDF nor disabled music is advertised in the picker or admitted by its protected attachment owner.

**Derived public counts.** Right-align nonzero compact PDF/music icons below photo count on cards, tightly stacked. The action bar puts them immediately left of enabled photo count. Deduplicate recorded SHA-256 across the visible gallery/subgalleries; enforce visibility, hidden, access and feature gates. Missing/unknown/dirty snapshot omits the badge; no original reads/hashing at render. [Request scheduler](REQUEST_SCHEDULER.md) owns one-time no-receipt bootstrap after successful Home/Gallery/Smart HTML GET. At most 25 galleries per authenticated configured-origin `site_maintenance_cron` worker; durable cursor retries after lease or busy delay and completes only a full failure-free pass. Keep separate explicit Maintenance Center reconciliation for legacy/out-of-band changes and supported writes' normal projection maintenance.

**Editor and public cards.** Upload files accepts mixed photos/PDF/audio. PDF owns table, replacement/deletion, conversion and historic OFP panel independently of shared gallery settings; API keeps automation and legacy Documents and Images URLs route to Upload media with their original subsection. Upload attaches originals; Advanced conversion is unchecked by default. Display one row per authorized PDF with title, original bytes, actual metadata-only page count and text-sized actions. Title/eye share protected viewer; download keeps original filename. Use one exact-version sequential PDF.js queue with no rasterization. Display ellipsis pending and em dash for unknown; one unreadable member makes the combined page count unknown. Keep translucent summary with file count/original bytes/total pages including OFP.

- Wrap cards beside each other where actual available width permits, then stack and move under description without JS. Left-align when no description. Text/documents span panel inner width below title/actions; right-align table with padding and keep one-line icons. Use ellipsis with full tooltip.
- Collapsed state shows launcher/count; overlay fits visual viewport and has an independent 12rem scrolling body. Expansion belongs below chosen row in that body. Keep fixed-layout bounded control table so controls cannot widen the description row; use local horizontal scroll on narrow screens. Preserve tags, breadcrumbs, dates and other controls.
- Dismiss via Escape, close, launcher or outside click. Native details preserves bounded inline list when JS or Popover API is absent. Reduced motion disables animation. Keep forms' original gallery owner, applet open state and list scroll across in-place replacement. Deleting final PDF preserves music disclosure; see [shared applet ownership](GALLERY_MUSIC.md).

For child-target restart versus exact replay, use the
[source-owned recovery rules below](#conversion-recovery-and-publication).

Administrators can expand PNG conversion controls, hide/show a document, or
confirm deletion directly from the table. All enhanced actions update in place.
Hidden documents remain visible to administrators but are denied to other
visitors
through both the table and protected viewer/download URLs, including share
access
and anonymous administrator preview. Manual records persist `hidden` in the
gallery-local index; the same index envelope stores `ofp_hidden` for the legacy
SimBrief attachment. Older indexes omit these fields and remain visible by
default.
Manual replacement preserves visibility, and index mutations preserve the OFP
flag.
An invalid visibility index is treated as hidden rather than exposing an OFP.
Confirmed deletion removes only the original PDF and its PDF metadata; generated
images and galleries remain. OFP deletion preserves its flight-plan JSON and
non-PDF manifest fields. A failed deletion rollback retains the denied backup
for recovery if it cannot restore the original path.

General PDF documents belong to a physical gallery independently of SimBrief.
The gallery editor stores each original PDF and its metadata in a lightweight
gallery-local index. The index records a stable opaque document ID, byte size,
SHA-256 digest, original filename, display title, provenance, and
creation/update
timestamps. The original bytes remain available for viewing and download; page
conversion creates PNGs and never replaces the source PDF.

Public document presentation loads through its reviewed runtime module only when
an OFP or manual document index exists. The publication guard loads for reserved
PDF child paths; ordinary photo galleries do not load the conversion lifecycle.
Isolated CLI consumers retain a direct include fallback for that access guard.
PDF delivery, presentation and its publication guard share the existing
attachment
runtime owner. Historical `media&ofp=1` URLs load it before dispatch; ordinary
photo
requests do not load document storage. Authenticated conversion controls reuse
the
existing Admin uploads owner rather than adding a parallel upload module.

The existing-gallery **Upload photos** chooser and drop queue also accept PDF
originals. PDFs show a document tile rather than an unsupported-image warning.
By default, selecting a PDF in either picker only attaches the original
document:
it does not start rendering, create a child gallery or append any page images.
The collapsed **Advanced** disclosure contains an unchecked **Also convert PDF
pages to PNG** option, private child/append destinations and DPI choices.
Opening Advanced or changing a destination alone does not enable conversion.
Mixed selections upload ordinary photos first, then attach PDFs sequentially.
Only an explicitly enabled conversion renders pages; appended PNG pages
therefore
follow the final uploaded photo. A retry retains the original conversion choice.
Originals remain gallery documents. The panel stays open through attachment,
page upload and final registration. Acknowledged stages are retained for retry;
an uncertain attachment response requires review rather than a blind duplicate.
Each rendered page has a unique worker item ID, so thumbnail ZIP paths cannot
collide across pages. The server continues rejecting duplicate archive paths.
PDF batch validation uses the shared `Gallery\Core\normalize_relative_path`
helper when resolving original ZIP entries; the PDF service imports that Core
function explicitly rather than looking for a service-local normalizer.

Failures in attachment, begin, finalize and cancel are logged under
`gallery.pdf_operation_failed` with the action and gallery/document coordinates.
This covers lifecycle failures before any `gallery.browser_upload_failed` event
can exist. Diagnostic records exclude transport tokens and document bytes.
Responses use the originating PDF form's language without changing language
preferences.

The existing protected, same-origin PDF delivery route accepts the gallery ID
and document ID. Authorization follows the selected gallery's normal visitor
policy, including visibility, password, share-token, and NSFW requirements.
Unauthorized, missing, and invalid documents use the opaque media response.
Legacy SimBrief OFP URLs continue resolving the original OFP through the OFP
manifest and are independent from the general-document index.

An administrator can render a locally stored document in the browser with the
vendored PDF.js runtime. The browser renders pages sequentially to PNG and sends
them through the existing bounded, resumable ZIP upload pipeline. That pipeline
owns upload progress, batch acknowledgments, retry/resume state, and
cancellation.
The configured resolution applies to new conversions: 150 DPI by default, with
96, 150, 200, 300, 600, 1200, and 2400 DPI choices. There is no product
page-count cap. A page above the conservative 16,384-pixel edge or
32-million-pixel
advisory threshold displays a warning; it does not block rendering or silently
downscale the page. The warning estimates only the canvas RGBA buffer at four
bytes per pixel and does not predict total browser memory use. The browser's
actual canvas allocation limits and the existing upload constraints can still
make rendering or upload fail. Conversion runs only after an explicit
administrator action.

Conversion progress and identity are stored in the source gallery's denied
`.gallery-pdf-conversions/` sidecar for both destination modes. The marker binds
the source gallery/document ID and digest, target gallery ID, resolution,
expected pages, upload acknowledgments and final state. It is not stored in the
child gallery, including when the target is a private child.

The administrator chooses one destination:

- A reserved child gallery created private. Incomplete and cancelled children
  remain private until the conversion is complete and reconciled. Existing
  child content is retained on retries and resume.
- The end of the source gallery's ordinary photo sequence. Newly converted PNGs
  follow all existing photos and preserve their order and bytes. This choice
  leaves existing photos and the gallery's current visibility unchanged.

The original document is retained in both modes. Existing photo ZIP exports
include registered photos only, and the existing gallery-migration transfer
does not enumerate the manual-document sidecar; these paths do not transfer
general PDF originals. A full filesystem backup of the gallery tree must retain
hidden `.gallery-pdf-documents/` and `.gallery-pdf-conversions/` directories to
preserve originals and conversion state; there is no PDF-document-specific
restore/import workflow. Provenance labels distinguish
where a PDF came from; they do not assert that a retrospective plan reproduces
historical weather, route, payload, or fuel conditions. Existing JPG children
remain intact. The former `simbrief_action=convert_pdf_pages` browser request
now returns HTTP 409 and asks the administrator to reload and use the browser
converter. The server-side rasterizer helper remains only for CLI and test
compatibility consumers; no browser action invokes it.

## Conversion recovery and publication

Unresolved work binds the original document, DPI and target. Receipts bind
exact ZIP manifest, ordered page numbers and PNG hashes. Begin/resume reconciles
stored success before asking for more pages. Lost acknowledgment never
authorizes resending stored pages. Changed bytes or batch grouping refuse.

| Recovery | Admission and retention |
| --- | --- |
| Same source and settings, truly empty orphan | Distinguish deleted destination from missing source. Convert again can recreate a child only when gallery row, physical folder, acknowledged pages/image IDs, registered rows and successful first-batch receipt are all absent. Archive old marker beside denied sidecars and issue a new token. Retain progress for review. Changed source or render settings still need explicit confirmation. |
| Recognized child target failure | Missing child, path occupied by unrelated data, or child no longer private before completion permits explicit confirmation of a fresh private result. New identity, folder and session token; old marker/files/receipts/gallery remain. Generationless legacy markers are generation zero. Retry chooses the latest generation for the exact source/render key. Source, storage and other errors never silently restart. Confirmed restart retires only obsolete browser-side packages; acknowledged server pages remain. |
| Publication | Bulk/editor visibility changes refuse public, unlisted, draft and unpublished transitions for incomplete or cancelled reserved children. Effective visibility also treats stale stored values as private. Append never changes source gallery visibility. |

## Verification status

The service and browser lifecycle have focused regression fixtures in the
repository. Hosted candidate qualification is authoritative. Real-device browser
qualification and deployment-specific authorization checks remain separate
acceptance steps; documentation or a fixture pass alone does not establish them.

- Verify stable-ID document replacement, exact source bytes/digest, explicit
  replace/delete confirmation and confirmed-missing versus unknown projection
  schema. The service fixture measures the 25-gallery automatic-usage batch
  with isolated adapters. Verify worker and DB behavior separately if needed.
- Check private reserved child and append conversion through real authorization,
  sequential PNG uploads, acknowledgments, resume/cancel and the
  `.gallery-pdf-conversions/` marker carrying the target ID. Incomplete or
  canceled children refuse publication. A verifiably completed child can be
  published. Unrelated paths remain ordinary. An exact reserved child with a
  missing marker or a reserved-shaped child with an unreadable source retains
  private visibility. The legacy browser `simbrief_action=convert_pdf_pages`
  path returns 409 and a reload prompt without running the server rasterizer.
- Export and photo migration exclude these sidecars. Keep the hidden
  directories in full filesystem backups and verify with the actual backup
  tool. Keep real-device and deployment evidence separate from hosted CI.

For title changes, the existing `admin_gallery_music_browser_test.mjs`
uses production PDF markup/CSS and captures `pdf-title-desktop.png` and
`pdf-title-mobile.png`. Verify pencil prefill, Enter/blur deduplication,
Escape, lost/refused response and full-row editing at narrow widths. The
service/HTTP fixtures protect exact bytes/provenance, stale/collision/path
refusal, index-commit rollback and actual OFP download names. Installed WinApp
delivery, deployed attachment approval and real flights remain separate.

## Admin storage accounting

**Storage statistics → Files → Update all** measures PDF and music originals
alongside indexed photographs, thumbnails and DNG display masters. It shows
separate original counts/bytes and an additive overall media total. The existing
picture-only total and photograph charts keep their prior meanings.

After bounded photo-derivative work, SQL aggregates PDF/music/OFP counts and
bytes
from `gallery_attachment_storage`, plus each immutable central music asset once
from `music_repository_assets`. Gallery music references do not multiply shared
audio bytes; retained legacy copies and pending cleanup journals still count as
local physical storage. Uploads, replacement and deletion update only
their category from committed metadata. Repeat updates do not open attachment
directories, JSON indexes or original payloads. Smart unions never add copies.


Storage Statistics can inspect this accounting table through its explicit
gallery, category and counter projection. The migration ledger exposes its
version and application time. Other protected tables expose summary metadata
unless covered by a separate approved data policy. All table views show Data,
Definition and Statistics in the same order. Only admitted and available
views request their contents. Source-type drill-down uses the stored filename
classification, including JPEG under JPG and TIF under TIFF. Inspector media actions
use exact registered identities. Gallery and active attachment links open
existing application routes. Image previews open confined existing files
on demand and never invoke public derivative repair. Each opened photo list requests
variant metadata once for the displayed source page. Visible thumbnails load
sequentially through the inspector stream. Hover loads a larger indexed
variant on intent and releases it on exit. Missing or unsupported variant
metadata leaves a neutral image placeholder.

The first update after migration imports absent categories from at most two
physical galleries per request. Galleries without images are included.
The attachment owner reads the existing bounded indexes and stats only their
expected opaque-ID originals plus a valid established SimBrief OFP path; it does
not decode or hash complete payloads. Actual confined sizes count even when a
size mismatch generates a warning. Hidden, private, locked and globally disabled
attachments consume storage and are counted. Separate copies count separately;
Smart Gallery unions never add copies. Generated PDF pages are already ordinary
indexed photos and are not counted again as attachments.

These are media totals, not an account quota or a recursive full-disk inventory.
Index/manifest JSON, locks, conversion state, unindexed originals,
staging/backup
files, Trash and unrelated caches are excluded. Missing/unreadable originals,
unsafe symlinks and corrupt indexes contribute explicit partial-accounting
warnings; independent readable categories still count and no files are repaired.
Size accounting is not content-integrity or codec validation.

Ordinary Admin page loads only read cached results. Supported web attachment
mutations update an advisory revision to mark old snapshots and active jobs
stale. A failed optional revision write preserves the successful upload
response;
failed category writes remove the derived row when possible, allowing the next
Update all to import it again. If the database outage also prevents
invalidation,
the safe error log identifies the owner/category needing reconciliation.
Out-of-band filesystem changes require explicit invalidation before Update all.
An operator may remove derived rows for the affected gallery with
`DELETE FROM gallery_attachment_storage WHERE gallery_id = <verified-id>`;
this deletes no original, index, preference or authorization data. The next
Update all imports only the missing categories. Invalidate the cached storage
snapshot through the existing refresh workflow. Migration
`202610190001_gallery_attachment_storage.php` creates the accounting table;
older job v2 state is retained but not resumed as a v3 import. No media rewrite
is involved. Missing/unavailable schema fails the report visibly.

### Feature and storage acceptance

Use the rendered Features form on a disposable DB/HTTP fixture. Disable PDF and
music independently. Check physical and Smart galleries, player/table/pickers,
conversion, GET/HEAD and stale actions. Compare exact original hashes before
and after. With both OFF, preserve unrelated rendering. With Lightbox also OFF,
remove an otherwise empty tab and normalize the old URL. Re-enable both and
verify that the same originals and Smart playlist return. Manually check large
libraries, unreadable storage, OFF/ON reload, mounted upload panels and all four
EN/CS/DE/SV locales.

### Update all run diagnostics

Export the newest **`storage.refresh_all.completed`** Admin log entry when
investigating refresh performance. Its non-authorizing `run_id` links `started`,
`resumed`, `progress` and `stage_completed` checkpoints. Completion is emitted
after terminal state is saved, including partial failures; replaying a terminal
request does not emit it again. A long phase logs progress every ten completed
steps. A started run with no completion may have stopped before reaching its
end.

The context includes UTC start/checkpoint times, PHP/CMS/OS versions, configured
PHP limits, batch sizes, per-stage outcomes, phase request counts, accumulated
server work, the longest step and three slowest request positions, PHP request
peak memory, final media counts/bytes and import warnings. Up to 128 per-table
ANALYZE timings identify slow/failing tables; an explicit omitted count bounds
larger installations. Final inspection counts identify schema tables and
migration
and code sources read from the existing inspection result, without rescanning.

Public card usage is a separate derived projection added by
`202610200004_gallery_attachment_usage.php`. Ready empty snapshots mean known
zero; missing or dirty snapshots mean unknown. Maintenance Center offers a
default-selected optional reconciliation for legacy sources, processing at
most 25 galleries per step and hashing at most one legacy OFP candidate up to
25 MiB per step. If its manifest lacks a valid digest, the task hashes the OFP
under the shared persistent `.simbrief-ofp-upload.lock` and atomically adds
`ofp_pdf_sha256` to the manifest. It never changes PDF or audio original bytes.
Music reconciliation also acquires the private `.gallery-music/.lock` and may
create that directory. Busy locks defer the gallery. Supported web mutations
use the same source locks and invalidate the projection before changing source
data; manual filesystem edits require reconciliation. Newly created galleries
without source metadata may receive insert-only ready-empty snapshots. These
counts are distinct from physical storage totals above.

`wall_seconds` includes browser/network pauses, cache/lock/log overhead and idle
time between requests. `phase_work_seconds` sums monotonic phase callback
timings;
`other_wall_seconds` is the remaining wall time, not a network-only measurement.
Nested operation timings overlap: do not sum them into a total. `db.*` metrics
count named model/service operations rather than every SQL statement.

Instrumented file calls report attempts, returned false results, thrown
exceptions,
elapsed/max seconds and bytes returned by JSON/OFP-magic reads. Missing files
can
produce expected false results. `fs.derivative.*` distinguishes photograph
derivative probes; attachment counters distinguish index reads, original checks,
path checks and category imports. Counts describe application API calls, not
physical disk reads: PHP/OS caches may satisfy them. Inspection stages have
separate
timers for schema inventory, migration parsing, source discovery/reads, PHP SQL
literal extraction, identifier indexing/matching, cleanup rule/count generation,
legacy findings, report enrichment, thumbnail distribution and report saving.
Source/migration reads also report bytes and calls. Table/column comparison
counts
and SQL-literal counts explain corpus size without revealing names or contents.
Nested timers overlap; they must not be added to their enclosing stage time.
Individual inspection SQL statements and path-builder internals are not fully
timed.
No filename, private path, SQL text, media content, workflow capability or raw
exception message is recorded. Metrics are bounded at 256 numeric keys per step,
with discarded updates counted. Logging never performs extra media reads or
queries for measurement, and failure to publish a diagnostic does not fail work.
Workflows resumed from pre-diagnostics state have `complete_observation=false`;
their timings cover only the observed continuation. Ordinary media requests keep
the numeric observer disabled.

Photo keyset reads bind both the cursor and LIMIT as PDO integers, including
emulated prepares. Required source/batch database errors propagate to the
existing
failed-stage handler instead of becoming an empty result. A batch that ends
before
the frozen expected photo count is reached is also a failure, recorded by
`counts.unexpected_empty_image_batches`. These failures preserve the last
successful
snapshot and allow the later database/inspection stages to continue with an
overall
partial result. A completed file stage must actually account for its expected
photos.

When durable thumbnail metadata is available, the initial source-row read also
identifies the DNG sources needing display-master measurement. Ordinary photos
are accounted for immediately; they do not incur derivative keyset queries or
additional browser requests. A gallery with no DNG and already imported
attachment
totals finishes its file phase in the initial request. Mixed collections page
only
DNG rows, using the existing image batch limit. Without thumbnail metadata the
full bounded filesystem fallback remains supported. Existing in-flight jobs
lacking
the new selector finish through their original full-image cursor. Required
thumbnail
aggregate failures now fail the stage rather than authorizing skipped work with
false zero totals. Diagnostics report `counts.photos_completed_from_database`
and
`counts.derivative_rows_pending`; source/inspection/database-table work still
runs.

Source-reference inspection indexes case-insensitive whole words once per file
and per complete SQL-like literal. It prepares current/historical column
vocabulary
once, then looks up memberships instead of repeatedly scanning every source text
for every table/column. Production/test separation and same-literal SQL evidence
remain unchanged. Non-ASCII/punctuation identifiers retain the legacy regex
path.
Every explicit inspection still reads current sources and fresh database data;
this optimization introduces no persistent analysis cache or invalidation
window.
