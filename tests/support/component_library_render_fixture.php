<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/component_library_render_fixture.php
 * Module Type: Test Fixture
 * Purpose: Render production component consumers in isolated visual/browser contexts.
 * Responsibilities: Share protected catalog, settings, gallery disclosure, and viewer login markup without storage.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace {
    require_once __DIR__ . '/gallery_creation_render_fixture.php';
    require_once __DIR__ . '/theme_css_fixture.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_component_catalog.php';
    require_once dirname(__DIR__, 2) . '/app/views/ui_components.php';
    require_once dirname(__DIR__, 2) . '/app/views/viewer_accounts.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_settings.php';

    /** Emit real shared stylesheet links for the selected production page family.
     * @param string $mode Fixture scenario identifier.
     * @return void Writes stylesheet links before page markup.
     */
    function component_fixture_styles(string $mode): void
    {
        $admin = str_starts_with($mode, 'catalog-') || $mode === 'settings' || $mode === 'mounted' || $mode === 'standalone';
        $preview = $mode === 'preview-login';
        $user = $mode === 'authenticated-login' || $preview
            ? ['id' => 42, 'username' => 'Fixture admin'] : null;
        $bodyClass = $admin ? 'admin-page' : 'public-page';
        foreach (\Gallery\Controllers\shared_layout_stylesheet_files_for_context($bodyClass, $user, $preview) as $file) {
            echo '<link rel="stylesheet" href="/public/' . \Gallery\Core\e($file) . '">';
        }
        $darkNotice = $mode === 'legacy-notice-dark';
        $theme = $darkNotice ? ['theme_paper' => '#131b23', 'theme_panel' => '#1c2834'] : [];
        $palette = $darkNotice ? ':root{color-scheme:dark;--ink:#eef4fa;--line:#495c6d;}' : '';
        echo '<style>' . theme_fixture_css($theme) . $palette . '</style>';
        echo '<link rel="stylesheet" href="/public/assets/styles/mobile-gallery.css">';
    }

    /** Render an actual viewer login page from disposable presentation data.
     * @return void Emits production login markup with fixture CSRF.
     */
    function component_fixture_login(): void
    {
        \Gallery\Views\view_render_viewer_login([
            'csrf_html' => \Gallery\Views\view_viewer_csrf_field('fixture-token'),
            'forgot_url' => '/fixture-forgot',
            'register_url' => '/fixture-register',
        ]);
    }

    $mode = (string) ($argv[1] ?? 'catalog-light');
    if ($mode === 'stage3-registry') {
        echo json_encode(\Gallery\Views\view_ui_component_registry(), JSON_THROW_ON_ERROR);
        return;
    }
    if (!in_array($mode, ['catalog-light', 'catalog-dark', 'catalog-active', 'settings', 'mounted', 'standalone', 'anonymous-login', 'authenticated-login', 'preview-login', 'legacy-notice-light', 'legacy-notice-dark'], true)) {
        http_response_code(400);
        exit('unknown component fixture mode');
    }
    $locale = (string) ($argv[2] ?? 'en');
    if (!in_array($locale, ['en', 'cs', 'de', 'sv'], true)) {
        exit('unknown component fixture locale');
    }
    if (isset($argv[2])) {
        $GLOBALS['themeFixtureDictionary'] = require dirname(__DIR__, 2) . '/app/lang/' . $locale . '.php';
    }
    ob_start();
    echo '<!doctype html><html lang="' . $locale . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Component library fixture</title>';
    component_fixture_styles($mode);
    echo '</head><body class="' . ((str_contains($mode, 'login') || str_starts_with($mode, 'legacy-notice-'))
            ? 'public-page' : 'admin-page')
        . '"><main class="site-main">';

    if (str_starts_with($mode, 'catalog-')) {
        \Gallery\Views\view_render_admin_component_catalog(substr($mode, strlen('catalog-')));
        echo '<script type="module">'
            . 'import {setupThemeAppearanceWorkspace} from "/public/assets/gallery-modules/admin-theme-appearance-workspace.js";'
            . 'setupThemeAppearanceWorkspace();</script>';
    } elseif ($mode === 'settings') {
        \Gallery\Views\view_render_admin_settings_page([
            'sections' => ['general' => [
                'label_key' => 'fixture.general', 'label' => 'General',
                'description_key' => 'fixture.description', 'description' => '',
                'url' => '/settings',
            ]],
            'registry' => ['site_name' => [
                'label' => 'Website name', 'description' => 'The name visitors see in the header.',
                'input_type' => 'text', 'current' => 'Sample gallery',
                'central_editable' => true, 'group' => 'general',
            ]],
        ]);
        echo '<script type="module">'
            . 'import {setupAdminSettingsWorkspace} from "/public/assets/gallery-modules/admin-settings-workspace.js";'
            . 'setupAdminSettingsWorkspace();</script>';
    } elseif ($mode === 'mounted' || $mode === 'standalone') {
        $class = $mode === 'mounted' ? 'admin-side-panel is-open' : 'admin-gallery-editor';
        echo '<div class="' . $class . '">';
        if ($mode === 'mounted') {
            echo '<div class="admin-side-panel-dialog"><div class="admin-side-panel-body">';
        }
        echo '<section id="fixture-localization">' . creation_fixture_localization() . '</section>';
        if ($mode === 'mounted') {
            echo '</div></div>';
        }
        echo '</div>';
    } elseif (str_starts_with($mode, 'legacy-notice-')) {
        \Gallery\Views\view_render_viewer_register(['complete' => true]);
    } else {
        component_fixture_login();
    }
    echo '</main><p id="results" hidden></p></body></html>';
    ob_end_flush();
}
