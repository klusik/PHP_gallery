<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/gallery_backgrounds.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for gallery data, media, settings, or maintenance workflows.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
 *   - Stage and revision-check pending Theme background replacements without publishing them early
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
 *   2026-10-09
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use function Gallery\Core\url_for;
use function Gallery\Models\gallery_model_background_source_column_exists;

/**
 * Gallery and theme background service helpers.
 *
 * This module owns background-source resolution and the uploaded global theme
 * background storage path. It intentionally does not modify theme colors,
 * custom CSS, favicon settings, or the Admin -> Theme rendering controller.
 *
 * Path note: this file lives in app/services/, one level deeper than the old
 * app/services.php location. Any project-root path must use dirname(__DIR__, 2)
 * so stored values such as cache/theme-background/background.jpg still resolve
 * to the existing root cache folder.
 */

require_once __DIR__ . '/gallery_backgrounds/visual_css_save.php';

/**
 * Return true when the gallery background source column is available.
 *
 * @return bool True when the condition matches.
 */
function gallery_background_source_schema_ready(): bool
{
    // Reuse the canonical request snapshot and its migration invalidation.
    return schema_inspection_is_available(schema_inspection_column(
        'galleries',
        'background_source',
    ));
}

/**
 * Return the theme fallback background source, if configured.
 *
 * @return ?string Text result for the caller.
 */
function theme_background_source(): ?string
{
    // $value stores an intermediate value used by the surrounding gallery workflow.
    $value = trim((string) app_setting('theme_background_source', ''));
    return in_array($value, ['upload', 'existing', 'collage'], true)
        ? $value
        : null;
}

/**
 * Return the gallery override background source, if configured.
 *
 * @param array<string,mixed> $gallery Gallery row; the background_source field selects a supported override.
 * @return ?string The supported source ('upload', 'existing', or 'collage'), or null when unset or invalid.
 */
function gallery_background_source(array $gallery): ?string
{
    // $value stores an intermediate value used by the surrounding gallery workflow.
    $value = trim((string) ($gallery['background_source'] ?? ''));
    return in_array($value, ['upload', 'existing', 'collage'], true)
        ? $value
        : null;
}

/**
 * Resolve the effective background source for a gallery.
 *
 * @param array{background_source?:string|null} $gallery Gallery override source field.
 * @return string Effective gallery override or theme source (`upload`, `existing`, `collage`), or an empty string.
 */
function resolved_gallery_background_source(array $gallery): string
{
    return (
        gallery_background_source($gallery)
            ?? theme_background_source()
            ?? ''
    );
}

/**
 * Return the public background asset URL for a gallery, if one can be resolved.
 *
 * @param array{id?:int|string,background_source?:string|null,folder_path?:string,title?:string} $gallery Gallery identity and cover/background fields used to resolve the public asset.
 * @param bool $publicOnly Public only value.
 * @return string Text result for the caller.
 */
function gallery_background_asset_url(array $gallery, bool $publicOnly): string
{
    // $source stores an intermediate value used by the surrounding gallery workflow.
    $source = resolved_gallery_background_source($gallery);
    if ($source === '') {
        return '';
    }
    if ($source === 'upload') {
        return gallery_cover_asset_url($gallery, $publicOnly);
    }
    if ($source === 'existing') {
        // $image stores an intermediate value used by the surrounding gallery workflow.
        $image = gallery_cover_image((int) $gallery['id'], $publicOnly);
        return $image
            ? public_render_profile_with_thumbnail_purpose('gallery background existing 800', static fn(): string => thumbnail_url(
                $image,
                800,
            )) : '';
    }
    if ($source === 'collage') {
        // $collage stores an intermediate value used by the surrounding gallery workflow.
        $collage = gallery_cover_collage_images(
            (int) $gallery['id'],
            $publicOnly,
            1,
        );
        return $collage
            ? public_render_profile_with_thumbnail_purpose('gallery background collage 800', static fn(): string => thumbnail_url(
                $collage[0],
                800,
            )) : '';
    }
    return '';
}

/**
 * Return the stored global theme background file path, if present.
 *
 * @return ?string Text result for the caller.
 */
function theme_background_path(): ?string
{
    return theme_background_existing_path((string) app_setting(
        'theme_background_path',
        '',
    ));
}

/**
 * Return the stored original global theme background file path, if present.
 *
 * @return ?string Text result for the caller.
 */
function theme_background_original_path(): ?string
{
    return theme_background_existing_path((string) app_setting(
        'theme_background_original_path',
        '',
    ));
}

/**
 * Return the stored optimized global theme background file path, if present.
 *
 * @return ?string Text result for the caller.
 */
function theme_background_optimized_path(): ?string
{
    return theme_background_existing_path((string) app_setting(
        'theme_background_optimized_path',
        '',
    ));
}

/**
 * Remove only the owned optimized background, preserving the original upload.
 * @return void Clears the derivative setting after verified removal or absence.
 * @throws \RuntimeException When stored identity escapes the owned directory or removal fails.
 */
function theme_background_delete_optimized(): void
{
    $relative = theme_background_optimized_path();
    // An existing file deliberately placed outside owned storage must be refused,
    // not silently forgotten simply because the read-only asset resolver hides it.
    $configured = trim((string) app_setting(
        'theme_background_optimized_path',
        '',
    ));
    if (
        $relative === null
        && $configured !== ''
        && file_exists(dirname(__DIR__, 2) . '/' . ltrim($configured, '/'))
    ) {
        throw new \RuntimeException(
            'The optimized background identity could not be verified.',
        );
    }
    if ($relative !== null) {
        $path = dirname(__DIR__, 2) . '/' . ltrim($relative, '/');
        $resolved = realpath($path);
        $storage = realpath(dirname(__DIR__, 2) . '/cache/theme-background');
        $original = theme_background_original_path();
        $originalPath = $original !== null
            ? realpath(dirname(__DIR__, 2) . '/' . ltrim($original, '/'))
            : false;
        if (
            is_link($path)
            || $resolved === false
            || $storage === false
            || dirname($resolved) !== $storage
            || $resolved === $originalPath
        ) {
            throw new \RuntimeException(
                'The optimized background identity could not be verified.',
            );
        }
        if (!unlink($path)) {
            throw new \RuntimeException(
                'The optimized background could not be removed.',
            );
        }
    }
    set_app_setting('theme_background_optimized_path', '');
}

/**
 * Resolve a saved theme background path only when the file still exists.
 *
 * @param string $path Filesystem path.
 * @return ?string Text result for the caller.
 */
function theme_background_existing_path(string $path): ?string
{
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = trim($path);
    if ($path === '') {
        return null;
    }
    // Compare canonical paths without relying on unrelated Core runtime imports.
    // Theme background uploads always use flat filenames in this owned directory.
    $storage = realpath(dirname(__DIR__, 2) . '/cache/theme-background');
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($path, '/');
    $resolved = realpath($absolute);
    return $storage !== false
    && $resolved !== false
    && dirname($resolved) === $storage
    && is_file($absolute)
        ? $path
        : null;
}

/**
 * Return the preferred public theme background path.
 *
 * @return ?string Text result for the caller.
 */
function theme_background_served_path(): ?string
{
    return theme_background_optimized_path() ?? theme_background_path();
}

/**
 * Return the public URL for the stored global theme background.
 *
 * @return string Text result for the caller.
 */
function theme_background_asset_url(): string
{
    // $servedPath stores whether an optimized or original background can be streamed.
    $servedPath = theme_background_served_path();
    if ($servedPath === null) {
        return '';
    }
    // $version stores a lightweight cache-busting value so replacing the background updates browsers quickly.
    $version = theme_background_served_version($servedPath);
    return (
        url_for('theme_background_asset')
            . ($version !== '' ? '&v=' . rawurlencode($version) : '')
    );
}

/**
 * Return an opaque cache key that distinguishes immutable background filenames.
 *
 * @param string $relativePath Relative path filesystem path.
 * @return string File timestamp plus a short digest of its basename, or an empty string when absent.
 */
function theme_background_served_version(string $relativePath): string
{
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($relativePath, '/');
    if (!is_file($absolute)) {
        return '';
    }
    // Unique staged filenames must produce distinct immutable URLs even when two uploads share one-second filemtime resolution.
    return (
        (string) filemtime($absolute)
            . '-'
            . substr(hash('sha256', basename($relativePath)), 0, 12)
    );
}

/**
 * Normalize the maximum side used for optimized theme backgrounds.
 *
 * @param scalar|array<array-key,mixed>|Stringable|resource|null $value Requested maximum side cast to int before policy clamping.
 * @return int Effective longest side in pixels, clamped to 1024–3840; nonpositive values use 1920.
 */
function theme_background_optimized_max_side_value(mixed $value): int
{
    // $size stores the requested longest side in pixels before clamping.
    $size = (int) $value;
    if ($size <= 0) {
        return 1920;
    }
    return max(1024, min(3840, $size));
}

/**
 * Return true when the installed PHP runtime can create optimized WebP backgrounds.
 *
 * @return bool True when the condition matches.
 */
function theme_background_webp_generation_available(): bool
{
    return (
        extension_loaded('gd')
            && function_exists('imagewebp')
            && function_exists('imagecreatefromstring')
    );
}

/**
 * Return the storage directory for the global theme background asset.
 *
 * @return string Text result for the caller.
 */
function theme_background_storage_dir(): string
{
    // $dir stores an intermediate value used by the surrounding gallery workflow.
    $dir = dirname(__DIR__, 2) . '/cache/theme-background';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

/**
 * Store one uploaded global theme background image in private cache storage.
 *
 * @param array{name?:string,tmp_name?:string} $file Verified PHP upload descriptor.
 * @param ?int $maxSide Maximum side length for the optional WebP derivative.
 * @return string Gallery-relative path of the successfully installed original image.
 */
function store_uploaded_theme_background(
    array $file,
    ?int $maxSide = null,
): string {
    // $extension stores an intermediate value used by the surrounding gallery workflow.
    $extension = strtolower(pathinfo(
        (string) ($file['name'] ?? 'background.jpg'),
        PATHINFO_EXTENSION,
    ));
    // $safeExtension stores an intermediate value used by the surrounding gallery workflow.
    $safeExtension = in_array(
        $extension,
        ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        true,
    )
        ? $extension
        : 'jpg';
    // $filename stores an intermediate value used by the surrounding gallery workflow.
    $filename = 'background-original.' . $safeExtension;
    // Keep the previous background and optimized derivative intact until the
    // replacement upload has reached a unique staging file and been installed.
    $storageDir = theme_background_storage_dir();
    $target = $storageDir . DIRECTORY_SEPARATOR . $filename;
    $stage =
        $storageDir
        . DIRECTORY_SEPARATOR
        . '.background-upload-'
        . bin2hex(random_bytes(12))
        . '.'
        . $safeExtension;
    if (!move_uploaded_file((string) ($file['tmp_name'] ?? ''), $stage)) {
        @unlink($stage);
        throw new RuntimeException(t(
            'theme.background.error_store_failed',
            'Could not store theme background image.',
        ));
    }
    try {
        if (!@rename($stage, $target)) {
            throw new RuntimeException(t(
                'theme.background.error_store_failed',
                'Could not store theme background image.',
            ));
        }
    } finally {
        if (is_file($stage)) {
            @unlink($stage);
        }
    }
    // Remove obsolete originals and derivatives only after the new original exists.
    theme_background_clear_stored_files($target);
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = 'cache/theme-background/' . $filename;
    set_app_setting('theme_background_path', $relative);
    set_app_setting('theme_background_original_path', $relative);
    set_app_setting(
        'theme_background_optimized_max_side',
        (string) theme_background_optimized_max_side_value($maxSide),
    );
    theme_background_generate_optimized(
        $target,
        theme_background_optimized_max_side_value($maxSide),
    );
    return $relative;
}

/**
 * Remove old global theme background derivatives before storing a replacement.
 *
 * @param ?string $keepPath Keep path filesystem path.
 * @return void Removes matching stored background files.
 */
function theme_background_clear_stored_files(?string $keepPath = null): void
{
    foreach (glob(
        theme_background_storage_dir() . DIRECTORY_SEPARATOR . 'background*.*',
    ) ?: [] as $oldFile) {
        if (
            is_file($oldFile)
            && (
                $keepPath === null
                || $oldFile !== $keepPath
            )
        ) {
            @unlink($oldFile);
        }
    }
    set_app_setting('theme_background_optimized_path', '');
}

/**
 * Rebuild the optimized WebP global theme background from the saved original.
 *
 * @param ?int $maxSide Max side value.
 * @return bool True when the condition matches.
 */
function theme_background_regenerate_optimized(?int $maxSide = null): bool
{
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = theme_background_original_path() ?? theme_background_path();
    if ($relative === null) {
        set_app_setting('theme_background_optimized_path', '');
        return false;
    }
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($relative, '/');
    return theme_background_generate_optimized(
        $absolute,
        theme_background_optimized_max_side_value($maxSide),
    );
}

/**
 * Generate a resized WebP derivative for the global theme background.
 *
 * @param string $sourcePath Source filesystem path.
 * @param int $maxSide Maximum output side length in pixels.
 * @return bool True when the derivative was installed and its setting updated; false when optimization is unavailable.
 */
function theme_background_generate_optimized(
    string $sourcePath,
    int $maxSide,
): bool {
    if (
        !theme_background_webp_generation_available()
        || !is_file($sourcePath)
    ) {
        set_app_setting('theme_background_optimized_path', '');
        return false;
    }
    $targetPath =
        theme_background_storage_dir()
        . DIRECTORY_SEPARATOR
        . 'background-optimized.webp';
    if (!theme_background_write_optimized_derivative(
        $sourcePath,
        $maxSide,
        $targetPath,
    )) {
        set_app_setting('theme_background_optimized_path', '');
        return false;
    }
    set_app_setting(
        'theme_background_optimized_path',
        'cache/theme-background/background-optimized.webp',
    );
    return true;
}
