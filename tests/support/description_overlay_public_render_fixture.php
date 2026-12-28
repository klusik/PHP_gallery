<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/description_overlay_public_render_fixture.php
 * Module Type: Browser Render Fixture
 * Purpose: Render the production public lightbox shell and escaped image metadata.
 * Responsibilities: Supply authorized deterministic physical/Smart photo rows to the real view helpers.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Escape one prepared value at the production view boundary.
     * @param string $value Prepared text or attribute value.
     * @return string HTML-safe text.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
namespace Gallery\Services {
    /** Return the production view's English fallback label.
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
namespace Gallery\Views {
    /** Supply a safe empty icon when no optional feature controls are enabled.
     * @param string $icon Production icon identity.
     * @return string No optional icon markup for this focused fixture.
     */
    function view_admin_menu_icon(string $icon): string
    {
        return '';
    }
}
namespace {
    require_once dirname(__DIR__, 2) . '/app/controllers/shared_layout.php';
    require_once dirname(__DIR__, 2) . '/app/services/gallery_lightbox_mode.php';
    require_once dirname(__DIR__, 2) . '/app/views/public_gallery_lightbox.php';
    $brightBytes = file_get_contents(
        dirname(__DIR__) . '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg',
    );
    $darkBytes = file_get_contents(
        dirname(__DIR__) . '/fixtures/description-overlay-photos/nasa-alps-night.jpg',
    );
    if ($brightBytes === false || $darkBytes === false) {
        throw new RuntimeException('Description-overlay NASA photo fixture is missing.');
    }
    // Keep the production viewer's authorized-source path self-contained while
    // sourcing the bytes from the checked-in NASA fixture files.
    $bright = 'data:image/jpeg;base64,' . base64_encode($brightBytes);
    $dark = 'data:image/jpeg;base64,' . base64_encode($darkBytes);
    $base = [
        'version' => 1, 'slideshow' => true, 'fullscreen' => true,
        'lightbox' => true, 'font' => 'sans', 'size' => 36, 'weight' => 600,
        'color' => '#ffffff', 'opacity' => 100, 'position' => 'bottom-center',
        'align' => 'center', 'outline' => false, 'outline_color' => '#111111',
        'outline_width' => 1, 'shadow' => true, 'shadow_color' => '#000000',
        'shadow_blur' => 9, 'shadow_strength' => 55,
    ];
    $rows = [
        ['identity' => 'physical-bright', 'id' => 301, 'kind' => 'gallery', 'src' => $bright,
            'description' => 'Frozen lake below snow-covered mountains, photographed from the International Space Station.', 'config' => $base],
        ['identity' => 'physical-dark', 'id' => 302, 'kind' => 'gallery', 'src' => $dark,
            'description' => 'The Alps illuminated at night, photographed from orbit.', 'config' => array_replace($base, ['font' => 'serif', 'outline' => true])],
        ['identity' => 'smart-photo', 'id' => 401, 'kind' => 'smart', 'src' => $dark,
            'description' => 'Alps illuminated at night, viewed from orbit.', 'config' => array_replace($base, ['font' => 'serif', 'outline' => true])],
        ['identity' => 'disabled-photo', 'id' => 501, 'kind' => 'gallery', 'src' => $bright,
            'description' => 'This description is intentionally hidden.', 'config' => array_replace($base, ['slideshow' => false, 'fullscreen' => false, 'lightbox' => false])],
        ['identity' => 'empty-photo', 'id' => 502, 'kind' => 'gallery', 'src' => $dark,
            'description' => " \n  ", 'config' => $base],
        ['identity' => 'markup-description', 'id' => 503, 'kind' => 'gallery', 'src' => $bright,
            'description' => '<img src=x onerror=alert(1)> & description', 'config' => $base],
        ['identity' => 'fullscreen-only-photo', 'id' => 504, 'kind' => 'gallery', 'src' => $dark,
            'description' => 'The Alps in manual fullscreen.',
            'config' => \Gallery\Services\description_overlay_resolve(
                ['description_overlay' => array_replace($base, ['fullscreen' => false])],
                ['version' => 1, 'fields' => [
                    'slideshow' => false, 'fullscreen' => true, 'lightbox' => false,
                ]],
            )['config']],
    ];
    $defaults = \Gallery\Services\description_overlay_public_defaults(['description_overlay' => $base]);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <?php foreach (\Gallery\Controllers\shared_layout_public_stylesheet_files() as $asset): ?>
    <link rel="stylesheet" href="/public/<?= \Gallery\Core\e($asset) ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="/public/assets/styles/mobile-gallery.css">
    </head><body class="public-page"><pre id="results">RUNNING</pre><div data-lightbox-config <?= \Gallery\Views\view_lightbox_context_data_attributes(['description_overlay_defaults' => $defaults]) ?> data-lightbox-total="<?= count($rows) ?>" data-lightbox-window-size="12"></div><main id="cards">
    <?php foreach ($rows as $index => $row):
        $attributes = \Gallery\Views\view_lightbox_image_data_attributes([
            'image_id' => $row['id'], 'gallery_id' => 77,
            'source_attribute' => $row['kind'] === 'smart' ? ' data-smart-image="1"' : '',
            'lightbox_index' => $index, 'media_url' => $row['src'],
            'preview_url' => $row['src'], 'page_url' => '/fixture-photo/' . $row['id'],
            'gallery_url' => '/fixture-gallery', 'title' => 'Fixture photo ' . $row['id'],
            'description' => $row['description'],
            'description_overlay_override' => \Gallery\Services\description_overlay_public_overrides(
                $defaults,
                ['version' => 1, 'fields' => array_diff_assoc($row['config'], $base)],
            ),
            'image_width' => 960,
            'image_height' => in_array($row['identity'], ['physical-bright', 'disabled-photo', 'markup-description'], true) ? 539 : 630,
        ]);
        ?><a href="/fixture-photo/<?= (int) $row['id'] ?>" data-lightbox-image data-fixture-identity="<?= \Gallery\Core\e($row['identity']) ?>" <?= $attributes ?>>Photo <?= (int) $row['id'] ?></a>
    <?php endforeach; ?></main>
    <?php \Gallery\Views\view_render_lightbox(['slideshow_allowed' => true, 'presentation' => ['autoplay' => false, 'music' => false]]); ?>
    <script type="module">
    import {setupGalleryLightbox, teardownGalleryLightbox} from '/public/assets/gallery-modules/lightbox.js?v=20261228-fullscreen-neighbor-preload-v2';
    window.__overlayErrors = [];
    window.addEventListener('error', event => window.__overlayErrors.push(String(event.message || event.target?.currentSrc || 'unknown error').slice(0, 140)));
    window.addEventListener('unhandledrejection', event => window.__overlayErrors.push(String(event.reason).slice(0, 140)));
    document.addEventListener('error', event => {
        if (event.target instanceof HTMLImageElement) window.__overlayErrors.push('image error: ' + String(event.target.currentSrc || '').slice(0, 140));
    }, true);
    window.fixtureTeardown = teardownGalleryLightbox;
    setupGalleryLightbox();
    window.__overlayViewerReady = true;
    </script></body></html><?php
}
