<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/configuration_audit_policy.php
 * Module Type: Service
 * Purpose: Declare audit coverage and invalidate the snapshot after owner writes.
 * Responsibilities: Share coverage identifiers with the evaluator and save hooks.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Services;

use Throwable;
use function Gallery\Models\configuration_audit_model_mark_changed;

require_once __DIR__ . '/../models/configuration_audit.php';

/**
 * Select installation-wide, inspectable Admin Settings declarations.
 * Type: list<string>. Units: canonical setting IDs. Scope: audit coverage.
 * Consumers: evaluator projection and application-setting invalidation.
 * Rationale: The bounded allowlist selects canonical owners with useful
 * comparable state and excludes arbitrary or account-specific data.
 */
const CONFIGURATION_AUDIT_REGISTRY_IDS = [
    'base_url', 'site_name', 'public_language', 'public_language_selector_enabled',
    'public_language_selector_languages', 'public_language_selector_design',
    'url_rewrite_enabled', 'public_home_search_enabled', 'theme_page_width',
    'theme_gallery_description_layout', 'theme_breadcrumb_style', 'pagination_enabled',
    'pagination_columns', 'pagination_rows', 'home_gallery_grid_columns',
    'home_gallery_grid_rows', 'tag_page_gallery_grid_columns', 'tag_page_gallery_grid_rows',
    'tag_page_gallery_description_layout', 'theme_hero_tag_visible_limit',
    'theme_hero_tag_sort_mode', 'theme_gallery_info_motion_ms', 'theme_admin_side_panel_motion_ms',
    'public_thumbnail_rendering_mode', 'gallery_pdf_render_dpi', 'theme_lightbox_browsing_mode',
    'exif_gps_maps_default_enabled', 'thumbnail_background_warmup_enabled',
    'thumbnail_maintenance_notice_enabled',
    'admin_legacy_upload_navigation_enabled', 'download_archive_pdf_global',
    'download_archive_music_global', 'music_show_file_extensions',
    'admin_upload_client_format_mode', 'admin_upload_auto_rename_enabled',
    'browser_upload_enabled', 'browser_upload_default_worker_count',
    'browser_upload_max_worker_count', 'browser_upload_hard_worker_cap',
    'browser_upload_batch_size_policy', 'browser_upload_zip_size_threshold_ratio',
    'browser_upload_max_items_per_batch', 'browser_upload_max_zip_batch_bytes',
    'browser_thumbnail_rebuild_source_chunk_bytes', 'seo_request_guard_enabled',
    'seo_request_guard_logging_enabled', 'dev_mode_enabled', 'remote_favicon_discovery_enabled',
    'gallery_trash_enabled', 'gallery_trash_auto_purge_enabled', 'gallery_trash_retention_days',
    'gallery_trash_purge_batch', 'application_autoupdate_enabled', 'site_maintenance_enabled',
];

/**
 * Allow isolated restores whose canonical saves participate in a row-locked transaction.
 * Type: list<string>. Units: canonical setting IDs. Scope: per-finding restore.
 * Consumers: finding eligibility and the locked restore recheck.
 * Rationale: These owners accept the canonical typed default without files,
 * coupled preference rewrites, credential changes or irreversible effects.
 */
const CONFIGURATION_AUDIT_RESTORABLE = [
    'admin_legacy_upload_navigation_enabled',
    'admin_upload_auto_rename_enabled',
    'gallery_pdf_render_dpi',
    'public_thumbnail_rendering_mode',
];

/**
 * Select app-setting inputs evaluated through dedicated domain definitions.
 * Type: list<string>. Units: canonical app-setting keys. Scope: audit coverage.
 * Consumers: domain findings and dirty invalidation.
 * Rationale: Mail, thumbnail and scheduler inputs use their existing domain
 * owners when their values are outside the comparable Admin Settings registry.
 */
const CONFIGURATION_AUDIT_DOMAIN_KEYS = [
    'thumbnail_compatibility_mode', 'password_reset_enabled', 'password_reset_transport',
    'password_reset_smtp_host', 'password_reset_smtp_username', 'password_reset_smtp_password',
    'application_autoupdate_interval_seconds', 'site_maintenance_window_minutes',
];

/**
 * Invalidate one optional audit after a successful domain write.
 * @return void Records a durable dirty revision when audit storage is available.
 *     A migration gap or auxiliary outage leaves normal saves usable; the existing
 *     cadence will still reconcile external changes and missed invalidations.
 */
function configuration_audit_mark_changed(): void
{
    try {
        configuration_audit_model_mark_changed();
    } catch (Throwable) {
        // Optional audit metadata must never turn a committed setting save into a failure.
    }
}

/**
 * Invalidate only when an audited app-setting input could have changed.
 * @param list<string> $keys Canonical keys from one successful write or delete.
 * @return void Marks dirty once for the mutation, including a caller-owned transaction.
 */
function configuration_audit_app_settings_changed(array $keys): void
{
    $coverage = array_merge(CONFIGURATION_AUDIT_REGISTRY_IDS, CONFIGURATION_AUDIT_DOMAIN_KEYS);
    foreach ($keys as $key) {
        if (in_array($key, $coverage, true)
            || (str_starts_with($key, 'feature_flag.') && str_ends_with($key, '.enabled'))
        ) {
            configuration_audit_mark_changed();
            return;
        }
    }
}
