<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/thumbnail_metadata.php
 * Module Type: Service
 *
 * Purpose:
 *   Persists generated thumbnail variant metadata and validates it without
 *   probing the thumbnail filesystem during normal public gallery rendering.
 *
 * Responsibilities:
 *   - Store one compact database row for every known thumbnail variant
 *   - Keep source image facts on the master image row, not duplicated across derivatives
 *   - Let public renderers select only aspect-ratio-correct thumbnails from database state
 *   - Let generation, warmup, and admin maintenance refresh physical derivative state deliberately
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
 *   2026-06-13
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Core\now_sql;
use function Gallery\Models\thumbnail_metadata_model_delete_image_variants;
use function Gallery\Models\thumbnail_metadata_model_delete_variant;
use function Gallery\Models\thumbnail_metadata_model_image_has_rows;
use function Gallery\Models\thumbnail_metadata_model_renderable_rows;
use function Gallery\Models\thumbnail_metadata_model_storage_counts;
use function Gallery\Models\thumbnail_metadata_model_storage_size;
use function Gallery\Models\thumbnail_metadata_model_table_columns;
use function Gallery\Models\thumbnail_metadata_model_update_image_source;
use function Gallery\Models\thumbnail_metadata_model_upsert_variant;

/**
 * Return true when durable thumbnail metadata storage is available.
 *
 * @return bool True only when the existing complete metadata schema is available.
 */
function thumbnail_metadata_schema_ready(): bool
{
    return schema_inspection_is_available(
        thumbnail_metadata_mutation_schema_status(),
    );
}

/**
 * Verify optional thumbnail-write compatibility columns before any derivative mutation begins.
 *
 * A confirmed missing optional column is an intentional legacy compatibility state. An
 * inspection failure is different: callers must stop before deleting, replacing, or
 * generating a derivative because the database cannot prove which write shape is safe.
 *
 * @param string $operation Stable operation identifier used by bounded diagnostics.
 * @return void Returns when writes are safe; otherwise raises the schema refusal exception.
 */
function thumbnail_metadata_preflight_write_schema(string $operation): void
{
    $schemaStatus = thumbnail_metadata_mutation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return;
    }
    mutation_schema_assert_known(
        $schemaStatus,
        $operation,
        'Thumbnail metadata mutation is temporarily unavailable because its database schema could not be verified.',
    );

    foreach ([
        'derivative_version',
        'gallery_id',
        'thumbnail_rel_path',
    ] as $column) {
        mutation_schema_optional_column_available(
            'mutation.thumbnail_metadata_optional',
            'image_thumbnail_variants',
            $column,
            $operation,
        );
    }
    foreach ([
        'display_width',
        'display_height',
        'exif_orientation',
        'thumbnail_metadata_refreshed_at',
    ] as $column) {
        mutation_schema_optional_column_available(
            'mutation.thumbnail_metadata_image_source',
            'images',
            $column,
            $operation,
        );
    }
}

/**
 * Return the request-local cache used by renderable thumbnail metadata lookups.
 *
 * @return array<string,array<string,array<int,array<string,mixed>>>> Cached rows keyed by image id and size set.
 */
function &thumbnail_metadata_renderable_rows_request_cache(): array
{
    static $cache = [];
    return $cache;
}

/**
 * Return the request-local cache used by thumbnail metadata row-existence checks.
 *
 * @return array<int,bool> Cached existence flags keyed by image id.
 */
function &thumbnail_metadata_image_has_rows_request_cache(): array
{
    static $cache = [];
    return $cache;
}

/**
 * Return the cache key for a thumbnail metadata size set.
 *
 * @param list<int> $sizes Thumbnail sides used to scope the request cache entry.
 * @return string Stable key combining normalized sides and requested formats.
 */
function thumbnail_metadata_size_cache_key(array $sizes): string
{
    // $sizes stores normalized thumbnail sizes represented by this cache key.
    $sizes = array_values(array_unique(array_filter(
        array_map('intval', $sizes),
        static fn(int $size): bool => in_array($size, thumbnail_sizes(), true),
    )));
    sort($sizes);
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    return implode(',', $sizes) . '|' . implode(',', $formats);
}

/**
 * Warm renderable thumbnail metadata rows for many images in one database query.
 *
 * Public gallery cards frequently render several collage images at once. This
 * helper keeps the existing per-image bundle API while avoiding one metadata
 * query for every individual image during the same request.
 *
 * @param array<int,array<string,mixed>> $images Image rows keyed by ID or sequential index.
 * @param array<int,int> $sizes Configured derivative sizes to preload.
 * @return void Primes bounded ownership and renderable metadata observations.
 */
function thumbnail_metadata_preload_renderable_rows(
    array $images,
    array $sizes,
): void {
    thumbnail_source_identity_preload($images);
    if (!thumbnail_metadata_schema_ready()) {
        return;
    }

    // $sizes stores normalized thumbnail sizes represented by this preload.
    $sizes = array_values(array_unique(array_filter(
        array_map('intval', $sizes),
        static fn(int $size): bool => in_array($size, thumbnail_sizes(), true),
    )));
    sort($sizes);
    if (!$sizes) {
        return;
    }

    // $sizeKey stores the cache key shared by this preload batch.
    $sizeKey = thumbnail_metadata_size_cache_key($sizes);
    // $rowsCache stores renderable rows already discovered during this request.
    $rowsCache = &thumbnail_metadata_renderable_rows_request_cache();
    // $hasRowsCache stores metadata existence flags already discovered during this request.
    $hasRowsCache = &thumbnail_metadata_image_has_rows_request_cache();
    // $canCacheExistence stores whether the preload covers every configured thumbnail size.
    $canCacheExistence = $sizeKey === thumbnail_metadata_size_cache_key(
        thumbnail_sizes(),
    );
    // $imageById stores source image rows keyed by image id.
    $imageById = [];
    foreach ($images as $image) {
        // $imageId stores the image identifier used by thumbnail metadata rows.
        $imageId = (int) ($image['id'] ?? 0);
        if ($imageId <= 0 || array_key_exists($imageId, $imageById)) {
            continue;
        }
        $imageById[$imageId] = $image;
    }
    if (!$imageById) {
        return;
    }

    // $missingImageIds stores image ids not yet available in the request-local cache.
    $missingImageIds = [];
    foreach (array_keys($imageById) as $imageId) {
        // $cacheKey stores an intermediate value used by the surrounding gallery workflow.
        $cacheKey = $imageId . ':' . $sizeKey;
        if (!array_key_exists($cacheKey, $rowsCache)) {
            $rowsCache[$cacheKey] = ['jpg' => [], 'webp' => []];
            if ($canCacheExistence) {
                $hasRowsCache[$imageId] = false;
            }
            $missingImageIds[] = $imageId;
        }
    }
    if (!$missingImageIds) {
        return;
    }

    // $formats stores generated formats permitted in public metadata bundles.
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    $formats = array_values(array_intersect(['jpg', 'webp'], $formats));
    if (!$formats) {
        return;
    }
    try {
        $metadataRows = thumbnail_metadata_model_renderable_rows(
            $missingImageIds,
            $sizes,
            $formats,
        );
    } catch (Throwable) {
        return;
    }

    foreach ($metadataRows as $row) {
        // $imageId stores the owner image id for this thumbnail metadata row.
        $imageId = (int) ($row['image_id'] ?? 0);
        if (!isset($imageById[$imageId])) {
            continue;
        }
        if ($canCacheExistence) {
            $hasRowsCache[$imageId] = true;
        }
        // $format stores the thumbnail format for this metadata row.
        $format = (string) ($row['format'] ?? '');
        // $size stores the thumbnail size for this metadata row.
        $size = (int) ($row['size_px'] ?? 0);
        if (
            !in_array($format, $formats, true)
            || !in_array($size, $sizes, true)
        ) {
            continue;
        }
        if (!thumbnail_metadata_row_is_renderable($row, $imageById[$imageId])) {
            continue;
        }
        $rowsCache[$imageId . ':' . $sizeKey][$format][$size] = $row;
    }

    foreach ($missingImageIds as $imageId) {
        ksort($rowsCache[$imageId . ':' . $sizeKey]['jpg']);
        ksort($rowsCache[$imageId . ':' . $sizeKey]['webp']);
    }
}

/**
 * Return cached column names for one thumbnail-related table.
 *
 * @param string $table Table name.
 * @param bool $refresh Refresh cached schema metadata.
 * @return array<string,bool> Known columns keyed by column name.
 */
function thumbnail_metadata_table_columns(
    string $table,
    bool $refresh = false,
): array {
    static $cache = [];
    if (!in_array($table, ['image_thumbnail_variants', 'images'], true)) {
        return [];
    }
    if (
        !$refresh
        && function_exists(__NAMESPACE__
            . '\\schema_inspection_table_snapshot_cache')
    ) {
        $snapshots = schema_inspection_table_snapshot_cache();
        if (array_key_exists($table, $snapshots)) {
            return array_fill_keys(
                array_keys($snapshots[$table]['columns']),
                true,
            );
        }
    }
    if ($refresh) {
        unset($cache[$table]);
    }
    if (array_key_exists($table, $cache)) {
        return $cache[$table];
    }

    try {
        $columns = thumbnail_metadata_model_table_columns($table);
    } catch (Throwable) {
        $columns = [];
    }

    return $cache[$table] = $columns;
}

/**
 * Return true when a thumbnail metadata table column exists.
 *
 * @param string $column Column name.
 * @return bool True when the column exists.
 */
function thumbnail_metadata_variant_column_exists(string $column): bool
{
    return isset(
        thumbnail_metadata_table_columns('image_thumbnail_variants')[$column],
    );
}

/**
 * Return true when a master image metadata column exists.
 *
 * @param string $column Column name.
 * @return bool True when the column exists.
 */
function thumbnail_metadata_image_column_exists(string $column): bool
{
    return isset(thumbnail_metadata_table_columns('images')[$column]);
}

/**
 * Return an SQL datetime string for a filesystem timestamp.
 *
 * @param int $timestamp Timestamp value.
 * @return string Text result for the caller.
 */
function thumbnail_metadata_datetime_from_timestamp(int $timestamp): string
{
    return date('Y-m-d H:i:s', max(0, $timestamp));
}

/**
 * Return a normalized source modified-at value from an image row.
 *
 * @param array<string,mixed> $image Image row whose modified_at field is read when present.
 * @return string Trimmed modified_at value, or an empty string when absent.
 */
function thumbnail_metadata_image_modified_at(array $image): string
{
    return trim((string) ($image['modified_at'] ?? ''));
}

/**
 * Return the relative thumbnail path for backward-compatible legacy schemas.
 *
 * New compact metadata schemas do not persist this value. The helper remains so
 * interrupted deployments can still write old NOT NULL columns before the
 * compaction migration has run.
 *
 * @param array<string,mixed> $image Persisted image row used to derive its legacy thumbnail filename.
 * @param int $size Size value.
 * @param string $format Format value.
 * @return string Text result for the caller.
 */
function thumbnail_metadata_relative_path(
    array $image,
    int $size,
    string $format,
): string {
    return 'thumbs/' . thumbnail_filename($image, $size, $format);
}

/**
 * Return a compact source EXIF and GPS summary already stored on the image row.
 *
 * @param array<string,mixed> $image Image row containing the compact stored EXIF and GPS fields.
 * @return ?string Text result for the caller.
 */
function thumbnail_metadata_source_exif_json(array $image): ?string
{
    $keys = [
        'exif_taken_at',
        'exif_camera_make',
        'exif_camera_model',
        'exif_lens_model',
        'exif_focal_length',
        'exif_aperture',
        'exif_exposure_time',
        'exif_iso',
        'gps_lat',
        'gps_lng',
        'gps_altitude',
        'gps_extracted_at',
    ];

    $summary = [];
    foreach ($keys as $key) {
        if (
            array_key_exists($key, $image)
            && $image[$key] !== null
            && $image[$key] !== ''
        ) {
            $summary[$key] = $image[$key];
        }
    }

    if (!$summary) {
        return null;
    }

    $json = json_encode(
        $summary,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    return is_string($json) ? $json : null;
}

/**
 * Return source metadata used for validating durable thumbnail rows.
 *
 * @param array<string,mixed> $image Persisted image row with source dimensions and EXIF fields.
 * @param array<string,mixed> $gallery Owning gallery row used to resolve the source file.
 * @param ?string $sourcePath Source filesystem path.
 * @return array{width:int,height:int,mime_type:?string,file_size:int,modified_at:?string,checksum_sha256:?string,exif_orientation:int} Current source dimensions, file metadata, identity evidence and EXIF orientation.
 */
function thumbnail_metadata_source_payload(
    array $image,
    array $gallery,
    ?string $sourcePath = null,
): array {
    $sourcePath = $sourcePath ?: image_abs_path($image, $gallery);
    $sourceExists = is_file($sourcePath);
    $sourceInfo = $sourceExists ? @getimagesize($sourcePath) : false;
    $mime = is_array($sourceInfo)
        ? (string) ($sourceInfo['mime'] ?? $image['mime_type'] ?? '')
        : (string) ($image['mime_type'] ?? '');
    $sourceGeometry = $sourceExists
    && function_exists(
        'Gallery\\Services\\thumbnail_source_geometry_dimensions',
    )
        ? thumbnail_source_geometry_dimensions($sourcePath, $image)
        : null;

    if (!is_array($sourceGeometry)) {
        $width = (int) ($image['width'] ?? 0);
        $height = (int) ($image['height'] ?? 0);
        $sourceGeometry =
            $width > 0 && $height > 0
                ? ['width' => $width, 'height' => $height]
                : ['width' => 0, 'height' => 0];
    }

    $sourceMtime = $sourceExists ? (int) (filemtime($sourcePath) ?: 0) : 0;
    $sourceModifiedAt = $sourceMtime > 0
        ? thumbnail_metadata_datetime_from_timestamp($sourceMtime)
        : thumbnail_metadata_image_modified_at($image);
    $orientation = 1;
    if (
        $sourceExists
        && function_exists('Gallery\\Services\\thumbnail_jpeg_exif_orientation')
    ) {
        $orientation = thumbnail_jpeg_exif_orientation($sourcePath, $mime);
    }

    return [
        'width' => (int) ($sourceGeometry['width'] ?? 0),
        'height' => (int) ($sourceGeometry['height'] ?? 0),
        'mime_type' => $mime !== '' ? $mime : null,
        'file_size' => $sourceExists
            ? (int) (filesize($sourcePath) ?: 0)
            : (int) ($image['file_size'] ?? 0),
        'modified_at' => $sourceModifiedAt !== '' ? $sourceModifiedAt : null,
        'checksum_sha256' => trim((string) ($image['checksum_sha256'] ?? ''))
        !== ''
            ? trim((string) $image['checksum_sha256'])
            : null,
        'exif_orientation' =>
            $orientation >= 1 && $orientation <= 8 ? $orientation : 1,
    ];
}

/**
 * Return true when a stored metadata row still belongs to the current derivative generation.
 *
 * Compact thumbnail rows no longer duplicate source checksums, source mtimes,
 * or EXIF summaries. The master image row owns those facts. The
 * derivative_version value is the per-variant staleness marker needed by
 * public rendering. Naming ownership is checked separately, preserving safe
 * existing derivatives without global invalidation.
 *
 * @param array{derivative_version?:int|string} $row Durable variant row with its source derivative version.
 * @param array{thumbnail_derivative_version?:int|string} $image Master image row with its current derivative version.
 * @return bool True when the condition matches.
 */
function thumbnail_metadata_row_matches_image_source(
    array $row,
    array $image,
): bool {
    $imageVersion = (int) ($image['thumbnail_derivative_version'] ?? 0);
    $rowVersion = (int) ($row['derivative_version'] ?? 0);
    if ($imageVersion > 0 && $rowVersion > 0) {
        return $imageVersion === $rowVersion;
    }
    return true;
}

/**
 * Return orientation-aware display dimensions stored on the master image row.
 *
 * @param array<string,mixed> $image Master image row containing orientation-aware display dimensions or source dimensions.
 * @return array{width:int,height:int}|null Positive display dimensions, or null when no usable dimensions are present.
 */
function thumbnail_metadata_image_display_dimensions(array $image): ?array
{
    $displayWidth = (int) ($image['display_width'] ?? 0);
    $displayHeight = (int) ($image['display_height'] ?? 0);
    if ($displayWidth > 0 && $displayHeight > 0) {
        return ['width' => $displayWidth, 'height' => $displayHeight];
    }

    $width = (int) ($image['width'] ?? 0);
    $height = (int) ($image['height'] ?? 0);
    if ($width > 0 && $height > 0) {
        return ['width' => $width, 'height' => $height];
    }

    return null;
}

/**
 * Return true when a stored thumbnail row preserves the master image aspect ratio.
 *
 * @param array{width?:int|string,height?:int|string,size_px?:int|string} $row Stored variant geometry.
 * @param array<string,mixed> $image Master image row supplying display dimensions.
 * @return bool True when the condition matches.
 */
function thumbnail_metadata_row_has_valid_geometry(
    array $row,
    array $image,
): bool {
    $sourceGeometry = thumbnail_metadata_image_display_dimensions($image);
    $sourceWidth = is_array($sourceGeometry)
        ? (int) $sourceGeometry['width']
        : 0;
    $sourceHeight = is_array($sourceGeometry)
        ? (int) $sourceGeometry['height']
        : 0;
    $actualWidth = (int) ($row['width'] ?? 0);
    $actualHeight = (int) ($row['height'] ?? 0);
    $size = (int) ($row['size_px'] ?? 0);

    if (
        $sourceWidth <= 0
        || $sourceHeight <= 0
        || $actualWidth <= 0
        || $actualHeight <= 0
        || $size <= 0
    ) {
        return false;
    }

    $expected = thumbnail_expected_dimensions(
        $sourceWidth,
        $sourceHeight,
        $size,
    );
    $pixelTolerance = 2;
    if (
        abs($actualWidth - (int) $expected['width']) <= $pixelTolerance
        && abs($actualHeight - (int) $expected['height']) <= $pixelTolerance
    ) {
        return true;
    }

    $expectedRatio =
        (float) $expected['width'] / max(1, (int) $expected['height']);
    $actualRatio = $actualWidth / max(1, $actualHeight);
    return (
        abs($actualRatio - $expectedRatio) <= 0.015
            && max($actualWidth, $actualHeight) <= $size
    );
}

/**
 * Return true when a metadata row may be used for public rendering.
 *
 * @param array<string,mixed> $row row input for this operation.
 * @param array<string,mixed> $image image input for this operation.
 * @return bool Result produced by this operation.
 */
function thumbnail_metadata_row_is_renderable(array $row, array $image): bool
{
    try {
        thumbnail_assert_source_identity_owned($image);
    } catch (RuntimeException) {
        return false;
    }
    if ((string) ($row['status'] ?? '') !== 'valid') {
        return false;
    }
    if (!thumbnail_metadata_row_matches_image_source($row, $image)) {
        return false;
    }
    return thumbnail_metadata_row_has_valid_geometry($row, $image);
}

/**
 * Return renderable thumbnail metadata rows grouped by format and size.
 *
 * @param array<string,mixed> $image Persisted image row used to look up variant rows.
 * @param list<int> $sizes Requested configured derivative sizes.
 * @return array{jpg:array<int,array<string,mixed>>,webp:array<int,array<string,mixed>>} Validated rows grouped by format and size.
 */
function thumbnail_metadata_renderable_rows(array $image, array $sizes): array
{
    if (!thumbnail_metadata_schema_ready()) {
        return ['jpg' => [], 'webp' => []];
    }

    $sizes = array_values(array_unique(array_filter(
        array_map('intval', $sizes),
        static fn(int $size): bool => in_array($size, thumbnail_sizes(), true),
    )));
    sort($sizes);
    if (!$sizes) {
        return ['jpg' => [], 'webp' => []];
    }

    // $imageId stores the image identifier used by thumbnail metadata rows.
    $imageId = (int) ($image['id'] ?? 0);
    if ($imageId <= 0) {
        return ['jpg' => [], 'webp' => []];
    }

    // $sizeKey stores the cache key for this exact requested size set.
    $sizeKey = thumbnail_metadata_size_cache_key($sizes);
    // $rowsCache stores renderable rows already discovered during this request.
    $rowsCache = &thumbnail_metadata_renderable_rows_request_cache();
    // $cacheKey stores an intermediate value used by the surrounding gallery workflow.
    $cacheKey = $imageId . ':' . $sizeKey;
    if (array_key_exists($cacheKey, $rowsCache)) {
        return $rowsCache[$cacheKey];
    }

    thumbnail_metadata_preload_renderable_rows([$image], $sizes);
    return $rowsCache[$cacheKey] ?? ['jpg' => [], 'webp' => []];
}

/**
 * Select the best public thumbnail variant from durable database metadata only.
 *
 * Normal public rendering should not probe thumbnail files just to decide which
 * URL to emit. This helper uses the already validated metadata rows, prefers the
 * requested size and format, then falls back to the nearest DB-known renderable
 * variant. The caller can still decide whether to accept alternate formats.
 *
 * @param array<string,mixed> $image Persisted image row whose variants are selected.
 * @param list<int> $sizes Allowed candidate derivative sizes.
 * @param int $preferredSize Preferred size value.
 * @param string $preferredFormat Preferred format value.
 * @param bool $allowAlternateFormats Allow alternate image formats value.
 * @return array{size:int,format:string,width:int,height:int,row:array<string,mixed>,is_exact:bool}|null Structured result data for the caller.
 */
function thumbnail_metadata_select_renderable_variant(
    array $image,
    array $sizes,
    int $preferredSize,
    string $preferredFormat = 'jpg',
    bool $allowAlternateFormats = true,
): ?array {
    if (!thumbnail_metadata_schema_ready()) {
        return null;
    }

    // $preferredFormat stores the normalized caller preference used for DB row selection.
    $preferredFormat = $preferredFormat === 'webp' ? 'webp' : 'jpg';
    // $sizes stores the normalized configured sizes this lookup is allowed to return.
    $sizes = array_values(array_unique(array_filter(
        array_map('intval', $sizes),
        static fn(int $size): bool => in_array($size, thumbnail_sizes(), true),
    )));
    if (!$sizes) {
        return null;
    }

    usort($sizes, static function (int $left, int $right) use (
        $preferredSize,
    ): int {
        return abs($left - $preferredSize) <=> abs($right - $preferredSize);
    });

    // $formats stores the fallback format order, but never leaves DB metadata.
    $allowedFormats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    $formats = $allowAlternateFormats
        ? array_values(array_unique(array_merge(
            [$preferredFormat],
            $allowedFormats,
        )))
        : [$preferredFormat];
    $formats = array_values(array_intersect($formats, $allowedFormats));
    // $metadataRows stores renderable variants already validated by metadata rules.
    $metadataRows = thumbnail_metadata_renderable_rows($image, $sizes);

    foreach ($sizes as $size) {
        foreach ($formats as $format) {
            if (!in_array($format, $allowedFormats, true)) {
                continue;
            }
            if (!isset($metadataRows[$format][(int) $size])) {
                continue;
            }

            // $row stores the selected database thumbnail variant row.
            $row = $metadataRows[$format][(int) $size];
            return [
                'size' => (int) $size,
                'format' => $format,
                'width' => (int) ($row['width'] ?? 0),
                'height' => (int) ($row['height'] ?? 0),
                'row' => $row,
                'is_exact' =>
                    (int) $size === (int) $preferredSize
                        && $format === $preferredFormat,
            ];
        }
    }

    return null;
}

/**
 * Return whether any metadata row exists for one image.
 *
 * @param array<string,mixed> $image Image row whose positive id identifies thumbnail metadata records.
 * @return bool True when a metadata row exists for the row's positive image id and the schema is ready.
 */
function thumbnail_metadata_image_has_rows(array $image): bool
{
    if (!thumbnail_metadata_schema_ready()) {
        return false;
    }

    // $imageId stores the image identifier used by thumbnail metadata rows.
    $imageId = (int) ($image['id'] ?? 0);
    if ($imageId <= 0) {
        return false;
    }

    // $cache stores row-existence checks already discovered during this request.
    $cache = &thumbnail_metadata_image_has_rows_request_cache();
    if (array_key_exists($imageId, $cache)) {
        return $cache[$imageId];
    }

    try {
        return $cache[$imageId] =
            thumbnail_metadata_model_image_has_rows($imageId);
    } catch (Throwable) {
        return $cache[$imageId] = false;
    }
}

/**
 * Remove one thumbnail metadata row.
 *
 * @param array<string,mixed>|int $image Image row or persisted image ID.
 * @param int $size Size value.
 * @param string $format Supported derivative format, jpg or webp.
 * @return void Deletes the row when schema and variant identity are valid.
 */
function thumbnail_metadata_delete_variant(
    array|int $image,
    int $size,
    string $format,
): void {
    $schemaStatus = thumbnail_metadata_mutation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return;
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'thumbnail_metadata.delete_variant',
        'Thumbnail metadata could not be modified because its database schema could not be verified.',
    );
    if (
        !in_array($format, ['jpg', 'webp'], true)
        || !in_array($size, thumbnail_sizes(), true)
    ) {
        return;
    }

    $imageId = is_array($image) ? (int) ($image['id'] ?? 0) : (int) $image;
    if ($imageId <= 0) {
        return;
    }

    try {
        thumbnail_metadata_model_delete_variant($imageId, $size, $format);
    } catch (Throwable) {
    }
}

/**
 * Remove every thumbnail metadata row for one image.
 *
 * @param array<string,mixed>|int $image Image row or persisted image ID.
 * @return void Deletes all variant rows when schema and image identity are valid.
 */
function thumbnail_metadata_delete_image_variants(array|int $image): void
{
    $schemaStatus = thumbnail_metadata_mutation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return;
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'thumbnail_metadata.delete_image_variants',
        'Thumbnail metadata could not be modified because its database schema could not be verified.',
    );

    $imageId = is_array($image) ? (int) ($image['id'] ?? 0) : (int) $image;
    if ($imageId <= 0) {
        return;
    }

    try {
        thumbnail_metadata_model_delete_image_variants($imageId);
    } catch (Throwable) {
    }
}

/**
 * Return true when one renderable metadata row exists for a concrete thumbnail variant.
 *
 * @param array<string,mixed> $image Persisted image row whose variant is checked.
 * @param int $size Size value.
 * @param string $format Format value.
 * @return bool True when the condition matches.
 */
function thumbnail_metadata_has_renderable_variant(
    array $image,
    int $size,
    string $format,
): bool {
    if (
        !thumbnail_metadata_schema_ready()
        || !in_array($format, ['jpg', 'webp'], true)
        || !in_array($size, thumbnail_sizes(), true)
    ) {
        return false;
    }

    $rows = thumbnail_metadata_renderable_rows($image, [$size]);
    return isset($rows[$format][$size]);
}

/**
 * Persist orientation-aware source facts on the master image row.
 *
 * Thumbnail rows should not duplicate source EXIF, source paths, checksums,
 * or mtimes. This helper keeps the master image row authoritative and updates
 * it only when the compact source payload has changed.
 *
 * @param array<string,mixed> $image Master image row whose source metadata may be synchronized.
 * @param array{width:int,height:int,mime_type:?string,file_size:int,modified_at:?string,checksum_sha256:?string,exif_orientation:int} $source Source metadata generated from the current image file.
 * @param bool $reconcile Whether to protect the write with the observed source identity.
 * @return bool True when the master row was updated.
 */
function thumbnail_metadata_sync_image_source_payload(
    array $image,
    array $source,
    bool $reconcile = false,
): bool {
    static $synced = [];
    $imageId = (int) ($image['id'] ?? 0);
    if ($imageId <= 0) {
        return false;
    }

    $wanted = [
        'display_width' => (int) ($source['width'] ?? 0) > 0
            ? (int) $source['width']
            : null,
        'display_height' => (int) ($source['height'] ?? 0) > 0
            ? (int) $source['height']
            : null,
        'exif_orientation' => (int) ($source['exif_orientation'] ?? 1),
        'thumbnail_metadata_refreshed_at' => now_sql(),
    ];

    $available = [];
    foreach ($wanted as $column => $value) {
        if (mutation_schema_optional_column_available(
            'mutation.thumbnail_metadata_image_source',
            'images',
            $column,
            'thumbnail_metadata.sync_image_source',
        )) {
            $available[$column] = $value;
        }
    }
    if (!$available) {
        return false;
    }

    $stableAvailable = $available;
    unset($stableAvailable['thumbnail_metadata_refreshed_at']);
    $signature = hash(
        'sha256',
        json_encode(
            $stableAvailable,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) ?: '',
    );
    if (($synced[$imageId] ?? '') === $signature) {
        return false;
    }

    $needsUpdate = false;
    foreach ($available as $column => $value) {
        if ($column === 'thumbnail_metadata_refreshed_at') {
            continue;
        }
        $current = $image[$column] ?? null;
        if ((string) $current !== (string) $value) {
            $needsUpdate = true;
            break;
        }
    }

    if (!$needsUpdate && !empty($image['thumbnail_metadata_refreshed_at'])) {
        $synced[$imageId] = $signature;
        return false;
    }

    $written = thumbnail_metadata_model_update_image_source($imageId, $available, $reconcile ? $image : null);
    $synced[$imageId] = $signature;
    return $written;
}

/**
 * Load raw persisted variant metadata once for a bounded set of sizes on one image.
 *
 * @param array<string,mixed> $image Persisted source image being reconciled.
 * @param list<int> $sizes Requested variant sizes.
 * @param list<string> $formats Requested variant formats.
 * @return array<int,array<string,array<string,mixed>>> Rows by size and format. An unavailable comparison falls back to existing persistence.
 */
function thumbnail_metadata_raw_variants_for_image(array $image, array $sizes, array $formats): array
{
    $imageId = (int) ($image['id'] ?? 0);
    if ($imageId <= 0 || !thumbnail_metadata_schema_ready()) {
        return [];
    }

    try {
        $rows = thumbnail_metadata_model_renderable_rows([$imageId], $sizes, $formats);
    } catch (Throwable) {
        return [];
    }
    $variants = [];
    foreach ($rows as $row) {
        $variants[(int) $row['size_px']][(string) $row['format']] = $row;
    }
    return $variants;
}

/**
 * Compare the exact persisted variant payload, excluding observation and insert timestamps.
 *
 * @param array<string,mixed> $existing Raw row from the bounded variant read.
 * @param array<string,mixed> $wanted Semantic columns and timestamp values prepared for persistence.
 * @return bool Whether all supported semantic columns have the intended values.
 */
function thumbnail_metadata_variant_payload_matches(array $existing, array $wanted): bool
{
    unset($wanted['checked_at'], $wanted['created_at'], $wanted['updated_at']);
    foreach ($wanted as $column => $value) {
        if (!array_key_exists($column, $existing)
            || ($value === null) !== ($existing[$column] === null)
            || (string) $value !== (string) $existing[$column]) {
            return false;
        }
    }
    return true;
}

/**
 * Store metadata for one existing generated thumbnail file.
 *
 * @param array<string,mixed> $image image input for this operation.
 * @param array<string,mixed> $gallery gallery input for this operation.
 * @param int $size size input for this operation.
 * @param string $format format input for this operation.
 * @param string $thumbnailPath thumbnailPath input for this operation.
 * @param ?string $sourcePath sourcePath input for this operation.
 * @param bool $deleteInvalid deleteInvalid input for this operation.
 * @param array<string,mixed>|null $existingVariant Raw comparison row, empty when none is available, or null for a direct writer.
 * @return array<string,mixed> Result produced by this operation.
 */
function thumbnail_metadata_record_file(
    array $image,
    array $gallery,
    int $size,
    string $format,
    string $thumbnailPath,
    ?string $sourcePath = null,
    bool $deleteInvalid = false,
    ?array $existingVariant = null,
): array {
    $schemaStatus = thumbnail_metadata_mutation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return [
            'status' => 'metadata_unavailable',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'thumbnail_metadata.record_file',
        'Thumbnail metadata could not be written because its database schema could not be verified.',
    );
    thumbnail_metadata_preflight_write_schema('thumbnail_metadata.record_file');
    thumbnail_assert_source_identity_owned($image);
    if (
        !in_array($format, ['jpg', 'webp'], true)
        || !in_array($size, thumbnail_sizes(), true)
    ) {
        return [
            'status' => 'unsupported_variant',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    if (
        normalize_filesystem_path(
            $thumbnailPath,
        ) !== normalize_filesystem_path(thumbnail_abs_path(
            $image,
            $gallery,
            $size,
            $format,
        ))
    ) {
        return [
            'status' => 'source_identity_mismatch',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    if (
        function_exists('Gallery\\Services\\thumbnail_policy_format_allowed')
        && !thumbnail_policy_format_allowed($format)
    ) {
        thumbnail_metadata_delete_variant($image, $size, $format);
        return [
            'status' => 'format_disallowed',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }

    if (!is_file($thumbnailPath)) {
        thumbnail_metadata_delete_variant($image, $size, $format);
        return [
            'status' => 'missing',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }

    $actualInfo = @getimagesize($thumbnailPath);
    $actualWidth = is_array($actualInfo) ? (int) ($actualInfo[0] ?? 0) : 0;
    $actualHeight = is_array($actualInfo) ? (int) ($actualInfo[1] ?? 0) : 0;
    $source = thumbnail_metadata_source_payload($image, $gallery, $sourcePath);
    $sourceSynced = false;
    $metadataError = null;
    try {
        $sourceSynced = thumbnail_metadata_sync_image_source_payload(
            $image,
            $source,
            $existingVariant !== null,
        );
    } catch (MutationSchemaUnavailableException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        // $metadataError stores an optional SQL diagnostic without failing the source upload.
        $metadataError = $exception->getMessage();
    }

    if (
        (int) $source['width'] > 0
        && (int) $source['height'] > 0
        && function_exists('Gallery\\Services\\thumbnail_file_geometry_status')
    ) {
        $geometryStatus = thumbnail_file_geometry_status(
            $thumbnailPath,
            (int) $source['width'],
            (int) $source['height'],
            $size,
        );
    } else {
        $geometryStatus = [
            'valid' => $actualWidth > 0 && $actualHeight > 0,
            'reason' =>
                $actualWidth > 0 && $actualHeight > 0
                    ? 'source_geometry_unavailable'
                    : 'thumbnail_unreadable',
        ];
    }

    $valid = !empty($geometryStatus['valid']);
    $status = $valid ? 'valid' : 'invalid';
    $reason = substr(
        (string) (
            $geometryStatus['reason'] ?? ($valid ? 'ok' : 'invalid_geometry')
        ),
        0,
        100,
    );

    if (!$valid && $deleteInvalid) {
        if (function_exists(
            'Gallery\\Services\\thumbnail_delete_invalid_geometry_file',
        )) {
            thumbnail_delete_invalid_geometry_file($thumbnailPath);
        } elseif (is_file($thumbnailPath)) {
            @unlink($thumbnailPath);
        }
        thumbnail_metadata_delete_variant($image, $size, $format);
        return [
            'status' => 'invalid',
            'valid' => false,
            'deleted' => true,
            'reason' => $reason,
            'metadata_written' => false,
            'source_synced' => $sourceSynced,
        ];
    }

    $now = now_sql();
    $variantColumns = [
        'image_id' => (int) ($image['id'] ?? 0),
        'size_px' => $size,
        'format' => $format,
        'width' => $actualWidth > 0 ? $actualWidth : null,
        'height' => $actualHeight > 0 ? $actualHeight : null,
        'file_size' => (int) (filesize($thumbnailPath) ?: 0),
        'modified_at' => thumbnail_metadata_datetime_from_timestamp(
            (int) (filemtime($thumbnailPath) ?: time()),
        ),
        'status' => $status,
        'status_reason' => $reason,
        'checked_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ];

    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'derivative_version',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 3, true),
            ['derivative_version' => max(
                1,
                (int) ($image['thumbnail_derivative_version'] ?? 1),
            )],
            array_slice($variantColumns, 3, null, true),
        );
    }

    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'gallery_id',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 1, true),
            [
                'gallery_id' => (int) (
                    $gallery['id']
                    ?? $image['gallery_id']
                    ?? 0
                ),
            ],
            array_slice($variantColumns, 1, null, true),
        );
    }
    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'thumbnail_rel_path',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 5, true),
            ['thumbnail_rel_path' => thumbnail_metadata_relative_path(
                $image,
                $size,
                $format,
            )],
            array_slice($variantColumns, 5, null, true),
        );
    }

    $unchanged = $existingVariant !== null
        && thumbnail_metadata_variant_payload_matches($existingVariant, $variantColumns);
    $metadataWritten = false;
    try {
        if (!$unchanged) {
            $metadataWritten = thumbnail_metadata_model_upsert_variant(
                $variantColumns,
                $existingVariant === null ? null : $image,
            );
        }
    } catch (Throwable $exception) {
        return [
            'status' => $status,
            'valid' => $valid,
            'deleted' => false,
            'reason' => $reason,
            'metadata_written' => false,
            'source_synced' => $sourceSynced,
            'metadata_error' => $metadataError ?? $exception->getMessage(),
        ];
    }

    $result = [
        'status' => $status,
        'valid' => $valid,
        'deleted' => false,
        'reason' => $reason,
        'metadata_written' => $metadataWritten,
        'metadata_unchanged' => $unchanged && $metadataError === null,
        'source_synced' => $sourceSynced,
    ];
    if ($metadataError !== null) {
        $result['metadata_error'] = $metadataError;
    }
    return $result;
}

/**
 * Store metadata for one browser-prepared thumbnail without re-decoding the file.
 *
 * The browser upload worker already decoded the source image and generated
 * the thumbnail dimensions. Re-reading every prepared thumbnail with
 * getimagesize() on shared hosting wastes CPU, so this path records the trusted
 * admin-upload manifest metadata after the file has been written.
 *
 * @param array<string,mixed> $image image input for this operation.
 * @param array<string,mixed> $gallery gallery input for this operation.
 * @param int $size size input for this operation.
 * @param string $format format input for this operation.
 * @param string $thumbnailPath thumbnailPath input for this operation.
 * @param int $width width input for this operation.
 * @param int $height height input for this operation.
 * @return array<string,mixed> Result produced by this operation.
 */
function thumbnail_metadata_record_prepared_variant(
    array $image,
    array $gallery,
    int $size,
    string $format,
    string $thumbnailPath,
    int $width,
    int $height,
): array {
    $schemaStatus = thumbnail_metadata_mutation_schema_status();
    if (schema_inspection_is_missing($schemaStatus)) {
        return [
            'status' => 'metadata_unavailable',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    mutation_schema_assert_known(
        $schemaStatus,
        'thumbnail_metadata.record_prepared',
        'Thumbnail metadata could not be written because its database schema could not be verified.',
    );
    thumbnail_metadata_preflight_write_schema(
        'thumbnail_metadata.record_prepared',
    );
    thumbnail_assert_source_identity_owned($image);
    if (
        !in_array($format, ['jpg', 'webp'], true)
        || !in_array($size, thumbnail_sizes(), true)
    ) {
        return [
            'status' => 'unsupported_variant',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    if (
        normalize_filesystem_path(
            $thumbnailPath,
        ) !== normalize_filesystem_path(thumbnail_abs_path(
            $image,
            $gallery,
            $size,
            $format,
        ))
    ) {
        return [
            'status' => 'source_identity_mismatch',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    if (
        function_exists('Gallery\\Services\\thumbnail_policy_format_allowed')
        && !thumbnail_policy_format_allowed($format)
    ) {
        thumbnail_metadata_delete_variant($image, $size, $format);
        return [
            'status' => 'format_disallowed',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }
    if (!is_file($thumbnailPath)) {
        thumbnail_metadata_delete_variant($image, $size, $format);
        return [
            'status' => 'missing',
            'valid' => false,
            'deleted' => false,
            'metadata_written' => false,
        ];
    }

    $width = max(1, $width);
    $height = max(1, $height);
    $longSide = max($width, $height);
    $valid = $longSide <= max(1, $size);
    $status = $valid ? 'valid' : 'invalid';
    $reason = $valid ? 'ok' : 'manifest_geometry_exceeds_size';
    $now = now_sql();

    $variantColumns = [
        'image_id' => (int) ($image['id'] ?? 0),
        'size_px' => $size,
        'format' => $format,
        'width' => $width,
        'height' => $height,
        'file_size' => (int) (filesize($thumbnailPath) ?: 0),
        'modified_at' => thumbnail_metadata_datetime_from_timestamp(
            (int) (filemtime($thumbnailPath) ?: time()),
        ),
        'status' => $status,
        'status_reason' => $reason,
        'checked_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ];

    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'derivative_version',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 3, true),
            ['derivative_version' => max(
                1,
                (int) ($image['thumbnail_derivative_version'] ?? 1),
            )],
            array_slice($variantColumns, 3, null, true),
        );
    }

    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'gallery_id',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 1, true),
            [
                'gallery_id' => (int) (
                    $gallery['id']
                    ?? $image['gallery_id']
                    ?? 0
                ),
            ],
            array_slice($variantColumns, 1, null, true),
        );
    }
    if (mutation_schema_optional_column_available(
        'mutation.thumbnail_metadata_optional',
        'image_thumbnail_variants',
        'thumbnail_rel_path',
        'thumbnail_metadata.record_variant',
    )) {
        $variantColumns = array_merge(
            array_slice($variantColumns, 0, 5, true),
            ['thumbnail_rel_path' => thumbnail_metadata_relative_path(
                $image,
                $size,
                $format,
            )],
            array_slice($variantColumns, 5, null, true),
        );
    }

    try {
        thumbnail_metadata_model_upsert_variant($variantColumns);
    } catch (Throwable $exception) {
        return [
            'status' => $status,
            'valid' => $valid,
            'deleted' => false,
            'reason' => $reason,
            'metadata_written' => false,
            'metadata_error' => $exception->getMessage(),
        ];
    }

    return [
        'status' => $status,
        'valid' => $valid,
        'deleted' => false,
        'reason' => $reason,
        'metadata_written' => true,
        'source_synced' => false,
    ];
}

/**
 * Refresh metadata for all existing thumbnail files belonging to one image.
 *
 * @param array<string,mixed> $image Persisted image row whose files are inspected.
 * @param array<string,mixed> $gallery Owning gallery row used to constrain thumbnail paths.
 * @param ?list<int> $sizes Requested configured sides, or null for all supported sizes.
 * @param bool $deleteInvalid Delete invalid value.
 * @return array{checked:int,valid:int,missing:int,invalid_deleted:int,invalid_files:list<string>,metadata_rows_written?:int,metadata_source_syncs?:int} Refresh counts and invalid paths encountered.
 */
function thumbnail_metadata_refresh_image(
    array $image,
    array $gallery,
    ?array $sizes = null,
    bool $deleteInvalid = true,
): array {
    $sizes = $sizes === null
        ? thumbnail_sizes()
        : array_values(array_unique(array_filter(
            array_map('intval', $sizes),
            static fn(int $size): bool => in_array(
                $size,
                thumbnail_sizes(),
                true,
            ),
        )));

    $checked = 0;
    $valid = 0;
    $missing = 0;
    $invalidDeleted = 0;
    $invalidFiles = [];
    $metadataRowsWritten = 0;
    $metadataSourceSyncs = 0;
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];

    try {
        $sourcePath = image_abs_path($image, $gallery);
    } catch (Throwable) {
        thumbnail_metadata_delete_image_variants($image);
        return [
            'checked' => 0,
            'valid' => 0,
            'missing' => count($sizes) * count($formats),
            'invalid_deleted' => 0,
            'invalid_files' => [],
        ];
    }

    foreach ($sizes as $size) {
        foreach ($formats as $format) {
            $checked++;
            try {
                $thumbnailPath = thumbnail_abs_path(
                    $image,
                    $gallery,
                    (int) $size,
                    $format,
                );
            } catch (RuntimeException) {
                $missing++;
                thumbnail_metadata_delete_variant($image, (int) $size, $format);
                continue;
            }

            if (!is_file($thumbnailPath)) {
                $missing++;
                thumbnail_metadata_delete_variant($image, (int) $size, $format);
                continue;
            }

            $result = thumbnail_metadata_record_file(
                $image,
                $gallery,
                (int) $size,
                $format,
                $thumbnailPath,
                $sourcePath,
                $deleteInvalid,
            );
            if (!empty($result['metadata_written'])) {
                $metadataRowsWritten++;
            }
            if (!empty($result['source_synced'])) {
                $metadataSourceSyncs++;
            }
            if (!empty($result['valid'])) {
                $valid++;
                continue;
            }
            if (!empty($result['deleted'])) {
                $invalidDeleted++;
                $invalidFiles[] = basename($thumbnailPath);
            }
        }
    }

    return [
        'checked' => $checked,
        'valid' => $valid,
        'missing' => $missing,
        'invalid_deleted' => $invalidDeleted,
        'invalid_files' => $invalidFiles,
        'metadata_rows_written' => $metadataRowsWritten,
        'metadata_source_syncs' => $metadataSourceSyncs,
    ];
}

/**
 * Return rows for rendering and the sizes that still need deliberate repair.
 *
 * @param array{id:int|string,gallery_id?:int|string,filename?:string,relative_path?:string,thumbnail_source_identity_version?:int|string|null,url_slug?:string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null,...} $image Source identity and revision fields used to validate metadata and build URLs.
 * @param array{folder_path:string,url_path?:string|null,slug?:string|null,title?:string|null,...} $gallery Owning gallery and public route fields.
 * @param list<int> $sizes Requested derivative widths in pixels.
 * @return array{variants:array<string,array<int,string>>,warmup_sizes:array<int,int>,known_from_db:bool} Verified variant URLs, missing widths and metadata presence.
 */
function thumbnail_metadata_bundle_data(
    array $image,
    array $gallery,
    array $sizes,
): array {
    $variants = ['jpg' => [], 'webp' => []];
    $warmupSizes = [];

    if (
        !thumbnail_legacy_identity_owned($image)
        || !thumbnail_metadata_schema_ready()
    ) {
        return [
            'variants' => $variants,
            'warmup_sizes' => [],
            'known_from_db' => false,
        ];
    }

    $rows = thumbnail_metadata_renderable_rows($image, $sizes);
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    $sizesByFormat = [];
    foreach ($formats as $format) {
        foreach ($rows[$format] as $size => $row) {
            $sizesByFormat[$format][] = (int) $size;
        }
    }
    $variantUrls = public_render_profile_span(
        'thumbnail_metadata_urls',
        static fn(): array => thumbnail_serving_urls(
            $image,
            $gallery,
            $sizesByFormat,
        ),
    );
    foreach ($variantUrls as $format => $urls) {
        $variants[$format] = $urls;
    }

    foreach ($sizes as $size) {
        $size = (int) $size;
        if (
            !isset($variants['jpg'][$size])
            && !isset($variants['webp'][$size])
        ) {
            $warmupSizes[$size] = $size;
        }
    }

    return [
        'variants' => $variants,
        'warmup_sizes' => $warmupSizes,
        'known_from_db' => thumbnail_metadata_image_has_rows($image),
    ];
}

/**
 * Return a compact diagnostic snapshot of thumbnail metadata storage.
 *
 * The snapshot is intentionally suitable for Admin logs. It avoids source paths
 * and EXIF payloads while exposing the information needed to compare the old
 * duplicated schema with the compact derivative-only schema.
 *
 * @return array<string mixed> Structured diagnostic data.
 */
function thumbnail_metadata_storage_snapshot(): array
{
    if (!thumbnail_metadata_schema_ready()) {
        return [
            'available' => false,
            'reason' => 'image_thumbnail_variants_missing',
        ];
    }

    $columns = thumbnail_metadata_table_columns(
        'image_thumbnail_variants',
        true,
    );
    $legacyColumns = array_values(array_filter(
        [
            'gallery_id',
            'thumbnail_rel_path',
            'source_width',
            'source_height',
            'source_mime_type',
            'source_file_size',
            'source_modified_at',
            'source_checksum_sha256',
            'source_exif_orientation',
            'source_exif_json',
        ],
        static fn(string $column): bool => isset($columns[$column]),
    ));

    $snapshot = [
        'available' => true,
        'compact_schema' =>
            $legacyColumns === [] && isset($columns['derivative_version']),
        'legacy_columns_present' => $legacyColumns,
        'variant_columns' => array_keys($columns),
        'row_count' => null,
        'status_counts' => [],
        'data_bytes' => null,
        'index_bytes' => null,
        'total_bytes' => null,
    ];

    try {
        $counts = thumbnail_metadata_model_storage_counts();
        $snapshot['row_count'] = $counts['row_count'];
        $snapshot['status_counts'] = $counts['status_counts'];
    } catch (Throwable $exception) {
        $snapshot['row_count_error'] = $exception->getMessage();
    }

    try {
        $size = thumbnail_metadata_model_storage_size();
        $snapshot['data_bytes'] = $size['data_bytes'];
        $snapshot['index_bytes'] = $size['index_bytes'];
        $snapshot['total_bytes'] = $size['total_bytes'];
    } catch (Throwable $exception) {
        $snapshot['size_error'] = $exception->getMessage();
    }

    return $snapshot;
}
