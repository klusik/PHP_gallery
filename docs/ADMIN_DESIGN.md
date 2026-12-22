# Shared public and Admin UI design contract

The single versioned catalog of reusable Web UI families, owners, variants and
migration status is [UI_COMPONENT_CATALOG.md](UI_COMPONENT_CATALOG.md). Keep
that inventory and its source-contract guidance aligned when shared component
ownership changes; this document remains the broader visual design authority.

Gallery folder cards apply the selected aspect ratio to their cover image;
the shared folder tab and rim extend around that image. Never fit the entire
folder silhouette to the photo ratio. The WinApp central artwork owner supplies
this geometry; rendered pixel tests cover all six explicit ratios.

Large maintenance previews and completed reports start with compact per-gallery
summary disclosures. Fetch bounded file details only after expansion, preserve
visible loading/retry feedback, and replace proposals with the completed report.
Use Theme surfaces and foreground tokens, responsive wrapping and the existing
action hierarchy; details must not introduce horizontal page scrolling.

This document is the mandatory visual design authority for **every new or
changed public and Admin interface**. Apply it automatically before writing UI,
without asking the user to repeat the design requirements. Existing global
Admin styles are legacy
implementation constraints, not the design reference. Scope CSS to the feature
and override those legacy rules where needed; do not redesign unrelated Admin
pages as part of a focused change.

Contextual notifications, help and small action menus use a compact translucent
panel anchored beside or below the control that opened it. Keep the surrounding
page visible and usable, dismiss on outside click/Escape, and return keyboard
focus appropriately. Do not replace this interaction with a centered blocking
modal or dimmed page unless the task explicitly requires that interaction.
Use small transparent actions, mild rounding and Theme foreground/panel tokens.
Automatically inspect actual desktop and narrow-screen rendering, including the
production cascade, before handoff; source review alone is insufficient.

## Contextual panel reference

The approved visitor notification panel is the **default reference for new
contextual panels**, together with the PDF/music launchers. Reuse its production
markup/CSS treatment from
`Gallery\Views\view_render_gallery_visit_notifications()` and
`public/assets/styles/public-shared.css`. Keep the shared panel skin.
The panel follows the PDF/music launcher surface: mix the
Theme panel at 42% over the page, retain readable backdrop blur, and use Theme
line separators and compact 0.85rem heading text with a small accent icon.
Give the read-all action the presentation launcher's transparent outlined
treatment directly beside the notification list, shown only with unread news.
Keep the independent visit-completion toggle in the footer and the local-storage
note subordinate. Default to marking all galleries seen; offer the reverse only
when every authorized gallery is seen. Neither action changes the other state.
Omit technical index warnings from this public overview; unavailable evidence
must not be labelled as an empty verified notification list.
Without unread news, omit its whole heading/section and retain only the compact
visit action, adjacent Close control and subordinate local-storage note.
Keep the bell a quick overview with these two distinct bulk actions; individual
branch visit changes belong directly on the inline title status icon. Status
glyphs stay small but distinct: dotted circle, half-filled circle, checked circle
and sparkle. Give the unvisited state the strongest Theme accent and restrained
glow; keep completed checkmarks quieter. Center glyphs optically on the final
title line rather than aligning their bottoms with the text baseline.
Let notification panels grow naturally until they fill the viewport height,
keeping a small edge gap. Reposition upward before clipping a long list. Only
then scroll the notification list, with the heading and bulk actions retained.

## Visual language

- Use a compact, icon-first layout with translucent panels, mild rounding,
  a restrained active accent line, and a subtle active tint. The public PDF,
  music and presentation panels are the visual reference for these surfaces.
- Avoid framing individual controls or task rows. Help question marks are plain
  glyphs without circles, borders or button backgrounds. Separate content with
  space and subtle surface changes; reserve outlines for meaningful boundaries
  and visible keyboard focus.
- Follow the media player and WinApp visual language. Use
  `public/assets/styles/admin-gallery-media.css` and
  `public/assets/styles/admin-music.css` as the in-repository references, along
  with the current WinApp interface.
- Do not use large blue buttons with white text as prominent calls to action.
  Avoid hero panels and metric tiles for simple actions.
- Do not underline Admin UI text, labels, links, or controls. Use color,
  spacing, icons, and borders to communicate hierarchy and interaction.
- Every rounded surface must expose its actual surrounding surface outside
  its outline. Black or mismatched rectangular corner blocks are defects,
  including on nested cards, loading/metric badges and compact header controls.
  WinApp is Qt-only. Keep surrounding-surface and clipping behavior in the
  existing Qt presentation owner; retain readable themed fallback on platforms
  where shaping is unavailable. Do not remove a working control to hide a
  rendering defect. Verify actual rendered corners, focus, resizing and
  desktop/narrow composition through the current Qt fixtures. Screenshot
  creation alone is not a visual assertion.

WinApp's current style authority is `winapp/uploader/qt_theme.py` together
with the existing shared palette, artwork and Qt presentation owners. Use
native Qt Widgets and the existing Qt Quick scene for photo-heavy surfaces.
Reuse semantic action variants, theme tokens and native platform file/message
dialogs. Unboxed actions and range artwork must match the actual parent
surface. Keep compact header metrics, consistent glyph sizes, and accessible
pointer/keyboard interaction. Do not reproduce retired Tk styles, widget
constructors or tests. See the [binding Qt-only policy](WINAPP_GUI_BACKENDS.md).

## Component dimensions

- Keep the toolbar on one level. Its control target is 28 px with a 16 px glyph;
  preserve comfortable, accessible tap interaction on mobile.
- Public-page anonymous preview/Exit preview, Admin, Test run, Updates and
  Logout actions use compact 32 px-square transparent outlined icon controls
  with 16 px glyphs. Keep localized names as screen-reader-only text and native
  hover tooltips, including disabled Test run and pending Updates states.
  Anonymous Admin login uses the same treatment, including in anonymous
  previews. Show gallery map uses a pin icon matching the existing gallery hero
  actions and retains its localized tooltip and accessible name. Header and
  gallery-map targets grow to at least 44 px on narrow/coarse screens; language
  choices remain governed by Theme settings.
- Use the existing [shared action](#shared-button-appearance),
  [switch-track](#switches-and-row-anatomy) and [overlay](#controls-and-layout)
  dimensions for their respective components.

## Admin information density

Standalone Admin uses the built-in document palette and typography in
`ui-tokens.css` so operators can repair public appearance from Theme even when
the public gallery becomes unreadable. Use the same canonical components in
Admin and public documents. The Admin layout loads only trusted assets. Public
Theme, branding and Custom CSS belong to the public document and its isolated
preview. The [component catalog](UI_COMPONENT_CATALOG.md#admin-workspace-composition)
defines the workspace headers, surface roles and width variants.

Maximize useful content in the visible Admin workspace. Treat unused working
space as a layout defect. Put related values, filters and actions together in
compact tables, toolbars and horizontal setting groups whenever width allows.
Use the available desktop and ultrawide width for working content. Wrap
intentionally on narrow displays while preserving readable type, accessible
interaction targets, visible focus and necessary information.

Start the narrow layout with the work the user needs to do on mobile. Condense
navigation and offer secondary filters, settings and row details on demand.
Use the existing icon system for familiar controls with localized names,
44 px targets, and visible keyboard focus. Keep primary content and actions
in compact rows and let long translated labels wrap in their disclosures.

Remove decorative elements, repeated context, excessive margins and padding,
unnecessary card nesting and fixed component heights without a functional
reason. Use inline summaries for short values and display detailed controls
and diagnostics only where they help the current task. Keep table rows compact
when they offer contextual actions.
Within an existing surface, use the flat disclosure for secondary settings or
diagnostic groups. Its single divider keeps the shared keyboard and touch
target in place while the native summary controls the expanded content.

Admin Logs keeps the active severity count visible and exposes individual values
on demand. Event details retain the full event key and message when the table
shortens either value. Copying uses the authenticated TXT selection and
formatter with a request-owned stream. Copies that exceed an interactive limit
return a size message without placing partial text on the clipboard. Complete
TXT exports retain their resumable queue. Scheduled maintenance and queue
admission reclaim expired results according to the existing 24-hour retention
policy and preserve unexpired results and leased work.

Maintenance & archives uses a single metric strip, a compact retention summary
with an editor on demand, and a short discovery indicator in the archive list
header. The list uses the working width and starts high enough to show as many
archive days as possible. Group archive parts under their day.
In the mobile list, make the archive date the open action. Pair the record
count and ZIP size beneath it and place Download and More alongside. Keep
archive creation details and less frequent operations in the contextual menu.

Compare before and after in the same actual viewport at 100% zoom, with the
same Theme, locale and dataset. Count complete, usable rows visible without
scrolling and record the control heights, vertical space before the first row,
and width devoted to the task. Inspect gaps, alignment, decoration, the narrow
layout and focus behavior. Verify computed contrast and typography using the
served application styles and the saved light and dark Theme settings.

In the gallery Display tab, the Description overlay section uses the same
group surface and native switches as the surrounding settings. Keep the
basic style controls on one row when they fit. The preview places its mode
selector beside the label. Stack the controls and preview by the editor's
available width. Group outline and shadow with their own settings inside the
advanced disclosure.

## Gallery inventory controls

Show an indeterminate, accessible activity cue while the deferred Galleries
workspace loads, including a retry. Reveal newly expanded gallery rows using
the Admin side-panel motion duration; honor zero duration and reduced motion.

Keep gallery visibility, own password and feature controls as compact unboxed
icons with localized accessible names and tooltips. Enlarge the glyphs without
adding colored backgrounds; use Theme foreground/accent, a clear disabled slash,
an inheritance marker and visible keyboard focus. An inherited effective-off map
is muted without a slash; an explicitly disabled map also carries the slash.
When an explicit OFF overrides an inherited ON, show the slash and icon in
orange at full opacity. Derive that baseline from the nearest ancestor override
or the global default, never from the local effective value.
The map icon cycles inherited, on and off for the selected row; descendants
with inherited settings resolve the new preference
through their normal policy. Other feature icons save one gallery immediately.
Background remains a status indicator. Preserve the existing voting/game
dependency, stored results, token-only access indication and the owned workspace
refresh. Never replay a write whose response was lost; reload authoritative state.
On narrow or coarse screens retain 44px action targets within the scrollable
gallery table.

## Public search and pagination

Public search and pagination follow the same compact visual language as the
media panels and public header actions. Their shared surface tokens belong to
`public/assets/styles/public-shared.css`; search layout belongs to
`public/assets/styles/public.css`. Keep changes scoped to public pages.

Public tags, search text, map chrome and PDF/music panels use the Theme
foreground/panel pair. Accent hues remain decoration where small text would
otherwise lose contrast. Expanded information panels retain enough panel backing
to obscure underlying text. The map Close action uses the same transparent,
compact treatment as other public actions. Floating Top/Down controls use icons
with retained accessible labels; the widget geometry owner keeps floating panels
clear of primary gallery/photo previews as well as header and action controls.

- Use a translucent Theme panel surface, a quiet foreground-derived border,
  and rounding capped at 8 px while respecting smaller Theme radii. Text,
  borders and accents follow the selected Theme, including dark themes.
- Pagination controls have a 32 px minimum target on desktop. Indicate the
  current page with a restrained accent tint and a muted 1 px inset line;
  keep the label in the normal foreground color. Disabled
  controls remain visibly muted; the page count has a small readable surface
  over photographic backgrounds.
- Keep search flat and compact, with the scope switch and clear action in
  the same row on desktop. The selected scope has a subtle accent tint. The
  clear action has a transparent resting surface and is absent when hidden.
  Result panels use the same border and radius with a denser readable surface.
  Desktop search is 32 px high, including its border and visible clear action.
  On the administrator's home-page creation toolbar, keep the adjacent create
  action at the same height, including when search is disabled. The mobile
  interaction minimum remains at least 44 px.
- Show a visible keyboard outline on pagination links, the scope option and
  the clear action. Search focus highlights the field boundary and accent line.
- At viewport widths up to 640 px, use 44 px minimum interaction targets and
  place the scope option on its own row. Pagination wraps naturally without
  horizontal scrolling. These changes preserve the existing search behavior,
  native checkbox semantics, page URLs and no-JavaScript pagination.

### Live filter request lifecycle

Invalidate superseded requests at the input event, before debounce. Capture
each request URL once. Check freshness before and after JSON parsing, then
commit rows, counts and history only for the current response. Extend the
existing fixture with an older response during debounce and a stale body
finishing after newer data, including an empty result.

## Public gallery Admin bars

Anonymous preview belongs in the public header beside the signed-in actions.
Only an actual administrator receives its prepared same-installation URL;
active preview keeps an explicit Exit preview action in that same header.
Do not reserve a separate preview block or idle reorder instruction row.
Card handles already explain drag ordering. Keep the reorder data owner and
live progress/saved/error feedback, showing its row only when actionable.

The date-sort controls use a compact glass bar: 42% Theme backing, lines and
rounding capped at 8px. Keep short icon/label actions at 28px on desktop and
44px on narrow/coarse screens. Date choices use a restrained active tint and
accent line; only saving the preview persists the order. Preserve native links,
POST/CSRF fields and the visible active anonymous-preview state. Routine
explanations sit behind plain question marks using the existing
`gallery-media-panels.js` disclosure owner: trigger anchoring, viewport fitting,
outside/Escape dismissal and focus return. Native details remain available
without enhancement. The shared bar styles belong to `utilities.css`;
public search retains its own existing layout.

Public map chrome uses the same 42% glass surface, quiet Theme lines and
rounding capped at 8px. Keep the map title compact, Close transparent and the
reset/zoom/follow controls in a wrapping toolbar over the map. Follow uses the
native 26 by 14px switch with 28px desktop / 44px narrow or coarse targets.
Apply the shared Leaflet control styling to gallery maps and the lightbox's
normal, fullscreen split and slideshow map presentations. Preserve modal map
keyboard ownership, Escape/focus return, viewport memory, markers/routes,
provider attribution and fullscreen geometry. The large map remains a viewer;
small contextual help continues to use the anchored panel contract.

## Public Picture manager HUD

Hide an empty manager above the viewport, retaining an invisible 8px top-edge
hover target. Hover reveals and opens it; a nonempty selection keeps it visible.
Visible keyboard focus and an open help popover also preserve access. Touch
users reveal it by selecting a card. Keep the summary narrow when collapsed
and the expanded task surface bounded independently of gallery page width.
Selection actions stay on one line where space allows, followed by the
destination picker and available actions. Move supports photo-only or physical
subgallery-only selection. Copy to an existing destination is photo-only.
Creation uses a native disclosure rather than a permanently visible second
form. The parent picker, gallery title and optional folder remain available
inside it. Keep the summary short and describe physical gallery creation in
its localized tooltip. Keep field labels and accessible names independent of
placeholders.

Selection gestures and copy/move explanations belong behind a plain `?`
auto-popover, with native keyboard activation, Escape and outside-click
dismissal. Keep search results in the panel flow so the open picker grows with
the results. Place routine instructions in help and offer the directory link
with empty or unavailable catalog results. Apply backdrop blur to the panel
itself so the underlying gallery title stays out of the controls.
Idle status is quiet; progress, success and errors remain visible. Scope all
styles to the Picture manager and use Theme `--ink`, panel and accent tokens.
Use 28px desktop and 44px mobile controls with visible keyboard focus.

## Controls and layout

The presentation share overlay follows these same public/Admin tokens: a
translucent Theme surface, at most 8px rounding, quiet foreground-derived lines,
26 by 14px switches and thin unboxed ranges. Copy/Close are transparent 28px
icon actions with 16px glyphs; narrow/touch layouts use 44px interaction targets.
The URL field keeps a restrained translucent surface and enough width for a
short root link. Preserve visible keyboard focus and native forced-color
controls. Scope overrides to this overlay, including its retained Admin
ancestors, so legacy white fields and filled blue buttons cannot take over.

The presentation launch confirmation uses the same translucent Theme panel and
compact transparent Start/Close actions, with 28px desktop targets, 16px glyphs
and 44px narrow/touch targets. Keep the localized Start label, visible keyboard
focus, muted disabled state and system colors in forced-color mode.

- Use short labels with small `?` context-help controls for longer explanations.
  Help must open by mouse click and keyboard activation, close on outside click
  and Escape, and expose an accessible name and relationship to its content.
- Use standard switches and immediate autosave for binary Admin preferences,
  following the [Admin settings reference](#admin-settings-reference).
  Show saving, saved, and failure states beside the affected setting.
- Progressively replace visible checkbox boxes with small switches when their
  owning interface is edited. Apply this direction across public and Admin
  interfaces, preserving native input behavior, labels, keyboard operation,
  checked/disabled state and form submission. Use a compact 26 by 14 px track
  with an 8 px thumb as the public search reference; the surrounding label
  provides the comfortable click/tap target. Keep the active tint restrained,
  including in dark themes. Respect forced-color settings with a visible native
  control. Keep each migration within its owning feature's scope.
- Group work into logical tabs or sections. Use a fluid grid that gives each
  control the space it needs; keep items inline when they fit and do not impose
  a two-column cap.
- Use the Features group surfaces and one to three flowing columns for Admin
  settings. Keep individual controls unboxed and each group's height independent
  of its neighbors. The detailed reference below defines the approved density,
  heading treatment, row order and persistence interaction.
- When a setting has its own detailed configuration, link both its visible
  name and its trailing settings arrow to the same prepared destination.
  Keep the switch and help trigger as independent controls.
- Keep common actions and important status visible. Put technical detail behind
  contextual help or a disclosure when it is not needed for the ordinary task.

## Admin settings reference

This is the default authoring pattern for new or changed Admin preference
interfaces. Its approved visual reference is **Appearance > Features**, with
the specialist settings interaction demonstrated by
**Dashboard > Maintenance > Content and display**, reached from the Public live
search settings link.
Use this reference automatically when editing the owning settings interface.
Older specialist pages may still await migration; the rule does not claim that
all existing Admin forms already autosave or authorize a wider redesign.

The pattern combines compact switches, immediate persistence, clear group
headings and one to three independent columns. Keep ordinary preferences
visible at a glance. Use the shared component tokens and the feature's existing
configuration/mutation owners when applying it elsewhere.

### Group surfaces and headings

Wrap related preferences in one semantic section with a short heading. Use the
heading level appropriate to its parent; the Content reference uses `h3`.
Frame the whole group once. Individual rows, switches and question marks retain
their flat appearance, with no nested cards or decorative shadows.

The following values describe the approved reference. CSS pixels (`px`) apply
to geometry and interaction targets; `rem` values follow the user's base text
size. Admin settings use the built-in palette.

| Part | Reference treatment |
| --- | --- |
| Group surface | `--ui-surface-bg` on the standard `ui-surface`. |
| Group outline and row lines | `1px solid var(--ui-border)` |
| Group rounding | `--ui-surface-radius` |
| Group inner spacing | `.2rem .65rem .35rem` at top, sides and bottom |
| Space between groups/columns | `.65rem`; no stretched group heights |
| Heading strip | At least `38px` high; `.25rem .65rem` padding; span the group's inner width |
| Heading boundary | Use spacing or a quiet divider. Use a subtle fill where a heading has its own controls or labels a dense table. |
| Heading type | `var(--ink)`, `.85rem`, weight `650`, line height `1.25` |
| Setting rows | At least `32px` high on desktop; thin bottom separator, omitted on the last row |
| Setting names | Reference `.82rem`, weight `600`; permit natural wrapping |
| Subordinate information | Quiet foreground/panel mix; counts and compatibility remain readable |

Let a long heading or translated label grow vertically. Minimum heights are
density targets, not clipping boxes. Use a short page toolbar for the section
title, help and common actions; avoid repeated introductory paragraphs above
each group. The group heading is a label by default. A group master switch
belongs only to a real supported bulk preference operation, as in Features;
do not infer such an operation from matching the visual style.

### Flow and responsive behavior

Use whole groups in a top-to-bottom column flow, then continue in the next
column. Preserve this group order in the DOM and keyboard navigation. The Content
reference uses CSS multicolumn layout with `column-width: 300px`,
`column-count: 3` and `column-gap: .65rem`. The preferred width leaves room for
short names, help and compact controls; the count caps the workspace at three
columns. The browser fits one or two columns when three will not fit. Choose
the usable width from the actual workspace after Admin navigation and panel
padding, rather than assuming a viewport breakpoint alone determines it.

Keep each group together with `break-inside: avoid` and retain its natural
height. Do not arrange the groups in a shared table or shared grid rows, impose
equal heights, or reserve blank space beneath a short group to match a taller
neighbor. A local grid/flex row inside one group is appropriate for aligning its
own controls. Do not split a group or make each preference its own card merely
to fill columns.

On narrow screens, use a single column that can shrink below the preferred
column width. Allow labels, compound controls and the toolbar to wrap without
horizontal scrolling. At `max-width: 640px` or `pointer: coarse`, surrounding
switch labels, name links, help and action controls have at least `44px`
interaction height. The visible switch track remains compact. Avoid fixed
group heights and independent scroll areas inside ordinary settings blocks.

System health follows these flowing groups by user task: runtime/recovery,
access/sign-in, galleries/files, maps/routes, public features/reports, and tools.
Healthy storage rows use a quiet checkmark with an accessible state name;
configured-off integrations use a dash. Keep the check's purpose and test limits
in anchored question-mark help, and safe database identifiers/references in
Details. Put missing/unknown records before healthy peers and keep their impact
and next step visible. A storage snapshot must never imply an end-to-end test,
verified external connectivity, or blanket system readiness. Viewer diagnostics
retains guarded progressive autosave and its native POST/Save fallback.

Telemetry separates Overview, Collection and privacy, History and maintenance,
and Reports with native links enhanced into local tabs. Preserve the selected
tab through its query URL, reload and browser history. Collection, privacy,
viewing limits and retention use independent flowing groups and one preference
per native form. Keep historic metrics compact, detailed explanations behind
anchored help and schema/save failures visible. Clearly label standalone HTML
reports as new-tab outputs and related Settings/Logs as separate destinations.
Return standalone reports as private inline HTML so the native new tab keeps
the rendered document visible. Retain its safe suggested filename and ordinary
Admin/schema boundaries; opening a report must not become an attachment-only
download that discards the new tab.
Rollup/purge remains a separate explicit POST action with a compact result page.
Telemetry reuses the Features/Maintenance group surface and heading rules in
`admin-feature-settings.css`. Keep their negative heading margins and bottom
rule intact: a broad page-level heading reset must not inset the strip. Compare
the rendered strip with Appearance's Site identity group before qualification,
including its full width, rounding, spacing and Theme colors. On narrow screens,
grow headings containing help to fit their 44px targets without overlapping
the first setting row.
Overview rankings link photo names and gallery names directly to their ordinary
public destinations. Keep their existing typography with a quiet underline and
visible keyboard focus. Six small daily bar charts sit inside the flat metric
strip; use Theme colors and preserve gaps instead of fabricating zero days.
Each metric has its own scale, native value tooltips and a shared keyboard-
accessible daily-data disclosure. Retain the exact image/thumbnail byte scope
of the headline, excluding downloads from that chart.
Photo-row preview icons reuse the gallery Images editor's delegated preview
owner and authorized thumbnail destinations: hover/focus reveals, click pins,
and Escape/outside actions dismiss. Keep the icon separate from the native
name link; request its thumbnail only after preview interaction.

Edit tags keeps the catalog, selected editor and usage references in independent
compact translucent groups. The catalog stays beside the editor on desktop;
the editor and usage can share the remaining row when their preferred 300px
width fits. Stack complete groups on narrow screens and retain an editor jump
beside the catalog heading. Catalog rows remain native links with an accessible
current selection. Repeated identical name/slug and filtered media-type labels
need no duplicate text. Field help opens beside the label; content edits retain
explicit Save, existing POST/CSRF fields and media-specific public actions.
Images and Galleries are direct-assignment filters over the shared visual tag
vocabulary; the filter help explains global edit scope and scoped counts.
Filter and sort selections submit their native GET form immediately after a
change; hide Apply only after enhancement, retaining it without JavaScript.
Changing usage clears the prior selection; sorting retains the selected tag.
Keep Documents visibly reserved and disabled until PDF tagging is implemented;
never present its placeholder as an available editor or verified empty catalog.


### Shared button appearance

`public/assets/styles/ui-button.css` owns the common visual foundation for
native buttons and submit/button inputs on public and Admin pages. Existing
button-like links use `.button`; use `.ui-button` for new explicit button-like
links. These selectors share the same Theme-based styling without changing
native form or link behavior. Use `.secondary` or `.ui-button--secondary` for
secondary actions, and `.danger` or `.ui-button--danger` for destructive ones.

Keep controls compact, with a light Theme surface, subtle border, accent text
and visible keyboard focus and disabled states. The shared default is at least 28px high on desktop and 44px on narrow
or touch screens. Context owners may adjust the placement and geometry of
specialized icon controls. Table sorting and small contextual actions such as
row Play use the borderless `.ui-button--quiet` variant; existing scoped table
controls may use the same shared rule without changing their native markup.
Targeted user custom CSS can override the shared defaults. The public language selector
retains its own configured colors, padding, radius and active-state design.

Use the [Web UI component catalog](UI_COMPONENT_CATALOG.md#families-and-examples)
for tabs, breadcrumbs, tables, lists and tags. Tab selection follows the
controlled panel, linked navigation uses `aria-current`, and selection of
table rows follows the native checkbox. Keep typography and state presentation
with the shared stylesheet and keep column widths, drawer placement and drag
geometry with the feature. Public tag appearance uses its own Theme tokens.

### Switches and row anatomy

Render binary preferences as switches, with no visible square checkbox in
normal themes. Retain the native input's checked/disabled state, associated
label, keyboard activation and form submission; a styled `input[type=checkbox]`
is the reference implementation. Follow [forced-colors behavior](#forced-colors-behavior).

Use `ui-switch` on the native checkbox for existing and new switch controls.
`public/assets/styles/ui-switch.css` owns their shared track, thumb, focus,
disabled, mixed-state and forced-color presentation for public and Admin pages.
Keep placement and tap-target layout with the surrounding interface; keep
selection checkboxes, form submission and persistence with their existing owners.

The reference switch has a `26px` by `14px` track and an `8px` thumb. Its quiet
off track mixes `--ink` at 8%; the on track mixes `--accent` at 23%, with a
restrained accent border. State remains distinguishable by the thumb position.
The label supplies a minimum `28px` desktop interaction height and the larger
narrow/touch target. Do not enlarge the visible track to create that target.

A single preference row reads visually as **switch, name, plain question mark,
subordinate status, trailing settings arrow** where those items apply. Keep
the name and its help close together. Avoid repeating Enabled/Disabled in a
separate visible column when the switch already conveys it; retain accessible
state and name. A compound setting keeps a short shared title and separately
labelled switches, wrapping onto a second line when useful. Each choice retains
its own meaning; the shared title does not become a new master preference.

Keep catalog/item selection controls governed by their selection semantics;
selecting a row is not a persisted binary preference. Explicit tasks such as
resetting gallery overrides or regenerating paths remain separate actions with
their existing safety requirements. The autosave rule concerns preferences and
does not turn bulk/destructive operations into switches.

### Forced-colors behavior

Preserve native accessible rendering and system colors in forced-colors mode.
When required for system contrast, show the native input for compact switches.
Keep each control's checked, disabled, focus and selection behavior.

### Names link to detailed settings

Whenever an item has a dedicated configuration destination, make the visible
item name a native link and retain the trailing settings arrow as a second
shortcut to **the same URL**. This is a general Admin rule, not an exception
for Public search. Use the prepared canonical destination for both links,
including the correct section, installation mount and locale. Do not maintain
two independently assembled routes for the same row.

Both links preserve the compact name typography and normal Theme foreground,
without an underline, filled button or extra explanatory text. Retain a visible
keyboard focus outline and accessible destination name for the icon-only
arrow. The link target grows to the narrow/touch minimum without enlarging the
glyph. Normal browser link behavior, including opening in another tab, remains
available with and without JavaScript.

The name opens configuration; the switch changes the preference; `?` opens
help. Keep these three interactions separate. Do not wrap the switch or help
inside the anchor, turn the entire row into a navigation click target, or use
the linked name as a switch label that also toggles on navigation. Where there
is no configuration destination, retain a plain name with no dead link/arrow.

### Immediate save and factory information

With JavaScript enabled, toggling a binary preference immediately sends its
change through the owning authenticated, CSRF-protected mutation route.
There is no second Save button, checkmark action, confirmation dialog or
page navigation for that preference. Enhance the existing form only when
autosave is bound; retain its classic Save/POST fallback without JavaScript.
Independent help and link navigation never submit the preference form.

Use compact, localized feedback beside the affected control, with an accessible
live status. Idle rows do not reserve an explanatory/status paragraph. During
saving, visibly mark the pending operation and temporarily disable the controls
in that form to serialize its write. Other groups remain usable. Show Saved
only after the server confirms the canonical persisted state; apply the
returned values and existing shared mutation-completion contract.

An authoritative refusal shows its reason and returned persisted values. A
timeout, lost response or malformed result leaves completion explicitly
unverified. Read authoritative state automatically before asking the user to
repair anything. The native gallery editor owns a revision-fenced coordinator:
it reconciles the desired field through a fresh authorized read, retries a
definite conflict once, and permits a second uncertain write only against an
unchanged complete baseline/revision. Unresolved text remains editable with
inline feedback; there is no manual reload or confirmation step. Other forms
whose owner has not implemented this coordinator keep their existing guard.
Do not blindly replay a write, report success or invent
a rollback when the server may already have committed it. The Content reference
bounds a write at `15000ms`; preserve the owning route's safety and reconciliation
contract when adopting this interaction elsewhere. Coupled fields travel with
their peer state rather than overwriting it with a guessed default.

Native capture progress presents status and zero repair actions. The application
restores the same approved destination or durably retains pending originals and
ends the interrupted capture automatically. Persistence failure retries quietly
without falsely releasing its guard; live HTTP transport keeps its owner. Shared
buttons, panels and status surfaces still inherit the central native UI library.

The switch/label tooltip states **Factory default: Enabled/Disabled** using
localized text and canonical factory metadata from the setting's owner. Expose
the same information to assistive technology, as the reference does with an
accessible description. Factory means the declared installation default,
independent of the current saved value, effective capability state and upgrade
fallback. Never infer it from whether the switch is checked. Missing metadata
does not justify inventing a factory value. Do not add a permanent explanatory
paragraph or a duplicate factory column to this compact specialist layout.

### Context help and review

Routine descriptions, technical details and crawler sampling prose belong
behind the adjacent plain `?`. Use the approved nonblocking translucent popover,
anchored to its own trigger and bounded by the visible viewport. It closes on
Escape or outside click and follows scroll/resize without shifting the rows.
Retain the native disclosure fallback when enhancement is unavailable. Counts,
compatibility warnings, disabled reasons and save failures needed for a safe
decision remain visible in the row.

For each migrated owner, verify the actual production cascade and rendered
desktop/narrow result. Check one-, two- and three-column flow, unequal group
heights, translated/wrapping labels, keyboard focus, narrow/touch targets and
viewport-bounded help. Confirm the title and arrow resolve to the same settings
destination and neither changes the preference. Verify immediate save feedback,
authoritative refusal and uncertain-result handling through the existing test
owners and [hosted qualification](../TESTING.md#hosted-coverage-ownership). Preserve
no-script forms, Theme colors and forced-color controls. Record any missing
manual/device coverage rather than treating source review as rendered proof.

The concrete owners are:

- `public/assets/styles/admin.css`: Features group reference.
- `public/assets/styles/admin-feature-settings.css`: scoped specialist group,
  row, switch, help and responsive styling.
- `app/views/admin_dashboard.php` and
  `app/views/admin_dashboard_sections.php`: semantic Content groups, links,
  forms and canonical factory tooltip attributes.
- `public/assets/gallery-modules/admin-dashboard-workspace.js`: progressive
  autosave, visible completion states and trigger-anchored help.
- [Admin settings inventory](ADMIN_SETTINGS_INVENTORY.md): migration scope,
  prepared settings destinations and preference owners.

## Responsive Admin navigation

Preserve the existing expanded vertical menu as the desktop default. Its compact
transparent double-chevron action collapses labels into the existing icon rail;
group separators, accessible names and current-page indication remain available.
Both desktop states scroll with the document, with no independent menu
scrollbar or viewport-height clipping. The final account action must remain
reachable through ordinary page scrolling and keyboard focus.
Keep this preference in browser-local storage, scoped to the installation asset
mount. Do not add an application setting or database write.

At the existing 1100px single-column workspace breakpoint, show a labelled
hamburger with a 44px target. Keep the same grouped navigation in a translucent
panel anchored directly below that trigger. Opening it overlays the content
without pushing the page down. Bound its own scrolling to the available viewport
and account for the real header height. Use the approved 42% Theme panel backing
and backdrop blur; avoid an ancestor blur that prevents the child panel from
blurring underlying content. Group headings and actions must remain readable.

Use ordinary labelled navigation landmarks and links. The mobile trigger exposes
`aria-controls` and `aria-expanded`; Tab/Shift+Tab retain native navigation.
Escape, outside click, leaving the navigation and selecting a destination close
the panel. Escape and an activated same-document destination restore trigger
focus. Returning to desktop restores its independent expanded/collapsed choice.
A new page always starts with the mobile disclosure closed. Preserve all links
when JavaScript is unavailable; unavailable storage keeps changes in memory.

## Implementation review

Inspect the actual production CSS cascade and computed specificity for the
changed controls. Legacy global Admin selectors can override new feature styles;
confirm the scoped feature rules win in the rendered interface. Review desktop
and mobile layouts, keyboard access, tap targets, focus visibility, and reduced
motion where animation is present. Keep the change within its feature scope.

## Theme Language workspace

Language follows the Features surfaces with independent interface-language and
viewer-choice groups. All native checkboxes, including compound designer drafts,
use the compact switch treatment. Keep longer scope explanations in anchored
question-mark help. Language choices use bundled flag assets in both the closed
combobox and its keyboard-accessible list; retain the original named select as
the submission owner and unsupported-browser fallback.

Admin language, public default and the coupled viewer enabled/language list save
separately. Exclude neighboring Theme, design and JSON drafts from these requests.
Use canonical response values and the shared mutation completion owner. An
uncertain or refused write locks only its group, blocks legacy full-form replay,
and offers passive reload without automatic retry. Admin language offers an
explicit interface reload so unrelated drafts are not lost unexpectedly.
The designer remains one staged object with explicit Save theme, local preview
and resets. Pack and diagnostic actions retain their explicit authority.
Opt the nested Language tabs into `language_subtab` URL persistence, preserving
the primary hash, other query fields, reload and browser history.

## Theme Appearance workspace

Apply compact flowing groups to all five Appearance subsections while keeping
one shared preview and its existing browser-local bounded divider. Group height
is independent; labels, colors and precise numeric alternatives remain readable
at the minimum settings width. Keep swatch/HEX ownership and staged preview
semantics intact. Routine scope and animation explanations use anchored plain
question marks. Display numeric units and retain explicit Save theme for colors,
text, selects and ranges.

The five binary preferences use native compact switches with canonical factory
descriptions and isolated immediate saves. Each request carries one allowlisted
setting, desired boolean and CSRF token. Reuse existing layout/advanced owners,
capability gates and hero-tag public revision effects. Reconcile canonical
values through existing preview events; refusal/uncertainty locks its switch
and prevents full-form replay until passive reload. Other drafts remain intact.
Native forms remain the permanent no-script fallback. Appearance opts into the
shared URL-backed subtab owner, accepting old full panel IDs and short values.
