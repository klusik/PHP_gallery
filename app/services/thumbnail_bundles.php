<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/thumbnail_bundles.php
 * Module Type: Refactored Module
 *
 * Purpose:
 *   Builds cached thumbnail variant bundles for public rendering.
 *
 * Responsibilities:
 *   - Keep behavior compatible with the previous combined implementation
 *   - Expose focused functions for one admin or thumbnail responsibility
 *   - Avoid coupling unrelated workflows into one large source file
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
 *   2026-05-12
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Core\image_public_asset_url_with_version;
use function Gallery\Core\image_public_media_url;
use function Gallery\Core\is_dng_image_path;
use function Gallery\Core\url_for;

/**
 * Return a stable request-local cache key for one image thumbnail bundle.
 *
 * @param array{id?:int|string,gallery_id?:int|string,relative_path?:string,filename?:string} $image Image identity and source paths used to derive a request-local key.
 * @return string Stable key incorporating image identity, source naming and requested formats.
 */
function thumbnail_bundle_cache_key(array $image): string
{
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    return implode(':', [
        (int) ($image['id'] ?? 0),
        (int) ($image['gallery_id'] ?? 0),
        sha1(
            (string) ($image['relative_path'] ?? '')
                . '|'
                . (string) ($image['filename'] ?? ''),
        ),
        implode(',', $formats),
    ]);
}

/**
 * Return a normalized thumbnail format name supported by the gallery.
 *
 * @param string $format Format value.
 * @return string Text result for the caller.
 */
function thumbnail_bundle_normalize_format(string $format): string
{
    return $format === 'webp' ? 'webp' : 'jpg';
}

/**
 * Return the safe browser media URL used when no generated thumbnail exists.
 *
 * @param array<string,mixed> $image Image row used to construct its authorized original-media URL.
 * @param ?array<string,mixed> $gallery Owning gallery row when already resolved.
 * @return string Safe browser URL for the original media fallback.
 */
function thumbnail_bundle_media_url(array $image, ?array $gallery): string
{
    if ($gallery) {
        return (
            public_path_schema_ready()
                ? image_public_media_url($image, $gallery)
                : image_public_asset_url_with_version(url_for('media', [
                    'id' => $image['id'],
                ]), $image)
        );
    }
    return image_public_asset_url_with_version(url_for('media', [
        'id' => $image['id'],
    ]), $image);
}

/**
 * Warm request-local thumbnail bundles for many image rows.
 *
 * Gallery cards render several direct covers and collage images in one request.
 * Preloading keeps the existing single-image bundle API while allowing durable
 * thumbnail metadata to be read in one batched query.
 *
 * @param array<int,array<string,mixed>> $images Image rows whose bounded ownership and variants will be reused.
 * @return void Primes request-local ownership and thumbnail bundle caches.
 */
function thumbnail_bundles_preload(array $images): void
{
    thumbnail_source_identity_preload($images);
    // $imagesById stores unique image rows keyed by image id.
    $imagesById = [];
    foreach ($images as $image) {
        // $imageId stores the image identifier used by thumbnail metadata rows.
        $imageId = (int) ($image['id'] ?? 0);
        if ($imageId <= 0 || array_key_exists($imageId, $imagesById)) {
            continue;
        }
        $imagesById[$imageId] = $image;
    }
    if (!$imagesById) {
        return;
    }

    // $sizes stores all configured thumbnail sizes used by normal bundle discovery.
    $sizes = array_values(array_unique(array_map('intval', thumbnail_sizes())));
    if (
        function_exists(
            'Gallery\Services\thumbnail_metadata_preload_renderable_rows',
        )
        && thumbnail_metadata_schema_ready()
    ) {
        thumbnail_metadata_preload_renderable_rows(
            array_values($imagesById),
            $sizes,
        );
    }

    foreach ($imagesById as $image) {
        thumbnail_bundle($image);
    }
}

/**
 * Resolve all generated thumbnail variants for one image once during this request.
 *
 * This cache is deliberately request-local. It does not persist thumbnail metadata
 * into the database or filesystem, so newly uploaded images, partially generated
 * thumbnails, deleted thumbnails, regenerated thumbnails, and DNG display
 * derivatives continue to use the existing safe fallback behavior on the next
 * request.
 *
 * @param array<string,mixed> $image Persisted image row with source identity and dimensions.
 * @return array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:array<int,int>,variants:array<string,array<int,string>>,warmup_sizes:array<int,int>} Authorized variants and safe source fallback.
 */
function thumbnail_bundle(array $image): array
{
    static $cache = [];

    public_render_profile_count('thumbnail_bundle_requests');
    // $cacheKey stores the request-local identity for this image and source path.
    $cacheKey = thumbnail_bundle_cache_key($image);
    if (array_key_exists($cacheKey, $cache)) {
        public_render_profile_count('thumbnail_bundle_cache_hits');
        return $cache[$cacheKey];
    }

    public_render_profile_count('thumbnail_bundle_cache_misses');
    return $cache[$cacheKey] = public_render_profile_span(
        'thumbnail_bundle',
        /** Discover authorized variants for this persisted image. @return array<string,mixed> */ static function () use (
            $image,
        ): array {
            // $gallery stores the current gallery row used to build safe thumbnail and media URLs.
            $gallery = find_gallery((int) ($image['gallery_id'] ?? 0)) ?: null;
            // $sizes stores generated thumbnail sizes that are valid for this image in this gallery.
            $sizes = thumbnail_sizes();
            if (
                $gallery
                && function_exists(
                    'Gallery\\Services\\thumbnail_bound_filter_sizes',
                )
            ) {
                $sizes = thumbnail_bound_filter_sizes($sizes, $image, $gallery);
            }
            $sizes = array_values(array_unique(array_map('intval', $sizes)));

            // $bundle stores all safe generated thumbnail URLs discovered for this request.
            $bundle = [
                'image' => $image,
                'gallery' => $gallery,
                'media_url' => thumbnail_bundle_media_url($image, $gallery),
                'sizes' => $sizes,
                'variants' => [
                    'jpg' => [],
                    'webp' => [],
                ],
                'warmup_sizes' => [],
            ];

            if (!$gallery || !thumbnail_legacy_identity_owned($image)) {
                return $bundle;
            }

            if (
                function_exists(
                    'Gallery\\Services\\thumbnail_metadata_schema_ready',
                )
                && thumbnail_metadata_schema_ready()
            ) {
                // $metadata stores renderable thumbnail variants selected from DB state only.
                $metadata = thumbnail_metadata_bundle_data(
                    $image,
                    $gallery,
                    $sizes,
                );
                $bundle['variants'] = $metadata['variants'];
                $bundle['warmup_sizes'] = $metadata['warmup_sizes'];
                foreach (['jpg', 'webp'] as $format) {
                    public_render_profile_count(
                        'thumbnail_bundle_variant_hits',
                        count($bundle['variants'][$format] ?? []),
                    );
                }
                if (!empty($bundle['warmup_sizes'])) {
                    public_render_profile_count(
                        'thumbnail_bundle_metadata_warmup_sizes',
                        count($bundle['warmup_sizes']),
                    );
                }
                return $bundle;
            }

            // Older installations without the metadata migration keep the legacy filesystem lookup path.
            $sourceGeometry = null;
            if (function_exists(
                'Gallery\\Services\\thumbnail_source_geometry_dimensions',
            )) {
                try {
                    // $sourcePath stores the original file path used only for geometry validation.
                    $sourcePath = image_abs_path($image, $gallery);
                    if (is_file($sourcePath)) {
                        $sourceGeometry = thumbnail_source_geometry_dimensions(
                            $sourcePath,
                            $image,
                        );
                    }
                } catch (Throwable) {
                    $sourceGeometry = null;
                }
            }

            $formats = function_exists(
                'Gallery\\Services\\thumbnail_policy_requested_formats',
            )
                ? thumbnail_policy_requested_formats()
                : ['webp'];
            foreach ($sizes as $size) {
                if (!in_array($size, thumbnail_sizes(), true)) {
                    continue;
                }
                foreach ($formats as $format) {
                    try {
                        // $path stores one concrete generated thumbnail candidate.
                        $path = thumbnail_abs_path(
                            $image,
                            $gallery,
                            $size,
                            $format,
                        );
                        if (!public_render_profile_is_file($path)) {
                            continue;
                        }
                        if (
                            is_array($sourceGeometry)
                            && function_exists(
                                'Gallery\\Services\\thumbnail_file_geometry_status',
                            )
                        ) {
                            // $geometryStatus stores whether this cache file still matches the source aspect ratio.
                            $geometryStatus = thumbnail_file_geometry_status(
                                $path,
                                (int) $sourceGeometry['width'],
                                (int) $sourceGeometry['height'],
                                (int) $size,
                            );
                            if (empty($geometryStatus['valid'])) {
                                $bundle['warmup_sizes'][(int) $size] =
                                    (int) $size;
                                public_render_profile_count(
                                    'thumbnail_bundle_invalid_geometry_queued',
                                );
                                continue;
                            }
                        }
                        public_render_profile_count(
                            'thumbnail_bundle_variant_hits',
                        );
                        $bundle['variants'][$format][$size] = thumbnail_serving_url(
                            $image,
                            $gallery,
                            $size,
                            $format,
                        );
                    } catch (RuntimeException) {
                        continue;
                    }
                }
            }

            ksort($bundle['variants']['jpg']);
            ksort($bundle['variants']['webp']);
            return $bundle;
        },
    );
}

/**
 * Return the effective requested thumbnail size for a bundle URL lookup.
 *
 * @param array{image?:array<string,mixed>,gallery?:array<string,mixed>|null,...} $bundle Precomputed image/gallery bundle; gallery bounds are consulted when available.
 * @param int $preferredSize Preferred size value.
 * @return int Effective width selected by gallery bounds, or the unchanged preferred width when no gallery fallback applies.
 */
function thumbnail_bundle_effective_size(array $bundle, int $preferredSize): int
{
    $gallery = $bundle['gallery'] ?? null;
    $image = $bundle['image'] ?? [];
    if (
        is_array($gallery)
        && function_exists('Gallery\\Services\\thumbnail_bound_fallback_size')
    ) {
        return thumbnail_bound_fallback_size($image, $preferredSize, $gallery);
    }
    return $preferredSize;
}

/**
 * Select the best generated thumbnail variant from a precomputed request bundle.
 *
 * @param array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:list<int>} $bundle Precomputed authorized thumbnail variants and original-media fallback.
 * @param int $preferredSize Preferred size value.
 * @param string $preferredFormat Preferred format value.
 * @return array{url:string,size:int,format:string,is_media_fallback:bool,is_exact:bool} Best exact or nearest available variant, falling back to original media when needed.
 */
function thumbnail_bundle_select_variant(
    array $bundle,
    int $preferredSize,
    string $preferredFormat = '',
): array {
    // $preferredFormat stores the caller's preferred browser format.
    $preferredFormat = $preferredFormat !== ''
        ? $preferredFormat
        : (
            function_exists(
                'Gallery\\Services\\thumbnail_preferred_browser_format',
            )
                    ? thumbnail_preferred_browser_format()
                    : 'jpg'
        );
    $preferredFormat = thumbnail_bundle_normalize_format($preferredFormat);
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    if (!in_array($preferredFormat, $formats, true)) {
        $preferredFormat = (string) ($formats[0] ?? 'webp');
    }
    // $effectiveSize stores the size after per-gallery bounds are applied.
    $effectiveSize = thumbnail_bundle_effective_size($bundle, $preferredSize);
    // $variants stores discovered generated variants indexed by format and size.
    $variants = is_array($bundle['variants'] ?? null)
        ? $bundle['variants']
        : ['jpg' => [], 'webp' => []];

    if (isset($variants[$preferredFormat][$effectiveSize])) {
        return [
            'url' => (string) $variants[$preferredFormat][$effectiveSize],
            'size' => $effectiveSize,
            'format' => $preferredFormat,
            'is_media_fallback' => false,
            'is_exact' => true,
        ];
    }

    // $candidateSizes stores existing generated sizes closest to the preferred size first.
    $candidateSizes = [];
    foreach ($formats as $format) {
        foreach (array_keys($variants[$format] ?? []) as $size) {
            $candidateSizes[(int) $size] = (int) $size;
        }
    }
    usort($candidateSizes, static function (int $left, int $right) use (
        $effectiveSize,
    ): int {
        return abs($left - $effectiveSize) <=> abs($right - $effectiveSize);
    });

    // $formats stores the same fallback order used by the legacy resolver.
    $formats = array_values(array_unique(array_merge(
        [$preferredFormat],
        $formats,
    )));
    foreach ($candidateSizes as $size) {
        foreach ($formats as $format) {
            if (isset($variants[$format][$size])) {
                public_render_profile_count('thumbnail_bundle_fallback_hits');
                return [
                    'url' => (string) $variants[$format][$size],
                    'size' => (int) $size,
                    'format' => $format,
                    'is_media_fallback' => false,
                    'is_exact' => false,
                ];
            }
        }
    }

    public_render_profile_count('thumbnail_bundle_media_fallbacks');
    return [
        'url' => (string) (
            $bundle['media_url'] ?? image_public_asset_url_with_version(
                url_for('media', ['id' => (int) ($bundle['image']['id'] ?? 0)]),
                (array) ($bundle['image'] ?? []),
            )
        ),
        'size' => $effectiveSize,
        'format' => 'media',
        'is_media_fallback' => true,
        'is_exact' => false,
    ];
}

/**
 * Return one safe thumbnail URL from a request-local thumbnail bundle.
 *
 * @param array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:list<int>} $bundle Precomputed authorized thumbnail variants and original-media fallback.
 * @param int $preferredSize Preferred size value.
 * @param string $preferredFormat Preferred format value.
 * @return string Selected variant or original-media fallback URL.
 */
function thumbnail_bundle_url(
    array $bundle,
    int $preferredSize,
    string $preferredFormat = '',
): string {
    $preferredFormat = $preferredFormat !== ''
        ? $preferredFormat
        : (
            function_exists(
                'Gallery\\Services\\thumbnail_preferred_browser_format',
            )
                    ? thumbnail_preferred_browser_format()
                    : 'jpg'
        );
    $format = thumbnail_bundle_normalize_format($preferredFormat);
    public_render_profile_record_thumbnail_purpose(
        null,
        $preferredSize,
        $format,
        'bundle',
    );
    $selected = thumbnail_bundle_select_variant(
        $bundle,
        $preferredSize,
        $preferredFormat,
    );
    return (string) $selected['url'];
}

/**
 * Build the authorized pixel-density candidates used by progressive lightbox zoom.
 *
 * URLs are supplied by the existing protected thumbnail and media presentation
 * paths. This helper adds only bounded geometry metadata; it never constructs a
 * raw-file URL or performs filesystem work.
 *
 * @param array<string,mixed> $image Image row with source dimensions and identity.
 * @param string $previewUrl Existing protected preview URL.
 * @param string $fullUrl Existing protected browser-displayable media URL.
 * @param ?array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:list<int>} $bundle Optional request-local bundle used to determine the preview derivative size.
 * @return array<int,array{src:string,width:int,height:int,kind:string}> Ordered safe source candidates.
 */
function lightbox_zoom_quality_candidates(
    array $image,
    string $previewUrl,
    string $fullUrl,
    ?array $bundle = null,
): array {
    $dimensions = function_exists(
        'Gallery\\Services\\thumbnail_metadata_image_display_dimensions',
    )
        ? thumbnail_metadata_image_display_dimensions($image)
        : null;
    $sourceWidth = max(0, min(
        100000,
        (int) ($dimensions['width'] ?? $image['width'] ?? 0),
    ));
    $sourceHeight = max(0, min(
        100000,
        (int) ($dimensions['height'] ?? $image['height'] ?? 0),
    ));
    if ($sourceWidth <= 0 || $sourceHeight <= 0) {
        return [];
    }

    $candidatesByUrl = [];
    if ($previewUrl !== '') {
        $previewMaxSide = 1600;
        if (is_array($bundle)) {
            foreach (['jpg', 'webp'] as $format) {
                foreach ((array) (
                    $bundle['variants'][$format] ?? []
                ) as $size => $variantUrl) {
                    if ((string) $variantUrl === $previewUrl) {
                        $previewMaxSide = max(1, min(100000, (int) $size));
                        break 2;
                    }
                }
            }
        }
        $previewDimensions = thumbnail_expected_dimensions(
            $sourceWidth,
            $sourceHeight,
            $previewMaxSide,
        );
        $candidatesByUrl[$previewUrl] = [
            'src' => $previewUrl,
            'width' => (int) $previewDimensions['width'],
            'height' => (int) $previewDimensions['height'],
            'kind' => 'preview',
        ];
    }

    if ($fullUrl !== '') {
        $fullCandidate = [
            'src' => $fullUrl,
            'width' => $sourceWidth,
            'height' => $sourceHeight,
            'kind' => 'full',
        ];
        if (
            !isset($candidatesByUrl[$fullUrl])
            || (int) $candidatesByUrl[$fullUrl]['width'] < $sourceWidth
        ) {
            $candidatesByUrl[$fullUrl] = $fullCandidate;
        }
    }

    $candidates = array_values($candidatesByUrl);
    usort(
        $candidates,
        static fn(array $left, array $right): int => (
            (int) $left['width'] <=> (int) $right['width']
        ),
    );
    return $candidates;
}

/**
 * Return geometry keyed by the protected preview and full source aliases.
 *
 * The existing candidate builder remains authoritative for selected variant,
 * URL coalescing and rotation-aware dimensions. Empty aliases are omitted.
 *
 * @param array<string,mixed> $image Image metadata with display dimensions.
 * @param string $previewUrl Already-authorized preview URL.
 * @param string $fullUrl Already-authorized original-media URL.
 * @param ?array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:list<int>} $bundle Optional prepared thumbnail bundle.
 * @return array{preview?:array{int,int},full?:array{int,int}} Dimensions for each supplied source alias.
 */
function lightbox_zoom_quality_dimensions(
    array $image,
    string $previewUrl,
    string $fullUrl,
    ?array $bundle = null,
): array {
    $dimensions = [];
    foreach (lightbox_zoom_quality_candidates(
        $image,
        $previewUrl,
        $fullUrl,
        $bundle,
    ) as $candidate) {
        $source = (string) ($candidate['src'] ?? '');
        $geometry = [
            (int) ($candidate['width'] ?? 0),
            (int) ($candidate['height'] ?? 0),
        ];
        if ($source === '') {
            continue;
        }
        if ($source === $previewUrl && $previewUrl !== $fullUrl) {
            $dimensions['preview'] = $geometry;
        }
        if ($source === $fullUrl) {
            $dimensions['full'] = $geometry;
        }
    }
    return $dimensions;
}

/**
 * Read the indexed byte size for the ordinary original served by the media route.
 * DNG masters have a separate file identity and no indexed master size. A stale
 * row or a missing original can also resolve to a smaller derivative at request time.
 * @param array{relative_path?:string,filename?:string,mime_type?:string|null,file_size?:int|string|null} $image Authorized image row with indexed original metadata.
 * @return ?int Positive indexed byte count, or null when the displayed variant is unknown.
 */
function lightbox_original_encoded_bytes(array $image): ?int
{
    if (is_dng_image_path((string) ($image['relative_path'] ?? $image['filename'] ?? ''))
        || !str_starts_with((string) ($image['mime_type'] ?? ''), 'image/')) {
        return null;
    }
    $value = $image['file_size'] ?? null;
    $bytes = is_int($value) || is_string($value)
        ? filter_var($value, FILTER_VALIDATE_INT) : null;
    return is_int($bytes) && $bytes > 0 ? $bytes : null;
}

/**
 * Return a srcset string using only variants already resolved in a thumbnail bundle.
 *
 * @param array{image:array<string,mixed>,gallery:array<string,mixed>|null,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:list<int>} $bundle Precomputed authorized variants and source metadata.
 * @param list<int> $sizes Candidate maximum sides requested by the card.
 * @param string $format Requested variant format, normalized to jpg or webp.
 * @return string Comma-separated srcset entries for available bounded variants, or an empty string.
 */
function thumbnail_bundle_srcset(
    array $bundle,
    array $sizes,
    string $format,
): string {
    // $format stores the requested image format for this source set.
    $format = thumbnail_bundle_normalize_format($format);
    if (
        function_exists('Gallery\\Services\\thumbnail_policy_format_allowed')
        && !thumbnail_policy_format_allowed($format)
    ) {
        return '';
    }
    // $variants stores discovered generated thumbnails for the requested format.
    $variants = is_array($bundle['variants'][$format] ?? null)
        ? $bundle['variants'][$format]
        : [];
    if (!$variants) {
        return '';
    }

    // $requestedSizes stores caller-requested candidates after gallery-specific bounds.
    $requestedSizes = array_values(array_unique(array_map('intval', $sizes)));
    $gallery = $bundle['gallery'] ?? null;
    $image = $bundle['image'] ?? [];
    if (
        is_array($gallery)
        && function_exists('Gallery\\Services\\thumbnail_bound_filter_sizes')
    ) {
        $requestedSizes = thumbnail_bound_filter_sizes(
            $requestedSizes,
            $image,
            $gallery,
        );
    }

    // $entries stores srcset candidates that already exist on disk.
    $entries = [];
    foreach ($requestedSizes as $size) {
        $size = (int) $size;
        if (isset($variants[$size])) {
            $entries[] = (string) $variants[$size] . ' ' . $size . 'w';
        }
    }
    return implode(', ', $entries);
}
