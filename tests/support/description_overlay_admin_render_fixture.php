<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/description_overlay_admin_render_fixture.php
 * Module Type: Browser Render Fixture
 * Purpose: Render both production photo-description overlay editor components.
 * Responsibilities: Supply bounded gallery and photo presentation models to the actual Admin view helper.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Escape fixture values at the same presentation boundary used in production.
     * @param string $value Prepared text or attribute value.
     * @return string HTML-safe value.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

namespace Gallery\Services {
    /** Return the English fallback owned by the production view.
     * @param string $key Translation identity.
     * @param string $fallback Safe fixture label.
     * @param array<string,string|int> $parameters Optional interpolation data.
     * @return string Deterministic fixture label.
     */
    function t(string $key, string $fallback = '', array $parameters = []): string
    {
        return $fallback === '' ? $key : $fallback;
    }
}

namespace {
    require_once dirname(__DIR__, 2) . '/app/views/admin_gallery_edit_components.php';
    $galleryConfig = [
        'version' => 1, 'slideshow' => true, 'fullscreen' => true,
        'lightbox' => true, 'font' => 'sans', 'size' => 32, 'weight' => 600,
        'color' => '#ffffff', 'opacity' => 100, 'position' => 'bottom-center',
        'align' => 'center', 'outline' => false, 'outline_color' => '#000000',
        'outline_width' => 1, 'shadow' => true, 'shadow_color' => '#000000',
        'shadow_blur' => 8, 'shadow_strength' => 45,
    ];
    $photoEffective = $galleryConfig;
    $photoEffective['slideshow'] = false;
    $photoEffective['font'] = 'serif';
    $photoEffective['outline'] = true;
    $photoOverrides = ['slideshow' => false, 'font' => 'serif', 'outline' => true];
    $photoSources = array_fill_keys(array_keys($photoEffective), 'gallery');
    $photoSources['slideshow'] = 'photo';
    $photoSources['font'] = 'photo';
    $photoSources['outline'] = 'photo';
    ?><!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <link rel="stylesheet" href="/public/assets/styles/base.css">
    <link rel="stylesheet" href="/public/assets/styles/admin.css">
    <link rel="stylesheet" href="/public/assets/styles/admin-layout.css">
    <link rel="stylesheet" href="/public/assets/styles/admin-gallery-display.css">
    <link rel="stylesheet" href="/public/assets/styles/lightbox.css">
    <link rel="stylesheet" href="/public/assets/styles/ui-button.css">
    <link rel="stylesheet" href="/public/assets/styles/ui-switch.css">
    </head><body class="admin-page"><main><h1>Gallery editor</h1><form><textarea name="description">Frozen lake below snow-covered mountains, photographed from the International Space Station.</textarea>
    <?php \Gallery\Views\view_render_admin_description_overlay_editor([
        'description_overlay' => [
            'config' => $galleryConfig,
            'effective' => $galleryConfig,
            'preview_description' => 'Frozen lake below snow-covered mountains, photographed from the International Space Station.',
            'preview_image_url' => '/fixtures/nasa-frozen-lake.jpg',
        ],
    ], 'gallery'); ?></form>
    <h2>Photo editor</h2><form><textarea name="description">The Alps illuminated at night, photographed from orbit.</textarea>
    <?php \Gallery\Views\view_render_admin_description_overlay_editor([
        'description_overlay' => [
            'config' => $galleryConfig,
            'effective' => $photoEffective,
            'overrides' => $photoOverrides,
            'sources' => $photoSources,
            'preview_description' => 'The Alps illuminated at night, photographed from orbit.',
            'preview_image_url' => '/fixtures/nasa-alps-night.jpg',
        ],
    ], 'photo'); ?></form></main><script type="module">
    import {setupAdminGalleryCompactEditor} from '/public/assets/gallery-modules/admin-gallery-compact-editor.js?v=20261210-description-overlay-v1';
    setupAdminGalleryCompactEditor();
    </script></body></html><?php
}
