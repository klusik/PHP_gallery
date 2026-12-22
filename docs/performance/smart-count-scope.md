# Synchronous Smart Gallery read scope

The published route admits an enabled public definition through
`smart_gallery_find_public()`, restores any authorized presentation link and
then calls `smart_gallery_read_public_page()`. The service resolves the
normalized rule tree, compiler capability markers, preview mode, authorized
physical source IDs and NSFW policy once for the grouped summary, count and
one image window. The existing source-row and accessible-ID request cache
keeps its keys and invalidation. The existing access owners still decide
listing, inherited access, passwords, share grants and NSFW policy.

The model compiles the rule predicate once. It assembles the group and page SQL
with their respective source IDs and the same public and NSFW predicates.
The summary uses the complete authorized source set. A positive source filter
must select a source present in the localized summary and narrows the count
and page to that authorized ID. A missing or disallowed positive source
continues to return the normal not-found response. Pagination keeps the
existing SQL sort and ID tie breaker.

## Count proof and lifetime

The grouped projection produces raw model rows. The synchronous count proof
binds those rows to a SHA-256 digest of the Smart Gallery ID, normalized rules,
compiler capability markers, full allowed-ID list, public/Admin query mode,
anonymous-preview mode, effective NSFW permission and selected source. A
matching scope and authorized source projection allow the count owner to sum
the raw groups. Localization and breadcrumbs filter the displayed source
summary independently of the raw photo count. Missing or unusable proof
selects the canonical model COUNT on the same authorized source projection.

The service creates and consumes the proof within one stack frame and returns
only prepared results. Presentation-link writes happen after that call.
The scope ends before rendering, attachment resolution and any independent
map, lightbox, download or media request. Those owners continue to apply their
own authorization and eligibility checks. The public controller retains a
live delegated Admin authorization check before using the results.

Each separate read resolves its own query scope using the current request
and existing request-cache policy. Grouped counts and image rows are separate
database reads, so concurrent writes can still change a later result.

<a id="measured-request-work-419"></a>

## Verification

Run the [registered Smart read fixture](../../TESTING.md#synchronous-public-smart-gallery-reads-419)
on complete authorized results and filtered pages, from public, password and
Admin contexts. Check source summaries and exact IDs/order/count/markup with
nested rules and NSFW. Preserve same-scope count proof, independent SQL
projections and separate non-result rendering work. The
[exact original paired cohorts](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/performance/smart-count-scope.md#measured-request-work-419)
retain cold/warm distributions, environment and outliers. Do not equate
observed statement counts with measured latency or remote capacity.
