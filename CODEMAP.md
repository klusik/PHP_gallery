# PHP Gallery code map

Follow the root [repository contract](AGENTS.md) and the scoped instructions for
the paths you change. Use the relevant row and sections. The registered audit
owns suite selection and execution. Inspect source and callers before changing
ownership.

## Task routing

| Task | Source owner | Applicable contract | Existing verification owner |
| --- | --- | --- | --- |
| PHP/MVC | `app/controllers/`, `app/services/`, `app/models/`, `app/views/` | [MVC and request policy](app/AGENTS.md#strict-mvc-requirement) | `scripts/check_mvc_boundaries.php` and affected registered regressions |
| Runtime route or dependency | `app/bootstrap/dispatch.php`, `scripts/runtime_dependencies.php`, `scripts/runtime_module_roots.php` | [Runtime boundaries](app/AGENTS.md) and [request entry points](docs/HTTP_ENTRYPOINTS.md) | `scripts/generate_runtime_modules.php --check`, registered route/runtime checks |
| Schema or data migration | `database/migrations/`, `app/migrations.php`, `app/services/schema_inspection.php` | [Migration authoring](DATABASE.md#migration-authoring-guidelines), [schema admission](docs/AGENT_SCHEMA_POLICY.md) | Registered migration/upgrade/replay and database-lane checks |
| Route security or media authorization | `app/bootstrap/dispatch.php`, `app/services/gallery_access.php`, `app/services/security_tokens.php` | [Schema and security policy](docs/AGENT_SCHEMA_POLICY.md), [Viewer security](docs/VIEWER_SECURITY_FOUNDATIONS.md) | Registered HTTP route, negative access and persisted-session regressions |
| Admin UI or settings | `app/views/admin_ui.php`, `app/views/ui_components.php`, `public/assets/gallery-modules/admin-mutation-completion.js` | [UI rules](public/assets/AGENTS.md#web-ui-contract), [Admin panel lifecycle](docs/ADMIN_PANEL_LIFECYCLE.md), [settings inventory](docs/ADMIN_SETTINGS_INVENTORY.md) | `tests/ui_component_ownership_test.php`, `scripts/check_admin_mutation_contracts.php`, production browser owners |
| Admin dashboard Overview and thumbnail notice | `app/services/admin_dashboard.php` assembles the summary and notice flag. `app/services/thumbnail_maintenance.php` owns dismissal policy. | [Dashboard workspace](ARCHITECTURE.md#admin-settings-and-dashboard-workspace) | Deferred dashboard controller, gallery HTTP workflow and dashboard workspace Chromium owners |
| Create gallery visibility select | `app/controllers/admin_galleries_discovery.php` prepares choices using `app/controllers/admin_gallery_renderers.php`. `app/services/gallery_access.php` owns visibility values and legacy normalization. | [Gallery creation](ARCHITECTURE.md#gallery-creation-and-compact-editor) | Creation rendering, gallery visibility and mounted gallery workflow owners |
| Public UI and browser assets | `public/assets/styles/`, `public/assets/gallery-modules/`, owning PHP view | [Component catalog](docs/UI_COMPONENT_CATALOG.md), [browser lifecycle](docs/BROWSER_LIFECYCLE.md), [assets scope](public/assets/AGENTS.md) | `tests/component_library_browser_test.mjs`, registered feature browser tests and rendering review |
| PDF, Lightbox and thumbnail rendering | `public/assets/`, owning route and view | [PDF](docs/GALLERY_PDF.md), [thumbnail/Lightbox/OFP scope](public/assets/AGENTS.md#public-thumbnail-renderer-guidelines) | Affected renderer/browser owner, both thumbnail paths when shared contracts change |
| Translation | `app/lang/`, `scripts/generate_translation_fallbacks.php` | [Translation catalog ownership](app/AGENTS.md#translation-catalog-ownership) | `tests/translation_catalog_consistency_test.php` and existing generator checks |
| WinApp Qt | [WinApp owners](#winapp-source-ownership) | [WinApp instructions](winapp/AGENTS.md), [Qt-only runtime](docs/WINAPP_GUI_BACKENDS.md) | Registered portable/native Qt owners and installed Windows evidence where required |
| CI or integration | `.github/workflows/`, `scripts/audit.php`, `scripts/audit_registry.php` | [CI instructions](.github/AGENTS.md), [installed qualification](docs/CI_COVERAGE_REUSE_CONTRACT.md#current-operational-contract) | Exact-SHA BASIC and authorized protected qualification |
| CLI tooling or generators | `scripts/`, `scripts/audit_php_registry.php` | [Tooling instructions](scripts/AGENTS.md), [production inventory](docs/PRODUCTION_FILES.md) | Existing owner and read-only freshness check |
| Tests or fixtures | `tests/`, `winapp/tests/`, central audit registry | [Fixture rules](tests/AGENTS.md), [agent execution](TESTING.md#agent-execution-rule) | Registered focused suites and exact owner reports |
| Documentation | Existing canonical topical owner | [Documentation instructions](docs/AGENTS.md), [authoring examples](docs/AGENT_AUTHORING.md) | Existing checked examples, release marker consumers, changed links and required BASIC |
| Updater or release | `app/services/updates.php` and dedicated update services; hosted release workflows | [Automatic updates](docs/AUTOUPDATE.md), [release lifecycle](docs/RELEASE_LIFECYCLE.md), [release guidance](RELEASE.md) | Existing updater/release tooling checks and authorized assembly |
| Public API or client linking | `app/controllers/app_linking/`, `app/services/app_linking.php`, `winapp/uploader/linking/` | [API reference](docs/API.MD), [linking and legacy uploads](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads) | Registered App Linking database, HTTP and WinApp tests |
| Cache or maintenance | `app/services/cache_lifecycle.php`, `app/services/cache_lifecycle_storage.php`, `app/services/maintenance_center.php` | [Cache maintenance](docs/CACHE_MAINTENANCE.md), [request scheduler](docs/REQUEST_SCHEDULER.md) | Registered maintenance, cache, and bounded scheduler regressions |
| Galleries or operations | Controllers/services under `app/` | [Gallery workflows](docs/GALLERY_WORKFLOWS.md), [consistency](docs/GALLERY_CONSISTENCY.md), [concurrency](docs/GALLERY_EDIT_CONCURRENCY.md) | Registered functional, admission and concurrency regressions |

## PHP source navigation

For unfamiliar PHP or dependency analysis, consider the [symbol catalogue](tools/symbol-catalogue/README.md).
Run CLI `status` first and generate only when missing or stale. Use bounded `search`, `symbol`,
`callers`, `callees` and `impact` queries before editing a shared symbol. Verify decisive behavior
in source. Unresolved references remain possible dependencies, and absence of a known root path
is review evidence only. Refresh after source changes before relying on the index again.

## WinApp source ownership

| Task | Owner | Contract |
| --- | --- | --- |
| Bootstrap and native Qt application | `winapp/gallery_watch_upload.pyw`, `winapp/uploader/launcher.py`, `winapp/uploader/qt_application.py` | [Qt-only runtime](docs/WINAPP_GUI_BACKENDS.md) |
| Capture, Import and durable FIFO | `winapp/uploader/watcher/`, `winapp/uploader/imports/`, `winapp/uploader/state_store.py` | [Upload queue](docs/UPLOADER_QUEUE.md), [Watcher liveness](docs/WATCHER_LIVENESS.md) |
| Linked Photos and cache | `winapp/uploader/linking/`, `winapp/uploader/photos/qt/`, `winapp/uploader/gallery_media_cache.py` | [Linking/legacy compatibility](docs/COMPATIBILITY_LIFECYCLE.md#identity-linking-and-legacy-uploads) |
| Telemetry, flight records, reports and overlay | `winapp/uploader/flight_telemetry.py`, `winapp/uploader/flight_recorder.py`, `winapp/uploader/flight/reports/`, `winapp/uploader/overlay/` | [Flight overlay](docs/WINAPP_OVERLAY.md), [WinApp product reference](winapp/README.md) |
| AI domain | `winapp/uploader/ai/` | [AI claim recovery](docs/COMPATIBILITY_LIFECYCLE.md#ai-claim-recovery) |
| Installed update or packaging | `winapp/uploader/self_update.py`, `winapp/uploader/update_helper.py`, `winapp/installer.iss` | [Windows installer change detection](RELEASE.md#windows-installer-change-detection) |

Use the [central test owner](scripts/audit_winapp.php) for suite discovery. Native
Windows install evidence and portable fixtures have separate scopes.

## Common Change Recipes

### Add an admin setting

- Identify the canonical service normalizer/setter and classify the setting as global, per-gallery, sensitive, file-backed or destructive. Add or update the specialized page first.
- Register global settings with a stable ID and specialized route in `app/services/admin_settings_registry.php`. Use summary-only registration first. Follow the [central edit eligibility rule](docs/ADMIN_SETTINGS_INVENTORY.md#future-registration-rule) before enabling `central_editable`.
- Follow the [EN/CS/DE/SV catalog contract](app/AGENTS.md#translation-catalog-ownership) and [PHP fallback generation](ARCHITECTURE.md#translation-compatibility). Add navigation/rendering tests and update the [settings inventory](docs/ADMIN_SETTINGS_INVENTORY.md).

### Add a database column

- Follow [migration authoring](DATABASE.md#migration-authoring-guidelines). Add the column and needed indexes in a new migration. Preserve historical migrations.
- Use `db_column_exists()` only where code can run before migration. Update [the schema reference](DATABASE.md).

### Add a public JSON endpoint

- Register the canonical route and security boundary in `app/bootstrap/dispatch.php`. Update the reviewed dependency/root inputs and regenerate `app/runtime/modules.php`.
- Use `app/controllers/` for HTTP, `app/services/` for reusable orchestration and validation, and the existing domain model for SQL/persistence.
- Return a stable JSON shape. Check visibility and access before exposing records.

### Add image metadata

1. Add DB migration if persistent fields are required.
2. Add scan or generation logic in a service.
3. Add admin rendering in image edit or relevant panel.
4. Add public search integration through the MVC search boundary: SQL/data
   access in `app/models/public_search*`, ranking/orchestration in
   `app/services/public_search*`, HTTP handling in
   `app/controllers/public_search.php`, and markup in
   `app/views/public_search.php`. See [Public Search](ARCHITECTURE.md#public-search)
   for query admission and the search-bar model.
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
- `smart_gallery_validate_submitted_rules()` checks ranges for preview and save.
  Stored reads and database-backed duplication preserve [v1 compatibility](docs/SMART_GALLERIES.md#submitted-rule-ranges).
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
