# Browser and public asset instructions

- Apply this scope to browser code, matching PHP markup, routes and regression
  expectations. Use [app rules](../../app/AGENTS.md) for panel mutations/routes
  and [fixture rules](../../tests/AGENTS.md) for browser harnesses.
- Use [authoring preflight](../../TESTING.md#agent-execution-rule) and affected
  JS/browser owners. Run disposable fixtures and record unavailable coverage.
- Use the catalog's [CSS owners](../../docs/UI_COMPONENT_CATALOG.md#families-and-examples),
  [maintenance rules](../../docs/UI_COMPONENT_CATALOG.md#maintenance-contract)
  and [specializations](../../docs/UI_COMPONENT_CATALOG.md#specialized-production-contexts).
- Reuse `.lightbox-help-panel` and `gallery-modules/public-modal-lifecycle.js`
  where applicable. Apply [panel](../../docs/ADMIN_DESIGN.md#contextual-panel-reference),
  [dimension](../../docs/ADMIN_DESIGN.md#component-dimensions) and
  [forced-colors](../../docs/ADMIN_DESIGN.md#forced-colors-behavior) contracts.

## Web UI contract

Before any visible public or Admin change, read and apply relevant
[Admin design sections](../../docs/ADMIN_DESIGN.md) and follow the
[browser review rules](#production-browser-review).

- Use compact translucent media-player/WinApp styling, restrained rounding and
  accents, and transparent actions. Never use dominant large blue CTAs with
  white text. Keep Admin text, labels, links and controls free of underlining.
  Preserve distinct public styling.
- Keep Admin dense with compact tables, single-line records, horizontal settings
  groups and minimal headings. Avoid framing each control, simple action or
  record. Use desktop/ultrawide working width and retain focused-task layouts.
  On mobile, prioritize the main task and expose secondary controls on demand.
- Consult the [component catalog](../../docs/UI_COMPONENT_CATALOG.md) and identify
  the canonical owner before adding visible controls. Extend it with reusable
  variants. Feature CSS can place and size controls but must not copy their
  colors, surfaces, typography, borders, rounding, icon sizes or states. Use
  existing semantic Theme tokens in light and dark.
- Keep native HTML buttons, links, forms, tab, radio and dialog semantics.
  Reuse project icons, including `view_admin_menu_icon()` where applicable.
  Preserve meaning, labels, states and accessibility when moving actions.
  Icon actions need localized accessible names, appropriate tooltips and visible
  focus. Keep visible focus, keyboard activation, Escape and focus return per
  component lifecycle.
- Use standard compact switches for binary Admin preferences in normal themes.
  Keep native checkboxes for row, file and item selection. Save ordinary binary
  preferences immediately with JavaScript, without a second Save. Keep explicit
  tasks and the no-JavaScript Save/POST fallback.
- Keep prescribed 44px minimum targets on narrow/coarse-pointer layouts. Anchor
  contextual help and notifications beside or below their trigger, with no
  blocking backdrop. Centered blocking dialogs require an explicit task need.

## Production browser review

- Verify real desktop and narrow browser layouts with served CSS and computed
  cascade, including legacy global overrides. Check colors, surfaces, fonts
  and readability in light and dark Themes.
- Compare identical content, locale, Theme and viewport at 100% zoom. Measure
  usable rows, control/header heights and effective content width.
- Have the implementer and an independent reviewer or review agent name reused
  owners, rule out duplicate visuals and compare production renderings. Resolve
  findings within scope without asking the user for routine signoff. Class
  names and isolated fixtures alone are insufficient.
- Keep stable focused computed-style/interaction assertions with existing
  owners. Retain [production cascade/viewport review](../../docs/ADMIN_DESIGN.md#implementation-review)
  and [contrast checks](../../docs/UI_COMPONENT_CATALOG.md#enforcement-and-verification).

## Imports, request lifecycle and presentation

- Document JavaScript callbacks with JSDoc callable syntax, such as
  `@param {function(number, string):void} onProgress`. Describe each argument.
- Apply all numeric policy fields to exported preset arrays and scalar timings.
  Capture native errors before cleanup and assign feedback after.
- On any revisioned JS byte change, including formatting, advance the owning
  import URL and complete upstream import/re-export chain. Update source/test
  expectations. Use `scripts/admin_import_contracts.php` for covered Admin
  relationships beyond historical URL literals. Preserve route/security assertions.
- Resolve form destinations from prepared endpoints or the `action` attribute
  when controls can shadow DOM properties. Test mounted/standalone forms
  through production coordinator and active loaders. Assert resulting public
  revision and retained editor nodes, beyond request completion.
- Use explicit value/label entries for presentation choices. Reserve literal
  `'page' => 'target'` maps for registered routes.
- Apply the [live filter lifecycle](../../docs/ADMIN_DESIGN.md#live-filter-request-lifecycle).
- Preserve viewport, scroll, page selection, expanded details, menus, focus
  and unsaved controls on routine refresh. Offer updates explicitly when they
  would move content.

## Public Thumbnail Renderer Guidelines

- Support both permanent renderer names in `public_thumbnail_rendering_mode`:
  `progressive` (default and invalid-value fallback) and `responsive` (legacy,
  complete server-rendered srcsets and no-JavaScript behavior).
- Do not introduce temporary, experimental, numbered or replacement names.
  Keep Default/Legacy labels UI-only. Never use them in keys, identifiers,
  classes, filenames, data attributes, tests or architecture names.
- Test both renderers after shared bundle, bounds, HTML, manifest, warm-up,
  card or lifecycle changes. Preserve gallery/password/NSFW access, media
  authorization, semantic server image markup, useful alt text and no-JS
  navigation. Keep progressive larger candidates inert until the bounded
  near-viewport scheduler admits them.

## Public Lightbox Zoom Guidelines

Keep one coordinated viewer and media authorization path. Preserve protected
previews, current-image identity, fullscreen pan and input-specific zoom. Run
the [Lightbox geometry, quality and browser contract](../../docs/BROWSER_LIFECYCLE.md#lightbox-zoom-and-media-ownership).

## Public SimBrief OFP Attachment Delivery

The dedicated PDF route authorizes the source gallery before opening media.
Keep its mount-aware same-origin URL, legacy compatibility, and indistinguishable
denial response. Follow [OFP route and verification rules](../../docs/SIMBRIEF_OFP.md#public-attachment-delivery-and-route-admission).
