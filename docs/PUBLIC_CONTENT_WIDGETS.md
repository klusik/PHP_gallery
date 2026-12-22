# Public content widgets

Implementation and operations reference for
[#126](https://github.com/klusik/PHP_gallery/issues/126).

## Supported behavior

Administrators manage independently authored widgets through **Admin Zone →
Appearance → Widgets**. A widget is a bounded, revisioned database record with a
stable 32-character hexadecimal ID. It can contain an optional title, Markdown
body, publication state, page scope, placement, source language, width,
appearance and ordering.

The source language labels the authored title and body in public markup; it does
not translate them. Admin saves accept only the maintained English, Czech,
German and Swedish language codes. Public reads use `lang="en"` when restored or
otherwise existing data has a missing or unsupported code, so optional language
metadata cannot hide otherwise valid published content.

Typical use cases are manually curated partner gallery links, useful resources,
announcements and credits. One widget supports several links with custom
captions and normal text. The feature is **not** a federation mechanism, remote
HTML embed, advertising popup or generic page builder.

Only these source content formats are rendered: escaped paragraphs and lines,
headings, bold/italic emphasis, ordered/unordered lists and links with safe
custom labels. Internal root/site paths and HTTP(S) URLs are validated before
writing, and again during output. External links opening a new tab have
`rel="noopener noreferrer"`. Raw HTML, iframe/script injection and executable
URI schemes are inert or rejected. The current editor does **not** upload widget
images/logos.

## Administrator workflow

1. In Appearance / Widgets, create a new draft and provide a title if desired.
2. Enter Markdown content using the native formatting toolbar. For example:

   ```md
   ### Partner galleries

   Browse other galleries:

   - [Aviation gallery](https://example.org/aviation)
   - [Our featured gallery](/index.php?page=gallery&id=12)
   ```

3. Choose `Homepage`, `Gallery pages` or `Homepage and galleries`. These page
   scopes are independent of placement.
4. Select `In page` or `Floating`, then choose a supported region/preset,
   appearance and panel width.
5. Inspect the **safe server-rendered Markdown preview**, the **advisory**
   desktop/tablet/mobile positioning map, and the protected **Home or eligible
   public root Gallery Theme preview**. The selected page is used by both the
   preview iframe and the warning map. A Gallery target is offered only when a
   listed public root Gallery passes ordinary visitor access checks without an
   administrator bypass; the current visitor-level NSFW acknowledgment may
   affect availability.

   The preview iframe loads controller-prepared same-origin production routes,
   so its eligible Home or Gallery markup, Theme CSS, grid, rails and footer are
   real. Its sandbox disables public scripts and forms. The sanitized unsaved
   draft is inserted into the selected public slot and saved order without
   persisting it, including the authored-language `lang` metadata used in
   visitor markup. Saved widgets use the public sort-order and widget-ID order;
   a new draft has no persisted ID, so its order among equal sort orders is
   provisional until save.

   If Home has no gallery grid, the preview preserves the after-grid slot ahead
   of content-bottom and floating zones. A newly previewed side rail uses the
   wrapper-scoped responsive stacking behavior of the public layout.

   **Floating preview boundary:** floating placement is simulated by Admin
   against that real iframe's measured viewport and protected controls. Admin
   uses the shared geometry reader, rectangle solver, rendered widget order and
   two-panel limit; public widget scripts do not run in the sandbox. If the
   viewport is unsupported, a panel does not fit, or the solver cannot find a
   safe position, the draft remains visible in its normal-flow zone.

   Directly drag a positioned floating draft in the protected Home/Gallery
   preview, drag or click the separate positioning map, or use arrow keys to set
   the same unsaved custom X/Y fields. Shift+Arrow uses larger steps and Reset
   restores bottom-right. Dragging updates only the editor draft; it does not
   save or publish. The separate positioning map marks approximate protected
   header/control areas and up to five published peer positions. It advises on
   top-edge/clamping, likely nearby collisions, the two-panel public floating
   limit and the public tablet/mobile flow fallback. These indications are
   nonblocking and cannot guarantee exact public coordinates or widget heights.
6. Click Save to persist. Switch publication state to Published only when
   content should become visible. Discard returns to the saved configuration.
   Duplication creates an independent **draft**, not a second automatically
   published overlay.
7. Test the actual public homepage/gallery with the selected Theme and a narrow
   viewport before calling visual appearance accepted.

No editor preview, drag, device toggle or visitor action writes a published
widget. Create/edit/duplicate/reorder/delete use administrator authentication,
CSRF checks and revision guards. A stale save keeps its old revision token while
preserving the submitted draft, so another Save cannot silently rebase and
overwrite the intervening edit; use the editor's reload/discard path before
saving against the newer revision.

### Publication lifecycle

`draft`, `published` and `disabled` are separate states. Only published records
are considered for public views. Deleted records do not render; fresh migrations
create an empty widget table and no public chrome. Published records are
selected only for the allowed public home/gallery page type, after the gallery
controller has performed its established access checks. Widgets must never
expose otherwise denied unpublished/private/password-protected/NSFW gallery
resources. The content itself is public when published; do not embed private
instructions, credentials or secrets.

### Page scope and in-flow placement

| Persisted slot | Meaning |
|---|---|
| `content_top` | Immediately after site navigation, before the page's primary content; never inside the navigation/header or hero |
| `content_bottom` | After the primary public gallery content, before the footer |
| `left_rail` | True layout column beside the primary content at sufficiently wide viewports |
| `right_rail` | True layout column beside the primary content at sufficiently wide viewports |
| `home_before_grid` | Homepage immediately before the gallery grid, preserving existing controls |
| `home_after_grid` | Homepage immediately after the gallery grid |
| `footer` | Within the established global footer flow without replacing its credits |

For `all`-scope widgets using a homepage-grid position on a gallery-detail page,
the resolved location falls back to `content_bottom` once. A saved homepage-grid
slot may remain stored as an **inactive** flow preference while the widget uses
Floating mode on gallery pages. The gallery-only restriction is enforced when
selecting an **active** in-flow position, without unnecessarily discarding prior
placement configuration. Side rails are normal document-flow regions and stack
**after primary content** below 1080 CSS pixels or when the Theme-capped rail
container is at most 1140 CSS pixels wide. The width query is scoped to the rail
wrapper, so other public content and floating panels keep their existing layout
behavior. Multiple items in one region render in saved order. Empty regions emit
no wrappers.

### Floating placement and accessibility

The public placement owner also reacts to size changes of widget content and
protected controls, including an expanded Gallery picture-manager toolbar, and
to completed font loading. These changes reuse the coalesced placement solver
without waiting for a visitor scroll or window resize. Browsers without
`ResizeObserver` retain viewport/scroll recalculation and the original
server-rendered article; no content or navigation depends on observer support.

The stored mode `floating` accepts `top-left`, `top-center`, `top-right`,
`middle-left`, `middle-right`, `bottom-left`, `bottom-center`, `bottom-right`
and `custom`. Custom X/Y are normalized integer permille values from 0
through 1000. Panel width is bounded from 180 through 480 CSS pixels.

The server **always** emits one safe widget article in the initial HTML, in a
non-obstructive normal-flow fallback location. Visitor JavaScript may enhance
that same instance to a viewport-fixed panel only when horizontal viewport size
is at least 960 CSS pixels, visible height is at least 620 CSS pixels, browser
zoom is within the supported range and the panel fits. A maximum of **two**
panels float simultaneously. The browser geometry solver clamps them inside the
usable viewport, checks protected header, Home action, Gallery hero action,
back-to-top and other visible control rectangles, and tries bounded
nonoverlapping positions. Floating panels use a lower stacking layer than the
standard public lightbox. Unsupported, oversized or conflicting panels remain in
their original flow position. The implementation does not support arbitrary
z-index or visitor drag-to-save.

Floating panels include a keyboard-reachable Close button with the existing
translated public close label; it hides only the current article in the current
page view. When activation hides the focused article, focus moves without
scrolling to the next visible floating Close button in document order, wrapping
among the remaining floating controls. If none remains, focus moves to the next
visible page control after the article, wrapping to the first visible page
control when needed; when the page has no eligible control, the browser retains
its normal document focus fallback. No analytics, cookie, identity tracking or
persistent setting is involved. JavaScript disabled means all authored
links/text remain accessible in that single original HTML instance. The built-in
CSS supports long text/URLs, focus outlines, Theme text colors and responsive
sizes. Public floating geometry protects the Home search control along with the
header, Home actions, Gallery hero actions, back-to-top and other visible
controls. The registered Chromium fixture checks native Tab/Enter/Space
dismissal and focus continuity as well as standard-lightbox stacking and hit
testing; real hardware/device and broader overlay journeys remain separate
acceptance work.

## Multilingual content

Administrative controls and known field-specific validation failures are
translated using the maintained EN/CS/DE/SV catalogs. Unknown error messages
receive a translated generic fallback rather than leaking internal details.
`source_language` labels the authored widget title/Markdown. The current
database record stores **one authored version**, not four translated variants. A
visitor using another interface language sees the original authored text rather
than a fabricated translation. A per-language authored content editor or richer
fallback chain is future work; publication does not require a translation.

## Persistence and MVC ownership

| Layer | Files and responsibility |
|---|---|
| Migration | `database/migrations/202610100001_public_content_widgets.php`; append-only, empty initial table |
| Model | `app/models/public_content_widgets.php`; SQL, ordered published selection, atomic writes/reorder and revision checks |
| Service | `app/services/public_content_widgets.php`; allowlists, input normalization, safe Markdown/URL rendering, page-scope and position planner |
| Controller | `app/controllers/admin_public_widgets.php` for authorized mutation and preview; `app/controllers/public_gallery_home.php` and `public_gallery_page.php` for public view-model preparation |
| View | `app/views/admin_public_widgets.php`, `app/views/public_content_widgets.php` and the existing public gallery and layout views; no SQL |
| Browser | `public/assets/gallery-modules/admin-public-widgets.js` only enhances the Admin editor; `public-content-widgets.js` enhances already published visitor markup |
| Styles | `public/assets/styles/admin-public-widgets.css` and `public-content-widgets.css`; stable `.public-content-widget` and `data-public-widget-id` hooks |

Widgets use the ordinary installation database and should be backed up with it.
The real Theme Appearance HTTP workflow asserts that a save preserves the
complete widget-table row snapshot; application-upgrade retention remains a
separate acceptance concern. No Composer package or browser localStorage
persistence is required.

## Tests and qualification

The registered no-database contract owns migration shape, seven normalized
flow regions, defaults, valid floating anchors, internal/HTTP(S) URL policy,
unknown modes and early non-public refusal. Keep real MySQL/MariaDB
transactions, independent connection stale refusal and authenticated HTTP
save/preview authorization in their separate registered owners.

Use the existing central audit. The isolated placement fixture exercises
CSS portrait/landscape, visual-viewport scale fallback/recovery, native modal
above widgets and protected-toolbar expansion without synthetic viewport events.
Emulation does not prove physical rotation, browser zoom or assistive technology.

| Fixture | Coverage |
| --- | --- |
| `tests/public_content_widget_contract_test.php`, `public_content_widget_markdown_test.php` | Persistence/URL/state and safe formatting. |
| `tests/public_content_widget_public_render_test.php`, `tests/public_content_widget_page_composition_test.php` | Production SSR targeting, unpublished/malformed suppression, escaping, unique IDs, normal-flow fallback, Home-to-Gallery slot translation, exact zone/footer/content order, sorted Home peers, same-anchor floats, both rails and no empty wrappers. |
| `tests/public_content_widget_public_browser_test.mjs`, `tests/public_content_widget_floating_test.mjs` | Desktop, 768×1024 tablet and 390×740 mobile. Tablet keeps each widget once in visible flow with reachable links/no horizontal overflow. Check native lightbox stacking/hit tests, independent wheel scrolling and both boundaries, keyboard Close, safe-area bounds, presets/custom geometry and hero clearance, collision fallback, and Theme-capped rail stacking without altering another widget's viewport-fixed behavior. |
| `tests/public_theme_width_composition_browser_test.mjs` | 56 real page/mode/width combinations, four modes and seven viewports: rails/content/pager/footer, long values/overflow. Actual Home search precedes `home_before_grid`; real progressive module against loopback JSON exercises all four phases and clear. No visual or hit overlap. Real pager page three keeps widget/pager/grid order and replaces cards. Substituted search does not qualify live controller/index, full overlay/access or alternate Theme overrides. |
| `tests/public_content_widget_db_workflow_test.php` | Owned disposable MySQL/MariaDB, missing-ledger existing table, `run_migrations_bounded(1)` records only that migration, no remaining work, with draft/published/disabled, placement and visibility unchanged. Reject failed ledger insert after replay-safe DDL, no false applied marker/state change; remove constraint and retry, restoring original ledger timestamp on cleanup. Independent PDO, CRUD, stale placement/width and stale delete refusal, draft duplicate, atomic reorder. Checkpoint-failure case requires exact hosted qualification. |
| `tests/public_content_widget_admin_http_workflow_test.php` | Real Theme setting save preserves every widget column. Anonymous/CSRF denials for create/save/duplicate/reorder/confirmed delete, authenticated no-store read-only Markdown preview, unsafe `javascript:` refusal with retained draft, PRG/reload, publish/disable/republish and anonymous Home visibility, all-pages suppression on private/password/NSFW Gallery, draft duplicate and stale reorder/edit/discard/delete. |
| `tests/gallery_workflow_browser_test.php` | Authenticated owned application: unsaved draft before Home grid, Gallery `content_bottom` fallback, desktop clearance and in-flow at the configured 768×1024 and 390×740 iframe sizes. Digest unchanged. |
| `tests/public_widget_persistence_browser_test.php` | Owned application and DB. Actual toolbar and locale changes EN/CS/DE/SV during unsafe unsaved draft, translated Preview, submit retains title and exact draft on Czech refusal, no digest change. Correct/save/edit/discard restores saved content. Publish/reload then serve actual anonymous Home/Gallery, dynamic cache headers and one match per document. The same SSR stays in flow in scriptless frame, becomes fixed with production assets at desktop and returns to mobile flow. After logout navigate actual routes, check real Gallery zoom/navigation/native fullscreen stacking with production lightbox. Delete token-owned row and restore baseline digest. New route/header/full-document assertions need exact hosted results. |
| Persistence standalone preview and Lightbox readiness | Real AJAX Preview without saving verifies Czech refusal and success, formatted safe link/title rendering, unchanged Admin URL/source language/DB digest. Exact hosted results remain required. Each poll reads the connected `data-lightbox-img`; require positive natural dimensions. Bounded timeout evidence keeps preview/full status and byte totals, source type and decode state without URLs. |
| `tests/public_content_widget_localized_errors_test.php`, `tests/public_content_widget_editor_localization_test.php` | Real EN/CS/DE/SV validation response with preserved key order, labels, list summaries, placement/appearance/mobile choices and source-language options. |
| `tests/public_content_widget_missing_schema_test.php`, `tests/public_widget_admin_missing_schema_test.php` | Synthetic storage failures through real Home/Gallery reader/planner leave all regions empty with no disclosed SQL. Theme Widgets Admin view remains usable and GET read-only; CSRF-valid create/save/confirmed delete refuse with safe error and closed transactions. |
| `tests/public_content_widget_admin_position_test.mjs`, `public_content_widget_admin_browser_test.mjs` | Pointer/keyboard/Reset, authored locale, protected sandbox Home/Gallery unsaved draft and shared ordering, hero collision and host-narrowing geometry, dismissal, narrow flow fallback. Trusted mouse and emulated touch update unsaved X/Y; safe native link activation prevents navigation/submission. Keep native button/modifier support, trust Ctrl-click/middle auxclick, empty-Home after-grid order and wrapper-scoped wide/narrow rail and last-rail cleanup assertions. Newly authored scope requires exact hosted qualification; isolated fixtures do not qualify physical mobile or complete integration. |

Run GitHub Actions candidate preparation and the full required matrix on the
authorized feature branch. Check the **exact final prepared head SHA**, not an
older green commit. A green earlier checkpoint does not qualify later code or
documentation changes.

## Known limitations and required follow-up

The Admin position map provides localized **advisory** protected-zone and
other-published-widget warnings. A sandboxed iframe with public script execution
disabled previews the real Home page or a controller-selected, publicly listed
root Gallery that passes visitor access checks without an administrator bypass.
It projects the current sanitized draft into that page's actual rendered Theme
layout and saved widget order without saving or publishing it, including the
selected authored-language `lang` metadata. Saved widgets use the public
sort-order/ID ordering; a new unsaved widget's tie position remains provisional
until it receives an ID. Floating placement in this preview uses measured iframe
geometry and the same ordered public solver. A per-document hidden probe reads
the four CSS `env(safe-area-inset-*)` values on each geometry pass; the existing
16px margin remains outside each inset, and the usable panel width shrinks by
both horizontal insets. Admin uses these same inset-adjusted bounds. Unsupported
values default to zero; a safe-area-constrained width below the existing 180px
minimum, unsupported viewport or unresolved placement keeps the widget in normal
flow.

[Fixture ownership](#tests-and-qualification) details real/disposable PHP,
DB and Chromium evidence. Two-session stale saves refuse changes to content
and publication state. Missing-schema create rolls back and all tested refused
Admin requests leave no open transaction. Public Close uses native Tab,
Enter and Space, accessible name/outline and focus continuity to the next
floating Close or page navigation control. It dismisses one article and
preserves URL, scroll, cookies and browser storage. Keep safe-area bounds and
native wheel/edge chaining tests.

Isolated Admin Chromium substitutes local Home/Gallery markup and routes.
Disposable source-copy journeys do not establish deployment, physical-device,
native-dialog/access, wider keyboard, assistive-technology, browser zoom or
complete overlay and Theme-width/override/header/rail/grid/footer acceptance.
Provider backup/restore, CMS upgrade, richer authored localization and image
uploads remain open. Position warnings are advisory and use the measured
viewport and production 12px clearance; protected iframe simulation has
separate live-page/device coverage. Keep the remaining child issues under
[#126](https://github.com/klusik/PHP_gallery/issues/126) open until evidenced.
