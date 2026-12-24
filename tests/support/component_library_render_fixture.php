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
    require_once dirname(__DIR__, 2) . '/app/views/public_tags.php';
    require_once dirname(__DIR__, 2) . '/app/views/viewer_accounts.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_settings.php';

    /** Emit real shared stylesheet links for the selected production page family.
     * @param string $mode Fixture scenario identifier.
     * @return void Writes stylesheet links before page markup.
     */
    function component_fixture_styles(string $mode): void
    {
        $admin = str_starts_with($mode, 'catalog-') || str_starts_with($mode, 'content-admin-')
            || $mode === 'settings' || $mode === 'standalone';
        $preview = $mode === 'preview-login';
        $user = $mode === 'authenticated-login' || $mode === 'mounted' || $preview
            ? ['id' => 42, 'username' => 'Fixture admin'] : null;
        $bodyClass = $admin ? 'admin-page' : 'public-page';
        foreach (\Gallery\Controllers\shared_layout_stylesheet_files_for_context($bodyClass, $user, $preview) as $file) {
            echo '<link rel="stylesheet" href="/public/' . \Gallery\Core\e($file) . '">';
        }
        $darkNotice = $mode === 'legacy-notice-dark';
        $darkContent = str_starts_with($mode, 'content-') && str_ends_with($mode, '-dark');
        $theme = $darkNotice || $darkContent
            ? ['theme_paper' => '#131b23', 'theme_panel' => '#1c2834'] : [];
        if ($mode === 'mounted') {
            $theme = ['theme_paper' => '#126934', 'theme_panel' => '#09d34a',
                'theme_accent' => '#006622', 'theme_radius' => '29', 'theme_font' => 'serif'];
        }
        if ($darkContent) {
            $theme += ['theme_accent' => '#8cc8f4', 'theme_accent_dark' => '#a8d7f6'];
        }
        $palette = $darkNotice || $darkContent
            ? ':root{color-scheme:dark;--ink:#eef4fa;--line:#495c6d;}' : '';
        if ($darkContent) {
            $palette .= ':root{--muted:#a9bacc;--field:#222e3b;}';
        }
        if ($mode !== 'standalone') {
            echo '<style>' . theme_fixture_css($theme) . $palette . '</style>';
            echo '<link rel="stylesheet" href="/public/assets/styles/mobile-gallery.css">';
        }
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

    /** Render the editor page selected by the real drawer's document extraction.
     * @return void Emits prepared editor and nested controls for the GET-only route.
     */
    function component_fixture_content_editor(): void
    {
        require_once dirname(__DIR__, 2) . '/app/views/admin_gallery_edit_tabs.php';
        require_once dirname(__DIR__, 2) . '/app/views/public_gallery_lightbox.php';
        $galleryId = 42;
        echo '<!doctype html><html lang="en"><body><main class="site-main">';
        \Gallery\Views\view_render_admin_gallery_editor_tabs([
            ['id' => 'admin-edit-identity', 'label' => 'Identity'],
            ['id' => 'admin-edit-media', 'label' => 'Media and gallery artwork'],
            ['id' => 'admin-edit-access', 'label' => 'Access unavailable', 'disabled' => true],
        ], 'admin-edit-identity', $galleryId);
        \Gallery\Views\view_render_admin_gallery_editor_form_open(['gallery_id' => $galleryId]);
        \Gallery\Views\view_render_admin_gallery_identity_tab([
            'active' => true,
            'gallery' => ['title' => 'Disposable gallery', 'slug' => 'disposable-gallery'],
            'folder_name' => 'disposable-gallery',
            'tags' => 'shore',
            'tag_datalist_html' => '<datalist id="tag-suggestions"><option value="marsh"><option value="river"></datalist>',
        ]);
        \Gallery\Views\view_render_admin_gallery_editor_form_close([]);
        \Gallery\Views\view_render_admin_gallery_media_tab([
            'active' => false,
            'active_section' => 'images',
            'images_html' => '<p>Image list</p>',
            'music_html' => '',
            'documents_html' => '<p>PDF list</p>',
            'presentation_html' => '',
            'artwork_html' => '<p>Artwork settings</p>',
            'settings_form_id' => 'admin-gallery-settings-' . $galleryId,
        ]);
        echo '</main></body></html>';
    }

    /** Render real Admin Tags, gallery table placement, and a production drawer launcher.
     * @return void Emits prepared production views with confined fixture destinations.
     */
    function component_fixture_content_admin(): void
    {
        require_once dirname(__DIR__, 2) . '/app/views/admin_tags.php';
        require_once dirname(__DIR__, 2) . '/app/views/admin_media_renamer.php';
        echo '<h1>Gallery workspace</h1><a id="fixture-open-editor" href="/content-editor"'
            . ' data-gallery-side-panel-link data-admin-side-panel-workflow="gallery-edit"'
            . ' data-admin-side-panel-title="Edit disposable gallery">Edit gallery</a>'
            . '<section id="fixture-gallery-table"><!-- PRODUCTION_GALLERY_TABLE --></section>';
        \Gallery\Views\view_render_admin_tags([
            'selected_id' => 42,
            'media_type' => 'all',
            'selected_tag' => ['id' => 42, 'media_type' => 'gallery'],
            'filter_options' => [
                ['value' => 'all', 'label' => 'All types', 'disabled' => false],
                ['value' => 'gallery', 'label' => 'Galleries', 'disabled' => false],
            ],
            'form' => [
                'tag' => ['id' => 42, 'name' => 'Shore', 'slug' => 'shore'],
                'description' => 'The eastern shoreline and its wildlife.',
                'media_type' => 'gallery',
                'action_url' => '/fixture-tag-update',
                'public_url' => '#public-tag',
            ],
            'tags' => [
                ['id' => 42, 'name' => 'Shore', 'slug' => 'shore', 'usage_count' => 9,
                    'media_type' => 'gallery', 'edit_url' => '#shore'],
                ['id' => 43, 'name' => 'Long marsh habitat observation', 'slug' => 'marsh',
                    'usage_count' => 7, 'media_type' => 'image', 'edit_url' => '#marsh'],
            ],
        ]);
        \Gallery\Views\view_render_admin_media_renamer_scope_form([
            'selected_scope' => 'selected',
            'action_url' => '/fixture-renamer-preview',
        ]);
        echo '<script type="module">'
            . 'import {setupAdminGallerySidePanel} from "/public/assets/gallery-modules/admin-side-panel.js";'
            . 'import {setupGalleryMusic} from "/public/assets/gallery-modules/admin-gallery-music.js";'
            . 'setupGalleryMusic();setupAdminGallerySidePanel();</script>';
    }

    /** Render public cards, tags, breadcrumbs, sort and pagination with prepared data.
     * @return void Emits production public components for both fixture palettes.
     */
    function component_fixture_content_public(): void
    {
        require_once __DIR__ . '/gallery_tags_render_fixture.php';
        require_once dirname(__DIR__, 2) . '/app/views/public_gallery_controls.php';
        require_once dirname(__DIR__, 2) . '/app/views/pagination.php';
        \Gallery\Views\view_render_breadcrumbs(\Gallery\Services\breadcrumb_view_model(
            [
                ['label' => 'Galleries', 'url' => '#galleries', 'current' => false],
                ['label' => 'Protected wetlands and the long eastern shoreline', 'url' => '#wetlands', 'current' => false],
                ['label' => 'Gallery', 'url' => null, 'current' => true],
            ],
            'chevron',
            'Gallery path',
        ));
        echo '<section class="hero" id="fixture-hero"><h1>Wetland gallery</h1>';
        \Gallery\Views\view_render_public_hero_tags([
            'groups' => [['items' => gallery_tags_fixture_items(4)]],
            'tag_count' => 4,
            'visible_limit' => 2,
        ]);
        echo '</section>';
        \Gallery\Views\view_render_public_subgallery_date_sort_toolbar([
            'active_mode' => '',
            'urls' => ['default' => '#default', 'asc' => '#asc', 'desc' => '#desc'],
        ]);
        gallery_tags_fixture_card('rows-one', 4, 1);
        echo '<section id="fixture-metadata">';
        \Gallery\Views\view_render_compact_tag_list([
            'items' => [
                ['name' => 'Water', 'href' => '#water'],
                ['name' => 'Read-only provenance'],
            ],
        ]);
        echo '</section>';
        \Gallery\Views\view_render_pagination_controls([
            'pagination_needed' => true,
            'current_page' => 1,
            'total_pages' => 2,
            'previous_url' => '',
            'next_url' => '#page-two',
            'page_urls' => [
                ['page' => 1, 'url' => '', 'current' => true],
                ['page' => 2, 'url' => '#page-two', 'current' => false],
            ],
        ], 'Gallery pages');
    }

    $mode = (string) ($argv[1] ?? 'catalog-light');
    if ($mode === 'stage3-registry') {
        echo json_encode(\Gallery\Views\view_ui_component_registry(), JSON_THROW_ON_ERROR);
        return;
    }
    if ($mode === 'content-editor') {
        component_fixture_content_editor();
        return;
    }
    if (!in_array($mode, [
        'catalog-light', 'catalog-dark', 'catalog-active', 'settings', 'mounted', 'standalone',
        'anonymous-login', 'authenticated-login', 'preview-login', 'legacy-notice-light', 'legacy-notice-dark',
        'content-admin-light', 'content-admin-dark', 'content-public-light', 'content-public-dark',
    ], true)) {
        http_response_code(400);
        exit('unknown component fixture mode');
    }
    $locale = (string) ($argv[2] ?? 'en');
    if (!in_array($locale, ['en', 'cs', 'de', 'sv'], true)) {
        exit('unknown component fixture locale');
    }
    if (isset($argv[2])) {
        // The bundled production language packs are JSON; PHP files support legacy installations.
        $catalog = dirname(__DIR__, 2) . '/app/lang/' . $locale . '.json';
        $GLOBALS['themeFixtureDictionary'] = json_decode(
            (string) file_get_contents($catalog),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
    ob_start();
    echo '<!doctype html><html lang="' . $locale . '"'
        . ($mode === 'standalone' ? ' class="admin-document"' : '') . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Component library fixture</title>';
    component_fixture_styles($mode);
    echo '</head><body class="' . ((str_contains($mode, 'login') || str_starts_with($mode, 'legacy-notice-')
                || str_starts_with($mode, 'content-public-') || $mode === 'mounted')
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
    } elseif (str_starts_with($mode, 'content-admin-')) {
        component_fixture_content_admin();
    } elseif (str_starts_with($mode, 'content-public-')) {
        component_fixture_content_public();
    } else {
        component_fixture_login();
    }
    echo '</main><p id="results" hidden></p></body></html>';
    ob_end_flush();
}
