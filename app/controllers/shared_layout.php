<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/shared_layout.php
 * Module Type: Controller
 *
 * Purpose:
 *   Prepares view models for the shared public/admin layout, including preview-safe viewer and test-run state.
 *
 * Responsibilities:
 *   - Resolve shared header, footer, branding, account, and feature-policy state
 *   - Prepare public language-selector presentation data before Views render it
 *   - Prepare browser-i18n dictionaries and cacheable asset URLs
 *   - Prepare authorized visual-preview background ownership without changing ordinary render lookups
 *   - Keep shared Views independent from Service-layer calls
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
 *   - This controller is a presentation-boundary adapter. It must not render HTML.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\anonymous_preview_url;
use function Gallery\Core\asset_url;
use function Gallery\Core\current_login_return_target;
use function Gallery\Core\current_user;
use function Gallery\Core\public_visual_preview_url;
use function Gallery\Core\request_mount_url;
use function Gallery\Core\url_for;
use function Gallery\Services\admin_legacy_upload_navigation_enabled;
use function Gallery\Services\admin_test_run_active;
use function Gallery\Services\admin_test_run_panel_model;
use function Gallery\Services\app_setting;
use function Gallery\Services\application_update_nav_label;
use function Gallery\Services\application_update_pending;
use function Gallery\Services\cms_github_project_url;
use function Gallery\Services\current_viewer;
use function Gallery\Services\custom_css_path;
use function Gallery\Services\custom_css_url;
use function Gallery\Services\custom_css_overrides_state;
use function Gallery\Services\dev_mode_enabled;
use function Gallery\Services\favicon_asset_url;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\gallery_branding_asset_url;
use function Gallery\Services\gallery_branding_schema_ready;
use function Gallery\Services\seo_request_guard_public_canonical_url;
use function Gallery\Services\site_name;
use function Gallery\Services\theme_admin_side_panel_motion_ms;
use function Gallery\Services\theme_branding_asset_url;
use function Gallery\Services\theme_favorite_gallery_navigation_items;
use function Gallery\Services\theme_page_width_mode;
use function Gallery\Services\theme_settings;
use function Gallery\Services\theme_background_visual_editor_context;
use function Gallery\Core\theme_cache_key;
use function Gallery\Services\translation_active_language;
use function Gallery\Services\translation_admin_language;
use function Gallery\Services\translation_remember_admin_language;
use function Gallery\Services\auth_user_email_schema_status;
use function Gallery\Services\schema_inspection_is_available;
use function Gallery\Services\translation_default_language;
use function Gallery\Services\translation_language_allowed;
use function Gallery\Services\translation_language_dir;
use function Gallery\Services\translation_language_presentation;
use function Gallery\Services\translation_load_language;
use function Gallery\Services\translation_normalize_language_code;
use function Gallery\Services\translation_public_language_url;
use function Gallery\Services\translation_public_language_selector_design;
use function Gallery\Services\translation_public_language_selector_design_style;
use function Gallery\Services\translation_public_language_selector_enabled;
use function Gallery\Services\translation_public_language_selector_languages;
use function Gallery\Services\viewer_accounts_enabled;
use function Gallery\Services\viewer_http_open_registration_available;
use function Gallery\Views\view_browser_i18n_public_features;

/**
 * Return the complete stylesheet set used by authenticated and Admin screens.
 * @return list<string> Ordered public-root-relative stylesheet paths.
 */
function shared_layout_admin_stylesheet_files(): array
{
    return [
        'assets/styles/base.css',
        'assets/styles/ui-tokens.css',
        'assets/styles/ui-field.css',
        'assets/styles/ui-surface.css',
        'assets/styles/ui-help.css',
        'assets/styles/ui-disclosure.css',
        'assets/styles/ui-feedback.css',
        'assets/styles/ui-progress.css',
        'assets/styles/ui-dialog.css',
        'assets/styles/ui-chip.css',
        'assets/styles/ui-tabs.css',
        'assets/styles/ui-table.css',
        'assets/styles/public.css',
        'assets/styles/ui-button.css',
        'assets/styles/lightbox.css',
        'assets/styles/admin.css',
        'assets/styles/admin-layout.css',
        'assets/styles/admin-dashboard.css',
        'assets/styles/gallery-consistency.css',
        'assets/styles/admin-maintenance-center.css',
        'assets/styles/admin-cron.css',
        'assets/styles/admin-telemetry.css',
        'assets/styles/admin-logs.css',
        'assets/styles/admin-subtabs.css',
        'assets/styles/admin-theme-preview.css',
        'assets/styles/admin-setup-wizard.css',
        'assets/styles/admin-reordering.css',
        'assets/styles/admin-public-widgets.css',
        'assets/styles/admin-media-tools.css',
        'assets/styles/admin-theme-editor.css',
        'assets/styles/admin-theme-appearance.css',
        'assets/styles/admin-theme-media.css',
        'assets/styles/admin-theme-layout.css',
        'assets/styles/admin-theme-language.css',
        'assets/styles/admin-theme-custom-css.css',
        'assets/styles/admin-gallery-list.css',
        'assets/styles/admin-smart-galleries.css',
        'assets/styles/admin-gallery-title-completion.css',
        'assets/styles/admin-patch-notes.css',
        'assets/styles/admin-update.css',
        'assets/styles/admin-tags.css',
        'assets/styles/admin-music.css',
        'assets/styles/side-panel.css',
        'assets/styles/admin-gallery-create.css',
        'assets/styles/admin-duplicate-photo-detector.css',
        'assets/styles/admin-cinematic.css',
        'assets/styles/admin-settings.css',
        'assets/styles/utilities.css',
        'assets/styles.css',
        'assets/styles/admin-gallery-api.css',
        'assets/styles/admin-gallery-access.css',
        'assets/styles/admin-gallery-display.css',
        'assets/styles/admin-gallery-media.css',
        'assets/styles/admin-navigation.css',
        'assets/styles/breadcrumbs.css',
        'assets/styles/admin-feature-settings.css',
        'assets/styles/ui-switch.css',
    ];
}

/**
 * Return the visitor stylesheet set in its established cascade order.
 *
 * PDF and music visitors use the feature table styles in lightbox.css.
 * Viewer Collections uses shared record rows on its own route.
 * @param string $page Current route identifier, or an empty string for the common visitor assets.
 * @return list<string> Ordered public-root-relative stylesheet paths.
 */
function shared_layout_public_stylesheet_files(string $page = ''): array
{
    return [
        'assets/styles/base.css',
        'assets/styles/ui-tokens.css',
        'assets/styles/ui-field.css',
        'assets/styles/ui-surface.css',
        'assets/styles/ui-help.css',
        'assets/styles/ui-disclosure.css',
        'assets/styles/ui-feedback.css',
        'assets/styles/ui-progress.css',
        'assets/styles/ui-dialog.css',
        'assets/styles/ui-chip.css',
        'assets/styles/ui-tabs.css',
        ...($page === 'viewer_collections' ? ['assets/styles/ui-table.css'] : []),
        'assets/styles/public.css',
        'assets/styles/ui-button.css',
        'assets/styles/lightbox.css',
        'assets/styles/public-shared.css',
        'assets/styles/public-content-widgets.css',
        'assets/styles/utilities.css',
        'assets/styles.css',
        'assets/styles/breadcrumbs.css',
        'assets/styles/ui-switch.css',
    ];
}

/**
 * Select the existing stylesheet set for one prepared layout context.
 * @param string $bodyClass Rendered body class for the public or Admin page family.
 * @param array{id?:int|string,username?:string,email?:string|null}|null $user Authenticated application user, or null for an anonymous visitor.
 * @param bool $anonymousPreview Whether an Admin selected the anonymous visitor presentation.
 * @param string $page Current route identifier, or an empty string for the common assets of the context.
 * @return list<string> Ordered common stylesheets and any route-specific stylesheets for this context.
 */
function shared_layout_stylesheet_files_for_context(
    string $bodyClass,
    ?array $user,
    bool $anonymousPreview,
    string $page = '',
): array {
    if ($bodyClass !== 'admin-page' && ($user === null || $anonymousPreview)) {
        return shared_layout_public_stylesheet_files($page);
    }
    $files = shared_layout_admin_stylesheet_files();
    if (
        $bodyClass !== 'admin-page'
        && !in_array('assets/styles/public-content-widgets.css', $files, true)
    ) {
        $files[] = 'assets/styles/public-content-widgets.css';
    }
    if (
        $bodyClass !== 'admin-page'
        && $user !== null
        && !$anonymousPreview
        && !in_array('assets/styles/public-shared.css', $files, true)
    ) {
        $lightboxIndex = array_search(
            'assets/styles/lightbox.css',
            $files,
            true,
        );
        $insertAt = $lightboxIndex === false ? 2 : (int) $lightboxIndex + 1;
        array_splice($files, $insertAt, 0, ['assets/styles/public-shared.css']);
    }
    return $files;
}

/**
 * Prepare ordered stylesheet hrefs for the Admin or public document.
 * @param string $bodyClass Rendered body class for the current page family.
 * @param array{id?:int|string,username?:string,email?:string|null}|null $user Authenticated application user, or null for an anonymous visitor.
 * @param bool $anonymousPreview Whether visitor visibility rules were selected.
 * @param bool $visualPreview Whether same-origin resource requests should carry visual-preview context.
 * @param array<string,string|int|bool> $theme Current theme settings used by the Theme stylesheet cache key.
 * @param string $customCssUrl Optional installed Custom CSS URL prepared by its owner.
 * @param int $customCssVersion Installed Custom CSS file modification time used for cache invalidation.
 * @param string $page Current route identifier, or an empty string for the common assets of the context.
 * @return list<string> Versioned built-in hrefs for Admin, or the full public cascade with its optional preview context.
 */
function shared_layout_stylesheet_urls(
    string $bodyClass,
    ?array $user,
    bool $anonymousPreview,
    bool $visualPreview,
    array $theme,
    string $customCssUrl,
    int $customCssVersion,
    string $page = '',
): array {
    $urls = [];
    $adminDocument = $bodyClass === 'admin-page';
    $visualPreview = !$adminDocument && $visualPreview;
    foreach (shared_layout_stylesheet_files_for_context(
        $bodyClass,
        $user,
        $anonymousPreview,
        $page,
    ) as $styleFile) {
        $stylePath = dirname(__DIR__, 2) . '/public/' . $styleFile;
        if (!is_file($stylePath)) {
            continue;
        }
        $href = $visualPreview
            ? shared_layout_preview_asset_href(
                $styleFile,
                'v=' . rawurlencode((string) filemtime($stylePath)),
                $anonymousPreview,
            )
            : asset_url($styleFile) . '?v=' . filemtime($stylePath);
        $urls[] = $href;
    }
    if ($adminDocument) {
        // Even a global selector in an installed public stylesheet must stay out of Admin.
        return $urls;
    }
    if ($customCssUrl !== '') {
        $urls[] = $visualPreview
            ? shared_layout_preview_asset_href(
                'assets/custom.css',
                'v=' . rawurlencode((string) $customCssVersion),
                $anonymousPreview,
            )
            : $customCssUrl . '?v=' . rawurlencode((string) $customCssVersion);
    }
    $themeCssUrl = $visualPreview
        ? shared_layout_preview_route_href('theme_css', $anonymousPreview)
        : url_for('theme_css');
    $urls[] =
        $themeCssUrl . '&v=' . rawurlencode((string) theme_cache_key($theme));
    $mobileCssPath =
        dirname(__DIR__, 2) . '/public/assets/styles/mobile-gallery.css';
    if (is_file($mobileCssPath)) {
        $urls[] = $visualPreview
            ? shared_layout_preview_asset_href(
                'assets/styles/mobile-gallery.css',
                'v=' . rawurlencode((string) filemtime($mobileCssPath)),
                $anonymousPreview,
            )
            : asset_url('assets/styles/mobile-gallery.css')
            . '?v='
            . filemtime($mobileCssPath);
    }
    return $urls;
}

/**
 * Decorate the canonical app-owned asset URL with visual-preview context.
 * @param string $assetPath Path under the public assets directory.
 * @param string $query Query cache key without a leading question mark.
 * @param bool $anonymous Whether the current visual preview uses anonymous visitor visibility.
 * @return string Same-origin mounted stylesheet URL with inherited preview context.
 */
function shared_layout_preview_asset_href(
    string $assetPath,
    string $query,
    bool $anonymous,
): string {
    $url = asset_url($assetPath);
    if ($query !== '') {
        $url .= (str_contains($url, '?') ? '&' : '?') . ltrim($query, '?&');
    }
    return public_visual_preview_url($url, $anonymous);
}

/**
 * Build one app-owned query route from the actual request mount for a preview document.
 * @param string $page Canonical route identifier to preserve.
 * @param bool $anonymous Whether the current visual preview uses anonymous visitor visibility.
 * @return string Same-origin mounted route URL with inherited preview context.
 */
function shared_layout_preview_route_href(string $page, bool $anonymous): string
{
    $path = request_mount_url('index.php?page=' . rawurlencode($page));
    return public_visual_preview_url($path, $anonymous);
}

/**
 * Prepare optional artwork for the shared public header.
 *
 * @param ?array $currentGallery Current gallery row or null.
 * @param bool $publicOnly Whether unpublished/private gallery assets must remain hidden.
 * @param string $bodyClass Resolved page family class.
 * @return array{banner_url:string,logo_url:string,separator_url:string} Resolved artwork URLs for the public header, with empty values when unavailable.
 */
function shared_layout_branding_model(
    ?array $currentGallery,
    bool $publicOnly,
    string $bodyClass,
): array {
    $model = [
        'banner_url' => '',
        'logo_url' => '',
        'separator_url' => '',
    ];
    if ($bodyClass !== 'public-page') {
        return $model;
    }

    if ($currentGallery !== null && gallery_branding_schema_ready()) {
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
    if ($model['banner_url'] === '') {
        $model['banner_url'] = theme_branding_asset_url('banner');
    }
    if ($model['separator_url'] === '') {
        $model['separator_url'] = theme_branding_asset_url('separator');
    }
    return $model;
}

/**
 * Prepare the public language selector so the View only renders supplied values.
 *
 * @param string $requestUri Current request URI.
 * @param string $scriptName Current front-controller script name.
 * @param array{preset?:string,orientation?:string,density?:string,alignment?:string,active_style?:string,show_codes?:bool,show_names?:bool,show_flags?:bool} $design Normalized selector design also used by the Theme stylesheet.
 * @return array{enabled:bool,items:list<array{code:string,name:string,flag_asset:string,active:bool,url:string}>,classes?:string,show_codes?:bool,show_names?:bool,show_flags?:bool} Prepared language-selector state, including enabled selector choices when available.
 */
function shared_layout_language_selector_model(
    string $requestUri,
    string $scriptName,
    array $design,
): array {
    if (!translation_public_language_selector_enabled()) {
        return ['enabled' => false, 'items' => []];
    }

    $activeLanguage = translation_active_language();
    $presentations = translation_language_presentation();
    $preset = (string) ($design['preset'] ?? 'default');
    $items = [];
    foreach (translation_public_language_selector_languages() as $language) {
        $presentation = $presentations[$language] ?? [
            'name' => strtoupper($language),
            'flag_asset' => '',
        ];
        $items[] = [
            'code' => $language,
            'name' => trim(
                (string) ($presentation['name'] ?? strtoupper($language)),
            ),
            'flag_asset' => trim((string) ($presentation['flag_asset'] ?? '')),
            'active' => $language === $activeLanguage,
            'url' => translation_public_language_url(
                $language,
                $requestUri,
                $scriptName,
            ),
        ];
    }

    return [
        'enabled' => true,
        'classes' =>
            'public-language-switcher language-preset-'
                . $preset
                . ' language-orientation-'
                . (string) ($design['orientation'] ?? 'horizontal')
                . ' language-density-'
                . (string) ($design['density'] ?? 'normal')
                . ' language-align-'
                . (string) ($design['alignment'] ?? 'end')
                . ' language-active-'
                . (string) ($design['active_style'] ?? 'filled'),
        'show_codes' => !empty($design['show_codes']),
        'show_names' => !empty($design['show_names']),
        'show_flags' => !empty($design['show_flags']),
        'items' => $items,
    ];
}

/**
 * Prepare capability, updater and request-surface state consumed by the Admin sidebar View.
 *
 * @return array{update_pending:bool,update_label:string,feature_enabled:array<string,bool>,admin_legacy_upload_navigation_enabled:bool,theme_widgets_active:bool} Prepared sidebar state, including the Theme request's Widgets surface.
 */
function shared_layout_admin_chrome_model(): array
{
    $updatePending = application_update_pending();
    $featureEnabled = [];
    foreach ([
        'smart_galleries',
        'mobile_webdav',
        'media_renamer',
        'gallery_music',
        'upload_api',
        'telemetry',
        'complete_gallery_report',
        'navigation_data',
        'viewer_accounts',
    ] as $featureKey) {
        $featureEnabled[$featureKey] =
            feature_capability_effective_enabled($featureKey);
    }

    return [
        'update_pending' => $updatePending,
        'update_label' => application_update_nav_label($updatePending),
        'feature_enabled' => $featureEnabled,
        'admin_legacy_upload_navigation_enabled' =>
            admin_legacy_upload_navigation_enabled(),
        'support_access' => !empty((current_user() ?? [])['support_access']),
        'theme_widgets_active' =>
            ($_GET['widgets'] ?? null) === '1'
                || array_key_exists('widget_action', $_POST),
    ];
}

/**
 * Prepare the complete shared header model.
 *
 * @param array<string,scalar|null>|null $currentGallery Current database gallery row, including id/title/visibility and optional branding paths, or null.
 * @param bool $publicOnly Whether public-only gallery visibility rules apply.
 * @param array<string,scalar|array<array-key,scalar|null>|null> $requestQuery Transport query values used for canonical preview authorization and canonical-URL normalization.
 * @param string $requestUri Current request URI.
 * @param string $scriptName Current front-controller script name.
 * @param string $page Current route/page identifier; visual background editor metadata is document-only for Home and Gallery routes.
 * @param string $headExtras Already-buffered trusted head extras.
 * @return array{user?:array{id?:int|string,username?:string,email?:string|null,role?:string,support_access?:bool}|null,admin_account_url?:string,anonymous_preview?:bool,public_preview_url?:string,site_name?:string,admin_side_panel_motion_ms?:int|null,admin_component_appearance_css?:string,body_class?:string,page_width_class?:string,active_language?:string,favicon_url?:string|null,favicon_version?:string,custom_css_url?:string,custom_css_version?:int,custom_css_overrides_url?:string,stylesheet_urls?:list<string>,head_extras?:string,canonical_url?:string,dev_mode_active?:bool,branding?:array{banner_url:string,logo_url:string,separator_url:string},visual_background?:array{target:'theme'|'none',owner:'theme_image'|'theme_gallery_fallback'|'gallery_override'|'none',mode:'theme_image'|'upload'|'existing'|'collage'|'none',url:string}|null,language_selector?:array{enabled:bool,classes?:string,style?:string,show_codes?:bool,show_names?:bool,show_flags?:bool,items:list<array{code:string,name:string,flag_asset:string,active:bool,url:string}>},favorite_gallery_items?:list<array{id:int|string,title:string,url:string,gallery?:array<string,scalar|null>|null}>,visit_progress?:bool,viewer_accounts_enabled?:bool,viewer_logged_in?:bool,viewer_open_registration?:bool,update_pending?:bool,update_label?:string,admin_test_runs_enabled?:bool,admin_test_run_active?:bool,admin_login_return?:string,admin_chrome?:array{update_pending?:bool,update_label?:string,feature_enabled?:array<string,bool>,admin_legacy_upload_navigation_enabled?:bool}} Prepared header assets and policy; unreadable optional overrides use an empty public URL, and preview background metadata is populated only for active, allowed Home/Gallery document requests.
 */
function shared_layout_header_model(
    ?array $currentGallery,
    bool $publicOnly,
    array $requestQuery,
    string $requestUri,
    string $scriptName,
    string $page,
    string $headExtras = '',
): array {
    $user = current_user();
    $anonymousPreview = admin_anonymous_preview_active();
    $adminAccountUrl = '';
    if ($user && ($user['role'] ?? '') === 'admin' && !$anonymousPreview
        && empty($user['support_access'])) {
        translation_remember_admin_language(
            (int) $user['id'], translation_admin_language(),
        );
        if (schema_inspection_is_available(auth_user_email_schema_status())) {
            $adminAccountUrl = url_for('admin_account') . '#account-email';
        }
    }
    $siteName = site_name();
    $bodyClass = str_starts_with($page, 'admin') || $page === 'setup'
        ? 'admin-page'
        : 'public-page';
    $publicDocument = $bodyClass === 'public-page';
    $theme = $publicDocument ? theme_settings() : [];
    $adminComponentCss = $bodyClass === 'admin-page' && $page !== 'setup'
        ? \Gallery\Services\theme_component_appearance_declarations(
            \Gallery\Services\theme_advanced_appearance_settings(),
        )
        : '';
    // The shared error layout also renders denied requests, so a raw marker must not activate privileged preview metadata.
    $previewDecision = \Gallery\Services\public_visual_preview_request_decision(
        $page,
        strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
        is_array($user) && (string) ($user['role'] ?? '') === 'admin',
        $requestQuery,
    );
    $visualPreview =
        !empty($previewDecision['active'])
        && !empty($previewDecision['allowed']);
    // Media authorization failures reuse the public layout but do not load the deferred document-only background resolver.
    $visualPreviewDocument =
        $visualPreview && in_array($page, ['home', 'gallery'], true);
    $visualBackgroundContext = $visualPreviewDocument
    && $bodyClass === 'public-page'
        ? theme_background_visual_editor_context($currentGallery, $publicOnly)
        : null;
    $favoritePublicOnly = !$user || $anonymousPreview;
    $viewerAccounts = $bodyClass === 'public-page' && viewer_accounts_enabled();
    $viewerPrincipal = $anonymousPreview ? null : current_viewer();
    $adminTestRunEligible =
        !\Gallery\Services\public_visual_preview_is_active($requestQuery)
        && $bodyClass === 'public-page'
        && $user
        && !$anonymousPreview
        && in_array($page, ['gallery', 'smart_gallery'], true);
    $updatePending =
        $user && !$anonymousPreview && $bodyClass === 'public-page'
            ? application_update_pending()
            : false;
    $customCssUrl = $publicDocument ? custom_css_url() : null;
    $overrideCssUrl = '';
    if ($bodyClass === 'public-page') {
        try {
            $overrideCssUrl = custom_css_overrides_state()['url'];
        } catch (\RuntimeException|\InvalidArgumentException) {
            // An unreadable optional asset cannot prevent the visitor or administrator from opening the site.
            $overrideCssUrl = '';
        }
    }
    $customCssVersion = 0;
    if ($customCssUrl) {
        $customCssPath = custom_css_path();
        $customCssVersion = is_file($customCssPath)
            ? (int) filemtime($customCssPath)
            : 0;
    }
    if ($visualPreview && $overrideCssUrl !== '') {
        $overrideCssUrl = shared_layout_preview_asset_href(
            'assets/custom-overrides.css',
            (string) (parse_url($overrideCssUrl, PHP_URL_QUERY) ?? ''),
            $anonymousPreview,
        );
    }
    $selectorDesign = $publicDocument ? translation_public_language_selector_design() : [];
    $selectorStyle = $publicDocument
        ? translation_public_language_selector_design_style($selectorDesign)
        : '';
    $languageSelector = $publicDocument
        ? shared_layout_language_selector_model(
            $requestUri,
            $scriptName,
            $selectorDesign,
        )
        : ['enabled' => false, 'items' => []];
    if ($customCssUrl || $overrideCssUrl !== '' || $visualPreview) {
        // Keep the installed cascade when custom rules target these variables.
        $languageSelector['style'] = $selectorStyle;
    }
    $stylesheetUrls = shared_layout_stylesheet_urls(
        $bodyClass,
        is_array($user) ? $user : null,
        $anonymousPreview,
        $visualPreview,
        $theme + ['language_selector_style' => $selectorStyle],
        (string) ($customCssUrl ?: ''),
        $customCssVersion,
        $page,
    );

    return [
        'user' => is_array($user) ? $user : null,
        'admin_account_url' => $adminAccountUrl,
        'anonymous_preview' => $anonymousPreview,
        'public_preview_url' => $user && $bodyClass === 'public-page'
            && !$visualPreview
            && in_array($page, ['home', 'gallery', 'smart_gallery', 'tag'], true)
            ? anonymous_preview_url(
                current_login_return_target(),
                !$anonymousPreview,
            )
            : '',
        'site_name' => $siteName,
        'admin_side_panel_motion_ms' => $publicDocument ? null : theme_admin_side_panel_motion_ms(),
        'admin_component_appearance_css' => $adminComponentCss,
        'body_class' => $bodyClass,
        'page_width_class' => $bodyClass === 'public-page'
            ? ' page-width-'
            . theme_page_width_mode(
                (string) ($theme['page_width'] ?? 'default'),
            )
            : '',
        'active_language' => translation_active_language(),
        'favicon_url' => $publicDocument ? favicon_asset_url() : '',
        'favicon_version' => $publicDocument ? (string) app_setting('favicon_version', '1') : '',
        'custom_css_url' => (string) ($customCssUrl ?: ''),
        'custom_css_version' => $customCssVersion,
        'custom_css_overrides_url' => $overrideCssUrl,
        'stylesheet_urls' => $stylesheetUrls,
        'head_extras' => $headExtras,
        'canonical_url' =>
            $bodyClass === 'public-page'
            && stripos($headExtras, 'rel="canonical"') === false
            && stripos($headExtras, "rel='canonical'") === false
                ? seo_request_guard_public_canonical_url(
                    $page,
                    $currentGallery,
                    $requestQuery,
                )
                : '',
        'dev_mode_active' => (bool) (
            $user
            && !$anonymousPreview
            && dev_mode_enabled()
        ),
        'branding' => shared_layout_branding_model(
            $currentGallery,
            $publicOnly,
            $bodyClass,
        ),
        'visual_background' => $visualBackgroundContext,
        'language_selector' => $languageSelector,
        'favorite_gallery_items' =>
            theme_favorite_gallery_navigation_items($favoritePublicOnly),
        'viewer_accounts_enabled' => $viewerAccounts,
        'viewer_logged_in' => $viewerAccounts && $viewerPrincipal !== null,
        'viewer_open_registration' =>
            $viewerAccounts && viewer_http_open_registration_available(),
        'update_pending' => $updatePending,
        'update_label' => $updatePending
        || ($user && !$anonymousPreview && $bodyClass === 'public-page')
            ? application_update_nav_label($updatePending)
            : '',
        'admin_test_runs_enabled' =>
            $adminTestRunEligible
                && feature_capability_effective_enabled('admin_test_runs'),
        'admin_test_run_active' =>
            $adminTestRunEligible && admin_test_run_active(),
        'admin_login_return' => str_starts_with($page, 'viewer_')
            ? ''
            : current_login_return_target(),
        'admin_chrome' => $bodyClass === 'admin-page' && $user
            ? shared_layout_admin_chrome_model()
            : [],
        'visit_progress' => $user === null && $bodyClass === 'public-page'
            && in_array($page, ['home', 'gallery', 'smart_gallery', 'tag'], true),
    ];
}

/**
 * Resolve a safe language for browser-side translations.
 *
 * @param ?string $language Requested language code.
 * @return string Safe active language code.
 */
function shared_layout_browser_i18n_language(?string $language = null): string
{
    $candidate = translation_normalize_language_code((string) (
        $language ?? ''
    ));
    if ($candidate !== '' && translation_language_allowed($candidate)) {
        return $candidate;
    }
    return translation_active_language();
}

/**
 * Prepare merged dictionaries consumed by the pure browser-i18n View formatter.
 *
 * @param ?string $language Requested language code, or the active language.
 * @param ?string $fallbackLanguage Fallback catalog, or the configured default.
 * @return array{language:string,strings:array<string,string>} Resolved language
 *     and its dictionary with default strings retained for absent keys.
 */
function shared_layout_browser_i18n_model(
    ?string $language = null,
    ?string $fallbackLanguage = null,
): array {
    $resolvedLanguage = shared_layout_browser_i18n_language($language);
    $defaultLanguage = $fallbackLanguage !== null
        ? shared_layout_browser_i18n_language($fallbackLanguage)
        : translation_default_language();
    $strings = translation_load_language($defaultLanguage);
    if ($resolvedLanguage !== $defaultLanguage) {
        // Catalog keys are strings. Replace existing values without merge's
        // combined-entry preallocation; identical languages need no copy at all.
        $strings = array_replace(
            $strings, translation_load_language($resolvedLanguage),
        );
    }
    return [
        'language' => $resolvedLanguage,
        'strings' => $strings,
    ];
}

/**
 * Resolve the recognized browser feature names in stable asset-URL order.
 *
 * @param list<string> $features Requested public feature names.
 * @return list<string> Unique names from the public message allowlist.
 */
function shared_layout_browser_i18n_features(array $features): array
{
    return array_keys(array_intersect_key(
        view_browser_i18n_public_features(),
        array_fill_keys($features, true),
    ));
}

/**
 * Return a cache key for the external browser translation asset.
 *
 * @param ?string $language Requested language code.
 * @return string Stable cache key for the selected dictionaries.
 */
function shared_layout_browser_i18n_cache_key(?string $language = null): string
{
    $resolvedLanguage = shared_layout_browser_i18n_language($language);
    $defaultLanguage = translation_default_language();
    $paths = [dirname(__DIR__) . '/views/layout.php'];
    foreach (array_unique([$defaultLanguage, $resolvedLanguage]) as $code) {
        foreach (['json', 'php'] as $extension) {
            $path = translation_language_dir() . '/' . $code . '.' . $extension;
            $paths[] = $path;
        }
    }

    $revisions = ['features-v1', $resolvedLanguage, $defaultLanguage];
    foreach ($paths as $path) {
        if (is_file($path)) {
            $revisions[] = basename($path) . ':' . filemtime($path) . ':' . filesize($path);
        }
    }
    return substr(sha1(implode(':', $revisions)), 0, 12);
}

/**
 * Return the cacheable browser-i18n asset URL for one page family.
 *
 * @param bool $isAdminPage Whether the current audience is authorized for the admin catalog.
 * @param ?string $language Requested language code.
 * @param list<string>|null $publicFeatures Groups prepared for a public document, or null for an unscoped URL.
 * @return string Route URL for the browser translation asset.
 */
function shared_layout_browser_i18n_asset_url(
    bool $isAdminPage,
    ?string $language = null,
    ?array $publicFeatures = null,
): string {
    $resolvedLanguage = shared_layout_browser_i18n_language($language);
    $params = [
        'scope' => $isAdminPage ? 'admin' : 'public',
        'lang' => $resolvedLanguage,
        'v' => shared_layout_browser_i18n_cache_key($resolvedLanguage),
    ];
    if ($publicFeatures !== null) {
        $params['features'] = implode(',', shared_layout_browser_i18n_features($publicFeatures));
    }
    return url_for($isAdminPage ? 'admin_browser_i18n' : 'browser_i18n', $params);
}

/**
 * Prepare shared footer state before the View renders it.
 *
 * @param string $page Current route/page identifier.
 * @param list<string> $publicFeatures Prepared public features usable on this document.
 * @return array{has_admin_shell:bool,github_project_url:string,is_admin_page:bool,user:?array<string,mixed>,anonymous_preview:bool,browser_i18n_asset_url:string,admin_test_run_panel:array<string,mixed>} Prepared shared footer state for the current route.
 */
function shared_layout_footer_model(string $page, array $publicFeatures = []): array
{
    $isAdminPage = str_starts_with($page, 'admin') || $page === 'setup';
    $user = current_user();
    $anonymousPreview = admin_anonymous_preview_active();
    $adminCatalog = ($user['role'] ?? '') === 'admin' && !$anonymousPreview;
    return [
        'has_admin_shell' => $isAdminPage && (bool) $user,
        'github_project_url' => cms_github_project_url(),
        'is_admin_page' => $isAdminPage,
        'user' => is_array($user) ? $user : null,
        'anonymous_preview' => $anonymousPreview,
        'browser_i18n_asset_url' => $adminCatalog || $publicFeatures !== []
            ? shared_layout_browser_i18n_asset_url(
                $adminCatalog,
                translation_active_language(),
                $isAdminPage && $adminCatalog ? null : $publicFeatures,
            )
            : '',
        'admin_test_run_panel' => admin_test_run_panel_model(),
    ];
}
