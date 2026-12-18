<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_theme_custom_css.php
 * Module Type: Controller
 *
 * Purpose:
 *   Renders custom CSS preset, upload, and reset controls.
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
 *   2026-10-09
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
use function Gallery\Core\public_visual_preview_home_url;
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
use function Gallery\Views\view_render_admin_theme_custom_css_tab;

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
 * Render the Theme custom CSS tab with a server-generated public visual-preview URL.
 * @return void Passes CSS readiness independently from the optional Theme-image readiness, page-width baseline and preview URL to the view.
 */
function render_admin_theme_custom_css_tab(): void
{
    // The installed file is authoritative; its marker records only the last selected source.
    $state = \Gallery\Services\custom_css_state();
    $lastPresetLabel = '';
    // $presetOptions stores presentation-only preset rows for the Theme view.
    $presetOptions = [];
    foreach (custom_css_presets() as $filename => $path) {
        // Variable $label stores this steps working value.
        $label = ucwords(str_replace(
            ['-', '_'],
            ' ',
            pathinfo((string) $filename, PATHINFO_FILENAME),
        ));
        $presetOptions[] = [
            'filename' => (string) $filename,
            'label' => $label,
        ];
        if ($state['preset'] === (string) $filename) {
            $lastPresetLabel = t(
                'admin.theme.custom_css.last_preset',
                'Last selected preset: {preset}',
                ['preset' => $label],
            );
        }
    }
    if ($state['preset'] === 'uploaded') {
        $lastPresetLabel = t(
            'admin.theme.custom_css.source_uploaded',
            'Uploaded stylesheet',
        );
    } elseif ($lastPresetLabel === '' && $state['active']) {
        $lastPresetLabel = t(
            'admin.theme.custom_css.source_custom',
            'Custom stylesheet',
        );
    }
    $errors = (array) ($_SESSION['cms_custom_css_errors'] ?? []);
    unset($_SESSION['cms_custom_css_errors']);
    $overrideState = ['text' => '', 'revision' => '', 'url' => ''];
    $overrideReady = true;
    try {
        $overrideState = \Gallery\Services\custom_css_overrides_state();
    } catch (\RuntimeException|\InvalidArgumentException) {
        $overrideReady = false;
        $errors[] = t(
            'admin.theme.overrides.failed',
            'Overrides could not be read or saved. The previous stylesheet was kept. Check asset permissions and retry.',
        );
    }
    $overrideDraft = $_SESSION['cms_css_override_draft'] ?? null;
    $overrideNotice = $_SESSION['cms_css_override_notice'] ?? null;
    unset(
        $_SESSION['cms_css_override_draft'],
        $_SESSION['cms_css_override_notice'],
    );
    $themeSettings = \Gallery\Services\theme_settings();
    $background = [
        'available' => false,
        'revision' => '',
        'source' => '',
        'url' => '',
        'ready' => true,
    ];
    try {
        $background = \Gallery\Services\theme_background_editor_state();
        $background['ready'] = true;
    } catch (RuntimeException) {
        // An unreadable configured Theme image disables only image editing; the independent CSS editor remains usable.
        $background = [
            'available' => false,
            'revision' => '',
            'source' => '',
            'url' => '',
            'ready' => false,
        ];
    }

    view_render_admin_theme_custom_css_tab([
        'presets' => $presetOptions,
        'errors' => $errors,
        'overrides' => [
            'state' => $overrideState,
            'draft' => $overrideDraft,
            'notice' => $overrideNotice,
            'ready' => $overrideReady,
            'active' => !empty($_GET['css_editor']),
            'preview_url' => public_visual_preview_home_url(),
            'background' => $background,
            'page_width' => [
                'mode' => (string) ($themeSettings['page_width'] ?? 'default'),
                'custom_px' => (int) (
                    $themeSettings['page_width_custom'] ?? 1440
                ),
            ],
        ],
        'current_css' => [
            'active' => $state['active'],
            'status_label' => $state['active']
                ? t(
                    'admin.theme.custom_css.status_active',
                    'Custom stylesheet is active',
                )
                : t(
                    'admin.theme.custom_css.status_none',
                    'No custom stylesheet is installed',
                ),
            'preset_label' => $state['active'] ? $lastPresetLabel : '',
            'size_label' => $state['active']
                ? number_format($state['bytes'] / 1024, 1) . ' KB'
                : '',
            'modified_label' => $state['active'] && $state['modified'] > 0
                ? gmdate('Y-m-d H:i', $state['modified']) . ' UTC'
                : '',
            'public_url' => $state['active']
                ? $state['url'] . '?v=' . $state['modified']
                : '',
        ],
        'labels' => [
            'kicker' => t('admin.theme.custom_css.kicker', 'Custom CSS'),
            'title' => t(
                'admin.theme.custom_css.title',
                'Skins and manual CSS',
            ),
            'description' => t(
                'admin.theme.custom_css.description',
                'Use a preset skin or upload a stylesheet that loads after built-in CSS and saved theme controls.',
            ),
            'subtab_source' => t('admin.theme.subtab_css_source', 'CSS source'),
            'subtab_reset' => t(
                'admin.theme.subtab_css_reset',
                'Reset actions',
            ),
            'subtabs_label' => t(
                'admin.theme.custom_css.subtabs_label',
                'Custom CSS subsections',
            ),
            'legend' => t('admin.theme.custom_css.legend', 'Custom CSS'),
            'skin_label' => t(
                'admin.theme.custom_css.skin_label',
                'Custom CSS skin',
            ),
            'keep_current' => t(
                'admin.theme.custom_css.keep_current',
                'Keep current custom CSS',
            ),
            'skin_hint' => t(
                'admin.theme.custom_css.skin_hint',
                'Selecting a skin copies it from custom_css/ into the active custom stylesheet.',
            ),
            'file_label' => t(
                'admin.theme.custom_css.file_label',
                'Custom CSS file',
            ),
            'file_hint' => t(
                'admin.theme.custom_css.file_hint',
                'The public gallery loads the uploaded stylesheet before generated Theme rules. Saved CSS overrides remain independent.',
            ),
            'reset_legend' => t(
                'admin.theme.custom_css.reset_legend',
                'Reset actions',
            ),
            'reset_hint' => t(
                'admin.theme.custom_css.reset_hint',
                'Reset saved color overrides or remove the uploaded custom stylesheet without changing other Theme form values.',
            ),
            'reset_to_css' => t(
                'admin.theme.custom_css.reset_to_css',
                'Reset to CSS',
            ),
            'reset_custom_css' => t(
                'admin.theme.custom_css.reset_custom_css',
                'Reset custom CSS',
            ),
        ],
    ]);
}
