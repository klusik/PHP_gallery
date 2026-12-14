<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/gallery_download_dialog_render_fixture.php
 * Module Type: Test Fixture
 * Purpose: Render the production public gallery download dialog in isolation.
 * Responsibilities: Supply only presentation dependencies required by its renderer.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Escape renderer output as HTML text or an attribute value.
     * @param string|null $value Untrusted presentation value.
     * @return string UTF-8 escaped HTML.
     */
    function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

namespace Gallery\Services {
    /** Resolve the renderer's labels to its provided English fallback.
     * @param string $key Existing translation key.
     * @param string|array|null $fallback English fixture copy or replacement map.
     * @param array<string,scalar|null> $parameters Interpolation parameters.
     * @return string Deterministic English fixture label.
     */
    function t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        $catalog = $GLOBALS['galleryDownloadFixtureEnglishCatalog'] ?? [];
        $text = is_string($catalog[$key] ?? null)
            ? $catalog[$key]
            : (is_string($fallback) ? $fallback : $key);
        $values = is_array($fallback) ? $fallback : $parameters;
        foreach ($values as $name => $value) {
            if (is_scalar($value)) {
                $text = str_replace('{' . $name . '}', (string) $value, $text);
            }
        }
        return $text;
    }
}

namespace {
    $GLOBALS['galleryDownloadFixtureEnglishCatalog'] = require
        dirname(__DIR__, 2) . '/app/lang/en.php';
    require_once dirname(__DIR__, 2) . '/app/views/admin_ui.php';
    require_once dirname(__DIR__, 2) . '/app/views/public_gallery_lightbox.php';
    require_once dirname(__DIR__, 2) . '/app/views/public_gallery_pages.php';
    require_once dirname(__DIR__, 2) . '/app/controllers/shared_layout.php';
    echo json_encode([
        'stylesheets' => Gallery\Controllers\shared_layout_public_stylesheet_files(),
        'dialog' => (static function (): string {
            ob_start();
            Gallery\Views\view_render_gallery_download_dialog();
            return (string) ob_get_clean();
        })(),
    ], JSON_THROW_ON_ERROR);
}
