# Admin Settings Inventory

This inventory defines canonical ownership for site-wide PHP Gallery settings.
The centralized `admin_settings` page is a discovery and safe-editing layer over
these owners. It is not a second persistence implementation.

## Administrator update email

`release_email_notifications` is a canonical default-enabled feature with one
storage key, `feature_flag.release_email_notifications.enabled`. Features and
Account use the same preference; OFF preserves saved addresses and language
metadata. The account destination is `admin_account#account-release-email`.
The existing mail-delivery controls on Account own PHP `mail()` (default) or
explicitly selected/configured SMTP and optional sender information. Password
recovery's enable switch does not control update announcements. A sample is an
explicit consequence of saving a changed address, independent of automatic-mail
opt-out. The shared Features registry supplies centralized discovery.

## Source audit

`app/services/admin_settings_registry.php` owns machine-readable stable IDs,
keys, current/default resolvers, validation, migration status, sensitivity and
specialist routes. Keep persistence with the canonical owners below.
[Original controller audit and unsplit-handler observations](https://github.com/klusik/PHP_gallery/blob/a68b7a57e8c55ee3038915ef9466c72b6d1df3ba/docs/ADMIN_SETTINGS_INVENTORY.md#L20-L67).

## Configuration Audit coverage and actions

Configuration Audit consumes the existing owners; it is not a second registry
of default values. `configuration_audit_policy.php` explicitly selects these
Admin Settings registry IDs (the resolved canonical storage key is audited for
each):

```text
base_url, site_name, public_language, public_language_selector_enabled,
public_language_selector_languages, public_language_selector_design,
url_rewrite_enabled, public_home_search_enabled, theme_page_width,
theme_gallery_description_layout, theme_breadcrumb_style, pagination_enabled,
pagination_columns, pagination_rows, home_gallery_grid_columns,
home_gallery_grid_rows, tag_page_gallery_grid_columns,
tag_page_gallery_grid_rows, tag_page_gallery_description_layout,
theme_hero_tag_visible_limit, theme_hero_tag_sort_mode,
theme_gallery_info_motion_ms, theme_admin_side_panel_motion_ms,
public_thumbnail_rendering_mode, gallery_pdf_render_dpi,
theme_lightbox_browsing_mode, exif_gps_maps_default_enabled,
thumbnail_background_warmup_enabled, thumbnail_maintenance_notice_enabled,
admin_legacy_upload_navigation_enabled,
download_archive_pdf_global, download_archive_music_global,
music_show_file_extensions, admin_upload_client_format_mode,
admin_upload_auto_rename_enabled, browser_upload_enabled,
browser_upload_default_worker_count, browser_upload_max_worker_count,
browser_upload_hard_worker_cap, browser_upload_batch_size_policy,
browser_upload_zip_size_threshold_ratio, browser_upload_max_items_per_batch,
browser_upload_max_zip_batch_bytes, browser_thumbnail_rebuild_source_chunk_bytes,
seo_request_guard_enabled, seo_request_guard_logging_enabled, dev_mode_enabled,
remote_favicon_discovery_enabled, gallery_trash_enabled,
gallery_trash_auto_purge_enabled, gallery_trash_retention_days,
gallery_trash_purge_batch, application_autoupdate_enabled,
site_maintenance_enabled
```

Additional coverage is sourced from `telemetry_admin_editable_setting_definitions()`
(the 14 editable telemetry preferences), every feature registry entry whose
storage source is `feature_flag` (including absent keys for coverage, but only
explicit stored values produce capability findings), and the domain policy:
`thumbnail_compatibility_mode`, `password_reset_enabled`,
`password_reset_transport`, `password_reset_smtp_host`,
`password_reset_smtp_username`, `password_reset_smtp_password`,
`application_autoupdate_interval_seconds`,
`site_maintenance_window_minutes`, and `galleries_root`.
Google sign-in configuration contributes the status IDs `google_login.enabled`,
`google_login.client_id`, and `google_login.client_secret`; only an enabled but
incomplete configuration produces a finding, and credential contents are
never included. The two scheduler preferences resolve defaults and effective
values through their existing option/validation services. The gallery storage
root is reported as a critical missing-required condition when absent.
Maintenance credentials and ZIP cache path checks remain with their current
operational owners.
The old `experimental_upload_*` and
`experimental_thumbnail_rebuild_source_chunk_bytes` keys are included only
when present, as retired-key findings. Coverage is the union of the actual
resolved registry keys and those policy inputs; it excludes per-gallery/per-user
values, arbitrary configuration-file contents, telemetry events, filesystem
inspection, and unregistered app settings. Telemetry coverage is unavailable
when its settings schema cannot be inspected.

Each pass uses one bounded bulk app-settings read (up to 1,024 rows and 4,096
bytes per value) and a two-second monotonic work budget. The persisted
sanitized snapshot is limited to 128 KiB. Expired acknowledgements are removed
in batches of at most 256 per evaluation; this is a cleanup batch size, not a
claim about measured table size or total account cardinality.

Defaults, accepted values, and effective-value provenance come from the
canonical Admin Settings entry/resolver, capability policy, telemetry
definitions, or named domain service. `explicit`, `default`, `environment`,
`fallback`, and `configured` identify how the displayed effective value was
obtained; they do not imply that every owner has a historical default. Status
values for credentials and paths disclose presence/configuration only. Invalid
values use the owning fallback and are reported as invalid; a recommendation
may differ from both current and default values. Cross-setting checks include
upload worker ordering, feature dependencies, required HTTPS base URL for
cooperative galleries, required SMTP host when SMTP delivery is active, and
telemetry retention/detail recommendations. Classifications include
customized, missing optional/required, invalid, conflicting, recommendation,
legacy, not applicable, and unknown/unavailable. Severity is rule-specific.
The legacy thumbnail finding reports the opt-in JPEG compatibility mode.
The persisted critical count is computed independently of the active
acknowledgement count.

Restore default is deliberately limited to the four keys in
`CONFIGURATION_AUDIT_RESTORABLE`: `admin_legacy_upload_navigation_enabled`,
`admin_upload_auto_rename_enabled`, `gallery_pdf_render_dpi`, and
`public_thumbnail_rendering_mode`. The action locks the explicit app-setting
row, rechecks the published finding fingerprint, calls the existing Settings
normalizer/save owner and verifies the stored result. Other findings link to
their specialized owner or are status-only; no generic reset is inferred from
coverage. This excludes credentials, environment/config-file values, settings
without an isolated safe owner action, and coupled owner changes.

Finding fingerprints cover rule version, identity/reason/status/severity,
safe effective/default/recommended values, provenance and relevant rule state.
Only a changed sanitized payload is rewritten; a relevant changed fingerprint
retires its acknowledgement. Ignore for seven days expires after exactly
604,800 server-clock seconds; Ignore forever requires explicit confirmation.
Acknowledgements belong to the acting administrator. RCL recalls that account's
acknowledgements, not other administrators' choices. Critical findings remain
counted independently of active acknowledgements; permanent Ignore is blocked
for them, though the current action path allows a seven-day snooze. Actions use
authenticated in-place requests and refresh the open details without a page
reload. Export is an
explicit authenticated JSON download containing safe values/statuses and
counts, but omitting fingerprints, actor IDs, route parameters, and underlying
secret values. Support-access sessions can read details but are read-only and
cannot export.

## Compact Settings workspace

General groups website address/name, Admin/public languages and navigation
controls. Historical `section=site` links normalize to General. The
authenticated workspace loads sections on demand and saves through canonical
mutation envelopes in place, with dirty-setting counts, draft revert and
explicit links after address or Admin-language changes. An unchanged address
does not rewrite `config.php`. Advanced summaries are collapsed; ordinary
section URLs and POST forms remain the no-JavaScript fallback. Specialist
ownership and inherited values remain unchanged.

Use the shared `public/assets/styles/admin-feature-settings.css` surface for
Public live search (Dashboard Maintenance > Content), Lightbox browsing modes
(Settings > Media), Smart Galleries list/editor, Gallery PDF documents
(Settings > Uploads), Music Manager and central Settings controls. The
[Admin design reference](ADMIN_DESIGN.md#admin-settings-reference) owns fluid,
independent one-to-three-column groups, Theme surfaces, separate setting link
and help, native checkbox semantics, forced colors and accessible dismissals.
Music catalog selection remains an ordinary checkbox. Existing destinations
and specialist save ownership continue to apply.

Dashboard Maintenance > Content shares one unboxed heading/report toolbar and
uses its selected subtab instead of repeated introductions. Use the same
prepared specialized URL for name and trailing action, separately from switch
and help. Show affected override counts, rewrite compatibility and warnings.
Keep crawler/logging together, preserve the paired setting and enforce GPS
schema and public-search capability refusals. Keep gallery override reset and
path regeneration independent. Factory tooltip values come from
`admin_settings_content_factory_defaults()` and are independent of stored
state or the master capability.

Serialize immediate authenticated POST/CSRF per form, reconcile the canonical
mutation metadata and stored booleans, keep visible pending/saved/refused
states, and lock unknown completion until passive reload, without replay or
presumed rollback. Draft counts, scoped Save, errors and refreshed fragments
remain supported.

The native help popovers follow their triggers on scroll/resize and close with
Escape or outside click. Without JavaScript or Popover API support, native
disclosures retain the complete prose. Without JavaScript, existing Save/POST
forms remain available; Popover API support is independent of autosave.
This pilot does not further restyle the other specialized destinations.

## Settings search

The central Settings page renders a local Spotlight-style search directly below
its title. Its index is generated from every visible registry entry, using the
translated setting label, description, section, stable ID and sensitivity
classification. Results update while the administrator types; no request,
external API or separate search index is involved. Matching is case-insensitive,
accent-insensitive and token-based, with label-prefix matches ranked first and a
maximum of twelve visible results.

Selecting a result activates the owning Settings section, scrolls to and
highlights the exact editable control or summary card, and preserves the
existing specialized-page link where applicable. Arrow keys move through
results, Enter opens the active result, Escape closes the result list, and the
clear control resets the query. Without JavaScript, the normal section tabs,
stable URLs and complete Settings content remain available.

Discovery-only entries index specialist global controls without rendering
duplicate ordinary cards. The registered owners cover Theme appearance,
language, file-backed resources and Custom CSS, upload bounds, telemetry,
thumbnail/cache/maintenance operations, navigation data, logs, updates,
integrity, diagnostics, reports, capabilities, Database, account and
integrations. Search opens each canonical owner. Per-gallery and per-photo
values stay visible only in their contextual editors. Index only safe names
and destinations for secret-valued controls.

Photo description overlays are also contextual editor settings. The physical
gallery editor stores gallery presentation defaults. The photo editor stores
only explicit per-photo field overrides. In Display, the three independent
switches share a compact row, with the basic style fields and live preview
beside each other when the panel has room. The photo editor shows each mode's
inherited value alongside Show and Hide. Gallery and photo values are not
global Theme settings or searchable global registry entries. All three viewer
modes are opt-in and default off. When several viewer modes are active, slideshow
settings take precedence over manual fullscreen, which takes precedence over
ordinary lightbox. Each photo field resolves independently from a photo override,
the current presentation gallery setting, then the safe disabled/default value.
Photo overrides use nullable `images.description_overlay_json`, introduced by
`202612100001_photo_description_overlay.php`; `NULL` means full inheritance.
Missing or invalid values follow the same fallback, and resetting one photo
field restores inheritance without copying gallery values into photo records.

Version 0.108 also adds optional **per-administrator** gallery creation
defaults. SimBrief Pilot ID/name and source-content language are stored in
`user_gallery_creation_preferences` by
`app/services/gallery_creation_preferences.php`, edited through the gallery
create/editor controls, and kept out of the global Settings registry. These
defaults belong to the authenticated administrator; they are not site-wide Theme
settings and do not grant gallery or API access. An explicit Remember save
requires migration `202609250001_gallery_creation_preferences.php` and verified
storage.

PDF page resolution (`gallery_pdf_render_dpi`) belongs to
`gallery_pdf_settings`.
Ownership lookup returns service metadata without inspecting submitted values;
central normalization validates the selected DPI before persistence. Supported
values are 96, 150, 200, 300, 600, 1200 and 2400 DPI. Runtime ownership and
entry
construction coverage is described in `TESTING.md`.

## Classification legend

- **Edit**: safe central editing is enabled and the save delegates to the
  existing canonical service setter.
- **Summary**: current value/source is visible centrally, but mutation stays on
  the specialized page.
- **Specialized**: status/link only because the workflow is sensitive,
  destructive, file-backed, user-specific, migration-oriented or otherwise
  contextual.
- **Revision**: changing the setting through its current canonical Theme
  workflow bumps `theme_public_content_revision` when the rendered public HTML
  contract changes.
- **Migration**: `No` means the central hub itself adds no schema requirement. A
  conditional entry may still depend on an already-existing optional schema
  before it is editable.

## Website address

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `base_url` | `site_url.php`; Settings > Website address (`site`) | absolute HTTP/HTTPS URL; optional installation path; no credentials, query, or fragment | displays current local configuration; malformed/empty submissions are rejected | replaces only the top-level literal in `config.php`; requires writable file and directory; no DB write or migration | Edit | none | operational |

This section has its own form, so saving the website address does not save the
General section's database settings. `site_url_save()` serializes writes,
preserves unrelated source bytes and existing permissions, atomically replaces
the configuration, and invalidates OPcache. Computed or ambiguous configuration
is refused and remains available for manual editing. A successful save redirects
to the newly configured URL. The setting changes generated addresses; filesystem
placement, DNS, and web-server configuration remain separate responsibilities.

## General

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `site_name` | `app_settings.php`; Theme | string, trimmed and clamped to 120 chars | `Gallery CMS`; empty central submission falls back to default | no revision; no migration | Edit | Theme Appearance | normal |
| `public_language` | `translations.php`; Theme Language | maintained language code: `en`, `cs`, `de`, `sv` | `en`; unsupported values rejected by canonical language validation; missing keys fall back to English | no revision; no migration | Edit | Theme Language | normal |
| `public_language_selector_enabled` | `translations.php`; shared Theme/Settings viewer-language panel | boolean `0/1` | `1`; missing values preserve the enabled historical behavior | enables a browser-local preference for each public viewer; disables the switcher and ignores viewer query/cookie/session overrides when off; does not store the viewer's choice | Edit | Theme Language | normal |
| `public_language_selector_languages` | `translations.php`; shared Theme/Settings viewer-language panel | ordered non-empty JSON subset of `en`, `cs`, `de`, `sv` | all four; malformed/empty persisted values fall back to all, while empty submissions are rejected | limits languages offered for browser-local viewer choices only; Admin/default/pack tools keep all maintained languages; no migration | Edit | Theme Language | normal |
| `public_language_selector_design` | `translations.php`; shared Theme/Settings viewer-language design panel | normalized JSON with preset, visibility/layout choices, and per-preset bounded styles | Classic, flags/codes on, names off; malformed values fall back field-by-field | Settings exposes a merge-safe basic subset; Theme owns compact details, transparent colors, preview, and unsaved all/preset/field resets; no migration | Edit | Theme Language | normal |
| `url_rewrite_enabled` | `app_settings.php`; Dashboard Maintenance | boolean `0/1` | `1`; generated URLs use non-rewrite fallbacks where compatibility requires | no revision; no migration | Edit | Dashboard Maintenance | operational |
| `public_home_search_enabled` | `public_search.php`; Settings General | boolean `0/1` | `1` when absent; explicit `0` and effective capability remain authoritative | no revision; no migration | Edit only while feature is available | Dashboard Maintenance | normal |

## Public appearance and tag presentation

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `theme_page_width` | `theme.php`; Theme Appearance | enum `default`, `wide`, `full`, `custom` | `default`; invalid becomes `default` | no revision; no migration | Summary | Theme Appearance | normal |
| `theme_page_width_custom` | `theme.php`; Theme Appearance | integer 1024..2048 px | 1440; malformed/out-of-range normalized | no revision; no migration | Summary | Theme Appearance | normal |
| `theme_gallery_description_layout` | `gallery_description_layout.php`; Theme Layout | enum `vertical`, `horizontal` | `vertical`; invalid normalized to fallback | Revision on change; no migration | Summary | Theme Layout | normal |
| `theme_breadcrumb_style` | `breadcrumbs.php`; Theme Layout | enum `minimal`, `chevron`, `pills`, `surface`, `ribbon`, `nodes`, `tabs`, `tiles`, `gradient` | `chevron`; unsupported global values normalize to `chevron` | Revision on change; no migration | Summary | Theme Layout | normal |
| `theme_gallery_count_badge_mode` | Theme/Layout service; Theme Layout | enum `public`, `all`, `both`, `hidden` | default `both` on fresh installs and first upgrade, independently of the legacy enabled setting; per-gallery override available | persisted in app settings, no database migration for this key | Summary through Theme ownership | Theme Layout | normal |
| `theme_gallery_count_badge_icons_enabled` | Theme/Layout service; Theme Layout | boolean `0/1` | defaults to `1` and persists independently of display mode, even while `hidden`; affects Admin badges only | persisted in app settings, no database migration for this key | Summary through Theme ownership | Theme Layout | normal |
| `pagination_enabled` | `pagination.php`; Theme Layout | boolean | disabled unless configured | no revision; no migration | Summary | Theme Layout | normal |
| `pagination_columns` | `pagination.php`; Theme Layout | integer 1..12 | 3; invalid uses default | no revision; no migration | Summary | Theme Layout | normal |
| `pagination_rows` | `pagination.php`; Theme Layout | integer 1..50 | 3; invalid uses default | no revision; no migration | Summary | Theme Layout | normal |
| `home_gallery_grid_columns` | `pagination.php`; Theme Layout | integer 1..12 | inherits global column default when absent | no revision; no migration | Summary | Theme Layout | normal |
| `home_gallery_grid_rows` | `pagination.php`; Theme Layout | integer 1..50 | inherits global row default when absent | no revision; no migration | Summary | Theme Layout | normal |
| `tag_page_gallery_grid_columns` | `pagination.php`; Theme Appearance > Gallery tags | integer 1..12 | missing/invalid uses global pagination columns | no revision; no migration | Summary with inherited/configured source | Theme Gallery tags | normal |
| `tag_page_gallery_grid_rows` | `pagination.php`; Theme Appearance > Gallery tags | integer 1..50 | missing/invalid uses global pagination rows | no revision; no migration | Summary with inherited/configured source | Theme Gallery tags | normal |
| `tag_page_gallery_description_layout` | `gallery_description_layout.php`; Theme Appearance > Gallery tags | `vertical` / `horizontal` | missing uses `theme_gallery_description_layout` | no migration; separate from hero-tag settings | Summary with inherited/configured source | Theme Gallery tags | normal |
| `theme_hero_tag_visible_limit` | `theme.php`; Theme Appearance > Gallery tags | integer 1..200 | 20 | Revision on change; no migration | Summary | Theme Gallery tags | normal |
| `theme_hero_tag_display_all` | `theme.php`; Theme Appearance > Gallery tags | boolean | `0` | Revision on change; no migration | Specialized Theme summary | Theme Gallery tags | normal |
| `theme_hero_tag_scrollbar_enabled` | `theme.php`; Theme Appearance > Gallery tags | boolean | `1` | Revision on change; no migration | Specialized Theme summary | Theme Gallery tags | normal |
| `theme_hero_tag_scrollbar_rows` | `theme.php`; Theme Appearance > Gallery tags | integer 1..12 | 5 | Revision on change; no migration | Specialized Theme summary | Theme Gallery tags | normal |
| `theme_hero_tag_sort_mode` | `theme.php`; Theme Appearance > Gallery tags | enum `usage`, `alphabetical` | `usage` | Revision on change; no migration | Summary | Theme Gallery tags | normal |
| `theme_accent`, `theme_accent_dark`, `theme_paper`, `theme_panel`, `theme_gallery_panel`, `theme_header_text`, `theme_hero_text` | `theme.php`; Theme Appearance | validated CSS colors | built-in/custom-CSS-derived Theme defaults | Theme CSS output changes; no migration | Specialized | Theme Appearance | advanced styling |
| `theme_radius` | `theme.php`; Theme Appearance | integer 0..32 | CSS-derived default, normally 16 | Theme CSS output changes; no migration | Specialized | Theme Appearance | advanced styling |
| `theme_font` | `theme.php`; Theme Appearance | `serif` / `sans` | CSS-derived Theme default | Theme CSS output changes; no migration | Specialized | Theme Appearance | advanced styling |

Tag names, slugs, descriptions and usage metadata are not global `app_settings`
values. They remain owned by the Tags subsystem and database tables. The central
Content section links to `admin_tags` without duplicating that mutation
workflow.

## Media and browsing

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `public_thumbnail_rendering_mode` | `public_thumbnail_rendering.php`; Theme Layout | enum `responsive`, `progressive` | `progressive`; every unsupported value normalizes to `progressive` | Revision on change through the shared renderer service; no migration | Edit | Theme Layout | normal |
| `theme_lightbox_browsing_mode` | `gallery_lightbox_mode.php`; Theme Layout | enum `single`, `picture_strip`, `3d_carousel` | `single`; feature flag can force `single` | Revision on change; global key needs no migration; per-gallery override column is separate | Summary | Theme Layout | normal |
| `exif_gps_maps_default_enabled` | `exif.php`; Dashboard Maintenance | boolean | enabled by default | no revision; central edit only when the existing EXIF/GPS override schema is ready | Edit conditionally | Dashboard Maintenance | location-display preference |
| `theme_gps_pin_enabled` | `theme.php`; Theme Appearance | boolean | `1` | generated Theme UI/CSS behavior; no migration | Specialized | Theme Appearance | normal |
| `theme_gps_pin_background_enabled` | `theme.php`; Theme Appearance | boolean | `1` | no migration | Specialized | Theme Appearance | normal |
| `theme_gps_pin_size` | `theme.php`; Theme Appearance | integer 14..48 | 26 | no migration | Specialized | Theme Appearance | normal |
| `theme_gps_pin_background_size` | `theme.php`; Theme Appearance | integer 0..48 | 22 | no migration | Specialized | Theme Appearance | normal |
| `theme_background_opacity` | `theme.php`; Theme Media/Appearance | integer 0..100 | 65 | affects generated Theme CSS; no migration | Specialized | Theme Media | advanced styling |
| `theme_background_source` | `theme.php`; Theme Media | enum `upload`, `existing`, `collage`, empty | empty/validated | file-backed behavior; no migration | Specialized | Theme Media | file-backed |
| `theme_background_optimized_max_side` | `theme.php`; Theme Media | bounded image dimension via Theme normalizer | 1920 | changing can regenerate optimized background derivative | Specialized | Theme Media | file-backed |
| `theme_branding_separator_width` | `theme.php`; Theme Media | 0 or 160..3840 px | 0 | file presentation; no migration | Specialized | Theme Media | file-backed |
| `theme_branding_separator_height` | `theme.php`; Theme Media | integer 8..512 px | 72 | file presentation; no migration | Specialized | Theme Media | file-backed |
| `theme_branding_separator_stretch` | `theme.php`; Theme Media | boolean | false | file presentation; no migration | Specialized | Theme Media | file-backed |

Uploaded theme backgrounds and branding assets are file-backed resources rather
than scalar settings. They are status/link-only in Advanced Settings.
Gallery-specific lightbox, description-layout, branding and EXIF/GPS overrides
remain per-gallery and are intentionally outside the central global form.

### Smart Gallery scoped presentation

Smart Gallery presentation is intentionally not represented as global
`app_settings` rows. It is owned by `app/services/smart_galleries.php` and the
Smart Gallery editor, with optional overrides persisted in
`smart_galleries.presentation_json` by migration
`202608170001_smart_gallery_presentation.php`.

The editor exposes columns, rows, pagination, thumbnail minimum/maximum
generated size, responsive/progressive thumbnail renderer, canonical
vertical/horizontal gallery-card layout, metadata overlays, lightbox enablement
and browsing mode, slideshow, download, and voting. With **Override Theme
defaults** disabled, the Smart Gallery uses the current global pagination,
thumbnail-renderer, lightbox, and feature defaults. Invalid/missing override
keys inherit those defaults. Sorting remains the Smart Gallery definition's
existing `sort_mode`/`sort_direction`.

Its optional `description_overlay` presentation member is independently
versioned inside `presentation_json` and follows the same safe disabled default
and per-field mode/style resolution as physical gallery presentation settings.
It participates only when the corresponding Smart Gallery override is active;
otherwise current presentation defaults apply. It never inherits settings from
a physical parent placement. Per-photo overrides remain attached to the
authorized physical photo and are resolved over the active presentation.

A Smart Gallery never inherits presentation from a physical parent gallery.
Since one virtual gallery may appear beneath several physical galleries, parent
precedence would be ambiguous. Physical gallery/image thumbnail guardrails
remain authoritative even when a Smart Gallery presentation override is active.

### Smart Gallery attachment placement

Smart Gallery attachment placement is also scoped data rather than a global
setting. Migration `202608170002_smart_gallery_attachment_ordering.php` stores
`placement` and `placement_order` on each `(smart_gallery_id, gallery_id)`
junction row. The physical gallery editor owns the complete attachment set for
that parent, while the Smart Gallery editor exposes per-parent placement/order
updates and detach actions. Existing rows default to `bottom` with order `0`;
equal orders resolve by Smart Gallery ID.

Attachment writes require the dedicated mutation-schema capability before any
parent relationship is deleted or changed. The Admin controls remain standard
form fields for no-JavaScript operation and are enhanced by the existing
side-panel AJAX workflows when rendered in a drawer. Cycle diagnostics are
relationship state, not editable settings, and are produced from the canonical
mixed gallery/Smart Gallery graph.

## Uploads and automation

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `admin_upload_client_format_mode` | `uploads.php`; Settings Uploads (General) | enum `server_supported`, `phone_jpeg` | `server_supported` | changes browser picker policy; no migration | Edit | Settings Uploads (General) | normal |
| `admin_upload_auto_rename_enabled` | `uploads.php`; Settings Uploads (General) | boolean | `1` | affects post-scan rename behavior | Edit | Settings Uploads (General) | normal |
| `browser_upload_enabled` | `browser_uploads.php`; Settings Uploads (Browser) | boolean | enabled | canonical browser-upload normalizer | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_default_worker_count` | `browser_uploads.php`; Settings Uploads (Browser) | integer, bounded by max/hard cap | service default 8 | clamped by canonical normalizer | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_max_worker_count` | `browser_uploads.php`; Settings Uploads (Browser) | integer, bounded by hard cap | hard cap | clamped | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_hard_worker_cap` | `browser_uploads.php`; Settings Uploads (Browser) | integer 1..32 | 32 | clamped | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_batch_size_policy` | `browser_uploads.php`; Settings Uploads (Browser) | currently canonical `limit_ratio` policy | `limit_ratio`; unsupported resets to it | no migration | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_zip_size_threshold_ratio` | `browser_uploads.php`; Settings Uploads (Browser) | bounded ratio defined by service | service default; malformed/out-of-range clamped | no migration | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_max_items_per_batch` | `browser_uploads.php`; Settings Uploads (Browser) | integer 1..64 | service default 8 | clamped | Edit | Settings Uploads (Browser) | operational |
| `browser_upload_max_zip_batch_bytes` | `browser_uploads.php`; Settings Uploads (Browser) | bounded byte size | service default, bounded by hard maximum | clamped | Edit | Settings Uploads (Browser) | operational |
| `browser_thumbnail_rebuild_source_chunk_bytes` | `browser_thumbnail_rebuild.php`; Settings Uploads (Browser) | bounded byte size | 512 MiB service default | controls browser-side thumbnail rebuild source ZIP chunking | Edit | Settings Uploads (Browser) | operational |

The Setup Wizard may edit only the bounded scalar subset
`admin_upload_client_format_mode`, `admin_upload_auto_rename_enabled`,
`browser_upload_enabled`, `browser_upload_default_worker_count`, and
`browser_upload_max_items_per_batch`. It calls the upload-owned strict adapters
and revalidates the current worker maximum before apply. When default worker
count is changed, the transaction also locks `browser_upload_max_worker_count`
and `browser_upload_hard_worker_cap` as read dependencies before the fresh
comparison. Coupled max/hard worker caps, ZIP ratio/byte policies, thumbnail
rebuild chunk tuning, and gallery-scoped automation API keys remain
specialist/status-only items. API keys are never exposed as values. The staged
Setup Wizard intentionally does not navigate to `admin_api_manager` or any other
immediately-persisting specialist page.

## Privacy, diagnostics and maintenance

| Canonical key | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `telemetry_enabled` | `telemetry_settings.php`; Telemetry | boolean | `0`; schema-unavailable state remains disabled in the hub | telemetry uses its own `telemetry_settings` table and requires its existing migration | Summary | Telemetry | privacy |
| `telemetry_public_usage_enabled` | `telemetry_settings.php`; Telemetry | boolean | `0`; effective collection also requires master enabled | existing telemetry schema | Summary | Telemetry | privacy |
| `telemetry_performance_enabled` | `telemetry_settings.php`; Telemetry | boolean | `0` | existing telemetry schema | Specialized summary | Telemetry | privacy |
| `telemetry_cache_enabled` | `telemetry_settings.php`; Telemetry | boolean | `1` | existing telemetry schema | Specialized summary | Telemetry | privacy |
| `telemetry_database_enabled` | `telemetry_settings.php`; Telemetry | boolean | `1` | existing telemetry schema | Specialized summary | Telemetry | privacy |
| `telemetry_respect_dnt` | `telemetry_settings.php`; Telemetry | boolean | `1` | existing telemetry schema | Specialized summary | Telemetry | privacy |
| `telemetry_admin_excluded` | `telemetry_settings.php`; Telemetry | boolean | `1` | existing telemetry schema | Specialized summary | Telemetry | privacy |
| `telemetry_max_photo_view_seconds` | `telemetry_settings.php`; Telemetry | effective reader clamps 10..3600 | 900 | existing telemetry schema | Specialized | Telemetry | privacy |
| `telemetry_raw_retention_days` | `telemetry_settings.php`; Telemetry | effective reader clamps 1..90 | 7 | retention maintenance side effect occurs in telemetry maintenance | Specialized | Telemetry | privacy |
| `telemetry_hourly_retention_days` | `telemetry_settings.php`; Telemetry | UI 7..730, service-owned effective normalization | 90 | retention maintenance | Specialized | Telemetry | privacy |
| `telemetry_database_retention_days` | `telemetry_settings.php`; Telemetry | 1..90 days; strict maintenance reads | 7 | independent SQL diagnostic retention | Editable | Telemetry | privacy |
| `telemetry_daily_retention_days` | `telemetry_settings.php`; Telemetry | UI 30..3650, service-owned effective normalization | 730 | retention maintenance | Specialized | Telemetry | privacy |
| `seo_request_guard_enabled` | `seo_request_guard.php`; Dashboard Maintenance | boolean | `1` | affects public request rejection | Summary | Dashboard Maintenance | security |
| `seo_request_guard_logging_enabled` | `seo_request_guard.php`; Dashboard Maintenance | boolean | `1` | controls sampled Admin log writes | Summary | Dashboard Maintenance | security |
| `dev_mode_enabled` | `app_settings.php`; Dashboard Maintenance | boolean | `0` | enables Admin-only diagnostics/instrumentation, including the localized read-only lightbox dashboard; retains the existing storage owner | Edit | Dashboard Maintenance | diagnostic |
| `site_maintenance_enabled` | `site_maintenance.php`; Dashboard Maintenance | boolean | `1` | controls schedule eligibility | Summary | Dashboard Maintenance | operational |
| `site_maintenance_utc_time` | `site_maintenance.php`; Dashboard Maintenance | normalized `HH:MM` UTC | `00:00` | schedule only | Specialized | Dashboard Maintenance | operational |
| `site_maintenance_batch_size` | `site_maintenance.php`; Dashboard Maintenance | integer 1..50 | 20 | bounds work per internal batch | Specialized | Dashboard Maintenance | operational |
| `site_maintenance_time_budget_seconds` | `site_maintenance.php`; Dashboard Maintenance | integer 3..120 | 20 | bounds one maintenance call | Specialized | Dashboard Maintenance | operational |
| `site_maintenance_request_trigger_enabled` | `site_maintenance.php`; Dashboard Maintenance | boolean | `1` | allows normal requests to schedule due maintenance | Specialized | Dashboard Maintenance | operational |
| `site_maintenance_window_minutes` | `site_maintenance.php`; Dashboard Maintenance | integer 15..1440 | 180 | bounds schedule window | Specialized | Dashboard Maintenance | operational |
| `site_maintenance_token` | `site_maintenance.php`; Dashboard Maintenance | 64 hex chars generated from 32 random bytes | generated/rotated by canonical service | secret, token rotation invalidates old web-cron URL | Specialized, redacted | Dashboard Maintenance | secret |

The Setup Wizard may edit the eleven telemetry preference rows listed above, but
only after `telemetry_settings` schema inspection is positively available. Their
strict owner adapter validates checkbox values and the documented numeric
bounds, while apply locks changed telemetry rows separately from `app_settings`.
Telemetry export and maintenance remain specialist/status-only actions and are
never invoked by wizard navigation or summary approval.

### Setup Wizard presentation and staged apply

The Setup Wizard represents every entry from the canonical Settings registry
inside the same eight top-level sections, but it does not make every entry an
editable field. Each entry is classified for presentation as essential,
advanced, expert, or status-only and is grouped into short in-step subsections.
Advanced and expert groups use progressive disclosure so the normal path remains
compact. Without JavaScript all subsection content remains readable; with
JavaScript subsection switching is presentation-only and never commits the
draft.

The final review is change-first: changed settings are visible immediately,
while unchanged, skipped, and informational/status items are collapsed by
default with an explicit show-all control. During a staged draft the wizard
renders no outbound configuration link to a specialist page, because those pages
can persist immediately and would break the draft/approval model. Secrets,
credentials, file-backed operations, destructive maintenance actions, API-key
lifecycle operations, database repair/optimize actions, and similar workflows
therefore remain status-only inside the wizard.

Safe scalar owner adapters currently include Theme layout/hero-tag controls,
bounded upload and telemetry preferences, thumbnail background warm-up, SEO
request guard preferences, Gallery Trash preferences, application auto-update,
and Scheduled Maintenance preferences. Gallery Trash and Scheduled Maintenance
are coupled owners: when any member changes, apply locks the complete sibling
preference set and persists the changed group through one canonical owner call
(`set_gallery_trash_settings(...)` or `set_site_maintenance_settings(...)`)
instead of producing intermediate side-effect states.

Maintenance run state, last-result and completion marker settings are runtime
state, not administrator preferences. They are intentionally omitted from
central editing.

On a disposable authenticated install, start and resume all eight sections at
desktop and narrow widths. Test Advanced/Expert, in-step navigation, skip one
entry and one section, inclusion toggles, change-first review and reveal of
unchanged groups. Verify drafts survive display changes and write only on
explicit Apply. Exercise both thumbnail renderers, coupled Trash/Maintenance,
telemetry refusal, website-address rollback and stale/concurrent changes.
Cancel/restart discards the draft. Repeat navigation and Apply without
JavaScript and check keyboard access, labels, validation and secret redaction.
The registered `admin_setup_wizard_*` contracts and Node wizard fixture do not
replace authenticated browser review.

## Account, credentials and advanced resources

| Canonical key / resource | Owner / current Admin location | Type and accepted values | Default and invalid/missing fallback | Side effects / migration | Central | Specialized link | Sensitivity |
|---|---|---|---|---|---|---|---|
| `password_reset_enabled` | `admin_auth.php`; Account | boolean | disabled unless configured | mail behavior; no new Settings migration | Specialized | Account | security |
| `password_reset_transport` | `admin_auth.php`; Account | `php_mail` / SMTP per existing normalizer | existing account fallback | mail behavior | Specialized | Account | security |
| `password_reset_from_email`, `password_reset_from_name` | `admin_auth.php`; Account | validated/normalized mail identity strings | existing account fallback | mail behavior | Specialized | Account | personal/security |
| `password_reset_token_lifetime_minutes` | `admin_auth.php`; Account | integer 15..1440 | existing account default | token lifetime | Specialized | Account | security |
| `password_reset_smtp_host`, `password_reset_smtp_port`, `password_reset_smtp_encryption`, `password_reset_smtp_username` | `admin_auth.php`; Account | SMTP configuration | existing account fallback | outbound mail | Specialized | Account | security |
| `password_reset_smtp_password` | `admin_auth.php`; Account | secret string | never rendered centrally; status only | outbound mail | Specialized, redacted | Account | secret |
| Google linked account/OAuth state | auth services; Account | user/account-specific | specialized service fallback | optional auth schema | Specialized status/link | Account | secret/identity |
| OpenAI user settings/API key | OpenAI service; Account | user-specific model/consent/key settings | disabled/unavailable when feature/schema/key missing | optional user settings schema | Specialized status/link, no key value | Account | secret |
| Upload API keys | upload automation services; API manager | gallery-scoped secrets | dedicated API-key lifecycle | existing upload API schema | Specialized status/link | API manager | secret |
| `custom_css_preset` and uploaded raw CSS | `custom_css.php` / Theme | preset marker plus file-backed CSS; the Live Visual CSS Editor produces a bounded managed CSS block | built-in stylesheet when no custom CSS | changes public CSS; file-backed; visual page-width and background edits stay in the in-memory draft until the existing explicit CSS Save | Specialized status/link | Theme Custom CSS | advanced |
| Theme branding/background files | Theme media services | uploaded image assets | built-in/no asset fallback | filesystem write/derivative generation | Specialized status/link | Theme Media | file-backed |
| Language pack JSON editor | translations/Theme | JSON string catalog | default catalog/fallback language | filesystem write/import/export | Specialized | Theme Language | advanced |
| Database repair, cleanup, migrations, optimize/analyze | database maintenance/migrations | explicit operation, not scalar setting | no automatic central action | potentially destructive/DDL; existing migrations | Specialized | Storage > DB maintenance | destructive |

The Live Visual CSS Editor is part of Theme Custom CSS, not a new persisted
setting or upload endpoint. Its page-width preview writes only the managed CSS
draft and never changes `theme_page_width` or `theme_page_width_custom`; Reset
reveals the width supplied by Theme Appearance. A selected background image
remains in the browser until the administrator uses the existing explicit CSS
Save action, which sends CSS and the reviewed image together through the Theme
background owner. CSS-only saves remain supported. The browser preview and file
selection do not write Theme settings or assets.

## Inheritance and override rules

1. Tag landing-page grid settings inherit global pagination dimensions when
   their dedicated keys are missing.
2. Tag landing-page card layout inherits `theme_gallery_description_layout` when
   `tag_page_gallery_description_layout` is missing.
3. Hero-tag settings are a separate Theme concern and never substitute for tag
   landing-page settings.
4. Gallery description layout, lightbox mode and EXIF/GPS display can have
   per-gallery overrides. The central page displays the global fallback only and
   never rewrites per-gallery values.
5. `gallery_breadcrumb_style.<gallery-id>` accepts `minimal`, `chevron`,
   `pills`, `surface`, `ribbon`, `nodes`, `tabs`, `tiles`, `gradient`, or
   `inherit`. The `inherit` sentinel applies only to gallery-level inheritance
   and is not a Theme visual style. Missing or invalid gallery values inherit
   `theme_breadcrumb_style`; missing or invalid Theme values fall back to
   `chevron`.
6. `public_thumbnail_rendering_mode` accepts only `responsive` and
   `progressive`; invalid/missing state falls back to `progressive`, while
   `responsive` remains selectable as the legacy renderer.
7. `theme_lightbox_browsing_mode` accepts only `single`, `picture_strip` and
   `3d_carousel`; invalid state falls back to `single` and the feature flag can
   force `single`.
8. The viewer-language selector is independent from Admin language and the
   site-wide public default. Disabling the feature suppresses personal
   overrides; filtering its languages never removes maintained catalogs from
   administrative tools.
9. Sensitive resources are represented only as status such as `Configured`,
   `Not configured` or `Specialized page only`.

`breadcrumb_style_registry()` in `app/services/breadcrumbs.php` is authoritative
for the breadcrumb style IDs listed above. When adding a style, update both the
Theme enum and the physical-gallery accepted values. The registered
`breadcrumb_theme_settings_test.php` compares both lists with the live registry
and protects the shared fallback and gallery-only inheritance sentinel.

## Feature capability ownership

PDF documents and music have independent canonical masters
`gallery_pdf_documents` and `gallery_music`, stored only as
`feature_flag.<key>.enabled` in `app_settings`. Both registry defaults and fresh
defaults are true; the seeder never overwrites an explicit OFF. The existing
Settings capability-discovery loop indexes them automatically; edits remain in
Admin Features. Their disable-data policy is `preserve`, with public, Admin and
filesystem behavior tags and no dependency on one another or on SimBrief.
Shared upload/editor routes gate the individual attachment action. PDF OFF also
guards its historical delivery alias, optional SimBrief PDF import and prepared
conversion batches; source descriptions and normal photos remain available.

Admin > Features and the centralized Settings hub intentionally share discovery
metadata but not persistence ownership.
`app/services/feature_flags/registry.php` is authoritative for
optional-capability keys, configured/effective semantics, dependencies, route
ownership, storage source, behavior tags, and specialized destinations.
`app/services/admin_settings_registry.php` may index those capabilities so
search and status pages can find them, but it must not create a second copy of a
feature master or write arbitrary `feature_flag.*` keys. Feature changes are
saved through the feature policy/domain adapter that already owns the value.

Three capability storage patterns are valid: the historical
`feature_flag.<key>.enabled` app-setting convention, an explicit existing scalar
app-setting key, or a domain adapter around an established subsystem setting.
Existing masters such as Gallery Trash, public thumbnail self-healing, and
Development Diagnostics therefore keep their established storage. A specialized
Settings link is navigation metadata only; it does not transfer ownership to the
central registry.

The feature policy may declare a one-time `fresh_default_enabled` only for
writable persisted sources. Fresh defaults do not overwrite explicit upgrade
state. Disabled persistent capabilities preserve their subsystem data and
subordinate preferences.

The optional native thumbnail-batch capability follows this same generic
ownership model. Admin > Features owns its one saved `thumbnail_batch`
preference; the legacy environment value supplies only an absent-setting
upgrade fallback and cannot override a saved administrator choice.

## Future registration rule

A new global setting should be added to the registry only after its canonical
owner and normalization path are known. Prefer summary-only registration first.
Central editing is allowed only when the registry save callback can delegate to
the same service setter used by the specialized page, including the same
feature/schema guards and side effects. Do not register per-gallery/per-image
values, raw secrets, destructive actions or file editors as centrally editable
controls.

## Cooperative galleries

`cooperative_galleries` uses the canonical
`feature_flag.cooperative_galleries.enabled` switch, disabled by default.
Effective availability controls its routes and Advanced Settings discovery.
**Friendly galleries** (`admin_cooperative_galleries`) owns pairing; **Album
collaborations** (`admin_cooperative_collaborations`) owns proposal composition,
explicit consent, email invitations, verification and withdrawal. Both use the
existing side panel and specialized service owners rather than central scalar
saves. Disabling cooperation preserves stored identities, peers, proposals and
preferences and avoids optional schema/network work. Required missing or unknown
storage refuses authority and mutation; revocation retains its narrower verified
storage contract. See `docs/COOPERATIVE_GALLERIES.md`.

## Integrated Uploads ownership

`admin_legacy_upload_navigation_enabled` is a registry-owned `app_settings`
boolean, default `0`. Hidden Upload photos/Upload settings/Mobile uploads links
do not disable their routes. Settings Uploads is the preference/connection
workspace; the public-side creation/upload panel remains the contextual
ingestion surface.

Browser values enter `set_browser_upload_settings()` together. ZIP target/chunk
controls display MB and persist bytes. Mobile connection controls use existing
capability/schema owners and skip disabled inventory; successful issuance
retains its one-time password if list refresh fails. Owned fragments use
canonical in-place mutation completion.

Vertical cards place photos above descriptions; horizontal cards place them
beside descriptions. Migration
`202610020001_gallery_description_layout_semantics.php` converts established
global/gallery/tag/Smart/Trash preferences and sidecars while fresh installs
retain vertical. Setting keys and capability ownership remain unchanged.

## Manual Settings acceptance

Check every direct section, pointer and arrow/Home/End navigation, history and
refresh, native no-script section links and one horizontally scrollable mobile
tab strip. Submit each central group independently with same-section
confirmation. An invalid language or renderer POST shows field and page errors
and retains other submitted values, including unchecked fields. Direct Theme,
Tags, Uploads, Telemetry, Account and Dashboard screens must still save without
visiting Settings. The Gallery tags link preserves
`appearance_subtab=admin-theme-appearance-subtab-gallery-tags#admin-theme-tab-appearance`.
Check page source, errors and logs exclude SMTP passwords, maintenance tokens,
OpenAI keys and upload tokens. Registered browser/HTTP and exact hosted source
qualification remain independent of manual acceptance.

On the authenticated installation, review available-width Media/cache
settings, details, contextual help and anchor alignment across reload. Check
home, gallery, tag and access-prompt pages on desktop and narrow viewports.
Scroll the header, verify logo/language/Admin click and focus against the
selected background, save and reload in two tabs, and verify refreshed
anonymous CSS URLs. The registered Settings resolver fixture executes actual
PDF DPI current/default resolvers and allowed/rejected values. Static browser
markup and syntax checks do not prove this runtime coverage.

### Feature capability and viewer-language acceptance

Use the canonical feature registry and existing disposable renderer/HTTP
fixtures. Verify enabled, disabled and dependency-blocked cases, direct owned
routes, related navigation, OFF/ON restoring stored data, and a mixed page
where only the optional mutation refuses. Features overview must avoid eagerly
probing every optional schema. At 390, 1200, 1700 and 2560px and a 450px
container, preserve the bounded one/two/three independent group columns, with
navigation expanded/collapsed. Inspect long labels, field/group distinction,
touch/name/help/tab order, stable focus and inline immediate saves through
group reset or a lost committed response. Use passive recovery, not write
replay. Restore original preferences after disposable acceptance.

Theme > Language and Settings > General share viewer-selector state. Search
“viewer language selector” and “viewer languages” reaches General and focuses
the proper control. Copy states the preference is browser-local and independent
of both global language defaults and other viewers. Test all four defaults,
saved subsets, Swedish excluded for viewers but retained for Admin/default/pack
tools, no header or query/cookie override when disabled, empty subset refusal
with rejected values retained, then re-enable from the other surface.
General's basic preset/flag save preserves detailed overrides. In Theme test
Classic/Solid pills/Outline/Soft cards/Minimal, live color (including
Transparent), range/select/toggle previews without save and independent
field/preset/all resets without altering viewer availability. Save/reload
synchronizes both owners. Mutate only disposable fixtures.

## Missing thumbnail notifications

`thumbnail_maintenance_notice_enabled` is an installation-wide Media setting,
enabled by default. Disabling it hides the Admin dashboard warning without
changing background repair, manual maintenance or inventory statistics.
Re-enabling clears any previous dismissal. A temporary dismissal lasts seven
days or until the image inventory changes. Passive evaluation ignores stale
dismissal records without writing settings.
