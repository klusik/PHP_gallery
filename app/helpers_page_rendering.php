<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/helpers_page_rendering.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Provides shared header/footer rendering, branding models, head/footer extras, version, and browser i18n helpers.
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
 *   2026-08-13
 */

declare(strict_types=1);

namespace Gallery\Core;

use PDO;
use RuntimeException;
use function Gallery\Controllers\shared_layout_branding_model;
use function Gallery\Controllers\shared_layout_browser_i18n_asset_url;
use function Gallery\Controllers\shared_layout_browser_i18n_model;
use function Gallery\Controllers\shared_layout_footer_model;
use function Gallery\Controllers\shared_layout_header_model;
use function Gallery\Services\app_setting;
use function Gallery\Services\admin_test_run_panel_model;
use function Gallery\Services\application_update_nav_label;
use function Gallery\Services\application_update_pending;
use function Gallery\Services\cms_github_project_url;
use function Gallery\Services\custom_css_path;
use function Gallery\Services\custom_css_url;
use function Gallery\Services\dev_mode_enabled;
use function Gallery\Services\dng_conversion_supported;
use function Gallery\Services\favicon_asset_url;
use function Gallery\Services\feature_flag_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_branding_asset_url;
use function Gallery\Services\gallery_branding_schema_ready;
use function Gallery\Services\gallery_cover_collage_images;
use function Gallery\Services\gallery_cover_image;
use function Gallery\Services\gallery_nsfw_requirement;
use function Gallery\Services\heic_conversion_supported;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\public_gallery_metadata;
use function Gallery\Services\public_gallery_sitemap_entries;
use function Gallery\Services\public_render_profile_count;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\public_sitemap_entries;
use function Gallery\Services\public_sitemap_image_last_modified;
use function Gallery\Services\public_sitemap_lastmod;
use function Gallery\Services\site_name;
use function Gallery\Services\t;
use function Gallery\Services\theme_branding_asset_url;
use function Gallery\Services\theme_favorite_gallery_navigation_items;
use function Gallery\Services\theme_page_width_mode;
use function Gallery\Services\theme_settings;
use function Gallery\Services\thumbnail_abs_path;
use function Gallery\Services\thumbnail_bound_filter_sizes;
use function Gallery\Services\thumbnail_existing_fallback;
use function Gallery\Services\thumbnail_metadata_select_renderable_variant;
use function Gallery\Services\thumbnail_serving_url;
use function Gallery\Services\thumbnail_sizes;
use function Gallery\Services\thumbnail_url;
use function Gallery\Services\translation_active_language;
use function Gallery\Services\translation_default_language;
use function Gallery\Services\translation_load_language;
use function Gallery\Services\translation_language_presentation;
use function Gallery\Services\translation_public_language_url;
use function Gallery\Services\translation_public_language_selector_enabled;
use function Gallery\Services\translation_public_language_selector_languages;
use function Gallery\Services\translation_public_language_selector_design;
use function Gallery\Services\translation_public_language_selector_design_style;
use function Gallery\Services\url_rewrite_should_emit_clean_urls;
use function Gallery\Views\view_admin_menu_item_is_active;
use function Gallery\Views\view_admin_menu_structure;
use function Gallery\Views\view_cms_browser_i18n_strings;
use function Gallery\Views\view_public_header_branding_model;
use function Gallery\Views\view_render_admin_sidebar;
use function Gallery\Views\view_render_admin_subtab_panel;
use function Gallery\Views\view_render_admin_subtabs;
use function Gallery\Views\view_render_admin_tab_panel;
use function Gallery\Views\view_render_admin_tabs;
use function Gallery\Views\view_render_browser_i18n_script;
use function Gallery\Views\view_render_footer;
use function Gallery\Views\view_render_gallery_json_ld;
use function Gallery\Views\view_render_header;
use function Gallery\Views\view_render_link_tag;
use function Gallery\Views\view_render_meta_tag;
use function Gallery\Views\view_render_missing_admin_email_notice;
use function Gallery\Views\view_render_public_seo_tags;

require_once __DIR__ . '/request_data.php';

/**
 * Return optional artwork for the shared public header.
 *
 * @param string $siteName Original site name supplied by the header caller.
 * @param ?array<string,mixed> $currentGallery Current gallery row, or null outside a gallery page.
 * @param bool $publicOnly Whether branding assets must follow public visibility policy.
 * @param string $bodyClass Body class that determines whether public branding is shown.
 * @return array{banner_url:string,logo_url:string,separator_url:string} Prepared public header artwork URLs.
 */
function public_header_branding_model(
    string $siteName,
    ?array $currentGallery = null,
    bool $publicOnly = true,
    string $bodyClass = 'public-page',
): array {
    if (function_exists('Gallery\Controllers\shared_layout_branding_model')) {
        return shared_layout_branding_model(
            $currentGallery,
            $publicOnly,
            $bodyClass,
        );
    }
    // $model stores URLs used by render_header without forcing callers to know the branding precedence.
    $model = [
        'banner_url' => '',
        'logo_url' => '',
        'separator_url' => '',
    ];
    if ($bodyClass !== 'public-page') {
        return $model;
    }
    if (
        $currentGallery !== null
        && function_exists('Gallery\\Services\\gallery_branding_schema_ready')
        && gallery_branding_schema_ready()
    ) {
        // Per-gallery artwork overrides Theme fallback artwork on that gallery page.
        $model['banner_url'] = gallery_branding_asset_url(
            $currentGallery,
            'banner',
            $publicOnly,
        );
        $model['logo_url'] = gallery_branding_asset_url(
            $currentGallery,
            'logo',
            $publicOnly,
        );
        $model['separator_url'] = gallery_branding_asset_url(
            $currentGallery,
            'separator',
            $publicOnly,
        );
    }
    if (
        $model['banner_url'] === ''
        && function_exists('Gallery\\Services\\theme_branding_asset_url')
    ) {
        $model['banner_url'] = theme_branding_asset_url('banner');
    }
    if (
        $model['separator_url'] === ''
        && function_exists('Gallery\\Services\\theme_branding_asset_url')
    ) {
        $model['separator_url'] = theme_branding_asset_url('separator');
    }
    return $model;
}

/**
 * Render configured favorite gallery shortcut links for fallback header rendering.
 *
 * @param array<int, array<string, mixed>> $items Resolved favorite gallery navigation items.
 * @return string Favorite gallery anchor markup, or an empty string when none are configured.
 */
function favorite_gallery_nav_html(array $items): string
{
    // $html stores the compact anchor list inserted into the shared header nav.
    $html = '';
    foreach ($items as $item) {
        // $url stores the final public gallery URL for one configured shortcut.
        $url = trim((string) ($item['url'] ?? ''));
        // $title stores the button label, normally the gallery title.
        $title = trim((string) ($item['title'] ?? ''));
        if ($url === '' || $title === '') {
            continue;
        }
        $html .=
            '<a class="nav-favorite-gallery" href="'
            . e($url)
            . '">'
            . e($title)
            . '</a>';
    }
    return $html;
}

/**
 * Prepare request-aware shared header data and render the document header.
 *
 * @param string $title Page title passed to the shared presentation view.
 * @param ?array<string,mixed> $currentGallery Optional gallery selected by the controller.
 * @param bool $publicOnly Whether branding assets must use public-safe variants.
 * @return void Render the shared header and its navigation.
 */
function render_header(
    string $title,
    ?array $currentGallery = null,
    bool $publicOnly = true,
): void {
    if (!function_exists('Gallery\Views\view_render_header')) {
        throw new RuntimeException(
            'Shared header view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    $requestQuery = request_data('query');
    $server = request_data('server');
    $requestUri = (string) ($server['REQUEST_URI'] ?? '');
    $scriptName = (string) ($server['SCRIPT_NAME'] ?? '/index.php');
    $page = (string) ($requestQuery['page'] ?? 'home');
    $headExtras = cms_head_extras_html();
    $model = shared_layout_header_model(
        $currentGallery,
        $publicOnly,
        $requestQuery,
        $requestUri,
        $scriptName,
        $page,
        $headExtras,
    );
    view_render_header($title, $model, $requestUri, $page);
}

/**
 * Replace buffered head markup for the next rendered page.
 *
 * @param string $html Trusted server-generated markup to emit in the next head.
 * @return void Replace any head markup previously buffered for this request.
 */
function set_cms_head_extras(string $html): void
{
    $GLOBALS['cms_head_extras'] = $html;
}

/**
 * Append trusted head markup for the next rendered page.
 *
 * @param string $html Trusted server-generated markup to append.
 * @return void Preserve existing head markup and append the supplied content.
 */
function append_cms_head_extras(string $html): void
{
    $GLOBALS['cms_head_extras'] =
        (string) ($GLOBALS['cms_head_extras'] ?? '') . $html;
}

/**
 * Return buffered head markup and clear it after rendering.
 *
 * @return string All head markup buffered for this request, then clear the buffer.
 */
function cms_head_extras_html(): string
{
    // $html stores an intermediate value used by the surrounding gallery workflow.
    $html = (string) ($GLOBALS['cms_head_extras'] ?? '');
    $GLOBALS['cms_head_extras'] = '';
    return $html;
}

/**
 * Append an inline footer script for the next rendered page.
 *
 * @param string $script Trusted server-generated JavaScript source.
 * @return void Queue the script for inclusion in the next rendered footer.
 */
function append_cms_footer_script(string $script): void
{
    $GLOBALS['cms_footer_scripts'] = (array) (
        $GLOBALS['cms_footer_scripts'] ?? []
    );
    $GLOBALS['cms_footer_scripts'][] = $script;
}

/**
 * Append raw footer HTML for the next rendered page.
 *
 * @param string $html Trusted server-generated footer markup.
 * @return void Queue the markup for inclusion in the next rendered footer.
 */
function append_cms_footer_html(string $html): void
{
    $GLOBALS['cms_footer_html'] = (array) ($GLOBALS['cms_footer_html'] ?? []);
    $GLOBALS['cms_footer_html'][] = $html;
}

/**
 * Record browser message groups for features prepared for the current document.
 *
 * @param string ...$features Public feature names from the browser allowlist.
 * @return void Record each feature once for the footer's single catalog request.
 */
function register_public_browser_i18n_features(string ...$features): void
{
    $GLOBALS['cms_public_browser_i18n_features'] = array_replace(
        $GLOBALS['cms_public_browser_i18n_features'] ?? [],
        array_fill_keys($features, true),
    );
}

/**
 * Return buffered footer scripts and clear them after rendering.
 *
 * @return string Script tags and queued footer blocks in order, then clear both buffers.
 */
function cms_footer_scripts_html(): string
{
    // $scripts stores an intermediate value used by the surrounding gallery workflow.
    $scripts = (array) ($GLOBALS['cms_footer_scripts'] ?? []);
    $GLOBALS['cms_footer_scripts'] = [];
    // $html stores an intermediate value used by the surrounding gallery workflow.
    $html = '';
    foreach ($scripts as $script) {
        $html .= "\n        <script>" . $script . '</script>';
    }
    // $footerHtml stores raw footer HTML snippets prepared by trusted server-side code.
    $footerHtml = (array) ($GLOBALS['cms_footer_html'] ?? []);
    $GLOBALS['cms_footer_html'] = [];
    foreach ($footerHtml as $snippet) {
        $html .= "\n\n        " . (string) $snippet;
    }
    return $html;
}

/**
 * Read the current application version directly from app/bootstrap.php.
 *
 * @return string Parsed application version, or the bootstrap version constant.
 */
function cms_current_version(): string
{
    static $version = null;
    if ($version !== null) {
        return $version;
    }

    // $bootstrapPath stores an intermediate value used by the surrounding gallery workflow.
    $bootstrapPath = dirname(__DIR__) . '/app/bootstrap.php';
    // $bootstrap stores an intermediate value used by the surrounding gallery workflow.
    $bootstrap = is_file($bootstrapPath)
        ? (string) file_get_contents($bootstrapPath)
        : '';
    if (preg_match(
        "/const\s+CMS_VERSION\s*=\s*['\"]([^'\"]+)['\"]\s*;/i",
        $bootstrap,
        $match,
    )) {
        // $version stores an intermediate value used by the surrounding gallery workflow.
        $version = trim((string) $match[1]);
        return $version;
    }

    return $version = CMS_VERSION;
}

/**
 * Return translated strings used by browser-side modules.
 *
 * @return array<string,string> Public browser strings merged with defaults, or an empty catalog when the formatter is unavailable.
 */
function cms_browser_i18n_strings(): array
{
    // Do not fall back to an unfiltered dictionary if the view is unavailable.
    // Browser consumers retain their own literal fallback strings in that case.
    if (!function_exists('Gallery\\Views\\view_cms_browser_i18n_strings')) {
        return [];
    }
    if (function_exists('Gallery\\Controllers\\shared_layout_browser_i18n_model')) {
        $model = shared_layout_browser_i18n_model();
        return view_cms_browser_i18n_strings((array) ($model['strings'] ?? []));
    }

    $activeStrings = translation_load_language(translation_active_language());
    $defaultStrings = translation_load_language(translation_default_language());
    return view_cms_browser_i18n_strings(array_replace($defaultStrings, $activeStrings));
}

/**
 * Render translated strings for browser-side modules before the ES module entrypoint loads.
 *
 * @return void Select the browser script variant from the normalized request page.
 */
function render_browser_i18n_script(): void
{
    if (!function_exists('Gallery\Views\view_render_browser_i18n_script')) {
        throw new RuntimeException(
            'Browser i18n view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    $user = current_user();
    $adminCatalog = ($user['role'] ?? '') === 'admin' && !admin_anonymous_preview_active();
    view_render_browser_i18n_script(shared_layout_browser_i18n_asset_url(
        $adminCatalog,
    ));
}

/**
 * Render the shared footer and JavaScript include for the current page.
 *
 * @param string $publicWidgetFooterHtml Escaped and service-sanitized widget fragment prepared by the public View.
 * @return void Select the footer model from the normalized request page.
 */
function render_footer(string $publicWidgetFooterHtml = ''): void
{
    if (!function_exists('Gallery\Views\view_render_footer')) {
        throw new RuntimeException(
            'Shared footer view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    $page = (string) (request_data('query')['page'] ?? 'home');
    $publicFeatures = array_keys($GLOBALS['cms_public_browser_i18n_features'] ?? []);
    $GLOBALS['cms_public_browser_i18n_features'] = [];
    $model = shared_layout_footer_model($page, $publicFeatures);
    if (
        in_array($page, ['home', 'gallery'], true)
        && $publicWidgetFooterHtml !== ''
    ) {
        $model['public_widget_footer_html'] = $publicWidgetFooterHtml;
    }
    view_render_footer($page, $model);
}
