<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/fixtures/admin_navigation_view.php
 * Module Type: Browser Render Fixture
 * Purpose: Render the production Admin sidebar and Overview cascade in isolation.
 * Responsibilities: Exercise navigation without live credentials or database writes.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Supply the disposable Overview form credential.
     * @return string Fixture token with no installation authority.
     */
    function csrf_token(): string
    {
        return 'admin-navigation-fixture';
    }
}

namespace {
    require_once __DIR__ . '/../support/theme_css_fixture.php';
    require_once __DIR__ . '/../../app/views/admin_ui.php';
    require_once __DIR__ . '/../../app/views/admin_chrome.php';
    require_once __DIR__ . '/../../app/views/admin_dashboard_sections.php';
    require_once __DIR__ . '/../../app/controllers/shared_layout.php';
    $dark = ($argv[1] ?? '') === 'dark';
    $themeCss = theme_fixture_css($dark ? [
        'theme_paper' => '#131b23',
        'theme_panel' => '#1c2834',
        'theme_accent' => '#8cc8f4',
        'theme_accent_dark' => '#a8d7f6',
        'theme_radius' => '20',
    ] : ['theme_radius' => '3']);
    $palette = $dark
        ? ':root{color-scheme:dark;--ink:#eef4fa;--muted:#a9bacc;--line:#495c6d;--field:#222e3b;}'
        : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Admin navigation preview</title>';
    foreach (
        \Gallery\Controllers\shared_layout_admin_stylesheet_files() as $stylesheet
    ) {
        echo '<link rel="stylesheet" href="/public/'
            . \Gallery\Core\e($stylesheet) . '">';
    }
    echo '<style>' . $themeCss . $palette . '</style></head><body class="admin-page">'
        . '<header class="site-header"><a class="brand" href="#overview">'
        . 'Gallery</a><nav class="nav"><a href="#overview">Open galleries</a>'
        . '</nav></header><div class="admin-shell">';
    \Gallery\Views\view_render_admin_sidebar('admin', [
        'feature_enabled' => [
            'smart_galleries' => true,
            'gallery_music' => true,
            'media_renamer' => true,
            'upload_api' => true,
            'telemetry' => true,
            'complete_gallery_report' => true,
            'navigation_data' => true,
            'viewer_accounts' => true,
        ],
    ]);
    echo '<main class="site-main admin-content" id="overview">';
    \Gallery\Views\view_render_admin_tabs([
        ['id' => 'admin-tab-overview', 'label' => 'Overview'],
        ['id' => 'admin-tab-galleries', 'label' => 'Galleries'],
    ], 'admin-tab-overview');
    ob_start();
    \Gallery\Views\view_render_admin_dashboard_overview_panel([
        'overview_loaded' => true,
        'total_galleries' => 28,
        'total_images' => 429,
        'thumbnail_summary' => ['deferred' => true],
        'maintenance_center_status' => ['available' => true],
    ]);
    $overview = (string) ob_get_clean();
    \Gallery\Views\view_render_admin_tab_panel(
        'admin-tab-overview',
        $overview . '<button type="button" id="content-action">Content action</button>',
        true,
        'ui-surface ui-surface--flat',
    );
    \Gallery\Views\view_render_admin_tab_panel(
        'admin-tab-galleries',
        '<h1>Galleries</h1>',
    );
    echo '</main></div><pre id="results" hidden></pre>'
        . '<script type="module">'
        . 'import {setupAdminNavigation} from '
        . '"/public/assets/gallery-modules/admin-navigation.js";'
        . 'import {setupAdminTabs} from "/public/assets/gallery-modules/admin-tabs.js";'
        . 'setupAdminNavigation();setupAdminTabs();</script></body></html>';
}
