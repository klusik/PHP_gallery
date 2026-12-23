<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/audit_registry.php
 * Module Type: Audit Configuration
 *
 * Purpose:
 *   Defines the explicit source-tree audit suites and exceptional test invocations.
 *
 * Responsibilities:
 *   - Keep profile composition deterministic and reviewable
 *   - Define shared hosted source, portable, and sharded FULL owners
 *   - Describe Node tests that require temporary output arguments or browser tooling
 *   - Declare per-test environment requirements that cannot be inferred safely
 *   - Avoid blind execution of every file matching a broad glob
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Add new exceptional tests here instead of teaching the runner filename-specific hacks.
 *
 * Last Updated:
 *   2026-10-15
 */

declare(strict_types=1);

$phpRegistry = require __DIR__ . '/audit_php_registry.php';

$sourcePreflight = [
    'source-documentation-changed',
    'source-policy-changed',
    'source-contract-inventory',
    'python-import-policy',
];

$registry = [
    // Required checkout preflight evidence before hosted runtime provisioning.
    'shared_thumbnail_contracts' => ['thumb-probe-preparation', 'anonymous-missing-derivative'],
    // During develop integration the seal requires these native FULL owners
    // alongside the hosted fixture job. Standalone local audits run all suites.
    'develop_integration_full_suites' => [
        'node-full' => 'Portable Node and WinApp',
        'browser-map' => 'Required Chromium fixtures',
        'source-contract-inventory' => 'Shared source contracts',
        'python-import-policy' => 'Shared source contracts',
        'ci-workflow-contract' => 'Shared source contracts',
    ],
    'profiles' => [
        // Opt-in advice only; never part of BASIC/FULL/release qualification.
        'readability' => [
            'readability-contract',
            'readability-advisory',
        ],
        // Minimal source gate for feature pushes and prepared release deltas.
        'basic' => [
            'php-lint',
            'js-lint',
            'source-documentation-changed',
        ],
        // Feedback for the current agent checkout; no preparation or fixture owners.
        'authoring' => [
            'php-lint-changed',
            'js-lint-changed',
            ...$sourcePreflight,
            'source-headers-changed',
            'mvc-boundaries',
            'ci-workflow-contract',
        ],
        // Source-only authoring and preparation feedback; no release actions or heavy regressions.
        'release-preflight' => [
            'php-lint',
            'js-lint',
            ...$sourcePreflight,
            'ci-workflow-contract',
        ],
        // Medium-cost source-only contracts; no generated release artifact prerequisite.
        // Stage D retains the full exact-candidate suite after release preparation.
        'release-stage-b' => [
            'mvc-boundaries',
            'mutation-contracts',
        ],
        // Exact changed-source headers plus artifact/workflow gate before expensive hosted owners.
        // Whole-tree source contracts have one shared owner in source-contracts.
        'candidate-preflight' => [
            'source-headers-changed',
            'ci-workflow-contract',
            'manifest',
        ],
        // Shared environment-independent source qualification for split hosted FULL owners.
        'source-contracts' => [
            'php-lint',
            'js-lint',
            ...$sourcePreflight,
            'mvc-boundaries',
            'mutation-contracts',
            'ci-workflow-contract',
            'version-audit',
        ],
        // Portable runtime suites have one exact-candidate owner across the hosted matrix.
        'portable' => [
            'node-full',
            'winapp',
        ],
        // Runtime compatibility owners retain the centrally partitioned PHP regression tree.
        'hosted-full' => [
            'php-regression',
            'runtime-performance',
            'php-lint',
        ],
        // Database owners run the complete regression tree and runtime probes once on one fixture.
        // Run route-memory probes before regression children can mutate fixture state.
        'hosted-full-db' => [
            'runtime-performance',
            'php-regression',
        ],
        // The local planner appends exact registered consumer cases.
        'local-focused' => ['git-diff-check', 'generated-source-check'],
        'quick' => [
            'php-fast',
            'runtime-performance',
            'mvc-boundaries',
            'python-import-policy',
            'source-documentation-changed',
            'source-policy-changed',
            'node-fast',
            'mutation-contracts',
            'version-audit',
            'php-lint-changed',
            'js-lint-changed',
        ],
        'full' => [
            'php-regression',
            'packaging',
            'runtime-performance',
            'mvc-boundaries',
            'source-contract-inventory',
            'python-import-policy',
            'source-documentation-changed',
            'source-policy-changed',
            'node-full',
            'winapp',
            'mutation-contracts',
            'version-audit',
            'php-lint',
            'js-lint',
            'browser-map',
            'manifest',
        ],
        'release' => [
            'php-regression',
            'packaging',
            'runtime-performance',
            'mvc-boundaries',
            'source-contract-inventory',
            'python-import-policy',
            'source-documentation-changed',
            'source-policy-changed',
            'node-full',
            'winapp',
            'mutation-contracts',
            'version-audit',
            'php-lint',
            'js-lint',
            'browser-map',
            'release-consistency',
            'manifest',
            'git-diff-check',
        ],
    ],

    // Mandatory individual PASS in GitHub-hosted full/release PHP regressions.
    // These are coverage requirements, not an alternate selector or extra execution.
    'hosted_full_required_php_tests' => [
        'runtime_module_plan_test.php',
    ],
    // Require actual bounded lifecycle PASS on each disposable database owner.
    'hosted_full_required_database_php_tests' => [
        'admin_log_archive_crash_recovery_test.php',
        'admin_log_archive_retention_db_test.php',
        'admin_log_archive_scheduler_database_test.php',
        'admin_log_export_job_load_test.php',
        'configuration_audit_database_test.php',
    ],

    // These are explicit suites. Conventional test discovery only runs their
    // short no-argument operation. Each capacity owner has an independent DB lane.
    // Workload type: int. Units: eligible rows. Scope: one complete capacity case.
    // Timeout type: int. Units: seconds. Scope: one independent owner. Consumers:
    // capacity admission, the central child scheduler and trusted attestation.
    // Rationale: preserve the qualified workloads and their existing watchdogs.
    'log_capacity_tests' => [
        'log-archive-capacity' => [
            'test' => 'admin_log_archive_scheduler_database_test.php',
            'owner' => 'archive',
            'workload' => 200000,
            'routine_workload' => 1502,
            'timeout' => 1200,
        ],
        'log-export-capacity' => [
            'test' => 'admin_log_export_job_load_test.php',
            'owner' => 'export',
            'workload' => 200000,
            'routine_workload' => 240,
            'timeout' => 1200,
        ],
    ],

    // Expected database-lane skips retain their exact test output and reason.
    // MySQL must execute both real Chromium children; MariaDB disables only those browser children.
    'hosted_full_database_allowed_skips' => [
        'mysql:8.4' => [
            'cli_http_boundary_test.php' => 'SKIP: Built-in-server CLI SAPI and query-string checks passed; Apache protected-tree behavior requires the configured Apache fixture.',
        ],
        'mariadb:10.11' => [
            'cli_http_boundary_test.php' => 'SKIP: Built-in-server CLI SAPI and query-string checks passed; Apache protected-tree behavior requires the configured Apache fixture.',
            'gallery_workflow_browser_test.php' => 'SKIP gallery workflow Chromium explicitly disabled by GALLERY_WORKFLOW_BROWSER',
            'public_widget_persistence_browser_test.php' => 'SKIP public widget persistence browser explicitly disabled by GALLERY_WORKFLOW_BROWSER',
        ],
        'mariadb:11.4' => [
            'cli_http_boundary_test.php' => 'SKIP: Built-in-server CLI SAPI and query-string checks passed; Apache protected-tree behavior requires the configured Apache fixture.',
            'gallery_workflow_browser_test.php' => 'SKIP gallery workflow Chromium explicitly disabled by GALLERY_WORKFLOW_BROWSER',
            'public_widget_persistence_browser_test.php' => 'SKIP public widget persistence browser explicitly disabled by GALLERY_WORKFLOW_BROWSER',
        ],
    ],

    // Database-independent policy and real small-package proofs have one central
    // owner; required Linux/Windows jobs execute them on the exact candidate.
    // Independent advisory macOS packaging repeats the same central suite.
    'packaging_tests' => [
        'production_file_policy_test.php',
        'production_package_test.php',
    ],

    // Most PHP tests are self-contained. Keep only true environment exceptions here.
    'php_test_requirements' => [
        'description_overlay_contract_test.php' => [
            'reason' => 'Checks bounded overlay normalization, sparse inheritance, explicit false and reset resolution.',
        ],
        'image_description_mutation_test.php' => [
            'timeout' => 60,
            'reason' => 'Verifies description revision/CAS behavior and mutation response contracts on isolated SQLite.',
        ],
        'admin_log_archive_crash_recovery_test.php' => [
            'extensions' => ['pdo_mysql', 'zip'],
            'missing_status' => 'BLOCKED',
            // Type: int. Units: seconds. Scope: one isolated hard-kill fixture.
            // Consumers: central PHP child scheduler. Rationale: 120 seconds
            // cover all process barriers and bounded database teardown.
            'timeout' => 120,
            'reason' => 'Verifies actual archive publication and deletion-receipt recovery after hard process loss.',
        ],
        'admin_log_archive_legacy_exact_ids_test.php' => [
            'extensions' => ['zip', 'pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Legacy archive reconciliation validates a real ZIP and exercises exact deletes against disposable SQLite.',
        ],
        'admin_log_archive_retention_db_test.php' => [
            'extensions' => ['pdo_mysql'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Independent retention exercises an isolated real database in a child without ZipArchive.',
        ],
        'configuration_audit_database_test.php' => [
            'extensions' => ['pdo_mysql'],
            'missing_status' => 'BLOCKED',
            'timeout' => 90,
            'reason' => 'Exercises real Configuration Audit publication, acknowledgement, invalidation and scope boundaries on the migrated disposable workflow database.',
        ],
        'admin_log_archive_pipeline_test.php' => [
            'extensions' => ['zip'],
            'missing_status' => 'BLOCKED',
            // Type: int. Units: seconds. Scope: one archive fault fixture.
            // Consumers: central PHP child scheduler. Rationale: 120 seconds
            // cover 1,000 controlled retries and an isolated process termination.
            'timeout' => 120,
            'reason' => 'The archive fault fixture verifies actual ZIP creation, corruption, and workspace recovery.',
        ],
        'admin_log_archive_scheduler_database_test.php' => [
            'extensions' => ['pdo_mysql', 'zip'],
            'missing_status' => 'BLOCKED',
            // Type: int. Units: seconds. Scope: short real archive lifecycle.
            // Consumers: PHP worker scheduler. Rationale: bound isolated PHP
            // process startup and disposable DB cleanup on all hosts.
            'timeout' => 120,
            'reason' => 'Processes and verifies multiple historical days through the real request scheduler.',
        ],
        'admin_log_export_job_load_test.php' => [
            'extensions' => ['pdo_mysql'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Verifies all selected rows and response bounds across the real complete TXT export lifecycle.',
        ],
        'app_linking_gallery_edit_test.php' => [
            'extensions' => ['pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Native gallery edits execute the real writer service/model through disposable SQLite advisory-SQL adapters and owned physical directories.',
        ],
        'media_renamer_database_preview_test.php' => [
            'extensions' => ['pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Real lightweight preview SQL and caller-owned transaction rollback require an isolated SQLite database.',
        ],
        'gallery_music_service_test.php' => [
            'extensions' => ['pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Physical playlist mutations use the production schema observer against an isolated, confirmed pre-catalog SQLite metadata fixture.',
        ],
        'music_catalog_title_policy_test.php' => [
            'extensions' => ['pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Canonical title policy uses the production settings owner with isolated in-memory SQLite persistence.',
        ],
        'runtime_module_plan_test.php' => [
            'timeout' => 240,
            'reason' => 'Compiles the complete source dependency graph and verifies each module in separate composed/legacy children; the actual count is retained in metrics, and 45 seconds does not cover the measured 72-second Windows run.',
        ],
        'production_package_test.php' => [
            'extensions' => ['zip', 'mbstring'],
            'missing_status' => 'BLOCKED',
            'reason' => 'The real compact packaging fixture requires ZIP creation, complete-byte archive verification and portable Unicode case-folding.',
        ],
        'cooperative_galleries_foundations_test.php' => [
            'extensions' => ['openssl'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Cooperative secret contracts require authenticated OpenSSL encryption.',
        ],
        'outbound_http_transport_test.php' => [
            'extensions' => ['curl'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Pinned transport contracts need cURL handles and option constants but perform no networking.',
        ],
        'cooperative_pairing_workflow_test.php' => [
            'extensions' => ['pdo_sqlite', 'openssl'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Bilateral pairing contracts require two isolated SQLite databases and authenticated encryption.',
        ],
        'cooperative_galleries_storage_test.php' => [
            'extensions' => ['pdo_sqlite', 'openssl'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Cooperative persistence contracts use isolated SQLite and authenticated encryption.',
        ],
        'gallery_migration_temporary_files_test.php' => [
            'extensions' => ['zip'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Outgoing migration transfer allocation requires the ZIP extension.',
        ],
        'core_persistence_delegation_test.php' => [
            'extensions' => ['pdo_sqlite'],
            'missing_status' => 'BLOCKED',
            'reason' => 'Core delegation contracts use an isolated in-memory SQLite database.',
        ],
        'session_contention_test.php' => [
            'timeout' => 90,
        ],
        'session_route_contention_test.php' => [
            'timeout' => 180,
        ],
        'gallery_image_move_crash_test.php' => [
            'timeout' => 180,
        ],
        'gallery_edit_concurrency_mysql_test.php' => [
            'timeout' => 180,
        ],
        'admin_operation_keys_http_test.php' => [
            'timeout' => 180,
        ],
        'image_decode_pipeline_test.php' => [
            'extensions' => ['gd'],
            'missing_status' => 'BLOCKED',
            'reason' => 'The image decode pipeline fixture requires PHP GD.',
        ],
        'image_decode_upload_pipeline_test.php' => [
            'extensions' => ['gd'],
            'missing_status' => 'BLOCKED',
            'reason' => 'The classic/prepared server-completion decode fixture requires PHP GD.',
        ],
        'image_decode_imagick_fallback_test.php' => [
            'extensions' => ['gd', 'exif'],
            'missing_status' => 'BLOCKED',
            'reason' => 'The admitted GD/optional-Imagick fallback fixture requires GD and EXIF.',
        ],
        'gallery_workflow_integration_test.php' => [
            'timeout' => 180,
        ],
        // Purpose: Bound the authenticated direct-photo-tag HTTP persistence workflow.
        // Type: integer.
        // Units: seconds.
        // Scope: PHP child deadline for image_quick_tag_workflow_test.php.
        // Consumers: Central audit worker running the shared gallery-workflow fixture suite.
        // Rationale: Allow the disposable fixture bootstrap, three bounded Admin HTTP mutations and teardown while remaining well below the general audit timeout.
        'image_quick_tag_workflow_test.php' => [
            'timeout' => 120,
        ],
        'breadcrumb_workflow_integration_test.php' => [
            'timeout' => 180,
        ],
        // Purpose: Bound the existing full-stack Chromium workflow below the overall audit budget.
        // Type: integer.
        // Units: seconds.
        // Scope: PHP child deadline for the authenticated live Gallery browser regression.
        // Consumers: Central audit worker supervising gallery_workflow_browser_test.php.
        // Rationale: Allow the 240-second browser result window, up to 30 seconds of browser startup, and 30 seconds for shutdown and fixture cleanup.
        'gallery_workflow_browser_test.php' => [
            'timeout' => 300,
        ],
        // Purpose: Bound the isolated public-widget lifecycle browser workflow.
        // Type: integer.
        // Units: seconds.
        // Scope: PHP child deadline for the authenticated public-widget persistence regression.
        // Consumers: Central audit worker supervising public_widget_persistence_browser_test.php.
        // Rationale: Cover 60 seconds for Chromium startup/navigation/DevTools setup, 78 seconds for bounded fullscreen target/input/acknowledgement (including 10 seconds of CDP polling overrun), 35 seconds for the post-interaction result, 20 seconds for both saved Home/Gallery preview checks under one shared deadline, and 30 seconds for shutdown and exact fixture cleanup: 223 seconds, leaving 22 seconds under this 245-second PHP child deadline.
        'public_widget_persistence_browser_test.php' => [
            'timeout' => 245,
        ],
        'thumbnail_format_metadata_consistency_test.php' => [
            'extensions' => ['gd'],
            'missing_status' => 'BLOCKED',
            'reason' => 'The thumbnail metadata fixture requires the PHP GD extension.',
        ],
    ],

    // Explicit registry is intentional. Some Node scripts need arguments or a real browser.
    // Website publication qualifies its own artifact without duplicating CMS regressions.
    'website_tests' => [
        'project_website_test.mjs' => ['browser' => true, 'timeout' => 180],
    ],
    'node_tests' => [
        // Purpose: Fault-inject owned browser process-tree and graceful-close cleanup.
        // Type: integer. Units: seconds. Scope: one isolated Node process-tree fixture.
        // Consumers: central Node regression suite.
        // Rationale: two bounded process-tree fault cases finish within 30 seconds; each verifies exact descendants and teardown classification.
        'headless_browser_fixture_lifecycle_test.mjs' => ['timeout' => 30],
        'gallery_visit_progress_test.mjs' => [],
        // Purpose: Bound the complete claim, consent and revocation browser owner.
        // Type: integer. Units: seconds. Scope: two Chromium viewports and optional Firefox.
        // Consumers: central browser-map child watchdog.
        // Rationale: 240 covers two PHP renders (30), two Chromium startups (60),
        // two result windows (30), Chromium cleanup (24), Firefox version (15),
        // Firefox startup/session (40), Firefox navigation/result (15), driver
        // and profile cleanup (15), plus 21 seconds of scheduling/report overhead.
        // Keep the existing serial barrier so fresh browser processes do not
        // compete with other fixtures for startup resources.
        'app_linking_origin_browser_test.mjs' => [
            'browser' => true, 'php_argument' => true, 'timeout' => 240, 'serial' => true,
        ],
        // Purpose: Repeat the canonical linking browser owner for hosted diagnostics.
        // Type: integer. Units: seconds. Scope: one ten-attempt isolated diagnostic.
        // Consumers: opt-in browser-linking suite only; absent from required browser-map.
        // Rationale: ten serial attempts each have a 245-second child ceiling, with 50 seconds for wrapper reporting.
        'app_linking_origin_browser_repeat_test.mjs' => [
            'browser' => true, 'php_argument' => true, 'timeout' => 2500, 'serial' => true,
            'diagnostic_only' => true,
        ],
        // Bound the real notification panel's two responsive journeys.
        // Type: int. Units: seconds. Scope: two disposable responsive journeys.
        // Consumers: required browser owner. Rationale: 90 includes two browser
        // startups, 15-second bounded fixtures and independent cleanup headroom.
        'gallery_visit_progress_browser_test.mjs' => [
            'browser' => true, 'php_argument' => true, 'timeout' => 90,
        ],
        // Bound Cron Overview browser qualification.
        // Type: int. Units: seconds. Scope: one isolated Chromium fixture.
        // Consumers: central browser suite. Rationale: 90 seconds includes PHP
        // markup rendering, browser startup, deterministic polling and teardown.
        'admin_cron_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        // Bound both telemetry preference and responsive navigation journeys.
        // Type: int. Units: seconds. Scope: one isolated browser owner.
        // Consumers: central browser suite. Value: 90.
        // Rationale: include PHP rendering, two profiles and bounded assertions;
        // request timeout behavior is controlled without a real 15-second wait.
        'admin_telemetry_workspace_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        // Bound two isolated navigation journeys, including reload and storage denial.
        // Type: int. Units: seconds. Scope: one navigation browser fixture.
        // Consumers: central browser-map runner. Rationale: 90 seconds permits
        // two browser startups, viewport changes and independent profile cleanup.
        'admin_navigation_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        // Bound the archive refresh interaction fixture with delayed loopback status responses.
        // Type: integer. Units: seconds. Scope: one isolated Chromium workspace fixture.
        // Consumers: central browser suite. Rationale: 90 seconds covers the
        // delayed request, two poll phases, interaction assertions and teardown.
        'admin_log_export_jobs_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        'admin_log_archive_refresh_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        // Bound two responsive feature journeys with isolated PHP snapshots.
        // Type: int. Units: seconds. Scope: one browser owner invocation.
        // Consumers: central browser suite. Value: 90.
        // Rationale: Includes two Chromium startups, scoped writes and teardown.
        'admin_features_browser_test.mjs' => ['browser' => true, 'timeout' => 90],
        'gallery_publication_local_time_test.mjs' => [],
        'maintenance_center_controls_test.mjs' => [],
        'thumbnail_missing_browser_routing_test.mjs' => [],
        'gallery_consistency_proposals_test.mjs' => [],
        'gallery_consistency_browser_test.mjs' => [],
        'develop_integration_test.mjs' => [],
        // Historical policy fixtures are retained for immutable #490 investigations.
        'develop_log_capacity_test.mjs' => ['diagnostic_only' => true],
        'log_capacity_policy_test.mjs' => ['diagnostic_only' => true],
        'feature_qualification_test.mjs' => [],
        'runtime_plan_admission_test.mjs' => [],
        'integration_status_test.mjs' => [],
        'release_linear_sync_test.mjs' => [],
        'release_delta_test.mjs' => [],
        'coverage_artifacts_test.mjs' => [],
        'release_qualification_record_test.mjs' => [],
        'hosted_release_policy_test.mjs' => [],
        'release_reconciliation_test.mjs' => [],
        'release_origin_test.mjs' => [],
        'linear_release_graph_test.mjs' => [],
        'start_new_release_test.mjs' => [],
        'release_completion_test.mjs' => [
            // Purpose: Bound the complete real-Git release lifecycle regression.
            // Type: int. Units: seconds. Scope: one release completion child process.
            // Consumers: the Node regression runner's per-child deadline.
            // Rationale: Ten isolated Git scenarios and the successor release took 45 seconds
            // on disk-backed Cloud storage; 60 seconds allows measured I/O without changing
            // the Node default or any per-Git-command deadline.
            'timeout' => 60,
        ],
        'release_completion_handoff_test.mjs' => [],
        'release_draft_test.mjs' => [],
        'release_asset_integrity_test.mjs' => [],
        'release_retirement_test.mjs' => [],
        'admin_upload_clipboard_test.mjs' => [],
        'admin_upload_queue_test.mjs' => [],
        'admin_upload_thumbnail_test.mjs' => [],
        'admin_upload_clipboard_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'simbrief_legacy_dispatch_browser_test.mjs' => [],
        // Purpose: Qualify the actual transparent flight overlay in Chromium.
        // Type: integer. Units: seconds. Scope: one isolated loopback browser fixture.
        // Consumers: central browser-map child watchdog.
        // Rationale: Covers fixture startup, rendering, SSE restart and cleanup
        // within one bounded functional regression.
        'winapp_overlay_browser_test.mjs' => ['browser' => true, 'timeout' => 60],
        'admin_setup_wizard_browser_test.mjs' => [],
        'cooperative_gallery_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_cooperative_proposals_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_cooperative_galleries_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_panel_lifecycle_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 120,
        ],
        // Purpose: Bound the cover-star editor-preservation journey as an independent browser owner.
        // Type: integer. Units: seconds. Scope: one isolated Chromium regression.
        // Consumers: central browser-map child watchdog.
        // Rationale: allow 15 seconds of verified startup, 30 seconds for the fixture result, 12 seconds for owned cleanup and report overhead.
        'admin_gallery_cover_stars_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 75,
            'serial' => true,
        ],
        'admin_update_jobs_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_settings_workspace_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_upload_workspace_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_dashboard_workspace_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_trash_confirmation_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_gallery_tree_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'admin_gallery_quick_access_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'admin_gallery_features_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'theme_appearance_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        // Purpose: Capture responsive public description-overlay modes and editor preview.
        // Type: integer. Units: seconds. Scope: one isolated Chromium candidate fixture.
        // Consumers: central browser-map suite and retained browser diagnostics.
        // Rationale: two production-rendered pages, seven deterministic viewport/state captures and cleanup fit within this bound.
        // Purpose: Exercise production full-photo and viewer description editing with scoped identity and responsive captures.
        // Type: integer. Units: seconds. Scope: one isolated Chromium candidate fixture.
        // Consumers: central browser-map runner and retained candidate screenshots.
        // Rationale: fixture rendering, five viewport/state captures, controlled async mutations and native fullscreen fit within 180 seconds.
        'photo_description_editing_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 180,
        ],
        'description_overlay_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 150,
        ],
        // Purpose: Capture production lightbox mode and current-photo overlay behavior.
        // Type: integer. Units: seconds. Scope: one isolated public-view Chromium fixture.
        // Consumers: central browser-map suite and retained candidate screenshots.
        // Rationale: seven mode/photo captures plus actual PHP view rendering and bounded teardown fit within this owner deadline.
        'description_overlay_public_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 150,
        ],
        'theme_media_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'theme_layout_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'theme_language_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'theme_custom_css_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'theme_visual_editor_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'theme_visual_css_draft_model_test.mjs' => [],
        'theme_visual_css_resize_model_test.mjs' => [],
        'gallery_creation_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        // Type: int. Units: seconds. Scope: one component library browser test.
        // Consumers: browser-map. Value: 60. Rationale: render both light/desktop
        // and dark/narrow journeys with screenshots and confined pilot documents.
        'component_library_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        // Bound the production Display layout and isolated switch journey.
        // Type: int. Units: seconds. Scope: one disposable Chromium fixture.
        // Consumers: central browser suite. Value: 60.
        // Rationale: include PHP rendering, responsive frames and owned teardown.
        'gallery_display_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'gallery_tags_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'admin_smart_galleries_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'public_home_creation_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'gallery_picker_browser_test.mjs' => [],
        'frontend_operational_policy_test.mjs' => [],
        'gallery_migration_policy_test.mjs' => [],
        'gallery_report_policy_test.mjs' => [],
        'admin_operation_keys_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'gallery_picker_parent_integration_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'admin_mutation_completion_test.mjs' => [],
        'admin_mutation_stage4_hardening_test.mjs' => [],
        'admin_gallery_title_completion_test.mjs' => [],
        'admin_gallery_title_completion_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        // Bound real view rendering, lazy-read/apply journeys and screenshots.
        // Type: int. Units: seconds. Scope: one disposable Chromium child.
        // Consumers: central browser owner. Rationale: 60 includes PHP render,
        // desktop/narrow review frames and isolated browser teardown.
        'admin_media_renamer_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'public_content_widget_admin_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'public_content_widget_public_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        // Purpose: Bound production Home and Gallery Theme-width browser qualification, including the full layout matrix and Home page-three route.
        // Type: integer.
        // Units: seconds.
        // Scope: Complete Node child, including PHP fixture generation, browser startup/navigation, result polling, and cleanup.
        // Consumers: Central audit worker supervising public_theme_width_composition_browser_test.mjs.
        // Rationale: The 60-second result window covers concurrent Home/Gallery iframe loads, all 56 width/mode layouts with capped animation settling, and Home page-three navigation; the 150-second child leaves 90 seconds for three PHP renders, browser/DevTools startup, profile cleanup and loopback server shutdown.
        'public_theme_width_composition_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 150,
        ],
        'admin_side_panel_created_gallery_refresh_test.mjs' => [],
        'admin_side_panel_delegation_test.mjs' => [],
        'admin_side_panel_gallery_refresh_test.mjs' => [],
        'browser_upload_zip_worker_test.mjs' => [],
        // Type: int. Units: seconds. Scope: complete Chromium upload child.
        // Consumers: browser-map. Rationale: two isolated viewport journeys
        // leave time for bounded transport retries and Chromium teardown.
        'large_file_upload_browser_test.mjs' => ['browser' => true, 'timeout' => 60],
        'gallery_benchmark_runtime_scope_test.mjs' => [],
        'gallery_download_client_test.mjs' => [],
        // Purpose: Bound production PHP-rendered dialog scenarios in two Chromium viewports.
        // Type: integer. Units: seconds. Scope: complete isolated Node child.
        // Consumers: central Node regression owner. Rationale: 90 seconds cover
        //   PHP rendering, two browser startups, bounded journeys, and cleanups.
        'gallery_download_dialog_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 90,
        ],
        'gallery_download_zip_test.mjs' => [
            'temporary_output' => 'gallery-download-test.zip',
        ],
        'gallery_download_zip64_test.mjs' => [
            'temporary_output' => 'gallery-download-zip64-test.zip',
            'slow' => true,
            'timeout' => 90,
        ],
        'lightbox_map_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'public_ux_browser_test.mjs' => [
            'browser' => true,
        ],
        'simbrief_ofp_lightbox_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        // Bound the lightbox race and its independent viewport and HDR sessions.
        // Type: int. Units: seconds. Scope: one complete browser regression.
        // Consumers: central Node/browser runner. Rationale: 120 seconds
        // covers the repeated Chromium launches, navigation and cleanup.
        'lightbox_race_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 120,
        ],
        'lightbox_dev_dashboard_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 60,
        ],
        'breadcrumb_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 60,
        ],
        'lightbox_map_navigation_test.mjs' => [],
        'lightbox_preload_lifecycle_test.mjs' => [],
        'lightbox_navigation_lifecycle_test.mjs' => [],
        'lightbox_resource_lifecycle_test.mjs' => [],
        'lightbox_slideshow_speed_test.mjs' => [],
        // Bound both desktop and narrow music browser sessions in one child.
        // Type: int. Units: seconds. Scope: one local or hosted browser fixture.
        // Consumers: central Node/browser runner. Rationale: allow 120 seconds
        // for two independent starts, interactions, result windows and cleanup.
        'gallery_music_browser_test.mjs' => [
            'browser' => true,
            'timeout' => 120,
        ],
        // Bound the production Music Manager renderer and mutation fixture.
        // Type: int. Units: seconds. Scope: one hosted browser child.
        // Consumers: central browser-map runner. Rationale: 90 seconds covers
        // bounded PHP rendering, one Chromium session, both viewports and teardown.
        'admin_music_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 90,
        ],
        // Bound the nested Media editor's real-view and canonical-write fixture.
        // Type: int. Units: seconds. Scope: one hosted browser child.
        // Consumers: central browser-map runner. Rationale: 90 seconds leaves
        // startup/teardown headroom around the 60-second browser deadline and
        // the bounded PHP renders performed before browser startup.
        'admin_gallery_music_browser_test.mjs' => [
            'browser' => true,
            'php_argument' => true,
            'timeout' => 90,
        ],
        'lightbox_zoom_model_test.mjs' => [],
        'progressive_thumbnail_renderer_test.mjs' => [],
        'public_content_widget_floating_test.mjs' => [],
        'public_content_widget_admin_position_test.mjs' => [],
        'public_search_progressive_test.mjs' => [],
        'telemetry_image_observability_test.mjs' => [],
        'telemetry_photo_lifecycle_test.mjs' => [],
        'telemetry_navigation_timing_test.mjs' => [],
        'telemetry_cache_accounting_test.mjs' => [],
    ],
];

$registry['php_fast_tests'] = $phpRegistry['quick_tests'];
$registry['thumbnail_batch_tests'] = $phpRegistry['thumbnail_batch_tests'];
$registry['gallery_request_tests'] = $phpRegistry['gallery_request_tests'];
// Run the existing candidate preflight before local functional owners. Retain
// each full owner and the complete partitioned WinApp inventory exactly once.
$localCandidatePreflight = $registry['profiles']['candidate-preflight'];
$registry['profiles']['local-integration'] = [
    ...$localCandidatePreflight,
    ...array_values(array_diff(
        array_map(
            static fn(string $suite): string => $suite === 'winapp' ? 'winapp-partitioned' : $suite,
            $registry['profiles']['full'],
        ),
        $localCandidatePreflight,
    )),
];
// Reuse the exact quick profile and append only the isolated feature owner.
$registry['profiles']['thumbnail-batch'] = array_merge(
    $registry['profiles']['quick'], ['thumbnail-batch'],
);
$registry['hosted_full_php_shard_count'] =
    $phpRegistry['hosted_full_php_shard_count'];
$registry['performance_probes'] = require
    __DIR__ . '/audit_performance_registry.php';
$registry['route_performance_probes'] = require
    __DIR__ . '/audit_route_probe_registry.php';
foreach ($phpRegistry['serial_tests'] as $name => $reason) {
    $registry['php_test_requirements'][$name] = array_replace(
        $registry['php_test_requirements'][$name] ?? [],
        ['serial' => true, 'serial_reason' => $reason],
    );
}

return $registry;
