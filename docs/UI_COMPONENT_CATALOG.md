# Web UI component catalog

Catalog version 1.1.0

Open **Admin → Theme → Component Library** to inspect production controls on the
active Theme or disposable light and dark palettes. The route is
`/?page=admin_theme&components=1`. It uses the regular Admin authorization and
accepts GET. The catalog has no save form, fixture upload, or domain action.
Expandable usage notes contain the rendered HTML, owner and token references.
Use [ADMIN_DESIGN.md](ADMIN_DESIGN.md) for visual requirements.

## Ownership and precedence

Existing Theme settings and the generated Theme stylesheet supply `--ink`,
`--muted`, `--paper`, `--panel`, `--field`, `--line`, `--accent` and `--radius`.
`ui-tokens.css` maps those settings to semantic roles. Canonical component CSS
consumes the roles. PHP views choose semantic elements and variants, while each
feature owns its layout, domain state and requests.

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

The URL builder appends installed `custom.css`, generated `theme_css`, then the
optional mobile stylesheet. Public rendering appends the final Custom CSS
overrides after those URLs. Theme and mobile URLs retain visual preview context.
Generated CSS uses zero-specificity opt-out guards so generic field and panel
rules continue applying to legacy markup. Installed styles and final overrides
can still target shared components. The project keeps its unlayered cascade.

The cinematic Admin aliases still read the Theme inputs. A preview scope with
its own palette rebinds those aliases and the semantic palette roles on
`data-ui-theme-scope`, while inherited geometry stays shared. The Component
Library uses this scope for its sample palettes only. The previous
`view_render_admin_design_spec_panel()` has no caller in the shipped app.
Its historical fixed palette is superseded by this document and the live
catalog. The legacy symbols remain available to source consumers.

## Families and examples

| Family | Status and owner | Use and accessibility |
| --- | --- | --- |
| Buttons and icon actions | Canonical `ui-button.css`; `view_admin_menu_icon()` in `app/views/admin_ui.php` | Use a button for actions or a link for navigation. Use `.ui-button--secondary`, `.ui-button--quiet`, `.ui-button--danger`, and `.ui-button--icon` as appropriate. Name icon-only controls and keep native `disabled`, `hidden` and focus. Legacy `.button` still works. |
| Binary preferences | Canonical `.ui-switch` in `ui-switch.css` | Use a native checkbox with a full clickable label. Checked, disabled, mixed, focus and forced-colors rendering remain with the switch. Selection checkboxes keep native checkbox presentation. |
| Native fields | Canonical `ui-field.css` and `view_ui_field()` in `app/views/ui_components.php` | Match label `for` to control `id`. Use `required`, `readonly`, `disabled`, `aria-invalid` and `aria-describedby` as appropriate. Use text, search, email, password, URL, number, select or textarea. Keep sliders, color/file inputs and date widgets under their specialist owners. |
| Surfaces | Canonical `ui-surface.css` and `view_ui_surface()` | Select flat, subtle, translucent, elevated or photo-backed media. Keep specialized content, media crop and responsive grid with the feature. |
| Contextual help | Canonical `ui-help.css` and `view_ui_help()` | Give the unboxed question mark an accessible name and relation to its panel. Keep native details where needed for fallback. Settings owns positioning of its native popovers. The Theme workspace positions and enhances its own and the catalog's native fallback with light dismissal. |
| Disclosure | Canonical `ui-disclosure.css` and `view_ui_disclosure()` | Use `details`/`summary` for secondary material in the page flow. Summary is the keyboard target. Native open state keeps body content out of the tab order until requested. Menus and modal dialogs retain their own lifecycle. |
| Feedback and status | Canonical `ui-feedback.css`, `.ui-feedback` with `data-ui-state` | Use plain inline feedback beside the operation. Use `.ui-feedback--notice` for a message that needs a distinct surface. Keep one stable polite status for asynchronous updates. Reserve `role="alert"` for an urgent result or validation that needs attention. |
| Progress | Canonical `ui-progress.css`, `.ui-progress` with a named native `progress.ui-progress__bar` | Supply a measured value and a finite positive maximum. Omit `value` during unmeasured preparation, recovery or confirmation. The steady pattern works with reduced motion. Update counts without repeating a live announcement on every tick. |
| Modal dialog | Canonical `ui-dialog.css`, native `dialog.ui-dialog` with `.ui-dialog__title`, `.ui-dialog__body` and `.ui-dialog__actions` | Use `aria-labelledby` to reference the title, give focus a safe initial target and keep Escape and focus return under the native lifecycle. Use `.ui-dialog--anchored` for the native editor positioned next to the object it edits, with a translucent surface and transparent scrim. Feature code retains deliberate dismissal restrictions. |

Use `.ui-dialog__description` on supporting text that normally uses a muted
foreground outside a dialog. In a dialog, the text uses the Theme foreground
paired with the dialog surface. The shared button owner uses that foreground
for dialog actions and uses the action border to communicate emphasis.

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

## Pilot migration and outstanding inventory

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
`.notice.is-alert` hardcoded colors in `public.css` are retired. Stage 4
tracks navigation, row tools and chips. Public tags in `public_tags.php` differ
from the editable tags in `tag-suggestions.js` and are coordinated with #184.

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

## Enforcement and verification

`view_ui_component_registry()` in `app/views/ui_components.php` supplies the
machine-readable families, state names, owners, token references and explicit
scope. The catalog reads those references. `tests/ui_component_ownership_test.php`
checks direct CSS selector compounds and literal generated Theme rules for owned
declarations. It rejects duplicate semantic token definitions and checks the
literal tags and unambiguous element construction covered by the registry.
Native progress and modal tags in the audited sources require the shared class.
Installation-owned Custom CSS retains its normal precedence. Keep native
lifecycle and placement in feature code and name each specialized owner here.

Compare rendered controls in the actual stylesheet order at desktop and narrow
widths. Check computed foreground/background, focus and control dimensions with
both Theme palettes, and exercise hidden, disabled, invalid and dynamic states.
Require independent screenshot review alongside hosted tests. Device Safari and
screen-reader checks have their own evidence boundary.

The catalog's still image is a local copy of the metadata-stripped NASA photo
used in the repository's [description overlay fixture](../tests/fixtures/description-overlay-photos/README.md).
Image ISS074E0247458 is credited to NASA. The sample contains no installation media.
