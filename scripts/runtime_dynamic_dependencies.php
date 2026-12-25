<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/runtime_dynamic_dependencies.php
 * Module Type: Development Tool
 * Purpose: Review dynamic dependency sites reachable from runtime route and lifecycle roots.
 * Responsibilities: Reject unreviewed callable-site drift and declare composed callback dependencies.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Tools\RuntimeDynamicDependencies;

require_once __DIR__ . '/cli_guard.php';
\gallery_guard_cli_entrypoint(__FILE__);

require_once __DIR__ . '/runtime_dependencies.php';

use function Gallery\Tools\RuntimeDependencies\scan_files;
use function Gallery\Tools\RuntimeDependencies\build_symbol_index;
use function Gallery\Tools\RuntimeDependencies\read_source_file;
use function Gallery\Tools\RuntimeDependencies\collect_symbol_dependencies;
use function Gallery\Tools\RuntimeDependencies\dependency_closure;

/**
 * Return narrow source declaration roots required by statically opaque callbacks.
 *
 * These names are concrete Gallery functions referenced by string-built callbacks.
 * Optional runtime functions that have no source declaration are intentionally omitted.
 *
 * @return array<string,list<string>> Logical runtime module identifiers mapped to required declarations.
 */
function runtime_dynamic_dependency_additional_roots(): array
{
    $targets = runtime_dynamic_dependency_callback_targets();
    return [
        'updater-work' =>
            $targets['Gallery\\Services\\application_update_job_finalize'],
        'domain-admin-test-runs' =>
            $targets['Gallery\\Services\\admin_test_run_clear_safe_caches'],
    ];
}

/**
 * Return concrete declarations hidden behind string-built callback arrays.
 *
 * @return array<string,list<string>> Dynamic call sites mapped to required source symbols.
 */
function runtime_dynamic_dependency_callback_targets(): array
{
    return [
        'Gallery\\Services\\admin_test_run_clear_safe_caches' => [
            'Gallery\\Services\\admin_storage_statistics_cache_clear',
            'Gallery\\Services\\app_settings_reset_request_cache',
            'Gallery\\Services\\content_localization_reset_request_cache',
            'Gallery\\Services\\schema_inspection_reset_request_cache',
            'Gallery\\Services\\smart_gallery_graph_cache_clear',
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear_diagnostic',
            'Gallery\\Services\\translation_clear_runtime_cache',
        ],
        'Gallery\\Services\\application_update_job_finalize' => [
            'Gallery\\Services\\admin_storage_statistics_cache_clear',
            'Gallery\\Services\\content_localization_reset_request_cache',
            'Gallery\\Services\\db_schema_helper_reset_request_cache',
            'Gallery\\Services\\schema_inspection_reset_request_cache',
            'Gallery\\Services\\smart_gallery_graph_cache_clear',
            'Gallery\\Services\\thumbnail_maintenance_summary_cache_clear',
            'Gallery\\Services\\translation_clear_runtime_cache',
        ],
    ];
}

/**
 * Return reviewed dynamic site identities, without source line numbers.
 *
 * The caller and expression together are the stable contract. A new expression in
 * an existing caller still needs review; line movement does not change this policy.
 * Ordinary object method dispatch is intentionally excluded: source-owned class
 * declarations and their methods are loaded from the statically resolved class
 * reference, while PDO/exception/library methods are runtime object APIs.
 *
 * @return array<string,string> Site signatures mapped to their reviewed disposition.
 */
function runtime_dynamic_dependency_reviewed_sites(): array
{
    // The cache capacity probe is a native disk_free_space closure or an explicit
    // service/fixture provider parameter. No hidden Gallery declaration needs a
    // generated root; request input never selects this callback.
    // Storage observation callbacks are supplied lexically by reviewed call sites.
    // The visibility row lease invokes only trusted local inspection and
    // reconciliation closures supplied by the PHP service or fixture.
    // They run once and add no hidden Gallery roots or user-selected targets.
    // Linking credential factories are lexical closures supplied by the service;
    // schema-inspection overrides are test seams and are null in production.
    // Linked inventory authority is a controller-owned lexical closure; upload
    // lease verification is a service-owned lexical closure around the model
    // guard. Their concrete targets are already statically referenced in those
    // callers; request input cannot select either callback.
    // The opt-in native Server-Timing formatter is a fixed local lexical
    // closure, not a request-selected callback or a hidden runtime module root.
    // Core's passive PDO hook accepts only a proven Closure registered by the
    // trusted native service after server-side opt-in. The scanner excludes
    // this typed local invocation from its unresolved dynamic-site inventory.
    // Settings projections select source-declared entries. Their lexical
    // closures resolve availability and read the statically referenced owners
    // within one projection. Request data supplies no callable targets.
    // Browser original staging invokes only lexical callbacks defined by the
    // authenticated controller and staging service. The checkpoint closure
    // persists bounded evidence and the client never supplies a callable.
    $signatures = <<<'SITES'
    Gallery\Controllers\admin_gallery_discovery_capture_html|variable_callable|$renderer()
    Gallery\Controllers\admin_maintenance_center_json_action|variable_callable|$callback()
    Gallery\Controllers\admin_upload_capture_html|variable_callable|$renderer()
    Gallery\Controllers\smart_gallery_capture_html|variable_callable|$renderer()
    Gallery\Controllers\viewer_collection_capture_html|variable_callable|$renderer()
    Gallery\Controllers\viewer_lifecycle_capture_html|variable_callable|$renderer()
    Gallery\Core\ModuleLoader::observe|variable_callable|$operation()
    Gallery\Core\db|dynamic_class|new $pdoClass
    Gallery\Core\db|variable_callable|$pdoClass()
    Gallery\Core\load_migration_definition|dynamic_callback_argument|is_callable($after)
    Gallery\Core\run_migrations|variable_callable|$after()
    Gallery\Core\storage_observer_call|variable_callable|$callback()
    Gallery\Models\admin_gallery_report_model_image_rows_after_id|variable_callable|$optional()
    Gallery\Models\admin_setup_wizard_model_transaction|variable_callable|$compensate()
    Gallery\Models\admin_setup_wizard_model_transaction|variable_callable|$operation()
    Gallery\Models\gallery_feature_plan_model_transaction|variable_callable|$operation()
    Gallery\Models\gallery_model_visibility_inspect|variable_callable|$inspect()
    Gallery\Models\app_settings_model_set_many_with_activation|variable_callable|$activate()
    Gallery\Models\app_link_model_exchange|variable_callable|$makeTokenHash()
    Gallery\Models\app_link_model_exchange|variable_callable|$makeRefreshHash()
    Gallery\Models\app_link_refresh_model_rotate|variable_callable|$makeHashes()
    Gallery\Models\app_link_model_issue|variable_callable|$makeCodeHash()
    Gallery\Models\music_catalog_model_transaction|variable_callable|$mutation()
    Gallery\Services\music_catalog_commit_mutation|variable_callable|$mutation()
    Gallery\Services\app_linking_inventory_confirm_indexed|variable_callable|$currentGallery()
    Gallery\Services\store_uploaded_gallery_images|variable_callable|$authorizeBeforeStore()
    Gallery\Services\store_uploaded_gallery_images|variable_callable|$afterStore()
    Gallery\Services\store_uploaded_gallery_images|variable_callable|$verifyWriterOwnership()
    Gallery\Services\upload_automation_store_images|variable_callable|$finish()
    Gallery\Services\upload_automation_store_images|variable_callable|$resolveDelegatedGallery()
    Gallery\Models\viewer_account_model_transaction|variable_callable|$operation()
    Gallery\Models\viewer_collection_model_transaction|variable_callable|$operation()
    Gallery\Models\viewer_favourite_model_set|variable_callable|$lockedAccountAllowed()
    Gallery\Models\viewer_lifecycle_model_transaction|variable_callable|$operation()
    Gallery\Models\viewer_registration_model_independent_transaction|variable_callable|$operation()
    Gallery\Models\viewer_registration_model_transaction|variable_callable|$operation()
    Gallery\Models\configuration_audit_model_transaction|variable_callable|$write()
    Gallery\Services\admin_log_archive_register_request_trigger|variable_callable|$loadDependencies()
    Gallery\Services\request_scheduler_register_visit|variable_callable|$loadDependencies()
    Gallery\Services\request_scheduler_snapshot|variable_callable|$loadDependencies()
    Gallery\Services\request_scheduler_execute_owner|variable_callable|$loadDependencies()
    Gallery\Services\admin_mutation_schema_health_statuses|dynamic_callback_argument|is_callable($resolver)
    Gallery\Services\admin_mutation_schema_health_statuses|variable_callable|$resolver()
    Gallery\Services\admin_ordered_gallery_rows|variable_callable|$appendChildren()
    Gallery\Services\admin_presentation_schema_health_statuses|dynamic_callback_argument|is_callable($resolver)
    Gallery\Services\admin_presentation_schema_health_statuses|variable_callable|$resolver()
    Gallery\Services\admin_render_profile_db|variable_callable|$callback()
    Gallery\Services\admin_render_profile_span|variable_callable|$callback()
    Gallery\Services\admin_setup_wizard_apply|dynamic_callback_argument|is_callable($restoreUrl)
    Gallery\Services\admin_setup_wizard_apply|variable_callable|$restoreUrl()
    Gallery\Services\admin_settings_entry|variable_callable|$centralEditable()
    Gallery\Services\admin_settings_entry|variable_callable|$current()
    Gallery\Services\admin_settings_entry|variable_callable|$default()
    Gallery\Services\admin_settings_entry|variable_callable|$key()
    Gallery\Services\admin_settings_entry|variable_callable|$migrationRequired()
    Gallery\Services\admin_settings_entry|variable_callable|$validation()
    Gallery\Services\admin_settings_registry_projection|variable_callable|$browserDefinitions()
    Gallery\Services\admin_settings_registry_projection|variable_callable|$homeGrid()
    Gallery\Services\admin_settings_registry_projection|variable_callable|$pagination()
    Gallery\Services\admin_settings_registry_projection|variable_callable|$selectEntry()
    Gallery\Services\admin_settings_registry_projection|variable_callable|$tagGrid()
    Gallery\Services\admin_storage_refresh_with_lock|variable_callable|$operation()
    Gallery\Services\admin_storage_refresh_measure|variable_callable|$callback()
    Gallery\Services\admin_test_run_clear_safe_caches|dynamic_function_exists|function_exists(dynamic)
    Gallery\Services\admin_test_run_clear_safe_caches|variable_callable|$callback()
    Gallery\Services\admin_test_run_create|variable_callable|$callback()
    Gallery\Services\admin_test_run_create|variable_callable|$phase()
    Gallery\Services\app_linking_passive_header|variable_callable|$format()
    Gallery\Services\app_linking_recovery_probe|variable_callable|$currentGallery()
    Gallery\Services\application_autoupdate_maybe_run|variable_callable|$loadDependencies()
    Gallery\Services\application_update_background_chain_deliver|variable_callable|$deliver()
    Gallery\Services\application_update_cache_blocking_job_diagnostic|variable_callable|$read()
    Gallery\Services\application_update_job_finalize|dynamic_function_exists|function_exists(dynamic)
    Gallery\Services\application_update_job_finalize|variable_callable|$callback()
    Gallery\Services\application_update_request_schedule|variable_callable|$readReceipt()
    Gallery\Services\application_update_request_schedule|variable_callable|$timestamp()
    Gallery\Services\application_update_release_files|variable_callable|$priority()
    Gallery\Services\browser_thumbnail_rebuild_stream_file_payload|variable_callable|$emit()
    Gallery\Services\browser_thumbnail_rebuild_stream_source_zip|variable_callable|$emit()
    Gallery\Services\browser_thumbnail_rebuild_stream_source_zip|variable_callable|$writeEntry()
    Gallery\Services\browser_upload_large_file_access|variable_callable|$operation()
    Gallery\Services\browser_upload_large_file_finalize|variable_callable|$finalizer()
    Gallery\Services\browser_upload_large_file_with_lock|variable_callable|$operation()
    Gallery\Services\browser_upload_register_staged_image|variable_callable|$checkpoint()
    Gallery\Services\cache_lifecycle_checkpoint_capacity|variable_callable|$probe()
    Gallery\Services\cache_lifecycle_with_lock|variable_callable|$operation()
    Gallery\Services\content_translation_rows|dynamic_callback_argument|is_callable($contentLocalizationLoaderForTests)
    Gallery\Services\content_translation_rows|variable_callable|$contentLocalizationLoaderForTests()
    Gallery\Services\custom_css_visual_preview_css_has_imports|variable_callable|$decodeIdentifier()
    Gallery\Models\photo_upload_operation_registration_transaction|variable_callable|$register()
    Gallery\Services\gallery_upload_install_staged_original|variable_callable|$checkpoint()
    Gallery\Services\upload_automation_store_photo_operation|variable_callable|$authorized()
    Gallery\Services\database_maintenance_cleanup_rules|variable_callable|$addOrphan()
    Gallery\Services\database_maintenance_migration_audit|variable_callable|$appendObject()
    Gallery\Services\database_maintenance_migration_audit|variable_callable|$touchTable()
    Gallery\Services\database_maintenance_table_policies|variable_callable|$derived()
    Gallery\Services\database_maintenance_table_policies|variable_callable|$protected()
    Gallery\Services\flight_map_each_csv_row|variable_callable|$callback()
    Gallery\Services\gallery_benchmark_media_request_finish|variable_callable|$duration()
    Gallery\Services\gallery_benchmark_request_trace_snapshot|variable_callable|$duration()
    Gallery\Services\gallery_benchmark_update_log|variable_callable|$callback()
    Gallery\Services\gallery_editor_unique_slug|variable_callable|$collision()
    Gallery\Services\gallery_effective_gps_map_enabled|variable_callable|$galleryLookup()
    Gallery\Services\gallery_image_move_execute_files|variable_callable|$checkpoint()
    Gallery\Services\gallery_attachment_usage_background_start|variable_callable|$dispatch()
    Gallery\Services\gallery_attachment_usage_background_run|variable_callable|$dispatch()
    Gallery\Services\gallery_legacy_allows_gps_maps|variable_callable|$galleryLookup()
    Gallery\Services\gallery_migration_package_plan|variable_callable|$flush()
    Gallery\Services\gallery_move_images_locked|dynamic_callback_argument|is_callable($options)
    Gallery\Services\gallery_move_images_locked|variable_callable|$checkpoint()
    Gallery\Services\gallery_public_path_assignments|variable_callable|$buildPath()
    Gallery\Services\gallery_publication_request|variable_callable|$load()
    Gallery\Services\image_decode_gd_path_result|dynamic_function_exists|function_exists(dynamic)
    Gallery\Services\legacy_download_artifact_cache_status_for_path|variable_callable|$probe()
    Gallery\Services\maintenance_center_analysis_step_unlocked|dynamic_callback_argument|is_callable($analyzer)
    Gallery\Services\maintenance_center_analysis_step_unlocked|variable_callable|$analyzer()
    Gallery\Services\maintenance_center_execution_step_unlocked|dynamic_callback_argument|is_callable($executor)
    Gallery\Services\maintenance_center_execution_step_unlocked|variable_callable|$executor()
    Gallery\Services\maintenance_center_load_task_dependencies|variable_callable|$loadDependencies()
    Gallery\Services\maintenance_center_expand_selection|variable_callable|$expand()
    Gallery\Services\maintenance_center_registry_order|variable_callable|$visit()
    Gallery\Services\pagination_page_url|variable_callable|$urlBuilder()
    Gallery\Services\public_render_profile_db|variable_callable|$callback()
    Gallery\Services\public_render_profile_span|variable_callable|$callback()
    Gallery\Services\public_render_profile_with_thumbnail_purpose|variable_callable|$callback()
    Gallery\Services\public_visual_preview_inherit_referrer_context|variable_callable|$normalizeOrigin()
    Gallery\Services\schema_inspection_column_definition_contains|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_column_definition_contains|variable_callable|$override()
    Gallery\Services\schema_inspection_column_exact|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_column_exact|variable_callable|$override()
    Gallery\Services\schema_inspection_column_nullable|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_column_nullable|variable_callable|$override()
    Gallery\Services\schema_inspection_execute_query|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_execute_query|variable_callable|$override()
    Gallery\Services\schema_inspection_foreign_key_exact|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_foreign_key_exact|variable_callable|$override()
    Gallery\Services\schema_inspection_index_exact|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_index_exact|variable_callable|$override()
    Gallery\Services\schema_inspection_prime_table_snapshots|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_table_engine|dynamic_callback_argument|is_callable($override)
    Gallery\Services\schema_inspection_table_engine|variable_callable|$override()
    Gallery\Services\simbrief_description_build_localized_markdown|variable_callable|$replace()
    Gallery\Services\site_maintenance_process_cleanup_step|variable_callable|$run()
    Gallery\Services\site_maintenance_register_request_trigger|variable_callable|$loadDependencies()
    Gallery\Services\site_maintenance_register_cache_trigger|variable_callable|$loadDependencies()
    Gallery\Services\site_maintenance_register_attachment_usage_trigger|variable_callable|$loadDependencies()
    Gallery\Services\site_maintenance_run_cleanup_operation|variable_callable|$callback()
    Gallery\Services\site_maintenance_with_lock|variable_callable|$callback()
    Gallery\Services\theme_background_with_writer_lock|variable_callable|$operation()
    Gallery\Services\site_url_mutate_config_source|variable_callable|$mutator()
    Gallery\Services\smart_gallery_map_query_context|variable_callable|$lookup()
    Gallery\Services\smart_gallery_presentation_master_status|variable_callable|$capabilityEnabled()
    Gallery\Services\upload_automation_with_gallery_lock|variable_callable|$callback()
    Gallery\Services\viewer_authenticate_password|variable_callable|$failure()
    Gallery\Services\viewer_email_change_request_start|variable_callable|$failure()
    Gallery\Services\viewer_password_reset_request|variable_callable|$result()
    Gallery\Services\viewer_reauthentication_status|variable_callable|$failure()
    Gallery\Services\viewer_registration_verification_resend_deliver_locked|variable_callable|$deliver()
    Gallery\Services\viewer_registration_verification_resend_prepare|variable_callable|$empty()
    Gallery\Services\weighted_tag_suggestions_for_gallery|variable_callable|$addRows()
    Gallery\Services\navigation_data_navigraph_exchange_code|variable_callable|$postForm()
    Gallery\Views\admin_gallery_report_table|dynamic_callback_argument|is_callable($column)
    Gallery\Views\view_telemetry_export_table|dynamic_callback_argument|is_callable($column)
    SITES;

    $reviewed = [];
    foreach (explode("\n", $signatures) as $signature) {
        $signature = trim($signature);
        if ($signature === '') {
            continue;
        }
        $reviewed[$signature] = match (true) {
            // The private observer receives only constructor/load closures that
            // invoke this same loader's validation, planning or execution.
            // No request-selected callable or hidden Gallery root is accepted.
            $signature === 'Gallery\\Core\\ModuleLoader::observe'
                . '|variable_callable|$operation()'
                => 'module-loader:private-lexical-operation-no-module-edge',
            str_contains($signature, '|dynamic_class|'),
            str_starts_with($signature, 'Gallery\\Core\\db|variable_callable|'),
                => 'runtime-class:PDO-driver-from-config',
            str_contains($signature, 'cms_route_from_request|')
                => 'injected-module-loader:routing-paths',
            // The scheduler supplies named bounded receipt and timestamp readers.
            // Neither callback loads modules or accepts a request-selected target.
            str_starts_with($signature, 'Gallery\\Services\\application_update_request_schedule|')
                => 'scheduler:passive-receipt-and-clock-no-module-edge',
            str_contains($signature, 'application_autoupdate_maybe_run|'),
            // Scheduler loaders accept only literal reviewed lifecycle IDs;
            // explicit roots retain the passive and execution entrypoints.
            str_contains($signature, 'request_scheduler_'),
            // Publication receives the kernel loader and passes only the
            // literal site-maintenance-work owner after its indexed due check.
            str_contains($signature, 'gallery_publication_request|'),
            str_contains(
                $signature,
                'site_maintenance_register_request_trigger|',
            ),
            str_contains(
                $signature,
                'site_maintenance_register_cache_trigger|',
            ),
            str_contains(
                $signature,
                'site_maintenance_register_attachment_usage_trigger|',
            ),
            str_contains(
                $signature,
                'admin_log_archive_register_request_trigger|',
            ),
                => 'injected-module-loader:explicit-module-id',
            // Only lexical callbacks from the public trigger and private
            // controller supply the configured-origin ticket transport. The
            // caller graph retains that concrete transport; input cannot pick
            // a callable, URL, module or maintenance mode.
            str_contains(
                $signature,
                'gallery_attachment_usage_background_start|',
            ),
            str_contains(
                $signature,
                'gallery_attachment_usage_background_run|',
            )
                => 'injected-media-ticket-transport:configured-installation-origin',
            str_contains(
                $signature,
                'maintenance_center_load_task_dependencies|',
            )
                => 'injected-module-loader:maintenance-center-task-worker',
            str_contains($signature, 'application_update_job_finalize|')
                => 'string-callbacks:required-updater-cache-roots',
            str_contains($signature, 'admin_test_run_clear_safe_caches|')
                => 'string-callbacks:required-diagnostic-cache-roots',
            str_contains(
                $signature,
                'app_settings_model_set_many_with_activation|',
            )
                => 'settings-model:transaction-activation-callback',
            // The catalog service supplies lexical closures after schema and
            // revision validation. Request data cannot select a callable; the
            // compiler follows concrete calls inside each service closure.
            str_contains($signature, 'music_catalog_model_transaction|'),
            str_contains($signature, 'music_catalog_commit_mutation|')
                => 'music-catalog-model:revision-locked-domain-mutation',
            str_contains($signature, 'theme_background_with_writer_lock|')
                => 'theme-background-service:exclusive-writer-lock-operation',
            str_contains(
                $signature,
                'custom_css_visual_preview_css_has_imports|',
            )
                => 'custom-css-preview:local-escape-decoder-no-module-edge',
            str_contains(
                $signature,
                'public_visual_preview_inherit_referrer_context|',
            )
                => 'visual-preview-referrer:local-origin-normalizer-no-module-edge',
            str_contains($signature, 'image_decode_gd_path_result|')
                => 'runtime-function:optional-gd-decoder',
            str_contains($signature, 'navigation_data_navigraph_exchange_code|')
                => 'injected-oauth-transport:default-http-post-remains-static',
            str_contains(
                $signature,
                'application_update_cache_blocking_job_diagnostic|',
            )
                => 'updater-gc:local-bounded-json-reader-no-module-edge',
            str_contains($signature, 'cache_lifecycle_with_lock|')
                => 'cache-lifecycle:caller-owned-static-operation-closure',
            default => 'caller-owned-or-local-callback:no-module-edge',
        };
    }
    return $reviewed;
}

/**
 * Build the reachable unresolved dynamic-site inventory for route and lifecycle roots.
 *
 * @param string $root Absolute repository root.
 * @return list<array{caller:string,kind:string,expression:string,line:int}> Stable-site inventory with diagnostic line numbers.
 */
function runtime_dynamic_dependency_sites(string $root): array
{
    $files = scan_files($root, ['app']);
    $indexed = build_symbol_index($files);
    $symbols = $indexed['symbols'];
    $policy = require __DIR__ . '/runtime_module_roots.php';
    $dependencies = [];
    foreach ($indexed['perFile'] as $path => $declarations) {
        if ($declarations === []) {
            continue;
        }
        $parsed = read_source_file($root . '/' . $path, $root);
        foreach ($declarations as $symbol) {
            if (!in_array($symbol['kind'], ['function', 'method'], true)) {
                continue;
            }
            $analysis = collect_symbol_dependencies($parsed, $symbol, $symbols);
            $deferred = array_map(
                'strtolower',
                $policy['deferred_calls'][$symbol['name']] ?? [],
            );
            $edges = array_values(array_filter(
                $analysis['edges'],
                static fn(array $edge): bool => !in_array(
                    strtolower($edge['target']),
                    $deferred,
                    true,
                ),
            ));
            $dependencies[$symbol['id']] = [
                'edges' => $edges,
                'unresolved' => $analysis['unresolved'],
            ];
        }
    }

    return runtime_dynamic_dependency_sites_from_graph(
        $root,
        $files,
        $symbols,
        $dependencies,
        $policy['modules'],
    );
}

/**
 * Review every route/lifecycle root against an already analyzed application dependency graph.
 *
 * The compiler supplies its own complete graph so freshness checking does not tokenize
 * and analyze the same application twice. Standalone review builds that graph above.
 *
 * @param string $root Absolute source checkout root.
 * @param array<string,array<string,mixed>> $files Parsed application file metadata keyed by repository-relative path.
 * @param array<string,array<string,mixed>> $symbols Complete indexed declarations keyed by normalized symbol identity.
 * @param array<string,array{edges:list<array<string,mixed>>,unresolved:list<array<string,mixed>>}> $dependencies Analyzed function/method edges and unresolved sites keyed by symbol identity.
 * @param array<string,list<string>> $moduleRoots Reviewed lifecycle module names mapped to declaration roots.
 * @return list<array{caller:string,kind:string,expression:string,line:int}> All reachable unresolved sites with stable ordering and diagnostic source lines.
 */
function runtime_dynamic_dependency_sites_from_graph(
    string $root,
    array $files,
    array $symbols,
    array $dependencies,
    array $moduleRoots,
): array {
    $dispatch = (string) file_get_contents($root
        . '/app/bootstrap/dispatch.php');
    if (
        preg_match('/\$routes\s*=\s*\[(.*?)\n\s*\];/s', $dispatch, $routeBlock)
        !== 1
    ) {
        throw new \RuntimeException(
            'Canonical route table is unavailable to the dynamic-site review.',
        );
    }
    preg_match_all(
        "/'([a-z][a-z0-9_]*)'\\s*=>\\s*'([^']+)'/",
        $routeBlock[1],
        $pairs,
        PREG_SET_ORDER,
    );
    $roots = [];
    foreach ($pairs as $pair) {
        $roots[] = ltrim(str_replace('\\\\', '\\', $pair[2]), '\\');
    }
    $roots[] = 'Gallery\\Controllers\\cms_not_found';
    foreach ($moduleRoots as $entrypoints) {
        foreach ($entrypoints as $entrypoint) {
            $roots[] = ltrim($entrypoint, '\\');
        }
    }

    $sites = [];
    foreach (array_unique($roots) as $start) {
        $closure = dependency_closure($start, $symbols, $dependencies, $files);
        foreach ($closure['unresolved'] as $site) {
            $kind = (string) ($site['kind'] ?? '');
            if (!in_array(
                $kind,
                [
                    'variable_callable',
                    'dynamic_callback_argument',
                    'dynamic_function_exists',
                    'dynamic_class',
                ],
                true,
            )) {
                continue;
            }
            $caller = (string) ($site['symbol'] ?? '');
            $expression = (string) ($site['expression'] ?? '');
            $signature = $caller . '|' . $kind . '|' . $expression;
            $sites[$signature] = [
                'caller' => $caller,
                'kind' => $kind,
                'expression' => $expression,
                'line' => (int) ($site['line'] ?? 0),
            ];
        }
    }
    ksort($sites, SORT_STRING);
    return array_values($sites);
}

/**
 * Compare reachable dynamic sites against the reviewed signatures.
 *
 * @param list<array{caller:string,kind:string,expression:string,line:int}> $sites Current scanner results.
 * @return array{unexpected:list<string>,stale:list<string>} Added and no-longer-reachable signatures.
 */
function runtime_dynamic_dependency_policy_drift(array $sites): array
{
    $actual = [];
    foreach ($sites as $site) {
        $actual[] =
            $site['caller'] . '|' . $site['kind'] . '|' . $site['expression'];
    }
    $expected = runtime_dynamic_dependency_reviewed_sites();
    return [
        'unexpected' => array_values(array_diff(
            $actual,
            array_keys($expected),
        )),
        'stale' => array_values(array_diff(array_keys($expected), $actual)),
    ];
}

/**
 * Find string-built callback targets that have no source declaration.
 *
 * @param string $root Absolute repository root.
 * @return array<string,list<string>> Callers mapped to missing target declarations.
 */
function runtime_dynamic_dependency_missing_targets(string $root): array
{
    $files = scan_files($root, ['app']);
    $symbols = build_symbol_index($files)['symbols'];
    $missing = [];
    foreach (runtime_dynamic_dependency_callback_targets() as $caller => $targets) {
        foreach ($targets as $target) {
            if (!isset($symbols[strtolower(ltrim($target, '\\'))])) {
                $missing[$caller][] = $target;
            }
        }
    }
    return $missing;
}

/**
 * Print the reachable dynamic-site review or verify its checked-in signatures.
 *
 * @param list<string> $arguments Optional --discover mode to print current signatures.
 * @return int Exit status for valid policy or newly discovered/stale sites.
 */
function main(array $arguments): int
{
    if ($arguments !== [] && $arguments !== ['--discover']) {
        fwrite(
            STDERR,
            "Usage: php scripts/runtime_dynamic_dependencies.php [--discover]\n",
        );
        return 2;
    }
    $sites = runtime_dynamic_dependency_sites(dirname(__DIR__));
    if ($arguments === ['--discover']) {
        foreach ($sites as $site) {
            fwrite(
                STDOUT,
                $site['caller']
                    . '|'
                    . $site['kind']
                    . '|'
                    . $site['expression']
                    . "\n",
            );
        }
        return 0;
    }
    $drift = runtime_dynamic_dependency_policy_drift($sites);
    $missingTargets = runtime_dynamic_dependency_missing_targets(dirname(
        __DIR__,
    ));
    if (
        $drift['unexpected'] !== []
        || $drift['stale'] !== []
        || $missingTargets !== []
    ) {
        foreach ($drift['unexpected'] as $signature) {
            fwrite(
                STDERR,
                'Unreviewed runtime dynamic dependency: ' . $signature . "\n",
            );
        }
        foreach ($drift['stale'] as $signature) {
            fwrite(
                STDERR,
                'Stale runtime dynamic dependency review: ' . $signature . "\n",
            );
        }
        foreach ($missingTargets as $caller => $targets) {
            foreach ($targets as $target) {
                fwrite(
                    STDERR,
                    'Missing explicit dynamic callback target: '
                        . $caller
                        . ' -> '
                        . $target
                        . "\n",
                );
            }
        }
        return 1;
    }
    fwrite(
        STDOUT,
        'Runtime dynamic dependency review current: '
            . count($sites)
            . " reachable sites.\n",
    );
    return 0;
}

if (
    isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
    try {
        exit(main(array_slice($argv, 1)));
    } catch (\Throwable $exception) {
        fwrite(
            STDERR,
            'Runtime dynamic dependency review failed: '
                . $exception->getMessage()
                . "\n",
        );
        exit(1);
    }
}
