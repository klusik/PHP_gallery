<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/bootstrap/dispatch.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Owns the route-to-controller table, feature-gated route checks, and controller dispatch.
 *
 * Responsibilities:
 *   - Support shared project infrastructure
 *   - Keep behavior compatible with existing controllers and services
 *   - Avoid unnecessary coupling to presentation code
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
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Core;

use Gallery\Services\PublicSchemaPolicyUnavailableException;
use function Gallery\Controllers\cms_not_found;
use function Gallery\Controllers\cms_public_schema_unavailable;
use function Gallery\Services\feature_flag_disabled_route_decision;
use function Gallery\Services\feature_flag_route_enabled;
use function Gallery\Services\gallery_access_assert_public_policy_available;
use function Gallery\Services\gallery_visibility_assert_public_policy_available;
use function Gallery\Services\nsfw_guard_assert_public_policy_available;
use function Gallery\Services\seo_request_guard_route_robots_header_value;
use function Gallery\Services\t;
use function Gallery\Services\translation_active_language;
use function Gallery\Views\view_render_feature_disabled_admin;
use function Gallery\Views\view_render_not_found;

/**
 * Return canonical procedural handlers without loading their implementations.
 *
 * @return array<string,string> Existing page-to-handler route map.
 */
function cms_route_handlers(): array
{
    // Variable $routes stores this steps working value.
    $routes = [
        'admin_cooperative_galleries' => '\\Gallery\\Controllers\\cms_admin_cooperative_galleries',
        'cooperative_peer_api' => '\\Gallery\\Controllers\\cms_cooperative_peer_api',
        'cooperative_gallery' => '\\Gallery\\Controllers\\cms_cooperative_gallery',
        'cooperative_content_api' => '\\Gallery\\Controllers\\cms_cooperative_content_api',
        'cooperative_media' => '\\Gallery\\Controllers\\cms_cooperative_media',
        'cooperative_metadata_api' => '\\Gallery\\Controllers\\cms_cooperative_metadata_api',
        'cooperative_proposal_api' => '\\Gallery\\Controllers\\cms_cooperative_proposal_api',
        'admin_cooperative_collaborations' => '\\Gallery\\Controllers\\cms_admin_cooperative_collaborations',
        'admin_cooperative_proposals' => '\\Gallery\\Controllers\\cms_admin_cooperative_proposals',
        'admin_cooperative_proposal_action' => '\\Gallery\\Controllers\\cms_admin_cooperative_proposal_action',
        'admin_cooperative_albums' => '\\Gallery\\Controllers\\cms_admin_cooperative_albums',
        'admin_cooperative_state' => '\\Gallery\\Controllers\\cms_admin_cooperative_state',
        'admin_cooperative_action' => '\\Gallery\\Controllers\\cms_admin_cooperative_action',
        'home' => '\\Gallery\\Controllers\\cms_home',
        'gallery' => '\\Gallery\\Controllers\\cms_gallery',
        'smart_gallery' => '\\Gallery\\Controllers\\cms_smart_gallery',
        'gallery_access' => '\\Gallery\\Controllers\\cms_gallery_access',
        'share' => '\\Gallery\\Controllers\\cms_share',
        'tag' => '\\Gallery\\Controllers\\cms_tag',
        'robots' => '\\Gallery\\Controllers\\cms_robots_txt',
        'app_linking_discovery' => '\\Gallery\\Controllers\\cms_app_linking_discovery',
        'app_linking_push' => '\\Gallery\\Controllers\\cms_app_linking_push',
        'app_linking_start' => '\\Gallery\\Controllers\\cms_app_linking_start',
        'app_linking_consent' => '\\Gallery\\Controllers\\cms_app_linking_consent',
        'app_linking_token' => '\\Gallery\\Controllers\\cms_app_linking_token',
        'app_linking_identity' => '\\Gallery\\Controllers\\cms_app_linking_identity',
        'app_linking_galleries' => '\\Gallery\\Controllers\\cms_app_linking_galleries',
        'app_linking_gallery_detail' => '\\Gallery\\Controllers\\cms_app_linking_gallery_detail',
        'app_linking_thumbnail_batch' => '\\Gallery\\Controllers\\cms_app_linking_thumbnail_batch',
        'app_linking_media' => '\\Gallery\\Controllers\\cms_app_linking_media',
        'app_linking_gallery_create' => '\\Gallery\\Controllers\\cms_app_linking_gallery_create',
        'app_linking_gallery_create_status' => '\\Gallery\\Controllers\\cms_app_linking_gallery_create_status',
        'app_linking_gallery_create_abandon' => '\\Gallery\\Controllers\\cms_app_linking_gallery_create_abandon',
        'app_linking_gallery_visibility' => '\\Gallery\\Controllers\\cms_app_linking_gallery_visibility',
        'app_linking_inventory' => '\\Gallery\\Controllers\\cms_app_linking_inventory',
        'app_linking_upload' => '\\Gallery\\Controllers\\cms_app_linking_upload',
        'app_linking_revoke' => '\\Gallery\\Controllers\\cms_app_linking_revoke',
        'app_linking_devices' => '\\Gallery\\Controllers\\cms_app_linking_devices',
        'sitemap' => '\\Gallery\\Controllers\\cms_sitemap_xml',
        'picture_game' => '\\Gallery\\Controllers\\cms_picture_game',
        'media' => '\\Gallery\\Controllers\\cms_media',
        'gallery_ofp_pdf' => '\\Gallery\\Controllers\\cms_gallery_ofp_pdf',
        'gallery_music' => '\\Gallery\\Controllers\\cms_gallery_music',
        'thumb' => '\\Gallery\\Controllers\\cms_thumb',
        'public_media' => '\\Gallery\\Controllers\\cms_public_media',
        'public_thumb' => '\\Gallery\\Controllers\\cms_public_thumb',
        'thumbnail_warmup' => '\\Gallery\\Controllers\\cms_thumbnail_warmup',
        'site_maintenance_cron' => '\\Gallery\\Controllers\\cms_site_maintenance_cron',
        'gallery_cover_asset' => '\\Gallery\\Controllers\\cms_gallery_cover_asset',
        'gallery_branding_asset' => '\\Gallery\\Controllers\\cms_gallery_branding_asset',
        'theme_background_asset' => '\\Gallery\\Controllers\\cms_theme_background_asset',
        'theme_branding_asset' => '\\Gallery\\Controllers\\cms_theme_branding_asset',
        'favicon_asset' => '\\Gallery\\Controllers\\cms_favicon_asset',
        'link_favicon_asset' => '\\Gallery\\Controllers\\cms_link_favicon_asset',
        'vote' => '\\Gallery\\Controllers\\cms_vote',
        'theme_css' => '\\Gallery\\Controllers\\cms_theme_css',
        'browser_i18n' => '\\Gallery\\Controllers\\cms_browser_i18n',
        'admin_browser_i18n' => '\\Gallery\\Controllers\\cms_browser_i18n',
        'viewer_login' => '\\Gallery\\Controllers\\cms_viewer_login',
        'viewer_register' => '\\Gallery\\Controllers\\cms_viewer_register',
        'viewer_resend_verification' => '\\Gallery\\Controllers\\cms_viewer_resend_verification',
        'viewer_first_login_password' => '\\Gallery\\Controllers\\cms_viewer_first_login_password',
        'viewer_logout' => '\\Gallery\\Controllers\\cms_viewer_logout',
        'viewer_invite' => '\\Gallery\\Controllers\\cms_viewer_invite',
        'viewer_verify' => '\\Gallery\\Controllers\\cms_viewer_verify',
        'viewer_forgot_password' => '\\Gallery\\Controllers\\cms_viewer_forgot_password',
        'viewer_reset_password' => '\\Gallery\\Controllers\\cms_viewer_reset_password',
        'viewer_account' => '\\Gallery\\Controllers\\cms_viewer_account',
        'viewer_account_reauth' => '\\Gallery\\Controllers\\cms_viewer_account_reauth',
        'viewer_account_password' => '\\Gallery\\Controllers\\cms_viewer_account_password',
        'viewer_account_email' => '\\Gallery\\Controllers\\cms_viewer_account_email',
        'viewer_email_change_verify' => '\\Gallery\\Controllers\\cms_viewer_email_change_verify',
        'viewer_email_change_confirm' => '\\Gallery\\Controllers\\cms_viewer_email_change_confirm',
        'viewer_account_delete' => '\\Gallery\\Controllers\\cms_viewer_account_delete',
        'viewer_favourites' => '\\Gallery\\Controllers\\cms_viewer_favourites',
        'viewer_favourite' => '\\Gallery\\Controllers\\cms_viewer_favourite',
        'viewer_collections' => '\\Gallery\\Controllers\\cms_viewer_collections',
        'viewer_collection' => '\\Gallery\\Controllers\\cms_viewer_collection',
        'viewer_collection_rename' => '\\Gallery\\Controllers\\cms_viewer_collection_rename',
        'viewer_collection_delete' => '\\Gallery\\Controllers\\cms_viewer_collection_delete',
        'viewer_collection_item_add' => '\\Gallery\\Controllers\\cms_viewer_collection_item_add',
        'viewer_collection_item_remove' => '\\Gallery\\Controllers\\cms_viewer_collection_item_remove',
        'viewer_collection_reorder' => '\\Gallery\\Controllers\\cms_viewer_collection_reorder',
        'viewer_collection_share_replace' => '\\Gallery\\Controllers\\cms_viewer_collection_share_replace',
        'viewer_collection_share_revoke' => '\\Gallery\\Controllers\\cms_viewer_collection_share_revoke',
        'viewer_collection_share_exchange' => '\\Gallery\\Controllers\\cms_viewer_collection_share_exchange',
        'viewer_collection_shared' => '\\Gallery\\Controllers\\cms_viewer_collection_shared',
        'gallery_map_data' => '\\Gallery\\Controllers\\cms_gallery_map_data',
        'gallery_lightbox_data' => '\\Gallery\\Controllers\\cms_gallery_lightbox_data',
        'smart_gallery_lightbox_data' => '\\Gallery\\Controllers\\cms_smart_gallery_lightbox_data',
        'smart_gallery_map_data' => '\\Gallery\\Controllers\\cms_smart_gallery_map_data',
        'public_search' => '\\Gallery\\Controllers\\cms_public_search',
        'navdata_lookup' => '\\Gallery\\Controllers\\cms_navdata_lookup',
        'picture_manager_move' => '\\Gallery\\Controllers\\cms_picture_manager_move',
        'picture_manager_copy' => '\\Gallery\\Controllers\\cms_picture_manager_copy',
        'picture_manager_create_gallery' => '\\Gallery\\Controllers\\cms_picture_manager_create_gallery',
        'picture_manager_delete' => '\\Gallery\\Controllers\\cms_picture_manager_delete',
        'picture_manager_download_selection' => '\\Gallery\\Controllers\\cms_picture_manager_download_selection',
        'download_gallery_start' => '\\Gallery\\Controllers\\cms_download_gallery_start',
        'download_gallery' => '\\Gallery\\Controllers\\cms_download_gallery',
        'download_gallery_manifest' => '\\Gallery\\Controllers\\cms_download_gallery_manifest',
        'download_gallery_file' => '\\Gallery\\Controllers\\cms_download_gallery_file',
        'download_smart_gallery_start' => '\\Gallery\\Controllers\\cms_download_smart_gallery_start',
        'download_smart_gallery' => '\\Gallery\\Controllers\\cms_download_smart_gallery',
        'download_smart_gallery_manifest' => '\\Gallery\\Controllers\\cms_download_smart_gallery_manifest',
        'download_smart_gallery_file' => '\\Gallery\\Controllers\\cms_download_smart_gallery_file',
        'download_all' => '\\Gallery\\Controllers\\cms_download_all',
        'admin' => '\\Gallery\\Controllers\\cms_admin',
        'admin_dashboard_maintenance' => '\\Gallery\\Controllers\\cms_admin_dashboard_maintenance',
        'admin_dashboard_fragment' => '\\Gallery\\Controllers\\cms_admin_dashboard_fragment',
        'admin_configuration_audit' => '\\Gallery\\Controllers\\cms_admin_configuration_audit',
        'admin_configuration_audit_export' => '\\Gallery\\Controllers\\cms_admin_configuration_audit_export',
        'admin_gallery_features_plan' => '\\Gallery\\Controllers\\cms_admin_gallery_features_plan',
        'admin_gallery_features_apply' => '\\Gallery\\Controllers\\cms_admin_gallery_features_apply',
        'admin_gallery_password' => '\\Gallery\\Controllers\\cms_admin_gallery_password',
        'admin_dashboard_maintenance_client_log' => '\\Gallery\\Controllers\\cms_admin_dashboard_maintenance_client_log',
        'admin_login' => '\\Gallery\\Controllers\\cms_admin_login',
        'admin_forgot_password' => '\\Gallery\\Controllers\\cms_admin_forgot_password',
        'admin_reset_password' => '\\Gallery\\Controllers\\cms_admin_reset_password',
        'admin_google_start' => '\\Gallery\\Controllers\\cms_admin_google_start',
        'admin_google_callback' => '\\Gallery\\Controllers\\cms_admin_google_callback',
        'admin_logout' => '\\Gallery\\Controllers\\cms_admin_logout',
        'admin_support' => '\\Gallery\\Controllers\\cms_admin_support',
        'admin_support_redeem' => '\\Gallery\\Controllers\\cms_admin_support_redeem',
        'admin_theme' => '\\Gallery\\Controllers\\cms_admin_theme',
        'admin_settings' => '\\Gallery\\Controllers\\cms_admin_settings',
        'admin_setup_wizard' => '\\Gallery\\Controllers\\cms_admin_setup_wizard',
        'admin_account' => '\\Gallery\\Controllers\\cms_admin_account',
        'admin_viewer_invitations' => '\\Gallery\\Controllers\\cms_admin_viewer_invitations',
        'admin_update' => '\\Gallery\\Controllers\\cms_admin_update',
        'admin_diagnostics' => '\\Gallery\\Controllers\\cms_admin_diagnostics',
        'admin_search_diagnostics' => '\Gallery\Controllers\cms_admin_search_diagnostics',
        'admin_features' => '\\Gallery\\Controllers\\cms_admin_features',
        'admin_reset' => '\\Gallery\\Controllers\\cms_admin_reset',
        'admin_devmode' => '\\Gallery\\Controllers\\cms_admin_devmode',
        'admin_url_rewrite' => '\\Gallery\\Controllers\\cms_admin_url_rewrite',
        'admin_storage_statistics' => '\\Gallery\\Controllers\\cms_admin_storage_statistics',
        'admin_storage_statistics_update' => '\\Gallery\\Controllers\\cms_admin_storage_statistics_update',
        'admin_storage_inspector' => '\\Gallery\\Controllers\\cms_admin_storage_inspector',
        'admin_gallery_report' => '\\Gallery\\Controllers\\cms_admin_gallery_report',
        'admin_gallery_report_generate' => '\\Gallery\\Controllers\\cms_admin_gallery_report_generate',
        'admin_gallery_benchmark_start' => '\\Gallery\\Controllers\\cms_admin_gallery_benchmark_start',
        'admin_gallery_benchmark_browser' => '\\Gallery\\Controllers\\cms_admin_gallery_benchmark_browser',
        'admin_gallery_benchmark_status' => '\\Gallery\\Controllers\\cms_admin_gallery_benchmark_status',
        'admin_gallery_benchmark_probe' => '\\Gallery\\Controllers\\cms_admin_gallery_benchmark_probe',
        'admin_gallery_benchmark_download' => '\\Gallery\\Controllers\\cms_admin_gallery_benchmark_download',
        'admin_test_run_start' => '\\Gallery\\Controllers\\cms_admin_test_run_start',
        'admin_test_run_probe' => '\\Gallery\\Controllers\\cms_admin_test_run_probe',
        'admin_test_run_finish' => '\\Gallery\\Controllers\\cms_admin_test_run_finish',
        'admin_test_run_finalize' => '\\Gallery\\Controllers\\cms_admin_test_run_finalize',
        'admin_test_run_download' => '\\Gallery\\Controllers\\cms_admin_test_run_download',
        'admin_database_usage_recompute' => '\\Gallery\\Controllers\\cms_admin_database_usage_recompute',
        'admin_database_maintenance_inspect' => '\\Gallery\\Controllers\\cms_admin_database_maintenance_inspect',
        'admin_database_maintenance_cleanup' => '\\Gallery\\Controllers\\cms_admin_database_maintenance_cleanup',
        'admin_database_maintenance_repair' => '\\Gallery\\Controllers\\cms_admin_database_maintenance_repair',
        'admin_database_maintenance_analyze' => '\\Gallery\\Controllers\\cms_admin_database_maintenance_analyze',
        'admin_database_maintenance_optimize' => '\\Gallery\\Controllers\\cms_admin_database_maintenance_optimize',
        'admin_cron_overview' => '\Gallery\Controllers\cms_admin_cron_overview',
        'admin_cron_status' => '\Gallery\Controllers\cms_admin_cron_status',
        'admin_cron_run' => '\Gallery\Controllers\cms_admin_cron_run',
        'admin_cron_token' => '\Gallery\Controllers\cms_admin_cron_token',
        'request_scheduler_cron' => '\Gallery\Controllers\cms_request_scheduler_cron',
        'admin_maintenance_center' => '\Gallery\Controllers\cms_admin_maintenance_center',
        'admin_maintenance_center_status' => '\Gallery\Controllers\cms_admin_maintenance_center_status',
        'admin_maintenance_center_analyze_start' => '\Gallery\Controllers\cms_admin_maintenance_center_analyze_start',
        'admin_maintenance_center_analyze_step' => '\Gallery\Controllers\cms_admin_maintenance_center_analyze_step',
        'admin_maintenance_center_execute_start' => '\Gallery\Controllers\cms_admin_maintenance_center_execute_start',
        'admin_maintenance_center_execute_step' => '\Gallery\Controllers\cms_admin_maintenance_center_execute_step',
        'admin_maintenance_center_pause' => '\Gallery\Controllers\cms_admin_maintenance_center_pause',
        'admin_maintenance_center_cancel' => '\Gallery\Controllers\cms_admin_maintenance_center_cancel',
        'admin_public_search_settings' => '\\Gallery\\Controllers\\cms_admin_public_search_settings',
        'admin_exif_gps_settings' => '\\Gallery\\Controllers\\cms_admin_exif_gps_settings',
        'admin_seo_guard_settings' => '\\Gallery\\Controllers\\cms_admin_seo_guard_settings',
        'admin_site_maintenance_settings' => '\\Gallery\\Controllers\\cms_admin_site_maintenance_settings',
        'admin_discover' => '\\Gallery\\Controllers\\cms_admin_discover',
        'admin_import' => '\\Gallery\\Controllers\\cms_admin_import',
        'admin_new_gallery' => '\\Gallery\\Controllers\\cms_admin_new_gallery',
        'admin_gallery_title_completion' => '\\Gallery\\Controllers\\cms_admin_gallery_title_completion',
        'admin_gallery_picker_search' => '\\Gallery\\Controllers\\cms_admin_gallery_picker_search',
        'admin_upload' => '\\Gallery\\Controllers\\cms_admin_upload',
        'admin_upload_settings' => '\\Gallery\\Controllers\\cms_admin_upload_settings',
        'admin_upload_browser_batch' => '\\Gallery\\Controllers\\cms_admin_upload_browser_batch',
        'admin_upload_automation_token' => '\\Gallery\\Controllers\\cms_admin_upload_automation_token',
        'admin_mobile_uploads' => '\\Gallery\\Controllers\\cms_admin_mobile_uploads',
        'mobile_webdav' => '\\Gallery\\Controllers\\cms_mobile_webdav',
        'upload_automation_upload' => '\\Gallery\\Controllers\\cms_upload_automation_upload',
        'admin_api_manager' => '\\Gallery\\Controllers\\cms_admin_api_manager',
        'gallery_migration_manifest' => '\\Gallery\\Controllers\\cms_gallery_migration_manifest',
        'gallery_migration_asset' => '\\Gallery\\Controllers\\cms_gallery_migration_asset',
        'gallery_migration_package' => '\\Gallery\\Controllers\\cms_gallery_migration_package',
        'gallery_migration_receive_manifest' => '\\Gallery\\Controllers\\cms_gallery_migration_receive_manifest',
        'gallery_migration_receive_asset' => '\\Gallery\\Controllers\\cms_gallery_migration_receive_asset',
        'gallery_migration_receive_package' => '\\Gallery\\Controllers\\cms_gallery_migration_receive_package',
        'gallery_migration_receive_complete' => '\\Gallery\\Controllers\\cms_gallery_migration_receive_complete',
        'gallery_migration_receive_status' => '\\Gallery\\Controllers\\cms_gallery_migration_receive_status',
        'admin_gallery_migration' => '\\Gallery\\Controllers\\cms_admin_gallery_migration',
        'admin_media_renamer' => '\\Gallery\\Controllers\\cms_admin_media_renamer',
        'admin_gallery_dates' => '\\Gallery\\Controllers\\cms_admin_gallery_dates',
        'admin_gallery_date_suggestion' => '\\Gallery\\Controllers\\cms_admin_gallery_date_suggestion',
        'admin_duplicate_photos' => '\\Gallery\\Controllers\\cms_admin_duplicate_photos',
        'admin_bulk_galleries' => '\\Gallery\\Controllers\\cms_admin_bulk_galleries',
        'admin_trash' => '\\Gallery\\Controllers\\cms_admin_trash',
        'admin_trash_settings' => '\\Gallery\\Controllers\\cms_admin_trash_settings',
        'admin_trash_restore' => '\\Gallery\\Controllers\\cms_admin_trash_restore',
        'admin_trash_purge' => '\\Gallery\\Controllers\\cms_admin_trash_purge',
        'admin_trash_empty' => '\\Gallery\\Controllers\\cms_admin_trash_empty',
        'admin_tags' => '\\Gallery\\Controllers\\cms_admin_tags',
        'admin_music' => '\\Gallery\\Controllers\\cms_admin_music',
        'admin_smart_galleries' => '\\Gallery\\Controllers\\cms_admin_smart_galleries',
        'admin_run_migrations' => '\\Gallery\\Controllers\\cms_admin_run_migrations',
        'admin_update_navdata' => '\\Gallery\\Controllers\\cms_admin_update_navdata',
        'admin_navdata' => '\\Gallery\\Controllers\\cms_admin_navdata',
        'admin_route_navdata_refresh' => '\\Gallery\\Controllers\\cms_admin_route_navdata_refresh',
        'admin_navigraph_connect' => '\\Gallery\\Controllers\\cms_admin_navigraph_connect',
        'admin_navigraph_callback' => '\\Gallery\\Controllers\\cms_admin_navigraph_callback',
        'admin_navigraph_disconnect' => '\\Gallery\\Controllers\\cms_admin_navigraph_disconnect',
        'admin_navigraph_refresh' => '\\Gallery\\Controllers\\cms_admin_navigraph_refresh',
        'admin_check_thumbnail_maintenance' => '\\Gallery\\Controllers\\cms_admin_check_thumbnail_maintenance',
        'admin_gallery_consistency' => '\\Gallery\\Controllers\\cms_admin_gallery_consistency',
        'admin_create_thumbnails' => '\\Gallery\\Controllers\\cms_admin_create_thumbnails',
        'admin_thumbnail_browser_source_chunk' => '\\Gallery\\Controllers\\cms_admin_thumbnail_browser_source_chunk',
        'admin_thumbnail_browser_upload_batch' => '\\Gallery\\Controllers\\cms_admin_thumbnail_browser_upload_batch',
        'admin_thumbnail_compatibility_settings' => '\\Gallery\\Controllers\\cms_admin_thumbnail_compatibility_settings',
        'admin_delete_legacy_jpg_thumbnails' => '\\Gallery\\Controllers\\cms_admin_delete_legacy_jpg_thumbnails',
        'admin_delete_thumbnails' => '\\Gallery\\Controllers\\cms_admin_delete_thumbnails',
        'admin_dismiss_thumbnail_notice' => '\\Gallery\\Controllers\\cms_admin_dismiss_thumbnail_notice',
        'admin_regenerate_paths' => '\\Gallery\\Controllers\\cms_admin_regenerate_paths',
        'admin_save_gallery_collapse' => '\\Gallery\\Controllers\\cms_admin_save_gallery_collapse',
        'admin_reorder_galleries' => '\\Gallery\\Controllers\\cms_admin_reorder_galleries',
        'admin_reorder_public_galleries' => '\\Gallery\\Controllers\\cms_admin_reorder_public_galleries',
        'admin_sort_public_subgalleries_by_date' => '\\Gallery\\Controllers\\cms_admin_sort_public_subgalleries_by_date',
        'admin_scan_images' => '\\Gallery\\Controllers\\cms_admin_scan_images',
        'admin_simbrief_description' => '\\Gallery\\Controllers\\cms_admin_simbrief_description',
        'admin_openai_text_assist' => '\\Gallery\\Controllers\\cms_admin_openai_text_assist',
        'admin_integrity' => '\\Gallery\\Controllers\\cms_admin_integrity',
        'admin_logs' => '\\Gallery\\Controllers\\cms_admin_logs',
        'admin_log_group_members' => '\\Gallery\\Controllers\\cms_admin_log_group_members',
        'admin_log_update' => '\\Gallery\\Controllers\\cms_admin_log_update',
        'admin_log_export' => '\\Gallery\\Controllers\\cms_admin_log_export',
        'admin_logs_export_zip' => '\\Gallery\\Controllers\\cms_admin_logs_export_zip',
        'admin_log_archive_maintenance' => '\\Gallery\\Controllers\\cms_admin_log_archive_maintenance',
        'admin_log_archive_view' => '\\Gallery\\Controllers\\cms_admin_log_archive_view',
        'admin_log_archive_download' => '\\Gallery\\Controllers\\cms_admin_log_archive_download',
        'admin_telemetry' => '\\Gallery\\Controllers\\cms_admin_telemetry',
        'admin_telemetry_settings' => '\\Gallery\\Controllers\\cms_admin_telemetry_settings',
        'admin_telemetry_maintenance' => '\\Gallery\\Controllers\\cms_admin_telemetry_maintenance',
        'admin_telemetry_export' => '\\Gallery\\Controllers\\cms_admin_telemetry_export',
        'telemetry_ingest' => '\\Gallery\\Controllers\\cms_telemetry_ingest',
        'usage_collect' => '\\Gallery\\Controllers\\cms_telemetry_ingest',
        'admin_edit_gallery' => '\\Gallery\\Controllers\\cms_admin_edit_gallery',
        'admin_metadata_organizer_preview_batch' => '\\Gallery\\Controllers\\cms_admin_metadata_organizer_preview_batch',
        'admin_metadata_organizer_apply_date_plan_batch' => '\\Gallery\\Controllers\\cms_admin_metadata_organizer_apply_date_plan_batch',
        'admin_bulk_images' => '\\Gallery\\Controllers\\cms_admin_bulk_images',
        'admin_reorder_images' => '\\Gallery\\Controllers\\cms_admin_reorder_images',
        'admin_edit_image' => '\\Gallery\\Controllers\\cms_admin_edit_image',
        'admin_public_update_gallery' => '\\Gallery\\Controllers\\cms_admin_public_update_gallery',
        'admin_public_update_image' => '\\Gallery\\Controllers\\cms_admin_public_update_image',
        'setup' => '\\Gallery\\Controllers\\cms_setup',
    ];

    return $routes;
}

/**
 * Dispatch a resolved page identifier to the existing controller route table.
 *
 * @param string $page Resolved page identifier.
 * @param Kernel|null $kernel Optional injected kernel for isolated transport-policy tests.
 * @return void Runs route preflight and controller, or emits the centralized
 *     refusal/not-found response; dashboard authentication precedes its large
 *     implementation load while retaining the controller's identical guard.
 */
function cms_dispatch_page(string $page, ?Kernel $kernel = null): void
{
    $kernel ??= cms_runtime_kernel();
    $route = $kernel->resolve(new Request($page));
    $kernel->load('request-policy');

    // Validate the live grant before any privileged handler or feature preflight.
    // This includes AJAX, updates, maintenance and protected data streams.
    $supportUser = admin_support_assert_session();
    if (
        $supportUser !== null
        && !\Gallery\Services\admin_support_route_allowed(
            $page,
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $_POST,
        )
    ) {
        admin_support_forbid('auth.support_restricted');
    }

    // The preview marker converts otherwise ordinary public GET routes into an Admin-only, no-store read surface.
    if (array_key_exists('preview', $_GET)) {
        // `request-policy` was loaded above and owns the preview classifier, so this route needs no separate policy module.
        $principal = current_user();
        $previewDecision = \Gallery\Services\public_visual_preview_request_decision(
            $page,
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            is_array($principal)
                && (string) ($principal['role'] ?? '') === 'admin',
            $_GET,
        );
        if (!empty($previewDecision['active']) && !headers_sent()) {
            header(
                'Cache-Control: ' . (string) $previewDecision['cache_control'],
            );
            header('Pragma: no-cache');
            header('Expires: 0');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
        }
        if (empty($previewDecision['allowed'])) {
            http_response_code((int) ($previewDecision['status'] ?? 404));
            if ((int) ($previewDecision['status'] ?? 404) === 405) {
                if (!headers_sent()) {
                    header('Allow: GET, HEAD');
                    header('Content-Type: text/plain; charset=utf-8');
                }
                echo "Visual preview accepts only GET and HEAD requests.\n";
                return;
            }
            $kernel->load('http-not-found');
            cms_not_found();
            return;
        }
        if (
            !empty($previewDecision['active'])
            && !empty($previewDecision['allowed'])
            && in_array($page, ['home', 'gallery'], true)
        ) {
            // Inspect active user CSS only for an authorized preview document, outside early request policy.
            $kernel->load('visual-preview-document');
            $cssInspection =
                \Gallery\Services\custom_css_visual_preview_inspection_decision();
            if (!empty($cssInspection['blocked'])) {
                http_response_code(409);
                if (!headers_sent()) {
                    header('Content-Type: text/html; charset=utf-8');
                    header('Cache-Control: private, no-store, max-age=0');
                }
                if (
                    strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'))
                    !== 'HEAD'
                ) {
                    $isImportRefusal =
                        ($cssInspection['reason'] ?? '')
                        === 'import_unsupported';
                    $refusalReason = $isImportRefusal ? 'import' : 'inspection';
                    $messageKey = $isImportRefusal
                        ? 'admin.theme.overrides.visual_editor_import_unsupported'
                        : 'admin.theme.overrides.visual_editor_inspection_unavailable';
                    $messageFallback = $isImportRefusal
                        ? 'The visual editor cannot safely preview CSS with @import. Use Manual CSS, or remove the import rules before opening this preview.'
                        : 'The visual editor could not safely inspect a saved stylesheet. Use Manual CSS, or ensure the installed stylesheet is a readable regular file within the preview inspection limit.';
                    $message = t($messageKey, $messageFallback);
                    echo
                        '<!doctype html><html lang="'
                            . e(translation_active_language())
                            . '"><head><meta charset="utf-8"><title>'
                            . e(t(
                                'admin.theme.overrides.visual_editor_title',
                                'Live Visual CSS Editor',
                            ))
                            . '</title></head><body><div data-visual-preview-blocked="'
                            . e($refusalReason)
                            . '">'
                            . e($message)
                            . '</div></body></html>';
                }
                return;
            }
        }
    }

    // Download endpoints are crawler-excluded independently of authorization, feature state, and response type.
    $robotsDirective = seo_request_guard_route_robots_header_value($page);
    if ($robotsDirective !== null && !headers_sent()) {
        header('X-Robots-Tag: ' . $robotsDirective);
    }

    if (
        function_exists('Gallery\Services\feature_flag_route_enabled')
        && !feature_flag_route_enabled($page)
    ) {
        $currentUser = current_user();
        $isAdmin =
            is_array($currentUser)
            && (string) ($currentUser['role'] ?? '') === 'admin';
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        $wantsJson =
            str_contains($accept, 'application/json')
            || str_contains($contentType, 'application/json')
            || (string) ($_GET['ajax'] ?? $_POST['ajax'] ?? '') !== '';
        cms_apply_feature_disabled_route_response(
            feature_flag_disabled_route_decision($page, $wantsJson, $isAdmin),
            $kernel,
        );
        return;
    }

    // Refuse a dashboard request before compiling its presentation closure.
    // Reuse the same redirect/JSON boundary retained by its controller; loading
    // all dashboard views must not be a prerequisite for an anonymous denial.
    if ($page === 'admin') {
        require_admin();
    }

    try {
        // Verify access/privacy policy before a sensitive controller can emit partial HTML, metadata, archives, or media bytes.
        if (in_array(
            $page,
            [
                'cooperative_gallery',
                'cooperative_content_api',
                'cooperative_metadata_api',
                'cooperative_media',
                'home',
                'gallery',
                'smart_gallery',
                'gallery_access',
                'share',
                'tag',
                'sitemap',
                'picture_game',
                'media',
                'gallery_ofp_pdf',
                'gallery_music',
                'thumb',
                'public_media',
                'public_thumb',
                'thumbnail_warmup',
                'gallery_cover_asset',
                'gallery_branding_asset',
                'vote',
                'gallery_map_data',
                'gallery_lightbox_data',
                'smart_gallery_lightbox_data',
                'smart_gallery_map_data',
                'public_search',
                'download_gallery_start',
                'download_gallery',
                'download_gallery_manifest',
                'download_gallery_file',
                'download_smart_gallery_start',
                'download_smart_gallery',
                'download_smart_gallery_manifest',
                'download_smart_gallery_file',
            ],
            true,
        )) {
            $kernel->load('public-policy');
            gallery_visibility_assert_public_policy_available();
            gallery_access_assert_public_policy_available();
            nsfw_guard_assert_public_policy_available();
        }
        $kernel->dispatch($route);
    } catch (PublicSchemaPolicyUnavailableException $exception) {
        $kernel->load('schema-unavailable-response');
        cms_public_schema_unavailable(
            $page,
            $exception->feature(),
            $exception->schemaState(),
            $exception->errorCode(),
        );
    }
}

/**
 * Apply one disabled-feature decision at the HTTP dispatch boundary.
 *
 * @param array{status:int,representation:string,headers:array<string,string>,
 *     payload:array{ok:bool,error:string,features?:list<string>,
 *         requirement?:string,message?:string},title:string,message:string,
 *     admin:bool} $decision Canonical disabled-route response policy.
 * @param Kernel|null $kernel Optional request coordinator already selected by dispatch.
 * @return void Emits the existing disabled-feature representation.
 */
function cms_apply_feature_disabled_route_response(
    array $decision,
    ?Kernel $kernel = null,
): void {
    http_response_code((int) ($decision['status'] ?? 404));
    if (!headers_sent()) {
        foreach ($decision['headers'] ?? [] as $name => $value) {
            header((string) $name . ': ' . (string) $value);
        }
    }

    if (($decision['representation'] ?? 'html') === 'json') {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(
            $decision['payload'] ?? [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        return;
    }

    if (($decision['representation'] ?? '') === 'text') {
        header('Content-Type: text/plain; charset=utf-8');
        if (
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'))
            !== 'HEAD'
        ) {
            echo 'Not found.';
        }
        return;
    }

    ($kernel ?? cms_runtime_kernel())->load('feature-disabled-response');
    $title = (string) ($decision['title'] ?? '');
    $message = (string) ($decision['message'] ?? '');
    render_header($title);
    if (!empty($decision['admin'])) {
        view_render_feature_disabled_admin(
            $title,
            $message,
            url_for('admin_features'),
            t('admin.features.open_settings', 'Open feature settings'),
        );
    } else {
        view_render_not_found($title, $message);
    }
    render_footer();
}
