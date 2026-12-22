<!--
Project: PHP Gallery
Repository: https://github.com/klusik/PHP_gallery
File: docs/FRONTEND_OPERATIONAL_POLICY.md
Module Type: Maintainer Guide
Purpose: Record the bounded frontend operational-policy migration and its remaining inventory.
Responsibilities:
  - Identify exact immutable owners, unchanged consumers, reviewed exceptions and verification limits.
Author: Rudolf Klusal
-->

# Frontend operational policy

This is a bounded P12 source migration, not a whole-JavaScript or
whole-repository
completion claim. It covers title completion, Settings search, navigation-data,
gallery migration and report interaction policy, and reviews the existing
bounded
gallery-picker policy. Migrated client values and scheduling semantics are
unchanged;
the report browser now omits its fixed batch size so the server default owns
that value.

## Ownership

[admin-interaction-policy.js](../public/assets/gallery-modules/admin-interaction-policy.js)
is the minimal shared immutable owner for the fourteen original browser values
below and seven report values documented in the final tranche section.
Every definition documents type, units, scope, consumers, rationale and range.
It has no imports, configuration fetch, document access, side effects or mutable
shared state. Equal numbers with different meanings remain separate definitions.

[gallery-picker-policy.js](../public/assets/gallery-modules/gallery-picker-policy.js)
remains the focused picker owner; its three existing definitions were reviewed
and not copied into the shared Admin policy asset.

[configuration_defaults.php](../app/configuration_defaults.php) continues to own
deployment-tunable PHP defaults. This migration does not change that map, add
browser-editable settings, serialize server configuration or expose secrets.
The server remains authoritative for query admission, response limits and
mutation authorization. The browser's title limits preserve the existing public
endpoint contract; they do not replace server validation or its scan budgets.

## Exact migrated inventory

All fourteen initial old and new values are identical. Definitions are in
`admin-interaction-policy.js`; the table names their consumers' behavior.

| Definition | Preserved value and units | Consumer behavior |
| --- | --- | --- |
| `GALLERY_TITLE_COMPLETION_MIN_CHARACTERS` | 2 Unicode code points | Title matcher and request admission |
| `GALLERY_TITLE_COMPLETION_MAX_CHARACTERS` | 255 Unicode code points | Title request admission |
| `GALLERY_TITLE_COMPLETION_RESULT_LIMIT` | 8 candidate rows | Title response consumption |
| `GALLERY_TITLE_COMPLETION_DEBOUNCE_MS` | 180 milliseconds | Title request scheduling |
| `GALLERY_TITLE_COMPLETION_REQUEST_TIMEOUT_MS` | 5000 milliseconds | Title fetch deadline |
| `ADMIN_SETTINGS_SEARCH_RESULT_LIMIT` | 12 result links | Settings visible result cap |
| `ADMIN_SETTINGS_SEARCH_PREFIX_SCORE` | 100 dimensionless ranking points per token | Settings label prefix relevance |
| `ADMIN_SETTINGS_SEARCH_WORD_SCORE` | 70 dimensionless ranking points per token | Settings label word-start relevance |
| `ADMIN_SETTINGS_SEARCH_SUBSTRING_SCORE` | 50 dimensionless ranking points per token | Settings label interior relevance |
| `ADMIN_SETTINGS_SEARCH_KEYWORD_SCORE` | 10 dimensionless ranking points per token | Settings description-only relevance |
| `ADMIN_SETTINGS_SEARCH_HIGHLIGHT_MS` | 1800 milliseconds | Settings destination highlight lifetime |
| `ADMIN_NAVDATA_COPY_FEEDBACK_MS` | 1600 milliseconds | Navigation-data clipboard feedback |
| `ADMIN_NAVDATA_LOOKUP_MIN_CHARACTERS` | 2 UTF-16 code units | Navigation-data lookup admission |
| `ADMIN_NAVDATA_SUBMIT_FEEDBACK_MS` | 250 milliseconds | Navigation-data import busy-state feedback |

The first five are consumed by `admin-gallery-title-completion.js`, the next six
by `admin-settings-search.js`, and the last three by `admin-navdata-panel.js`
(copy/lookup) and `admin-navdata-update.js` (submission).
The previous local `MIN_COMPLETION_CHARACTERS` definition was removed.
Settings keeps additive token scoring, label tie-breaking and exactly the same
keyboard navigation. Navigation submission still waits for two animation frames,
then 250 milliseconds; there is no new network timeout, redirect or
confirmation.
The existing ordinary POST fallback was not converted or otherwise redesigned.

## Reviewed picker policy and PHP refactor status

| Owner / definition | Preserved value | Disposition |
| --- | --- | --- |
| Browser `GALLERY_PICKER_SEARCH_DEBOUNCE_MS` | 200 ms | Existing focused owner retained |
| Browser `GALLERY_PICKER_DISPLAY_DEPTH_LIMIT` | 8 path levels | Presentation-only clamp; full path still visible |
| Browser `GALLERY_PICKER_POSITIVE_ID_PATTERN` | `/^[1-9][0-9]{0,18}$/` | Exact decimal strings, no Number coercion; root is the separate explicit zero action |
| Core `GALLERY_PICKER_SEARCH_PAGE_SIZE` | 30 rows | Moved previously to `app/policy_constants.php` |
| Core `GALLERY_PICKER_QUERY_MAX_BYTES` | 1024 UTF-8 bytes | Same central owner |
| Core `GALLERY_PICKER_TITLE_MAX_BYTES` | 1024 UTF-8 bytes | Same central owner |
| Core `GALLERY_PICKER_PATH_MAX_BYTES` | 4096 UTF-8 bytes | Same central owner |
| Core `GALLERY_PICKER_TITLE_MAX_CHARACTERS` | 255 code points | Same central owner |
| Core `GALLERY_PICKER_PATH_MAX_CHARACTERS` | 1024 code points | Same central owner |
| Core `GALLERY_PICKER_JSON_MAX_BYTES` | 524288 bytes | Same central owner |
| Core `GALLERY_PICKER_HTML_MAX_BYTES` | 1048576 bytes | Same central owner |

The eight PHP symbols are in namespace `Gallery\Core`; model/service/controller
consumers use explicit `use const` imports and the dependency-free central file.
The browser receives the page-size policy through its existing prepared
`data-page-size` field, not a copied browser constant or an editable query
limit.
The follow-up moved the distinct server title constants from the service to the
same dependency-free Core owner, preserving their values:
`GALLERY_TITLE_COMPLETION_MAX_CANDIDATES=8`,
`GALLERY_TITLE_COMPLETION_SCAN_BUDGET=1024`,
`GALLERY_TITLE_COMPLETION_SIBLING_BUDGET=512`, and
`GALLERY_TITLE_COMPLETION_PAGE_SIZE=512`.
The service now imports all four explicitly, with no duplicate
Services-namespace
definitions. These are immutable application work ceilings, not configurable
deployment defaults: the service never read them from config.php or a form.
The 512-row sibling allowance suppresses fallback when unexamined siblings could
outrank it; SQL lookahead is not counted as an examined row.

The galleries model imports the Core page size as its default and clamps to
page size plus one, preserving the 512/513 default and defensive cap.
Standalone inclusion must provide Core policy before calls rely on that
default; do not rely on service load order. The SQLite fixture checks current
server limits, browser parity and bounded sibling-first truncation. Separate
service query/title admission remains independent.
[Original follow-up plan](https://github.com/klusik/PHP_gallery/blob/f9bcbcc899c8d82c9d2996d420d5f3aaf6f1734c/docs/FRONTEND_OPERATIONAL_POLICY.md#reviewed-picker-policy-and-php-refactor-status).

## Exact reviewed exceptions

| Reviewed source | Retained local values and reason |
| --- | --- |
| `admin-gallery-title-completion.js` | Five CSS selectors are private markup/event roles, now documented beside their owner. Zero-delay focusout cleanup is next-task ordering, not an operational wait. IME key code 229 and ASCII/Unicode matching expressions are compatibility rules, not timing policy. State counters, ranking comparator signs and empty sentinels remain ordinary algorithm syntax. |
| `admin-settings-search.js` | DOM roles, active-index -1, boolean/sort signs and empty-array initialization are state/algorithm details. requestAnimationFrame still schedules target highlighting after the local tab change. |
| `admin-navdata-panel.js` | Six-decimal coordinate formatting and the offscreen clipboard textarea position are presentation/legacy adapter behavior, outside this operational policy pass. No timeout was added to diagnostic lookup. |
| `admin-navdata-update.js` | Two nested animation-frame callbacks retain their ordering; readiness flags and ordinary POST behavior are unchanged. |
| `searchable-gallery-picker.js` | Prepared page size is server-owned; selection/cursor strings and root zero are protocol state. Map/observer ownership and generation counters are lifecycle state. No extra client page-size constant or unbounded fallback was introduced. |
| `gallery-picker-policy.js` | Existing debounce, depth and ID representation owner is already appropriate; no value or consumer changes in this pass. |
| `admin-language-selector-design.js` | Reviewed read-only. DESIGN_COLOR_PROPERTIES and DESIGN_PIXEL_PROPERTIES map editor fields to CSS variables, not global operational policy. Theme colors, percentages and local presentation fallbacks remain untouched. Their documentation findings remain visible. |

`admin-operations.js` and `gallery.js` were traced as import edges only, not
claimed as fully reviewed behavior modules.

## Broader lexical inventory, not semantic acceptance

Lexical candidates need semantic review. Scanners can miss lower-case
assignments, configuration maps, arguments, strings and complex syntax. A
module scan does not cover inline view scripts, CSS, PHP or generated/vendor
assets. Zero-delay cleanup remains next-task ordering without scanner exemption.

## Import/cache handoff and verification

Use [the revisioned import contract](../public/assets/AGENTS.md#imports-request-lifecycle-and-presentation)
from the policy asset through every affected import and re-export.
The registered picker browser fixture, the title fixture and the title
benchmark admit the policy asset in their isolated routes. The benchmark
records the policy and consumer source digests. For focused diagnosis:

```text
node tests/frontend_operational_policy_test.mjs
```

It imports the real policy exports and executes current
title/Settings/navigation
consumer bodies in disposable DOM/timer seams. It checks exact unchanged values,
attached policy documentation, no policy runtime dependencies, code-point title
admission, debounce/deadline/result cap, Settings ranking/result cap/highlight,
clipboard feedback, short identifier rejection, two paint frames before delayed
submission, and import cache revisions. It is a Node seam, not browser
acceptance.
Parent registration is `'frontend_operational_policy_test.mjs' => []`, not
`browser => true`.

This Node/source evidence does not establish current Chromium, central
qualification, real transfers/database, or no-script acceptance. Earlier
picker evidence is in [GALLERY_PICKER.md](GALLERY_PICKER.md).

<a id="changed-paths-in-this-frontend-pass"></a>
<a id="follow-up-bounded-batch-gallery-migration"></a>

## Gallery migration transport policy

The focused `gallery-migration-policy.js` supplies the exact client values
below. Preserve both the consumer and entrypoint revision edges.
| Definition | Meaning and value |
| --- | --- |
| GALLERY_MIGRATION_DEFAULT_RECONNECT_SECONDS | 30 seconds, only the absent/invalid-input fallback |
| GALLERY_MIGRATION_MIN_RECONNECT_SECONDS | 5-second browser lower bound |
| GALLERY_MIGRATION_MAX_RECONNECT_SECONDS | 300-second browser upper bound |
| GALLERY_MIGRATION_PACKAGE_ATTEMPT_LIMIT | 6 total transfer attempts, including the first; at most 5 resends |
| GALLERY_MIGRATION_STATUS_PROBE_LIMIT | 4 target-status probes per interrupted transfer |
| GALLERY_MIGRATION_STATUS_PROBE_DELAY_MS | 1500 milliseconds between probes, with no initial wait |

The reconnect input remains administrator-selected, with the existing parseInt
behavior and clamp. The 30-second fallback is not a forced setting or a newly
writable configuration default. The existing PHP reconnect owner and rendered
5/300 form bounds were traced read-only; moving those independent server
definitions is not included. The existing browser zero/negative clamp and
PHP nonpositive fallback differ; this refactor does not silently reconcile them.

Operational retry order is unchanged: after each failed package request, inspect
target receipt before deciding whether to resend. A confirmed package stops
resends. When all status observations fail, the existing error exits the
transfer
instead of guessing receipt state. Cancellation still stops the next attempt.
The local canonical mutation envelope/event is untouched.

Keep unit conversion, loop/progress state, request vocabulary and progress
presentation local to the consumer.

<a id="follow-up-verification-and-changed-paths"></a>
<a id="changed-declaration-gate-and-quick5-follow-up"></a>

Use the registered Node migration fixture for exact inputs, fallback parsing,
probe timing, six attempts, confirmed versus unknown receipts, cancellation
and policy asset imports. Keep authenticated transfers separate.

<a id="follow-up-bounded-tranche-report-requests"></a>

## Report request policy

`admin-interaction-policy.js` owns the immutable browser defaults below.
The report endpoint owns validation, batch size and durable work.

| Definition | Preserved value and units | Exact behavior |
| --- | --- | --- |
| `ADMIN_GALLERY_REPORT_DEFAULT_TELEMETRY_DAYS` | 30 days | Absent, empty or non-finite selector fallback; selected values still win |
| `ADMIN_GALLERY_REPORT_MIN_TELEMETRY_DAYS` | 1 day | Lower browser input clamp, not retention policy |
| `ADMIN_GALLERY_REPORT_MAX_TELEMETRY_DAYS` | 3650 days | Upper browser input clamp, not permission for server work |
| `ADMIN_GALLERY_REPORT_REQUEST_ATTEMPT_LIMIT` | 4 total attempts per action | Includes the initial request; at most three resends |
| `ADMIN_GALLERY_REPORT_RETRY_BASE_DELAY_MS` | 750 milliseconds | First retry delay, with no initial wait |
| `ADMIN_GALLERY_REPORT_RETRY_BACKOFF_FACTOR` | 2 dimensionless | Subsequent waits remain 1500 and 3000 ms, without jitter |
| `ADMIN_GALLERY_REPORT_RETRYABLE_HTTP_STATUSES` | Frozen HTTP codes 408, 429, 500, 502, 503, 504 | Only these HTTP failures retry; transport rejections retry independently |

Start and step requests send only the CSRF marker, action and telemetry window.
The controller defaults absent batch size to Core
`ADMIN_GALLERY_REPORT_DEFAULT_BATCH_SIZE` (250); its server clamp remains
authoritative. The browser no longer duplicates or overrides that work default.

Retry ordering and response semantics are preserved. Successful or non-retryable
HTTP responses return immediately; the fourth HTTP response is returned even if
unsuccessful, and a fourth transport rejection keeps its original error
identity.
JSON-decoding errors are not retried. Requests remain serial, reusing the same
FormData on retry. There is no new deadline, overall job-step budget,
Retry-After
handling, status probe, jitter or cancellation behavior. These are explicit
limits
of this policy-only refactor, not claims that a whole job is time-bounded.

Window input keeps the existing Number conversion, including fractional values
and whitespace-to-zero followed by the one-day clamp. Browser bounds do not
replace PHP validation. Download headers and the existing JSON/HTML response
adapter are unchanged. The expected consumed response fields now have a named
JSDoc shape; this documents the contract without claiming runtime schema
validation.

Reviewed local exceptions remain local: loop zero/one counters and final-attempt
offset; progress 0/100 and decimal precision; byte-format base 1024, display
units
and precision thresholds; DOM roles, action/status/header vocabulary; per-panel
WeakMap object-URL ownership. These are algorithm, protocol or presentation
details, not additional global operational knobs. No download or renderer
behavior was redesigned.

### Report cache edges and verification

Use the [revisioned import contract](../public/assets/AGENTS.md#imports-request-lifecycle-and-presentation).
The plain Node report-policy owner covers seven report values, frozen statuses,
request windows, six retryable statuses, seven immediate refusals, four attempts,
750/1500/3000 ms waits, transport outcomes, final error identity, omitted batch
fields, preserved CSRF/action/window fields and completed HTML or invalid JSON
replies. The shared policy fixture expects all 21 documented exports. Run
authenticated report, real database and browser checks at their own boundaries.
