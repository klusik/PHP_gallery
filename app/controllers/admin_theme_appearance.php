<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_theme_appearance.php
 * Module Type: Controller
 *
 * Purpose:
 *   Renders the Theme appearance tab, including colors, page width, GPS pin controls, tag-page settings, hero tags, and live preview.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Return redirects, rendered views, or HTTP responses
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
 *   2026-10-03
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use RuntimeException;
use const Gallery\Services\CMS_PAGINATION_DEFAULT_COLUMNS;
use const Gallery\Services\CMS_PAGINATION_DEFAULT_ROWS;
use const Gallery\Services\CMS_PAGINATION_MAX_COLUMNS;
use const Gallery\Services\CMS_PAGINATION_MAX_ROWS;
use const Gallery\Services\THEME_FAVORITE_GALLERIES_HOME_TOKEN;
use const Gallery\Services\THEME_FAVORITE_GALLERIES_MAX;
use const Gallery\Services\PUBLIC_THUMBNAIL_RENDERING_PROGRESSIVE;
use const Gallery\Services\PUBLIC_THUMBNAIL_RENDERING_RESPONSIVE;
use function Gallery\Core\csrf_field;
use function Gallery\Core\db;
use function Gallery\Core\e;
use function Gallery\Core\now_sql;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_admin_subtab_panel;
use function Gallery\Core\render_admin_subtabs;
use function Gallery\Core\render_admin_tab_panel;
use function Gallery\Core\render_admin_tabs;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\admin_settings_url;
use function Gallery\Services\app_setting;
use function Gallery\Services\clear_theme_overrides;
use function Gallery\Services\custom_css_path;
use function Gallery\Services\custom_css_preset_path;
use function Gallery\Services\custom_css_presets;
use function Gallery\Services\delete_theme_branding_asset;
use function Gallery\Services\favicon_asset_url;
use function Gallery\Services\feature_flag_enabled;
use function Gallery\Services\gallery_background_source_schema_ready;
use function Gallery\Services\gallery_description_layout_label;
use function Gallery\Services\gallery_description_layout_normalize;
use function Gallery\Services\gallery_description_layout_options;
use function Gallery\Services\gallery_lightbox_browsing_mode_label;
use function Gallery\Services\gallery_lightbox_browsing_mode_normalize;
use function Gallery\Services\gallery_lightbox_browsing_mode_options;
use function Gallery\Services\main_page_gallery_grid_settings;
use function Gallery\Services\pagination_dimension_value;
use function Gallery\Services\pagination_global_settings;
use function Gallery\Services\public_thumbnail_rendering_mode;
use function Gallery\Services\public_thumbnail_rendering_mode_save_with_revision
;
use function Gallery\Services\remove_stored_favicon;
use function Gallery\Services\reset_all_gallery_grid_overrides;
use function Gallery\Services\sanitize_hex_color;
use function Gallery\Services\save_theme_favorite_gallery_ids;
use function Gallery\Services\save_theme_favorite_gallery_slots;
use function Gallery\Services\set_app_setting;
use function Gallery\Services\set_site_name;
use function Gallery\Services\site_name;
use function Gallery\Services\store_uploaded_favicon;
use function Gallery\Services\store_uploaded_theme_background;
use function Gallery\Services\store_uploaded_theme_branding_asset;
use function Gallery\Services\t;
use function Gallery\Services\theme_background_asset_url;
use function Gallery\Services\theme_background_clear_stored_files;
use function Gallery\Services\theme_background_optimized_max_side_value;
use function Gallery\Services\theme_background_optimized_path;
use function Gallery\Services\theme_background_original_path;
use function Gallery\Services\theme_background_regenerate_optimized;
use function Gallery\Services\theme_background_source;
use function Gallery\Services\theme_branding_asset_types;
use function Gallery\Services\theme_branding_asset_url;
use function Gallery\Services\theme_branding_separator_height_value;
use function Gallery\Services\theme_branding_separator_stretch_enabled;
use function Gallery\Services\theme_branding_separator_width_value;
use function Gallery\Services\theme_favorite_gallery_ids;
use function Gallery\Services\theme_gallery_description_layout;
use function Gallery\Services\theme_gps_pin_background_size_value;
use function Gallery\Services\theme_gps_pin_size_value;
use function Gallery\Services\theme_lightbox_browsing_mode;
use function Gallery\Services\theme_hero_tag_display_all_enabled;
use function Gallery\Services\theme_hero_tag_scrollbar_enabled;
use function Gallery\Services\theme_hero_tag_scrollbar_rows;
use function Gallery\Services\theme_hero_tag_scrollbar_rows_value;
use function Gallery\Services\theme_hero_tag_sort_mode;
use function Gallery\Services\theme_hero_tag_sort_mode_normalize;
use function Gallery\Services\theme_hero_tag_visible_limit;
use function Gallery\Services\theme_hero_tag_visible_limit_value;
use function Gallery\Services\tag_page_gallery_description_layout;
use function Gallery\Services\tag_page_gallery_grid_settings;
use function Gallery\Services\theme_page_width_custom_value;
use function Gallery\Services\theme_page_width_mode;
use function Gallery\Services\theme_settings;
use function Gallery\Services\translation_admin_language;
use function Gallery\Services\translation_clear_missing_diagnostics;
use function Gallery\Services\translation_default_language;
use function Gallery\Services\translation_detected_language_packs;
use function Gallery\Services\translation_language_allowed;
use function Gallery\Services\translation_language_coverage;
use function Gallery\Services\translation_language_pack_json_text;
use function Gallery\Services\translation_missing_diagnostics;
use function Gallery\Services\translation_normalize_language_code;
use function Gallery\Services\translation_public_language;
use function Gallery\Services\translation_supported_languages;
use function Gallery\Services\translation_save_language_json;
use function Gallery\Services\translation_set_active_language;
use function Gallery\Services\translation_set_public_language;
use function Gallery\Views\view_render_admin_hero;
use function Gallery\Views\view_render_admin_tab_intro;
use function Gallery\Views\view_render_admin_theme_appearance_tab;

/**
 * Admin theme controller.
 *
 * Renders and processes the visual theme configuration page. The code remains
 * intentionally close to the original controller so existing POST field names,
 * uploads, reset actions, and redirects keep behaving exactly as before.
 */

/**
 * Send validators for a streamed file and stop on a matching browser cache entry.
 */

/**
 * Render the public scroll helper next to a listing without joining the listing grid.
 */

/**
 * Public homepage showing top-level public galleries.
 */

/**
 * Public gallery detail page with breadcrumbs, subgalleries, images, tags, and votes.
 */

/**
 * Render gallery ancestor links for public navigation.
 */

/**
 * Render the password prompt for a protected public gallery.
 */

/**
 * Process a public protected-gallery password unlock.
 */

/**
 * Resolve a share token and redirect to its protected gallery.
 */

/**
 * Build the canonical copyable share URL for one gallery/token pair.
 */

/**
 * Render one gallery card, including direct cover or child-cover collage.
 */

/**
 * Render logged-in admin metadata controls directly on public gallery pages.
 */

/**
 * Render logged-in admin metadata controls for a public image card.
 */

/**
 * Render the lightbox shell used by public gallery JavaScript.
 */

/**
 * Stream a generated thumbnail after the same visibility checks as originals.
 */

/**
 * Stream a generated thumbnail addressed through the clean public image URL.
 */

/**
 * Stream an original image addressed through the clean public image URL.
 */

/**
 * Stream an uploaded gallery thumbnail asset.
 */

/**
 * Stream a protected image file after checking gallery/image visibility.
 */

/**
 * Serve robots.txt for search engines.
 */

/**
 * Serve sitemap.xml for public gallery pages.
 */

/**
 * Render and process the admin login form.
 */

/**
 * Save one binary Appearance preference behind the existing Theme guards.
 * @return void Emits private canonical settings.update JSON with the persisted
 *     value and HTTP 200/422; unexpected storage failures propagate without retry.
 */
function admin_theme_process_appearance_switch(): void
{
    $key = $_POST['theme_appearance_switch'] ?? null;
    $enabled = $_POST['enabled'] ?? null;
    $known = is_string($key) && array_key_exists(
        $key, \Gallery\Services\theme_appearance_switch_defaults(),
    );
    $ok = false;
    $message = t('admin.theme.appearance.switch_refused',
        'This preference could not be changed. Reload its saved state.',
    );
    if ($known && in_array($enabled, ['0', '1'], true)) {
        try {
            if ($key === 'theme_header_transparent') {
                \Gallery\Services\theme_advanced_appearance_save([
                    'header_transparent' => $enabled,
                ]);
            } else {
                \Gallery\Services\theme_layout_safe_save($key, $enabled);
            }
            $ok = true;
            $message = t('admin.features.saved', 'Saved');
        } catch (\InvalidArgumentException) {
            // Expected policy/capability refusals have no storage side effects.
        }
    }
    $mutation = \Gallery\Core\admin_mutation_descriptor(
        'settings.update', 'settings', 'update',
    );
    $fallback = ['redirect_url' => url_for('admin_theme') . '#admin-theme-tab-appearance'];
    $payload = $ok
        ? \Gallery\Core\admin_mutation_success_envelope(
            $message, $mutation, null, [], $fallback,
        )
        : \Gallery\Core\admin_mutation_error_envelope(
            $message, 'appearance_switch_refused', $mutation, $fallback,
        );
    $payload['setting_values'] = $known
        ? [$key => \Gallery\Services\theme_appearance_switch_value($key)] : [];
    http_response_code($ok ? 200 : 422);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Render the Theme appearance tab.
 *
 * @param array<string,string|int|bool> $theme Current normalized scalar Theme preferences.
 * @param string $themeBackgroundUrl Current theme background URL.
 * @param bool $gpsMapsFeatureEnabled Whether GPS map appearance settings are enabled.
 * @param array{columns:int,rows:int,items_per_page:int} $tagPageGridSettings Prepared tag-page dimensions and capacity.
 * @param string $tagPageDescriptionLayout Tag-page gallery-card layout.
 * @return void Sends prepared values to the Appearance presentation renderer.
 */
function render_admin_theme_appearance_tab(
    array $theme,
    string $themeBackgroundUrl,
    bool $gpsMapsFeatureEnabled,
    array $tagPageGridSettings,
    string $tagPageDescriptionLayout,
): void {
    // $appearanceSubtab stores an optional deep-link target supplied by contextual Admin links.
    $appearanceSubtab = (string) ($_GET['appearance_subtab'] ?? '');
    if (in_array(
        $appearanceSubtab,
        ['colors', 'width-map', 'gallery-tags', 'animations', 'advanced'],
        true,
    )) {
        $appearanceSubtab = 'admin-theme-appearance-subtab-' . $appearanceSubtab;
    }
    $appearanceSubtabOptions = [
        'admin-theme-appearance-subtab-colors',
        'admin-theme-appearance-subtab-width-map',
        'admin-theme-appearance-subtab-gallery-tags',
        'admin-theme-appearance-subtab-animations',
        'admin-theme-appearance-subtab-advanced',
    ];
    if (!in_array($appearanceSubtab, $appearanceSubtabOptions, true)) {
        $appearanceSubtab = 'admin-theme-appearance-subtab-colors';
    }

    // Keep service-owned normalization and policy outside the presentation layer.
    $gpsPinEnabled = (string) ($theme['gps_pin_enabled'] ?? '1') === '1';
    $gpsPinBackgroundEnabled =
        (string) ($theme['gps_pin_background_enabled'] ?? '1') === '1';
    $gpsPinSize = theme_gps_pin_size_value($theme['gps_pin_size'] ?? null);
    $gpsPinBackgroundSize = theme_gps_pin_background_size_value(
        $theme['gps_pin_background_size'] ?? null,
    );
    $pageWidthMode = theme_page_width_mode(
        (string) ($theme['page_width'] ?? 'default'),
    );
    $customPageWidth = theme_page_width_custom_value(
        $theme['page_width_custom'] ?? null,
    );
    $heroTagVisibleLimit = theme_hero_tag_visible_limit();
    $heroTagDisplayAll = theme_hero_tag_display_all_enabled();
    $heroTagScrollbarEnabled = theme_hero_tag_scrollbar_enabled();
    $heroTagScrollbarRows = theme_hero_tag_scrollbar_rows();
    $heroTagSortMode = theme_hero_tag_sort_mode();

    $descriptionLayouts = [];
    foreach (gallery_description_layout_options() as $descriptionLayoutOption) {
        $descriptionLayouts[] = [
            'value' => $descriptionLayoutOption,
            'label' => gallery_description_layout_label(
                $descriptionLayoutOption,
            ),
        ];
    }

    $siteName = site_name();
    $globalDescriptionLayout = theme_gallery_description_layout();
    $preview = array_replace($theme, [
        'component_appearance_css' => \Gallery\Services\theme_component_appearance_declarations($theme),
        'public_tag_appearance_css' => \Gallery\Services\theme_public_tag_appearance_declarations($theme),
        'site_name' => $siteName,
        'page_width' => $pageWidthMode,
        'page_width_custom' => $customPageWidth,
        'gallery_description_layout' => $globalDescriptionLayout,
        'tag_page_gallery_grid_columns' =>
            (int) $tagPageGridSettings['columns'],
        'tag_page_gallery_grid_rows' => (int) $tagPageGridSettings['rows'],
    ]);
    view_render_admin_theme_appearance_tab([
        'theme' => $theme,
        'switch_defaults' => \Gallery\Services\theme_appearance_switch_defaults(),
        'preference_url' => url_for('admin_theme'),
        'advanced' => [
            'definitions' =>
                \Gallery\Services\theme_advanced_appearance_definitions(),
            'values' => \Gallery\Services\theme_advanced_appearance_settings(),
        ],
        'theme_background_url' => $themeBackgroundUrl,
        'gps_maps_feature_enabled' => $gpsMapsFeatureEnabled,
        'gps_pin_enabled' => $gpsPinEnabled,
        'gps_pin_background_enabled' => $gpsPinBackgroundEnabled,
        'gps_pin_size' => $gpsPinSize,
        'gps_pin_background_size' => $gpsPinBackgroundSize,
        'page_width_mode' => $pageWidthMode,
        'custom_page_width' => $customPageWidth,
        'tag_page_grid_settings' => $tagPageGridSettings,
        'tag_page_description_layout' => $tagPageDescriptionLayout,
        'theme_gallery_description_layout' => $globalDescriptionLayout,
        'description_layouts' => $descriptionLayouts,
        'hero_tag_visible_limit' => $heroTagVisibleLimit,
        'hero_tag_display_all' => $heroTagDisplayAll,
        'hero_tag_scrollbar_enabled' => $heroTagScrollbarEnabled,
        'hero_tag_scrollbar_rows' => $heroTagScrollbarRows,
        'hero_tag_sort_mode' => $heroTagSortMode,
        'gallery_info_motion_ms' => (int) (
            $theme['gallery_info_motion_ms'] ?? 320
        ),
        'admin_side_panel_motion_ms' => (int) (
            $theme['admin_side_panel_motion_ms'] ?? 260
        ),
        'site_name' => $siteName,
        'preview' => $preview,
        'admin_tags_url' => url_for('admin_tags'),
        'active_subtab' => $appearanceSubtab,
        'max_columns' => CMS_PAGINATION_MAX_COLUMNS,
        'max_rows' => CMS_PAGINATION_MAX_ROWS,
    ]);
}
