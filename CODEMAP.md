# PHP Gallery Code Map

- Administrator release mail: `app/services/admin_release_email.php` owns the
  fixed localized template and best-effort sends; `configured_mail.php` owns
  shared PHP-mail/SMTP delivery. `app/models/auth.php` selects administrator
  destinations. `updates_jobs/lifecycle.php` invokes mail after durable update
  completion, and `controllers/admin_auth.php` invokes the sample after an
  address change. The canonical feature registry owns opt-out; `admin-features.js`
  enhances its Account control. `translations.php` retains the interface
  language for background delivery. No new table, queue or viewer-mail owner is
  introduced.

- Gallery consistency: `app/controllers/admin_gallery_consistency.php` owns
  authenticated session receipts; `app/models/gallery_consistency.php` owns
  catalog reads; `app/services/gallery_consistency.php` and its private parts own
  read-only inspection and selected repairs. `app/views/gallery_consistency.php`,
  `gallery-consistency.js` and `gallery-consistency.css` own the compact workspace.
  Disk-title policy belongs to `gallery_paths.php`; canonical import/move
  orchestration remains in `gallery_mutations.php`.

- Media masters: `app/services/feature_flags/registry.php` owns the independent
  PDF/music capabilities. Shared editor actions and browser PDF batch admission
  enforce them without disabling ordinary photo settings/uploads.
- Media accounting: the existing `admin_storage_statistics` model/service/view
  owns gallery keysets, resumable progress and cached totals;
  `gallery_attachment_storage_summary()` in the PDF attachment service measures
  original payload sizes. `gallery_pdf_settings.php` owns the advisory mutation
  revision. The attachment runtime owner is deferred until explicit scan work.
- Compact PDF/music applets: shared markup in
  `app/views/public_gallery_lightbox.php`; disclosure lifecycle in
  `public/assets/gallery-modules/gallery-media-panels.js`.
- Smart music: complete source IDs in `app/services/smart_galleries.php`;
  read-only union/deduplication in the existing music service; source URLs in
  `app/controllers/gallery_music.php`.
- Gallery music: `app/models/gallery_music.php` owns v1/v2 atomic indexes;
  `app/services/gallery_music.php` owns admission and revisioned selection.
  Its private `gallery_music/projection.php` expands only assigned live albums;
  `gallery_music/repository.php` owns accounting and one-original migration.
  `app/services/music_repository.php` confines immutable `data/music/` originals.
  `app/controllers/gallery_music.php` owns view models, Admin
  responses and the protected GET/HEAD/range route. The compact table lives in
  `app/views/gallery_music.php`, delegated panel mutations in
  `admin-gallery-music.js`, exclusive table/viewer audio in
  `gallery-music-player.js`, and ordinary chooser
  attachment retries in `gallery-music-upload.js`.
  The lightbox owns activation/stop/teardown. See `docs/GALLERY_MUSIC.md` for
  limits, backup boundaries, runtime closure review and browser compatibility.
- Global music identities and albums: `app/models/music_catalog.php` owns SQL;
  `app/services/music_catalog.php` owns reconciliation, title policy and logical
  relationships. `app/controllers/admin_music.php` prepares the compact
  `app/views/admin_music.php` interface; `admin-music.js` completes mutations in
  place and `admin-music.css` contains its layout. Gallery music projection
  applies logical titles and current live membership without copying originals.
  `music.repository` in Maintenance Center is an explicitly selected task,
  retaining a raw source cursor and interrupted local cleanup journal.
- Typed tags: the existing tag model and `tag_metadata.php` service validate
  image/music assignment types and retain the global slug namespace. The
  `music_song_tags` relation references logical songs, never physical files.
  PDF/audio runtime loading shares the existing `gallery-pdf-documents` owner.

- Updater status diagnostics expose nonmutating worker-lock observation and
  server checkpoint age. Cache UI samples compare phase counters and retain one
  latest observation; retry preserves the prior owner-redacted failure
  separately.

- `app/bootstrap/maintenance.php`: explicit cache transports/passive updater
  reads bypass background maintenance before controller dispatch; ordinary
  routes
  keep the established triggers. The actual dispatch probe is owned by
  `tests/cache_transport_maintenance_test.php`.

- Cache diagnostic controls share document delegation: copy the current JSON,
  read blocking-job phase counters through Admin Updates, and cancel only
  through
  its pre-activation owner. The site-maintenance controller's `cache_job_stop`
  action returns canonical in-place completion; the four-pixel bar stays
  compact.

- `app/services/cache_cleanup_diagnostics.php`: safe manual-run correlation,
  bounded lifecycle traces, confirmed Admin-log receipts and PHP error-log
  fallback.
- `tests/cache_cleanup_diagnostics_test.php`: isolated installed-schema width
  rejection, insertion receipts and secret-redaction regression coverage.

- `public/assets/gallery-modules/admin-cache-cleanup.js`: document-delegated,
  single-flight manual cache form with canonical completion and owned result
  text.
- `app/controllers/site_maintenance.php`: existing authenticated/CSRF settings
  route also handles the manual `cache_cleanup` action and non-JS return to
  Media.

- `app/services/updates_jobs/cleanup.php`: independent scheduled prune-trash GC
  and read-only committed evidence; it never stages live jobs or rollback
  backups.
- `app/services/updates_filesystem.php`: observation/deadline-bounded physical
  deletion with a validated relative directory checkpoint.
- `scripts/site_maintenance.php --cache-only`: hosting cron entry point for
  updater trash reclamation without thumbnail/telemetry work.
- `docs/CACHE_MAINTENANCE.md`: owner safety, scheduling and #212 incident
  boundaries.

Hosted source/release lifecycle ownership:

- `.github/workflows/readability-report.yml`: branch-selected manual advice;
  exact event SHA, read-only permissions and complete downloadable reports.
- `scripts/readability_report.py`, `readability_tokens.php` and
  `readability_rules.json`: immutable source inventory, existing token adapters,
  Unicode width/spacing recommendations and narrowly explained exceptions.
  `scripts/readability_documents.py` owns conservative TeX/Markdown prose
  analysis
  and protected command, math, code, table and link boundaries.
  Central audit profile `readability` owns execution; required profiles are
  unchanged.

- `.github/workflows/candidate-preparation.yml` runs source-only BASIC on
  authorized feature/fix/codex branches. Protected develop integration handles
  canonical preparation and the exact-SHA FULL matrix. See the [authoring and
  hosted verification workflow](TESTING.md#agent-execution-rule).
- `.github/workflows/release-qualification.yml`: release preparation/manual
  batch,
  authoritative release matrix, candidate-bound check and qualification record.
- `.github/workflows/release-promotion.yml`: human review-event completion of
  exact Q,
  protected standard merge, immutable tag and independent safe develop FF.
- `.github/scripts/release-promotion.mjs`: immutable run/attempt/branch
  validation,
  complete PR detail and ordered parent/tree verification; no GitHub publisher.
- `.github/scripts/release-completion.mjs`: automatic qualified PR, reviewed
  merge,
  idempotent tag, permanent approval/merge evidence and protected non-force
  develop
  FF; manual publication only.
- `.github/scripts/start-new-release.mjs`: origin initialization on an existing
  maintainer-pushed release branch and same-run preparation handoff.
- `.github/scripts/release-readiness.mjs`: actual workflow-token read-only
  policy proof.
- `.github/scripts/release-asset-integrity.mjs`: exact-Q/base complete inventory
  and
  SHA-256 validation, duplicate-checksum and symlink refusal.
- `.github/scripts/release-assets.mjs`: deterministic production package, four
  PDFs,
  notes, evidence archive and SHA-256 checksums for manual publication.
- `tests/hosted_release_policy_test.mjs`: central Node regression for stale/red/
  missing evidence, no red overrides, complete policy and branch safety.

This file maps features to source files. It is optimized for fast maintenance
and AI-assisted code changes.

## How to Use This Map

1. Find the feature area below.
2. Open the listed controller first when the change is request/response related.
3. Open the listed service first when the change is business logic, storage,
   validation or shared behavior.
4. Open the listed migration only to understand schema history. Add a new
   migration for changes.
5. Open public assets only for browser-side behavior or styling.

## Canonical MVC Flow

Use this dependency direction when locating or adding application behavior:

```text
Bootstrap / Request Kernel
       |
       v
Request -> Router -> RouteRegistry
        |
        v
ModuleLoader -> existing Controller -------> View
       |
       v
    Service
       |
       v
     Model
       |
       v
 Core DB / filesystem primitives
```

Layer roots are `app/controllers/`, `app/services/`, `app/models/`, and
`app/views/`. SQL/data access belongs in models. Domain orchestration belongs in
services. HTTP request/response behavior belongs in controllers. HTML belongs in
views and should consume prepared view-model arrays rather than request globals
or domain-policy calls.

Repository enforcement lives in `scripts/check_mvc_boundaries.php`, with
`scripts/mvc_boundary_baseline.json` retained at zero occurrences and focused
regression coverage in `tests/mvc_layer_contract_test.php` plus the staged MVC
boundary tests. All central audit profiles run this check, so any new
cross-layer leakage is immediately release-blocking.

## Core Runtime

| Area | Files |
| --- | --- |
| Public bootstrap and version constants | `app/bootstrap.php` |
| Request kernel and core types | `app/runtime/Request.php`, `Router.php`, `RouteDefinition.php`, `RouteRegistry.php`, `ModuleLoader.php`, `Kernel.php`; `autoload.php` and `bridge.php` preserve zero-install loading and procedural compatibility. |
| Reviewed runtime module plan | `app/runtime/modules.php`; generated in development from `scripts/runtime_dependencies.php`, `scripts/runtime_dynamic_dependencies.php`, `scripts/runtime_module_roots.php`, and `scripts/generate_runtime_modules.php`. Runtime loading uses this checked-in plan and has no source-scan or load-all fallback. |
| Runtime dependency/performance ratchet | `scripts/runtime_plan_metrics.php`, `runtime_plan_baseline.json`, `audit_route_performance.php`; reviewed compositional closure and module counts plus disposable included-file/memory baselines. Timing is observational. |
| Full procedural compatibility umbrella | `app/bootstrap_full.php`; use only for legacy CLI/test consumers that require the full models/services/views/controllers/migrations/integrity surface. |
| Lightweight request updater policy | `app/services/updates_request.php` and `updates_job_lookup.php`; active-job lookup precedes eligibility gates, and only active/due work requests the compiled updater worker module. |
| Pre-bootstrap fatal handling and previous entry-point compatibility | `app/early_runtime.php`, `public/index.php`, `install.php` |
| Configuration bootstrap | `app/bootstrap/configuration.php`, `app/configuration_defaults.php` for merged local config and centralized operational runtime-limit defaults |
| Immutable runtime policy | `app/policy_constants.php`; documented protocol/security/format invariants, never administrator-editable defaults |
| Gallery catalog preservation | `app/services/gallery_creation_safety.php` and `gallery_sidecars.php`; semantic ownership lookup in `app/models/galleries.php` |
| Durable image moves | `app/services/gallery_image_move_journal.php`, `app/models/gallery_image_move_journal.php`, `scripts/reconcile_image_moves.php` |
| Gallery edit concurrency | `app/services/gallery_edit_concurrency.php` and its model; ordinary revision-column migration, explicit model revision writes, editor response and writer-lock contracts |
| Replay-safe Admin operations | `app/services/admin_operation_keys.php` and its model; actor/payload-bound creation/classic-upload completion ledger |
| Bounded gallery destination search | `gallery_picker.php` service, `gallery_picker_search.php` model, `admin_gallery_picker_search.php` controller, existing picker asset |
| Source contracts and whole-tree zero enforcement | `scripts/source_contracts/`, `check_source_documentation.php`, `check_policy_constants.php`. Strict changed checks use the immutable Git base. Full and release reuse the complete analyzer reports for zero enforcement and frozen evidence validation. `generate_source_debt_baseline.php --check` is read-only. Three policy heuristics remain advisory. |
| Compatibility lifecycle | `docs/COMPATIBILITY_LIFECYCLE.md`; component ownership, protected scenarios, regression evidence, measurable/unknown usage, and safe retirement conditions or permanent-support contracts. |
| Request and security-header lifecycle | `app/bootstrap/request.php` |
| Session lifecycle | `app/bootstrap/session.php` |
| Core request/session data boundaries | `app/request_data.php`, `app/session_context.php`; dependency-free transport bags and flat session-key access. Translation, Navigraph OAuth/cache, gallery grants and NSFW acknowledgement keep their domain semantics in their existing services; runtime flash stays active-session-only. |
| Caller-owned domain session state | Discovery controller/service job map; OAuth controller/service state map; report controller/service checkpoint; duplicate-detector controller/service job map; Viewer controller/anti-automation private ticket context. Services receive explicit context and do not select session compartments. |
| Setup marker storage | `app/security.php` compatibility facades delegate to `app/services/auth_accounts.php`; setup readiness combines the configuration file and installed marker. |
| Migration transfer-file lifetime | `app/services/gallery_migration/temporary_files.php` via its module entry; only request-allocated transfers can be released. |
| WebDAV input staging | `app/controllers/mobile_webdav.php` opens/closes the request stream; `mobile_webdav_store_put_stream()` in the existing service allocates, copies and cleans up only its own temporary body, retaining staged bytes on late schema refusal. |
| Complete-report operational limits | `app/policy_constants.php` supplies report batch ceilings, telemetry windows and bounded section rows; browser policy lives in `admin-interaction-policy.js` and does not override server batch defaults. |
| Public-path and query routing | `app/bootstrap/routing.php` |
| Scheduled-maintenance request hooks | `app/bootstrap/maintenance.php` |
| Canonical route table and controller dispatch | `app/bootstrap/dispatch.php`; `Gallery\Core\Kernel` loads the selected route plan then delegates to the existing procedural handler. |
| Controller loader | `app/controllers.php` |
| Service loader | `app/services.php` |
| Split modules | `app/services/admin_dashboard/`, `app/services/admin_operation_keys/`, `app/services/admin_gallery_report/`, `app/services/admin_test_runs/`, `app/services/admin_test_run_analysis/`, `app/services/browser_uploads/`, `app/services/gallery_migration/`, `app/services/updates_jobs/`, `app/controllers/admin_galleries_edit_page/` hold the part files of the module named by their directory; the same-named `.php` file beside each directory stays the entry point, loads shared immutable Core policy where required and owns the ordered `require_once` list. See "Split Modules" in `ARCHITECTURE.md`. |
| Whole-module source reading for contract tests | `tests/support/module_source.php`, `contract_file()` in `scripts/check_admin_mutation_contracts.php` |
| View loader | `app/views.php` |
| Database connection | `app/database.php` |
| Database support and direct engine qualification | `docs/DATABASE_SUPPORT.md`, `.github/workflows/gallery-workflows.yml`, `tests/database_engine_contract_test.php`; canonical representative-series policy and owned temporary-table JSON/CHECK, InnoDB/utf8mb4 inspection and advisory-lock contracts. |
| Migration runner | `app/migrations.php` |
| Migration definition validation | `app/migration_definitions.php` |
| Migration data repairs | `app/migration_repairs.php` |
| Security/session/CSRF helpers | `app/security.php` |
| General helpers | `app/helpers.php` |
| Live Visual CSS Editor (issue #127) | `app/views/admin_theme.php`, `app/controllers/admin_theme_custom_css.php`, `app/controllers/admin_theme_actions.php`, `app/services/custom_css.php`, `app/services/gallery_backgrounds.php`, `theme-visual-editor.js`, `theme-visual-css-draft.js`, `theme-visual-css-resize.js`, and `app/bootstrap/dispatch.php`; permanent route, editing, persistence and coverage contract is in `docs/LIVE_VISUAL_CSS_EDITOR.md`. |
| Integrity manifest logic | `app/integrity.php`, `app/core-manifest.json`, `scripts/generate_manifest.php` |

## Public Gallery Pages

Visitor progress/notifications: controller preparation in
`app/controllers/public_gallery_cards.php`; hierarchy and scoped content policy
in `app/services/gallery_lookup.php`; SQL in `app/models/galleries.php` and
`app/models/smart_galleries.php`; initial migration SQL in the independent
`app/models/gallery_visit_content_migration.php`, exercised by
`tests/gallery_visit_migration_upgrade_test.php`; readiness in
`app/services/presentation_schema_policy.php`; bell in `app/views/layout.php`;
inline identities in `app/views/public_gallery_cards.php`; escaped JSON config
and module tag in `app/views/layout.php`; browser policy in
`public/assets/gallery-modules/gallery-visit-progress.js`; styles in
`public/assets/styles/public-shared.css`. Actual Admin identity suppresses the
feature independently of anonymous preview.

`app/controllers/shared_layout.php` turns prepared browser message groups into
one footer asset URL. `app/controllers/theme_assets.php` enforces audience and
cache policy. `app/views/layout.php` owns the public and inline Admin message
projections. The Lightbox entrypoint consumes a server-prepared direct photo
identity from the existing grid configuration.

| Task | Primary files | Secondary files |
| --- | --- | --- |
| Home page gallery listing | `app/controllers/public_gallery.php` | `app/services/gallery_display.php`, `app/services/gallery_lookup.php`, `app/services/pagination.php` |
| Gallery detail page | `app/controllers/public_gallery.php` | `app/views/layout.php`, `app/views/gallery_descriptions.php`, `app/services/gallery_display.php` |
| Breadcrumbs | `app/controllers/public_gallery.php` | `app/services/breadcrumbs.php`, `app/services/gallery_lookup.php`, `app/services/public_paths.php` |
| Breadcrumb style preference | `app/services/breadcrumbs.php`, `app/services/theme_layout_settings.php`, `tests/breadcrumb_theme_settings_test.php` | Stable style registry, Theme fallback, per-gallery inheritance, and safe default normalization. |
| Gallery cards | `app/controllers/public_gallery.php` | `app/services/gallery_count_badges.php`, `app/services/gallery_dates.php`, `app/services/gallery_grid.php` |
| Gallery date ranges | `app/services/gallery_dates.php` | Manual start/end validation, public date formatting and EXIF-derived suggestion aggregation. |
| Image grid | `app/controllers/public_gallery.php` | `app/services/public_thumbnail_rendering.php`, `app/services/thumbnail_html.php`, `app/services/thumbnail_bundles.php`, `app/services/public_gallery_media_manifest.php` |
| Selected-gallery thumbnail renderer setting | `app/services/public_thumbnail_rendering.php`, `app/controllers/admin_theme.php` | Stable key `public_thumbnail_rendering_mode`; allowed values `responsive` and `progressive`; progressive is the default and fallback; responsive is the supported legacy option. |
| Progressive browser activation | `public/assets/gallery-modules/progressive-thumbnail-renderer.js`, `public/assets/gallery-modules/progressive-thumbnail-upgrade.js` | Conditional from `public/assets/public-gallery.js` and `public/assets/gallery.js`; near-viewport observer, two-slot scheduler, measured candidate selection, decode-before-swap. |
| Public thumbnail placeholder/layout CSS | `public/assets/styles/utilities.css` | Existing stable image-slot background and no-flicker rules are shared; intrinsic image dimensions are emitted by `thumbnail_html.php`. |
| Lightbox JSON | `app/controllers/gallery_lightbox.php` | `app/services/lightbox_metadata.php`; bounded sparse metadata windows, including authorized `target_image_id` lookup for map-selected photos outside the current page. |
| Public viewer payload | `app/controllers/public_gallery_page.php`, `app/controllers/smart_galleries.php`, `app/controllers/public_gallery_lightbox.php`, `app/views/public_gallery_lightbox.php` | Shared lightbox context with sparse photo values. Browser consumption lives in `public/assets/gallery-modules/lightbox.js`. The HTTP coverage is in `tests/gallery_workflow_integration_test.php`. |
| Caption defaults and photo overrides | `app/services/gallery_lightbox_mode.php`, `public/assets/gallery-modules/description-overlay-renderer.js` | One PHP overlay policy with a sparse public projection. The renderer applies the effective mode and style to the current photo. |
| Photo-map marker projection | `app/services/exif.php`, `app/controllers/exif.php`, `app/controllers/smart_galleries.php` | Card coordinates and popup overrides share the gallery authorization path and gallery map endpoint. Map navigation and fragment behavior are exercised by the existing Lightbox map tests. |
| Lightbox browsing modes | `app/services/gallery_lightbox_mode.php` | Theme default plus per-gallery override resolution for single-image, picture-strip, and 3D-carousel modes. |
| Public modal focus | `public/assets/gallery-modules/public-modal-lifecycle.js`, `lightbox-deferred.js`, `lightbox.js` | One focus/background stack for the loader, lightbox and map; opener restoration and top-layer keyboard routing. |
| Public text projection and counts | `app/services/gallery_description_layout.php`, `app/services/public_search.php`, `app/services/translations.php`, `app/helpers_public_urls.php` | Safe plain search snippets, maintained cardinal forms and authored/numbered photo names. |
| Lightbox image zoom | `public/assets/gallery-modules/lightbox.js`, `public/assets/gallery-modules/lightbox-zoom-model.js` | Centered growing-frame geometry, cursor/pinch anchoring, pan and immediate active-original promotion. Server controls: `app/controllers/public_gallery_lightbox.php`; authorized quality candidates: `app/services/thumbnail_bundles.php`, `app/controllers/gallery_lightbox.php`; desktop/mobile styles and fullscreen clipping/HUD stacking: `public/assets/styles/lightbox.css`, `public/assets/styles/mobile-gallery.css`; dependency cache revision: `app/helpers_page_rendering.php`; focused contracts: `tests/lightbox_zoom_*` and `tests/lightbox_zoom_model_test.mjs`. |
| Public tags | `app/controllers/public_tags.php` | `app/services/tags.php`, `app/services/tag_metadata.php` |
| Gallery hero tags | `app/controllers/public_gallery.php`, `app/services/tag_metadata.php` | Server-rendered grouped preview with usage/alphabetical sorting and the shared animated card/header tag overlay in `app/views/public_tags.php`. |
| Picture game | `app/controllers/picture_game.php` | `app/services/picture_game.php` |
| Voting | `app/controllers/votes.php` | `app/services/votes.php`, `app/services/picture_game.php` |

## Public Search

| Task | Files |
| --- | --- |
| Search settings | `app/services/public_search.php`, `app/controllers/admin_dashboard.php`, `app/controllers/admin_theme.php` |
| Search bar rendering | `app/views/public_search.php` |
| Search endpoint | `app/controllers/public_search.php`, handler `cms_public_search` |
| Search model/data access | `app/models/public_search.php`, `app/models/public_search_progressive.php`, `app/models/public_search_progressive/deferred.php` |
| Search service/orchestration | `app/services/public_search.php`, `app/services/public_search_progressive.php`, `app/services/public_search_progressive/deferred.php` |
| Browser-side search behavior | `public/assets/gallery-modules/public-home-search.js`, loaded by `public/assets/gallery.js` / `public/assets/public-gallery.js` |
| Admin search diagnostics | `app/controllers/admin_search_diagnostics.php`, `app/services/public_search_diagnostics.php`, `app/models/public_search_diagnostics.php`, `app/views/admin_search_diagnostics.php` | Explicit Admin-only phase/query timing, EXPLAIN, table/index inventory, and portable JSON report. |
| Search diagnostics browser helper | `public/assets/gallery-modules/admin-search-diagnostics.js` | Clipboard support for the generated JSON report; normal search instrumentation remains disabled unless the Admin diagnostic run explicitly activates it. |

## Media, Thumbnails and Assets

| Task | Primary files | Notes |
| --- | --- | --- |
| Serve original media | `app/controllers/public_media.php` | Use access checks before streaming; public immutable URLs carry a stable image revision identity. |
| Serve thumbnail | `app/controllers/public_media.php` | Calls thumbnail source helpers. |
| Thumbnail URL/path helpers | `app/services/thumbnail_sources.php` | Central location for generated thumbnail paths. |
| Thumbnail generation | `app/services/thumbnail_generation.php` | GD/Imagick handling. |
| Thumbnail responsive HTML | `app/services/thumbnail_html.php`, `app/services/thumbnail_bundles.php` | Used by public pages. |
| Thumbnail maintenance | `app/services/thumbnail_maintenance.php`, `app/controllers/admin_thumbnails.php`, `public/assets/gallery-modules/admin-thumbnail-progress.js`, `public/assets/gallery-modules/admin-side-panel.js` | Admin create/delete/rebuild status. Gallery-editor side-panel rebuilds stay browser-batched, then forward the final gallery plus owning parent/root canonical mutation contexts to the shared public-context coordinator without replacing their progress UI. |
| Scheduled site maintenance | `app/services/site_maintenance.php`, `app/controllers/site_maintenance.php`, `scripts/site_maintenance.php` | Cron-safe daily maintenance, request-triggered hidden runner, UTC maintenance window, chained safe web slices, per-image persisted thumbnail checks, metadata refresh and cleanup tasks. |
| Thumbnail size bounds | `app/services/thumbnail_bounds.php` | Global/gallery/image min/max sizes. |
| WebP behavior | `app/services/thumbnail_formats.php` | Format decisions. |
| Gallery covers | `app/services/gallery_covers.php`, `app/controllers/public_media.php` | Cover image serving and metadata. |
| Gallery backgrounds | `app/services/gallery_backgrounds.php`, `app/controllers/theme_assets.php` | Site and gallery background assets. |
| Branding assets | `app/services/gallery_branding.php`, `app/controllers/public_media.php`, `app/controllers/theme_assets.php` | Banner, logo, separator and favicon routes. |

## Admin Authentication and Account

| Task | Files |
| --- | --- |
| Login/logout | `app/controllers/admin_auth.php`, `app/security.php` |
| Temporary support grant issue/redeem/revoke | `app/controllers/admin_support.php`, `app/services/auth_persistence.php`, `app/models/auth_persistence.php`, `app/views/admin_support.php`; [runbook](docs/TEMPORARY_ADMIN_ACCESS.md) |
| Delegated session and route protection | `app/security.php`, `app/bootstrap/dispatch.php`, `scripts/runtime_module_roots.php` |
| Durable login | `app/services/auth_persistence.php`, migration `202605310001_admin_persistent_auth_and_google_login.php` |
| Login throttling | `app/services/auth_throttle.php`, migration `202605110001_auth_rate_limits.php` |
| Password reset | `app/controllers/admin_auth.php`, migration `202605060004_password_reset_tokens.php` |
| Admin account page | `app/controllers/admin_auth.php` |
| Google OAuth config and token handling | `app/services/google_auth.php` |
| Google login routes | `app/controllers/admin_auth.php`, handlers `cms_admin_google_start`, `cms_admin_google_callback` |

## Dormant Viewer Identity and Security Foundation

| Task | Files |
| --- | --- |
| Viewer identity/config/session/CSRF/account-cap boundary | `app/services/viewer_accounts.php`, migrations `202608180001_viewer_security_foundations.php`, `202608180003_viewer_authentication_foundations.php` |
| Opaque authority-token primitive | `app/services/security_tokens.php` |
| Viewer verification/reset/remember-token storage | `app/services/viewer_tokens.php` |
| Trusted-proxy-aware client IP + shared Admin/Viewer/URL HTTPS resolver | `app/services/client_ip.php`, `app/helpers_request.php`, `config.example.php` |
| Bounded viewer abuse controls | `app/services/viewer_rate_limits.php`, tables `viewer_rate_limit_buckets`, `viewer_rate_limits` |
| Viewer security-event storage | `app/services/viewer_security_events.php`, table `viewer_security_events` |
| Pending registration and invitation state | `app/services/viewer_registration.php`, migrations `202608180002_viewer_registration_foundations.php`, `202608180005_viewer_invitation_admin_management.php`, tables `viewer_registration_requests`, `viewer_invitations`, `viewer_registration_state` |
| Future viewer mail abuse authorization + trusted security-link origin | `app/services/viewer_mail.php`, `app/services/viewer_rate_limits.php` |
| Expired viewer security-data cleanup, including while feature disabled | `app/services/viewer_maintenance.php`, `app/services/viewer_registration.php`, scheduled hook in `app/services/site_maintenance.php` |
| Recent viewer reauthentication, password change, staged verified email change, account deletion | `app/services/viewer_lifecycle.php`, migration `202608180004_viewer_account_lifecycle_foundations.php` |
| Canonical viewer source-image authorization, plain-text policy, future content quota contract | `app/services/viewer_content_foundations.php`, explicit no-admin-bypass helper in `app/services/gallery_access.php` |
| Favourites/collections/share/passkey schema | migration `202608180001_viewer_security_foundations.php` |
| Security architecture and threat model | `docs/VIEWER_SECURITY_FOUNDATIONS.md` |
| Phase 0 regressions | `tests/viewer_security_foundations_test.php`, `tests/viewer_schema_foundations_test.php`, `tests/viewer_identity_boundary_test.php` |
| Phase 0.5 regressions | `tests/viewer_registration_foundations_test.php`, `tests/viewer_mail_abuse_foundations_test.php` |
| Phase 0.6 auth/reset/transport regressions | `tests/viewer_authentication_phase06_test.php`, plus updated viewer schema/security/mail tests |
| Phase 0.7 lifecycle/content regressions | `tests/viewer_account_lifecycle_phase07_test.php`, optional real-DB races in `tests/viewer_phase07_mysql_concurrency_test.php`, plus migration consistency coverage |

There is intentionally no viewer controller, view, route, JavaScript, CSS, mail
sender, remember-cookie emission, or Admin setting page in Phase 0 through Phase
0.7. `current_user()` remains administrator-only and `current_viewer()` remains
a separate principal. Email verification establishes only short-lived pre-auth
activation authority; durable activation, password login, remember rotation,
password reset, recent reauthentication, password/email lifecycle transitions,
and account deletion exist only as internal services. Collection/favourite rows
are canonical `images.id` references and never authorization grants. Future
content code must use `viewer_source_image_can_reference()` /
`viewer_source_image_can_render_reference()` rather than treating a stored
reference or viewer identity as gallery permission.

## Centralized Admin Settings

| Path | Responsibility |
| --- | --- |
| `app/services/site_url.php` | Validates the public installation URL and updates only the literal `base_url` in local `config.php`, with locked atomic replacement and no database settings write. |
| `app/controllers/admin_settings.php` | Admin authentication and CSRF, section-scoped writes, fresh JSON fragments, full hub rendering, flash/redirect handling and safe audit metadata. |
| `app/services/admin_settings_registry.php`, `app/views/admin_settings.php`, `public/assets/gallery-modules/admin-settings-search.js` | Canonical Settings ownership plus complete global-control discovery, Spotlight-style local search, keyboard navigation, section activation, and specialist deep links. |
| `app/services/admin_settings_registry.php` | Authoritative setting declarations, scoped editable and presentation projections, complete discovery, canonical normalizers and save delegation. |
| `app/views/admin_settings.php` | Accessible Settings overview, tab/section navigation, scoped fieldsets, error summary, current-source labels, redacted summaries and specialized-page links. |
| `app/views/admin_chrome.php` | Persistent Admin navigation entry for Settings. |
| `public/assets/gallery-modules/admin-tabs.js` | Shared Admin tab behavior; Settings opts into fragment-free href-history mode so the active section query is preserved. |
| `public/assets/styles/admin.css` | Responsive Settings tab strip and field/summary layout. |
| `docs/ADMIN_SETTINGS_INVENTORY.md` | Canonical ownership, defaults, fallbacks, migration and sensitivity inventory. |
| `tests/admin_settings_*_test.php` | Registry, normalization, navigation and rendering/accessibility contracts. |

Future global settings should be registered summary-only first. Enable central
editing only after the entry can call the same service normalizer and setter as
its specialized owner. Never register per-gallery/per-image values, raw secrets,
file editors or destructive actions as generic centrally editable keys.

### Guided Setup Wizard

| Path | Responsibility |
| --- | --- |
| `app/controllers/admin_setup_wizard.php` | Authentication, CSRF, session draft ownership/revision, navigation, final approval and response flow. |
| `app/services/admin_setup_wizard.php`, `app/services/admin_setup_wizard/` | Registry-derived catalog, presentation metadata, normalization, draft/summary, schema preflight, conflicts and canonical apply orchestration. |
| `app/models/admin_setup_wizard.php` | Database transaction and ordered application/telemetry row locks. |
| `app/services/theme_layout_settings.php` | Shared safe Theme scalar validation/persistence and public-content revision behavior. |
| `app/views/admin_setup_wizard.php` | Prepared-data rendering, subsection/disclosure groups, preview and final review. |
| `public/assets/gallery-modules/admin-setup-wizard.js`, `public/assets/styles/admin-setup-wizard.css` | Form inclusion, presentation-only subsection switching, preview wiring and summary disclosure. |
| `tests/admin_setup_wizard_*`, `tests/site_url_reversible_test.php`, `tests/theme_layout_settings_test.php` | Wizard behavior, model, rendering, browser-module, URL compensation and Theme owner contracts; orchestrated by the central audit. |

## Feature Capability Policy

| Path | Responsibility |
| --- | --- |
| `app/services/feature_flags.php` | Stable module entry point, constants, load order, and legacy compatibility surface. |
| `app/services/feature_flags/registry.php` | Canonical capability definitions/groups, stable keys, dependencies, route ownership, storage metadata, behavior tags, specialized Settings destinations, and legacy registry views. |
| `app/services/feature_flags/adapters.php` | Lazy storage adapters for historical `feature_flag.<key>.enabled` values, explicit `app_settings` keys, and existing domain-owned master setters. Also owns fresh-install source writes without duplicating subsystem persistence. |
| `app/services/feature_flags/policy.php` | Configured versus effective state, dependency recursion, canonical writes, fresh-install default seeding, registry validation, and legacy state wrappers. |
| `app/services/feature_flags/admin.php` | Registry revision token, dependency blockers, grouped Admin presentation, bounded health snapshot, save orchestration, and stale-form protection. |
| `app/services/feature_flags/routes.php` | Simple/compound route requirements, route-to-capability compatibility map, dispatcher availability decision, and disabled-route responses. |
| `app/controllers/admin_features.php` | Admin > Features UI. Renders configured/effective health, storage source, dependency blockers, operational badges, and deep links; POST delegates all writes back to the policy service. |
| `app/bootstrap/dispatch.php` | Enforces canonical route requirements before controller execution. |
| `app/views/admin_chrome.php` | Filters Admin navigation entries that declare a capability master. |
| `app/services/admin_settings_registry.php` | Adds feature-aware discovery/status to the centralized Settings index without becoming the feature persistence owner. |
| `tests/feature_policy_core_test.php` | Canonical keys, defaults, dependencies, route ownership/compound requirements, validator behavior, and configured/effective semantics. |
| `tests/feature_policy_adapters_test.php` | Storage-owner delegation, preservation of subordinate domain settings, and one-time fresh-install seeding. |
| `tests/feature_policy_admin_test.php` | Admin grouping/save/revision semantics and bounded health rendering contract. |
| `tests/feature_policy_inventory_test.php` | Static inventory proving routes, UI boundaries, settings metadata, and capability literals stay registered. |
| `tests/feature_policy_stage13_contract_test.php` | Cross-capability master OFF/ON, dependency restoration, bounded health/redaction, data-preservation policy, navigation metadata, and expensive OFF-path guards. |

When changing a feature master, first decide whether the behavior is a new
capability or another surface of an existing capability. Shared pages should
normally retain their core/read-only route and gate only the optional mutation
or affordance. Persistent subsystem data is preserved on OFF by default.

## Admin Dashboard and Maintenance

Configuration Audit ownership: `app/services/configuration_audit_engine.php`
evaluates selected global Admin Settings registry entries, telemetry settings,
feature-capability settings, and explicit domain inputs; the registry allowlist
and safe-reset allowlist are in `configuration_audit_policy.php`. The audit
uses canonical defaults, normalization and effective-value readers, including
capability dependencies, and persists only a redacted sanitized projection.
`app/services/configuration_audit.php` owns bounded evaluation/publication and
the fingerprint-checked reset, acknowledgement and recall actions;
`app/models/configuration_audit.php` owns SQL and transactions. The singleton
snapshot and per-account acknowledgements are created by
`database/migrations/202612190002_configuration_audit.php`. The existing
request scheduler runs it on a 60-second eligibility threshold;
`app/controllers/admin_configuration_audit.php` owns authenticated detail,
action and export responses, while `app/views/admin_configuration_audit.php`
renders the closed summary and finding rows. Ordinary Dashboard reads only
project saved summary metadata. See
`docs/ADMIN_SETTINGS_INVENTORY.md`, `docs/REQUEST_SCHEDULER.md` and the schema
notes in `DATABASE.md` for exact coverage, reset limits and semantics.

| Task | Primary files | Notes |
| --- | --- | --- |
| Dashboard route | `app/controllers/admin_dashboard.php`, handler `cms_admin` | Main admin landing route. |
| Dashboard model | `app/services/admin_dashboard.php` | Prepares counters, gallery rows, warnings, and maintenance status without view queries. |
| Admin shell/chrome | `app/views/admin_chrome.php` | Admin navigation, top-level tabs, and reusable nested subtabs. |
| Dashboard view helpers | `app/views/admin_dashboard.php`, `app/views/admin_dashboard_sections.php` | Overview metrics, gallery table rendering, and grouped maintenance subtab sections. |
| Gallery date suggestions entry | `app/controllers/admin_gallery_dates.php`, `app/services/gallery_dates.php` | Global and scoped branch review plus the focused `admin_gallery_date_suggestion` apply endpoint. |
| URL rewrite settings | `app/controllers/admin_dashboard.php`, `app/services/app_settings.php` | Clean URL compatibility controls rendered under Content and display maintenance. |
| Public search settings card | `app/controllers/admin_dashboard.php`, `app/services/public_search.php` | Global public search toggle rendered under Content and display maintenance. |
| EXIF/GPS display defaults | `app/controllers/admin_dashboard.php`, `app/services/admin_dashboard.php`, `app/views/admin_dashboard.php`, `app/views/admin_dashboard_sections.php`, `app/services/exif.php` | Global default-enabled policy, reset-all override action and dashboard maintenance card. |
| Favorite gallery and main-page shortcuts | `app/controllers/admin_theme.php`, `app/services/favorite_galleries.php`, `app/views/layout.php` | Theme-admin selection for top navigation shortcuts. |
| Dev mode | `app/controllers/admin_dashboard.php`, `app/services/app_settings.php` | Viewer diagnostics toggle rendered under System health maintenance. |
| Migrations from admin | `app/controllers/admin_dashboard.php`, `app/migrations.php` | Pending migration action rendered only when needed. |
| Integrity checks | `app/controllers/admin_integrity.php`, `app/integrity.php` | Core-file and deployment health checks. |
| Database inspection and maintenance | `app/services/database_maintenance.php`, `app/controllers/admin_database_maintenance.php`, `app/views/admin_database_maintenance.php`, `public/assets/styles/admin-dashboard.css`, `database/migrations/202607250001_database_maintenance_schema_repair.php` | Explicit full-schema audit, scoped production/test SQL-reference evidence, cached JSON report, high-confidence bounded cleanup with transactional row-identifier audit, conditional schema repair, selected `ANALYZE TABLE`, and separately confirmed selected `OPTIMIZE TABLE`. |

## Storage Statistics and Refresh

| Task | Primary files | Notes |
| --- | --- | --- |
| Storage report and resumable Update all | `app/controllers/admin_dashboard.php`, `app/services/admin_storage_statistics.php`, `app/services/admin_storage_refresh.php`, `app/services/admin_database_usage.php`, `app/models/admin_storage_statistics.php`, `app/models/admin_database_usage.php`, `app/views/admin_storage_statistics.php`, `app/views/admin_database_usage.php`, `public/assets/gallery-modules/admin-storage-statistics.js`, `public/assets/styles/admin-dashboard.css`, `tests/admin_storage_refresh_test.php` | On-demand source/generated-media inventory and database usage; server-owned bounded file, `ANALYZE TABLE`, and read-only inspection stages with active-tab refresh. |

## Gallery Administration

| Task | Primary files | Notes |
| --- | --- | --- |
| Discover filesystem galleries | `app/controllers/admin_galleries_discovery.php`, `app/services/admin_gallery_discovery.php`, `public/assets/gallery-modules/admin-refresh-progress.js` | Runs browser-driven folder discovery in Ajax batches, renders review rows with plain-language photo counts, destination previews, possible-duplicate warnings, and action controls for import, move, or delete. |
| Resolve discovered folders | `app/controllers/admin_galleries_discovery.php`, `app/services/gallery_mutations.php`, `app/services/admin_gallery_discovery.php`, `public/assets/gallery-modules/admin-thumbnail-progress.js` | Imports selected folders in place, moves photo files into an existing gallery, or deletes selected unmanaged folders. Suppresses exact, case-folded and realpath duplicates. A sibling title is compatible with a distinct, canonically numbered leaf. Thumbnail follow-up requires scanned images. |
| Create gallery | `app/controllers/admin_galleries_discovery.php`, `app/views/admin_gallery_forms.php`, `app/services/gallery_sidecars.php`, `app/controllers/public_gallery_cards.php` | Public-page `+` opens a title-only panel with parent context and title completion. The canonical create response opens the new gallery editor in place. The direct Admin page retains extended creation fields and the upload branch remains separate. |
| Per-admin creation defaults | `app/models/gallery_creation_preferences.php`, `app/services/gallery_creation_preferences.php`, `database/migrations/202609250001_gallery_creation_preferences.php`, `app/controllers/admin_gallery_form_models.php` | One user-owned row stores optional SimBrief Pilot ID/name and source-language defaults. Structured schema inspection permits empty read defaults when unavailable, but explicit Remember writes require verified storage. |
| Compact gallery editor | `app/controllers/admin_galleries_edit_page/`, `app/views/admin_gallery_edit_tabs.php`, `public/assets/gallery-modules/admin-gallery-compact-editor.js`, `public/assets/gallery-modules/admin-tabs.js`, `public/assets/styles/side-panel.css` | Identity, API, Access and Display prioritize frequent controls; infrequent controls use Advanced disclosures and contextual help. Drawer tabs resolve only their own injected panels, and the Save gallery bar remains visible during scrolling. |
| Title-picture selection | `app/controllers/admin_galleries_edit_actions.php`, `app/services/gallery_editor_mutations.php`, `app/services/gallery_covers.php`, `app/models/galleries.php`, `app/views/admin_gallery_edit_tabs.php`, `public/assets/gallery-modules/admin-gallery-images.js` | Three-state stars, ordered selection persistence, legacy/Automatic mode resolution, existing collage rendering, sidecar transfer, and canonical in-place Admin/public mutation completion; contract and regression owners are listed in `docs/TITLE_PICTURE_SELECTION.md` and `TESTING.md`. |
| Edit gallery | `app/controllers/admin_galleries_edit.php` | Large feature surface, including manual date ranges and the embedded reusable EXIF suggestion component. |
| Gallery form rendering | `app/views/admin_gallery_forms.php`, `app/controllers/admin_gallery_renderers.php` | Shared form fragments, manual date range inputs, per-gallery EXIF suggestion controls and select lists. The suggestion component carries endpoint, gallery id and CSRF data so it works in full-page and side-panel admin contexts. |
| Bulk gallery operations | `app/controllers/admin_galleries_bulk.php` | Bulk delete/rename/move/regenerate paths plus EXIF/GPS force on, force off and inherit-default actions. |
| Reorder hierarchy | `app/controllers/admin_galleries_reorder.php` | Admin and public order. |
| Gallery mutations | `app/services/gallery_mutations.php` | Create/update/delete/move service logic. |
| Canonical side-panel mutation completion | `app/helpers_mutation.php`, `public/assets/gallery-modules/admin-mutation-completion.js`, `public/assets/gallery-modules/admin-side-panel.js`, `scripts/check_admin_mutation_contracts.php` | Server helpers define typed mutation/panel/context/postcondition envelopes; the browser coordinator owns no-store refresh, verification, bounded retry and race suppression; the side-panel module owns drawer interception/lifecycle only; the repository checker protects the contract. |
| Gallery lookup | `app/services/gallery_lookup.php` | Read model and tree queries. |
| Gallery paths and slugs | `app/services/gallery_paths.php`, `app/services/public_paths.php` | Clean URLs and filesystem path helpers. |
| Gallery sidecars | `app/services/gallery_sidecars.php` | Metadata sidecar persistence. |
| Gallery display settings | `app/services/gallery_display.php`, `app/services/gallery_grid.php`, `app/services/gallery_description_layout.php`, `app/services/gallery_count_badges.php`, `app/services/gallery_dates.php`, `app/services/exif.php` | Public rendering, per-gallery photo-card ratios, date ranges and effective EXIF/GPS inheritance. Display switch autosave reuses the gallery editor POST owner and compact editor module. |
| EXIF-derived gallery date suggestions | `app/controllers/admin_gallery_dates.php`, `app/services/gallery_dates.php`, `app/views/admin_gallery_forms.php`, `public/assets/gallery-modules/admin-gallery-date-suggestion.js`, `public/assets/gallery-modules/admin-side-panel.js` | Aggregates `images.exif_taken_at` across each gallery branch, supports scoped branch reviews through `gallery_id`, lets admins approve, edit, or ignore suggested ranges, and applies the current gallery suggestion through the shared focused endpoint. Enhanced side-panel saves emit the canonical mutation envelope and invalidate the edited gallery plus its parent/root context; direct-page POST/redirect remains the non-JavaScript fallback. |
| Duplicate Photo Detector | `app/controllers/admin_duplicate_photos.php`, `app/services/duplicate_photo_detector.php`, `app/services/duplicate_photo_ledger.php`, `app/views/admin_duplicate_photos.php`, `public/assets/gallery-modules/admin-duplicate-photo-detector.js`, `public/assets/styles/admin-duplicate-photo-detector.css`, `app/services/gallery_mutations.php`, `app/controllers/admin_galleries_edit.php`, `public/assets/gallery-modules/admin-side-panel.js`, `database/migrations/202608080001_duplicate_photo_ledger.php`, `tests/duplicate_photo_detector_test.php`, `tests/duplicate_photo_ledger_test.php` | Selected-gallery-branch or explicit all-gallery scan using stored SHA-256 and normalized EXIF metadata, rendered as deterministic left/right pair comparisons. Gallery/photo paths use existing public URL helpers. Per-admin ledger rules suppress one canonical pair or one exact gallery ID, with parent/child galleries independent; **Clear ledger** resets only that administrator's rules. Scan actions keep their bounded detector-job JSON contract; durable ledger/clear/delete writes use the canonical Admin mutation envelope, preserve the panel, and keep auth/CSRF failures JSON-only. POST/redirect remains fallback-only. |

### Recoverable Gallery Trash

| Concern | Files |
| --- | --- |
| Trash/restore/purge state machine and persistent payload storage | `app/services/gallery_trash.php` |
| Transaction-neutral live subtree cleanup used by trash commit/restore rollback | `app/services/gallery_mutations.php` |
| Schema readiness and System Health capability | `app/services/mutation_schema_policy.php`, `app/services/admin_dashboard.php` |
| Admin Maintenance > Trash UI and mutations | `app/controllers/admin_trash.php`, `app/views/admin_trash.php`, `app/views/admin_dashboard_sections.php` |
| User-facing delete routing | `app/controllers/admin_galleries_bulk.php`, `app/controllers/admin_public_inline.php`, `app/controllers/public_gallery_cards.php` |
| Scheduled reconciliation and optional auto-purge | `app/services/site_maintenance.php` |
| Storage policy | `data/gallery-trash/.htaccess`, `app/release_file_policy.php` |
| Schema | `database/migrations/202609070001_gallery_trash_bin.php`, `database/migrations/202609070002_gallery_trash_state_machine.php` |
| Focused regression model | `tests/gallery_trash_model_test.php` |

The feature is enabled by default, while retention-based automatic purge is
disabled by default.
Disabling Trash affects future deletes only; existing trash entries remain
visible and recoverable.

## Image Administration

| Task | Files |
| --- | --- |
| Upload images and upload settings | `app/controllers/admin_uploads.php`, `app/views/admin_upload_settings.php`, `app/services/uploads.php`, `app/services/browser_uploads.php`, `public/assets/gallery-modules/admin-side-panel.js`, `public/assets/gallery-modules/admin-browser-upload.js`, `public/assets/gallery-modules/admin-upload-selection.js` (delegated clipboard-to-FileList selection), `public/assets/gallery-modules/admin-upload-queue.js` (per-form ordered File identities), `public/assets/gallery-modules/admin-upload-preview.js` (drawer previews, validation hints and lifecycle), `public/assets/gallery-modules/admin-upload-thumbnail.js` (bounded header admission and serialized miniature decoding), `public/assets/gallery-modules/browser-image-worker.js` |
| Thumbnail maintenance and browser rebuild | `app/controllers/admin_thumbnails.php`, `app/services/thumbnail_generation.php`, `app/services/thumbnail_sources.php`, `app/services/browser_thumbnail_rebuild.php`, `public/assets/gallery-modules/admin-thumbnail-progress.js`, `public/assets/gallery-modules/admin-browser-thumbnail-rebuild.js`, `public/assets/gallery-modules/admin-side-panel.js`, `public/assets/gallery-modules/browser-image-worker.js` |
| Scan images from filesystem | `app/controllers/admin_galleries_edit.php`, `app/services/image_scanning.php` |
| Bulk image actions | `app/controllers/admin_images_bulk.php` |
| Reorder images | `app/controllers/admin_images_reorder.php` |
| Edit image metadata and public-card visibility | `app/controllers/admin_public_inline.php`, handler `cms_admin_edit_image`; card controls in `app/controllers/public_gallery_cards.php`, `app/controllers/public_gallery_page.php`, `public/assets/gallery-modules/admin-side-panel.js`, and `public/assets/styles/public.css` |
| Copy/move/share selected public-view images | `app/controllers/picture_manager.php`, `app/controllers/downloads.php`, `app/services/picture_manager.php`, `app/services/downloads.php`, `public/assets/gallery-modules/picture-manager.js` |
| DNG support | `app/services/dng_derivatives.php`, `app/services/uploads.php` |
| EXIF extraction and GPS display policy | `app/services/exif.php`, `app/controllers/exif.php`, `app/controllers/admin_dashboard.php`, `app/controllers/admin_galleries_edit.php` | Default-enabled public GPS display with nullable per-gallery inherit, force on and force off overrides. |
| EXIF capture-date reuse | `app/services/gallery_dates.php`, `app/controllers/admin_gallery_dates.php` | Uses scanned original image EXIF dates to suggest gallery date ranges. |

## Tags

Public tag-page grid and card overrides are implemented by
app/controllers/public_tags.php with app/services/pagination.php and
app/services/gallery_description_layout.php.

| Task | Files |
| --- | --- |
| Tag policy and orchestration | `app/services/tag_metadata.php`, `app/services/tags.php` |
| Tag persistence and targeted photo-tag transactions | `app/models/tags.php` |
| Admin tag management | `app/controllers/admin_tags.php` |
| Public tag pages | `app/controllers/public_tags.php` |
| Tag suggestions | `app/services/tag_metadata.php`, `app/controllers/admin_gallery_renderers.php` |
| Gallery/image tag relations | Tables `gallery_tags`, `image_tags` |
| Hero tag usage sorting | `app/services/tag_metadata.php`, `app/controllers/public_gallery.php` |
| Shared card/header tag overlay and server-rendered row cap | `public/assets/gallery-modules/hero-tags.js`, `public/assets/styles/public-shared.css`, `public/assets/styles/admin-layout.css`, `public/assets/styles/admin.css` |

## Theme, Layout and Branding

The Gallery tags Theme subsection is rendered by app/controllers/admin_theme.php
and persisted through app_settings; public resolution is shared with the public
tag controller through the pagination and description-layout services.

| Task | Files |
| --- | --- |
| Admin theme page | `app/controllers/admin_theme.php` |
| Public thumbnail renderer control | `app/controllers/admin_theme.php`, `app/services/public_thumbnail_rendering.php`, `app/lang/en.php`, `app/lang/cs.php`, `app/lang/en.json`, `app/lang/cs.json` |
| Theme settings and CSS variables | `app/services/theme.php` |
| Gallery hero tag Theme controls | `app/controllers/admin_theme.php`, `app/services/theme.php`, `public/assets/gallery-modules/theme-form.js`, `public/assets/styles/admin-theme-editor.css` |
| Dynamic theme CSS | `app/controllers/theme_assets.php`, handler `cms_theme_css` |
| Custom CSS presets | `app/services/custom_css.php`, `custom_css/*.css` |
| Public appearance controls and CSS override editor | `app/services/theme.php`, `app/services/custom_css.php` (saved CSS and preview stylesheet inspection), `app/services/gallery_backgrounds.php` (Theme/gallery source and fallback resolution), `app/controllers/admin_theme_actions.php`, `app/controllers/shared_layout.php` (controller-prepared stylesheet URLs and typed public background context), `app/views/admin_theme.php`, `app/views/layout.php` (renders prepared URLs/context), `app/bootstrap/request.php` (exact-origin referrer context for same-origin GET/HEAD dependencies), `public/assets/gallery-modules/theme-customization.js`, `theme-visual-editor.js`, `theme-visual-css-draft.js`, `theme-visual-css-resize.js`; installation-owned `public/assets/custom-overrides.css`; visual editor policy and tests in `docs/LIVE_VISUAL_CSS_EDITOR.md` |
| Favicon | `app/services/favicon.php`, `app/controllers/theme_assets.php` |
| Gallery branding | `app/services/gallery_branding.php`, `app/controllers/public_gallery.php`, `app/controllers/public_media.php` |
| Lightbox browsing-mode resolution | `app/services/gallery_lightbox_mode.php`, `app/controllers/admin_theme.php`, `app/controllers/admin_galleries_edit.php`, `app/controllers/public_gallery.php` |
| Picture-strip and 3D-carousel lightbox UI | `public/assets/gallery-modules/lightbox.js`, `public/assets/styles/lightbox.css`, `public/assets/styles/mobile-gallery.css` |
| Public/admin styling | `public/assets/styles.css`, `public/assets/custom.css` |
| Browser UI behavior | `public/assets/gallery.js`, `public/assets/public-gallery.js`, `public/assets/gallery-modules/hero-tags.js`, `public/assets/gallery-modules/admin-gallery-date-suggestion.js`, `public/assets/gallery-modules/admin-gallery-title-completion.js`, `public/assets/gallery-modules/admin-refresh-progress.js` |

## Access, Sharing and Downloads

| Task | Files |
| --- | --- |
| Gallery password access | `app/services/gallery_access.php`, `app/controllers/public_gallery.php` |
| Share links | `app/services/gallery_access.php`, `app/controllers/public_gallery.php` |
| Download signatures | `app/services/download_signatures.php` |
| Stateless download capabilities | `app/services/download_capabilities.php`, `app/controllers/downloads.php` for signed capability issuance/validation, POST-only progressive initialization, mandatory progressive manifest/source authorization, and POST-only bounded legacy fallback |
| Progressive manifest metadata/cache | `app/services/download_manifest_cache.php`, `app/services/downloads.php`, `app/controllers/downloads.php`; revision-keyed capability-free metadata, manifest profiling, cheap rejection ordering, current-request URL/capability injection, bounded maintenance |
| Progressive source delivery | `app/controllers/downloads.php`, `app/services/downloads.php`; independent capability and source authorization, source-version/size snapshot parity with verified stale-cache invalidation, session-lock release, exact-length authorized `readfile()` streaming |
| Legacy build admission | `app/services/downloads.php`; canonical content keys, non-blocking single-flight `flock()`, bounded global build slots and Retry-After behavior |
| Immutable legacy artifact cache | `app/services/download_artifact_cache.php`, `app/services/site_maintenance.php`; atomic publication, serve/build leases, retention, managed-capacity reservations, safe cleanup |
| ZIP generation | `app/services/downloads.php`, `app/controllers/downloads.php`, including gallery, Smart Gallery, all-gallery and selected-photo fallback archives |
| Archive cache table | `zip_archives` for historical ordinary ZIP cache rows; Stage 6 immutable legacy artifacts and Stage 7 manifest metadata use private filesystem metadata and no new schema |

## AI and Metadata Generation

| Task | Files |
| --- | --- |
| Local/worker image metadata queue | `app/services/ai_image_analysis.php`, `app/controllers/upload_automation.php` |
| Restart-safe AI claim recovery | `app/models/ai_image_analysis.php`, `app/services/ai_image_analysis.php`, `winapp/uploader/ai/recovery.py`, `winapp/uploader/ai/worker.py` |
| AI metadata display panel | `app/controllers/admin_public_inline.php` |
| OpenAI account settings | `app/services/openai_text_assist.php`, `app/controllers/admin_auth.php` |
| OpenAI generation endpoint | `app/controllers/admin_openai_text_assist.php` |
| Bulk image descriptions | `app/controllers/admin_openai_text_assist.php`, `app/services/openai_text_assist.php` |
| User settings table | `user_openai_text_settings` |
| AI metadata tables | `image_ai_metadata`, `image_ai_analysis_jobs`, `image_ai_claim_attempts`, `image_ai_claim_recovery_clocks` |

## SimBrief, Flight Maps and Navigation Data

| Task | Files |
| --- | --- |
| SimBrief OFP fetch and parsing | `app/services/simbrief_descriptions.php` |
| OFP description draft | `app/services/simbrief_description_drafts.php`, `app/controllers/admin_simbrief.php`, `public/assets/gallery-modules/admin-simbrief-description.js` | Private, session- and administrator-bound 30-minute OFP reference; the visible numeric/text identifier maps to the existing Pilot ID/name contract. Works during creation and for existing galleries. Localized drafts fill the selected description plus maintained-language fields when translation storage is ready. The response stages complete filed route text with endpoint airports and OFP point count; descriptions retain long routes in every language. Input changes during import reject the stale response before any draft fields change. OFP and route data attach after the gallery save, preserving original geometry and warning on optional attachment failure. |
| SimBrief admin endpoint | `app/controllers/admin_simbrief.php` |
| SimBrief UI | `app/views/admin_gallery_forms.php`, `app/views/admin_gallery_edit_tabs.php`, `public/assets/gallery-modules/admin-simbrief-description.js` |

| Saved OFP PDF delivery | `app/controllers/public_media.php` (`cms_gallery_ofp_pdf`), `app/services/simbrief_ofp_attachments.php`, `app/controllers/public_gallery_controls.php` (`public_gallery_ofp_document_url`), `app/bootstrap/dispatch.php` | Same-origin `/index.php?page=gallery_ofp_pdf&id=…` for authorized inline/download responses; existing `media&ofp=1` compatibility; source-gallery public/unpublished direct-link and private/password/NSFW access checks; opaque no-store 404; real anonymous/root/subdirectory HTTP test: `tests/simbrief_ofp_public_http_test.php`. |
| Saved OFP PDF viewer | `public/assets/gallery-modules/simbrief-ofp-viewer.js`, `public/assets/styles/lightbox.css`, `tests/simbrief_ofp_lightbox_browser_test.mjs` (single PDF.js lightbox, whole-page/width/actual fit, native wheel scrolling, Ctrl/trackpad pinch PDF-only zoom, touchscreen pan/pinch and handoff, high-contrast HUD, document fullscreen with CSS fallback and auto-hiding toolbar) |
| General PDF originals and conversion | `app/services/gallery_pdf_documents.php`, `app/services/gallery_pdf_conversion.php`, `app/controllers/admin_uploads.php`, `public/assets/gallery-modules/admin-pdf-conversion.js`, `public/assets/vendor/pdfjs/` | Exact originals and index live in denied `.gallery-pdf-documents/`; both conversion modes keep source-bound lifecycle markers in denied `.gallery-pdf-conversions/` with target identity. Same-origin protected reads; sequential PDF.js PNG rendering at 150 DPI default or 96/150/200/300; existing resumable ZIP uploader; explicit private-child or append-after-last-photo destination. Photo ZIP export and gallery migration do not transfer manual-document sidecars; full filesystem backups must include hidden sidecars. The old server conversion request returns 409; its rasterizer helper is limited to CLI/test compatibility. Hosted/browser evidence for the final candidate remains pending qualification. |
| Flight map persistence | `app/services/flight_maps.php`, table `gallery_flight_maps` |
| EXIF and map data endpoint | `app/controllers/exif.php`, `app/services/exif.php` | Authorized map points include canonical photo-page URLs and stable image/gallery identifiers so marker actions can reuse the active lightbox and retain page navigation as fallback. |
| Navigation lookup | `app/services/navigation_data.php`, `app/controllers/navigation_data.php` |
| Navigation admin UI | `app/views/navigation_data.php` |
| Background editor navdata refresh | `public/assets/gallery-modules/admin-route-navdata.js`, `app/controllers/navigation_data.php`, internal part `app/services/flight_maps/navdata_update.php`, `app/models/flight_maps.php` | Independent authenticated POST, due-import policy, saved-route completion with conditional persistence, and canonical affected gallery/parent refresh without replacing the editor. Requires effective Flight Maps and Navigation Data. |
| Bundled navdata | `data/navdata/local_nav_points.csv` |
| Navigation provider accounts | `navigation_data_accounts` |
| Navigation cache | `navigation_data_cache` |

## Gallery Migration and API Export/Import

| Task | Files |
| --- | --- |
| Admin migration UI and side-panel completion | `app/controllers/gallery_migration.php`, `app/views/admin_gallery_migration.php`, `public/assets/gallery-modules/admin-gallery-migration.js`, `public/assets/gallery-modules/admin-side-panel.js` |
| Media import entry and source copy controls | `app/controllers/admin_galleries_edit_page/tab_documents.php`, `app/views/admin_gallery_edit_tabs.php`, `app/controllers/upload_automation.php`, `app/views/upload_automation.php`; capability-gated Media import reuses the pull workflow, source copy controls expose the canonical URL separately from the key, and shared media panels own help. |
| Migration service model | `app/services/gallery_migration.php` (parts in `app/services/gallery_migration/`) |
| Manifest endpoint | Handler `cms_gallery_migration_manifest` |
| Asset endpoint | Handler `cms_gallery_migration_asset` |
| Receive manifest | Handler `cms_gallery_migration_receive_manifest` |
| Receive asset | Handler `cms_gallery_migration_receive_asset` |
| Receive completion | Handler `cms_gallery_migration_receive_complete` |
| Receive status | Handler `cms_gallery_migration_receive_status` |

## Flight recorder and report delivery

| Task | Files |
| --- | --- |
| Durable session/preferences and workspace lease | `winapp/uploader/flight_jobs.py` |
| Stop/finalize/revoke coordinator and shared progress | `winapp/uploader/flight_workflow.py`, with Qt presentation in `winapp/uploader/qt_flight_reports.py` |
| Telemetry normalization and landing analysis | `winapp/uploader/flight_data.py`, `winapp/uploader/flight_recorder.py`, `winapp/uploader/simconnect_flight.py` |
| Multilingual chart PDF rendering | Canonical report implementation in `winapp/uploader/flight/reports/`; `flight_report.py` is the legacy navigation/import facade. Locale and report-domain catalogs are in `winapp/uploader/translation_catalog/`, with lookup facade `flight_report_translations.py` and bundled ReportLab/DejaVu assets. |
| Parallel language rendering and completion barrier | `winapp/uploader/flight_render.py`; shared parent-prepared map PNGs, isolated spawned ReportLab processes, parent completion hooks and joined cancellation/failure; `winapp/tests/test_flight_render.py` |
| Flight UI composition and feature behavior | `winapp/uploader/qt_application.py`, `winapp/uploader/qt_flight_reports.py`, and `winapp/uploader/flight/reports/`. |
| Saved flight/version/file display tree | Qt composition in `winapp/uploader/qt_flight_reports.py`; numeric catalog versions in `winapp/uploader/flight_jobs.py`; direct files for one version, descending expandable versions for several; `winapp/tests/test_qt_backend.py` |
| Raw-sample dispatch statistics and completed flightplan | `winapp/uploader/flight_comparison.py`, `winapp/tests/test_flight_comparison.py` | Simulator-time weighting, metric coverage, bounded histograms/deviation plots, ordered fix passages, estimated block events and additive legacy support. |
| Optional dispatch snapshots, AIRAC waypoint cache and OSM report maps | `winapp/uploader/flight_simbrief.py`, `winapp/uploader/flight_navdata.py`, `winapp/uploader/flight_maps.py`, `winapp/tests/test_flight_simbrief.py` |
| Gallery-scoped PDF API and storage policy | `app/controllers/upload_automation.php`, `app/services/upload_flight_reports.php`, shared `app/services/gallery_pdf_documents.php` |
| Desktop report delivery client | `winapp/uploader/flight_delivery.py` |
| Flight analysis and delivery regressions | `tests/upload_flight_reports_service_test.php`, `winapp/tests/test_flight_delivery.py` |

## Upload Automation

### WinApp source ownership

Use this map to find the smallest owner set before changing WinApp behavior.
Composition flows from the stable `.pyw` bootstrap into `uploader/launcher.py`
and then toward feature owners; feature/domain modules do not import the launcher
or historical facades. Tests patch a dependency at the module that consumes it,
so mock seams stay beside the behavior under test.

| What to change | Canonical source owner | Focused tests |
| --- | --- | --- |
| Early command flags, CLI dispatch and frozen startup | `winapp/gallery_watch_upload.pyw` (early flags), `winapp/uploader/launcher.py` (CLI and Qt assembly), `winapp/uploader/qt_application.py` (desktop startup), `winapp/uploader/watcher/runtime.py` (runtime paths/dependencies) | `winapp/tests/test_launcher_module_contracts.py`, `winapp/tests/test_qt_backend.py` |
| Watcher configuration, queue, recovery, health projection and capture lifecycle | `winapp/uploader/watcher/{state,profile,queue,recovery,capture_session,health}.py`; the Qt health formatter uses the shared catalog in `winapp/uploader/translation_catalog/watcher_translation_catalog.py` | `winapp/tests/test_watch_queue.py`, `winapp/tests/test_watch_recovery.py`, `winapp/tests/test_watch_recovery_integration.py`, `winapp/tests/test_watch_health.py`, `winapp/tests/test_watcher_continuation.py` |
| Watcher workers and Qt event presentation | `winapp/uploader/watcher/workers/` owns worker execution; `winapp/uploader/qt_shell.py`, `winapp/uploader/qt_application.py`, and `winapp/uploader/watcher/desktop.py` own shell and event delivery | `winapp/tests/test_flight_watch_drain.py`, `winapp/tests/test_qt_backend.py` |
| SimConnect UTC write admission, physical drain and latest capture demand | `winapp/uploader/simconnect_time.py` owns the native worker. `watcher/utc_preference.py` owns live intent and separate local persistence. `winapp/uploader/qt_capture.py` and `watcher/desktop.py` bind it to the admitted capture. | `winapp/tests/test_simconnect_time.py`, `winapp/tests/test_watcher_utc_preference.py`, `winapp/tests/test_watcher_continuation.py`, `winapp/tests/test_qt_backend.py` |
| Shared flight acquisition and terminal recording | `winapp/uploader/flight_telemetry.py` owns profile demand, connection close retry, live identity, operational phase admission and ordered frame admission. `simconnect_flight.py` owns the native handle. `flight_recorder.py` owns terminal readback. | `winapp/tests/test_simconnect_flight.py`, `winapp/tests/test_flight_recorder.py`, `winapp/tests/test_overlay_runtime.py` |
| Local flight overlay Browser Sources | `winapp/uploader/overlay/` owns loopback transport, passive flight projection and profiles. `phase.py` and `replay.py` share the live causal phase engine with offline replay. `profile_templates.py` authors factory compositions and phase overrides. `winapp/uploader/resources/overlay/` provides the shared renderer. `qt_overlay*.py` owns the native designer and setup. [WinApp flight overlay](docs/WINAPP_OVERLAY.md) | `winapp/tests/test_overlay_*.py`, `winapp/tests/test_qt_overlay_*.py`, `tests/winapp_overlay_browser_test.mjs` |
| Manual Import and Activity | `winapp/uploader/imports/{policy,preflight,manual_upload}.py`; `qt_import.py` owns presentation. `state_store.py` keeps accepted Import work and optional Activity under separate persistence owners. `launcher.py` records run intent and verifies the saved connection and FIFO before startup recovery. | `winapp/tests/test_import_destination_admission.py`, `winapp/tests/test_qt_import_startup_recovery.py`, `winapp/tests/test_import_pause_native.py`, `winapp/tests/test_import_history_reader.py`, `winapp/tests/test_import_ui_snapshot.py`, `winapp/tests/test_import_progress_presentation.py`, `winapp/tests/test_activity_writer.py` |
| Retry timing and Import diagnostics | `winapp/uploader/retry_timing.py` bounds spread for `gallery_thumbnail_retry.py` and the Watcher/Import FIFO. `support_report.py` renders cached transport, phase and retry time for Qt. | `winapp/tests/test_recovery_retry_owners.py`, `winapp/tests/test_import_pause_endurance.py`, `winapp/tests/test_import_pause_native.py` |
| Desktop placement | `winapp/uploader/ui_layout.py` validates Qt geometry and owns a coalescing background writer with a dedicated profile lease; the Qt close controller seals the outgoing writer. | `winapp/tests/test_ui_layout_writer.py`, `winapp/tests/test_import_pause_native.py` |
| Desktop command discovery and offline help | `winapp/uploader/help_search.py` ranks live entries, `help_content.py` owns stable action descriptions and local topics, and `qt_command_help.py` resolves real Qt menus. | `winapp/tests/test_help_search.py`, `winapp/tests/test_qt_backend.py` |
| AI analysis and runtime dependencies | `winapp/uploader/ai/{image_analysis,worker,dependencies,heartbeat}.py` | `winapp/tests/test_qt_backend.py` |
| Linked-gallery transport, sessions and Qt controls | `winapp/uploader/linking/` owns transport/session behavior; `photos/qt/link_management.py` and `qt_application.py` own UI presentation | `winapp/tests/test_app_linking.py`, `winapp/tests/test_linking_performance.py` |
| Qt Photos, gallery cache and presentation | `winapp/uploader/photos/qt/`, `qt_photos.py`, and shared gallery cache/policy owners | `winapp/tests/test_qt_backend.py`, `winapp/tests/test_qt_hdr.py`, `winapp/tests/test_photos_performance.py` |
| Flight UI composition and behavior | `winapp/uploader/qt_flight_reports.py` composes the Qt surface; canonical feature code is in `winapp/uploader/flight/reports/` | `winapp/tests/test_qt_backend.py`, `winapp/tests/test_flight_workflow.py` |
| Ordinary startup Finish | `winapp/uploader/watcher/capture_session.py` verifies the saved candidate for `watcher/desktop.py`. `qt_capture.py` schedules bounded recovery through its command lane. | `winapp/tests/test_watcher_restart_native.py`, `winapp/tests/test_qt_startup_finish.py`, `winapp/tests/test_watcher_continuation.py` |
| Flight report rendering and labels | `winapp/uploader/flight/reports/` owns report implementation; `flight_report.py` is the legacy navigation/import facade; catalogs in `winapp/uploader/translation_catalog/` and lookup facade `flight_report_translations.py` | `winapp/tests/test_flight_report.py`, `winapp/tests/test_localization.py` |
| Watcher configuration and settings | `winapp/uploader/watcher/configuration.py` owns the verified save; `qt_settings.py` and `qt_ai.py` own Qt delivery. | `winapp/tests/test_qt_backend.py` |
| Qt event delivery | `winapp/uploader/qt_application.py`, `qt_capture.py`, and `qt_import.py` deliver bounded worker events to Qt owners | `winapp/tests/test_watcher_continuation.py`, `winapp/tests/test_qt_backend.py` |
| WinApp updater and installed verification | `winapp/uploader/self_update.py`, `qt_update.py`, `update_helper.py`, `winapp/installer.iss`, and `winapp/qualify_installer_updates.py`; workflow and evidence contract in root `TESTING.md` | `winapp/tests/test_self_update.py`, `winapp/tests/test_update_helper.py`, `winapp/tests/test_self_update_source_contracts.py`, installed-update audit |
| Stabilization ownership, transport boundaries and recovery evidence | [`docs/WINAPP_STABILIZATION.md`](docs/WINAPP_STABILIZATION.md) | Central Watcher liveness registry in `scripts/audit_winapp.php` |
| Thumbnail batch preference | `winapp/uploader/thumbnail_batch_preference.py` retries known temporary locks through `config.py`. `qt_settings.py` owns UI delivery and retains the draft until verified. | Shared retry tests and Qt Import restart children |
| Photos detail and playback | `winapp/uploader/qt_photo_inspector.py`, `qt_gallery_playback.py`, and `photos/qt/media.py` own detail UI, slideshow and bounded media reads. Authenticated reads use the shared Linking session. | `winapp/tests/test_qt_backend.py`, `winapp/tests/test_qt_hdr.py` |

| Task | Files |
| --- | --- |
| Admin token management | `app/controllers/upload_automation.php`, `public/assets/gallery-modules/admin-side-panel.js`, handler `cms_admin_upload_automation_token` |
| Upload API | `app/controllers/upload_automation.php`, handler `cms_upload_automation_upload` |
| Token model | `app/services/upload_automation.php`, table `gallery_upload_tokens` |
| Windows companion bootstrap and desktop startup | Stable early-flag entry in `winapp/gallery_watch_upload.pyw`; Qt CLI and application assembly in `winapp/uploader/launcher.py` and `qt_application.py` |
| Compact responsive application header | `winapp/uploader/qt_shell.py` and `winapp/uploader/app_header.py` |
| Durable FIFO capture and head-only consumer contract | `winapp/uploader/watcher/queue.py`, `winapp/uploader/discovery.py`, `winapp/uploader/state_store.py`; `docs/UPLOADER_QUEUE.md` |
| Explicit uncertain-head decisions, retained stop and shared Resume preview | `winapp/uploader/watcher/recovery.py`, `winapp/uploader/watcher/recovery_ui.py`, Qt coordination in `winapp/uploader/qt_capture.py` |
| Terminal Force finish, scoped drain and bounded Exit | Queue terminal persistence in `winapp/uploader/watcher/queue.py`, capture plan in `winapp/uploader/flight_jobs.py`, orchestration in `winapp/uploader/watcher/desktop.py` and `winapp/uploader/qt_capture.py` |
| Cost-specific delegated inventory/upload admission | `app/services/app_linking_rate_limits.php`, `app/controllers/app_linking/upload.php`; existing bounded rate persistence |
| WinApp Photos tree, contextual management and folder cards | `winapp/uploader/qt_photos.py`, `qt_gallery_editor.py`, `qt_folder_shelf.py`, and `winapp/uploader/gallery_folders.py` |
| WinApp optional complete catalogue snapshot and last-gallery restoration | `winapp/uploader/gallery_catalogue_cache.py`, `qt_photos.py`, and `gallery_view_preferences.py` |
| WinApp browser link and startup resume | Transport/session owners in `winapp/uploader/linking/`; Qt management in `photos/qt/link_management.py` and `qt_application.py`; startup resume in `session_resume.py` and `offline_linking.py` |
| App Linking rolling expiry and refresh replay | `app/services/app_linking.php`, `app/services/app_linking_refresh.php`, `app/models/app_linking_refresh.php`, `tests/app_linking_database_test.php` |
| Linked binary media rate limits | `app/controllers/app_linking/media.php`, `app/services/app_linking_rate_limits.php` |
| WinApp local gallery order and synchronized metadata editing | `winapp/uploader/gallery_view_order.py`, `winapp/uploader/gallery_view_preferences.py`, `winapp/uploader/photos/qt/actions.py`; server mutation owner `app/services/app_linking_gallery_edit.php` |
| WinApp Photos, local playback and media cache | Qt media in `winapp/uploader/photos/qt/media.py` and `qt_gallery_playback.py`; viewport retry owner `gallery_thumbnail_retry.py`; typed read failure policy in `linking/core.py`; shared cache owner in `gallery_media_cache.py`. |
| WinApp thumbnail accounting and process RAM | `winapp/uploader/thumbnail_cache_index.py`, `winapp/uploader/process_memory.py`; shared quota via `winapp/uploader/config.py`, Qt UI in `winapp/uploader/qt_photo_source.py` |
| WinApp gallery preload, retained bytes and Admin private-media opt-in | `winapp/uploader/gallery_preload.py`, `winapp/uploader/gallery_media_cache.py`, linked transport/session owners in `winapp/uploader/linking/`; server media owner in `app/services/app_linking_media.php` and ancestry policy in `app/services/gallery_access.php` |
| WinApp window/divider view state and background activity persistence | Window composition in `winapp/uploader/qt_application.py`, persistence in `gallery_view_preferences.py` and `state_store.py`; Photos divider behavior in `winapp/uploader/qt_photos.py` |
| WinApp installed fonts, generated icons and Windows DPI bootstrap | `winapp/uploader/qt_theme.py`, `winapp/uploader/windows_display.py` |
| WinApp Qt component library and surfaces | `winapp/uploader/qt_theme.py` owns Qt buttons, cards, dialogs, sliders and icon variants; `winapp/tests/test_qt_backend.py` verifies consumer behavior. |
| WinApp macOS extended-range photo surface | `winapp/uploader/gallery_hdr_macos.py` |
| Windows watcher installer | `winapp/install.bat`, `winapp/run_gallery_watcher.bat` |
| Updater documentation/type contracts | `winapp/tests/test_self_update_source_contracts.py` |

## Telemetry and Observability

| Task | Files |
| --- | --- |
| Public event ingestion | `app/controllers/telemetry.php`, handler `cms_telemetry_ingest`, with commit-confirmed browser batches in `app/services/telemetry.php` and `app/models/telemetry.php` |
| Admin telemetry dashboard | `app/controllers/admin_telemetry.php` |
| Telemetry recording | `app/services/telemetry.php` |
| Privacy bucketing/hashing | `app/services/telemetry_privacy.php` |
| Telemetry settings snapshot and validated writes | `app/services/telemetry_settings.php` |
| Rollups, refresh signature and purge | `app/services/telemetry_rollup.php`, `app/models/telemetry_maintenance.php` and `app/models/telemetry.php` |
| Lightweight and detailed SQL observation | `app/services/database_observer.php` |
| Telemetry storage/cardinality/query-plan/rollup-consistency diagnostics | `app/models/telemetry.php`, `app/services/telemetry.php`, standalone export in `app/controllers/admin_telemetry.php` / `app/views/admin_telemetry.php` |
| Browser scripts | `public/assets/telemetry.js`, `public/assets/usage.js` |
| Tables | `telemetry_settings`, `telemetry_sessions`, `telemetry_events`, `telemetry_hourly_metrics`, `telemetry_daily_metrics`, `telemetry_db_query_metrics`, `telemetry_job_runs` |

## Logs

| Task | Files |
| --- | --- |
| Write structured admin events | `app/services/logs.php` |
| Aggregate operational incidents and coordinate live recovery probes | `app/services/log_incidents.php`, private fixed slots under `cache/.admin-log-incidents/` |
| Display logs | `app/controllers/admin_logs.php` |
| Update log status | `app/controllers/admin_logs.php`, handler `cms_admin_log_update` |
| Export logs | `app/controllers/admin_logs.php` serves the export job API, diagnostic TXT and small ZIP. `app/services/admin_log_export_jobs.php` and `app/models/admin_log_export_jobs.php` own resumable TXT and segmented CSV/JSON ZIP jobs. The Admin Logs browser module drives the same worker used by scheduled maintenance. |
| Archive and reconcile older live logs | `app/services/admin_log_archives.php`, `app/services/admin_log_archive_scheduler.php`, and the service and model `admin_log_archive_jobs.php` own the maintenance lease, segmented checkpoints, verification, and exact row cleanup. |
| Recover orphan files and expire completed archives | `app/services/admin_log_archive_orphans.php`, `app/services/admin_log_archive_retention.php`, and `app/services/admin_log_archive_segment_retention.php` own bounded scans, retention policy, and deletion receipts. |
| Admin archive policy, progress, and protected downloads | `app/controllers/admin_logs.php`, `app/views/admin_log_archive_policy.php`, and `app/views/admin_logs.php`. See [Admin log archive recovery](docs/ADMIN_LOG_ARCHIVE_RECOVERY.md). |
| Archive protection | `data/admin-log-archives/.htaccess` |
| Table | `admin_logs` |

## Maintenance Center

| Task | Files |
| --- | --- |
| Persisted maintenance jobs and central mutation claim | `app/models/maintenance_center.php`, `database/migrations/202609200004_maintenance_center.php` |
| Task registry and dependency/state-machine policy | `app/services/maintenance_center/registry.php` |
| Per-task/phase selective runtime dependency mapping and injected loader | `app/services/maintenance_center.php`, `app/controllers/admin_maintenance_center.php`, `scripts/runtime_dynamic_dependencies.php` |
| Read-only plan analysis and stale-plan revision capture | `app/services/maintenance_center/analysis.php` |
| Bounded execution, resume/cancel, one-table physical DB steps, verification/reporting | `app/services/maintenance_center/execution.php` |
| Admin/dashboard status view-models and bounded lifecycle logging | `app/services/maintenance_center/status.php` |
| Admin HTTP/CSRF/JSON endpoints | `app/controllers/admin_maintenance_center.php` |
| Dedicated Admin page | `app/views/admin_maintenance_center.php` |
| Dashboard entry | `app/controllers/admin_dashboard.php`, `app/views/admin_dashboard_sections.php` |
| Admin navigation | `app/views/admin_chrome.php` |
| Browser step orchestration and progress | `public/assets/gallery-modules/admin-maintenance-center.js` |
| Maintenance Center styling | `public/assets/styles/admin-maintenance-center.css` |
| Existing subsystem adapters | `app/services/telemetry_rollup.php`, `app/services/admin_log_archives.php`, `app/services/site_maintenance.php`, `app/services/database_maintenance.php` |
| Focused source/pure-policy regression | `tests/maintenance_center_test.php` |

The Maintenance Center is core Admin functionality. Existing optional
capabilities are respected at analysis and execution time rather than being
re-enabled by the orchestrator. Specialized maintenance pages remain available
for diagnostics and targeted operations.

## Updates and GitHub Integration

| Task | Files | Notes |
| --- | --- | --- |
| GitHub API helper/cache | `app/services/github.php` | Shared GitHub metadata/content transport, conditional validators, enforced primary/secondary backoff. |
| Update status/service router | `app/services/updates.php`, `app/services/updates_status.php`, `app/services/updates_remote.php` | Bounded release discovery and updater service composition. |
| Resumable update state machine | `app/services/updates_jobs.php` (parts in `app/services/updates_jobs/`) | Durable jobs, bounded download/archive/extract/verify/stage/backup checkpoints, Range/If-Range resume, worker locks, pre-activation cancellation, changed-file activation, migration continuation, rollback and cleanup. |
| Failed updater recovery | Existing `updates_jobs/{errors,lifecycle,activation,download,state}.php` owners, `app/early_runtime.php`, `app/models/schema_inspection.php` | Bounded retries/timeout, runtime isolation, independently identified verified file rollback for all launch modes, immutable commits, failure exclusions, preserved evidence and clear DB-safety refusal. |
| Update install/background entry points | `app/services/updates_request.php`, `app/services/updates_install.php`, `scripts/application_update.php` | Validated 300/900/1800/3600-second saved interval (default 300), GET/HEAD/CLI parity, shared nonblocking discovery lock and bounded active-job continuation; metadata/package work stay separate. |
| Admin update UI | `app/controllers/updates.php`, `public/assets/gallery-modules/admin-update-jobs.js` | Authenticated CSRF-protected start/continue/retry/cancel/rollback controls with delegated in-panel progress refresh, passive completion release-summary refresh/retry and non-JavaScript POST fallback. |
| Visitor-started automatic continuation | `app/bootstrap/maintenance.php`, `app/services/updates_background.php`, `app/services/updates_job_lookup.php`, `app/controllers/site_maintenance.php` | One admitted visit hands stable installation to sequential authenticated HTTP slices; hashed single-use tickets, nonblocking chain/worker locks, lease recovery and no browser polling. See `docs/AUTOUPDATE.md`. |
| Patch notes | `PATCH_NOTES.md` | Release-note source, not modified as part of updater hardening. |
| Release metadata | `release-metadata.json` | Version/channel metadata consumed during discovery. |
| Updater safety regression tests | `tests/updater_safety_model_test.php`, `tests/updater_resumable_state_machine_test.php` | State, interruption, locking, package, rollback, migration, synchronized Status/Advanced progress UI, deterministic non-retryable manifest failures, and redaction contracts. |
| Recovery integration | `tests/updater_recovery_test.php`, `tests/fixtures/updater_recovery_migration.php` | Real isolated job/lock/activation/migration owners, interrupted linking and DDL, newer discovery, malformed package/backup/DB refusal and finite replay. |

## Language and Translations

| Task | Files |
| --- | --- |
| Language bootstrap, discovery, fallback, diagnostics | `app/services/translations.php` |
| Canonical English JSON pack | `app/lang/en.json` |
| Complete maintained JSON packs | `app/lang/en.json`, `app/lang/cs.json`, `app/lang/de.json`, `app/lang/sv.json` |
| Dormant future-language skeletons | `app/lang/no.json`, `app/lang/is.json`, `app/lang/da.json`, `app/lang/fr.json`, `app/lang/it.json`, `app/lang/es.json` |
| PHP compatibility fallbacks | `app/lang/en.php`, `app/lang/cs.php`, `app/lang/de.php`, `app/lang/sv.php` |
| Admin/public default language selectors and pack editor | `app/controllers/admin_theme.php` |
| Reusable viewer-language settings panel | `app/views/admin_language_settings.php`, reused by `app/controllers/admin_theme_language.php` and `app/views/admin_settings.php` |
| Public language and viewer-selector centralized settings/search | `app/services/admin_settings_registry.php`, `app/controllers/admin_settings.php` |
| Per-viewer public flag/native-name selector and override policy | `app/services/translations.php`, `app/views/layout.php`, `public/assets/styles/public.css`, `public/assets/flags/*.svg` |
| Bundled flag artwork license | `public/assets/flags/LICENSE.flag-icons.md` |
| Browser translation payload | `app/views/layout.php`, `app/controllers/theme_assets.php` |
| Catalog and viewer-preference regression coverage | `tests/translation_catalog_consistency_test.php`, `tests/public_language_preference_test.php` |

English is the canonical default and fallback. English, Czech, German, and
Swedish are the only selectable languages and their JSON catalogs remain
key-for-key complete. Public visitors can override the site default from the
shared header and reset to the site default; the preference is local to their
browser. Dormant future-language skeletons may contain validated subsets of
English keys, but file discovery alone does not make them selectable.

| Multilingual content model | `app/services/content_localization.php`, `database/migrations/202608150001_multilingual_content.php` |
| Multilingual Admin editor | `app/views/admin_gallery_forms.php`, `app/controllers/admin_galleries_edit_actions.php`, `app/controllers/admin_public_inline.php`, `public/assets/styles/side-panel.css` |
| Localized public rendering/search | `app/controllers/public_gallery_page.php`, `app/controllers/public_search.php`, `app/controllers/gallery_lightbox.php`, `app/models/public_search_progressive.php`, `app/services/public_search.php`, `app/services/public_search_progressive.php`, `app/views/public_search.php`, `app/views/seo.php` |
| Optional translation drafts | `app/services/openai_text_assist.php`, `public/assets/gallery-modules/admin-openai-text-assist.js` |
| Multilingual tests | `tests/content_localization_model_test.php`, `tests/admin_content_localization_test.php`, `tests/public_content_localization_test.php` |

## Database and Migrations

| Task | Files |
| --- | --- |
| DB connection | `app/database.php` |
| Migration runner | `app/migrations.php` |
| Schema helpers | `app/services/database_helpers.php` |
| Three-state schema inspection | `app/services/schema_inspection.php`, `tests/schema_inspection_model_test.php` for structured table/column/index and column-definition results, production metadata-query definitions, request cache/reset, safe diagnostics, aggregate feature state, registration contract, and isolated available/missing/unknown coverage. `app/migrations.php` is the cache-invalidation boundary after schema DDL and repair callbacks. |
| Security/public policy conversion | `app/services/gallery_access.php`, `app/bootstrap/dispatch.php`, `app/controllers/http_helpers.php`, `app/services/public_paths.php`, `app/services/favorite_galleries.php`, `app/services/gallery_sidecars.php`, `app/controllers/public_gallery_controls.php` for gallery access, visibility vocabulary, NSFW, share-token, sitemap/listing/sidecar, media/metadata, and protected-download fail-closed policy. `tests/gallery_access_schema_policy_test.php`, `tests/support/security_schema_policy_dispatch_fixture.php`, `tests/nsfw_schema_policy_test.php`, and `tests/service_unavailable_response_test.php` cover current/legacy/partial/unknown states, handler preflight, response formats, and redaction. |
| Authentication schema conversion | `app/services/auth_persistence.php`, `app/services/google_auth.php`, `app/controllers/admin_auth.php`, `app/security.php` for persistent login, `users.email`, password reset, external identity links, account editing, and safe session continuity. `tests/auth_schema_policy_test.php` covers available/missing/unknown policy, query caching, disabled persistent login, and bounded logs. |
| Security System Health | `app/services/admin_dashboard.php`, `app/views/admin_dashboard.php`, `app/views/admin_dashboard_sections.php`, `app/controllers/admin_diagnostics.php` for `gallery_access`, `gallery_visibility`, `gallery_share_token`, `nsfw_guard`, `auth_persistent_login`, `auth_password_reset`, and `auth_external_identity`. `tests/security_schema_system_health_test.php` and `tests/admin_nsfw_system_health_test.php` protect the four-state bounded model and Runtime Diagnostics integration. |
| Mutation schema policy | `app/services/mutation_schema_policy.php` defines the Phase 10 capability registry, fail-closed assertions, optional-dependency compatibility checks, narrow credential-revocation capabilities, bounded `database.mutation_schema_refused` diagnostics, and the shared `MutationSchemaUnavailableException`. `tests/mutation_schema_policy_test.php` protects state semantics, request-cache budgets, preflight ordering, health registration, updater package requirements, and removal of legacy boolean probes from converted mutation paths. |
| Gallery destructive mutations | `app/services/gallery_mutations.php`, `app/services/picture_manager.php` preflight gallery/image ownership, path, hash, ordering, tag-propagation, and dependency cleanup before deletion, move, or copy. Confirmed absent optional dependency tables/columns may be skipped; unknown dependencies stop the mutation. |
| Duplicate Photo Detector ledger schema | `app/services/duplicate_photo_ledger.php`, `app/controllers/admin_duplicate_photos.php` distinguish missing ledger migration from unknown inspection state and refuse per-admin ignore/reset writes on unknown schema. |
| Upload ingestion schema | `app/services/uploads.php`, `app/services/browser_uploads.php` (parts in `app/services/browser_uploads/`) require current gallery/image registration schema plus conclusive thumbnail write-shape inspection before source files are moved or prepared ZIP entries are written into a gallery. |
| Upload automation schema | `app/services/upload_automation.php`, `app/controllers/upload_automation.php` require the complete `gallery_upload_tokens` shape for issuance/authentication/usage and a smaller verified revocation shape for disabling an existing API key. |
| Gallery migration schema | `app/services/gallery_migration.php` and its part files preflight target gallery/image schema, optional imported metadata columns, thumbnail write compatibility, recursive child-tree creation, bounded ZIP-package installation, and job completion so an inspection outage pauses the resumable job before target mutation. |
| Mobile WebDAV schema | `app/services/mobile_webdav.php`, `app/controllers/mobile_webdav.php` separate full credential/authentication readiness from narrow credential deletion and verify upload-ingestion schema before PUT storage crosses into a gallery. |
| Thumbnail mutation schema | `app/services/thumbnail_metadata.php`, `app/services/thumbnail_generation.php`, `app/services/thumbnail_maintenance.php` preserve confirmed table-absent file-only compatibility while refusing unknown metadata/write-shape state before generation, variant deletion, repair, or bulk derivative deletion. |
| Database maintenance mutation schema | `app/services/database_maintenance.php` requires conclusive `schema_migrations` inspection before cleanup/repair. Confirmed absence may enter the migration bootstrap path; unknown state refuses mutation. |
| Update activation schema | `app/services/updates_install.php`, `app/services/updates_filesystem.php` allow staging/download first, then require conclusive schema inspection immediately before active-file copy. Update snapshots must contain `schema_inspection.php` and `mutation_schema_policy.php`. |
| Mutation System Health | `app/services/admin_dashboard.php`, `app/views/admin_dashboard.php`, `app/views/admin_dashboard_sections.php`, `app/controllers/admin_diagnostics.php` register and render the ten Phase 10 mutation capabilities through the same bounded Admin-health model used by Phase 9. Missing and unknown states raise the Maintenance/System Health Action signal. |
| Presentation/reporting schema policy | `app/services/presentation_schema_policy.php` defines the fifteen Phase 11 capability resolvers, safe read degradation, write/known assertions, bounded `database.presentation_schema_degraded` logging, affected-object normalization, and the `PresentationSchemaUnavailableException` boundary. |
| GPS and flight-map presentation | `app/services/exif.php`, `app/services/flight_maps.php`, `app/services/gallery_metadata_organizer.php`, `app/controllers/admin_dashboard.php`, `app/controllers/admin_galleries_edit_actions.php` use structured GPS/EXIF, narrow capture-date organizer readiness, nullable override, route-map, and local navdata capabilities. |
| Voting and Picture Game | `app/services/picture_game.php`, `app/services/gallery_sidecars.php`, `app/controllers/votes.php`, `app/controllers/picture_game.php`, `app/controllers/admin_galleries_bulk.php` separate optional rendering from writes that record votes, displayed pairs, gallery feature state, and voting-enabled gallery creation/import. |
| Lightbox presentation override | `app/services/gallery_lightbox_mode.php`, `app/services/gallery_sidecars.php`, `app/services/gallery_metadata_organizer.php`, `app/controllers/admin_galleries_edit_actions.php` verify the override column and supported stored vocabulary before explicit or inherited persistence while safe reads may fall back to the global/default mode. |
| OpenAI and local AI presentation schema | `app/services/openai_text_assist.php`, `app/services/ai_image_analysis.php`, `app/controllers/upload_automation.php` distinguish core OpenAI settings, optional image input, and AI metadata/queue storage; worker schema failures use bounded responses instead of raw exceptions. |
| SimBrief and navigation integration | `app/services/simbrief_descriptions.php`, `app/services/navigation_data.php` keep remote/session behavior independent from optional persistent route/account/cache storage while refusing unknown account persistence and using a narrow verified disconnect capability. |
| Telemetry presentation/reporting | `app/services/telemetry.php`, `app/services/telemetry_settings.php`, `app/services/telemetry_rollup.php`, `app/controllers/admin_telemetry.php` distinguish safe read omission, verified settings writes, complete report shape, and maintenance refusal on unknown schema. |
| Complete Admin Gallery Report | `app/services/admin_gallery_report.php` and its part files in `app/services/admin_gallery_report/` use structured named-object inspection for known optional sections, retains a justified dynamic `information_schema.TABLES` inventory query, and suppresses raw database exception text. |
| Presentation System Health | `app/services/admin_dashboard.php`, `app/views/admin_dashboard_sections.php`, `app/controllers/admin_diagnostics.php` expose the same fifteen lazy Phase 11 capability resolvers as `available`, `missing`, `unknown`, or feature-flag `disabled`. |
| Migration files | `database/migrations/*.php` |
| Schema documentation | `DATABASE.md` |

`app/services/database_helpers.php` continues to expose compatibility boolean
table and column checks for narrow legacy/read callers, but those helpers are
not
policy evidence when confirmed absence must be distinguished from inspection
failure. `app/services/schema_inspection.php` provides the audited `available`,
`missing`, and `unknown` API, request-local cache, safe diagnostics, feature
aggregation, trusted column-definition token inspection, and column-nullability
inspection. `app/migrations.php` invalidates the request cache after
schema-changing statements and successful repair callbacks so a single migration
process can inspect, modify, and re-inspect safely.

Phase 10 mutation callers use `app/services/mutation_schema_policy.php` instead
of the legacy boolean schema helpers. Every converted destructive or ingestion
workflow has a named aggregate status and performs its conclusive preflight
before
the first irreversible target mutation. Confirmed absence may select only a
documented compatibility or migration-bootstrap path. Unknown metadata state is
never treated as absence. `admin_mutation_schema_health_statuses()` exposes
those
same ten capabilities to System Health and Runtime Diagnostics.

For gallery access, do not treat feature-level `missing` as legacy by itself.
`gallery_access_schema_is_confirmed_legacy()` requires all five access columns
to
be confirmed absent; partial migration and unknown state fail closed. For
authentication, distinguish optional durable conveniences from the primary PHP
session: confirmed missing remember-token storage preserves session login, while
unknown storage never authorizes token issue/use. Share-token revocation is the
security-tightening exception and may clear the verified validating hash even
when the optional encrypted display-token column is unavailable.

Phase 11 optional presentation/reporting callers use
`app/services/presentation_schema_policy.php`. The policy registry owns named
status aggregates for GPS/EXIF maps, nullable GPS overrides, flight maps and
local
navdata, voting, Picture Game, lightbox overrides, OpenAI text/image-input
settings, local AI image-analysis storage, SimBrief route-map persistence,
navigation cache/account storage, telemetry reporting, and the Complete Admin
Gallery Report. Read-only presentation wrappers may omit a feature when doing so
is
safe; state-changing callers use explicit write/known assertions instead of the
boolean wrapper.

`presentation_schema_health_definitions()` is intentionally lazy. It stores
feature resolvers plus feature-flag identifiers.
`admin_presentation_schema_health_statuses()` resolves only enabled
capabilities,
so a disabled optional feature reports `disabled` without metadata queries. The
resolved objects reuse the same request cache as all other schema policy. The
Complete Admin Gallery Report is the one intentional direct-schema-query
exception:
`admin_gallery_report_exact_database_table_counts()` queries
`information_schema.TABLES` because it must enumerate every current base table
dynamically, not test one known table identity.

## Deployment and Tooling

Title completion follows `app/controllers/admin_gallery_title_completion.php` ->
`app/services/gallery_picker.php` -> `app/models/galleries.php`. The create-form
view model in `app/controllers/admin_gallery_form_models.php` provides an empty
candidate list and an authenticated endpoint URL; the browser owner is
`public/assets/gallery-modules/admin-gallery-title-completion.js`.
See `docs/TITLE_COMPLETION.md` for budgets and normalization.

Short presentation links use `app/models/galleries.php` for immutable
`presentation_links` SQL, `app/services/gallery_lightbox_mode.php` for canonical
version-one snapshots, gallery-scoped SHA-256 fingerprints and collision retries,
and `app/services/presentation_schema_policy.php` for three-state readiness.
Public/Smart controllers authorize before settings creation/resolution;
`http_helpers.php` owns root identity discovery, normal Smart dispatch,
CSRF POST/JSON and metadata preparation. The existing shared
`public_gallery_lightbox.php` view escapes the serialized snapshot. The Core
bootstrap loads the canonical dispatcher before controllers; the root helper's
deferred call reuses that security boundary without expanding feature plans.
The security JSON detector's guarded Admin adapter remains optional: public
sharing uses its existing local detector without loading Admin mutation helpers.
`app/bootstrap/routing.php` recognizes the application-root short path;
`app/helpers_public_urls.php` emits clean/query destinations.
`gallery-media-panels.js` suppresses superseded generation results and copies
only the registered URL. `gallery-presentation.js` and `lightbox-deferred.js`
reuse the existing viewer for compact and legacy launches.
`gallery_paths.php` reserves presentation-like URL slug bases; editor, Smart,
public-path generation and import/migration callers retain displayed titles.

The shared lightbox uses `lightbox.js` for guarded presentation. Manual
fullscreen can present the first ready authorized representation and upgrade
the same photo. Slideshow requires the prepared original and keeps loading
visuals hidden in `public/assets/styles/lightbox.css`.
`lightbox-navigation-lifecycle.js` owns the latest target.
`lightbox-resource-lifecycle.js` owns source selection, shared decodes and memory.
`lightbox-preload-lifecycle.js` rebases directional nearby work and reserves
capacity for previews. `lightbox-transition-policy.js` owns the manual transition
control and motion selection. See `docs/BROWSER_LIFECYCLE.md` for commit and
teardown ownership.

The lightbox development dashboard in
`public/assets/gallery-modules/lightbox-dev-dashboard.js` consumes bounded
read-only snapshots from `lightbox.js`. `public/assets/styles/lightbox.css` owns
layout, `app/lang/{en,cs,de,sv}.json` owns labels, and `app/views/layout.php`
includes it in the asset revision. Existing Admin DEV policy owns availability.

| Task | Files |
| --- | --- |
| Portable production folder/ZIP builder | `scripts/package_production.php` |
| Exact package membership and updater ownership | `app/release_file_policy.php`, `scripts/release_files.php` |
| Current and authenticated historical CI owners | `.github/scripts/ci-owner-contract.mjs`, `.github/scripts/develop-integration.mjs`, `.github/scripts/release-promotion.mjs`, `.github/scripts/release-reconciliation.mjs` |
| Central source audit and registry | `scripts/audit.php`, `scripts/audit_lib.php`, `scripts/audit_registry.php`, `scripts/audit_php_registry.php`, `scripts/audit_process.php`, `scripts/audit_source_evidence.php`, `tests/audit_runner_test.php`, `tests/agent_authoring_examples_test.php`<br>Owns source-only feedback, immutable comparison/dirty evidence, complete failed-source findings, checked authoring examples, curated quick and complete PHP suites, bounded workers and exclusive barriers, child/process-tree cleanup, Node/Python coverage, contracts, syntax, release checks and compact reports. |
| Include-phase and route performance probes | `scripts/audit_performance.php`, `scripts/audit_performance_registry.php`, `scripts/audit_runtime_probe.php`, `scripts/audit_route_probe_registry.php`, `scripts/audit_route_probe.php`, `scripts/audit_route_performance.php`<br>Checks early-runtime/bootstrap include counts and memory before `cms_run()`, then measures nine registered route lifecycles against an owned disposable workflow fixture when available; records wall time observationally. |
| Required browser fixtures | `.github/workflows/gallery-workflows.yml`, `scripts/audit_process.php`, `tests/support/headless_browser_fixture.mjs`<br>Owns required Chromium CI status and selected loopback fixtures with private DevTools result polling, browser shutdown and profile cleanup. |
| Release preparation and consistency | `RELEASE.md`, `scripts/prepare_release.php`, `scripts/check_release.php`, `scripts/release_lib.php`, `tests/release_tooling_test.php`<br>Owns registered current-version markers, release metadata scaffolding, read-only cross-artifact consistency, and the release workflow contract. Release consistency is included in the central `release` audit profile. |
| Hosted release-note evidence | `.github/scripts/patch_notes_ai.php`, `.github/workflows/release-qualification.yml`, `tests/patch_notes_ai_evidence_test.php`<br>Owns complete previous-tag-to-HEAD text diffs, file-backed stdout/diagnostics, 30-second Git deadlines, the two-minute evidence step, and validated editorial notes. Large diffs are retained in full; metadata/diagnostic overflow fails explicitly. |
| PHP regression compatibility entrypoint | `tests/run.php`, `tests/*_test.php`<br>Historical `php tests/run.php` delegates to the central audit runner's `php-regression` suite. |
| Standalone JavaScript model tests | `tests/*_test.mjs` |
| Manual migration CLI | `scripts/migrate.php` |
| CLI and internal HTTP boundaries | `scripts/cli_guard.php`, internal-tree `.htaccess` files, `app/services/update_server_policy_reconciliation.php`; classification and server requirements in `docs/HTTP_ENTRYPOINTS.md`. |
| Admin creation | `scripts/create_admin.php` |
| Manifest generation | `scripts/generate_manifest.php` |
| Positive production membership | `app/production-files.json`, `app/release_file_policy.php`, `scripts/generate_production_files.php`, `scripts/release_files.php`; `docs/PRODUCTION_FILES.md` describes packaging/updater ownership. |
| Recovery evidence and synthetic drill | `scripts/recovery.php`, `scripts/recovery/`, `tests/recovery_assurance_test.php`; read-only inventory/isolated-file checks, not automatic production restore. |
| Disposable full-stack workflows | `scripts/gallery_workflow_run.php`, `scripts/gallery_workflow_mysql.php`, `scripts/gallery_workflow_ci.php`, `tests/support/gallery_workflow_*`, `.github/workflows/gallery-workflows.yml`; owned fixture provisioning around the central full or release audit. |
| Artifact-bound release evidence | `scripts/release_qualification.php`, `scripts/release_qualification_lib.php`, `scripts/release_qualification/`, `tests/release_qualification_test.php`; source/PDF identity, explicit reviews, release-report binding, and bounded previews. |
| Title-completion measurements | `scripts/benchmark_title_completion.php`, `scripts/benchmark_title_completion_browser.mjs`, `docs/TITLE_COMPLETION.md`; synthetic response and matcher benchmarks with explicit limits. |
| Telemetry maintenance CLI | `scripts/telemetry_maintenance.php` |
| Site maintenance CLI | `scripts/site_maintenance.php` |

## Test Files

`tests/` is the authoritative tracked regression tree. Production packages
exclude it. The portable PHP builder has no FTP, interactive, media or
source-review mode; source archives remain a separate Git distribution surface.

| Test | Purpose |
| --- | --- |
| `tests/presentation_schema_policy_test.php` | Final Phase 11 optional presentation/reporting state policy, lazy health registry, query-budget, redaction, write-boundary, source-audit, and diagnostics contracts. |
| `tests/admin_log_severity_filter_test.php` | Log filtering behavior. |
| `tests/admin_log_scaling_test.php` | Indexed grouped browsing, bounded exports, and retention contracts. |
| `tests/admin_log_archive_maintenance_test.php`, `tests/admin_log_archive_orphans_test.php`, `tests/admin_log_archive_pipeline_test.php`, `tests/admin_log_archive_retention_test.php` | Protected archives, owned workspace recovery and budgets, orphan cleanup, exact row deletion, and independent retention. |
| `tests/admin_log_archive_scheduler_database_test.php`, `tests/admin_log_export_job_load_test.php` | Complete historical backlog recovery through the real scheduler and complete TXT export using separate 200,000-row disposable database fixtures. |
| `tests/admin_log_archive_crash_recovery_test.php` | Actual process loss after archive publication and between SQL commit and the cleanup receipt, followed by scheduler recovery and idempotent replay. |
| `tests/gallery_branding_model_test.php` | Gallery branding model. |
| `tests/gallery_dates_model_test.php` | Gallery date range normalization and renderer behavior. |
| `tests/duplicate_photo_detector_test.php` | Duplicate checksum/EXIF matching, pair expansion and ledger filtering, selected-gallery branch/global scope, deterministic ordering, linked-context rendering, delete/ledger scope validation, detector-job pruning, and AJAX side-panel integration contracts. |
| `tests/duplicate_photo_ledger_test.php` | Canonical pair keys, pair/gallery suppression semantics, parent/child gallery independence, migration foreign keys, parameterized ledger persistence, and protection against image/gallery mutations. |
| `tests/gallery_migration_model_test.php` | Migration model behavior. |
| `tests/gallery_visibility_model_test.php` | Gallery visibility compatibility. |
| `tests/openai_text_assist_model_test.php` | OpenAI settings/model behavior. |
| `tests/simbrief_description_model_test.php` | SimBrief description model behavior. |
| `tests/upload_automation_sim_camera_metadata_test.php` | Upload automation camera metadata behavior. |
| `tests/url_rewrite_settings_test.php` | URL rewrite settings behavior. |
| `tests/migration_consistency_test.php` | Migration definitions, preflight validation, and obsolete-version compatibility. |
| `tests/migration_legacy_runner_compatibility_test.php` | Compatibility with the former SQL-only migration runner. |
| `tests/updater_safety_model_test.php` | Required update files, staged-update assumptions, and cleanup safety. |
| `tests/public_thumbnail_rendering_model_test.php` | Renderer normalization, persistence dispatch, and responsive/progressive loading policies. |
| `tests/public_thumbnail_markup_test.php` | Responsive/progressive server markup, bounds, missing variants, warm-up/media fallback, intrinsic dimensions, and NSFW gate ordering. |
| `tests/progressive_thumbnail_renderer_test.mjs` | Browser-independent candidate parsing/selection, DPR calculation, queue deduplication, priority, and concurrency bounds. |

## Common Change Recipes

### Add an admin setting

1. Identify the existing canonical service normalizer/setter and whether the
   setting is global, per-gallery, sensitive, file-backed or destructive.
2. Add or update the specialized page first.
3. Register the global setting in `app/services/admin_settings_registry.php` as
   summary-only, with a stable ID and specialized route.
4. Enable `central_editable` only when central save can delegate to the exact
   same service boundary and preserve all feature/schema guards and side
   effects.
5. Add English, Czech, German, and Swedish PHP/JSON translation keys,
   navigation/rendering tests, and update `docs/ADMIN_SETTINGS_INVENTORY.md`.


### Add a database column

1. Create a new migration file with the next timestamp prefix.
2. Use `ALTER TABLE ... ADD COLUMN ...` and indexes where needed.
3. Add compatibility checks through `db_column_exists()` only if the code may
   run before migrations complete.
4. Do not edit historical migrations.
5. Update `DATABASE.md`.

### Add a public JSON endpoint

1. Add the canonical route and security boundary in
   `app/bootstrap/dispatch.php`; update the reviewed dependency/root inputs and
   regenerate `app/runtime/modules.php`.
2. Add controller handler under `app/controllers/`.
3. Put reusable orchestration and validation in `app/services/`, and
   SQL/persistence in the existing domain owner under `app/models/`.
4. Return a stable JSON shape.
5. Check visibility and access before exposing records.

### Add image metadata

1. Add DB migration if persistent fields are required.
2. Add scan or generation logic in a service.
3. Add admin rendering in image edit or relevant panel.
4. Add public search integration through the MVC search boundary: SQL/data
   access in `app/models/public_search*`, ranking/orchestration in
   `app/services/public_search*`, HTTP handling in
   `app/controllers/public_search.php`, and markup in
   `app/views/public_search.php`.
5. Avoid modifying original source files unless explicitly required.

### Add theme UI

1. Update `app/controllers/admin_theme.php`.
2. Add service helpers in `app/services/theme.php`.
3. Apply CSS through dynamic variables or `public/assets/styles.css`.
4. Use asset routes for uploaded theme images.
5. Update `ARCHITECTURE.md` if a new theme concept is introduced.

### Smart Galleries

- `database/migrations/202608140001_smart_galleries.php`: definition storage,
  ratings, and focused indexes.
- `database/migrations/202608140003_smart_gallery_multiple_placements.php`:
  many-to-many physical-parent attachment junction.
- `database/migrations/202608170002_smart_gallery_attachment_ordering.php`:
  per-parent top/bottom placement plus deterministic attachment ordering.
- `app/services/smart_galleries.php`: schema capability, rule
  validation, request-cached mixed relationship graph, cycle
  validation, attachment persistence, access intersection, pagination queries,
  search conversion, and rating writer.
- `smart_gallery_read_public_page()` in the same service owns the synchronous
  public summary, count proof and photo window. It projects one authorized
  semantic scope into the full source summary and the selected photo source.
- `app/models/smart_galleries.php`: rule-to-SQL compiler, model-owned
  compiled predicate, grouped source counts, count fallback and ordered page
  reads. [Read scope and measurement](docs/performance/smart-count-scope.md)
- `app/controllers/smart_galleries.php`: Admin management/preview, per-parent
  attachment editing, public admission, request parameters and view models.
- `app/controllers/public_gallery_page.php`: physical-gallery boundary that
  renders top Smart Gallery attachments, normal gallery content, then bottom
  attachments.
- `public/assets/gallery-modules/admin-smart-galleries.js`: nested visual rule
  editor.
- `tests/smart_gallery_rules_test.php`: validation, nesting, version, injection,
  and compiler contracts.
- `tests/smart_gallery_cycle_placement_test.php`: mixed-cycle bounds, placement
  defaults/order, hierarchy preflight, side-panel/no-JavaScript, and translation
  contracts.

## Phase 1.0 Viewer Account HTTP Boundary

| File | Phase 1.0 responsibility |
|---|---|
| `app/controllers/viewer_accounts.php` | Thin viewer HTTP orchestration: Admin viewer-account management plus invitation create/list/revoke, invitation acceptance, scanner-safe verification, viewer login/logout, remember-me issuance, forgotten-password/reset, first-login password replacement, minimal account page, generic failure responses, and explicit no-store classification. |
| `app/services/viewer_http.php` | Dedicated viewer remember-cookie encoding/parsing/emission/clearing and fail-closed restore/rotation bridge. When the feature is disabled it clears local viewer-only authority so public requests return to the historical anonymous cache path. Never touches Admin identity. |
| `app/services/viewer_registration.php` | Adds scanner-safe invitation inspection, bounded Admin invitation operational listing, and conservative pre-issue account-capacity preflight while retaining existing transactional activation semantics. |
| `app/bootstrap/routing.php` | Maps optional clean `/viewer/...` paths to the existing page identifiers. Query-string routing remains compatible. |
| `app/bootstrap/dispatch.php` | Registers the seven Phase 1.0 viewer routes plus `admin_viewer_invitations`. Phase 1.0 itself adds no signup/content-management route; later Phase 1.1 adds the isolated favourites routes below. |
| `app/bootstrap/request.php` | Attempts viewer remember restoration before security-header/cache classification. |
| `app/security.php` | Treats viewer remember bearer presence as sensitive state so it cannot enter anonymous shared/public caching. |
| `app/services/seo_request_guard.php` | Central public query-string allowlist and sampled rejection guard. Dedicated `viewer_*` bearer/pre-auth routes remain exempt; Stage 7 progressive source routes explicitly allow `mr`/`s`; sampled rejection events redact all query-string values from `request_uri` so capability/share/access tokens are not copied into Admin logs. Route controllers remain responsible for strict bearer validation. |
| `app/views/layout.php` | Adds the unobtrusive public `Login` or `Account` entry only when viewer accounts are enabled and suppresses the Admin-login return parameter on secret-bearing `viewer_*` routes. |
| `app/views/admin_chrome.php` | Adds `Viewer accounts` to the existing Admin Account menu and hides it when the master `viewer_accounts` feature wrapper is disabled; the historical route identifier remains compatible. |
| `app/lang/{en,cs,de,sv}.json` | Maintained translations for the Phase 1.0 viewer and invitation UI/email text. |
| `tests/viewer_http_phase10_test.php` | Focused static trust-boundary regression coverage for routes, CSRF, scanner-safe GETs, mail authorization ordering, identity separation, remember semantics, no-store, feature switches, and scope exclusions. |

The existing `app/services/viewer_accounts.php`, `viewer_tokens.php`,
`viewer_authentication.php`, `viewer_mail.php`, `viewer_lifecycle.php`, and
related Phase 0 services remain the authoritative security/state-transition
layer. Do not copy their SQL or token rules into future controllers.

## Phase 1.1 Viewer Favourites

| File | Phase 1.1 responsibility |
|---|---|
| `app/services/viewer_favourites.php` | Existing-table favourite state lookup, per-account quota enforcement under owner-row locking, active/security-version account checks, and source-authorization-before-write. Public decoration lookup fails closed to an empty state map on optional viewer-storage failure. |
| `app/controllers/viewer_favourites.php` | POST-only viewer-CSRF add/remove endpoint, private no-store favourites page, server-rendered card/lightbox forms, and read-time canonical source-authorization rechecks. Contains no gallery-authorization or account-authentication SQL. |
| `app/controllers/public_gallery_page.php` | Batch-decorates already-authorized physical-gallery cards for the current viewer and renders the small favourite control only when viewer storage is available. |
| `app/controllers/smart_galleries.php` | Applies the same favourite decoration to interactive Smart Gallery cards and authorized Smart Gallery lazy-lightbox metadata. Admin preview rendering remains non-personalized. |
| `app/controllers/gallery_lightbox.php` | Adds optional current-viewer favourite state to already-authorized lazy lightbox items without changing gallery/NSFW access checks. |
| `app/controllers/public_gallery_lightbox.php` | Hosts the current-image viewer favourite form in the existing lightbox toolbar. |
| `public/assets/gallery-modules/viewer-favourites.js` | Asynchronous form submission and card/lightbox state synchronization. Server identity, CSRF, quota, and source authorization remain authoritative. |
| `public/assets/public-gallery.js`, `public/assets/gallery.js` | Load/bind the favourites module for viewer public pages and the rare coexisting Admin+viewer public session. |
| `public/assets/styles/public-shared.css`, `public/assets/styles/lightbox.css` | Small heart controls that do not change card geometry and avoid coexisting Admin card controls. |
| `app/lang/{en,cs,de,sv}.json` | Maintained favourite action/page/error translations. |
| `tests/viewer_favourites_phase11_test.php` | Focused regression contract for viewer ownership, CSRF, quota locking, source authorization, fail-closed storage behavior, routes, gallery independence, browser wiring, and later-phase scope exclusions. |

No Phase 1.1 collection, share, profile, upload, comment, open-registration,
OIDC, TOTP, passkey, CAPTCHA, or magic-link controller/service is added.

## Phase 1.2 Viewer Account Lifecycle HTTP Wiring

| File | Phase 1.2 responsibility |
|---|---|
| `app/controllers/viewer_lifecycle.php` | Thin lifecycle HTTP orchestration for bounded recent reauthentication, password change, staged email change, scanner-safe verification/tokenless final confirmation, and destructive viewer self-deletion. Uses viewer CSRF/no-store helpers and contains no lifecycle SQL. |
| `app/controllers/viewer_accounts.php` | Extends the existing private account page only with Change password, Change email, and Delete account navigation plus post-change login notices. Existing login/logout/invitation/reset behavior remains authoritative here. |
| `app/bootstrap/routing.php` | Adds optional clean lifecycle paths under `/viewer/account/...` and `/viewer/email-change/...` while preserving query-route compatibility. |
| `app/bootstrap/dispatch.php` | Dispatches the six Phase 1.2 lifecycle route identifiers to the dedicated controller. |
| `app/controllers.php` | Loads the lifecycle controller after the shared Phase 1.0 viewer-account helpers it reuses. |
| `app/lang/{en,cs,de,sv}.json` | Maintained translations for reauthentication, password/email lifecycle, verification confirmation, deletion, and account navigation. |
| `tests/viewer_account_lifecycle_phase12_test.php` | Focused route/method/CSRF/reauth/no-store/scanner-safe/Admin-coexistence/scope/runtime-import regression checks. It directly loads the real controller and exercises the bounded destination helpers. |
| `tests/viewer_account_lifecycle_phase07_test.php` | Keeps the Phase 0.7 lifecycle service authoritative while acknowledging that Phase 1.2 now exposes it through a separate thin controller. |

No Phase 1.2 migration or
collection/share/profile/upload/open-registration/optional-auth implementation
is added. `app/services/viewer_lifecycle.php` and the existing Phase 0.7 schema
remain unchanged and authoritative.

## Phase 2.0 Private Viewer Collections

| File | Phase 2.0 responsibility |
|---|---|
| `app/services/viewer_collections.php` | Owner-scoped private collection CRUD, source-authorized item add/remove, configured quotas, duplicate-safe inserts, and transactional integer ordering. Does not expose dormant sharing storage. |
| `app/services/viewer_content_foundations.php` | Batched no-admin-bypass source-image resolver used by collection detail rendering while retaining the existing single-image authorization contract. |
| `app/controllers/viewer_collections.php` | Private/no-store list/detail/create/rename/delete/add/remove/reorder HTTP surface, strict ids, viewer CSRF, escaped titles, generic inaccessible-item behavior, and compact Add-to-collection controls. |
| `app/controllers/public_gallery_page.php` | Viewer-only collection chooser decoration after normal source authorization; dual Admin+viewer cards recheck the viewer source policy. Anonymous HTML does not query collection state. |
| `app/controllers/smart_galleries.php` | Same viewer-only collection chooser on authorized Smart Gallery cards with explicit no-Admin-bypass recheck when both principals coexist. |
| `app/controllers/viewer_favourites.php` | Reuses the Add-to-collection control on already reauthorized favourite cards; favourites and collections remain independent references. |
| `app/controllers/viewer_accounts.php` | Adds the private Collections destination to the viewer account page while leaving lifecycle behavior unchanged. |
| `app/bootstrap/routing.php`, `app/bootstrap/dispatch.php` | Private collection list/detail and POST mutation route identifiers through the existing router/query compatibility model. |
| `app/services/viewer_rate_limits.php` | Dedicated bounded collection-creation account rate bucket. |
| `public/assets/styles/public-shared.css` | Scoped collection chooser/list/detail/action presentation without a JavaScript framework/library. |
| `app/lang/{en,cs,de,sv}.json` | Maintained private-collection UI translations with exact selectable-catalog key alignment. |
| `tests/viewer_collections_phase20_test.php` | Focused ownership/IDOR, CSRF/method, live authorization, Admin coexistence, quota/reorder, privacy/cache, runtime-import, schema reuse, and scope-exclusion contract. |

No Phase 2.0 migration, collection-share route, anonymous collection view,
public profile, upload, open-registration, TOTP, OIDC, or passkey implementation
is added.

## Pre-Phase 3 Administrator Viewer Account Provisioning

| File | Responsibility |
|---|---|
| `database/migrations/202608180006_viewer_admin_account_management.php` | Adds the compatibility-defaulted `viewer_accounts.must_change_password` server flag used only for administrator-provisioned temporary credentials. |
| `app/services/viewer_admin_accounts.php` | Administrator-only durable viewer create/list/delete service, generated or supplied temporary password, locked account-cap admission, viewer-only cascade deletion, and no gallery/Admin ownership changes. |
| `app/services/viewer_authentication.php` | Detects a valid temporary credential, establishes only short-lived first-login replacement authority, performs atomic non-reuse password replacement, and establishes the normal viewer principal only after the flag clears. Password reset clears the same flag. |
| `app/services/viewer_accounts.php` | Makes `current_viewer()`, normal viewer session establishment, and viewer content mutation reject accounts still requiring first-login replacement. |
| `app/services/viewer_tokens.php` | Prevents remember-token issue, verification, or restoration while `must_change_password=1`. |
| `app/services/viewer_lifecycle.php` | Normal password change defensively clears the first-login flag while retaining existing security-version/session invalidation semantics. |
| `app/controllers/viewer_accounts.php` | Extends **Account > Viewer accounts** with direct create/delete, optional account-created notification without a password, show-once temporary password handling, and the private `/viewer/first-login` password-replacement page. |
| `app/bootstrap/routing.php`, `app/bootstrap/dispatch.php` | Adds the clean/query-compatible `viewer_first_login_password` route through the existing router. |
| `app/views/admin_chrome.php`, `app/lang/{en,cs,de,sv}.json` | Renames the Admin entry to Viewer accounts and provides maintained direct-provisioning/first-login UI text. |
| `tests/viewer_admin_account_management_test.php` | Focused Admin/viewer principal separation, temporary-password gate, remember/session bypass prevention, direct-delete scope, CSRF/no-store, routing, notification secrecy, runtime loading, and scope regression contract. |

Direct account creation is independent of the public/invite-only frontend switch
so an administrator may stage accounts while the viewer frontend is disabled.
Login remains feature-gated, and open registration remains absent. A
direct-created account is active/verified but cannot obtain `current_viewer()`
authority until the temporary password is replaced. The plaintext temporary
password is show-once Admin output only and is never included in notification
mail. Direct deletion removes the viewer identity and viewer-owned dependent
state only; canonical gallery/media and administrator state remain outside the
cascade direction.

## Phase 2.5 Administrator Viewer Account Security Controls

| File | Responsibility |
|---|---|
| `app/services/feature_flags.php` | Registers the complete viewer-account subsystem as a master Admin feature with a disabled-by-default state, route ownership for every current `viewer_*` route plus Admin viewer management, and a non-advertising public disabled response. |
| `app/services/viewer_accounts.php` | Composes the master feature wrapper with the existing subordinate viewer mode so login, remember restoration, favourites, collections, and lifecycle services all fail closed while the wrapper is off. |
| `app/views/admin_chrome.php` | Marks the historical Viewer accounts Admin menu item as owned by the master viewer feature so the entry disappears while the subsystem is off. |
| `app/controllers/viewer_accounts.php` | Adds localized state-aware Suspend, Restore, and Sign out everywhere POST forms to the existing Admin viewer-account table, strict positive-ID parsing, Admin CSRF/auth checks, safe operational failures, and Admin audit attribution. |
| `app/services/viewer_accounts.php` | Existing authoritative account transition and logout-all services remain the only viewer security-state mutation boundary: transactional row locking, `security_version` rotation, session/remember/reset revocation, durable verification/email-change/share invalidation for state transitions, and viewer-only local namespace clearing. |
| `app/lang/{en,cs,de,sv}.json` | Maintained labels, confirmations, status names, and results for the three Admin security controls. |
| `tests/viewer_admin_security_controls_test.php` | Exercises real suspend/restore/logout-all helpers through a deterministic PDO fixture, Admin/viewer session coexistence, old-authority non-resurrection, `must_change_password`, dormant share revocation, feature-disable behavior, schema failure, ID bounds, HTTP/CSRF wiring, translations, and Phase 3 scope exclusion. |

Phase 2.5 adds no migration and no route rename. Suspension/restoration preserve
favourites and private collections while invalidating authentication authority;
restoration never revives old credentials. Sign out everywhere leaves the
account active and does not mutate viewer-owned content. The controls remain
available while the viewer frontend is disabled. Collection sharing and
anonymous collection viewing remain absent.

## Phase 3.0 Unlisted Read-only Collection Sharing

| File | Phase 3.0 responsibility |
|---|---|
| `app/services/viewer_collection_shares.php` | Share-schema capability, one-active-share create/replace/revoke, 30-day expiry, hashed-token exchange, bounded `viewer_collection_share_grants` session namespace, durable grant revalidation, and narrow shared collection read model. |
| `app/controllers/viewer_collection_shares.php` | Owner Share section, show-once secret flash, Viewer-CSRF POST mutations, raw GET exchange with 303 clean redirect, strict security headers, and read-only recipient rendering through live source authorization. |
| `app/services/viewer_collections.php` | Existing viewer mutation lock now selects `must_change_password` so transaction-time content authority is conclusively revalidated for Phase 3 as well as existing collection mutations. |
| `app/controllers/viewer_collections.php` | Integrates the dedicated Share section into the existing owned collection detail page without adding share SQL/authority logic. |
| `app/bootstrap/routing.php`, `app/bootstrap/dispatch.php`, `app/helpers_request.php` | Four `viewer_` routes plus clean token exchange/shared URLs; existing Viewer Accounts feature ownership applies automatically. |
| `app/services.php`, `app/controllers.php` | Load the dedicated Phase 3 modules in the existing bootstrap order. |
| `app/lang/{en,cs,de,sv}.json` | Maintained owner/recipient sharing UI strings with catalog parity. |
| `public/assets/styles/public-shared.css` | Small scoped Share URL/action layout additions. |
| `tests/viewer_collection_sharing_phase30_test.php` | Focused Phase 3 token, route, CSRF, transaction, session-grant, source-ACL, lifecycle, feature-wrapper, schema-failure, disclosure, localization, and runtime-import contracts. |
| `tests/viewer_collections_phase20_test.php` | Phase 2 regression now verifies collection ownership/storage remains independent while Phase 3 authority lives in dedicated modules. |

No Phase 3 migration is added. Existing gallery share links, gallery
authorization, public media authorization, Admin/viewer principal semantics,
Smart Galleries, and anonymous public gallery discovery are not refactored.
Shared collections are unlisted and recipients need no viewer account.

## Phase 4.0 through 4.4 Open Registration, Verification Recovery, Local Anti-automation, and Security Operations

| File | Phase 4 responsibility |
|---|---|
| `app/services/viewer_accounts.php` | Single bounded `viewer_accounts_admin_mode` policy, master-feature precedence, lifecycle-safe transitions into/out of `open`, compatibility boolean wrapper, and hard-bounded Phase 4.3 anti-automation configuration. |
| `app/services/viewer_registration.php` | Existing staged registration/verification/activation authority, `viewer_invitation_id` origin classification, current-mode revalidation, stale open-origin cancellation, Phase 4.1 duplicate-submit token preservation, and Phase 4.2 bounded multi-authority resend lifecycle. |
| `app/services/viewer_http.php` | Shared registration HTTP capability gate plus exact open-registration, invitation-registration, verification-route, and verification-resend availability helpers. |
| `app/services/viewer_anti_automation.php` | Phase 4.3 first-party signed form/challenge tickets, session-bound one-time/replay state, server form age, randomized honeypot, existing limiter signals, deterministic escalation, bounded SHA-256 proof verification, fallback, and bounded security events. |
| `app/services/viewer_security_operations.php` | Phase 4.4 read-only Admin operations snapshot: capability/storage status, account/staging capacity, fixed 24-hour/7-day event aggregates, seven-day trend, privacy-safe limiter pressure, and global registration/mail budget use without consuming authority. |
| `app/services/viewer_rate_limits.php` | Existing bounded/fail-closed limiter storage plus only the fixed Phase 4.3 `viewer_automation_ip` and `viewer_automation_subnet` policies. |
| `app/controllers/viewer_accounts.php` | Thin registration and `cms_viewer_resend_verification()` orchestration, Viewer/pre-auth CSRF, Phase 4.3 form/challenge presentation and short-circuit ordering, generic anti-enumeration results, existing verification-mail authorization/transport, resend recovery links, generalized verification gate, invitation support in open mode, three-state Admin selector, and Phase 4.4 read-only aggregate security-operations rendering. |
| `app/bootstrap/dispatch.php` | Dispatches `viewer_register` and Phase 4.2 `viewer_resend_verification` to their thin Viewer controllers. |
| `app/bootstrap/routing.php` | Maps clean `/viewer/register` and `/viewer/resend` input to their viewer page ids. |
| `app/helpers_request.php` | Emits clean `/viewer/register` and `/viewer/resend` output when URL rewriting is enabled. |
| `app/views/layout.php` | Shows anonymous Register navigation only when `viewer_http_open_registration_available()` is true. |
| `app/lang/{en,cs,de,sv}.json` | Phase 4 registration, resend/recovery, local verification/fallback, Admin selector, neutral verification-mail, navigation, and Phase 4.4 security-operations strings with catalog parity. |
| `public/assets/viewer-anti-automation.js` | Dependency-free progressive-enhancement solver using only native Web Crypto SHA-256, bounded counters, browser yielding, and graceful first-party fallback. |
| `tests/viewer_open_registration_policy_phase40_test.php` | Phase 4.0 policy, origin, transition locking, cancellation, anti-resurrection, activation ordering, and principal-boundary regression. |
| `tests/viewer_open_registration_http_phase41_test.php` | Phase 4.1 route matrix, null-invitation staging, existing abuse buckets, CSRF/static HTTP contracts, generic result, mail ordering, token-preservation retries, verification/invitation policy, Admin selector, discoverability, translations, and scope exclusions. |
| `database/migrations/202608200001_viewer_registration_verification_tokens.php` | Adds normalized hashed child verification authorities with request ownership, bounded expiry, send-handoff state, uniqueness, and request cascade for safe true resend. |
| `tests/viewer_verification_resend_phase42_test.php` | Phase 4.2 route/mode matrix, CSRF/input contract, generic result, existing limiter reuse, token-A preservation, token-B delivery/failure behavior, first-token-wins verification, historical primary-token compatibility, current-mode revalidation, no resurrection, identity boundaries, translations, and zero-third-party scope. |
| `tests/viewer_anti_automation_phase43_test.php` | Phase 4.3 first-party dependency contract, ticket tamper/action/session/replay/expiry bounds, honeypot/form-age policy, adaptive challenge, proof/fallback verification, limiter reuse, suppression ordering, generic-result/token/mode/principal/scanner-safe regressions, and local-JavaScript/privacy checks. |
| `tests/viewer_security_operations_phase44_test.php` | Phase 4.4 Admin-only/read-only boundary, capability and capacity state, fixed event aggregation/trend, active/locked/stale limiter semantics, global budgets, storage-failure distinction, privacy, telemetry independence, schema reuse, and zero-third-party regression. |
| `docs/VIEWER_SECURITY_FOUNDATIONS.md`, `TESTING.md`, `ARCHITECTURE.md`, `CODEMAP.md`, `DATABASE.md` | Phase 4.4 operations visibility, privacy, schema-reuse, limiter semantics, test coverage, and completed Phase 4 documentation. |

Phase 4.1 adds no migration; Phase 4.2 adds only
`viewer_registration_verification_tokens` so resend can add a second usable
authority without rotating the historical primary token; Phase 4.3 adds no
migration and reuses PHP session plus existing bounded rate-limit storage; Phase
4.4 also adds no migration and reads only the existing Viewer
security/event/limiter/account/registration storage. The global Viewer Accounts
feature remains OFF by default. Open registration remains verified-email only.
Phase 4.3 protects only anonymous open registration and explicit verification
resend before expensive work. Phase 4.4 observes those systems only and
establishes no Viewer/Admin/registration/invitation/verification authority.
Public telemetry remains independent. Traditional or third-party CAPTCHA,
external reputation/security/monitoring services, browser fingerprinting, public
profiles, passkeys, TOTP, and viewer OIDC remain out of scope. Phase 4 is
complete after Phase 4.4.

## Cooperative galleries foundation ownership

- `app/models/cooperative_galleries.php`: isolated identity, peer and group
  persistence.
- `app/services/cooperative_galleries.php`: entry point for validation,
  credentials,
  proposal reducers and schema-gated storage in its sibling part directory.
- `app/services/security_tokens.php`: reusable context-bound authenticated
  secret encryption.
- `docs/COOPERATIVE_GALLERIES.md`: integration contracts and remaining group
  transport/UI work.

- `app/models/cooperative_pairing.php`: transactional invitation and peer
  persistence.
- `app/services/cooperative_pairing.php`: protocol, safe transport adapter,
  durable
  invitation/consent/verification/revocation and nonsecret Admin projections.
- `app/controllers/cooperative_pairing.php`: capability-owned peer endpoint and
  authenticated Admin state/actions with CSRF and canonical mutation envelopes.
- `app/services/outbound_http.php`: bounded pinned HTTPS JSON and shared public
  DNS policy.

- `app/controllers/admin_cooperative_galleries.php` and
  `app/views/admin_cooperative_galleries.php`:
  prepared friendship presentation, read-only page/drawer and HTML POST
  fallback.
- `public/assets/gallery-modules/admin-cooperative-galleries.js`: delegated
  friendship
  forms, retained input and shared coordinator/owned-drawer completion.

- `app/services/cooperative_galleries/sources.php`: bounded local source picker
  and
  policy-checked member preparation, loaded only through the cooperative entry
  point.
- `app/services/gallery_access.php`: canonical session-independent public export
  policy, with verified schema and bounded current ancestor traversal.
- `app/controllers/admin_cooperative_albums.php`: read-only administrator album
  candidates; `app/models/galleries.php` owns its bounded label query.

- `app/services/cooperative_proposals.php`: initial immutable proposal inbox,
  local
  decisions, direct participant queries and pinned one-peer delivery; sibling
  parts
  are loaded only through this entry point. Observations never activate sharing.
- `app/controllers/cooperative_proposals.php`: bearer-only proposal endpoint and
  Admin/CSRF preparation, creation, decision, contact and
  verification/activation adapters.

- `app/services/cooperative_proposals/verification.php`: durable nonce-bound
  direct
  verification rounds and complete two-ended friendship evidence.
- `app/services/cooperative_proposals/activation.php`: initial activation,
  bounded
  lease validation and direct authenticated local album-metadata authorization.
- `tests/support/cooperative_exchange_fixture.php`: shared independent SQLite
  nodes
  and in-process transport for proposal and activation regressions.

- `app/services/cooperative_proposals/maintenance.php`: read-only next-step
  planning,
  one-request Admin advancement, and bounded renewal of already active groups.
- `scripts/cooperative_renew.php`: CLI-only scheduled renewal of one explicitly
  selected
  active group, with bounded status output and no implicit consent.
- `tests/cooperative_maintenance_test.php`: isolated multi-node progress,
  renewal, backoff,
  lost-response recovery, concurrency and Admin envelope contracts.

- `app/services/cooperative_proposals/review.php`: bounded proposal review data
  and explicit
  action opportunities, without peer requests or implicit consent.
- `app/controllers/admin_cooperative_proposals.php` and
  `app/views/admin_cooperative_proposals.php`:
  translated proposal inbox, AJAX fragment response and ordinary HTML fallback.
- `tests/admin_cooperative_proposals_test.php` and
  `tests/admin_cooperative_proposals_browser_test.mjs`:
  actual server markup/envelope and shared dynamic drawer behavior.

- `app/services/cooperative_proposals/composition.php`: bounded metadata-only
  album
  locator encoding/decoding and composition through existing immutable proposal
  storage.
- `tests/cooperative_composition_test.php`: reference validation,
  explicit-authority
  boundaries, source rechecks, stable request retries and UI composition
  responses.

- `app/services/cooperative_proposals/metadata.php`: strict request binding and
  minimal
  public source-title export under current exact membership/credential/lease
  authority.
- `app/controllers/cooperative_metadata.php`: POST, header bearer, bounded JSON
  input
  and safe no-store output for `cooperative_metadata_api`.
- `tests/cooperative_metadata_test.php`: isolated minimal-export and refusal
  regressions.

- app/services/cooperative_content.php: public source catalog, fixed-origin
  client,
  image policy and encrypted short-lived derivative tickets.
- app/controllers/cooperative_content.php, app/views/cooperative_gallery.php,
  public/assets/cooperative-gallery.js: attributed shared gallery with bounded
  progressive loading and ordinary HTML fallback.
- app/services/cooperative_proposals/workflow.php: delivery/verification,
  non-authorizing email links and direct withdrawal notifications.
- app/services/configured_mail.php: shared existing mail
  configuration/transport.
- tests/cooperative_content_test.php, tests/cooperative_completion_test.php,
  tests/cooperative_gallery_browser_test.mjs: public workflow and refusal
  coverage.

## Compact Admin workspace

| Responsibility | Owner |
| --- | --- |
| Settings request/fragment/mutation view models | `app/controllers/admin_settings.php` |
| Registry ownership, selective resolution and General address alias | `app/services/admin_settings_registry.php` |
| Settings draft/save/revert and search | `public/assets/gallery-modules/admin-settings-workspace.js`, `public/assets/gallery-modules/admin-settings-search.js` |
| Deferred dashboard fragments | `app/controllers/admin_dashboard.php`, `app/services/admin_dashboard.php`, `app/models/admin_dashboard.php` |
| Dashboard surface loading/retry | `public/assets/gallery-modules/admin-dashboard-workspace.js` |


## Gallery workspace and compatibility owners

| Responsibility | Files | Contract |
| --- | --- | --- |
| Reviewed branch features | `app/controllers/admin_gallery_features.php`, `app/services/gallery_feature_plans.php`, `app/models/gallery_feature_plans.php`, `public/assets/gallery-modules/admin-gallery-features.js` | Chronological staging, exact preview, locked revalidation and transaction. |
| Own-password action | `app/controllers/admin_gallery_quick_access.php`, `app/services/gallery_editor_quick_access.php`, `public/assets/gallery-modules/admin-gallery-quick-access.js` | Existing schema/revision/mutation authority and bounded response. |
| Orientation conversion | `database/migrations/202610020001_gallery_description_layout_semantics.php`, `app/models/gallery_description_layout_migration.php`, `app/services/gallery_description_layout_compatibility.php` | Preflight, replay markers, sidecar/import/Trash compatibility. |
| Integrated uploads | `app/controllers/admin_settings.php`, `app/services/admin_settings_registry.php`, `app/controllers/mobile_webdav.php` | Coupled normalization, embedded fragments, one-time credential retention. |
| Appearance resize | `public/assets/gallery-modules/theme-appearance-resizer.js`, `public/assets/gallery-modules/theme-form.js` | Accessible browser-local pane size and draft preview. |
| Update notes | `app/controllers/updates.php`, `app/services/updates_status.php`, `app/services/updates_patch_notes.php`, `app/views/admin_updates.php`, `public/assets/gallery-modules/admin-update-notes.js` | Passive raw Markdown and bounded explicit discovery; the Admin view renders safe new-tab links. |
| Navdata | `app/services/flight_maps.php`, internal part `app/services/flight_maps/navdata_update.php`, `app/models/flight_maps.php` | Weekly/backoff/lock policy, atomic 200-row import batches, and conditional completion of unresolved saved manual routes after independent editor refreshes. |
| Python policies | `scripts/source_contracts/python.php`, `scripts/source_contracts/python_scan.py`, `scripts/check_python_import_policy.php` | Non-executing AST declarations and whole-tree import prohibition. |
| Bash and PowerShell source contracts | `scripts/source_contracts/scripts.php`, `tests/source_contract_scripts_test.php` | Non-executing bounded parser for changed brace-bodied functions, preceding documentation, stable body fingerprints, and explicit refusal of unsupported forms. |
| Windows release pair | `winapp/build_installer.py` | Version folder, exact JSON integrity and publication rollback. |

## Cache lifecycle

`app/services/cache_lifecycle.php` owns producer policy, guarded private
storage, streamed inventory and bounded reclamation through its sibling
`cache_lifecycle/` parts. `site_maintenance.php` and Maintenance Center use that
owner; controllers keep HTTP/CSRF and canonical envelopes.
`admin-cache-lifecycle.js` delegates mounted/dynamic controls and preserves the
preview ID. Native audit/GitHub producers hold shared leases. See
`docs/CACHE_MAINTENANCE.md` for retention, pins, contextual rollback and
partial-inventory bounds.

The database model `app/models/cache_lifecycle_registry.php` owns stable
regional rows and scheduling queries. `cache_lifecycle_registry_storage.php`
owns passive completed/working evidence and the authoritative checkpoint bridge;
the `registry.php` service part owns discovery, fair due rotation, legacy
draining and bounded retention. Migration
`202610150001_cache_lifecycle_regions.php` creates the table. The DB is
authoritative for cursors and findings; disk journals retain names, proof plans
and detached data.

Its reclamation part admits external cache-only bursts under a separate
invocation lock and bounded time/slice budgets. Inventory and reclamation share
committed plan offsets and alternate without resetting the scan. Durable
scheduler evidence separates arrivals, progress and gaps from historical
measurements; idle unapproved manual plans receive a new identity, while
approved
deletion cursors remain resumable. The `visitor.php` part uses the same
scheduler lock for ordinary public GET
opportunities, registered by `site_maintenance_register_cache_trigger()` and
loaded through the existing deferred worker root. The dependency-free Core
`request_data.php` adapter owns passive response-status observation; services do
not call the native HTTP response API. Installation/upgrade migration
`202610140001_automatic_cache_cleanup.php` seeds the single capability ON
without
overwriting OFF. Foreground leases/signals, thirty-second opportunities and
40/120/600 ms
admission preserve bounded occupancy; <=128 MiB selects the small attempt, with
independent operation/memory limits. Completed inventory is due hourly;
unfinished
work retains checkpoints. Cron is optional for zero-traffic installations.

`app/services/cache_lifecycle_storage.php` is the shared lightweight storage
owner for guarded paths, producer leases, bounded checkpoints, passive status
and retention category definitions. Existing lifecycle function names remain
stable. Public cache writers and passive registration depend on this owner;
only explicit worker roots load inventory/reclamation through
`cache_lifecycle.php`.

- Browser large originals: `app/services/browser_uploads/settings.php` owns safe
  request and fragment budgets; `browser_uploads/large_files.php` owns isolated
  private staging, fragment replay/integrity, assembly and expiry. The existing
  `admin_upload_browser_batch` controller dispatches `large_file_action`; final
  media registration remains with the established PDF/image/attachment owners.
  Complete-image ZIP batching remains a separate existing transport.
