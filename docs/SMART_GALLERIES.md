# Smart Galleries

Smart Galleries are saved dynamic image queries. They do not copy image rows or
files. `app/services/smart_galleries.php` owns rule validation, access-aware
result selection, ordering, presentation normalization, counting, database
pagination, and lazy lightbox windows.

## Public visibility and access

A Smart Gallery is publicly addressable only when its definition is enabled and
has `visibility = public`. Root and physical-gallery placements use the same
requirement. Direct query-string and clean `/smart/<slug>` URLs remain
supported.

For anonymous/public result queries, every candidate physical source gallery
must satisfy both `gallery_is_public_listed()` and
`visitor_can_access_gallery()`. Candidate images must also have public image
visibility. Existing password, share-link, inherited visibility,
unpublished-gallery, and NSFW decisions therefore remain authoritative. Counts,
public cards, page rows, lazy lightbox windows, and Smart Gallery ZIP downloads
all derive from this same service-layer result set.

The same Smart Gallery may be attached beneath multiple physical galleries.
Placements do not duplicate its result set and removing one placement does not
change any other placement.

Smart Gallery presentation can optionally override the photo description
overlay through the independently versioned `description_overlay` member of
`presentation_json`. This setting follows the same disabled default and
per-field normalization as physical gallery presentation. If it is not
overridden, the current presentation defaults apply; a physical parent never
supplies Smart Gallery presentation. Sparse photo overrides remain attached to
their authorized physical images and take precedence over the active
presentation setting. Existing visibility and access checks still govern both
the photo description and its overlay configuration.

Authorized description editing in a Smart Gallery uses the active result's
physical photo and source-gallery identity, not its virtual result position.
The server rechecks current access and CSRF authorization. A description-only
save updates only the existing description; it does not replace unrelated photo
fields or the overlay configuration. It updates the source description; a
locale-translated overlay remains unchanged until that translation is edited.
The open viewer and its cached metadata
reconcile the saved text for the same photo, including clearing an overlay when
the description becomes empty. Stale navigation responses cannot apply one
result's description to another.

## Cycle safety

Smart Gallery relationships are validated as a mixed directed graph of stable
IDs. Each physical attachment contributes `gallery -> Smart Gallery`. Positive
physical-gallery references in a Smart Gallery rule contribute
`Smart Gallery -> gallery`: `equals` contributes only the exact gallery, while
`under` is expanded through the current or proposed physical hierarchy to the
referenced gallery plus its descendants. Gallery exclusion rules do not create
an inclusion edge. The current rule catalog has no Smart-Gallery-reference
condition, so the implementation does not invent unsupported
Smart-Gallery-to-Smart-Gallery semantics.

Rule edits, attachment replacements, single physical-gallery moves, complete
Admin drag-and-drop parent maps, filesystem-derived parent synchronization, and
public-path hierarchy repair are evaluated against the proposed graph before any
new `parent_id` write or first filesystem move. A new path from an attached
Smart Gallery back to its physical parent is a cycle and is rejected. Existing
unrelated legacy cycles do not prevent an administrator from making a repair
elsewhere: hierarchy validation compares current and proposed diagnostics and
rejects newly introduced invalid relationships. Physical hierarchy writes clear
the request-local Smart Gallery graph cache immediately. Admin drag-and-drop
validates the complete final tree once and then uses an explicit prevalidated
batch path, avoiding false rejection of temporary intermediate states while
folders are moved.

Runtime remains defensive if legacy data bypassed validation. The request-local
graph snapshot deduplicates visited IDs and is bounded to 64 traversal depth,
4,096 expanded relationship nodes, 1,024 expanded Smart Gallery nodes, 20,000
graph edges, and 50,000 source rows per graph entity query. One physical gallery
may submit at most 100 Smart Gallery attachments. Invalid placed relationships
are omitted from public card groups and emit at most ten safe relationship
diagnostics per request; Admin attachment lists mark them as needing repair.
Detach does not require the invalid graph to become valid first, so repair
remains possible. Flat direct/root result evaluation does not follow attachment
edges, so an invalid attachment does not hide an otherwise valid Smart Gallery
result view. Malformed rule definitions still fail closed.

These graph limits do not materialize image membership. Smart Gallery SQL
remains the canonical rule query, with page results capped at 200 rows and
lazy-lightbox windows capped at 80. Repeated graph construction is avoided with
request-local caching that is cleared after relationship mutations. Public Smart
Gallery card count/cover context is also cached per Smart Gallery ID within one
render request.

## Per-parent placement and ordering

Migration `202608170002_smart_gallery_attachment_ordering.php` extends
`smart_gallery_placements` with `placement` and `placement_order`. `placement`
is allowlisted to `top` or `bottom`; existing and new rows default to `bottom`,
preserving the previous below-content behavior. `placement_order` defaults to
`0` and is normalized to a bounded integer. The existing composite primary key
still permits one Smart Gallery under several physical parents but only one
instance under any single parent.

Each physical parent is rendered in three boundaries: ordered top Smart Gallery
cards, normal physical subgallery/photo content, then ordered bottom Smart
Gallery cards. Top and bottom are sorted independently by `placement_order`,
with Smart Gallery ID as the stable tie breaker. Smart Gallery attachments no
longer consume the physical child-gallery pagination slice. A hidden, private,
disabled, cyclic, or otherwise unavailable attachment is filtered before the
group is emitted, so it leaves no blank public panel.

The physical gallery editor exposes Smart Gallery attachments directly in
Identity, before Advanced settings. It renders only attached rows, with each
parent's placement/order and a staged Detach action. The + Smart Galleries action opens
a compact glass panel beside its trigger; typing a name returns at most eight
unattached matches, with a displayed/total count for broader queries. The catalog
is one presentation-only JSON snapshot, rather than a grid of controls for every
definition. Enter/arrow keys move into results; activating a result creates its
native fields without sending a mutation. Escape/outside click dismiss the
panel. Existing translated selection actions and help keep the common vocabulary
without growing the language catalogs. A separate Create action opens the Smart Gallery editor in a new tab.
Additions, removals and placement/order changes persist only with Save gallery;
the existing authenticated, CSRF-protected mutation and cycle validation remain
authoritative. Without JavaScript, native attachment checkboxes and an Add
disclosure remain available. The Smart Gallery editor also shows every physical
parent and lets the administrator update that parent's placement/order or detach
it. Inside the Admin drawer, existing delegated AJAX handlers submit and refresh
the owned panel without changing the browser URL. Reads retain bottom/zero
compatibility when placement metadata is missing or unknown. A complete
physical edit that submits attachments checks the full Smart write schema and
attachment metadata before changing gallery fields, files or placements. The
assignment checks both requirements again before replacing junction rows. An
edit refused at preflight can still consume its reserved edit revision.

## Stable result ordering

`smart_gallery_result_query()` compiles the versioned rule document, intersects
it with viewer-accessible physical gallery IDs, and supplies the safe
allowlisted `ORDER BY` expression. Every sort mode includes `images.id` in the
same direction as a deterministic tie breaker. `smart_gallery_count_images()`,
`smart_gallery_query_images()`, `smart_gallery_lightbox_fetch_images()`,
preview, public rendering, card counts, and downloads all consume this canonical
query contract.

Normal database page queries are capped at 200 image rows. Public presentation
can disable visible pagination for small result sets, but results above that cap
force server pagination as a memory and response-size safeguard.

## Complete lightbox navigation

Public Smart Gallery cards carry their global result index, not merely their
page-local index. The page publishes the full authorized result count and an
authenticated `smart_gallery_lightbox_data` endpoint. The existing lightbox
sparse cache requests nearby metadata windows as visitors move outside the
current HTML page.

Each endpoint request is capped at 80 metadata records and uses the same access
predicate, Smart Gallery rules, sort mode, sort direction, and image-id tie
breaker as public rendering. It does not preload original files or the complete
result set. Existing lightbox pending-request, stale-result, keyboard, touch,
fullscreen, zoom, and slideshow lifecycle logic remains shared with normal
galleries.

Use shared [lightbox transitions](COMPATIBILITY_LIFECYCLE.md#lightbox-content-fit-and-original-frame-support)
and [modal isolation](COMPATIBILITY_LIFECYCLE.md#retained-modal-isolation-during-slideshow).
Keep the outgoing decoded image through full decode, complementary fades,
`plus-lighter` and permanent ordinary-opacity fallback. Shared fullscreen uses
opaque backing, pauses covered-page painting without reflow, and preserves
active/nested map/dialog visibility and touch-swipe fade. Restore isolation and
original markers on exit. The source link retains its DOM node across photos
from one source, updates URL/breadcrumb/accessible name when source changes and
clears on missing provenance.

When the Smart Gallery presentation disables slideshow, slideshow controls are
omitted and the `S` shortcut becomes a no-op for that viewer instance. Normal
galleries retain slideshow behavior by default.

## Source-gallery provenance and temporary source filtering

Every Smart Gallery result remains a physical image owned by exactly one
physical source gallery. The public controller resolves those physical gallery
rows in one request-cached lookup and passes localized source context into the
card/lightbox view model. No Smart Gallery-specific provenance table or
duplicated source identifier is persisted.

When `source_gallery_visible` is enabled, public photo cards show a
keyboard-focusable source-gallery context chip and initial/lazy lightbox
metadata expose the same localized source title, structural breadcrumb, and
canonical physical-gallery URL. Breadcrumbs follow the normal physical-gallery
hierarchy and are resolved from the request-cached gallery inventory, with
ancestor translations loaded in one batch. Cards use the final two breadcrumb
segments for compact context such as `Friedrichshafen › DEN 01`; the lightbox
and map can display the complete path. The shared lightbox only renders this
provenance when the active item supplies it, so ordinary physical galleries do
not acquire a redundant self-reference. Source-chip clicks are excluded from the
image-card lightbox interception path and therefore navigate directly to the
physical gallery.

Logged-in public pages load the same `public-shared.css` visitor presentation
layer as anonymous public pages in addition to their Admin tooling styles. This
keeps Smart Gallery provenance, source filters, lightbox source context, and
other shared visitor-facing components visually consistent while preserving
Admin-only styles for inline controls.

The source summary is computed with one model-owned `GROUP BY i.gallery_id`
projection over the canonical Smart Gallery predicate. It reports the complete
authorized source distribution without loading all result images into PHP. A
temporary `source_gallery_id` query parameter can refine the public grid. This
filter is request/view state only: it is never persisted in `rules_json` or
`presentation_json`. The service applies it by narrowing the already-authorized
physical gallery-id scope, so count, grid pagination, lazy lightbox,
image-position lookup, map availability, and aggregate map payload all continue
to use the same canonical result-query compiler.

The source filter intentionally does not change Smart Gallery download
semantics. Downloads continue to represent the persisted Smart Gallery
definition rather than an incidental public-view filter.

## Aggregate GPS maps

Smart Gallery maps are aggregate views over the complete authorized Smart
Gallery result set, independent from grid pagination.
`smart_gallery_map_query_context()` starts from the same physical-gallery access
scope used by the normal result query, then restricts that scope to source
galleries whose effective inherited GPS-map policy allows disclosure. The
resulting gallery-id set is passed back through
`smart_gallery_query_semantics()` and the canonical model predicate.

The map endpoint never broadens source-gallery disclosure. A point is eligible
only when all of the following are true:

- the Smart Gallery itself is publicly addressable and its effective
  `map_enabled` presentation is true;
- the physical source gallery is public/listed and accessible to the current
  visitor;
- the physical source gallery's effective inherited GPS-map policy allows maps;
- the image remains a member of the canonical Smart Gallery rule result after
  public image visibility and NSFW policy;
- both GPS coordinates are present.

A source gallery with GPS maps disabled therefore contributes zero aggregate
markers even when its images match the Smart Gallery. Private, unpublished,
password/share-inaccessible, or otherwise unauthorized physical galleries
likewise contribute neither result rows nor map points to an anonymous visitor.
Authenticated viewer access may widen only through the existing
`visitor_can_access_gallery()` policy. Admin preview uses the separate
`publicOnly = false` result semantics and does not weaken the public map
endpoint.

The initial HTML card path and lazy lightbox metadata path both call the same
physical-gallery GPS authorization before exposing an individual `map_point`,
preventing first-page/lazy-window privacy drift.

The aggregate endpoint returns a bounded DTO with `total_images`, `gps_images`,
`point_limit`, `truncated`, and `points`. GPS count and marker projection are
model-owned projections over the canonical result query. Marker projection
deliberately avoids `SELECT *`. Source-gallery rows are request-cached and
reused for inherited GPS-policy walking and marker provenance, avoiding
per-marker source-gallery queries. Popup thumbnails are lazy public thumbnail
URLs and are not generated eagerly by the map query itself.

The current hard cap is 10,000 markers. Existing Leaflet rendering is retained
until real measurements justify clustering. If clustering is added later, the
point DTO should remain stable where possible; any server-side spatial
aggregation that changes point semantics requires an explicit payload version.

Map popup actions preserve Smart Gallery ordering. The browser sends the
authoritative `target_image_id`; the server resolves its exact zero-based
position through the canonical order including the image-id tie breaker. The
client never guesses a global index from the current page DOM. The position
query computes the count of rows ordered before the target and spells out
nullable-value ordering with MySQL/MariaDB comparison operators; it does not
require SQL window functions. That is the query's implementation choice, not a
declaration that every server version supporting this syntax is
project-qualified. See [Database support](DATABASE_SUPPORT.md) for the tested
server series. A separate popup link opens the physical source gallery and
intentionally leaves Smart Gallery context.

## Diagnostics and performance verification

Admin Test Run records a bounded `smart_gallery` component for Smart Gallery
page requests. In addition to page/count/pagination information it records
source-context coverage and aggregate-map counts: whether source context is
enabled, how many rendered page cards carry source context, source-summary
counts, selected source filter state, whether the map is enabled/available,
GPS-image count, number of GPS-policy-eligible source galleries, point cap, and
truncation state. These diagnostics contain counts and identifiers only; they do
not persist GPS coordinates, filesystem paths, credentials, or marker payloads.

The normal Smart Gallery page checks for the first GPS match in the same
authorized scope. Opening the map obtains the exact count and bounded markers.
Admin Test Run also obtains the exact count for diagnostics while the map is
closed. Its existing SQL fingerprint
analysis remains the authoritative way to detect repeated-query/N+1 regressions.
Expected source-gallery behavior is one request-cached physical-gallery
inventory rather than a query per result image or map marker.

Source badges, source-filter links, native `<summary>` disclosure, and the map
action are native anchors/buttons with visible focus styling. The source
controls retain wrapping/ellipsis behavior on narrow layouts, and coarse-pointer
sizing must preserve a practical touch target without changing the underlying
keyboard semantics.

## Presentation overrides

Migration `202608170001_smart_gallery_presentation.php` adds nullable
`smart_galleries.presentation_json`. The document is versioned independently
from the rule document. Missing, malformed, unknown-version, or invalid values
inherit current site and Theme defaults rather than becoming unsafe or hardcoded
presentation state.

Supported overrides are:

- grid columns and rows
- pagination enabled
- thumbnail minimum and maximum generated size
- responsive or progressive thumbnail rendering
- vertical or horizontal gallery-card layout for placed Smart Gallery cards
- metadata overlay visibility
- source-gallery provenance visibility
- aggregate GPS map enabled
- lightbox enabled
- lightbox browsing mode
- slideshow enabled
- Smart Gallery download enabled
- visitor voting enabled where the physical source gallery also permits voting

Sorting remains the existing Smart Gallery `sort_mode` and `sort_direction`
fields.

Presentation inheritance is
`Smart Gallery override > current Theme/site default`. It intentionally does not
inherit presentation from a physical parent gallery because one Smart Gallery
can have several physical placements and therefore has no unambiguous parent
presentation owner. Admin editing resolves this preference state without
applying site-wide capability masters. Lightbox, downloads, and voting masters
are applied only when the public or preview runtime computes the effective
presentation, so temporarily disabling a global capability cannot erase a Smart
Gallery's stored local preference during an unrelated edit.

Current-version Smart Gallery mutations require the `presentation_json` column
to be present before persistence starts. The model always includes
`presentation_json` in INSERT and UPDATE statements. An installation that has
not applied the presentation migration therefore refuses the mutation instead of
partially saving title, sorting, rules, or placement while silently dropping
presentation changes. Read-side normalization remains defensive for legacy null,
malformed, or unknown-version presentation documents.

Thumbnail bounds are an additional restriction. Physical gallery/image thumbnail
guardrails remain authoritative if a Smart Gallery override conflicts with them.

Photo-card structure, spacing, and generated JPEG/WebP encoding quality remain
the existing site/Theme behavior rather than separate Smart Gallery overrides
because normal galleries do not expose separate per-gallery values for those
properties. Placed Smart Gallery cards do honor the canonical
vertical/horizontal gallery-card layout override. Smart Gallery photo results
reuse the normal public photo-card markup and responsive/progressive thumbnail
pipeline; the Smart Gallery minimum/maximum controls only narrow the
generated-size candidates exposed to that pipeline.

## Admin editor and preview

The Smart Gallery editor works as a normal server-rendered form without
JavaScript. The Admin side-panel module enhances the same forms in place.
Create/edit links open the existing right-side drawer, POST submissions use the
normal controller, redirects are followed with `fetch()`, the returned editor
workspace is re-injected, and dynamic rules/presentation handlers are rebound
without changing the browser URL. Presentation grid columns and rows use the
same bounded range-control pattern as physical galleries, including live values
and items-per-page feedback. Rows are preserved while pagination is disabled and
become active again when pagination is enabled; large Smart Gallery result sets
may still be paginated by the server safety cap. Thumbnail minimum/maximum
values reuse the canonical dual-bound slider and POST normalizer used by
physical galleries.

The side-panel POST path is rewritten to the current browser origin for
`admin_smart_galleries`. This preserves authenticated cookies when a local
installation is opened through a MAMP/Laragon host alias or port that differs
from the configured canonical base URL.

Preview queries up to 12 matching images. The editor preview and public Smart
Gallery page render cards through `view_render_smart_gallery_image_cards()`.

## Downloads

When both the global downloads feature and the Smart Gallery presentation
setting allow it, the public page exposes an authorized Smart Gallery ZIP
action. The server rebuilds the result set through the same access-aware query
and streams the archive through the normal download controller. Filesystem paths
are never exposed to the browser.

Smart Gallery ZIP generation applies two independent server-side resource
limits: at most 5,000 matching images and an aggregate original-file byte
ceiling. The byte ceiling is configured by `smart_gallery_zip_max_source_bytes`;
existing installations without that key use a 2 GiB default. Archive builders
acquire an exclusive lock scoped to the final content signature, re-check the
cache after obtaining the lock, write a unique partial archive, and atomically
rename it into the final cache path. This prevents concurrent requests from
building the same ZIP into one destination. Failure logs retain only the Smart
Gallery ID, exception class, and an allowlisted reason code; raw exception
messages and filesystem/database details are not persisted.

## Music from physical sources

[Smart music source union](GALLERY_MUSIC.md#smart-gallery-source-union) owns
complete authorized photo-source selection independent of pagination/filter,
protected physical delivery, permanent read-only degradation, ordered digest
deduplication and independent default-OFF autoplay. Visible download-locked
tracks remain playable. Do not equate hiding and locking. Logical song
identity and byte equality remain distinct; different encodings merge only on
explicit logical identity. Only authorized visible instances can establish
either key or a downloadable representative. Physical source autoplay never
writes the Smart preference.

Smart image rules, public tag searches and image facets explicitly consume only
`image` tags. Music-song tag assignments use the shared taxonomy's `music`
category and never contribute to image/gallery tags, counts or cards. Existing
tag IDs, URLs and globally unique slugs remain stable; `pdf` stays reserved.

## Submitted rule ranges

Preview and Save check both endpoints of each newly submitted `between` rule.
Numeric bounds must be finite numbers and capture dates must be valid calendar
dates in `Y-m-d` format. Valid endpoints keep their submitted types and order.
Stored v1 rules remain readable. Preview and a metadata edit can retain the
same normalized rule document already saved on that definition. Duplicate
copies the stored rules into a disabled private draft.

## Photo-tag rule scope

The existing `tag` rule deliberately matches a selected tag assigned directly
to a photo or assigned to its physical gallery or an applicable ancestor
gallery. Its negative operators and `untagged` operator keep those same
photo-or-gallery semantics. Existing saved rule documents remain version 1 and
retain this behavior.

The separate `photo_tag` field selects only assignments in `image_tags` for the
candidate image ID. It does not read `gallery_tags`, including parent galleries,
or tag assignments for music, PDFs, or other media. It accepts the same
operators as `tag`, with direct-photo meanings: `has_tag` and `not_has_tag`
test one assignment; `has_any_tags` matches one or more selected tags;
`has_all_tags` requires every selected tag on the same photo; and `untagged`
means no qualifying direct photo-tag assignment. Selected tag IDs are validated
as image tags before rule execution. The shared versioned rule format and
parameterized SQL compiler remain authoritative; no separate tag taxonomy or
rule-version migration is introduced.

When `tags.media_type` is available, `photo_tag` predicates require the `image`
category as well as the direct `image_tags` relationship. A positively
confirmed absence of that column identifies the legacy untyped taxonomy: the
`image_tags` relation still limits matches to image assignments, so direct
photo-tag rules remain available on that supported schema. An unknown or
indeterminate schema state fails closed; it cannot authorize photo-tag rule
validation or execution. This distinction follows the permanent legacy-image
compatibility policy in [the lifecycle contract](COMPATIBILITY_LIFECYCLE.md).

The page, card count and source summaries, and live Visit Progress refresh
prepare their queries through the same rule service. An inconclusive category
check can hide the affected card while sibling cards still render. Visit
Progress preserves existing membership and pending scopes until the category
can be verified. Stored rule documents contain no compiler capability marker.

Both tag fields feed the canonical Smart Gallery result query. Direct photo-tag
changes therefore alter result membership, counts, preview, pagination,
lightbox records, and other views that consume the saved rules without copying
or moving images. Existing source-gallery access and image visibility checks
still constrain every result.

## Quick photo tagging

Eligible photo cards show a passive direct-tag preview with the first three tags.
When a photo has more, a fourth, non-clickable `…` chip indicates that tags are
omitted. The chips have a small horizontal gap; use the existing
photo-edit pencil for detailed tag management.

Authorized inline administrators get a single-row quick-add field on eligible
physical-photo cards and in the normal photo lightbox/fullscreen viewer. It
accepts one direct image tag for the active physical photo. The last tag added
successfully is prefetched into the same field for the next photo, but opening a
photo never applies it automatically. Suggestions appear only while the
administrator is typing; Enter or the small add control submits the selected or
new tag. The adjacent close control or clicking the same tag button again
dismisses the row without applying the current input. A confirmed successful
add and synchronized view close the row; a rejected, unconfirmed, or
saved-but-unrefreshed result keeps it open with the entered value and status.
The row does not display a tag list or removal controls. Use the
existing photo-edit pencil to inspect or remove tags. The `T` shortcut focuses
the add field for the active photo; it is unavailable in slideshow/presentation
mode and document/PDF viewers. Escape closes the row in the ordinary lightbox.
In native fullscreen, browsers that support page handling of Escape let the
first Escape close the row while the viewer remains fullscreen; the next Escape
exits fullscreen. If that support is unavailable or rejected, native fullscreen
may exit first and the row closes with it. In a Smart Gallery viewer, the field
edits the authorized physical source photo, not the virtual gallery.

The public card and lightbox view models batch direct-tag state for the visible
photo set and disclose the tagging controls only to a signed-in administrator
when inline administration is enabled and anonymous-preview mode is inactive.
Lightbox navigation uses the active image/source record, including for lazy
Smart Gallery windows, so an old thumbnail position cannot redirect an edit.
The mutation re-resolves the physical photo and its source gallery on the
server, checks the supplied source-gallery identity as a stale-owner
precondition, and applies current authorization and CSRF checks.

Quick additions use the existing `admin_public_update_image` controller with
`quick_tag_add`, a physical `image_id`, the source `source_gallery_id`, and
either an existing `tag_id` or a new `tag_name`. The same endpoint retains its
targeted `quick_tag_remove` action for authorized photo-edit workflows.
Persistence targets one `image_tags` relationship in a transaction; it does not
replace the photo's complete tag list or update unrelated image metadata. New
names use the canonical image-tag normalization and taxonomy.
Duplicate additions and removals of absent assignments are idempotent. The
success response uses the canonical `image.tag` mutation envelope and includes
the resulting direct tag IDs/names; the existing image-tags impact context
invalidates tag/search and Smart Gallery derived state. This keeps subsequent
membership, counts, previews, and ordered results current without a page reload.

## Disposable site and manual browser acceptance

- Exercise tag/rating create, preview, publication and rating changes across
  three HTML pages. Verify current authorized counts, covers, rows, lazy
  metadata and ZIP membership for private, locked, unpublished, share-only
  and NSFW sources. Verify clean/query URLs and public search conversion.
- Place two Smart Galleries above and two below a physical parent, including
  equal-order ties, then reorder one attachment of a shared Smart Gallery and
  detach another. Keep other placements unchanged. Private/disabled groups
  leave no empty wrapper. Test mounted and standalone Admin at desktop/390px,
  native no-script POST, Escape/outside dismissal, 44px targets, no overflow and
  authentication under actual-host alias/port distinct from configured URL.
- Apply inherited and explicit presentation settings, then missing/corrupt
  presentation. Keep stricter physical thumbnail bounds and legacy read
  fallback. Navigate across three HTML page boundaries with stale requests,
  swipe, keyboard, fullscreen, zoom, reopen and slideshow. Each lazy window
  remains at most 80 rows; opening fetches neither complete metadata nor all
  originals. Disable soundtrack for brightness review and keep physical GPU,
  mobile and older blend behavior separate.
- Refuse single/indirect cycles and invalid filesystem-derived hierarchy before
  writes or moves, including complete drag/drop and path repair. Valid final
  tree succeeds despite intermediate ordering. Legacy bad placement is hidden
  publicly and repairable through detach; unrelated valid views remain usable.
- Require both download switches and independent file-count/byte limits before
  build. Concurrent identical requests share one build; verify no published
  partials, final atomic rename and only bounded authorized log fields on error.
  Exercise mutations on the disposable site; inspect any live site read-only.
