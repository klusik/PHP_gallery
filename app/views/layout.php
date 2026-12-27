<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/layout.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders the shared HTML document shell.
 *
 * Responsibilities:
 *   - Render the public/admin header and footer
 *   - Emit shared stylesheet and JavaScript includes
 *   - Keep page-shell HTML out of the core helper module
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

namespace Gallery\Views;

use function Gallery\Core\asset_dependency_revision;
use function Gallery\Core\asset_url;
use function Gallery\Core\cms_current_version;
use function Gallery\Core\cms_footer_scripts_html;
use function Gallery\Core\cms_head_extras_html;
use function Gallery\Core\current_login_return_target;
use function Gallery\Core\current_user;
use function Gallery\Core\csrf_token;
use function Gallery\Core\e;
use function Gallery\Core\url_for;
use function Gallery\Services\t;

/**
 * Prepare a standalone description beside the shared layout's canonical link.
 *
 * @param string $description Prepared plain description, empty if none is authored.
 * @return string An escaped meta element and its source label, or an empty string.
 */
function view_public_seo_description_html(string $description): string
{
    if ($description === '') {
        return '';
    }

    return "\n        <!-- Search description -->\n"
        . '        <meta name="description" content="' . e($description) . '">' . "\n";
}

/**
 * Render the public visitor language selector in the shared header.
 *
 * The compact links work without JavaScript. Each language keeps the current
 * public route and query state; the following request stores the choice.
 *
 * @param array{enabled?:bool,classes?:string,style?:string,items?:list<array{code?:string,name?:string,flag_asset?:string,active?:bool,url?:string}>,show_codes?:bool,show_names?:bool,show_flags?:bool} $model Controller-prepared selector settings, links, and language labels.
 * @return void Emit the language selector only when its prepared model enables it.
 */
function view_render_public_language_selector(array $model = []): void
{
    if (empty($model['enabled'])) {
        return;
    }
    $label = t('public.language.selector_label', 'Language');
    $classes = trim((string) ($model['classes'] ?? 'public-language-switcher'));
    $style = trim((string) ($model['style'] ?? ''));
    $items = (array) ($model['items'] ?? []);
    $languageCount = 0;
    $activeLanguage = '';
    foreach ($items as $item) {
        $code = trim((string) ($item['code'] ?? ''));
        if ($code !== '') {
            $languageCount++;
        }
        if (!empty($item['active']) && in_array($code, ['cs', 'en', 'de', 'sv'], true)) {
            $activeLanguage = ', active: ' . $code;
        }
    }

    echo
        "\n\n                <!-- Language selector: " . $languageCount
            . ($languageCount === 1 ? ' language' : ' languages')
            . $activeLanguage . " -->\n"
            . '                <div class="'
            . e($classes)
            . '" data-public-language-switcher role="group" aria-label="'
            . e($label)
            . '"'
            . ($style !== '' ? ' style="' . e($style) . '"' : '')
            . '>';
    foreach ($items as $item) {
        $language = trim((string) ($item['code'] ?? ''));
        if ($language === '') {
            continue;
        }
        $languageName = trim((string) ($item['name'] ?? strtoupper($language)));
        $flagAsset = trim((string) ($item['flag_asset'] ?? ''));
        $isActive = !empty($item['active']);
        echo
            "\n                    " . '<a class="public-language-button'
                . ($isActive ? ' is-active' : '')
                . '"'
                    . "\n                        " . 'href="'
                . e((string) ($item['url'] ?? '#'))
                . '"'
                    . "\n                        " . 'hreflang="'
                . e($language)
                . '"'
                    . "\n                        " . 'lang="'
                . e($language)
                . '"'
                    . "\n                        " . 'aria-label="'
                . e($languageName)
                . '"'
                    . "\n                        " . 'title="'
                . e($languageName)
                . '"'
                . ($isActive ? ' aria-current="true"' : '')
                . '>';
        if (!empty($model['show_codes'])) {
            echo
                '<span class="public-language-code" aria-hidden="true">'
                    . e(strtoupper($language))
                    . '</span>';
        }
        if (!empty($model['show_names'])) {
            echo
                '<span class="public-language-name" aria-hidden="true">'
                    . e($languageName)
                    . '</span>';
        }
        if (!empty($model['show_flags']) && $flagAsset !== '') {
            echo
                '<img class="public-language-flag" src="'
                    . e(asset_url($flagAsset))
                    . '" alt="" aria-hidden="true" width="20" height="15" decoding="async">';
        }
        echo '</a>';
    }
    echo "\n                </div>";
}

/**
 * Normalize the prepared public header image URLs before rendering.
 *
 * @param array{banner_url?:string,logo_url?:string,separator_url?:string} $model Branding assets prepared by the controller.
 * @return array{banner_url:string,logo_url:string,separator_url:string} Trimmed branding URLs for the shared header.
 */
function view_public_header_branding_model(array $model = []): array
{
    return [
        'banner_url' => trim((string) ($model['banner_url'] ?? '')),
        'logo_url' => trim((string) ($model['logo_url'] ?? '')),
        'separator_url' => trim((string) ($model['separator_url'] ?? '')),
    ];
}

/**
 * Render configured favorite gallery shortcut links for the top navigation.
 *
 * @param list<array{url?:string,title?:string}> $items Prepared favorite-gallery links.
 * @return string Favorite gallery anchor markup, or an empty string when none are configured.
 */
function view_favorite_gallery_nav_html(array $items): string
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
            "\n                " . '<a class="nav-favorite-gallery" href="'
            . e($url)
            . '">'
            . e($title)
            . '</a>';
    }
    return $html;
}

/**
 * Return the browser entrypoint for the current page context.
 *
 * @param bool $isAdminPage Whether the current route renders an admin or setup page.
 * @param ?array $user User value.
 * @param bool $anonymousPreview Whether an admin explicitly requested anonymous preview mode.
 * @return string Script path relative to the public web root.
 */
function view_script_asset_for_context(
    bool $isAdminPage,
    ?array $user,
    bool $anonymousPreview,
): string {
    return !$isAdminPage && ($user === null || $anonymousPreview)
        ? 'assets/public-gallery.js'
        : 'assets/gallery.js';
}

/**
 * Render the prepared public/Admin document head, branding and navigation shell.
 *
 * @param string $title Page title before site branding is appended.
 * @param array{user?:array{id?:int|string,username?:string,email?:string|null,role?:string,support_access?:bool}|null,admin_account_url?:string,anonymous_preview?:bool,public_preview_url?:string,site_name?:string,admin_side_panel_motion_ms?:int|null,body_class?:string,page_width_class?:string,active_language?:string,favicon_url?:string|null,favicon_version?:string,custom_css_url?:string,custom_css_version?:int,custom_css_overrides_url?:string,stylesheet_urls?:list<string>,head_extras?:string,canonical_url?:string,dev_mode_active?:bool,branding?:array{banner_url:string,logo_url:string,separator_url:string},visual_background?:array{target:'theme'|'none',owner:'theme_image'|'theme_gallery_fallback'|'gallery_override'|'none',mode:'theme_image'|'upload'|'existing'|'collage'|'none',url:string}|null,language_selector?:array{enabled:bool,classes?:string,style?:string,show_codes?:bool,show_names?:bool,show_flags?:bool,items:list<array{code:string,name:string,flag_asset:string,active:bool,url:string}>},favorite_gallery_items?:list<array{id:int|string,title:string,url:string,gallery?:array<string,scalar|null>|null}>,visit_progress?:bool,viewer_accounts_enabled?:bool,viewer_logged_in?:bool,viewer_open_registration?:bool,update_pending?:bool,update_label?:string,admin_test_runs_enabled?:bool,admin_test_run_active?:bool,admin_login_return?:string,admin_chrome?:array{update_pending?:bool,update_label?:string,feature_enabled?:array<string,bool>,admin_legacy_upload_navigation_enabled?:bool}} $model Prepared context and ordered stylesheet URLs; direct callers must supply stylesheet URLs because asset selection belongs to the layout controller.
 * @param string $requestUri Current request URI used for navigation state.
 * @param string $page Normalized route identifier, defaulting to the public home page.
 * @return void Emits the trusted Admin palette context or the public head,
 *     with the public overrides and navigation prepared for that document.
 */
function view_render_header(
    string $title,
    array $model = [],
    string $requestUri = '',
    string $page = 'home',
): void {
    $user = is_array($model['user'] ?? null) ? $model['user'] : null;
    $anonymousPreview = !empty($model['anonymous_preview']);
    $siteName = (string) ($model['site_name'] ?? 'PHP Gallery');
    $bodyClass = (string) (
        $model['body_class']
        ?? (
            str_starts_with($page, 'admin') || $page === 'setup'
                ? 'admin-page'
                : 'public-page'
        )
    );
    $adminDocument = $bodyClass === 'admin-page';
    $adminMotionMs = $model['admin_side_panel_motion_ms'] ?? null;
    $adminRootStyle = $adminDocument && is_int($adminMotionMs)
        ? '--admin-side-panel-motion-duration:' . $adminMotionMs . 'ms'
        : '';
    $pageWidthClass = (string) ($model['page_width_class'] ?? '');
    $activeLanguage = trim((string) ($model['active_language'] ?? 'en'))
    ?: 'en';
    echo
        '<!doctype html>'
            . "\n" . '<html lang="'
            . e($activeLanguage)
            . '" translate="no"'
            . ($adminDocument ? ' class="admin-document"' : '')
            . ($adminRootStyle !== '' ? ' style="' . e($adminRootStyle) . '"' : '')
            . '>'
                . "\n\n    <!-- DOCUMENT HEAD -->\n"
            . "    <head>\n"
            . "        " . '<meta charset="utf-8">'
                . "\n";
    echo '        <meta name="viewport" '
        . 'content="width=device-width, initial-scale=1">'
            . "\n";
    echo
        '        <title>'
            . e($title === $siteName ? $siteName : $title . ' - ' . $siteName)
            . "</title>\n";
    $faviconUrl = trim((string) ($model['favicon_url'] ?? ''));
    if ($faviconUrl !== '') {
        $faviconVersion = (string) ($model['favicon_version'] ?? '1');
        echo
            '        <link rel="icon" type="image/png" sizes="32x32" href="'
                . e($faviconUrl)
                . '&s=32&v='
                . e($faviconVersion)
                . '">'
                    . "\n";
        echo
            '        <link rel="icon" type="image/png" sizes="48x48" href="'
                . e($faviconUrl)
                . '&s=48&v='
                . e($faviconVersion)
                . '">'
                    . "\n";
        echo
            '        <link rel="apple-touch-icon" sizes="180x180" href="'
                . e($faviconUrl)
                . '&s=180&v='
                . e($faviconVersion)
                . '">'
                    . "\n";
    }
    if ($bodyClass === 'admin-page') {
        echo "        " . '<meta name="robots" content="noindex,nofollow">'
            . "\n";
    }
    $stylesheets = $model['stylesheet_urls'] ?? [];
    if ($stylesheets !== []) {
        echo "\n        <!-- Stylesheets: " . count($stylesheets) . " -->\n";
        foreach ($stylesheets as $stylesheetUrl) {
            echo '        <link rel="stylesheet" href="'
                . e((string) $stylesheetUrl) . '">' . "\n";
        }
    }
    $canonicalUrl = trim((string) ($model['canonical_url'] ?? ''));
    if ($canonicalUrl !== '') {
        echo "\n        <!-- Canonical URL -->\n"
            . '        <link rel="canonical" href="' . e($canonicalUrl) . '">'
            . "\n";
    }
    echo (string) ($model['head_extras'] ?? '');
    if (
        $bodyClass === 'public-page'
        && !empty($model['custom_css_overrides_url'])
    ) {
        echo
            "\n        " . '<link rel="stylesheet" href="'
                . e((string) $model['custom_css_overrides_url'])
                . '">';
    }
    echo
        "\n    " . '</head>'
            . "\n    " . '<body class="'
            . e($bodyClass . $pageWidthClass)
            . '"'
            . (!empty($model['dev_mode_active']) ? ' data-dev-mode="1"' : '')
            . '>';
    if ($bodyClass === 'public-page') {
        echo "\n\n        <!-- Theme background -->\n"
            . '        <div class="theme-background-shell" aria-hidden="true">';
        echo "\n            " . '<div class="theme-background-base"></div>';
        $visualBackground = is_array($model['visual_background'] ?? null)
            ? $model['visual_background']
            : null;
        if ($visualBackground !== null) {
            echo
                "\n            " . '<div class="theme-background-image"'
                    . "\n                " . 'data-theme-background-visual-editor-target="'
                    . e((string) $visualBackground['target'])
                    . '"'
                    . "\n                " . 'data-theme-background-visible-owner="'
                    . e((string) $visualBackground['owner'])
                    . '"'
                    . "\n                " . 'data-theme-background-visible-mode="'
                    . e((string) $visualBackground['mode'])
                    . '"'
                    . "\n                " . 'data-theme-background-visible-url="'
                    . e((string) $visualBackground['url'])
                    . '"></div>';
        } else {
            echo "\n            " . '<div class="theme-background-image"></div>';
        }
        echo "\n        </div>";
    }
    $headerBranding = view_public_header_branding_model(
        is_array($model['branding'] ?? null) ? $model['branding'] : [],
    );
    echo "\n\n        <!-- PAGE HEADER -->\n"
        . '        <header class="site-header">';
    echo
        "\n            " . '<a class="brand'
            . ($headerBranding['banner_url'] !== '' ? ' brand-with-banner' : '')
            . '" href="'
            . e(url_for('home'))
            . '">';
    if ($headerBranding['logo_url'] !== '') {
        echo
            '<img class="brand-logo" src="'
                . e($headerBranding['logo_url'])
                . '" alt="" aria-hidden="true" decoding="async">';
    }
    if ($headerBranding['banner_url'] !== '') {
        echo
            '<span class="visually-hidden">'
                . e($siteName)
                . '</span><img class="brand-banner" src="'
                . e($headerBranding['banner_url'])
                . '" alt="" aria-hidden="true" decoding="async">';
    } else {
        echo e($siteName);
    }
    echo '</a>'
        . "\n            " . '<nav class="nav">';
    if ($bodyClass === 'public-page') {
        view_render_public_language_selector(
            is_array($model['language_selector'] ?? null)
                ? $model['language_selector']
                : [],
        );
    }
    echo view_favorite_gallery_nav_html(
        (array) ($model['favorite_gallery_items'] ?? []),
    );
    if (
        $bodyClass === 'public-page'
        && !empty($model['viewer_accounts_enabled'])
    ) {
        if (!empty($model['viewer_logged_in'])) {
            echo
                '<a href="'
                    . e(url_for('viewer_account'))
                    . '">'
                    . e(t('viewer.nav.account', 'Account'))
                    . '</a>';
        } else {
            echo
                '<a href="'
                    . e(url_for('viewer_login'))
                    . '">'
                    . e(t('viewer.nav.login', 'Login'))
                    . '</a>';
            if (!empty($model['viewer_open_registration'])) {
                echo
                    '<a href="'
                        . e(url_for('viewer_register'))
                        . '">'
                        . e(t('viewer.nav.register', 'Register'))
                        . '</a>';
            }
        }
    }
    $previewUrl = (string) ($model['public_preview_url'] ?? '');
    if ($user && $bodyClass === 'public-page' && $previewUrl !== '') {
        $previewLabel = $anonymousPreview
            ? t('public.preview.exit', 'Exit preview')
            : t('public.preview.view_as_anonymous', 'View as anonymous');
        $previewHelp = $anonymousPreview
            ? t('public.preview.active_title', 'Anonymous preview active.')
            : t('public.preview.help', 'Review this gallery without inline admin controls, admin navigation, hidden photos, or admin-only visibility.');
        echo "\n                " . '<a class="public-header-action public-header-preview'
            . ($anonymousPreview ? ' is-preview-active' : '')
            . '" data-public-anonymous-preview data-ui-admin-scope title="' . e($previewLabel)
            . '" aria-description="' . e($previewHelp)
            . '" href="' . e($previewUrl) . '">'
            . '<span class="public-header-action-icon" aria-hidden="true">'
            . '<svg class="admin-menu-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" '
            . 'stroke-width="1.8"><path d="M2 12s3.5-7 10-7 10 7 10 7'
            . '-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>'
            . '</svg></span><span class="public-header-action-label visually-hidden">'
            . e($previewLabel) . '</span></a>';
    }
    if ($user && !$anonymousPreview) {
        if ($bodyClass === 'public-page') {
            $updatePending = !empty($model['update_pending']);
            $updateLabel = trim((string) ($model['update_label'] ?? '')) ?: t(
                'admin.menu.updates',
                'Updates',
            );
            echo
                "\n                " . '<a class="public-header-action" data-ui-admin-scope title="'
                    . e(t('nav.admin', 'Admin'))
                    . '" href="'
                    . e(url_for('admin'))
                    . '"><span class="public-header-action-icon">'
                    . view_admin_menu_icon('overview')
                    . '</span><span class="public-header-action-label visually-hidden">'
                    . e(t('nav.admin', 'Admin'))
                    . '</span>'
                    . '</a>';
            if (!empty($model['admin_test_runs_enabled'])) {
                if (!empty($model['admin_test_run_active'])) {
                    echo
                        "\n                " . '<span class="button secondary is-disabled public-header-action" data-ui-admin-scope title="'
                            . e(t(
                                'admin.test_run.running_button',
                                'Test run running',
                            ))
                            . '" aria-disabled="true"><span class="public-header-action-icon">'
                            . view_admin_menu_icon('telemetry')
                            . '</span><span class="public-header-action-label visually-hidden">'
                            . e(t(
                                'admin.test_run.running_button',
                                'Test run running',
                            ))
                            . '</span></span>';
                } else {
                    echo
                        "\n                " . '<form method="post" action="'
                            . e(url_for('admin_test_run_start'))
                            . '" class="nav-inline-form">';
                    echo
                        "\n                    " . '<input type="hidden" name="csrf_token" value="'
                            . e(csrf_token())
                            . '">';
                    echo
                        "\n                    " . '<input type="hidden" name="target" value="'
                            . e($requestUri !== '' ? $requestUri : '/')
                            . '">';
                    echo
                        "\n                    " . '<input type="hidden" name="target_page" value="'
                            . e($page)
                            . '">';
                    echo
                        "\n                    " . '<button type="submit" class="button secondary public-header-action" data-ui-admin-scope title="'
                            . e(t('admin.test_run.button', 'Test run'))
                            . '"><span class="public-header-action-icon">'
                            . view_admin_menu_icon('telemetry')
                            . '</span><span class="public-header-action-label visually-hidden">'
                            . e(t('admin.test_run.button', 'Test run'))
                            . '</span></button>';
                    echo '</form>';
                }
            }
            echo
                "\n                " . '<a class="public-header-action'
                    . ($updatePending ? ' is-update-pending' : '')
                    . '" data-ui-admin-scope title="'
                    . e($updateLabel)
                    . '" href="'
                    . e(url_for('admin_update'))
                    . '"><span class="public-header-action-icon">'
                    . view_admin_menu_icon('update')
                    . '</span><span class="public-header-action-label visually-hidden">'
                    . e($updateLabel)
                    . '</span>'
                    . '</a>';
        }
        if ($bodyClass === 'public-page') {
            $logoutLabel = t('nav.logout', 'Logout');
            echo
                "\n                " . '<a class="public-header-action" data-ui-admin-scope title="'
                    . e($logoutLabel)
                    . '" href="'
                    . e(url_for('admin_logout'))
                    . '"><span class="public-header-action-icon">'
                    . view_admin_menu_icon('logout')
                    . '</span><span class="public-header-action-label visually-hidden">'
                    . e($logoutLabel)
                    . '</span></a>';
        } else {
            echo
                "\n                " . '<a class="ui-button ui-button--secondary" href="'
                    . e(url_for('admin_logout'))
                    . '">'
                    . e(t('nav.logout', 'Logout'))
                    . '</a>';
        }
    } else {
        $returnTarget = trim((string) ($model['admin_login_return'] ?? ''));
        $adminLoginParams = $returnTarget !== ''
            ? ['return' => $returnTarget]
            : [];
        $adminLoginLabel = t('nav.admin_login', 'Admin login');
        if ($bodyClass === 'public-page') {
            echo
                "\n                " . '<a class="public-header-action"'
                    . "\n                    data-public-login-return"
                    . "\n                    " . 'title="'
                    . e($adminLoginLabel)
                    . '"'
                        . "\n                    " . 'href="'
                    . e(url_for('admin_login', $adminLoginParams))
                    . '"><span class="public-header-action-icon">'
                    . view_admin_menu_icon('overview')
                    . '</span><span class="public-header-action-label visually-hidden">'
                    . e($adminLoginLabel)
                    . '</span></a>';
        } else {
            echo
                "\n                " . '<a class="ui-button ui-button--secondary" href="'
                    . e(url_for('admin_login', $adminLoginParams))
                    . '">'
                    . e($adminLoginLabel)
                    . '</a>';
        }
    }
    if (!empty($model['visit_progress'])) {
        view_render_gallery_visit_notifications();
    }
    echo "\n            </nav>\n        </header>";
    if ($headerBranding['separator_url'] !== '') {
        echo
            "\n        " . '<div class="site-branding-separator" aria-hidden="true"><img src="'
                . e($headerBranding['separator_url'])
                . '" alt="" decoding="async"></div>';
    }
    if ($bodyClass === 'admin-page' && $user) {
        echo "\n\n        " . '<div class="admin-shell">';
        view_render_admin_sidebar(
            $page,
            is_array($model['admin_chrome'] ?? null)
                ? $model['admin_chrome']
                : [],
        );
        echo "\n\n            <!-- MAIN CONTENT -->\n"
            . '            <main class="site-main admin-content">';
        if (!empty($user['support_access'])) {
            echo '<div class="notice" role="status" '
                . 'data-admin-support-banner="1">';
            echo '<strong>' . e(t(
                'admin.support.banner',
                'Temporary administrator access',
            )) . '</strong> ';
            echo e(t(
                'admin.support.banner_detail',
                'Restricted access; it can be revoked without notice. Expires (UTC):',
            )) . ' ';
            echo '<time>' . e(
                (string) ($user['support_expires_at'] ?? ''),
            ) . '</time></div>';
        } else {
            view_render_missing_admin_email_notice(
                $user, $page, (string) ($model['admin_account_url'] ?? ''),
            );
        }
    } else {
        echo "\n\n        <!-- MAIN CONTENT -->\n"
            . '        <main class="site-main">';
        if (!$anonymousPreview) {
            view_render_missing_admin_email_notice(
                $user, $page, (string) ($model['admin_account_url'] ?? ''),
            );
        }
    }
}

/**
 * Render an initially inert visitor bell using the existing header action chrome.
 * @return void Emits a localized anchored panel with media-style icon actions;
 *     JavaScript enables the bell after an authorized projection is available.
 */
function view_render_gallery_visit_notifications(): void
{
    $label = t('gallery.visit.bell', 'What is new');
    echo "\n\n                <!-- Visit Progress notification panel -->\n"
        . '                <button type="button" '
        . 'class="public-header-action gallery-visit-bell" '
        . 'data-visit-bell hidden aria-haspopup="dialog" aria-expanded="false" '
        . 'aria-controls="gallery-visit-panel" title="' . e($label)
        . '" aria-label="' . e($label) . '">'
        . '<span class="public-header-action-icon"><svg class="admin-menu-icon" '
        . 'viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18'
        . 'c0-2-3-2-3-9M10 21h4M12 2V1"/></svg></span>'
        . '<span class="gallery-visit-bell-dot" data-visit-bell-dot hidden '
        . 'aria-hidden="true"></span></button>'
        . "\n                " . '<section id="gallery-visit-panel" '
        . 'class="gallery-visit-panel" hidden '
        . 'data-visit-panel role="dialog" aria-labelledby="gallery-visit-heading">'
        . "\n                    " . '<div class="gallery-visit-panel-heading">'
        . '<svg viewBox="0 0 24 24" '
        . 'fill="none" stroke="currentColor" stroke-width="1.7" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18'
        . 'c0-2-3-2-3-9M10 21h4M12 2V1"/></svg>'
        . '<h2 id="gallery-visit-heading">' . e($label)
        . '</h2><button type="button" data-visit-close '
        . 'class="gallery-visit-close" aria-label="'
        . e(t('gallery.visit.close', 'Close')) . '"><svg viewBox="0 0 24 24" '
        . 'fill="none" stroke="currentColor" stroke-width="1.7" '
        . 'stroke-linecap="round" aria-hidden="true">'
        . '<path d="m6 6 12 12M18 6 6 18"/></svg></button></div>'
        . "\n                    " . '<div class="gallery-visit-news-actions" '
        . 'data-visit-news-actions hidden>'
        . '<button type="button" '
        . 'class="gallery-visit-action" data-visit-read-all>'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true"><path d="m3 12 4 4L17 6M11 16l3 3 8-10"/></svg>'
        . e(t('gallery.visit.read_all', 'Mark all new content as read'))
        . '</button></div>'
        . "\n                    " . '<ul class="gallery-visit-notifications" '
        . 'data-visit-list></ul>'
        . "\n                    " . '<div class="gallery-visit-actions">'
        . '<button type="button" '
        . 'class="gallery-visit-action" data-visit-toggle>'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" '
        . 'aria-hidden="true"><path data-visit-toggle-icon '
        . 'd="m3 12 4 4L17 6M11 16l3 3 8-10"/></svg>'
        . '<span id="gallery-visit-toggle-label" data-visit-toggle-label>'
        . e(t('gallery.visit.mark_all_seen', 'Mark all galleries as seen'))
        . '</span></button></div>'
        . "\n                    " . '<p class="gallery-visit-help" data-visit-help>'
        . e(t('gallery.visit.local', 'History is saved only in this browser.'))
        . "</p>\n                </section>";
}

/**
 * Serialize prepared visitor history state and load its revisioned browser module.
 *
 * @param array{nodes:array<string,array{title:string,url:string,children:list<string>,watermark:array<string,int>}>,
 *     opened:string,ready:bool,storageKey:string} $config Access-scoped history state and storage identity.
 * @param string $assetUrl Mount-aware module URL with its revision.
 * @return string Indented inert JSON followed by its browser module tag.
 * @throws \JsonException If prepared history state cannot be serialized.
 */
function view_gallery_visit_config_html(array $config, string $assetUrl): string
{
    $json = json_encode(
        $config,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
            | JSON_THROW_ON_ERROR,
    );
    return "<!-- Visit Progress configuration -->\n"
        . '        <script type="application/json" data-gallery-visit-config>'
        . "\n"
        . $json . "\n        </script>\n"
        . '        <script type="module" src="' . e($assetUrl) . '"></script>';
}

/**
 * Return one browser translation string from the resolved language dictionaries.
 *
 * @param array<string mixed> $strings Merged default and active language strings.
 * @param string $key Translation key.
 * @param string $fallback Fallback string.
 * @return string Browser-facing translation text.
 */
function view_browser_i18n_string(
    array $strings,
    string $key,
    string $fallback,
): string {
    $value = $strings[$key] ?? null;
    return is_string($value) && $value !== '' ? $value : $fallback;
}

/**
 * Return JavaScript that installs the browser translation payload.
 *
 * @param string $language Requested browser language code.
 * @param array<string,string> $strings Browser translation strings.
 * @param bool $adminScope Whether the controller authorized the Admin catalog.
 * @param list<string>|null $features Authorized groups for a public document or null for an unscoped request.
 * @return string JavaScript asset content.
 */
function view_browser_i18n_javascript(
    string $language = 'en',
    array $strings = [],
    bool $adminScope = false,
    ?array $features = null,
): string {
    $payload = [
        'language' => $language !== '' ? $language : 'en',
        'strings' => (object) view_cms_browser_i18n_strings($strings, $adminScope, $features),
    ];
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($json)) {
        $json = '{"language":"en","strings":{}}';
    }
    return 'window.PHP_GALLERY_I18N = ' . $json . ';';
}

/**
 * List the dynamic message keys used by each public browser feature.
 *
 * @return array<string,list<string>> Explicit browser message allowlist by feature.
 */
function view_browser_i18n_public_features(): array
{
    return [
        'lightbox' => [
            'lightbox.preparing_photo',
            'lightbox.3d_carousel_label',
            'lightbox.picture_strip_label',
            'lightbox.adjacent_unavailable',
            'lightbox.adjacent_decoding',
            'lightbox.current_image',
            'lightbox.previous_image',
            'lightbox.next_image',
            'lightbox.dev.ready',
            'lightbox.dev.error',
            'lightbox.dev.loading',
            'lightbox.dev.idle',
            'lightbox.quality_loading',
            'lightbox.image_loading',
            'lightbox.image_load_failed',
            'lightbox.missing_image_source',
            'lightbox.original_frame',
            'lightbox.fit_content',
            'lightbox.3d_carousel_open',
            'lightbox.picture_strip_open',
            'lightbox.initial_loader_count',
        ],
        'map' => [
            'lightbox.map',
            'lightbox.gallery_map',
            'lightbox.photo_location',
            'lightbox.reset',
            'lightbox.reset_map_zoom',
            'lightbox.zoom_in',
            'lightbox.zoom_out',
            'lightbox.keep_current_centered',
            'lightbox.leaflet_failed',
            'lightbox.map_attribution_note',
            'lightbox.map_route_start',
            'lightbox.map_route_end',
            'lightbox.map_waypoint',
            'lightbox.no_gps_title',
            'lightbox.no_gps_detail',
            'lightbox.map_point',
            'lightbox.open_photo',
            'lightbox.close',
        ],
        'downloads' => [
            'gallery.download',
            'download.progress.preparing',
            'download.progress.downloading',
            'download.progress.choosing',
            'download.progress.ready',
            'download.progress.unsupported',
            'download.progress.finalizing',
            'download.progress.saving',
            'download.progress.handing_off',
            'download.progress.failed',
            'download.progress.authorization_expired',
            'download.progress.current',
            'download.progress.transfer',
            'download.progress.committed',
            'download.progress.handed_off',
            'download.progress.more_files',
            'download.progress.memory_warning',
            'download.progress.memory_too_large',
            'download.progress.empty',
            'download.progress.cancelled',
            'download.progress.invalid_manifest',
            'download.progress.file_failed',
        ],
        'favourites' => [
            'viewer.favourites.add',
            'viewer.favourites.remove',
            'viewer.favourites.unavailable',
        ],
        'music' => [
            'music.play',
            'music.stop',
            'music.pause',
        ],
        'visit' => [
            'gallery.visit.unseen',
            'gallery.visit.partial',
            'gallery.visit.seen',
            'gallery.visit.new',
            'gallery.visit.unavailable',
            'gallery.visit.bell',
            'gallery.visit.mark_unseen',
            'gallery.visit.mark_all_seen',
            'gallery.visit.mark_all_unseen',
            'gallery.visit.local',
        ],
    ];
}

/**
 * List established browser aliases and fallbacks for language packs written
 * before those keys were supplied in the default or active dictionary.
 *
 * @return array<string,array{string,string}> Browser key mapped to source key and fallback text.
 */
function view_browser_i18n_aliases(): array
{
    return [
        'admin.bulk.select_gallery_delete' => [
            'js.admin.bulk.select_gallery_delete',
            'Select at least one gallery to delete.',
        ],
        'admin.bulk.delete_galleries_title' => [
            'js.admin.bulk.delete_galleries_title',
            'Delete these gallery folders and all subgalleries?',
        ],
        'admin.bulk.delete_galleries_detail' => [
            'js.admin.bulk.delete_galleries_detail',
            'This removes the folders from disk and deletes their database records. This cannot be undone.',
        ],
        'admin.bulk.gallery_fallback' => [
            'js.admin.bulk.gallery_fallback',
            'Gallery {id}',
        ],
        'admin.bulk.image_fallback' => [
            'js.admin.bulk.image_fallback',
            'Image {id}',
        ],
        'admin.bulk.selected_photo_fallback' => [
            'js.admin.bulk.selected_photo_fallback',
            'Selected photo',
        ],
        'admin.bulk.photo_selected_one' => [
            'js.admin.bulk.photo_selected_one',
            '1 photo selected',
        ],
        'admin.bulk.photo_selected_many' => [
            'js.admin.bulk.photo_selected_many',
            '{count} photos selected',
        ],
        'admin.bulk.select_photos_first' => [
            'js.admin.bulk.select_photos_first',
            'Select one or more photos first.',
        ],
        'admin.bulk.choose_move_action_summary' => [
            'js.admin.bulk.choose_move_action_summary',
            '{count} selected. Choose one of the move actions above.',
        ],
        'admin.bulk.choose_destination_summary' => [
            'js.admin.bulk.choose_destination_summary',
            '{count} selected. Choose the destination gallery.',
        ],
        'admin.bulk.enter_new_gallery_summary' => [
            'js.admin.bulk.enter_new_gallery_summary',
            '{count} selected. Enter the new gallery title.',
        ],
        'admin.bulk.existing_gallery' => [
            'js.admin.bulk.existing_gallery',
            'existing gallery',
        ],
        'admin.bulk.new_gallery' => [
            'js.admin.bulk.new_gallery',
            'new gallery',
        ],
        'admin.bulk.move_summary' => [
            'js.admin.bulk.move_summary',
            '{count} selected. Move originals, thumbnails, and generated display files to the {target_type}: {target}.',
        ],
        'admin.bulk.choose_move_type' => [
            'js.admin.bulk.choose_move_type',
            'Choose whether to move to an existing gallery or a new gallery.',
        ],
        'admin.bulk.select_photo_move' => [
            'js.admin.bulk.select_photo_move',
            'Select at least one photo to move.',
        ],
        'admin.bulk.select_photo_delete' => [
            'js.admin.bulk.select_photo_delete',
            'Select at least one photo to delete.',
        ],
        'admin.bulk.choose_destination' => [
            'js.admin.bulk.choose_destination',
            'Choose the destination gallery.',
        ],
        'admin.bulk.enter_new_gallery' => [
            'js.admin.bulk.enter_new_gallery',
            'Enter the new gallery title.',
        ],
        'admin.bulk.move_photo_one' => [
            'js.admin.bulk.move_photo_one',
            'Move this photo?',
        ],
        'admin.bulk.move_photo_many' => [
            'js.admin.bulk.move_photo_many',
            'Move these photos?',
        ],
        'admin.bulk.move_photo_detail' => [
            'js.admin.bulk.move_photo_detail',
            'This physically moves the original files, generated thumbnails, and display derivatives. The source gallery will no longer contain them.',
        ],
        'admin.bulk.delete_photo_one' => [
            'js.admin.bulk.delete_photo_one',
            'Delete this photo from the gallery?',
        ],
        'admin.bulk.delete_photo_many' => [
            'js.admin.bulk.delete_photo_many',
            'Delete these photos?',
        ],
        'admin.bulk.delete_photo_detail' => [
            'js.admin.bulk.delete_photo_detail',
            'This removes the original file from disk, deletes its database record, and cleans generated thumbnails. This cannot be undone.',
        ],
        'admin.thumbnails.delete_not_configured' => [
            'js.admin.thumbnails.delete_not_configured',
            'Thumbnail deletion is not configured correctly. No files were deleted.',
        ],
        'admin.thumbnails.delete_prompt_intro' => [
            'js.admin.thumbnails.delete_prompt_intro',
            'This will delete all generated thumbnail files for every gallery.',
        ],
        'admin.thumbnails.delete_prompt_originals' => [
            'js.admin.thumbnails.delete_prompt_originals',
            'Original photos and gallery records will not be deleted.',
        ],
        'admin.thumbnails.delete_prompt_regenerate' => [
            'js.admin.thumbnails.delete_prompt_regenerate',
            'The next public/admin view can regenerate thumbnails when needed.',
        ],
        'admin.thumbnails.delete_prompt_confirm' => [
            'js.admin.thumbnails.delete_prompt_confirm',
            'Type {word} to confirm.',
        ],
        'admin.thumbnails.delete_cancelled' => [
            'js.admin.thumbnails.delete_cancelled',
            'Thumbnail deletion cancelled. No thumbnail files were deleted.',
        ],
        'admin.operations.scanning' => [
            'js.admin.operations.scanning',
            'Scanning...',
        ],
        'admin.operations.scan_detail' => [
            'js.admin.operations.scan_detail',
            'Scanning existing galleries and checking for new gallery folders...',
        ],
        'admin.operations.working' => [
            'js.admin.operations.working',
            'Working...',
        ],
        'admin.operations.upload_thumbnail_failed' => [
            'js.admin.operations.upload_thumbnail_failed',
            'Upload finished, but {count} thumbnail or DNG display derivative(s) failed.',
        ],
        'admin.operations.upload_complete' => [
            'js.admin.operations.upload_complete',
            'Upload and thumbnail job complete.',
        ],
        'admin.operations.uploaded_scanning_complete' => [
            'js.admin.operations.uploaded_scanning_complete',
            'Uploaded {count} images. Scanning complete.',
        ],
        'admin.operations.upload_failed' => [
            'js.admin.operations.upload_failed',
            'Upload failed.',
        ],
        'votes.liked' => [
            'js.votes.liked',
            'Liked',
        ],
        'votes.no_like' => [
            'js.votes.no_like',
            'No like',
        ],
        'thumbnail_bounds.auto_min' => [
            'thumbnail_bounds.auto_min',
            'Auto min',
        ],
        'thumbnail_bounds.auto_max' => [
            'thumbnail_bounds.auto_max',
            'Auto max',
        ],
        'admin.date_picker.open' => [
            'js.admin.date_picker.open',
            'Open calendar',
        ],
        'admin.date_picker.today' => [
            'js.admin.date_picker.today',
            'Today',
        ],
        'admin.date_picker.delete' => [
            'js.admin.date_picker.delete',
            'Delete',
        ],
        'admin.simbrief.js_missing_form' => [
            'admin.simbrief.js_missing_form',
            'The gallery form could not be found.',
        ],
        'admin.simbrief.js_missing_textarea' => [
            'admin.simbrief.js_missing_textarea',
            'The description field could not be found.',
        ],
        'admin.simbrief.js_missing_identifier' => [
            'admin.simbrief.js_missing_identifier',
            'Enter a SimBrief Pilot ID or pilot name first.',
        ],
        'admin.simbrief.js_replace_confirm' => [
            'admin.simbrief.js_replace_confirm',
            'Replace the current description text in the editor? This is not saved until you save the gallery.',
        ],
        'admin.simbrief.js_not_configured' => [
            'admin.simbrief.js_not_configured',
            'SimBrief generation is not configured correctly on this page.',
        ],
        'admin.simbrief.js_generating' => [
            'admin.simbrief.js_generating',
            'Fetching SimBrief data and generating draft...',
        ],
        'admin.simbrief.js_failed' => [
            'admin.simbrief.js_failed',
            'SimBrief generation failed.',
        ],
        'admin.simbrief.js_empty' => [
            'admin.simbrief.js_empty',
            'SimBrief returned flight data, but no description could be generated.',
        ],
        'admin.simbrief.js_generated' => [
            'admin.simbrief.js_generated',
            'Descriptions are ready in every supported language. Review them; nothing is saved until you save the gallery.',
        ],
        'admin.simbrief.js_invalid_json' => [
            'admin.simbrief.js_invalid_json',
            'The server returned an invalid SimBrief response.',
        ],
        'admin.simbrief.js_html_response' => [
            'admin.simbrief.js_html_response',
            'The server returned HTML instead of JSON. Check the admin logs or PHP error log.',
        ],
        'lightbox.no_gps_title' => [
            'lightbox.no_gps_title',
            'No GPS EXIF data',
        ],
        'lightbox.no_gps_detail' => [
            'lightbox.no_gps_detail',
            'This photo has no coordinates, so the fullscreen map is unavailable for this item.',
        ],
        'viewer.favourites.add' => [
            'viewer.favourites.add',
            'Add to favourites',
        ],
        'viewer.favourites.remove' => [
            'viewer.favourites.remove',
            'Remove from favourites',
        ],
        'download.progress.preparing' => [
            'download.progress.preparing',
            'Preparing download...',
        ],
        'download.progress.downloading' => [
            'download.progress.downloading',
            'Downloading files',
        ],
        'download.progress.choosing' => [
            'download.progress.choosing',
            'Choose where to save the ZIP archive.',
        ],
        'download.progress.ready' => [
            'download.progress.ready',
            'Ready to create the ZIP archive.',
        ],
        'download.progress.unsupported' => [
            'download.progress.unsupported',
            'This browser cannot create this archive.',
        ],
        'download.progress.finalizing' => [
            'download.progress.finalizing',
            'Finalizing archive',
        ],
        'download.progress.saving' => [
            'download.progress.saving',
            'Saving',
        ],
        'download.progress.handing_off' => [
            'download.progress.handing_off',
            'Handing the ZIP to the browser.',
        ],
        'download.progress.complete' => [
            'download.progress.complete',
            'Download complete',
        ],
        'download.progress.cancel' => [
            'download.progress.cancel',
            'Cancel',
        ],
        'download.progress.retry' => [
            'download.progress.retry',
            'Retry',
        ],
        'download.progress.start' => [
            'download.progress.start',
            'Save ZIP and start',
        ],
        'download.progress.close' => [
            'download.progress.close',
            'Close',
        ],
        'download.progress.failed' => [
            'download.progress.failed',
            'Download failed',
        ],
        'download.progress.authorization_expired' => [
            'download.progress.authorization_expired',
            'Download authorization expired. Retry to restart the download safely.',
        ],
        'download.progress.files' => [
            'download.progress.files',
            '{count} files',
        ],
        'download.progress.file_count' => [
            'download.progress.file_count',
            '{done} / {total} files',
        ],
        'download.progress.current' => [
            'download.progress.current',
            'Current: {name}',
        ],
        'download.progress.transfer' => [
            'download.progress.transfer',
            '{percent}% · {done} / {total} files · {bytes} / {size}',
        ],
        'download.progress.committed' => [
            'download.progress.committed',
            '{name} saved · {count} files · {size} source data',
        ],
        'download.progress.handed_off' => [
            'download.progress.handed_off',
            '{name} handed to the browser · {count} files · {size} source data',
        ],
        'download.progress.more_files' => [
            'download.progress.more_files',
            '{count} more files',
        ],
        'download.progress.memory_warning' => [
            'download.progress.memory_warning',
            'This browser cannot stream the ZIP directly to disk, so it must temporarily keep the archive in memory.',
        ],
        'download.progress.memory_too_large' => [
            'download.progress.memory_too_large',
            'Your browser cannot efficiently create an archive this large. Use a Chromium-based browser with direct file saving support.',
        ],
        'download.progress.empty' => [
            'download.progress.empty',
            'This gallery has no downloadable files.',
        ],
        'download.progress.cancelled' => [
            'download.progress.cancelled',
            'Download cancelled.',
        ],
        'download.progress.invalid_manifest' => [
            'download.progress.invalid_manifest',
            'The server returned an invalid download manifest.',
        ],
        'download.progress.file_failed' => [
            'download.progress.file_failed',
            'Could not download {name}.',
        ],
        'viewer.favourites.unavailable' => [
            'viewer.favourites.unavailable',
            'Favourites are temporarily unavailable.',
        ],
    ];
}

/**
 * Identify browser message families used by inline Admin tools on public pages.
 * Public gallery editors, uploads, diagnostics, tag tools and the drawer shell
 * read this shared catalog before they mount independently localized panels.
 *
 * @param string $key Candidate translation key from the authorized catalog.
 * @return bool Whether the key belongs to a browser consumer on a public Admin overlay.
 */
function view_browser_i18n_inline_admin_key(string $key): bool
{
    return preg_match(
        '/^(?:admin\.(?:bulk|browser_thumbnail_rebuild|browser_upload|cooperative|date_picker|'
        . 'duplicate_photos|features|galleries|gallery_dates|gallery_editor|gallery_list|gallery_migration|'
        . 'gallery_report|icloud|image_order|legacy_ofp|metadata_organizer|openai|operation|operations|'
        . 'quick_tags|side_panel|simbrief|tags|thumbnails|upload)\.|js\.admin\.|browser_upload\.|'
        . 'gallery\.visibility\.|lightbox\.(?:description_|dev\.|dev_diagnostics_aria$)|pdf\.|'
        . 'picture_manager\.|quick_photo_tags\.|smart_gallery\.(?:admin_title$|panel_)|tag_suggestions\.)/',
        $key,
    ) === 1;
}

/**
 * Project the browser message keys for the authorized audience and features.
 *
 * @param array<string,string> $strings Prepared browser translation catalog.
 * @param bool $adminScope Whether the controller authorized the Admin catalog.
 * @param list<string>|null $features Authorized groups for a public document or null for an unscoped request.
 * @return array<string,string> Audience-specific browser messages with safe English fallbacks.
 */
function view_cms_browser_i18n_strings(
    array $strings = [],
    bool $adminScope = false,
    ?array $features = null,
): array {
    $catalog = $strings;
    $allowed = null;
    $aliases = view_browser_i18n_aliases();
    if (!$adminScope || $features !== null) {
        $groups = view_browser_i18n_public_features();
        // Older rendered pages have no feature parameter and keep their
        // previous dynamic message set during a rolling file update.
        $keys = $features === null ? [
            'votes.liked',
            'votes.no_like',
            'download.progress.complete',
            'download.progress.cancel',
            'download.progress.retry',
            'download.progress.start',
            'download.progress.close',
            'download.progress.files',
            'download.progress.file_count',
        ] : [];
        foreach ($features ?? ['lightbox', 'map', 'downloads', 'favourites'] as $feature) {
            array_push($keys, ...($groups[$feature] ?? []));
        }
        $allowed = array_fill_keys($keys, true);
        if ($adminScope) {
            // The Admin asset route checks the role before allowing this
            // projection. Standalone and mounted Admin pages take the full
            // catalog through their existing JavaScript and JSON URLs.
            foreach (array_keys($strings + $aliases) as $key) {
                if (view_browser_i18n_inline_admin_key($key)) {
                    $allowed[$key] = true;
                }
            }
        }
        $catalog = array_intersect_key($strings, $allowed);
    }

    foreach ($aliases as $key => [$sourceKey, $fallback]) {
        if ($allowed === null || isset($allowed[$key])) {
            $catalog[$key] = view_browser_i18n_string($strings, $sourceKey, $fallback);
        }
    }
    return $catalog;
}

/**
 * Handle view render browser i18n script.
 *
 * Used by server-rendered view helpers.
 *
 * @param string $assetUrl Public-root URL for the localized browser string asset.
 * @return void Emit the script tag when the URL is non-empty.
 */
function view_render_browser_i18n_script(string $assetUrl): void
{
    if ($assetUrl === '') {
        return;
    }
    echo "\n\n        <!-- Browser localization -->\n"
        . '        <script src="' . e($assetUrl) . '"></script>';
}

/**
 * Handle view render footer.
 *
 * Used by server-rendered view helpers.
 *
 * @param string $page Current page key.
 * @param array{has_admin_shell?:bool,is_admin_page?:bool,
 *     user?:array{id?:int|string,username?:string,email?:string|null}|null,
 *     anonymous_preview?:bool,public_widget_footer_html?:string,
 *     github_project_url?:string,browser_i18n_asset_url?:string,
 *     admin_test_run_panel?:array{active?:bool,active_token?:string,
 *         current_request_id?:string,starter_request_id?:string,
 *         finish_url?:string,finalize_url?:string,probe_url?:string,
 *         static_probe_url?:string,csrf_token?:string,latest_download_url?:string,
 *         latest?:array{finalized_at?:string,request_count?:int,
 *             peak_concurrency?:int,all_closed?:bool}|null}|null} $model
 *     Prepared shell, optional diagnostic panel and revisioned public assets.
 * @return void Render the footer.
 */
function view_render_footer(string $page = 'home', array $model = []): void
{
    $hasAdminShell = !empty($model['has_admin_shell']);
    $adminTestRunPanel = is_array($model['admin_test_run_panel'] ?? null)
        ? $model['admin_test_run_panel']
        : null;
    if (!$hasAdminShell) {
        view_render_admin_test_run_panel($adminTestRunPanel);
    }
    echo $hasAdminShell
        ? "\n            </main>\n        </div>"
        : "\n        </main>";
    echo "\n\n        <!-- PAGE FOOTER -->\n"
        . '        <footer class="site-footer muted">';
    if (in_array($page, ['home', 'gallery'], true)) {
        echo (string) ($model['public_widget_footer_html'] ?? '');
    }
    $githubProjectUrl = trim((string) ($model['github_project_url'] ?? ''));
    if ($githubProjectUrl !== '') {
        echo
            '<a class="site-footer-link" href="'
                . e($githubProjectUrl)
                . '" target="_blank" rel="noopener noreferrer">PHP Gallery ('
                . e(cms_current_version())
                . ')</a>';
    } else {
        echo 'PHP Gallery (' . e(cms_current_version()) . ')';
    }
    echo '</footer>';
    $isAdminPage = !empty($model['is_admin_page']);
    $user = is_array($model['user'] ?? null) ? $model['user'] : null;
    $anonymousPreview = !empty($model['anonymous_preview']);
    $scriptAsset = view_script_asset_for_context(
        $isAdminPage,
        $user,
        $anonymousPreview,
    );
    $scriptPath = dirname(__DIR__, 2) . '/public/' . $scriptAsset;
    $scriptVersionPaths = $scriptAsset === 'assets/public-gallery.js'
        ? [
            $scriptPath,
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-deferred.js',
            dirname(__DIR__, 2) . '/public/assets/gallery-modules/lightbox.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/description-overlay-renderer.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-modal-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-navigation-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-resource-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-transition-policy.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-dev-dashboard.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-preload-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-zoom-model.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-core.js',
            dirname(__DIR__, 2) . '/public/assets/gallery-modules/votes.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/viewer-favourites.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-home-search.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-content-widgets.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/back-to-top.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/progressive-thumbnail-renderer.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/progressive-thumbnail-upgrade.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-thumbnail-render-diagnostics.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/thumbnail-warmup.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/gallery-download.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/quick-photo-tags.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/zip-stream-writer.js',
        ] : [
            $scriptPath,
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/progressive-thumbnail-renderer.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/progressive-thumbnail-upgrade.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-thumbnail-render-diagnostics.js',
            dirname(__DIR__, 2) . '/public/assets/gallery-modules/lightbox.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/description-overlay-renderer.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/public-modal-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-navigation-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-resource-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-transition-policy.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-dev-dashboard.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-preload-lifecycle.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-zoom-model.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/lightbox-votes.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/tag-suggestions.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/quick-photo-tags.js',
            dirname(__DIR__, 2) . '/public/assets/gallery-modules/votes.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/viewer-favourites.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-operations.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-update-jobs.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-core.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-nested-tabs.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-form.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-customization.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-visual-editor-support.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-visual-editor.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-visual-css-draft.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-visual-css-resize.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/theme-visual-css-import.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-side-panel.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-grid-controls.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-date-picker.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-date-suggestion.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-title-completion.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-duplicate-photo-detector.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-simbrief-description.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-compact-editor.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-images.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-storage-statistics.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-gallery-report.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/gallery-consistency.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-music.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-maintenance-center.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-cron.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/admin-test-run.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/gallery-download.js',
            dirname(__DIR__, 2)
                . '/public/assets/gallery-modules/zip-stream-writer.js',
        ];
    $resolvedScriptVersion = asset_dependency_revision($scriptVersionPaths);
    echo "\n\n        <!-- INITIALIZATION -->";
    view_render_browser_i18n_script(
        (string) ($model['browser_i18n_asset_url'] ?? ''),
    );
    echo
        (!empty($model['browser_i18n_asset_url']) ? "\n\n" : "\n")
            . '        <!-- Gallery module entry point -->' . "\n"
            . '        <script type="module" data-gallery-asset-revision="'
            . e((string) $resolvedScriptVersion)
            . '" src="'
            . e(asset_url($scriptAsset))
            . '?v='
            . $resolvedScriptVersion
            . '"></script>';
    echo cms_footer_scripts_html();
    echo "\n    </body>\n</html>\n";
}
