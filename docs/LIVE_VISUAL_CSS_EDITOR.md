# Live Visual CSS Editor

This document records the integration boundaries, security contract, and stage
exit evidence for issue
[#127](https://github.com/klusik/PHP_gallery/issues/127).
The editor is a draft-only workspace over the existing Theme CSS override
editor.
It does not own another stylesheet, Theme setting, upload endpoint, or
publication
path.

## Existing owners and boundaries

| Owner | Current contract |
| --- | --- |
| `app/views/admin_theme.php`, `app/controllers/admin_theme_custom_css.php`, `admin_theme_actions.php` | Existing textarea, saved revision, Save/Reload/Clear, dirty state, sample viewer and CSRF-protected explicit CSS override transport. |
| `theme-customization.js` and `theme-form.js` | Existing dirty tracking, guard and save transport. Revise the import asset when behavior changes. Bind basic CSS before guarded dynamic import; one promise per editor. |
| `app/services/custom_css.php` | Validate manual CSS (256 KiB UTF-8), compare SHA-256 revision, serialize and replace atomically in final `public/assets/custom-overrides.css`. Keep preset/upload CSS separate. |
| `app/controllers/theme_assets.php`, `app/services/theme.php` | Emit effective width/header/hero/background after built-in and upload CSS. Normalize width via `theme_page_width_mode()` and `theme_page_width_custom_value()`. |
| `app/controllers/shared_layout.php` and `app/views/layout.php` | Controller prepares ordered stylesheet URLs, exact same-origin preview context and rendered background attributes; view renders without inferring context or appending security fields. Use canonical `Gallery\Core\asset_url()` before cache/preview markers, including repository-root and `public/` deployments. Retain `.site-header`, `.site-main`, `.site-footer`, `.theme-background-shell`. |
| `app/services/gallery_backgrounds.php` | Own gallery `background_source`, Theme gallery fallback and separate global Theme image. `upload` = gallery cover asset, `existing` = cover photo, `collage` = gallery-derived collage. `theme_background_source` specifies gallery fallback only. |
| `app/helpers_request.php`, `app/bootstrap/request.php`, `app/services/public_visual_preview.php`, `app/bootstrap/dispatch.php` | Retain `admin_anonymous_preview_active()`, `anonymous_preview_url()` and the existing `view_as=anonymous` policy. Validate optional context inheritance before dispatch rechecks authenticated route/method. Author route inputs in `scripts/runtime_module_roots.php` and reviewed dynamic targets in `scripts/runtime_dynamic_dependencies.php` where needed; never hand edit `app/runtime/modules.php`. |

**Entry and authorization.** Core `public_visual_preview_home_url()` prepares `preview_url` for actual public Home, using `request_mount_url()` from current front-controller mount rather than configured origin. Preserve clean/query routing and strict marker validation. In marked previews, `base_url()` and clean gallery/image route owners use actual origin-relative mount; ordinary URLs and crawler canonical settings keep their policy. Home/Gallery navigation retains `preview=visual`; Anonymous alone adds `view_as=anonymous`. SEO keeps exact markers and private no-store before redirects, retaining the fixed fallback notice only with both markers.

- Allow authenticated Admin GET/HEAD only on `home`, `gallery`, `theme_css`, `theme_background_asset`, `theme_branding_asset`, `favicon_asset`, `gallery_cover_asset`, `gallery_branding_asset`, `media`, `public_media`, `thumb` and `public_thumb`. Other methods with valid Admin preview return 405 and `Allow: GET, HEAD`; unauthenticated, malformed-marker and unlisted requests fail closed. Refuse benchmark contexts, original Theme background and the OFP attachment download variant. Suppress persistent repair/generation and visitor telemetry. An essential asset requiring a write needs explicit bounded transient rendering or safe refusal.
- Use real authorized public controller output/cascade. HUD stays in parent Admin with separate styling/state. The same-origin inspectable iframe is scriptless; never combine `allow-scripts` and `allow-same-origin`. Frame does not submit/activate/open/navigate/run scripts. Parent navigates only to separately validated same-origin public GET destinations from server-rendered anchors, rechecks redirects, and refuses external links, forms, downloads, login/Admin/mutation routes and arbitrary user URLs.
- Set `referrerpolicy="same-origin"`. Bootstrap inherits preview/audience only for unmarked dependent GET/HEAD with exactly one valid marker, exact origin and application mount, without credentials or fragment. Reject cross-origin/out-of-mount, malformed, duplicate or state-changing context. This changes neither route admission nor authorization under dispatch. Preview and dependent private responses use private no-store.
- Render anonymous visibility and media authorization on every request under the existing visitor policy. Session authorizes the workspace only. Suppress separate Viewer-personalized favorites/collection data absent for a fresh anonymous visitor. Never render private data and hide it in the client. A gated/private gallery needs the existing visitor grant.
- On anonymous denial redirect only the preview to nearest accessible structural ancestor, or Home when none or the chain is cyclic/incomplete. Keep markers and fixed `visual_notice=anonymous_fallback`; Home preserves it only with both markers. HUD shows localized generic notice and drops it on further navigation. Do not render denied gallery. Preserve the existing locked card without description/links/cover for listed password-gated children, omit private children and leave ordinary visitor gates/404 unchanged.

**Inspection, shared layout and metadata.** Load `visual-preview-document` only for authorized Home/Gallery. Independently inspect installed stylesheet and saved override before layout background resolution. The client also checks the draft before launch. Refuse top-level `@import`, unsafe objects/links, non-regular or unreadable files and installed `public/assets/custom.css` over the preview-only 8 MiB limit. Return authenticated HTTP 409 with localized generic `import` or `inspection`, without paths/errors. Manual CSS retains its separate 256 KiB and no-JS path.

- Only canonical allowed Home/Gallery decisions prepare `data-theme-background-visual-editor-target`, `data-theme-background-visible-owner`, `data-theme-background-visible-mode`, `data-theme-background-visible-url`. Allowed values respectively are `theme|none`, `theme_image|theme_gallery_fallback|gallery_override|none`, and `theme_image|upload|existing|collage|none`; the URL comes from the actual authorized same-origin rendered asset or is empty. A public route may contain its gallery ID, never a private storage identity/path.
- Keep the deferred background resolver out of ordinary media/thumbnail/Admin telemetry layout. Dispatch refusal and later authorization 404s load normal not-found layout with private no-store and no editor context; neither raw `preview` nor a prior allowed asset route activates the resolver. Real unauthenticated HTTP fixture preserves this disclosure boundary.

**Editor startup and fallback.** Render launcher disabled with translated accessible `preview_not_initialized`, regardless of missing, blocked or still-loading JS. Keep standard Manual CSS/Theme submissions, native File and Keep/Remove synchronously bound through import failure. `theme-visual-editor-support.js` owns shared draft/review helpers; preserve historical exports from `theme-visual-editor.js`. An unavailable workspace/dependency must not block dirty state, Clear/Undo or other controls. Preserve startup File/operation and AJAX restoration of observed launcher availability.

Enable only after strict URL validation and complete setup. On failure keep visible disabled with bounded EN/CS/DE/SV `preview_url_invalid`, `preview_origin_mismatch`, `preview_marker_missing`, `preview_module_unavailable` or `preview_initialization_failed`, without raw URLs, exceptions, config or paths. Retain post-launch refusals for unsafe stylesheets, imports and navigation redirects.

## Session model and editing contract

Keep navigation history separate from edit history. The workspace has the
following UI states: `idle`, `selecting`, `action-tooltip`, `styling`,
`dragging`,
`navigating`, `applying`, and `exiting`. State belongs to the current workspace
instance and is never saved to the server. Its structured model contains the
entry textarea bytes and pending attachment state, current public URL, audience,
viewport preset/width, selected element and ancestor choices, edited
declarations,
managed selector/property keys, resize transaction, and undo/redo entries.

The textarea value and existing editor submission remain the only CSS draft and
save path. Opening the workspace snapshots the exact textarea draft, including
already-unsaved manual edits. Inspection reads computed values for display but
does not serialize them. Only deliberate user changes become managed CSS.

During a resize drag, the parent overlay temporarily accepts pointer hit tests
for the full gesture. This keeps hit testing in the parent document while the
pointer crosses the scriptless preview iframe. The same overlay owns one
move/up/cancel listener set for the selection, so a trusted move reaches the
existing pointerId-guarded transaction whether the browser retargets it to the
captured handle or to the active shield. Commit, Escape, pointer cancellation,
frame teardown, and workspace cleanup restore the overlay's previous
hit-testing state.

Generated visual CSS occupies one deterministic managed block with a versioned
BEGIN marker, a Base64 declaration record, and an END marker. The model is
`public/assets/gallery-modules/theme-visual-css-draft.js`; it parses one owned
block, validates its record against the rendered declarations, and preserves
every source byte outside the block, including CRLF line endings. Repeated Apply
operations replace or remove only that block. Malformed, repeated, or
user-edited
markers fail closed with the original CSS and a repair warning. Empty and no-op
sessions leave the textarea bytes unchanged.

The immutable model exports `parseVisualCssDraft`,
`updateVisualCssDraftProperty`, `removeVisualCssDraftProperty`,
`applyVisualCssDraftChanges`, `undoVisualCssDraft`, `redoVisualCssDraft`, and
`serializeVisualCssDraft`. A declaration is scoped to `site`,
`responsive:tablet` (max-width 768 px), or `responsive:mobile` (max-width 480
px). The scope is an explicit editing choice; changing the preview viewport does
not add or change media rules. The managed property allowlist is color,
background-color, font-size, font-weight, line-height, text-align,
text-decoration, border-radius, border-width, border-style, border-color,
box-shadow, gap, min-height, width, height, object-fit, object-position,
padding, and margin. Context profiles also expose the separately owned standard
and WebKit-prefixed `backdrop-filter` declarations for the public header and
hero, each with its own reset. Their values are limited to `none` or one bounded
blur plus one bounded saturation function; they do not admit URLs, variables,
arbitrary functions, pseudo-state selectors, or generic filter expressions.
The Links and buttons profile exposes foreground/background color with alpha,
typography, border, radius, padding, and shadow controls. Heading and paragraph
profiles also expose text decoration.
The global Theme image layer also supports the closed `background-size`
choices `cover` and `contain`, plus `background-position` as two integer
percentage axes from 0 to 100. Those properties are site-scope and restricted
to the permanent `body.public-page .theme-background-image` target.
The selector validator also permits a terminal `::before` or `::after`
companion to a valid stable selector. The additional `background-image`
property accepts only the literal `none`, allowing a hero background-color edit
to remove the real pseudo-element overlay in the same undoable action without
admitting an image URL or gradient. Its managed declaration stores typed
`companionOf` provenance linking it to the primary selector/scope/property, so
the link survives reload and reset. The editor creates an owned companion only
when no independent pseudo-element override already exists; reset removes only
the primary declaration and its matching owned companion, preserving an
independent managed rule and all hand-authored CSS. Invalid or dangling
provenance fails closed. Reset reveals the existing Theme gradient again.
Values use bounded literal CSS tokens and lengths; resource-loading functions,
variables, strings, escapes, comments, control characters, braces, and
statement separators are rejected. The inspector uses verified stable public
selectors and displays their match count; it does not serialize computed style
or depend on visible text or transient sibling position.

All visual changes, navigation, audience and viewport changes, width previews,
and image selection remain drafts. **Apply to CSS editor & exit** merges only
the
managed CSS into the current textarea and carries a pending image for review; it
does not submit a request. **Cancel & exit** restores the exact entry draft and
attachment state. The only CSS publication boundary remains the existing
explicit Save action and its revision check. Existing destructive Clear remains
distinct from the new in-memory Clear draft action.

**Restore saved CSS** uses the last confirmed saved text and CSS revision
already
rendered on the page or returned by the last successful Save. It replaces the
textarea and revision field, clears the pending File, and sends no fetch or save
request. It does not fetch or reconcile a save made by another tab or
administrator after that snapshot; a later explicit Save continues to use the
revision now present in the form and may be refused as stale.

The visual session must not persist `theme_page_width` or
`theme_page_width_custom`. HUD width uses the existing normalized Default, Wide,
Custom (1024–2048 px), and Full modes to preview header, main, and footer
together, then represents a deliberate override in the managed CSS block. Custom
width synchronizes a bounded slider and editable numeric pixel field. A separate
readout reports the effective rendered `.site-main` width from the active
iframe,
so preset values and viewport clamping are not mistaken for the actual content
width. Reset width removes only that managed declaration and reveals the saved
Theme setting.

Background image editing reuses the existing Theme background validation,
opacity, optimization, and fallback owner. A newly selected file remains private
and pending until the administrator reviews and explicitly saves it through a
safe staged workflow. Selection and Apply do not upload or persist the file.
The persistent review area below the CSS textarea labels the current global
Theme image or empty state, its visible source/mode, and any pending operation.
The HUD offers Choose/Replace, Keep current, and Remove. It targets only the
global Theme image. When a gallery-specific asset or Theme gallery fallback is
currently rendered, the target is `none`: Replace/Remove are disabled with
guidance to open Home, and no gallery source or cover is changed. Keep remains
available to cancel a pending global operation. A pending global Theme
operation survives navigation but is not applied over that independent
gallery-derived layer.

The fit and position controls are available only when the real preview reports
the global Theme image layer as its target. They initialize from that layer's
computed `background-size` and `background-position`; the existing Theme CSS
baseline is `cover` and `center center`. Position keywords exposed by computed
style are mapped only when their percentage equivalent is unambiguous. Each
position axis shows the effective percentage and offers a slider plus a
keyboard-editable integer field from 0 through 100; the controls stay
synchronized and never convert pixel offsets. When the computed position cannot
be represented as percentage axes, both numeric fields must be entered before
the editor previews or records a replacement; it never fills the unknown axis
from a slider default. A value outside the closed fit/position controls is shown
as unsupported instead of being coerced; it can be changed in Manual CSS or
replaced with a supported control value. The
preview compares computed output with requested and managed values, and shows a
localized conflict when stronger handwritten CSS such as `!important` prevents
the override from taking effect. Each Reset removes only its corresponding
managed declaration and reveals the Theme baseline. Fit and position edits enter
the same managed CSS block and are saved only through the existing explicit CSS
Save action. They add no Theme setting or background mutation endpoint. These
declarations style the permanent
global Theme image layer; per-gallery background sources are rendered on the
gallery hero separately and are not changed by these controls. With no saved
global image, the controls may still prepare a draft for a pending image, but
the editor does not claim a visible image change until an image is available.

The existing protected `css_override_action=save` multipart request accepts
`theme_background_target=theme`,
`theme_background_operation=keep|replace|remove`, and the opaque
`theme_background_revision`; `theme_background_file` is present only for
Replace. Keep is the default and preserves CSS-only callers. Replace and Remove
remain in-memory draft operations until explicit Save. Remove clears only the
global Theme image's original/optimized files and image-path settings; it
preserves `theme_background_source` (the gallery fallback mode), every gallery
`background_source`, and gallery cover assets. Applying or choosing an image
does not select a different fallback mode. The controller returns the existing
CSS `state` plus a `background` snapshot with operation, target, availability,
revision, source and same-origin URL. A stale CSS or background revision returns
409 with null state snapshots so the browser keeps its draft and selected File.
The File never enters persisted CSS or a server-side draft file.

Background readiness is independent of CSS readiness. If the shared background
writer lock or a configured global image cannot be read for its revision, the
controller returns an unavailable background snapshot with no URL or revision.
The existing localized “Background image editing is unavailable” message is
shown and image Replace/Remove controls are disabled; Manual CSS and an explicit
CSS-only Keep Save remain available. A ready snapshot with no saved global image
is distinct and permits the first upload. If the controller cannot prepare a
safe visual-preview URL, launch remains hidden and fail-closed. The background
review/draft controls still initialize, but no actual preview frame is claimed
or shown.

The save service takes the CSS lock before the shared Theme background writer
lock. The background service validates the uploaded raster using the existing
Theme MIME policy, stages the original and optional WebP derivative under
unique names, and supplies only semantic settings to the application-settings
model. The model owns the SQL transaction and invokes reversible file activation
before commit. The service retains a verified copy of the prior CSS and keeps
the old background assets until the settings commit succeeds. Any staged-file,
CSS activation, settings, or commit failure makes the model attempt to roll back
settings while the service restores prior CSS bytes and permissions and removes
newly activated assets when rollback is confirmed. The request settings cache
changes only after a confirmed commit. A failed database rollback is reported as
an incomplete transaction; the service restores prior CSS but retains both old
and newly activated immutable background files because the database may still
reference the new one. The bounded response asks the administrator to review
Theme settings before retrying.
If restoring prior CSS bytes itself fails, the bounded controller response
reports whether a recovery copy remains and asks the administrator to check
server permissions. Existing direct POST/redirect and CSS-only saves remain
supported.

<a id="stage-gates-and-required-evidence"></a>

## Visual editor acceptance and evidence

Review the applicable checks on the authorized feature branch. Qualify the
new exact candidate after an edit.

- **Boundary:** Reconcile #125, route/selector and Theme owners, draft saving,
  audiences, attachments and read-only resources before dependent changes.
- **Preview/inspection:** Launch genuine signed-in and anonymous previews
  from the existing editor with unsaved CSS. Keep Home/Back, audience, viewport,
  title, draft and Exit controls available during scroll/resize. On anonymous
  denial route to nearest accessible ancestor or Home with generic notice and
  draft intact. Preserve ordinary visitor/private-media gates. Support
  hover/click, anchored Style/Follow, deliberate link navigation, ancestor,
  stable selector/count and background picking without accidental mutation.
- **Style/resize:** Preserve conflict reports, context profiles, safe property
  reset, exact-byte Cancel, non-saving Apply and immutable Undo/Redo. Cover hero
  alpha/radius and standard/WebKit backdrop filters, cards, links/buttons and
  headings/paragraphs. Use profile-approved bounded handles, no handles for
  ineligible axes/inline text, vertical-only hero and one operation per
  completed drag. After explicit save, compare the ordinary homepage's
  computed width, opacity, manual CSS and authorized image at the same viewport.
- **Width/background:** Keep width mode and last custom pixels in history.
  Reset session restores entry CSS and controls. Reset page width reveals the
  underlying draft value. Apply serializes CSS precedence without changing the
  Theme setting. Keep/Replace/Remove affects only the global image and only
  on explicit Save. Preserve fallback/gallery sources and live CSS/image on
  failed save.
- **Resilience/exit:** Prove reset, restore, clear, exit choice and focus behavior.
  Concurrent saves, selector misses, attachment failures, malformed CSS and
  navigation cannot discard pre-existing unsaved work or publish silently.
- **Qualification:** Keep real browser/app and model regressions, localization,
  all four TeX editions where affected, exact hosted CI and explicit remaining
  device/manual gaps.

Within one workspace, the last Custom pixel value is independent of the selected
preset and travels with grouped Undo/Redo history. The preset and custom
preference are editor state rather than Theme settings; re-entry derives the
displayed mode from the managed CSS and saved Theme baseline, so a Custom value
identical to Default or Wide can be displayed as that preset after reopening.

## Test and manual coverage plan

Extend existing focused owners instead of creating parallel save or Theme
workflows. Current contracts to retain include:

- `tests/theme_css_override_transport_test.php` and
  `tests/custom_css_preservation_test.php`: explicit save, admin/CSRF refusal,
  stale revision conflict, validation, atomic preservation, and isolation from
  preset/upload CSS and Theme settings. The transport contract also submits
  explicit Replace with PHP `UPLOAD_ERR_NO_FILE` and requires an actionable
  refusal with no CSS snapshot or file change.
- `tests/theme_custom_css_rendering_test.php` and
  `tests/theme_custom_css_browser_test.mjs`: existing editor markup, draft
  behavior, dirty-state guard, and browser workflow.
- `tests/theme_visual_css_draft_model_test.mjs`: managed-block byte
  preservation,
  fail-closed marker handling, value and selector admission, responsive scopes,
  safe terminal hero pseudo-element overlays and durable ownership, independent
  override preservation, idempotent reload, and immutable undo/redo snapshots.
- `tests/theme_visual_css_resize_model_test.mjs`: profile eligibility by actual
  public element and parent layout axis, vertical-only shell sizing,
  aspect-ratio
  bounds, CSS model-compatible changes, and invalid geometry refusal.
- `tests/theme_visual_background_workflow_test.php`: the existing explicit Save
  accepts a reviewed global Theme keep/replace/remove operation with revision
  checks, and proves stale/failed operations preserve CSS, Theme fallback mode,
  per-gallery sources and assets. Its real HTTP workflow also submits Replace
  without a selected upload field and requires an actionable refusal that leaves
  the complete saved CSS, settings, gallery metadata and background assets
  unchanged.
- `tests/custom_css_visual_preview_inspection_test.php`: typed refusal for
  unsafe stylesheet objects and inspection failures, exact 8 MiB acceptance,
  over-limit refusal, and unchanged CSS input bytes.
- `tests/public_visual_preview_policy_test.php` and
  `tests/public_visual_preview_workflow_test.php`: route/method/Admin/no-store
  policy, actual import and inspection refusals, exact-origin referrer context
  inheritance, audience preservation, public resource authorization, and
  no-write render state.
- `tests/theme_public_css_cascade_test.php`: generated Theme styles and public
  cascade, including page width and final override ordering.
- `tests/theme_upload_replacement_safety_test.php`,
  `tests/theme_original_asset_authorization_test.php`, and
  `tests/theme_asset_storage_safety_test.php`: Theme asset permissions,
  replacement safety, and file storage behavior.
- `tests/custom_css_preservation_test.php` and the composite-save contracts:
  CSS-only compatibility, stale CSS/background revisions, transaction rollback,
  and preservation of both installed assets on a failed composite save.

The disposable browser journey in `tests/support/gallery_workflow_browser.js`
uses real Admin and PHP-rendered home/gallery markup to distinguish selection
from activation, follow an actual server-rendered gallery link, style a real
heading, and preserve the managed draft through Back/Home before its explicit
background Save. After CSS Apply and successful Save, it reloads the ordinary
homepage without preview markers and checks that the computed main width, image
opacity, manual CSS and authorized Theme asset match the reviewed preview, with
no visual-editor draft style on the public document. The synthetic browser
contract provides broader interaction coverage for route allowlisting/history,
no-op inspection, stable selectors, Undo/Redo, handles, width reflow and
lifecycle
controls. Tests distinguish public, unpublished, gated and private galleries and
confirm that anonymous preview does not inherit administrator access to private
media.

Run the real database-backed preview HTTP workflow in every required database
job and the serial background workflow separately from the synthetic editor
fixture. Use a disposable install with public and private or gated galleries,
representative photos and an Admin account. For installed failures, distinguish
absent server-rendered subtab, disabled launch and iframe refusal. Inspect
sanitized reason categories, asset status/MIME/redirects, deployed bytes,
OPcache and proxy/session handling.

- Check Default/Wide/Custom/Full across header, main and footer. Match slider
  and number at 1024–2048 px, including enabled 1120/1440 px choices. Match the
  clamped iframe `.site-main` readout. Verify the last custom width and mode
  round-trip through Undo/Redo, Reset Width and Reset Session at their separate
  scopes. Compare saved CSS at identical preview and ordinary Home viewports.
- Exercise both 0–100% background axes and cover/contain. Mixed units begin
  blank, incomplete pairs do not edit and a complete pair groups in history.
  An effective Manual CSS `!important` mismatch warns only while it persists.
  A gallery target without a global image hides fit/position and conflict.
  Verify stale 409, invalid image 422 and rollback/uncertain rollback 503 keep
  draft and File. Save Remove keeps gallery sources and covers. Compare actual
  authorized Theme bytes, width, opacity, manual CSS and base styles in an
  ordinary homepage without draft markers.
- Drag with mouse and touch at 390 px. Verify aspect/bounds, one undo per
  commit and restoration on Escape, pointer cancel, selection replacement,
  iframe navigation and teardown. Check the same `pointerId` crosses the drag
  shield and pointer events recover. Enter/Space selects without activation,
  and only Follow navigates. Record observed desktop Chromium, Edge where
  available, Firefox, desktop Safari with trackpad, mobile Safari touch and
  Chrome touch. Keep unobserved device, high-DPI and pointer cases open.

## Documentation and localization ownership

When user-facing behavior is implemented, keep permanent references aligned in
`README.md`, `ARCHITECTURE.md`, `CODEMAP.md`, and `TESTING.md`; record any
high-impact compatibility path in `docs/COMPATIBILITY_LIFECYCLE.md`. Update the
maintained EN, CS, DE, and SV catalogs under `app/lang/` for every new label,
tooltip, control, status, and refusal message. Update all four administrator
manual source files: `docs/PHP_Gallery_Manual.tex`,
`docs/PHP_Gallery_Manual_CZ.tex`, `docs/PHP_Gallery_Manual_DE.tex`, and
`docs/PHP_Gallery_Manual_SV.tex`. This feature does not update Patch Notes or
compiled PDFs.

## Qualification boundary

Use GitHub Actions as the authoritative qualification path described by the root
`AGENTS.md`: commit the authored source, tests, and permanent documentation to
the authorized working branch; push that exact ref; allow candidate preparation
to own generated artifacts; and inspect the exact prepared candidate's full CI
summary before claiming completion. Never directly mutate `develop` or `main`.
Report the workflow URL, branch, prepared candidate SHA, immutable comparison
base, required job results, and any manual or unavailable browser coverage.
