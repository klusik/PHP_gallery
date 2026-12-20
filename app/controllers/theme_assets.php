<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/theme_assets.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles request-level application logic for the related gallery feature.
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

use InvalidArgumentException;
use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\current_user;
use function Gallery\Core\css_value;
use function Gallery\Views\view_browser_i18n_javascript;
use function Gallery\Views\view_cms_browser_i18n_strings;
use function Gallery\Services\current_viewer;
use function Gallery\Services\favicon_path;
use function Gallery\Services\favicon_safe_size;
use function Gallery\Services\gallery_branding_mime_extension;
use function Gallery\Services\link_favicon_public_asset;
use function Gallery\Services\theme_background_asset_url;
use function Gallery\Services\theme_background_original_path;
use function Gallery\Services\theme_background_served_path;
use function Gallery\Services\theme_admin_side_panel_motion_ms_value;
use function Gallery\Services\theme_branding_asset_abs_path;
use function Gallery\Services\theme_branding_asset_kind;
use function Gallery\Services\theme_branding_separator_height_value;
use function Gallery\Services\theme_branding_separator_stretch_enabled;
use function Gallery\Services\theme_branding_separator_width_value;
use function Gallery\Services\theme_gps_pin_background_size_value;
use function Gallery\Services\theme_gps_pin_size_value;
use function Gallery\Services\theme_gallery_info_motion_ms_value;
use function Gallery\Services\theme_page_width_custom_value;
use function Gallery\Services\theme_settings;
use function Gallery\Services\translation_public_language_selector_design;
use function Gallery\Services\translation_public_language_selector_design_style;

/**
 * Stream browser-side translations as a cacheable JavaScript asset.
 * @return void Sends the JSON Admin catalog or JavaScript public catalog response.
 */
function cms_browser_i18n(): void
{
    // The requested scope is not an authorization credential.
    $adminScope = (string) ($_GET['page'] ?? '') === 'admin_browser_i18n';
    if ($adminScope && ((current_user()['role'] ?? '') !== 'admin'
        || admin_anonymous_preview_active())) {
        send_asset_cache_control('private, no-store, max-age=0');
        http_response_code(403);
        return;
    }
    $adminScopeJson = $adminScope
        && (string) ($_GET['format'] ?? '') === 'json'
        && (string) ($_GET['scope'] ?? '') === 'admin';
    $features = null;
    $sessionSpecific = false;
    if (!$adminScopeJson && array_key_exists('features', $_GET)) {
        $requested = $_GET['features'];
        $features = is_string($requested)
            ? shared_layout_browser_i18n_features(explode(',', $requested))
            : [];
        if ($requested !== implode(',', $features)) {
            send_asset_cache_control('private, no-store, max-age=0');
            http_response_code(400);
            return;
        }
        // A projected favourite control requires a Viewer session. Never put
        // an asset that can vary with that session in the shared cache.
        $sessionSpecific = in_array('favourites', $features, true);
        if ($sessionSpecific && (current_viewer() === null || admin_anonymous_preview_active())) {
            $features = array_values(array_diff($features, ['favourites']));
        }
    }
    $requestedLanguage = is_string($_GET['lang'] ?? null) ? $_GET['lang'] : '';
    $i18nModel = shared_layout_browser_i18n_model(
        $requestedLanguage,
        $adminScopeJson ? 'en' : null,
    );
    $strings = (array) ($i18nModel['strings'] ?? []);
    if ($adminScopeJson) {
        $payload = [
            'language' => (string) ($i18nModel['language'] ?? 'en'),
            'strings' => view_cms_browser_i18n_strings($strings, true),
        ];
        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $body = is_string($body) ? $body : '{"language":"en","strings":{}}';
        $contentType = 'application/json; charset=utf-8';
    } else {
        $body = view_browser_i18n_javascript(
            (string) ($i18nModel['language'] ?? 'en'),
            $strings,
            $adminScope,
            $features,
        );
        $contentType = 'application/javascript; charset=utf-8';
    }
    // Only a versioned, explicit public language has a shared cache identity.
    $versionedPublic = !$adminScope
        && !$sessionSpecific
        && $requestedLanguage !== ''
        && $requestedLanguage === ($i18nModel['language'] ?? '')
        && ($_GET['v'] ?? '') === shared_layout_browser_i18n_cache_key($requestedLanguage);
    $cacheControl = $versionedPublic
        ? 'public, max-age=31536000, immutable'
        : 'private, no-store, max-age=0';
    $etag = '"' . sha1($body) . '"';
    if ($versionedPublic && (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        header('ETag: ' . $etag);
        send_asset_cache_control($cacheControl);
        http_response_code(304);
        return;
    }

    header('Content-Type: ' . $contentType);
    header('ETag: ' . $etag);
    header('Content-Length: ' . (string) strlen($body));
    send_asset_cache_control($cacheControl);
    echo $body;
}

/**
 * Theme asset controllers.
 *
 * Streams generated CSS and stored theme/favicons assets through stable routes.
 * Filesystem paths are resolved from the project root because this module lives
 * one directory deeper than the legacy app/controllers.php file.
 */

/**
 * Stream the public theme background or an administrator-only original preview.
 *
 * @return void Sends the selected background or an opaque not-found response.
 */
function cms_theme_background_asset(): void
{
    // $variant stores an optional administrator preview mode for the saved original upload.
    $variant = (string) ($_GET['variant'] ?? '');
    if ($variant === 'original' && !current_user()) {
        cms_not_found();
        return;
    }
    // $relative stores the selected background derivative path.
    $relative = $variant === 'original'
        ? theme_background_original_path()
        : theme_background_served_path();
    if ($relative === null) {
        cms_not_found();
        return;
    }
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($relative, '/');
    if (!is_file($absolute)) {
        cms_not_found();
        return;
    }
    // Theme backgrounds must be supported raster media, never arbitrary saved files.
    $mime = mime_content_type($absolute) ?: 'application/octet-stream';
    if (gallery_branding_mime_extension($mime) === null) {
        cms_not_found();
        return;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($absolute));
    // $cacheControl stores the public immutable policy for versioned background derivatives and a conservative policy for admin original previews.
    $cacheControl = $variant === 'original'
        ? 'private, no-cache, max-age=0, must-revalidate'
        : 'public, max-age=31536000, immutable';
    send_asset_cache_control($cacheControl);
    readfile($absolute);
}

/**
 * Stream one validated, browser-safe global Theme branding raster image.
 *
 * @return void Sends the stored image or an opaque not-found response.
 */
function cms_theme_branding_asset(): void
{
    try {
        // $kind stores an intermediate value used by the surrounding gallery workflow.
        $kind = theme_branding_asset_kind((string) ($_GET['kind'] ?? ''));
    } catch (InvalidArgumentException) {
        cms_not_found();
        return;
    }
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = theme_branding_asset_abs_path($kind);
    if ($absolute === null) {
        cms_not_found();
        return;
    }
    // $mime stores an intermediate value used by the surrounding gallery workflow.
    $mime = mime_content_type($absolute) ?: 'application/octet-stream';
    if (gallery_branding_mime_extension($mime) === null) {
        cms_not_found();
        return;
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($absolute));
    send_asset_cache_control('public, max-age=86400');
    readfile($absolute);
}

/**
 * Stream the stored favicon image variant.
 *
 * @return void Sends the PNG asset or a not-found response.
 */
function cms_favicon_asset(): void
{
    // $size stores an intermediate value used by the surrounding gallery workflow.
    $size = favicon_safe_size((int) ($_GET['s'] ?? 32));
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = favicon_path($size);
    if ($relative === null) {
        cms_not_found();
        return;
    }
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($relative, '/');
    if (!is_file($absolute)) {
        cms_not_found();
        return;
    }
    header('Content-Type: image/png');
    header('Content-Length: ' . (string) filesize($absolute));
    send_asset_cache_control('public, max-age=604800');
    readfile($absolute);
}

/**
 * Stream one persistent gallery-description favicon when galleries/ is outside
 * the active public document root.
 *
 * @return void Sends the favicon asset or a not-found response.
 */
function cms_link_favicon_asset(): void
{
    $asset = link_favicon_public_asset((string) ($_GET['f'] ?? ''));
    if ($asset === null) {
        cms_not_found();
        return;
    }
    $path = (string) $asset['path'];
    header('Content-Type: ' . (string) $asset['mime_type']);
    header('Content-Length: ' . (string) filesize($path));
    send_asset_cache_control('public, max-age=31536000, immutable');
    readfile($path);
}

/**
 * Render dynamic theme CSS without using HTML style attributes.
 *
 * @return void Emit the generated stylesheet and immutable asset headers.
 */
function cms_theme_css(): void
{
    // $updatePendingCss stores an intermediate value used by the surrounding gallery workflow.
    $updatePendingCss = '.nav a.is-update-pending,.button.is-update-pending,button.is-update-pending{border-color:#7f1d1d!important;background:repeating-linear-gradient(135deg,#b91c1c 0 .55rem,#f59e0b .55rem 1.1rem)!important;color:#fff!important;box-shadow:0 0 0 2px #fff,0 0 0 4px #7f1d1d!important;font-weight:800;}';
    // $themeBackground stores an intermediate value used by the surrounding gallery workflow.
    $themeBackground = theme_background_asset_url();
    header('Content-Type: text/css; charset=utf-8');
    send_asset_cache_control('public, max-age=31536000, immutable');
    // $theme stores an intermediate value used by the surrounding gallery workflow.
    $theme = theme_settings();
    // $fontFamily stores an intermediate value used by the surrounding gallery workflow.
    $fontFamily = $theme['font'] === 'sans'
        ? 'Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif'
        : 'Georgia, Times New Roman, serif';
    // $backgroundOpacity stores an intermediate value used by the surrounding gallery workflow.
    $backgroundOpacity = max(0, min(
        100,
        (int) ($theme['background_opacity'] ?? 65),
    ));
    // $gpsPinEnabled stores whether the EXIF GPS pin is visible on public cards.
    $gpsPinEnabled = (string) ($theme['gps_pin_enabled'] ?? '1') === '1'
        ? 1
        : 0;
    // $gpsPinBackgroundEnabled stores whether the badge underlay is visible.
    $gpsPinBackgroundEnabled = (string) (
        $theme['gps_pin_background_enabled'] ?? '1'
    ) === '1'
        ? 1
        : 0;
    // $gpsPinSize stores the visual size of the pin glyph.
    $gpsPinSize = theme_gps_pin_size_value($theme['gps_pin_size'] ?? null);
    // $gpsPinBackgroundSize stores the visual size of the badge underlay.
    $gpsPinBackgroundSize = theme_gps_pin_background_size_value(
        $theme['gps_pin_background_size'] ?? null,
    );
    // $customPageWidth stores the validated pixel width used by the Custom page-width layout preset.
    $customPageWidth = theme_page_width_custom_value(
        $theme['page_width_custom'] ?? null,
    );
    // $brandingSeparatorWidth stores the optional fixed separator width. Zero keeps the responsive container width.
    $brandingSeparatorWidth = theme_branding_separator_width_value(
        $theme['branding_separator_width'] ?? null,
    );
    // $brandingSeparatorHeight stores the public separator image height limit.
    $brandingSeparatorHeight = theme_branding_separator_height_value(
        $theme['branding_separator_height'] ?? null,
    );
    // $brandingSeparatorStretch stores whether the separator can ignore its native aspect ratio.
    $brandingSeparatorStretch = theme_branding_separator_stretch_enabled(
        $theme['branding_separator_stretch'] ?? null,
    );
    $galleryInfoMotionMs = theme_gallery_info_motion_ms_value(
        $theme['gallery_info_motion_ms'] ?? null,
    );
    $adminSidePanelMotionMs = theme_admin_side_panel_motion_ms_value(
        $theme['admin_side_panel_motion_ms'] ?? null,
    );
    echo ':root{';
    echo '--accent:' . css_value((string) $theme['accent']) . ';';
    echo '--accent-dark:' . css_value((string) $theme['accent_dark']) . ';';
    echo '--paper:' . css_value((string) $theme['paper']) . ';';
    echo '--panel:' . css_value((string) $theme['panel']) . ';';
    echo '--gallery-panel:' . css_value((string) $theme['gallery_panel']) . ';';
    echo '--header-text:' . css_value((string) $theme['header_text']) . ';';
    echo '--hero-text:' . css_value((string) $theme['hero_text']) . ';';
    echo '--radius:' . (int) $theme['radius'] . 'px;';
    echo '--font-family:' . css_value($fontFamily) . ';';
    echo '--type-body-size:1rem;';
    echo '--type-body-line-height:1.5;';
    echo '--type-heading-line-height:1.12;';
    echo '--type-tight-line-height:1.05;';
    echo '--type-tracking-tight:-0.025em;';
    echo '--page-width-default:1120px;';
    echo '--page-width-wide:1440px;';
    echo '--page-width-custom:' . $customPageWidth . 'px;';
    echo '--gps-pin-enabled:' . $gpsPinEnabled . ';';
    echo '--gps-pin-background-enabled:' . $gpsPinBackgroundEnabled . ';';
    echo '--gps-pin-size:' . $gpsPinSize . ';';
    echo '--gps-pin-background-size:' . $gpsPinBackgroundSize . ';';
    echo '--gallery-card-info-motion-duration:' . $galleryInfoMotionMs . 'ms;';
    echo
        '--admin-side-panel-motion-duration:' . $adminSidePanelMotionMs . 'ms;';
    echo '}';
    echo
        'body,.admin-page{color:var(--ink);background:var(--paper);font-family:var(--font-family);font-size:var(--type-body-size);line-height:var(--type-body-line-height);text-rendering:optimizeLegibility;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale;}';
    echo
        '.public-page{color:var(--ink);background:var(--paper);font-family:var(--font-family);font-size:var(--type-body-size);line-height:var(--type-body-line-height);position:relative;}';
    echo '.public-page [data-public-language-switcher]{'
        . translation_public_language_selector_design_style(
            translation_public_language_selector_design(),
        )
        . '}';
    // These layout rules are emitted by the generated theme stylesheet because it is loaded after
    // built-in skins and uploaded custom CSS. Keeping the final page-width decision here makes the
    // admin select effective even when a preset stylesheet defines its own .site-main width.
    echo
        '.public-page .site-header,.public-page .site-main,.public-page .site-footer{width:min(var(--page-width-default,1120px),calc(100% - 2rem));max-width:none;margin-left:auto;margin-right:auto;}';
    echo
        '.public-page.page-width-wide .site-header,.public-page.page-width-wide .site-main,.public-page.page-width-wide .site-footer{width:min(var(--page-width-wide,1440px),calc(100% - 2rem));max-width:none;}';
    echo
        '.public-page.page-width-custom .site-header,.public-page.page-width-custom .site-main,.public-page.page-width-custom .site-footer{width:min(var(--page-width-custom,1440px),calc(100% - 2rem));max-width:none;}';
    echo
        '.public-page.page-width-full .site-header,.public-page.page-width-full .site-main,.public-page.page-width-full .site-footer{width:calc(100% - clamp(1rem,3vw,3rem));max-width:none;}';
    if ($brandingSeparatorWidth > 0) {
        echo
            '.public-page .site-branding-separator{width:min('
                . $brandingSeparatorWidth
                . 'px,calc(100% - 2rem));max-width:none;}';
    }
    if ($brandingSeparatorStretch) {
        echo
            '.public-page .site-branding-separator img{height:'
                . $brandingSeparatorHeight
                . 'px;max-height:none;object-fit:fill;}';
    } else {
        echo
            '.public-page .site-branding-separator img{height:auto;max-height:'
                . $brandingSeparatorHeight
                . 'px;object-fit:contain;}';
    }
    echo
        '.theme-background-shell{position:fixed;inset:0;pointer-events:none;z-index:0;}';
    echo
        '.theme-background-base,.theme-background-image{position:absolute;inset:0;}';
    echo '.theme-background-base{background:var(--paper);}';
    echo
        '.theme-background-image{background-image:'
            . (
                $themeBackground !== ''
                    ? 'url("' . css_value($themeBackground) . '")'
                    : 'none'
            )
            . ';background-size:cover;background-position:center center;background-repeat:no-repeat;opacity:'
            . number_format($backgroundOpacity / 100, 2, '.', '')
            . ';}';
    echo
        '.public-page > *:not(.theme-background-shell):not(.map-overlay):not(.lightbox){position:relative;z-index:1;}';
    echo 'a{color:var(--accent-dark);}';
    echo
        '.site-header{background:rgba(255,255,255,0.10);backdrop-filter:blur(12px) saturate(1.08);-webkit-backdrop-filter:blur(12px) saturate(1.08);border-color:rgba(255,255,255,0.22);padding:clamp(1rem,3vw,2rem);margin-bottom:1rem;border-radius:var(--radius);}';
    echo
        '.admin-page .site-header{background:var(--paper);border-color:var(--line);}';
    echo
        '.brand{color:var(--header-text, var(--ink));font-family:var(--font-family);line-height:var(--type-tight-line-height);letter-spacing:var(--type-tracking-tight);}';
    echo '.admin-page .brand{color:var(--ink);font-family:var(--font-family);}';
    echo '.pagination-link{border-radius:var(--radius)!important;}';
    echo
        '.lightbox .lightbox-stage-link,.lightbox .lightbox-stage-link:hover,.lightbox .lightbox-stage-link:focus,.lightbox .lightbox-stage-link:focus-visible,.lightbox .lightbox-stage-link:active{border:0!important;background:transparent!important;color:inherit!important;box-shadow:none!important;text-decoration:none!important;outline:0!important;}';
    echo
        '.lightbox .lightbox-stage-link::-moz-focus-inner{border:0!important;}';
    // These lightbox vote rules are emitted last so uploaded skins cannot make the cloned gallery voting widget unreadable.
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel,.lightbox .lightbox-toolbar .lightbox-vote-panel .lightbox-vote{background:transparent!important;color:#fffdf8!important;border:0!important;box-shadow:none!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel .vote-score-badge{display:inline-flex!important;align-items:center!important;gap:.16rem!important;min-width:auto!important;height:1.65rem!important;padding:0 .42rem!important;border:1px solid rgba(255,253,248,.34)!important;background:rgba(2,6,23,.52)!important;color:#fffdf8!important;border-radius:999px!important;box-shadow:none!important;font-weight:800!important;line-height:1!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel .vote-score-badge span,.lightbox .lightbox-toolbar .lightbox-vote-panel .vote-score-badge strong{color:#fffdf8!important;line-height:1!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel .vote-action-group{display:inline-flex!important;align-items:center!important;max-width:none!important;opacity:1!important;overflow:visible!important;pointer-events:auto!important;transform:none!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel button{display:inline-flex!important;align-items:center!important;justify-content:center!important;width:1.65rem!important;min-width:1.65rem!important;height:1.65rem!important;min-height:1.65rem!important;padding:0!important;border:1px solid rgba(255,253,248,.42)!important;background:rgba(2,6,23,.58)!important;color:#fffdf8!important;border-radius:999px!important;box-shadow:none!important;font-size:0!important;line-height:1!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel button::before{content:"\25B2";display:block!important;color:#fffdf8!important;font-size:.72rem!important;line-height:1!important;transform:translateY(-1px)!important;}';
    echo
        '.lightbox .lightbox-toolbar .lightbox-vote-panel button.is-active{border-color:rgba(255,253,248,.9)!important;background:var(--accent)!important;color:#fffdf8!important;}';
    echo '.hero:where(:not(.ui-surface)),.panel:where(:not(.ui-surface)),.gallery-card,.image-card,'
        . '.admin-page :is(.hero,.panel):where(:not(.ui-surface))'
        . '{background:var(--panel);border-color:var(--line);border-radius:var(--radius);}';
    echo
        '.public-page .hero{background:rgba(255,255,255,0.18);backdrop-filter:blur(10px) saturate(1.06);-webkit-backdrop-filter:blur(10px) saturate(1.06);position:relative;overflow:hidden;border-color:rgba(255,255,255,0.28);padding:clamp(.75rem,1.7vw,1.2rem) clamp(.9rem,2.2vw,1.45rem);margin-bottom:.75rem;}';
    echo '.public-page .hero > *{position:relative;z-index:1;}';
    echo
        '.public-page .hero::before{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(255,255,255,.10) 0%,rgba(255,255,255,.16) 52%,rgba(255,255,255,.22) 100%);pointer-events:none;}';
    echo
        '.public-page .hero h1,.public-page .hero p,.public-page .hero .tag-list-label{color:var(--hero-text, var(--ink));}';
    echo
        '.public-page .hero h1{line-height:var(--type-tight-line-height);letter-spacing:var(--type-tracking-tight);}';
    echo '.gallery-card-link{background:var(--panel);color:inherit;}';
    echo '.gallery-card-body h2,.image-meta h2{color:var(--ink);}';
    echo
        '.inline-editor{border-color:var(--line);background:var(--field);border-radius:var(--radius);}';
    echo
        'input:where(:not(.ui-field__control)),textarea:where(:not(.ui-field__control)),select:where(:not(.ui-field__control)){background:var(--field);border-color:var(--line);border-radius:var(--radius);color:var(--ink);}';
    echo
        'input:where(:not(.ui-field__control)):focus,textarea:where(:not(.ui-field__control)):focus,select:where(:not(.ui-field__control)):focus{border-color:var(--accent);outline-color:color-mix(in srgb,var(--accent) 22%,transparent);}';
    if ($gpsPinEnabled === 0) {
        echo '.photo-map-pin{display:none!important;}';
    } else {
        echo
            '.photo-map-pin{--gps-pin-size:'
                . $gpsPinSize
                . ';--gps-pin-background-size:'
                . $gpsPinBackgroundSize
                . ';}';
        echo
            '.photo-map-pin{--gps-pin-background-color:rgba(15,23,42,'
                . ($gpsPinBackgroundEnabled ? '0.55' : '0')
                . ');--gps-pin-border-color:rgba(255,255,255,'
                . ($gpsPinBackgroundEnabled ? '0.25' : '0')
                . ');--gps-pin-shadow:'
                . (
                    $gpsPinBackgroundEnabled
                        ? '0 1px 3px rgba(0, 0, 0, 0.16)'
                        : 'none'
                )
                . ';--gps-pin-backdrop:'
                . ($gpsPinBackgroundEnabled ? 'blur(4px)' : 'none')
                . ';}';
        if ($gpsPinBackgroundEnabled === 0) {
            echo
                '.photo-map-pin{background:transparent;border-color:transparent;box-shadow:none;backdrop-filter:none;-webkit-backdrop-filter:none;}';
        }
    }
    echo 'table:where(:not(.ui-table)){border-color:var(--line);border-radius:var(--radius);}';
    echo 'th:where(:not(.ui-table__heading,.ui-table__row-heading)){background:var(--field);color:var(--ink);}';
    echo $updatePendingCss;
    $componentCss = \Gallery\Services\theme_component_appearance_declarations($theme);
    if ($componentCss !== '') {
        echo ':root{' . $componentCss . '}';
    }
    $publicTagCss = \Gallery\Services\theme_public_tag_appearance_declarations($theme);
    if ($publicTagCss !== '') {
        $tagScopes = 'body.public-page :where(.tag-list,.tag.ui-chip,[data-hero-tags],[data-hero-tags-content],.public-photo-tag-footer)';
        echo $tagScopes . '{' . $publicTagCss . '}';
        foreach (['x' => 'inline', 'y' => 'block'] as $axis => $property) {
            $token = '--theme-tag-padding-' . $axis;
            if (str_contains($publicTagCss, $token . ':')) {
                echo ':where(body.public-page) .tag:where(.ui-chip){padding-' . $property . ':var(' . $token . ');}';
            }
        }
    }
    echo \Gallery\Services\theme_advanced_appearance_css($theme);
}
