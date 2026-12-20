<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_php_registry.php
 * Module Type: Audit Configuration
 * Purpose: Defines curated PHP feedback and exclusive regression exceptions.
 * Responsibilities:
 *   - Keep development coverage explicit and independent of historical timings
 *   - Define deterministic hosted FULL PHP shard count centrally
 *   - Document shared-resource and timing-sensitive process isolation
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 * Last Updated: 2026-10-15
 */

declare(strict_types=1);

return [
    // Purpose: Bound the deterministic hosted FULL PHP regression partition.
    // Type: integer.
    // Units: shards.
    // Scope: Hosted FULL PHP regression owners only; accepted one-based indices are 1 through this count.
    // Consumers: scripts/audit.php and scripts/gallery_workflow_run.php.
    // Rationale: Four isolated owners preserve bounded per-run process pools while splitting the complete central test registry.
    'hosted_full_php_shard_count' => 4,

    // Targeted request-path regressions remain ordinary FULL-discovered children.
    // This list is the sole focused selector; workflows never duplicate its names.
    'gallery_request_tests' => [
        'audit_runner_test.php',
        'gallery_http_compare_cookie_test.php',
        'gallery_workflow_safety_test.php',
        'gallery_workflow_integration_test.php',
        'configuration_audit_database_test.php',
        'feature_policy_core_test.php',
        'feature_policy_adapters_test.php',
        'feature_policy_admin_test.php',
        'feature_policy_inventory_test.php',
        'feature_policy_stage13_contract_test.php',
        'app_linking_security_test.php',
        'ai_image_analysis_claim_test.php',
        'thumbnail_source_identity_test.php',
        'thumbnail_identity_lookup_budget_test.php',
        'thumbnail_format_metadata_consistency_test.php',
        'public_thumbnail_markup_test.php',
        'public_thumbnail_rendering_model_test.php',
        'public_media_url_rewrite_test.php',
        'url_rewrite_settings_test.php',
        'updater_safety_model_test.php',
        'updater_recovery_test.php',
        'activation_maintenance_response_test.php',
        'updater_resumable_state_machine_test.php',
        'smart_gallery_rules_test.php',
        'smart_gallery_map_scaling_test.php',
        'smart_gallery_public_contract_test.php',
        'smart_gallery_source_map_hardening_test.php',
        'admin_log_archive_admission_test.php',
        'admin_log_archive_catalog_test.php',
        'admin_log_archive_legacy_exact_ids_test.php',
        'admin_log_archive_maintenance_test.php',
        'admin_log_archive_orphans_test.php',
        'admin_log_archive_pipeline_test.php',
        'admin_log_archive_retention_test.php',
        'admin_log_export_selection_test.php',
        'admin_log_incident_test.php',
        'admin_log_scaling_test.php',
        'telemetry_database_observer_contract_test.php',
        'telemetry_storage_compaction_database_test.php',
        'admin_test_run_feature_test.php',
        'admin_test_run_v11_test.php',
        'request_session_helpers_test.php',
        'session_context_test.php',
        'session_route_contention_test.php',
        'gallery_access_schema_policy_test.php',
        'schema_inspection_model_test.php',
        'presentation_schema_policy_test.php',
        'music_catalog_title_policy_test.php',
        'music_catalog_database_test.php',
        'nsfw_schema_policy_test.php',
        'runtime_dependencies_test.php',
        'runtime_module_plan_test.php',
        'module_split_path_resolution_test.php',
        'media_renamer_database_preview_test.php',
        'media_renamer_staging_test.php',
        'gallery_edit_concurrency_mysql_test.php',
        'gallery_pdf_conversion_lifecycle_test.php',
    ],

    // The feature profile owns these focused cases; FULL discovers them normally.
    'thumbnail_batch_tests' => [
        'app_linking_thumbnail_batch_test.php',
        'app_linking_thumbnail_batch_stream_test.php',
    ],

    // Exercise orchestration, fail-closed storage, mutation and authorized media paths.
    // Full/release still discover every standalone PHP regression test.
    'quick_tests' => [
        'audit_runner_test.php',
        'cli_http_boundary_test.php',
        'production_file_policy_test.php',
        'updates_path_safety_test.php',
        'database_engine_contract_test.php',
        'mvc_architecture_boundaries_test.php',
        'mvc_pdo_provenance_test.php',
        'session_context_test.php',
        'request_session_helpers_test.php',
        'request_https_proxy_test.php',
        'source_contract_debt_ratchet_test.php',
        'policy_constants_changes_test.php',
        'policy_constants_cli_base_test.php',
        'runtime_kernel_test.php',
        'runtime_dependencies_test.php',
        'runtime_route_probe_test.php',
        // Complete compilation and both loaders for every module belong to full/release.
        'runtime_plan_ratchet_test.php',
        'module_split_path_resolution_test.php',
        'feature_policy_core_test.php',
        'feature_policy_adapters_test.php',
        'auth_schema_policy_test.php',
        'gallery_access_schema_policy_test.php',
        'nsfw_schema_policy_test.php',
        'mutation_schema_policy_test.php',
        'presentation_schema_policy_test.php',
        'mutation_response_contract_test.php',
        'admin_operation_keys_test.php',
        'admin_side_panel_gallery_mutation_test.php',
        'gallery_public_paths_test.php',
        'gallery_description_links_render_test.php',
        'upload_writer_ownership_test.php',
        'image_decode_upload_pipeline_test.php',
        'public_thumbnail_markup_test.php',
        'public_thumbnail_rendering_model_test.php',
        'breadcrumb_component_test.php',
        'breadcrumb_gallery_settings_test.php',
        'breadcrumb_theme_settings_test.php',
        'thumbnail_source_identity_test.php',
        'thumbnail_format_metadata_consistency_test.php',
        'simbrief_ofp_public_http_test.php',
        'lightbox_zoom_integration_test.php',
        'lightbox_zoom_lifecycle_test.php',
        'lightbox_zoom_quality_candidates_test.php',
        'lightbox_zoom_quality_indicator_test.php',
        'lightbox_zoom_quality_lifecycle_test.php',
        'lightbox_zoom_quality_rendering_test.php',
        'lightbox_zoom_translation_test.php',
        'updater_safety_model_test.php',
    ],
    // Exclusive means drain active jobs, run alone, then resume parallel dispatch.
    'serial_tests' => [
        'admin_log_archive_crash_recovery_test.php' => 'Starts and hard-kills owned PHP workers at deterministic publication and database receipt boundaries.',
        'admin_log_archive_scheduler_database_test.php' => 'Runs up to 1600 fresh scheduler processes, a concurrent insert owner and exact timing assertions against its private archive root and database.',
        'admin_log_export_job_load_test.php' => 'Temporarily seeds 200,000 rows in the shared disposable database and checks individual export duration and artifact bounds.',
        'activation_maintenance_response_test.php' => 'Starts an owned loopback server and interrupts a separate PHP activation worker under a file barrier.',
        'updater_recovery_test.php' => 'Starts an independent updater contention worker against an owned temporary root and private database; isolate nested-process admission.',
        'cli_http_boundary_test.php' => 'Starts bounded isolated PHP and Apache HTTP children; exclusive execution prevents nested server/process contention.',
        'simbrief_ofp_public_http_test.php' => 'Starts a disposable loopback PHP HTTP server; run alone to avoid nested HTTP-child contention.',
        'installer_first_install_test.php' => 'Starts a config-free HTTP installation and runs the complete migration chain in its own disposable database; exclusive execution prevents nested server contention.',
        'database_engine_contract_test.php' => 'Checks a migrated vote constraint inside a rolled-back transaction in the externally supplied disposable database; exclusive execution prevents fixture mutation overlap.',
        'ai_image_analysis_claim_test.php' => 'Replaces and expires owned AI claim rows in the disposable workflow database. Exclusive execution isolates its exact ownership and metadata assertions.',
        'gallery_attachment_storage_database_test.php' => 'Changes derived attachment totals inside a rolled-back transaction in the shared disposable database; serialize against gallery mutations.',
        'app_linking_database_test.php' => 'Creates and removes an owned Admin and linking grants in the shared disposable database; serialize against related mutations.',
        'app_linking_gallery_detail_test.php' => 'Creates and removes an owned Admin, gallery and scoped grants in the shared disposable database; serialize against gallery mutations.',
        'app_linking_gallery_create_owner_test.php' => 'Creates and removes owned galleries and ledger claims in the shared disposable database and filesystem; serialize against gallery mutations.',
        'app_linking_gallery_create_post_mkdir_test.php' => 'Exercises a real permission failure against the shared disposable database and gallery root; serialize against gallery mutations.',
        'music_catalog_database_test.php' => 'Commits revisioned catalog operations in the explicitly supplied shared disposable workflow database and restores its owned rows/settings; serialize against gallery and catalog writers.',
        'music_repository_database_test.php' => 'Commits central music assets and gallery assignments in the explicitly owned disposable database, with tracked private file identities; serialize against catalog, gallery and attachment writers.',
        'runtime_module_plan_test.php' => 'Compiles the dependency inventory and runs its own bounded four-worker module fixtures; exclusive execution avoids nested pool contention.',
        'audit_runner_test.php' => 'Runs its own bounded scheduler fixtures and timeout children; isolation prevents nested-pool oversubscription.',
        'patch_notes_ai_evidence_test.php' => 'Runs nested Git evidence children and forced timeout cleanup against an owned repository; isolation prevents nested-process contention.',
        'session_contention_test.php' => 'Measures lock acquisition and request timing; concurrent regression CPU load changes its control measurements.',
        'session_route_contention_test.php' => 'Measures actual-route session contention and mutates the shared disposable workflow fixture.',
        'smart_gallery_map_scaling_test.php' => 'Measures growing SQL scopes and rolls back the disposable database rows before any sibling runs.',
        'route_navdata_background_test.php' => 'Acquires the repository cache/navdata-update.lock shared with the navdata importer.',
        'admin_updates_ui_test.php' => 'Optional preview output uses the fixed repository cache/admin-updates-ui-preview.html path.',
        'updater_resumable_state_machine_test.php' => 'Exercises real repository cache/updates/jobs paths and cleanup alongside updater fixture state.',
        'admin_operation_keys_http_test.php' => 'Mutates the externally supplied shared disposable HTTP/database workflow fixture.',
        'configuration_audit_database_test.php' => 'Temporarily changes app settings and audit state on the shared disposable HTTP and database fixture.',
        'public_content_widget_db_workflow_test.php' => 'Mutates the shared widget table and checks its exact baseline row count in the disposable workflow database.',
        'public_content_widget_admin_http_workflow_test.php' => 'Uses separate authenticated sessions to mutate the shared widget table in the disposable HTTP/database workflow fixture.',
        'gallery_edit_concurrency_mysql_test.php' => 'Runs competing writers against the externally supplied shared disposable HTTP/database fixture.',
        'gallery_image_move_crash_test.php' => 'Kills its own mutation workers and repairs shared disposable database and gallery state.',
        'gallery_workflow_browser_test.php' => 'Uses the externally supplied shared disposable HTTP/database fixture; serialize its live Chromium session against fixture mutations.',
        'public_widget_persistence_browser_test.php' => 'Publishes and deletes a token-owned widget in the shared disposable HTTP/database fixture; isolate its real Chromium session from parallel widget mutations.',
        'gallery_workflow_integration_test.php' => 'Authenticated workflows mutate the externally supplied shared disposable HTTP/database fixture.',
        'image_quick_tag_workflow_test.php' =>
            'Authenticated quick-tag workflows temporarily change the shared disposable '
            . 'HTTP/database fixture; serialize with other gallery mutations.',
        'public_visual_preview_workflow_test.php' => 'Preview requests and temporary visibility states use the externally supplied disposable HTTP/database fixture.',
        'theme_visual_background_workflow_test.php' => 'Composite CSS and Theme background HTTP saves mutate the externally supplied disposable HTTP/database and filesystem fixture.',
        'breadcrumb_workflow_integration_test.php' => 'Breadcrumb Theme/gallery saves and Trash restore mutate the shared disposable HTTP/database fixture.',
        'content_language_workflow_integration_test.php' => 'Language, translation, and favorite-navigation assertions temporarily mutate the shared disposable HTTP/database fixture.',
        'viewer_phase07_mysql_concurrency_test.php' => 'Runs nested writers against the common explicitly supplied MySQL test database.',
    ],
];
