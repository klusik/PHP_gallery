<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/thumbnail_bounds.php
 * Module Type: Service
 *
 * Purpose:
 *   Stores optional per-gallery and per-image responsive thumbnail size bounds.
 *
 * Responsibilities:
 *   - Keep thumbnail bounds nullable so existing automatic behavior remains unchanged
 *   - Validate submitted Admin min/max values against generated thumbnail sizes
 *   - Provide small rendering helpers for Admin forms
 *   - Support explicit recursive gallery saves when requested by the admin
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

require_once __DIR__ . '/gallery_edit_concurrency.php';

use function Gallery\Core\e;
use function Gallery\Core\normalize_relative_path;
use function Gallery\Core\now_sql;
use function Gallery\Models\gallery_model_branch_ids_by_folder_path;
use function Gallery\Models\gallery_model_set_thumbnail_bounds;

/**
 * Return true when thumbnail-bound columns are available for galleries and images.
 *
 * @return bool True when the condition matches.
 */
function thumbnail_bounds_schema_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $ready =
        db_column_exists('galleries', 'thumbnail_min_size')
        && db_column_exists('galleries', 'thumbnail_max_size')
        && db_column_exists('images', 'thumbnail_min_size')
        && db_column_exists('images', 'thumbnail_max_size');
    return $ready;
}

/**
 * Return slider options as integers with the virtual Auto sentinel at both ends.
 *
 * @return list<int> Available thumbnail widths, including the zero Auto sentinel.
 */
function thumbnail_bound_slider_values(): array
{
    return array_values(array_unique(array_merge([0], thumbnail_sizes())));
}

/**
 * Convert a stored thumbnail-bound value to the slider sentinel when unset.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Stored value cast to integer before checking the generated size list.
 * @return int A supported width, or zero to represent automatic sizing.
 */
function thumbnail_bound_form_value(mixed $value): int
{
    $size = (int) ($value ?? 0);
    return in_array($size, thumbnail_sizes(), true) ? $size : 0;
}

/**
 * Sanitize a posted thumbnail-bound value.
 *
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Submitted value cast to integer before validation against the generated size list.
 * @return ?int Supported width, or null when unset or unsupported.
 */
function thumbnail_bound_post_value(mixed $value): ?int
{
    $size = (int) ($value ?? 0);
    if ($size === 0) {
        return null;
    }
    return in_array($size, thumbnail_sizes(), true) ? $size : null;
}

/**
 * Normalize a submitted thumbnail-bound pair, preserving Auto when either side is unset.
 *
 * @param string $prefix Form field prefix used for the min/max pair.
 * @param array<array-key,mixed> $input Submitted form values.
 * @return array{?int,?int} Normalized minimum and maximum; null represents Auto.
 */
function thumbnail_bound_pair_from_post(string $prefix, array $input): array
{
    $minSize = thumbnail_bound_post_value($input[$prefix . '_min_size'] ?? 0);
    $maxSize = thumbnail_bound_post_value($input[$prefix . '_max_size'] ?? 0);
    if ($minSize !== null && $maxSize !== null && $minSize > $maxSize) {
        $temporarySize = $minSize;
        $minSize = $maxSize;
        $maxSize = $temporarySize;
    }
    return [$minSize, $maxSize];
}

/**
 * Return gallery IDs for one gallery and all descendants based on folder paths.
 *
 * @param array{id:int|string,folder_path?:string} $gallery Gallery identity and normalized relative folder path.
 * @return list<int> Root gallery ID and all descendant gallery IDs in its folder branch.
 */
function thumbnail_bound_gallery_branch_ids(array $gallery): array
{
    $folderPath = normalize_relative_path(
        (string) ($gallery['folder_path'] ?? ''),
    );
    if ($folderPath === '') {
        return [(int) $gallery['id']];
    }
    return gallery_model_branch_ids_by_folder_path(
        (int) $gallery['id'],
        $folderPath,
    );
}

/**
 * Apply gallery thumbnail bounds to one gallery or its whole descendant branch.
 *
 * @param array{id:int|string} $gallery Target identity; the current branch is reloaded after acquiring ownership.
 * @param ?int $minSize Min size value.
 * @param ?int $maxSize Max size value.
 * @param bool $recursive Recursive value.
 * @return int Integer result for the caller.
 */
function save_gallery_thumbnail_bounds(
    array $gallery,
    ?int $minSize,
    ?int $maxSize,
    bool $recursive,
): int {
    $writerLock = gallery_edit_writer_begin();
    try {
        return save_gallery_thumbnail_bounds_owned(
            $gallery,
            $minSize,
            $maxSize,
            $recursive,
        );
    } finally {
        gallery_edit_writer_end($writerLock);
    }
}

/**
 * Persist gallery thumbnail bounds and refresh affected sidecars.
 *
 * Internal implementation: enter through save_gallery_thumbnail_bounds() so
 * reads, early returns and failure cleanup remain inside the same writer lease.
 *
 * @param array{id:int|string} $gallery Target gallery identity; recursive paths are refreshed under ownership.
 * @param ?int $minSize Optional minimum thumbnail size.
 * @param ?int $maxSize Optional maximum thumbnail size.
 * @param bool $recursive Whether the current descendant branch is included.
 * @return int Number of changed gallery rows.
 * @author Rudolf Klusal
 */
function save_gallery_thumbnail_bounds_owned(
    array $gallery,
    ?int $minSize,
    ?int $maxSize,
    bool $recursive,
): int {
    if (!thumbnail_bounds_schema_ready()) {
        return 0;
    }
    // A caller can retain a row across requests; resolve the current branch
    // only after ownership so an old folder path cannot select other galleries.
    $gallery = find_gallery((int) ($gallery['id'] ?? 0), true);
    if (!$gallery) {
        return 0;
    }
    $galleryIds = $recursive
        ? thumbnail_bound_gallery_branch_ids($gallery)
        : [(int) $gallery['id']];
    $changedRows = gallery_model_set_thumbnail_bounds(
        $galleryIds,
        $minSize,
        $maxSize,
        now_sql(),
    );
    if (function_exists('Gallery\\Services\\write_gallery_sidecar')) {
        foreach ($galleryIds as $galleryId) {
            $updatedGallery = find_gallery((int) $galleryId, true);
            if ($updatedGallery) {
                write_gallery_sidecar($updatedGallery);
            }
        }
    }
    return $changedRows;
}

/**
 * Prepare one thumbnail-bound slider view model for Admin forms.
 *
 * @param ?int $storedMinSize Stored minimum size.
 * @param ?int $storedMaxSize Stored maximum size.
 * @return array{values:array<int,int>,min_index:int,max_index:int} Prepared slider state.
 */
function admin_thumbnail_bound_slider_state(
    ?int $storedMinSize,
    ?int $storedMaxSize,
): array {
    $values = thumbnail_bound_slider_values();
    $maxIndex = max(0, count($values) - 1);
    $minIndex = array_search(
        thumbnail_bound_form_value($storedMinSize),
        $values,
        true,
    );
    $maxValue = thumbnail_bound_form_value($storedMaxSize);
    $maxIndexValue = $maxValue === 0
        ? $maxIndex
        : array_search($maxValue, $values, true);
    $minIndex = $minIndex === false ? 0 : (int) $minIndex;
    $maxIndexValue = $maxIndexValue === false
        ? $maxIndex
        : (int) $maxIndexValue;
    if ($minIndex > $maxIndexValue) {
        $minIndex = $maxIndexValue;
    }
    return [
        'values' => $values,
        'min_index' => $minIndex,
        'max_index' => $maxIndexValue,
    ];
}

/**
 * Return the nearest generated thumbnail size inside the supplied bounds.
 *
 * @param int $size Size value.
 * @param ?int $minSize Min size value.
 * @param ?int $maxSize Max size value.
 * @return int Integer result for the caller.
 */
function thumbnail_bound_clamp_size(
    int $size,
    ?int $minSize,
    ?int $maxSize,
): int {
    $availableSizes = thumbnail_sizes();
    if (!in_array($size, $availableSizes, true)) {
        usort(
            $availableSizes,
            static fn(int $left, int $right): int => (
                abs($left - $size) <=> abs($right - $size)
            ),
        );
        $size = $availableSizes[0] ?? $size;
    }
    if ($minSize !== null && $size < $minSize) {
        $size = $minSize;
    }
    if ($maxSize !== null && $size > $maxSize) {
        $size = $maxSize;
    }
    return in_array($size, thumbnail_sizes(), true)
        ? $size
        : thumbnail_sizes()[0] ?? 300;
}

/**
 * Return effective thumbnail bounds for one image, with image values taking precedence over gallery values.
 *
 * @param array{gallery_id?:int|string,thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $image Image row with optional per-image bounds.
 * @param ?array{thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $gallery Optional owning gallery row with inherited bounds.
 * @return array{0:?int,1:?int} Effective minimum and maximum sizes, with image values taking precedence.
 */
function thumbnail_bound_effective_pair(
    array $image,
    ?array $gallery = null,
): array {
    if (!thumbnail_bounds_schema_ready()) {
        return [null, null];
    }

    if ($gallery === null && isset($image['gallery_id'])) {
        $gallery = find_gallery((int) $image['gallery_id']);
    }

    $galleryMinSize = thumbnail_bound_post_value(
        $gallery['thumbnail_min_size'] ?? null,
    );
    $galleryMaxSize = thumbnail_bound_post_value(
        $gallery['thumbnail_max_size'] ?? null,
    );
    $imageMinSize = thumbnail_bound_post_value(
        $image['thumbnail_min_size'] ?? null,
    );
    $imageMaxSize = thumbnail_bound_post_value(
        $image['thumbnail_max_size'] ?? null,
    );

    $minSize = $imageMinSize ?? $galleryMinSize;
    $maxSize = $imageMaxSize ?? $galleryMaxSize;
    if ($minSize !== null && $maxSize !== null && $minSize > $maxSize) {
        $temporarySize = $minSize;
        $minSize = $maxSize;
        $maxSize = $temporarySize;
    }
    return [$minSize, $maxSize];
}

/**
 * Filter responsive thumbnail candidates so browser auto-selection respects configured guardrails.
 *
 * @param list<int> $sizes Available thumbnail candidate sizes.
 * @param array{gallery_id?:int|string,thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $image Image row with optional per-image bounds.
 * @param ?array{thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $gallery Optional owning gallery row with inherited bounds.
 * @return list<int> Unique available sizes inside the bounds, or one clamped fallback size when none remain.
 */
function thumbnail_bound_filter_sizes(
    array $sizes,
    array $image,
    ?array $gallery = null,
): array {
    [$minSize, $maxSize] = thumbnail_bound_effective_pair($image, $gallery);
    if ($minSize === null && $maxSize === null) {
        return $sizes;
    }

    $filteredSizes = [];
    foreach ($sizes as $size) {
        $size = (int) $size;
        if ($minSize !== null && $size < $minSize) {
            continue;
        }
        if ($maxSize !== null && $size > $maxSize) {
            continue;
        }
        $filteredSizes[] = $size;
    }

    if ($filteredSizes !== []) {
        return array_values(array_unique($filteredSizes));
    }

    $preferredSize = (int) ($sizes[0] ?? thumbnail_sizes()[0] ?? 300);
    return [thumbnail_bound_clamp_size($preferredSize, $minSize, $maxSize)];
}

/**
 * Clamp a requested fallback thumbnail size to the effective guardrails for one image.
 *
 * @param array{gallery_id?:int|string,thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $image Image row with optional per-image bounds.
 * @param int $fallbackSize Fallback size value.
 * @param ?array{thumbnail_min_size?:int|string|null,thumbnail_max_size?:int|string|null} $gallery Optional owning gallery row with inherited bounds.
 * @return int Integer result for the caller.
 */
function thumbnail_bound_fallback_size(
    array $image,
    int $fallbackSize,
    ?array $gallery = null,
): int {
    [$minSize, $maxSize] = thumbnail_bound_effective_pair($image, $gallery);
    if ($minSize === null && $maxSize === null) {
        return $fallbackSize;
    }
    return thumbnail_bound_clamp_size($fallbackSize, $minSize, $maxSize);
}
