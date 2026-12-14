# Web UI component catalog

Catalog version 1.0.0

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
| Geometry | `--ui-control-height` is 28 CSS pixels, `--ui-touch-height` is 44 CSS pixels. The two radii follow `--radius` up to 8 CSS pixels. Surface padding and elevation are owned by the shared surface. |

`shared_layout.php` selects one of two base stylesheet lists. Anonymous public
and Admin anonymous preview use the public list. Standalone Admin and authenticated
public use the Admin list, with public-only shared assets added for the latter.
Mounted Admin content inherits the document stylesheet list of its authenticated
host. Lists start with `base.css`, `ui-tokens.css`, and the four family owners.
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
| Status and progress | Existing `.muted` status text and legacy `.thumbnail-progress-bar` in `public.css`, with Admin context rules | Keep named progress and status regions, with reliable feature-owned state. Stage 3 will reconcile appearance and announcement contracts. |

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

## Pilot migration and outstanding inventory

| Surface | Migrated owners | Scope kept with the feature |
| --- | --- | --- |
| Admin Settings | `admin_settings.php` uses canonical controls, finite-row labels and feedback, section surfaces and native help. The old Settings-only help skin is retired. | `admin-settings-workspace.js` owns save, refresh, draft and popover positioning. `admin-settings.css` and `admin-feature-settings.css` retain the section grid, save bar and no-popover inline fallback. Upload/file, binary preferences and language-selector composites retain their native or specialized owners. |
| Gallery editor | `admin_gallery_edit_tabs.php` uses the shared identity surface and title/description/tags controls. `admin_gallery_forms.php` uses canonical translation fields and disclosure. `side-panel.css` keeps flow and translation column layout. | Side-panel mount, focus, mutation and scroll behavior are unchanged. `tag-suggestions.js` moves the same native tag entry into its dynamically created listbox and owns its pills. Date and media editors keep their specialized appearance and controls. |
| Public viewer sign-in | `viewer_accounts.php` uses labelled email/password fields, a subtle panel, the native required controls and a switch with its existing description. | POST, CSRF, autofill, session handling and recovery stay with the viewer feature. Other viewer and authentication forms are future migration candidates. |

Legacy consumers include the broad form and panel rules in `public.css`,
`admin.css`, `admin-layout.css` and `admin-cinematic.css`. The guards protect the
current opt-in pilots without retiring unrelated rules. Stage 3 should inventory
download transfer feedback and its hidden actions in `gallery-download.js`,
Settings save receipts in `admin-settings-workspace.js`, and viewer editing in
`public_gallery_lightbox.php` and `lightbox.js`. Stage 4
tracks navigation, row tools and chips. Public tags in `public_tags.php` differ
from the editable tags in `tag-suggestions.js` and are coordinated with #184.
The legacy `.notice` in `public.css` pairs a fixed pale surface with inherited
text. Dark Theme text can lose contrast, so the catalog demonstrates quiet status
text and native progress. Stage 3 owns the broader notice treatment.

## Enforcement and verification

`tests/ui_component_ownership_test.php` checks production stylesheet leaf rules
whose final selector compound directly names a family class or a migrated
identity/disclosure alias. It reports appearance declarations outside the owning
stylesheet and duplicate definitions of semantic tokens. The test allows feature
layout, nested specialized selectors and guarded legacy rules. Installed and final
Custom CSS are installation-owned and outside this source check. Keep native
lifecycle and placement in feature code and name any new specialized owner here.

Compare rendered controls in the actual stylesheet order at desktop and narrow
widths. Check computed foreground/background, focus and control dimensions with
both Theme palettes, and exercise hidden, disabled, invalid and dynamic states.
Require independent screenshot review alongside hosted tests. Device Safari and
screen-reader checks have their own evidence boundary.

The catalog's still image is a local copy of the metadata-stripped NASA photo
used in the repository's [description overlay fixture](../tests/fixtures/description-overlay-photos/README.md).
Image ISS074E0247458 is credited to NASA. The sample contains no installation media.
