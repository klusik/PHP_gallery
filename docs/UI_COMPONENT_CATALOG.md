# Web UI component catalog

Catalog version 1.3.0

Open **Admin → Theme → Component Library** to inspect production controls on the
built-in Admin palette or disposable light and dark samples. The route is
`/?page=admin_theme&components=1`. It uses the regular Admin authorization and
accepts GET. The catalog has no save form, fixture upload, or domain action.
Expandable usage notes contain the rendered HTML, owner and token references.
Use [ADMIN_DESIGN.md](ADMIN_DESIGN.md) for visual requirements.

## Ownership and precedence

Theme → Appearance → Advanced appearance can set shared component density,
control height, radius, panel transparency and elevation. The default emits
no overrides. Density adjusts field and surface padding. The roomy geometry
preset makes canonical desktop controls 32 px high and retains the 44 px
narrow/coarse minimum. The opacity override applies to translucent surfaces.
Photographic surfaces retain their dedicated contrast treatment. The catalog
renders saved presets with its active, light and dark palettes.

`ui-tokens.css` owns the built-in canvas, ink, panel, controls and typography on
the Admin document root. On public documents, `base.css`, the generated Theme
stylesheet and public Custom CSS supply the palette inputs. Both contexts use
the same semantic roles and canonical component CSS. PHP views choose semantic
elements and variants. Each feature owns its layout, domain state and requests.

| Role | Token and source |
| --- | --- |
| Text and secondary text | `--ui-text` and `--ui-text-muted` alias `--ink` and `--muted`. |
| Surface and divider | `--ui-surface-bg` and `--ui-border` alias `--panel` and `--line`. Subtle mixes 5% foreground into the panel. Translucent uses 42% panel opacity. The photo variant uses 82% panel opacity to protect text contrast against a variable background. The blur variants use the solid panel when filtering is unavailable. |
| Fields | `--ui-field-bg` uses `--field`. `--ui-field-border` mixes the Theme foreground into the fill to make the control boundary visible. |
| Action, focus and error | `--ui-accent` follows `--accent`. `--ui-focus-ring` blends accent with foreground. `--ui-danger` blends the error color with foreground for the current palette. |
| Feedback accents | `--ui-feedback-positive` and `--ui-feedback-caution` tint a boundary. The message keeps `--ui-text` on its Theme surface. |
| Geometry | `--ui-control-height` is 28 CSS pixels, `--ui-touch-height` is 44 CSS pixels. The two radii follow `--radius` up to 8 CSS pixels. Surface padding and elevation are owned by the shared surface. |

`shared_layout.php` selects one of two base stylesheet lists. Anonymous public
and Admin anonymous preview use the public list. Standalone Admin and authenticated
public use the Admin list, with public-only shared assets added for the latter.
Mounted Admin content inherits the document stylesheet list of its authenticated
host. Lists start with `base.css`, `ui-tokens.css`, and the shared family owners.
They then load context CSS, including `public.css`, the existing button owner,
Admin and side-panel rules where applicable, and the late switch owner.
Viewer Collections also loads `ui-table.css` before `public.css` for its record
list. The common visitor stylesheet set stays available to galleries and Home.

The public URL builder appends installed `custom.css`, generated `theme_css`
and the mobile stylesheet. The public view appends the digest-versioned
`custom-overrides.css` last. Public preview URLs retain their authorized
preview and audience context. Standalone Admin receives the built-in stylesheet
list and `admin-document` root. The layout controller admits neither public CSS
source to that document. The shared header supplies the separately configured
Admin side-panel animation duration from its bounded preference.

The cinematic Admin aliases resolve against the active document palette.
The Component Library rebinds those aliases and shared semantic roles on
`data-ui-theme-scope` for its built-in examples. Keep arbitrary public CSS in
the existing sandboxed public visual editor or isolated draft iframe. The
miniature Appearance preview uses the prepared public Theme values. An editor
mounted in a public gallery keeps that host's document context and assets.

### Admin workspace composition

Use the shared `admin-workspace-header` layout for the title, a short useful
description and contextual actions. Actions wrap beside the title as space
allows. Use one standard `ui-surface` for a content boundary, a quiet divider
or flat treatment for ordinary groups, and a subtle surface when a nested
section needs its own boundary. Canonical controls own field fills and focus.
Use elevation for overlays and persistent floating actions. Reserve accent and
feedback colors for their semantic states. Tables keep neutral ordinary rows,
a subtle heading/hover treatment and a focus-colored selection marker.

| Workspace | Composition |
| --- | --- |
| Dashboard | Fluid metrics and task summaries with one main heading. |
| Management | Fluid filters, table and bulk actions. Scroll wide data inside the table region. |
| Form | Use `admin-workspace--form` for a centered form up to 74 rem. Let related fields wrap naturally. |
| Settings | Use `admin-workspace--settings` where the preference grid benefits from a 90 rem limit. Dense Features tables use the working width for up to three columns. Give each related group one frame and use dividers between rows. |
| Operational | Fluid status, reports and diagnostics, with actions near the relevant job. |
| Focused task | Use `admin-workspace--focused` for a task up to 42 rem. Keep any existing disclosure and confirmation in the task flow. |

Choose widths for the work. Preserve prepared markup, keyboard focus,
localized labels and the feature's existing action and fragment contracts.

## Families and examples

| Family | Status and owner | Use and accessibility |
| --- | --- | --- |
| Buttons and icon actions | Canonical `ui-button.css`; `view_admin_menu_icon()` in `app/views/admin_ui.php` | Use a button for actions or a link for navigation. Use `.ui-button--secondary`, `.ui-button--quiet`, `.ui-button--danger`, and `.ui-button--icon` as appropriate. Name icon-only controls and keep native `disabled`, `hidden` and focus. Legacy `.button` still works. |
| Binary preferences | Canonical `.ui-switch` in `ui-switch.css` | Use a native checkbox with a full clickable label. Checked, disabled, mixed, focus and forced-colors rendering remain with the switch. Selection checkboxes keep native checkbox presentation. |
| Native fields | Canonical `ui-field.css` and `view_ui_field()` in `app/views/ui_components.php` | Match label `for` to control `id`. Use `required`, `readonly`, `disabled`, `aria-invalid` and `aria-describedby` as appropriate. Use text, search, email, password, URL, number, select or textarea. Keep sliders, color/file inputs and date widgets under their specialist owners. |
| Surfaces | Canonical `ui-surface.css` and `view_ui_surface()` | Select flat, subtle, translucent, elevated or photo-backed media. Keep specialized content, media crop and responsive grid with the feature. |
| Contextual help | Canonical `ui-help.css` and `view_ui_help()` | Give the unboxed question mark an accessible name and relation to its panel. Keep native details where needed for fallback. Settings owns positioning of its native popovers. The Theme workspace positions and enhances its own and the catalog's native fallback with light dismissal. |
| Disclosure | Canonical `ui-disclosure.css` and `view_ui_disclosure()` | Use `details`/`summary` for secondary material in flow. Use `ui-disclosure--flat` for a nested group within an existing surface, with one divider and the same summary target. Native open state keeps body content out of the tab order until requested. Menus and modal dialogs retain their own lifecycle. |
| Feedback and status | Canonical `ui-feedback.css`, `.ui-feedback` with `data-ui-state` | Use plain inline feedback beside the operation. Use `.ui-feedback--notice` for a message that needs a distinct surface. Keep one stable polite status for asynchronous updates. Reserve `role="alert"` for an urgent result or validation that needs attention. |
| Progress | Canonical `ui-progress.css`, `.ui-progress` with a named native `progress.ui-progress__bar`; `.ui-progress__bar--thin` is the 3 px schedule variant | Supply a measured value and a finite positive maximum. Omit `value` during unmeasured preparation, recovery or confirmation. The steady pattern works with reduced motion. Update counts without repeating a live announcement on every tick. |
| Modal dialog | Canonical `ui-dialog.css`, native `dialog.ui-dialog` with `.ui-dialog__title`, `.ui-dialog__body` and `.ui-dialog__actions` | Use `aria-labelledby` to reference the title, give focus a safe initial target and keep Escape and focus return under the native lifecycle. Use `.ui-dialog--anchored` for the native editor positioned next to the object it edits, with a translucent surface and transparent scrim. Feature code retains deliberate dismissal restrictions. |
| Tabs and segmented controls | Canonical `ui-tabs.css`, `.ui-tabs`, `.ui-tabs__item`, and the `--nested` or `--segments` modifiers | Connect each tab to its tabpanel, track `aria-selected` and retain roving focus. Real sort destinations use anchors with `aria-current`. Mutually exclusive local choices use native radios and `.ui-tabs__radio` beside the visible `.ui-tabs__item`. |
| Navigation and breadcrumbs | Canonical `breadcrumbs.css`, `view_render_breadcrumbs()` and `view_render_pagination_controls()` | Give the navigation landmark a label and keep destinations as `.ui-navigation__link` anchors. Use `.ui-navigation--pagination` for 32 px desktop and 44 px touch controls. Passive current or unavailable positions use `.ui-navigation__position` and `aria-current="page"` or `aria-disabled="true"`. Breadcrumbs use an ordered trail and the existing Theme style presets. |
| Tables, lists and row tools | Canonical `ui-table.css`, `.ui-table`, `.ui-list` and `.ui-table__actions` | Use `th scope="col"` for column headings and `th scope="row"` with `.ui-table__row-heading` for row headings. Keep native cells and selection. Use a list for linked records and place named button actions in the row action group. |
| Chips, badges and public tags | Canonical `ui-chip.css` and `public_tags.php` | Use `--link` on anchors, `--metadata` on plain text, `--overflow` on a passive marker and `--disclosure` on summary. Named Admin remove buttons, listbox options and badges use their corresponding `.ui-chip-*` parts. |

Use `.ui-dialog__description` on supporting text that normally uses a muted
foreground outside a dialog. In a dialog, the text uses the Theme foreground
paired with the dialog surface. The shared button owner uses that foreground
for dialog actions and uses the action border to communicate emphasis.

Shared buttons, fields and disclosure summaries use `--ui-control-height`.
On touch, `--ui-touch-height` provides a floor. A renderer may place the
16 px button glyph inside a direct decorative wrapper to swap icons with
native `hidden`, as Music Manager does for the contextual Play action.

```html
<div class="ui-field">
  <label class="ui-field__label" for="contact-email">Email</label>
  <input class="ui-field__control" id="contact-email" name="email"
         type="email" required aria-describedby="email-hint">
  <p class="ui-field__description" id="email-hint">We send a confirmation here.</p>
</div>
<details class="ui-disclosure">
  <summary class="ui-disclosure__summary">Other languages</summary>
  <div class="ui-disclosure__body">Translation fields</div>
</details>
```

A placeholder alone leaves the field without a persistent label. A clickable
`span` lacks native action semantics. A styled disclosure around a destructive
submit does not provide modal focus management. Use the family whose behavior
matches the interaction.

Use `info` for context, `working` and `saving` for pending work, `unsaved` for
a draft, `waiting` for a temporary block and `recovering` for automatic recovery.
Use `uncertain` when an operation may have committed without a verified outcome,
`saved` or `success` after confirmation, `warning` for a consequential but
nonblocking condition, `error` for a definitive failure and `decision` when
a next step requires a choice. The feature supplies localized messages and
decides when to update each region.

```html
<p class="ui-feedback" data-ui-state="saving" role="status">Saving…</p>
<div class="ui-progress" data-ui-state="transferring">
  <p class="ui-progress__label" id="archive-progress">2 of 5 files</p>
  <progress class="ui-progress__bar" aria-labelledby="archive-progress"
            value="2" max="5"></progress>
</div>
<dialog class="ui-dialog" aria-labelledby="review-title">
  <h2 class="ui-dialog__title" id="review-title">Review dispatch</h2>
  <p class="ui-dialog__body">Check the prepared flight details.</p>
  <div class="ui-dialog__actions">
    <button class="ui-button ui-button--secondary" type="button" autofocus>Cancel</button>
  </div>
</dialog>
```

Use the native modal for blocking interactions. The visitor notification
popover, mounted Admin drawer, contextual help, disclosure, menus and
specialized full-screen media viewers retain their respective semantics and
lifecycles. The existing public modal lifecycle still handles its own layers.

## Early migration checkpoints

These records describe the initial pilots. The Stage 5 audit below records
subsequent rendered consumers and current compatibility paths.

| Surface | Migrated owners | Scope kept with the feature |
| --- | --- | --- |
| Admin Settings | `admin_settings.php` uses canonical fields, surfaces, inline drafts, validation and save receipts. The save bar uses shared buttons and surface. The receipt and validation use the active Theme. | `admin-settings-workspace.js` owns save, refresh, draft and popover positioning. The layout styles keep the section grid, save-bar placement and no-popover fallback. Mobile connection operations retain their specialized feedback. |
| Gallery editor | `admin_gallery_edit_tabs.php` uses the shared identity surface and title/description/tags controls. `admin_gallery_forms.php` uses canonical translation fields and disclosure. `side-panel.css` keeps flow and translation column layout. | Side-panel mount, focus, mutation and scroll behavior are unchanged. `tag-suggestions.js` moves the same native tag entry into its dynamically created listbox and owns its pills. Date and media editors keep their specialized appearance and controls. |
| Public viewer sign-in | `viewer_accounts.php` uses labelled email/password fields, a subtle panel, the native required controls and a switch with its existing description. | POST, CSRF, autofill, session handling and recovery stay with the viewer feature. Other viewer and authentication forms are future migration candidates. |
| Download | `public_gallery_pages.php` renders the canonical native dialog, status, warning and measured progress. Shared styles replace its surface, track and action flex rules. | `gallery-download.js` owns manifest, save selection, archive lifecycle, stream and memory paths, cancellation and retry. File disclosure and contextual footer layout stay with the download. |
| Browser-assisted gallery upload | `admin-side-panel.js` creates shared progress and feedback in a mounted Admin upload. `admin-browser-upload.js` presents measured transfer and keeps diagnostic counts from the existing feature. | The upload queue, preparation, session identity, acknowledgment, retry and alternate upload paths retain their existing owners. |
| Viewer description | `public_gallery_lightbox.php` renders the shared native dialog, field, actions and feedback. | `lightbox.js` owns the current image, draft, scoped mutation, focus return and viewer position throughout fullscreen and scrolling. |
| SimBrief review | `admin_gallery_edit_tabs.php` renders the native review template with shared dialog and field presentation. | `admin-simbrief-description.js` mounts the selected template, validates the review and retains consent and dispatch behavior. The wide review grid and native date geometry are feature layout. |

Legacy consumers include the broad form and panel rules in `public.css`,
`admin.css`, `admin-layout.css` and `admin-cinematic.css`. The guards protect the
current opt-in pilots without retiring unrelated rules. `ui-feedback.css` gives
legacy `.notice` a paired Theme surface and foreground. The old `.notice` and
`.notice.is-alert` hardcoded colors in `public.css` are retired. Public tags in
`public_tags.php` and editable tags in `tag-suggestions.js` have separate presentational scopes.

## Stage 3 inventory

The baseline is `ce272bd945c5148fec1930f4fb87d75810c481eb`. Reproduce the
source inventory with `rg -n 'notice|<progress|role="status"|role="alert"|<dialog|role="dialog"' app/views public/assets/gallery-modules`
and locate each visual owner under `public/assets/styles`.

| Baseline mechanism | Owners and remaining cases |
| --- | --- |
| Static notices and empty states | Public viewer registration and account flows, Admin auth/chrome/dashboard, editor, music, logs, Theme and setup use legacy `.notice` or plain contextual text. Keep empty states close to their container. |
| Inline updates, save and recovery | `admin-settings-workspace.js` and `lightbox.js` own the migrated saves. `admin-dashboard-workspace.js`, Theme Appearance, search, smart filters, and mobile connections retain their own read, retry and autosave lifecycles. |
| Loading and progress | `.thumbnail-progress-bar` in `public.css` remains for gallery discovery, dashboard, gallery migration, media renamer, metadata organizer, consistency, render profiling and alternate uploads. Classify each indicator by the measured scope before migrating it. |
| Dialogs and confirmations | Download, photo description and SimBrief review use the shared native surface. Admin logs copy, Theme editor, browser confirmation prompts and specialized viewer/poster/PDF overlays retain their current owners. |
| Drawers and contextual controls | `admin-side-panel.js` and `admin-panel-lifecycle.js` own the editing drawer and its mount/refresh/focus state. Tag selection, help, visit notifications, disclosures and menus use their own native or specialized interactions. |

The initial Chromium capture showed `rgb(238, 244, 250)` inherited foreground
against `rgb(255, 243, 205)` on the viewer registration notice in the dark
palette. The same fixed fill was visible in the light palette. The download
fixture checks focus, hidden actions, the ZIP transfer and both Theme palettes.
The viewer and mounted upload fixtures exercise preserved editing and
confirmation state with disposable data.

## Stage 4 inventory

Use the immutable starting tree to reproduce the source audit.

```sh
git grep -n -E 'data-admin-(sub)?tabs|role="tab"|aria-(current|pressed)|breadcrumbs' \
  f860bf3903b3446bb240854ad81f443241b18e8f -- app/views public/assets/gallery-modules
git grep -n -E 'gallery-row-action|admin-tag-row|tag-selected-pill|tag-suggestions|\.tag\b' \
  f860bf3903b3446bb240854ad81f443241b18e8f -- app/views public/assets
```

| Surface | Migrated appearance and production owner | Behavior and remaining consumers |
| --- | --- | --- |
| Admin tabs and subtabs | `admin_chrome.php`, Admin Settings and the gallery editor use `ui-tabs.css`. The old appearance in Admin, dashboard, cinematic, drawer, media tabs and Theme subtab styles is consolidated in that owner. | Tab modules keep panel activation, drafts, keyboard movement and focus. Music Manager tabs retain their prepared URLs and Admin Logs uses native links to its subsections. Settings keeps a vertical layout on wide screens. The Admin sidebar keeps its existing navigation owners. |
| Segmented choices and public sort | Admin Media Renamer selects scope with existing native radios. The public date-sort preview uses the same visual treatment on real URLs, with its separate Save button. | Preview/history and authenticated Save retain their existing owners. Public layout switches for media, fullscreen, maps and music retain their feature-specific controls. |
| Breadcrumb trail | `breadcrumbs.php` and `breadcrumbs.css` keep the existing public/Admin authority and Theme style variants. The public hero text sizing now lives with the trail. | `breadcrumb_style_registry()` retains Theme defaults and per-gallery override behavior from #84 and #91. Header and sidebar navigation links are outside this migration. |
| Gallery table and Admin Tags list | `admin_dashboard.php` and `admin_tags.php` use `ui-table.css` for row, header and current/selected presentation. Edit and thumbnail actions use the shared quiet icon button and `view_admin_menu_icon()`. Empty lists use inline feedback. Tag types and tab counts use shared badges. | `admin-gallery-list.js` retains identity, sort, filtering, drag and selection. Checkboxes remain native. Sticky headers, columns and hierarchy rails are layout. Admin Tags links and `admin-tags-workspace.js` preserve filtering and editing. Logs, Trash, maintenance tables and the gallery editor image table remain inventory for Stage 5. |
| Cron Overview | `admin_cron.php` uses `ui-table.css`, shared quiet icon actions, status badges, canonical native `ui-disclosure.css` task details, and the canonical `ui-progress.css` thin bar in the existing Next eligible cell for measured periodic waits. | `admin-cron.js` retains passive sequential refresh, sorting, pause/resume and native action forms. The wait meter only uses authoritative start/end epochs supplied by the audit owner. |
| Public cards, hero and metadata | `public_tags.php` selects native links, read-only labels, a passive overflow marker or native summary. `ui-chip.css` owns pairings and compact chip type. | `hero-tags.js` retains ordering, visible limits, disclosure and scroll behavior. Public cards and photo labels retain clipping and wrapping geometry. The `.tag` selector remains available for installed Custom CSS and older callers such as Admin Updates. |
| Admin tag entry | `tag-suggestions.js` creates named removable buttons and a listbox with a combobox relationship. Mouse selection and keyboard selection use the same normalized tag payload. | The original field name moves to the existing hidden input. Backspace, separator commit and focus return stay in the entry lifecycle. `quick-photo-tags.js` retains its dedicated popover and authorized save path. |
| Icon actions and switches | `ui-button.css` owns the quiet icon target and focus appearance. `ui-switch.css` uses Theme semantic roles and keeps its native forced-colors track. | Existing contextual gallery controls, media-player actions, PDF tools, public map controls and the WinApp have specialist owners. Gallery/editor selection checkboxes retain their selection meaning. |

Public tag foreground, fill, border, radius, padding, type, gap, hover and focus
resolve through `--ui-chip-public-*` in `ui-chip.css`. They inherit the same
installed Theme palette used by previews. Admin entry uses `--ui-chip-admin-*`
and badges use status tokens and the existing feedback roles. Changing a public
chip token leaves the other surfaces independent. That is the component
boundary for #184. It preserves tag URLs, sort, limits, and installed Custom CSS
when appearance controls are left at their defaults.

Theme → Appearance → Cards & tags can select a public preset and override
individual tag geometry, typography, fill, border, and interaction colors.
The public document emits scoped, normalized declarations. Clear an input to
follow the preset, or reset the preset to recover the installed cascade.
The inspector uses `[data-public-tag-pill]` for links and read-only labels.
It offers verified card, hero, or photo selectors when available. Passive
overflow and disclosure remain separate native variants. Managed CSS remains
a draft until Save overrides, and installed CSS precedence is unchanged.

```html
<nav class="ui-tabs ui-tabs--segments" aria-label="Sort galleries">
  <div class="ui-tabs__list">
    <a class="ui-tabs__item" href="?sort=oldest" aria-current="true">Oldest first</a>
    <a class="ui-tabs__item" href="?sort=newest">Newest first</a>
  </div>
</nav>
<a class="tag ui-chip ui-chip--link" href="?page=tag&amp;tag=shore">Shore</a>
<span class="tag ui-chip ui-chip--metadata">Shore</span>
<span class="ui-chip-badge" data-ui-state="positive">Public</span>
```

Keep the selected state on its native control or ARIA relationship. A tab must
control a panel. A sortable table still uses table semantics, and a linked tag
list still uses links. Apply the tighter card tag metrics only in the compact
contexts whose line height controls the number of visible rows.

## Stage 5 migration audit

The initial audit used `9348b7b70663031cb2532856df868b1430933b68`. The
completion baseline is `d436e8d1b155a24b2c1655817364bb0c69d6750c` (1.14.8).
It includes Stage 5A and 5B, the #522 public asset and HTML work, #549 Admin
composition and palette isolation, and #575 Configuration Audit and Cron
asset revision. The source census includes the PHP entry points and renderers,
browser entry modules, route and aggregate stylesheets, and generated Theme
rules. The [original findings](https://github.com/klusik/PHP_gallery/issues/297)
and [Stage 5A and 5B handover](https://github.com/klusik/PHP_gallery/issues/519#issuecomment-7708686886)
record the earlier snapshots and qualification.

`shared_layout_admin_stylesheet_files()` loads `admin-layout.css` after
`admin.css` for both Admin and authenticated public documents. The Admin
layout supplies the footer, legacy table layout and narrow media rules that
previously appeared in both files. `admin-navigation.css` owns the shell's
responsive placement. The Theme aliases in `admin-cinematic.css` supply the
legacy Admin palette values. The remaining legacy table and panel selectors
exclude the canonical table and surface. The public asset order and final
Custom CSS override retain the precedence described above.

The table and list stylesheet is loaded for Admin and authorized overlays,
including the PDF and music editors. Visitor media lists keep their feature
table rules. See the [asset ownership contract](../ARCHITECTURE.md#public-assets).

### Shared SVG shapes

Share repeated SVG shapes through existing owners. The PDF panel shares the
View and Download shapes within each rendered panel and retains the existing
named controls.

Run the production consumer census from the existing PHP contract owner.

```sh
php tests/ui_component_ownership_test.php --inventory
```

Use `--inventory=/path/to/checkout` to review an immutable extracted tree.
The report records a source path, family, marker, context, appearance owner,
classification and available verification. The 1.14.8 baseline has 879
first-party sources (685 PHP, 132 JavaScript, 62 CSS), three installation CSS
templates and two bundled dependencies. The source guard reports zero
violations, 2,949 canonical markers, 48 compatibility markers, three legacy
disclosures (the Archive Policy editor, diagnostics and evidence), two scoped
passive specimens and 699 native or generic review markers. A `ui-help` that
uses `details`, a progress label that announces status, and a tab button can
produce review markers for another family. Several source markers may belong
to the same rendered element. A single producer may create many instances.

| Finding | Disposition on the 1.14.8 baseline | Remaining scope on that baseline |
| --- | --- | --- |
| F01 | The Admin document palette and workspace surface and button roles shipped in 5A and #549. | Legacy aliases resolve against the active document palette. |
| F02 | `admin_ui.php` retains historical design-spec helper symbols. Their only call relationship is the unused spec renderer calling its data helper. | The design contract and Component Library own current design guidance. |
| F03 | 5A and #522 consolidated Admin shell and public asset rules, and #549 isolated the standalone Admin cascade. | Review residual feature declarations and preserve public Theme, Custom CSS and cached hooks. |
| F04 | Settings, Theme, mounted Gallery and operational help use the shared question mark and production placement. | Review the remaining inline formatting help and public sort help. |
| F05 | Settings, Features, Account and Gallery preferences use shared native switches. | Review the remaining map follow preference. Row and item selection retain native selection semantics. |
| F06 | Mounted Presentation and sharing use the 26 × 14 px switch track and label target. | Check for new local track rules when migrating a preference. |
| F07 | The narrow Settings fixture covers the shared help target and native actions. | Preserve touch geometry and reachable focus. |
| F08 | `admin_chrome.php` and `admin-navigation.js` supply the responsive disclosure, local rail preference and focus. | 5A qualified the normal and storage-denied paths. |
| F09 | Admin navigation and panel link treatments shipped in 5A and 5B. | Authored public content and public breadcrumb presets keep their link styling. |
| F10 | `tag-suggestions.js` uses the chip owner for Create Gallery, Identity and inline Admin. | Preserve the separate public tag and tag-entry contracts. |
| F11 | The shared date field and calendar retain locale, keyboard interaction and native submission. | Physical device Safari calendar coverage is separate. |
| F12 | Overview uses the shared workspace and #575 adds the closed Configuration Audit summary with lazy details. | Preserve the audit toolbar and table geometry. Review ordinary actions in secondary dashboard tools. |
| F13 | Features uses shared fields and switches, contextual help and the wide three-column workspace. | #549 qualified the narrow and wide layouts. |
| F14 | Settings uses canonical fields, surfaces, discovery and the save receipt. | #549 qualified standalone isolation and native focus. |
| F15 | Theme workspaces use the shared chrome and #549 isolates the authored public preview. | Language still has local disclosure summaries and table rules. Retain direct preview editing, authored style and the specialist full-workspace editor. |
| F16 | 5B migrated the Identity, Display, Access, Media and Presentation surfaces in standalone and mounted Gallery editor contexts. | Review remaining generic controls in mounted sections and keep gallery-host Theme precedence. |
| F17 | 5B migrated the common media tools, Organizer, migration and renamer layouts. | Review remaining generic search, row controls and disclosures. Preserve media layout and maintained workflows. |
| F18 | The Admin Move wizard uses native selection and the 5B dialog and field presentation. | Public Picture Manager Copy has its own producer and still needs review. |
| F19 | Gallery-tree access and visibility use shared actions and disclosure. | Keep hierarchy rails, selection, the legacy drag handle and drag geometry with the gallery tree. |
| F20 | Smart rules use canonical fields, surfaces and buttons in PHP and JavaScript. | Preserve returned focus, nesting and native submission in standalone and mounted workspaces. |
| F21 | API and SimBrief review chrome shipped in 5B, including the native consent dialog. | The PDF document canvas and playback controls keep their media-specific layout. |
| F22 | Account, authentication, Support and Mobile WebDAV use shared form presentation. #549 qualified independent Admin appearance and sign-in recovery. | Viewer collections and share tools retain separate public UI consumers. |
| F23 | Updates and Patch Notes use shared workspace, task progress and scoped presentation. | Job state and generated update evidence stay with the existing owners. |
| F24 | Logs and Telemetry use shared tabs, tables and the copy dialog. | Archive Policy editor, diagnostics, evidence and segment picker, and the Logs pager remain. |
| F25 | Maintenance Center, Trash, storage/database and the interactive diagnostics use the migrated chrome. Cron uses the shared 3 px progress track. | Preserve the separate chart, report, print/export and cache/update scope. Review residual generic controls. |
| F26 | The Admin Tags catalog, use lists and help use the shared owners. | Public tags retain their Theme and Live Visual CSS Editor contract under #184. |
| F27 | Installed Setup and packaged `install.php` use shared form presentation. | `setup-gallery.php` owns the pre-asset bootstrap surface. |
| F28 | Admin widget controls use canonical fields, actions and surfaces. The Save/Preview group is a plain form action group at baseline. | Review public widget dismiss targets. Authored widget content and placement guides are specialist. |
| F29 | Public map outer chrome uses Theme roles. | Review application-owned zoom, Reset, follow and coarse-pointer geometry in the loaded map. Keep tile/projection and provider attribution specialist. |
| F30 | Download dialog and date sort are migrated. Preview uses the public header action. | Review Viewer collections, public tools and media overlay producers. Keep media lifecycle and authored appearance in their existing scopes. |
| F31 | Duplicate review uses the shared toolbar and progress while preserving the ledger. | The images and confidence evidence belong to the comparison workspace. |

### Shared Admin foundation

Admin navigation uses a labelled native landmark, canonical destination links
and a shared surface for the narrow disclosure. `admin-navigation.js` owns
the viewport, local rail preference and focus. The same Overview destinations
and Feature preferences use canonical buttons, table row headings, feedback
and contextual help. Features reuses the anchored disclosure lifecycle that
repositions help after scroll. Its native Summary and Save remain available
without JavaScript. These changes cover the Admin shell portions of F01, F03,
F04, F08, F09, F12 and F13.

Settings groups and Theme editor chrome adopt the shared surface, field, help
and switch owners. Native date controls retain their labels and submitted values.
The enhanced calendar, Today and Clear actions share button appearance and
retain the locale and disabled state. Theme gallery favorite pickers use shared
field and action presentation through the existing renderer's explicit option.
The Theme layout's passive link specimens deliberately reuse button appearance
inside the authored preview. They stay noninteractive and are documented by
renderer and hook in the registry. See F04, F05, F07, F11, F14 and F15.

Account, Admin and Viewer authentication, Support, Mobile WebDAV, the Setup
wizard and the application first-install view use the same presentation
owners. Authentication and setup forms use native controls, authorized
destinations and CSRF fields. The pre-asset `setup-gallery.php` bootstrap
retains embedded CSS. Admin Diagnostics consumes the Theme-paired
`.account-settings-readiness` compatibility selector. See F22 and F27.

The reviewed packaged `install.php` migration is included with Stage 5B. The
frozen Stage 5A capacity policy could not resolve this standalone entry point
for either owner. Its separately qualified #490 entry-point proof allows the
installer to proceed through the ordinary qualification path. The installer
uses 44px native controls even during an incomplete application upload. The
disposable no-JavaScript fixture covers root, nested and locked entry points.

Independent Chromium review used actual renderers and generated Theme colors.
The dark narrow Overview toolbar measured 77px after the change, down from
103px. Primary work descriptions measured 9.34:1, up from 2.99:1. The dark
Viewer Delete control measured 4.75:1 in rest, hover and keyboard-focus states.
Mobile WebDAV fit within 390 CSS pixels in the final capture. The production
navigation and Features fixtures check the current-page marker, group
disclosure, scroll anchoring, focus return and narrow interaction geometry.
The catalog regression checks the surface variants, danger contrast and row
heading semantics in the existing Chromium journeys.
Headless WebKit checked the narrow native date input, keyboard shortcuts,
focus return, read-only state and no-JavaScript fallback. Physical Safari
calendar interaction remains outside that evidence.

### Admin workspaces and operational tools

The standalone and mounted Gallery editor, Identity, Display, Access, Media
and Presentation use shared surfaces and native fields. Organizer, discovery,
migration and renamer keep their existing ownership and completion safeguards.
The Admin Move dialog uses native radio choices and the existing destination
routes, with focus return on dismissal. In the actual dark narrow drawer,
the dialog decreased from 1,641px to 835px and the text contrast increased
from 1.11:1 to 11.75:1. Copy remains a separate Picture Manager action.

The gallery tree preserves row identity, native selection and the cached
drag handle. Visibility options use the anchored disclosure and shared
pressed-state chrome. Smart Gallery rule edits retain group nesting and
restore focus after structural changes. API keys and SimBrief keep their
credential and consent boundaries. The OFP summary uses the server-confirmed
attachment state. The dark Smart drawer title improved from 1.10:1 to
13.52:1 and narrow removal controls reach 44px in both dimensions.

Logs, Telemetry, Updates, Patch Notes, Trash and operational diagnostics use
shared tables, statuses, native controls and dialogs. Read-only fixture output
retains report, chart and print geometry. The narrow dark report filter improved
from 1.06:1 to 14.72:1. Storage and Search Diagnostics constrain wide data to
their table scrollports and fit inside the tested 390px document. Shared Admin
progress measures observed counts or bytes. Preparation, server acknowledgment
and uncertain outcomes use an indeterminate track and a named status. The
track aliases in `ui-progress.css` serve cached markup. The layout hook
`.thumbnail-progress` continues to position the Admin meter.

Configuration Audit uses the closed dashboard disclosure for passive, localized server counts and freshness; detail loads on demand and keeps findings filterable/searchable with server-backed acknowledgements, explicit JSON export and guarded setting restore.

The 5B review deferred archive policy and evidence presentation because the
then-current classifier attributed the view to the archive workload despite
equal effective input fingerprints. #490 subsequently retired the automatic
capacity gate. Routine qualification covers the same server behavior through
the bounded archive regression and the real Logs browser workspace.

Admin Tags, upload, Music Manager, cooperative review and widget authoring
use the established owners for generic controls. Widget content and placement
guides retain their authored styling. Duplicate review retains full comparison
photos and the protected ledger, and its native progress stays hidden before
a job starts. Feature playback, source metadata, map tiles and comparison photo
geometry remain specialized. The hosted gates complement the matched Chromium
and headless WebKit renders. Physical device and assistive-technology checks
remain distinct coverage.

The interim Stage 5B inventory, taken before the archived standalone
installer amendment, reported 2,873 canonical markers, 48 compatibility
aliases, two scoped specializations and 695 native or generic markers. It
reported zero reliable findings and zero recognized legacy markers for that
snapshot. The 1.14.8 baseline above includes later release and feature work.

### Gallery Dates and Theme workspaces

Gallery Dates uses the workspace heading, canonical table headers, selected
row feedback, scoped empty and unavailable states and a named local table
scrollport. The renderer retains the checkbox for row selection and both named
date inputs. The date enhancement uses the shared calendar and shortcut actions.
Matched live PHP Gallery captures at 375–1920 CSS pixels used the same seeded
EXIF date and native posted values. At 430 px the document's horizontal
overflow dropped from 146 px to zero. The selection label grew from 18 to 44
px there. At 1366 px the workspace heading shrank from 162 to 94 px. The
row containing both date fields and their shortcuts measured about 68 px,
compared with 58 px on the baseline. Its secondary text can wrap within the
shared table cells when the viewport or translation requires it.

Theme Language uses compact in-flow disclosures for the design field groups,
pack import, key differences and naming conventions. The pack and diagnostics
records use shared tables inside named scrollports. Two identical legacy
CSS blocks in `admin.css` and `admin-gallery-list.css` supplied the same 63
declarations. The Language workspace retains the needed layout in
`admin-theme-language.css` and the component owners supply the presentation.
In live Chromium the desktop disclosure targets grew from about 20 to 30 px.
The 44 px narrow targets and the existing viewer-selector preview are preserved.
The registered browser fixture checks the field groups, native table headers,
draft resets, pack submission and scoped preference updates.

Layout's rendering help and grid reset and Media's background maintenance
use the same native disclosure owner. Their browser fixtures open the
secondary actions, preserve the renderer help association and verify the
original confirmation, form submitters and existing upload behavior.

### Stage 5 source census checkpoint

The 2026-12-20 source review compared the 1.14.8 baseline with the working
candidate using the same production file scope, including the two Theme CSS
generators. Both inventories include the same 879 first-party files.

| Source marker result | 1.14.8 baseline | Stage 5 candidate |
| --- | ---: | ---: |
| Canonical markers | 2,949 | 3,817 |
| Compatibility aliases | 48 | 48 |
| Legacy markers recognized by the registry | 3 | 0 |
| Scoped passive specimens | 2 | 2 |
| Native or generic review markers | 699 | 425 |
| Explicit specialized document builders | 0 | 2 |
| Reliable source findings | 0 | 0 |

The three recognized legacy disclosures were in the Archive Policy view.
The Renamer search and plan tables, Admin Viewer Accounts controls, Music
Manager editing disclosures and the Create Gallery and Theme controls were
reviewed with their existing owners. The remaining review markers include
specialist media producers, assistive-technology status announcements,
cross-family native elements and PHP expressions whose final markup spans
multiple fragments. Dashboard maintenance actions, photo-editor fields and
Custom CSS receipts use the shared owners. The `--inventory` command reproduces
the source counts and lists the two registered document builders separately.

Archive Policy, diagnostics and evidence use native disclosures. The shared
flat variant also groups Dashboard maintenance, editor settings and secondary
Viewer Account actions. Viewer Accounts use shared table headers, filters and
feedback inside their existing authorized workspace. View-level POST actions
keep their existing names, targets and confirmation requirements. Canonical
table cells own the neutral hover and selected-row treatment. The gallery tree's
existing `is-subgallery` class retains its subtle tint through `ui-table.css`.
The dedicated Navigation data page uses the shared form and feedback for
local lookups. Its secondary rules use native disclosure. The dynamic folder
discovery result uses the same fields, actions and table headers as the rest of
the Admin workspace and keeps folder selection as native checkboxes.

Public search uses the shared native field, clear action, result badge, surface
and status. Its listbox owns result navigation and selection. Pagination uses
the navigation family. Gallery cards use a native Add to collection disclosure
with the shared field and action. The disclosure keeps its own click and keyboard
handling inside a Lightbox image card. Picture Manager and the presentation,
music and PDF launchers use shared surfaces and actions around their existing
media and upload lifecycles.
Lightbox Close resolves the shared 44 px interaction token in narrow and
coarse-pointer layouts, including the mobile fullscreen shell.

The app's map viewport toolbar retains `.gallery-map-viewport-control` for
installed CSS. Use that hook for app toolbar rules previously scoped to
`.leaflet-bar`. Leaflet's own controls retain `.leaflet-bar` and its provider
styles. The app toolbar draws its surface from `ui-surface.css`.

### Specialized production contexts

| Context | Presentation owner and reason |
| --- | --- |
| Bootstrap before packaged assets | `setup-gallery.php` carries the embedded presentation used before the application has installed its stylesheet files. The packaged installer can use the installed shared assets. |
| Isolated WinApp consent and revocation | `app/views/app_linking.php` emits the nonce-scoped presentation under the dedicated policy in `app/controllers/app_linking.php`. The document restricts permitted style sources to its own inline nonce. |
| Native record selection and input widgets | The feature retains the native checkbox for selecting rows and images, and native date, color, range and file inputs keep their platform interaction and submission. The shared fields and actions supply the appropriate surrounding presentation. |
| Fullscreen media, map provider and playback | `lightbox.css`, `lightbox.js`, `simbrief-ofp-viewer.js` and the existing PDF/music renderers own image and PDF sizing, transport, overlay and map projection/tiles. The shared owners cover application controls where they fit the interaction. Provider attribution remains part of the map. |
| Authored visual previews | Theme Language and Appearance and the Live Visual CSS Editor retain the authored specimen, CSS editing interaction and preview canvas. Public widget content and placement guides keep their authored styles and preview geometry. The Admin document palette remains independently available for recovery. |
| Comparison or portable report evidence | Duplicate review retains image sizes and recorded findings in its feature styles. `admin_gallery_report_export.php` and the Telemetry export renderer own portable reports and print layout. Interactive page chrome uses the application components. |

## Enforcement and verification

The registry covers 13 families. Button and icon actions share the button
owner. Tabs and segmented choices share presentation and use their native
interaction semantics. The existing breadcrumb style registry still supplies
the available Theme and per-gallery trails.

`view_ui_component_registry()` in `app/views/ui_components.php` supplies the
machine-readable families, state names, owners, token references, specialized
scopes and required feature hooks. The existing required PHP regression
owner, `tests/ui_component_ownership_test.php`, rejects owned declarations in
competing CSS selectors or inline styles, copied canonical declaration blocks,
competing token definitions and invalid canonical parts or states. It scans
first-party CSS, literal generated Theme rules and producer markup. Complete
literal native `progress` and `dialog` use the shared class or a reviewed named
specialization. Installation-owned Custom CSS retains its normal precedence.

Against the immutable `PHP_GALLERY_SOURCE_BASE` of the qualification run,
the guard rejects added complete literal standard controls without their
canonical parts. It also checks direct JavaScript element constructors and
adjacent literal class or type assignments on the same binding. It validates
the supported literals from their source structure and checks existing feature
hooks independently of the component class. Arbitrary computed classes, split
fragments and indirect DOM data flow require inventory review and rendered
evidence. The extracted-tree census records a null comparison revision when
it has no Git objects and still reports the whole-tree ownership findings.

Register a specialist with its specific producer, ID, appearance owner,
purpose, rationale and browser fixture. The producer uses the matching
`data-ui-specialization` marker. The registry admits one matching native or
direct JavaScript marker for that specialization. The token and appearance
contracts still apply to canonical parts. Feature layout and native lifecycle
remain with their existing feature owners.

Compare rendered controls in the actual stylesheet order at desktop and narrow
widths. Check computed foreground/background, focus and control dimensions with
both Theme palettes, and exercise hidden, disabled, invalid and dynamic states.
The browser fixture finds production nodes through feature hooks, compares them
with the registered parts, and measures the paired colors on the composited
surface. Regular text requires 4.5:1 contrast, while icon and visible keyboard
focus checks use 3:1. The fixture checks actual selected and keyboard states,
scoped Custom CSS, hidden controls and dynamic mounts. Negative probes change
classes, markup, state or appearance to prove the checks detect a regression.
Require independent screenshot review alongside hosted tests. Device Safari and
screen-reader checks have their own evidence boundary.

The catalog's still image is a local copy of the metadata-stripped NASA photo
used in the repository's [description overlay fixture](../tests/fixtures/description-overlay-photos/README.md).
Image ISS074E0247458 is credited to NASA. The sample contains no installation media.

## Maintenance contract

Start a component proposal with its interaction, required native semantics and
the production consumers that need it. Preserve translation keys, explanations,
setting scope, native semantics and persistence when consolidating controls.
Compare it with the variants in the
registry and the live Component Library. Describe any missing behavior or
appearance in terms of actual consumer needs, including keyboard, focus,
disabled and hidden behavior, installed Theme, responsive and Custom CSS
requirements. Add a variant to an existing owner when those consumers share
its meaning. Propose a separate family when it needs a distinct semantic
contract with its own markup and states.

Extend the canonical CSS owner and its registry entry in the same change. Add
the new variant and necessary states to the protected catalog using production
markup. Show a realistic example and describe when to use it. Name the feature
that owns any placement, motion, authorization or state transition. Give a
legitimate specialization its own scope, rationale, appearance owner and
verification in the consumer inventory. When adopting or retiring an appearance
variant, synchronize the registry, consumer inventory, catalog and negative
probes with production markup. Use the [production census](#stage-5-migration-audit)
and production browser fixtures to verify dynamic consumers and the cascade.

Before retiring a variant or compatibility class, check PHP renderers, dynamic
markup, loaded CSS, generated Theme rules, retained markup and installed Custom
CSS usage. Keep an appearance-neutral alias when its selection contract still
has callers. Record the compatibility reason and removal condition in the
inventory. When the evidence supports removal, update callers, registry, live
examples and fixtures together. Stage new and deleted paths for the existing
hosted preparation to refresh the production inventory and integrity manifest.

Trace an appearance change to the production stylesheet order before review.
Identify each competing declaration and remove it or scope it to its remaining
consumer. Verify the source guard against a matching negative probe and compare
production computed styles on independently located feature hooks. Record
Theme, viewport, state, input method and any physical-device coverage. A review
of a specialization uses the same evidence and records why the canonical
variants cannot meet that use case.
