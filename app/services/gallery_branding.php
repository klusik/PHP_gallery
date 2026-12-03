<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/gallery_branding.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for gallery data, media, settings, or maintenance workflows.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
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
 *   2026-05-07
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\admin_anonymous_preview_active;

require_once __DIR__ . '/gallery_edit_concurrency.php';

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use function Gallery\Core\normalize_relative_path;
use function Gallery\Core\now_sql;
use function Gallery\Core\path_inside;
use function Gallery\Core\url_for;
use function Gallery\Models\gallery_model_update_fields;

/**
 * Gallery branding asset helpers.
 *
 * The feature stores optional banner, logo, and separator images next to the
 * gallery folder and persists only relative paths in the database and sidecar.
 * Banner replaces the visible text title, logo remains supplementary, and the
 * separator renders below the public gallery title area.
 */

/**
 * Return the supported gallery branding asset definitions.
 *
 * @return array{banner:array{column:'banner_image_path',filename:'banner',label:string,description:string},logo:array{column:'logo_image_path',filename:'logo',label:string,description:string},separator:array{column:'separator_image_path',filename:'separator',label:string,description:string}} Localized definitions for the three per-gallery branding assets.
 */
function gallery_branding_asset_types(): array
{
    return [
        'banner' => [
            'column' => 'banner_image_path',
            'filename' => 'banner',
            'label' => t('gallery.branding.banner.label'),
            'description' => t('gallery.branding.banner.description'),
        ],
        'logo' => [
            'column' => 'logo_image_path',
            'filename' => 'logo',
            'label' => t('gallery.branding.logo.label'),
            'description' => t('gallery.branding.logo.description'),
        ],
        'separator' => [
            'column' => 'separator_image_path',
            'filename' => 'separator',
            'label' => t('gallery.branding.separator.label'),
            'description' => t('gallery.branding.separator.description'),
        ],
    ];
}

/**
 * Normalize and validate a gallery branding asset kind.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function gallery_branding_asset_kind(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = strtolower(trim($kind));
    if (!array_key_exists($kind, gallery_branding_asset_types())) {
        throw new InvalidArgumentException(t(
            'gallery.branding.error_unknown_type',
        ));
    }
    return $kind;
}

/**
 * Return the database column name for one branding asset kind.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function gallery_branding_asset_column(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = gallery_branding_asset_kind($kind);
    // $types stores an intermediate value used by the surrounding gallery workflow.
    $types = gallery_branding_asset_types();
    return (string) $types[$kind]['column'];
}

/**
 * Return the storage filename stem for one branding asset kind.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function gallery_branding_asset_filename_stem(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = gallery_branding_asset_kind($kind);
    // $types stores an intermediate value used by the surrounding gallery workflow.
    $types = gallery_branding_asset_types();
    return (string) $types[$kind]['filename'];
}

/**
 * Return the largest accepted upload size for gallery branding assets.
 *
 * @return int Integer result for the caller.
 */
function gallery_branding_uploaded_asset_max_bytes(): int
{
    return 8 * 1024 * 1024;
}

/**
 * Return true when the MIME type is a browser-safe gallery branding image.
 *
 * @param string $mime Mime value.
 * @return ?string Text result for the caller.
 */
function gallery_branding_mime_extension(string $mime): ?string
{
    return match (strtolower(trim($mime))) {
        'image/jpeg', 'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => null,
    };
}

/**
 * Return true when the submitted filename has a browser-safe image extension.
 *
 * @param string $filename Filename value.
 * @return bool True when the condition matches.
 */
function gallery_branding_upload_extension_allowed(string $filename): bool
{
    return in_array(
        strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
        ['jpg', 'jpeg', 'png', 'gif', 'webp'],
        true,
    );
}

/**
 * Return true when all gallery branding columns are available.
 *
 * @return bool True when the condition matches.
 */
function gallery_branding_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        // $ready stores an intermediate value used by the surrounding gallery workflow.
        $ready =
            db_column_exists('galleries', 'banner_image_path')
            && db_column_exists('galleries', 'logo_image_path')
            && db_column_exists('galleries', 'separator_image_path');
    } catch (Throwable) {
        // $ready stores an intermediate value used by the surrounding gallery workflow.
        $ready = false;
    }
    return $ready;
}

/**
 * Return the stored relative path for one branding asset, if configured.
 *
 * @param array{banner_image_path?:string|null,logo_image_path?:string|null,separator_image_path?:string|null} $gallery Configured relative paths keyed by supported branding kind.
 * @param string $kind Kind value.
 * @return ?string Text result for the caller.
 */
function gallery_branding_asset_path(array $gallery, string $kind): ?string
{
    // $column stores an intermediate value used by the surrounding gallery workflow.
    $column = gallery_branding_asset_column($kind);
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = trim((string) ($gallery[$column] ?? ''));
    if ($path === '') {
        return null;
    }
    try {
        // $normalized stores an intermediate value used by the surrounding gallery workflow.
        $normalized = normalize_relative_path($path);
    } catch (Throwable) {
        return null;
    }
    return $normalized !== '' ? $normalized : null;
}

/**
 * Return every configured gallery branding asset path keyed by asset kind.
 *
 * @param array{banner_image_path?:string|null,logo_image_path?:string|null,separator_image_path?:string|null} $gallery Persisted gallery branding paths.
 * @return array{banner:?string,logo:?string,separator:?string} Normalized configured relative paths keyed by supported asset kind; absent or invalid paths are null.
 */
function gallery_branding_asset_paths(array $gallery): array
{
    // $paths stores an intermediate value used by the surrounding gallery workflow.
    $paths = [];
    foreach (array_keys(gallery_branding_asset_types()) as $kind) {
        $paths[$kind] = gallery_branding_asset_path($gallery, $kind);
    }
    return $paths;
}

/**
 * Update one gallery branding asset path in the database.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $kind Kind value.
 * @param ?string $relativePath Relative path filesystem path.
 * @return void Stores the normalized relative path, or clears it when null or blank; does nothing when branding columns are unavailable.
 */
function set_gallery_branding_asset_path(
    int $galleryId,
    string $kind,
    ?string $relativePath,
): void {
    if (!gallery_branding_schema_ready()) {
        return;
    }
    // $column stores an intermediate value used by the surrounding gallery workflow.
    $column = gallery_branding_asset_column($kind);
    // $value stores an intermediate value used by the surrounding gallery workflow.
    $value =
        $relativePath !== null && trim($relativePath) !== ''
            ? normalize_relative_path($relativePath)
            : null;
    gallery_model_update_fields($galleryId, [$column => $value], now_sql());
}

/**
 * Return the public route for one configured gallery branding asset after audience-specific access checks.
 *
 * @param array{id:int|string,folder_path:string,visibility?:string|null,access_listing?:string|null,access_mode?:string|null,parent_id?:int|string|null,nsfw_enabled?:int|string|null,banner_image_path?:string|null,logo_image_path?:string|null,separator_image_path?:string|null} $gallery Gallery identity, path, inherited visibility/access/NSFW policy, and optional branding paths.
 * @param string $kind Kind value.
 * @param bool $publicOnly Public only value.
 * @return string Authorized asset URL, or an empty string when public visitor access is unavailable.
 */
function gallery_branding_asset_url(
    array $gallery,
    string $kind,
    bool $publicOnly,
): string {
    if ($publicOnly) {
        $anonymousPreview = admin_anonymous_preview_active();
        $galleryVisitorAllowed = $anonymousPreview
            ? visitor_can_access_gallery_without_admin_bypass($gallery)
            : visitor_can_access_gallery($gallery);
        $nsfwVisitorAllowed = $anonymousPreview
            ? visitor_can_access_nsfw_content_without_admin_bypass()
            : visitor_can_access_nsfw_content();
        if (
            gallery_access_requirement($gallery) !== null
            && !$galleryVisitorAllowed
        ) {
            return '';
        }
        if (
            gallery_nsfw_requirement($gallery) !== null
            && !$nsfwVisitorAllowed
        ) {
            return '';
        }
    }
    if (gallery_branding_asset_abs_path($gallery, $kind) === null) {
        return '';
    }
    return url_for('gallery_branding_asset', [
        'id' => (int) $gallery['id'],
        'kind' => gallery_branding_asset_kind($kind),
    ]);
}

/**
 * Return the absolute path for one stored branding asset, if it is safe and present.
 *
 * @param array{banner_image_path?:string|null,logo_image_path?:string|null,separator_image_path?:string|null,folder_path?:string} $gallery Gallery row fields used to find the configured branding asset.
 * @param string $kind Kind value.
 * @return ?string Text result for the caller.
 */
function gallery_branding_asset_abs_path(array $gallery, string $kind): ?string
{
    // $relativePath stores an intermediate value used by the surrounding gallery workflow.
    $relativePath = gallery_branding_asset_path($gallery, $kind);
    if ($relativePath === null) {
        return null;
    }
    // $galleryRoot stores an intermediate value used by the surrounding gallery workflow.
    $galleryRoot = gallery_abs_path((string) $gallery['folder_path']);
    // $absolutePath stores an intermediate value used by the surrounding gallery workflow.
    $absolutePath =
        $galleryRoot
        . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_file($absolutePath) || !path_inside($galleryRoot, $absolutePath)) {
        return null;
    }
    return $absolutePath;
}

/**
 * Delete one stored gallery branding asset and clear its database field.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $kind Kind value.
 * @return void
 */
function delete_gallery_branding_asset(int $galleryId, string $kind): void
{
    $writerLock = gallery_edit_writer_begin();
    try {
        delete_gallery_branding_asset_owned($galleryId, $kind);
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Remove a gallery branding asset and clear its stored reference.
 *
 * Internal implementation: enter through delete_gallery_branding_asset() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $kind Supported gallery branding kind.
 * @return void
 * @author Rudolf Klusal
 */
function delete_gallery_branding_asset_owned(int $galleryId, string $kind): void
{
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery($galleryId, true);
    if (!$gallery) {
        return;
    }
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = gallery_branding_asset_abs_path($gallery, $kind);
    if ($path !== null) {
        @unlink($path);
    }
    set_gallery_branding_asset_path($galleryId, $kind, null);
}

/**
 * Return the supported global theme branding fallback definitions.
 *
 * @return array{banner:array{setting:'theme_branding_banner_path',filename:'banner',label:string,description:string},separator:array{setting:'theme_branding_separator_path',filename:'separator',label:string,description:string}} Localized definitions for the global banner and separator fallback assets.
 */
function theme_branding_asset_types(): array
{
    return [
        'banner' => [
            'setting' => 'theme_branding_banner_path',
            'filename' => 'banner',
            'label' => t('theme.branding.banner.label'),
            'description' => t('theme.branding.banner.description'),
        ],
        'separator' => [
            'setting' => 'theme_branding_separator_path',
            'filename' => 'separator',
            'label' => t('theme.branding.separator.label'),
            'description' => t('theme.branding.separator.description'),
        ],
    ];
}

/**
 * Normalize and validate a global theme branding fallback asset kind.
 *
 * @param string $kind Kind value.
 * @return string Normalized supported branding asset kind.
 */
function theme_branding_asset_kind(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = strtolower(trim($kind));
    if (!array_key_exists($kind, theme_branding_asset_types())) {
        throw new InvalidArgumentException(t(
            'theme.branding.error_unknown_type',
        ));
    }
    return $kind;
}

/**
 * Return the app setting key for one global theme branding fallback asset kind.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function theme_branding_asset_setting(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = theme_branding_asset_kind($kind);
    // $types stores an intermediate value used by the surrounding gallery workflow.
    $types = theme_branding_asset_types();
    return (string) $types[$kind]['setting'];
}

/**
 * Return the storage filename stem for one global theme branding fallback asset kind.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function theme_branding_asset_filename_stem(string $kind): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = theme_branding_asset_kind($kind);
    // $types stores an intermediate value used by the surrounding gallery workflow.
    $types = theme_branding_asset_types();
    return (string) $types[$kind]['filename'];
}

/**
 * Return the stored relative path for one global theme branding fallback asset, if present.
 *
 * @param string $kind Kind value.
 * @return ?string Text result for the caller.
 */
function theme_branding_asset_path(string $kind): ?string
{
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = trim((string) app_setting(theme_branding_asset_setting($kind), ''));
    if ($path === '') {
        return null;
    }
    // The setting is persisted state, not permission to stream files outside theme-branding.
    $storage = dirname(__DIR__, 2) . '/cache/theme-branding';
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($path, '/');
    return is_file($absolute) && path_inside($storage, $absolute)
        ? $path
        : null;
}

/**
 * Return the absolute path for one global theme branding fallback asset, if present.
 *
 * @param string $kind Kind value.
 * @return ?string Text result for the caller.
 */
function theme_branding_asset_abs_path(string $kind): ?string
{
    // $relative stores an intermediate value used by the surrounding gallery workflow.
    $relative = theme_branding_asset_path($kind);
    if ($relative === null) {
        return null;
    }
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = dirname(__DIR__, 2) . '/' . ltrim($relative, '/');
    return is_file($absolute) ? $absolute : null;
}

/**
 * Return the public route for one global theme branding fallback asset.
 *
 * @param string $kind Kind value.
 * @return string Text result for the caller.
 */
function theme_branding_asset_url(string $kind): string
{
    return (
        theme_branding_asset_path($kind) !== null
            ? url_for('theme_branding_asset', [
                'kind' => theme_branding_asset_kind($kind),
            ]) : ''
    );
}

/**
 * Return the configured gallery asset URL, falling back to the matching Theme asset when allowed.
 *
 * @param array{banner_image_path?:string|null,logo_image_path?:string|null,separator_image_path?:string|null,folder_path?:string} $gallery Gallery row fields used to find the configured branding asset.
 * @param string $kind Kind value.
 * @param bool $publicOnly Public only value.
 * @return string Gallery asset URL, Theme fallback URL when available, or an empty string.
 */
function effective_gallery_branding_asset_url(
    array $gallery,
    string $kind,
    bool $publicOnly,
): string {
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = gallery_branding_asset_kind($kind);
    // $galleryAssetUrl stores the per-gallery asset URL, if the gallery overrides the Theme fallback.
    $galleryAssetUrl = gallery_branding_schema_ready()
        ? gallery_branding_asset_url($gallery, $kind, $publicOnly)
        : '';
    if ($galleryAssetUrl !== '') {
        return $galleryAssetUrl;
    }
    if (!array_key_exists($kind, theme_branding_asset_types())) {
        return '';
    }
    return theme_branding_asset_url($kind);
}

/**
 * Return the storage directory for global theme branding fallback assets.
 *
 * @return string Text result for the caller.
 */
function theme_branding_storage_dir(): string
{
    // $dir stores an intermediate value used by the surrounding gallery workflow.
    $dir = dirname(__DIR__, 2) . '/cache/theme-branding';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

/**
 * Store one uploaded global theme branding fallback image.
 *
 * @param string $kind Allowed global banner or separator asset kind.
 * @param array{name?:string,tmp_name?:string,error?:int,size?:int} $file Verified PHP image-upload descriptor.
 * @return string Gallery-relative path of the successfully installed Theme branding image.
 */
function store_uploaded_theme_branding_asset(string $kind, array $file): string
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = theme_branding_asset_kind($kind);
    // $uploadError stores an intermediate value used by the surrounding gallery workflow.
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException(t('theme.branding.error_choose_upload'));
    }
    if ($uploadError !== UPLOAD_ERR_OK) {
        throw new RuntimeException(upload_error_message($uploadError));
    }
    // $tmpPath stores an intermediate value used by the surrounding gallery workflow.
    $tmpPath = (string) ($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException(t(
            'theme.branding.error_upload_unavailable',
        ));
    }
    // $originalName stores an intermediate value used by the surrounding gallery workflow.
    $originalName = (string) ($file['name'] ?? '');
    if (!gallery_branding_upload_extension_allowed($originalName)) {
        throw new RuntimeException(t('theme.branding.error_unsupported_type'));
    }
    // $size stores an intermediate value used by the surrounding gallery workflow.
    $size = (int) ($file['size'] ?? 0);
    if ($size > gallery_branding_uploaded_asset_max_bytes()) {
        throw new RuntimeException(t('theme.branding.error_too_large'));
    }
    // $info stores an intermediate value used by the surrounding gallery workflow.
    $info = @getimagesize($tmpPath);
    if ($info === false || empty($info['mime'])) {
        throw new RuntimeException(t('theme.branding.error_invalid_image'));
    }
    // $extension stores an intermediate value used by the surrounding gallery workflow.
    $extension = gallery_branding_mime_extension((string) $info['mime']);
    if ($extension === null) {
        throw new RuntimeException(t('theme.branding.error_unsupported_type'));
    }
    // $storageDir stores an intermediate value used by the surrounding gallery workflow.
    $storageDir = theme_branding_storage_dir();
    // $stem stores an intermediate value used by the surrounding gallery workflow.
    $stem = theme_branding_asset_filename_stem($kind);
    // $target stores an intermediate value used by the surrounding gallery workflow.
    $target = $storageDir . DIRECTORY_SEPARATOR . $stem . '.' . $extension;
    // $stagedTarget stores the uploaded file before the previous asset is replaced.
    $stagedTarget =
        $storageDir
        . DIRECTORY_SEPARATOR
        . '.upload-'
        . $stem
        . '-'
        . bin2hex(random_bytes(6))
        . '.'
        . $extension;
    if (!move_uploaded_file($tmpPath, $stagedTarget)) {
        @unlink($stagedTarget);
        throw new RuntimeException(t('theme.branding.error_store_failed'));
    }
    // Do not delete old banner/separator files until the staged replacement
    // has been installed. A failed rename must preserve the previous setting.
    if (!@rename($stagedTarget, $target)) {
        @unlink($stagedTarget);
        throw new RuntimeException(t('theme.branding.error_finalize_failed'));
    }
    // $relative stores the new validated source identity.
    $relative = 'cache/theme-branding/' . $stem . '.' . $extension;
    set_app_setting(theme_branding_asset_setting($kind), $relative);
    foreach (glob($storageDir . DIRECTORY_SEPARATOR . $stem . '.*')
        ?: [] as $oldFile) {
        if ($oldFile !== $target && is_file($oldFile)) {
            @unlink($oldFile);
        }
    }
    return $relative;
}

/**
 * Delete one global theme branding fallback asset and clear its app setting.
 *
 * @param string $kind Supported Theme fallback kind (`banner` or `separator`);
 *     normalization rejects unknown kinds.
 * @return void Removes the configured asset file when present and clears its
 *     setting.
 */
function delete_theme_branding_asset(string $kind): void
{
    // $kind stores an intermediate value used by the surrounding gallery workflow.
    $kind = theme_branding_asset_kind($kind);
    // $absolute stores an intermediate value used by the surrounding gallery workflow.
    $absolute = theme_branding_asset_abs_path($kind);
    if ($absolute !== null) {
        @unlink($absolute);
    }
    set_app_setting(theme_branding_asset_setting($kind), '');
}
