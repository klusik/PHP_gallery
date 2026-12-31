<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/photo_description_editing_render_fixture.php
 * Module Type: Browser Render Fixture
 * Purpose: Render the production full photo editor and authorized lightbox edit controls.
 * Responsibilities: Supply stable physical and Smart Gallery image identities to production views.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Escape fixture values through the same HTML boundary used by views.
     * @param string $value Prepared text or attribute value.
     * @return string HTML-safe text.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Return a deterministic English label for the isolated render.
     * @param string $key Translation identity.
     * @param string $fallback Safe fixture label.
     * @param array<string,string|int> $parameters Optional interpolation data.
     * @return string Fixture label.
     */
    function t(string $key, string $fallback = '', array $parameters = []): string
    {
        return $fallback === '' ? $key : $fallback;
    }

    /** Open the isolated document with production Admin and viewer styles.
     * @param string|null $title Page heading or null for the fixture default.
     * @return void Emits the document head and opening body.
     */
    function render_header(?string $title = null): void
    {
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Photo description editing</title>';
        $stylesheets = \Gallery\Controllers\shared_layout_stylesheet_files_for_context(
            'admin-page',
            ['id' => 1],
            false,
        );
        $stylesheets[] = 'assets/styles/mobile-gallery.css';
        foreach ($stylesheets as $stylesheet) {
            echo '<link rel="stylesheet" href="/public/'
                . e($stylesheet) . '">';
        }
        echo '</head><body class="admin-page">'
            . '<main class="admin-main"><pre id="results" hidden>RUNNING</pre>';
    }

    /** Close the production-view fixture after appending the public gallery.
     * @return void Emits the image cards, lightbox shell and closing document.
     */
    function render_footer(): void
    {
        ob_start();
        \Gallery\Views\view_render_admin_gallery_editor_tabs([], '', 77);
        $gallerySaveReference = (string) ob_get_clean();
        echo '<div hidden data-shared-gallery-save-reference>'
            . $gallerySaveReference . '</div>';
        \Gallery\Views\photo_description_editing_render_cards();
        \Gallery\Views\view_render_lightbox([
            'description_edit_enabled' => true,
            'description_edit_csrf' => 'fixture-csrf-token',
            'slideshow_allowed' => true,
            'presentation' => ['autoplay' => false, 'music' => false],
        ]);
        echo '</main><script type="module">
            import {setupGalleryLightbox} from "/public/assets/gallery-modules/lightbox.js?v=20261231-fullscreen-transfer-priority";
            import {lightboxImageSource} from "/public/assets/gallery-modules/lightbox-resource-lifecycle.js?v=20261231-fullscreen-transfer-priority";
            import {setupAdminGallerySidePanel} from "/public/assets/gallery-modules/admin-side-panel.js?v=20261231-fullscreen-transfer-priority";
            window.adminI18n = {};
            window.__photoDescriptionErrors = [];
            window.addEventListener("error", event => window.__photoDescriptionErrors.push(String(event.message || "unknown").slice(0, 180)));
            window.addEventListener("unhandledrejection", event => window.__photoDescriptionErrors.push(String(event.reason || "unknown").slice(0, 180)));
            setupGalleryLightbox();
            setupAdminGallerySidePanel();
            window.__photoDescriptionImageSource = lightboxImageSource;
            window.__photoDescriptionReady = true;
        </script></body></html>';
    }
}

namespace Gallery\Services {
    /** Return the shared fixture label without loading translation catalogs.
     * @param string $key Translation identity.
     * @param string $fallback Safe fixture label.
     * @param array<string,string|int> $parameters Optional interpolation data.
     * @return string Fixture label.
     */
    function t(string $key, string $fallback = '', array $parameters = []): string
    {
        return $fallback === '' ? $key : $fallback;
    }
}

namespace Gallery\Views {
    use function Gallery\Core\e;

    /** Render no localization controls for this focused single-language editor.
     * @param string $entityType Expected production entity type.
     * @param array<string,mixed> $entity Prepared image fields.
     * @param array<string,mixed> $viewModel Prepared localization fields.
     * @return void This fixture contains no localized alternatives.
     */
    function view_render_content_localization_fields(
        string $entityType,
        array $entity,
        array $viewModel,
    ): void {
    }

    /** Compute the exact current revision token used by the description editor.
     * @param int $imageId Stable physical image identity.
     * @param string $description Exact source description.
     * @return string SHA-256 token expected by the fixture response owner.
     */
    function photo_description_revision(int $imageId, string $description): string
    {
        return hash(
            'sha256',
            "image-description-v1\0" . $imageId . "\0S" . $description,
        );
    }

    /** Render fixture image cards with real production lightbox attributes.
     * @return void Emits three physical/Smart Gallery cards and a lightbox config.
     */
    function photo_description_editing_render_cards(): void
    {
        $brightBytes = file_get_contents(
            dirname(__DIR__) . '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg',
        );
        $darkBytes = file_get_contents(
            dirname(__DIR__) . '/fixtures/description-overlay-photos/nasa-alps-night.jpg',
        );
        if ($brightBytes === false || $darkBytes === false) {
            throw new \RuntimeException('Photo description browser fixture image is missing.');
        }
        $bright = 'data:image/jpeg;base64,' . base64_encode($brightBytes);
        $dark = 'data:image/jpeg;base64,' . base64_encode($darkBytes);
        $rows = [
            ['id' => 301, 'title' => 'Frozen lake', 'description' => 'A frozen lake. <b>literal</b>', 'src' => $bright, 'smart' => false],
            ['id' => 302, 'title' => 'Alpine night', 'description' => 'The Alps at night.', 'src' => $dark, 'smart' => false],
            [
                'id' => 401,
                'title' => 'Smart result',
                'description' => 'Smart Gallery source description.',
                'src' => $bright,
                'media_url' => '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg?photo=401-full',
                'preview_url' => '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg?photo=401-preview',
                'smart' => true,
            ],
            ['id' => 402, 'title' => 'Blank caption', 'description' => '', 'src' => $dark, 'smart' => false],
        ];
        echo '<main data-public-gallery-index data-public-root-smart-gallery-count="1"><div data-smart-gallery-attachment-group="top"><article data-smart-gallery-id="909"></article></div><section aria-label="Fixture gallery" data-fixture-gallery>';
        foreach ($rows as $index => $row) {
            if ($row['smart']) {
                echo '<section data-smart-gallery-query data-smart-gallery-id="909"><div data-smart-gallery-results data-gallery-image-list data-smart-gallery-id="909" class="gallery-grid">';
            } elseif ($index === 0 || $rows[$index - 1]['smart']) {
                echo '<div class="gallery-grid" data-gallery-image-list>';
            }
            $attributes = view_lightbox_image_data_attributes([
                'image_id' => $row['id'],
                'gallery_id' => 77,
                'source_attribute' => $row['smart'] ? ' data-smart-image="1"' : '',
                'lightbox_index' => $index,
                'media_url' => $row['media_url'] ?? $row['src'],
                'preview_url' => $row['preview_url'] ?? $row['src'],
                'page_url' => '/photo/' . $row['id'],
                'gallery_url' => '/smart-gallery/result?filter=starred',
                'title' => $row['title'],
                'description' => $row['description'],
                'description_edit_enabled' => true,
                'source_description' => $row['description'],
                'description_revision' => photo_description_revision($row['id'], $row['description']),
                'description_source' => 'source',
                'description_edit_url' => '/photo-description',
                'image_width' => 960,
                'image_height' => 630,
            ]);
            echo '<a class="image-card" data-image-id="' . $row['id'] . '" href="/photo/' . $row['id'] . '" data-lightbox-image'
                . ' data-fixture-photo-id="' . $row['id'] . '" ' . $attributes
                . '><img src="' . e($row['src']) . '" alt="">'
                . e($row['title']) . '</a>';
            if ($row['smart'] || ($index + 1 < count($rows) && $rows[$index + 1]['smart'])) {
                echo '</div>';
                if ($row['smart']) {
                    echo '</section>';
                }
            }
        }
        echo '</section></main><div data-lightbox-config data-lightbox-total="'
            . count($rows) . '" data-lightbox-window-size="12"'
            . view_lightbox_context_data_attributes([
                'description_overlay_defaults' => [
                    'lightbox' => true, 'fullscreen' => true,
                    'slideshow' => true, 'size' => 28,
                ],
            ]) . '></div>';
    }
}

namespace {
    require_once dirname(__DIR__, 2) . '/app/controllers/shared_layout.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_ui.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_chrome.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_gallery_edit_tabs.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_public_inline.php';
    require_once dirname(__DIR__, 2) . '/app/views/public_gallery_lightbox.php';

    \Gallery\Views\view_render_admin_edit_image([
        'image' => [
            'id' => 301,
            'gallery_id' => 77,
            'title' => 'Frozen lake',
            'description' => 'A frozen lake. <b>literal</b>',
            'visibility' => 'public',
            'sort_order' => 10,
        ],
        'thumbnail_url' => '/fixtures/description-overlay-photos/nasa-frozen-lake.jpg',
        'csrf_html' => '<input type="hidden" name="csrf_token" value="fixture-csrf-token">',
        'description_revision' => \Gallery\Views\photo_description_revision(
            301,
            'A frozen lake. <b>literal</b>',
        ),
        'tag_names' => 'ice, mountains',
        'tag_suggestions' => ['ice', 'mountains'],
        'form_model' => [],
    ]);
}
