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

## Measured request work (#419)

Baseline `a109030c166ed3b6d626e6a9d3bb94db33d761a7`. Paired runs used PHP
8.4.27 CLI server with OPcache and MariaDB 11.4.14 on the same Codex Cloud
machine. The existing disposable workflow fixture migrated one database.
Two source copies used the same database, origin, cookie jars and settings.
Temporary fixture-only counters observed rule and audience resolution,
source selection, model compilation, grouped count proof reuse, SQL executions
and PHP request time and allocation. cURL measured loopback TTFB and body size.
The data used mostly synthetic image rows, with small JPEGs at the page edges.
The grid used two columns and three rows, capture date descending with the
same-direction ID tie breaker, lightbox enabled and maps, downloads and
music disabled. The medium and large definitions matched one direct
photo-tag assignment, using nested AND, OR and NOT rules.

| Scope | Candidate images / sources | Filter and page | Matching photos in page scope | Response bytes |
| --- | ---: | --- | ---: | ---: |
| Small visitor | 90 / 3 | All, first | 90 | 46,865 |
| Medium password grant | 3,600 / 6 | Gated source, second | 300 | 49,962 |
| Large visitor | 12,000 / 8 | All, second | 3,600 | 49,630 |
| Large Admin | 12,000 / 8 | Gated source, second | 750 | 64,568 |

Medium and large fixtures included listed public, listed password-protected,
unlisted and private sources. The large fixture also marked some photos NSFW.
The before and after runs matched all ordered image IDs, total counts, source
summaries and response sizes across these workloads. The shared read reduced
query semantics and allowed-source/NSFW resolution calls from three to one,
positive source-filter resolutions from two to one and rule compilation from
two to one. The grouped and ordered SQL projections remained separate.
Both revisions accepted one matching proof per request and issued zero
standalone matching-image COUNTs.

The table reports warm paired medians with observed minimum and maximum in
brackets, in milliseconds unless indicated. Eight samples per variant and
workload alternated baseline/candidate order on the same fixture after the
first measured request. The small sample included a TTFB outlier above one
second while the PHP request itself stayed below 100 ms. These local results
measure work elimination and show the timing variability of the fixture.

| Scope | Executed SQL, median | PHP elapsed before → after | TTFB before → after | PHP peak allocation, bytes |
| --- | ---: | --- | --- | ---: |
| Small visitor | 66 → 66 | 82.90 [68.05–95.41] → 81.51 [69.24–134.46] | 77.09 [65.06–1,066.06] → 77.81 [64.90–179.62] | 3,094,080 → 3,111,104 |
| Medium password grant | 72 → 67 | 100.69 [77.79–111.71] → 88.63 [80.48–105.75] | 95.05 [72.62–105.68] → 84.76 [77.16–101.12] | 3,104,752 → 3,121,776 |
| Large visitor | 72 → 67 | 135.14 [122.42–160.65] → 129.16 [123.85–135.86] | 130.88 [117.98–146.19] → 124.95 [120.32–132.17] | 3,104,976 → 3,122,000 |
| Large Admin | 59 → 54 | 153.46 [145.53–160.10] → 155.24 [141.58–200.73] | 146.04 [140.09–152.36] → 149.64 [132.59–193.93] | 3,061,512 → 3,078,920 |

The complex rules save five typed-photo-tag validation queries per request.
Template and navigation work outside the result read accounts for additional
rule-parsing calls in visitor responses. The maximum measured warm median
peak-allocation increase was 17,408 bytes. Historical #404 and #406 workloads
have separate provenance and timing distributions.

Two additional pairs per workload reset OPcache before each request and kept
the database warm. The cold PHP elapsed and TTFB samples were more variable.
The table gives medians and observed ranges in milliseconds.

| Scope | Cold PHP elapsed before → after | Cold TTFB before → after |
| --- | --- | --- |
| Small visitor | 540.22 [474.73–605.72] → 445.65 [443.50–447.80] | 441.33 [438.22–444.43] → 422.90 [418.53–427.26] |
| Medium password grant | 669.15 [422.09–916.20] → 688.85 [571.44–806.27] | 636.06 [396.94–875.18] → 666.04 [546.10–785.97] |
| Large visitor | 546.66 [465.51–627.81] → 530.82 [497.76–563.88] | 512.09 [440.51–583.68] → 506.38 [475.17–537.60] |
| Large Admin | 746.89 [713.88–779.89] → 743.95 [641.93–845.97] | 721.31 [689.48–753.13] → 716.98 [619.07–814.90] |

[Regression coverage and fixture](../../TESTING.md#synchronous-public-smart-gallery-reads-419)
· [Issue #419](https://github.com/klusik/PHP_gallery/issues/419)

No TeX manual impact. The internal read scope preserves documented browsing,
administration and installation procedures in all four editions.
