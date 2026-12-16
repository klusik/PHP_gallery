<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/public_gallery_media_manifest.php
 * Module Type: Service
 *
 * Purpose:
 *   Builds request-local public gallery media data from thumbnail metadata.
 *
 * Responsibilities:
 *   - Prepare visible gallery image thumbnail bundles in one request step
 *   - Reuse durable thumbnail metadata instead of asking each card to discover variants
 *   - Keep legacy thumbnail behavior available when metadata tables are not installed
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
 *   2026-08-11
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Models\thumbnail_metadata_model_public_manifest_rows;
use Throwable;
use function Gallery\Core\image_public_asset_url_with_version;
use function Gallery\Core\image_public_media_url;
use function Gallery\Core\image_public_thumbnail_url;
use function Gallery\Core\image_public_route_url;
use function Gallery\Core\url_for;
use function Gallery\Services\url_rewrite_should_emit_clean_urls;

/**
 * Return unique image rows keyed by their database id.
 *
 * @param list<array{id?:int|string,...}> $images Visible gallery image rows; IDs are cast to positive integers.
 * @return array<int,array{id?:int|string,...}> First row for each positive image ID, keyed by ID; duplicate/invalid IDs are omitted.
 */
function public_gallery_media_manifest_images_by_id(array $images): array
{
    // $imagesById stores visible rows once so later manifest work does not repeat duplicate image ids.
    $imagesById = [];
    foreach ($images as $image) {
        // $imageId stores the image identifier used by thumbnail metadata rows.
        $imageId = (int) ($image['id'] ?? 0);
        if ($imageId <= 0 || array_key_exists($imageId, $imagesById)) {
            continue;
        }
        $imagesById[$imageId] = $image;
    }
    return $imagesById;
}

/**
 * Return normalized configured thumbnail sizes once for the current manifest.
 *
 * @return array<int,int> Thumbnail sizes keyed and valued by size.
 */
function public_gallery_media_manifest_configured_sizes(): array
{
    // $sizes stores every configured derivative size as integers.
    $sizes = [];
    foreach (thumbnail_sizes() as $size) {
        // $size stores one configured thumbnail derivative size.
        $size = (int) $size;
        if ($size > 0) {
            $sizes[$size] = $size;
        }
    }
    ksort($sizes);
    return $sizes;
}

/**
 * Load renderable thumbnail rows for all visible images in one narrow query.
 *
 * The generic metadata preload remains available for legacy callers. This
 * manifest uses a slimmer query and groups rows directly because it needs only
 * the already validated row facts required to build public URLs.
 *
 * @param array<int,array<string,mixed>> $imagesById Image rows keyed by id.
 * @param array<int,int> $sizes Sizes keyed and valued by size.
 * @return array<int,array<string,array<int,array<string,mixed>>>> Rows keyed by image id, format, and size.
 */
function public_gallery_media_manifest_renderable_rows(
    array $imagesById,
    array $sizes,
): array {
    if (!thumbnail_metadata_schema_ready() || !$imagesById || !$sizes) {
        return [];
    }

    // $imageIds stores image ids for the batched metadata lookup.
    $imageIds = array_keys($imagesById);
    // $formats stores only generated formats allowed by the active compatibility policy.
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    $formats = array_values(array_intersect(['jpg', 'webp'], $formats));
    if (!$formats) {
        return [];
    }

    try {
        // $metadataRows stores the measured database result for this manifest-only lookup.
        $metadataRows = public_render_profile_db('media_manifest_query_metadata', static function () use (
            $imageIds,
            $sizes,
            $formats,
        ): array {
            return thumbnail_metadata_model_public_manifest_rows(
                $imageIds,
                array_values($sizes),
                $formats,
                thumbnail_metadata_variant_column_exists('derivative_version'),
            );
        });
    } catch (Throwable) {
        return [];
    }

    public_render_profile_count(
        'thumbnail_manifest_rows_loaded',
        count($metadataRows),
    );

    return public_render_profile_span('media_manifest_group_rows', static function () use (
        $imageIds,
        $imagesById,
        $sizes,
        $formats,
        $metadataRows,
    ): array {
        // $rowsByImage stores renderable rows grouped in the shape expected by the bundle builder.
        $rowsByImage = [];
        foreach ($imageIds as $imageId) {
            $rowsByImage[(int) $imageId] = ['jpg' => [], 'webp' => []];
        }

        foreach ($metadataRows as $row) {
            // $imageId stores the owner image id for this thumbnail metadata row.
            $imageId = (int) ($row['image_id'] ?? 0);
            if (!isset($imagesById[$imageId])) {
                continue;
            }
            // $format stores the thumbnail format for this metadata row.
            $format = (string) ($row['format'] ?? '');
            // $size stores the generated thumbnail size represented by this metadata row.
            $size = (int) ($row['size_px'] ?? 0);
            if (!isset($sizes[$size]) || !in_array($format, $formats, true)) {
                continue;
            }
            if (!thumbnail_metadata_row_is_renderable(
                $row,
                $imagesById[$imageId],
            )) {
                continue;
            }
            $rowsByImage[$imageId][$format][$size] = $row;
        }

        $imagesWithRows = 0;
        foreach ($rowsByImage as $imageId => $rows) {
            ksort($rowsByImage[$imageId]['jpg']);
            ksort($rowsByImage[$imageId]['webp']);
            if (
                ($rowsByImage[$imageId]['jpg'] ?? [])
                || ($rowsByImage[$imageId]['webp'] ?? [])
            ) {
                $imagesWithRows++;
            }
        }
        public_render_profile_count(
            'thumbnail_manifest_images_with_rows',
            $imagesWithRows,
        );

        return $rowsByImage;
    });
}

/**
 * Return the undecorated public image route used to derive media and thumbnail URLs.
 *
 * @param array{url_slug?:string|null,filename?:string|null} $image Image identity used to build the public route.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery route fields used to build the public image route.
 * @return string Public image route without visual-preview query markers.
 */
function public_gallery_media_manifest_image_base_url(
    array $image,
    array $gallery,
): string {
    return rtrim(image_public_route_url($image, $gallery), '/');
}

/**
 * Return a public media URL without repeated generic URL resolution.
 *
 * @param array{url_slug?:string|null,filename?:string|null,id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Public route identity plus source/derivative revision fields used for URL construction and cache invalidation.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery route fields for query-mode media URLs and fallback ownership.
 * @param string $imageBaseUrl Undecorated public image route used to append the clean media suffix before preview markers.
 * @return string Versioned public media URL with preview markers after the complete route path.
 */
function public_gallery_media_manifest_media_url(
    array $image,
    array $gallery,
    string $imageBaseUrl,
): string {
    if (public_path_schema_ready()) {
        if (url_rewrite_should_emit_clean_urls()) {
            return image_public_asset_url_with_version(
                $imageBaseUrl . '/media',
                $image,
            );
        }
        return image_public_media_url($image, $gallery);
    }

    unset($gallery);
    return image_public_asset_url_with_version(url_for('media', [
        'id' => (int) ($image['id'] ?? 0),
    ]), $image);
}

/**
 * Return a public thumbnail URL without repeated generic URL resolution.
 *
 * @param array{url_slug?:string|null,filename?:string|null,id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Public route identity plus source/derivative revision fields used for URL construction and cache invalidation.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery route fields for query-mode thumbnail URLs and fallback ownership.
 * @param string $imageBaseUrl Undecorated public image route used to append the clean thumbnail suffix before preview markers.
 * @param int $size Thumbnail size.
 * @param string $format Thumbnail format.
 * @return string Versioned public thumbnail URL with preview markers after the complete route path.
 */
function public_gallery_media_manifest_variant_url(
    array $image,
    array $gallery,
    string $imageBaseUrl,
    int $size,
    string $format,
): string {
    // $format stores the normalized generated thumbnail format.
    $format = $format === 'webp' ? 'webp' : 'jpg';
    if (public_path_schema_ready()) {
        if (url_rewrite_should_emit_clean_urls()) {
            return image_public_asset_url_with_version(
                $imageBaseUrl . '/thumb-' . (int) $size . '.' . $format,
                $image,
            );
        }
        return image_public_thumbnail_url(
            $image,
            $gallery,
            (int) $size,
            $format,
        );
    }

    return thumbnail_serving_url($image, $gallery, (int) $size, $format);
}

/**
 * Build one thumbnail bundle shape from already loaded durable metadata rows.
 *
 * @param array<string,mixed> $image Image row with source identity fields.
 * @param array<string,mixed> $gallery Gallery row with public route fields.
 * @param array<int,int> $allSizes All configured thumbnail sizes.
 * @param array<string,array<int,array<string,mixed>>> $rows Renderable metadata rows for this image.
 * @param string $imageBaseUrl Public image base URL.
 * @return array{image:array<string,mixed>,gallery:array<string,mixed>,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:array<int,int>} Bundle-compatible thumbnail data.
 */
function public_gallery_media_manifest_metadata_bundle(
    array $image,
    array $gallery,
    array $allSizes,
    array $rows,
    string $imageBaseUrl,
): array {
    // $formats stores the only generated formats allowed into this public bundle.
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    // $boundedSizes stores sizes allowed by gallery-specific thumbnail bounds.
    $boundedSizes = array_values($allSizes);
    if (function_exists('Gallery\\Services\\thumbnail_bound_filter_sizes')) {
        $boundedSizes = thumbnail_bound_filter_sizes(
            $boundedSizes,
            $image,
            $gallery,
        );
    }
    $boundedSizesBySize = [];
    foreach ($boundedSizes as $size) {
        // $size stores one allowed derivative size.
        $size = (int) $size;
        if ($size > 0) {
            $boundedSizesBySize[$size] = $size;
        }
    }
    ksort($boundedSizesBySize);

    // $bundle stores the same structure consumed by thumbnail_picture_html() and thumbnail_bundle_url().
    $bundle = [
        'image' => $image,
        'gallery' => $gallery,
        'media_url' => public_gallery_media_manifest_media_url(
            $image,
            $gallery,
            $imageBaseUrl,
        ),
        'sizes' => array_values($boundedSizesBySize),
        'variants' => [
            'jpg' => [],
            'webp' => [],
        ],
        'warmup_sizes' => [],
    ];

    foreach ($formats as $format) {
        foreach ($rows[$format] ?? [] as $size => $row) {
            // $size stores the generated thumbnail size represented by this metadata row.
            $size = (int) $size;
            if (!isset($boundedSizesBySize[$size])) {
                continue;
            }
            unset($row);
            $bundle['variants'][$format][$size] = public_gallery_media_manifest_variant_url(
                $image,
                $gallery,
                $imageBaseUrl,
                $size,
                $format,
            );
            public_render_profile_count('thumbnail_manifest_variant_hits');
            public_render_profile_count('thumbnail_manifest_url_builds');
        }
        ksort($bundle['variants'][$format]);
    }

    foreach ($boundedSizesBySize as $size) {
        // $size stores one allowed derivative size that may need background repair.
        if (
            !isset($bundle['variants']['jpg'][$size])
            && !isset($bundle['variants']['webp'][$size])
        ) {
            $bundle['warmup_sizes'][$size] = $size;
        }
    }

    return $bundle;
}

/**
 * Select one URL from an already prepared manifest bundle using cheap array reads.
 *
 * @param array{image:array<string,mixed>,gallery:array<string,mixed>,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:array<int,int>} $bundle Prepared thumbnail data.
 * @param int $preferredSize Preferred thumbnail size.
 * @param string $preferredFormat Preferred thumbnail format.
 * @param ?array<int,int> $candidateSizes Candidate sizes already sorted for this bundle.
 * @return string Selected thumbnail URL, falling back to media when no variant exists.
 */
function public_gallery_media_manifest_select_url(
    array $bundle,
    int $preferredSize,
    string $preferredFormat = 'webp',
    ?array $candidateSizes = null,
): string {
    public_render_profile_count('thumbnail_manifest_selection_attempts');
    // $preferredFormat stores the normalized caller preference used for URL selection.
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    $preferredFormat = in_array($preferredFormat, $formats, true)
        ? $preferredFormat
        : (string) ($formats[0] ?? 'webp');
    // $effectiveSize stores the preferred size after optional gallery bounds.
    $effectiveSize = thumbnail_bundle_effective_size(
        $bundle,
        (int) $preferredSize,
    );
    // $variants stores prepared generated URLs indexed by format and size.
    $variants = is_array($bundle['variants'] ?? null)
        ? $bundle['variants']
        : ['jpg' => [], 'webp' => []];

    if (isset($variants[$preferredFormat][$effectiveSize])) {
        public_render_profile_count('thumbnail_manifest_exact_selections');
        return (string) $variants[$preferredFormat][$effectiveSize];
    }

    if ($candidateSizes === null) {
        $candidateSizes = [];
        foreach ($formats as $format) {
            foreach (array_keys($variants[$format] ?? []) as $size) {
                $candidateSizes[(int) $size] = (int) $size;
            }
        }
    }

    usort($candidateSizes, static function (int $left, int $right) use (
        $effectiveSize,
    ): int {
        return abs($left - $effectiveSize) <=> abs($right - $effectiveSize);
    });

    // $formats stores the same fallback order used by the generic bundle resolver.
    $formats = array_values(array_unique(array_merge(
        [$preferredFormat],
        $formats,
    )));
    foreach ($candidateSizes as $size) {
        foreach ($formats as $format) {
            if (isset($variants[$format][$size])) {
                public_render_profile_count('thumbnail_bundle_fallback_hits');
                public_render_profile_count(
                    'thumbnail_manifest_fallback_selections',
                );
                return (string) $variants[$format][$size];
            }
        }
    }

    public_render_profile_count('thumbnail_bundle_media_fallbacks');
    public_render_profile_count('thumbnail_manifest_media_fallback_selections');
    return (string) (
        $bundle['media_url'] ?? image_public_asset_url_with_version(
            url_for('media', ['id' => (int) ($bundle['image']['id'] ?? 0)]),
            (array) ($bundle['image'] ?? []),
        )
    );
}

/**
 * Return candidate sizes present in a prepared manifest bundle.
 *
 * @param array{variants?:array<string,array<int,string>>} $bundle Prepared bundle variant URLs.
 * @return array<int,int> Available generated derivative sizes keyed and valued by size.
 */
function public_gallery_media_manifest_candidate_sizes(array $bundle): array
{
    // $candidateSizes stores generated derivative sizes available for this image.
    $candidateSizes = [];
    $formats = function_exists(
        'Gallery\\Services\\thumbnail_policy_requested_formats',
    )
        ? thumbnail_policy_requested_formats()
        : ['webp'];
    foreach ($formats as $format) {
        foreach (array_keys(
            (array) ($bundle['variants'][$format] ?? []),
        ) as $size) {
            // $size stores one generated derivative size.
            $size = (int) $size;
            if ($size > 0) {
                $candidateSizes[$size] = $size;
            }
        }
    }
    ksort($candidateSizes);
    return $candidateSizes;
}

/**
 * Read the actual dimensions of the URL selected for structured metadata.
 *
 * @param array{media_url:string,variants:array<string,array<int,string>>} $bundle Prepared source and derivative URLs.
 * @param array<string,array<int,array<string,mixed>>> $rows Verified derivative metadata keyed by format and size.
 * @param array{width?:int|string|null,height?:int|string|null,...} $image Persisted source dimensions for an original-media fallback.
 * @param string $url Exact selected content URL.
 * @return array{width:int,height:int}|null Known dimensions, or null for a legacy derivative without dimension metadata.
 */
function public_gallery_media_manifest_content_dimensions(
    array $bundle,
    array $rows,
    array $image,
    string $url,
): ?array {
    $dimensions = $image;
    if ($url !== $bundle['media_url']) {
        $dimensions = [];
        foreach ($rows as $format => $variants) {
            $size = array_search($url, $bundle['variants'][$format] ?? [], true);
            if ($size !== false && isset($variants[$size])) {
                $dimensions = $variants[$size];
                break;
            }
        }
    }

    $width = (int) ($dimensions['width'] ?? 0);
    $height = (int) ($dimensions['height'] ?? 0);
    return $width > 0 && $height > 0 ? ['width' => $width, 'height' => $height] : null;
}

/**
 * Record one manifest-selected URL under a thumbnail purpose label.
 *
 * @param string $purpose Purpose label.
 * @param int $size Thumbnail size.
 * @param string $format Thumbnail format.
 * @return void
 */
function public_gallery_media_manifest_record_purpose(
    string $purpose,
    int $size,
    string $format,
): void {
    public_render_profile_record_thumbnail_purpose(
        $purpose,
        (int) $size,
        $format === 'jpg' ? 'jpg' : 'webp',
        'bundle',
    );
}

/**
 * Build request-local public media data for visible gallery image cards.
 *
 * The returned manifest lets the public controller render cards without calling
 * thumbnail_bundle() for every image. Durable thumbnail metadata is read once
 * with a narrow batched query, then each visible image receives a compatible
 * bundle value that existing thumbnail HTML helpers can consume unchanged.
 *
 * @param list<array{id:int|string,filename:string,title?:string,visibility?:string,sort_order?:int|string,exif_taken_at?:string|null}> $images Visible gallery image rows keyed by the fields consumed by media URL and thumbnail helpers; extra model fields are preserved.
 * @param array{id:int|string,title?:string,folder_path?:string,url_path?:string,slug?:string,visibility?:string} $gallery Current gallery row supplying gallery identity and path/URL context; extra model fields are preserved.
 * @return array<int,array{image:array<string,mixed>,bundle:array{image:array<string,mixed>,gallery:array<string,mixed>,media_url:string,sizes:list<int>,variants:array{jpg:array<int,string>,webp:array<int,string>},warmup_sizes:array<int,int>},preview_url:string,seo_content_url:string,seo_thumbnail_url:string,seo_content_dimensions:?array{width:int,height:int}}> Manifest entries keyed by image ID, with each URL's use and verified content geometry.
 */
function public_gallery_media_manifest(array $images, array $gallery): array
{
    return public_render_profile_span('public_gallery_media_manifest', static function () use (
        $images,
        $gallery,
    ): array {
        // $imagesById stores unique visible image rows for this gallery render.
        $imagesById = public_render_profile_span('media_manifest_collect_images', static fn(): array => public_gallery_media_manifest_images_by_id(
            $images,
        ));
        if (!$imagesById) {
            return [];
        }

        public_render_profile_count(
            'thumbnail_manifest_images',
            count($imagesById),
        );

        // $allSizes stores every configured derivative size so one preload can serve later per-image selection.
        $allSizes = public_render_profile_span('media_manifest_configured_sizes', static fn(): array => public_gallery_media_manifest_configured_sizes());

        // $metadataReady stores whether DB-backed metadata can build bundles without per-card discovery.
        $metadataReady = public_render_profile_span('media_manifest_schema_check', static fn(): bool => thumbnail_metadata_schema_ready());
        // $rowsByImage stores all renderable variant rows discovered for this request in one narrow query.
        $rowsByImage = $metadataReady
            ? public_gallery_media_manifest_renderable_rows(
                $imagesById,
                $allSizes,
            )
            : [];
        // $previewFormat stores the configured browser thumbnail format used by card preview URLs.
        $previewFormat = public_render_profile_span('media_manifest_preview_format', static function (): string {
            $format = function_exists(
                'Gallery\\Services\\thumbnail_preferred_browser_format',
            )
                ? thumbnail_preferred_browser_format()
                : 'jpg';
            return $format === 'webp' ? 'webp' : 'jpg';
        });

        return public_render_profile_span('media_manifest_build_entries', static function () use (
            $imagesById,
            $gallery,
            $allSizes,
            $metadataReady,
            $rowsByImage,
            $previewFormat,
        ): array {
            // $manifest stores prepared media data keyed by image id.
            $manifest = [];
            foreach ($imagesById as $imageId => $image) {
                // $imageBaseUrl stores the public image route once so clean thumbnail URLs can be composed cheaply when rewriting is active.
                $imageBaseUrl = public_gallery_media_manifest_image_base_url(
                    $image,
                    $gallery,
                );
                // $bundle stores thumbnail variants for this image without invoking thumbnail_bundle() when metadata is available.
                $bundle = $metadataReady
                    ? public_render_profile_span('media_manifest_build_bundle', static fn(): array => public_gallery_media_manifest_metadata_bundle(
                        $image,
                        $gallery,
                        $allSizes,
                        $rowsByImage[(int) $imageId] ?? [
                            'jpg' => [],
                            'webp' => [],
                        ],
                        $imageBaseUrl,
                    ))
                    : public_render_profile_with_thumbnail_purpose('media manifest legacy bundle fallback', static fn(): array => thumbnail_bundle(
                        $image,
                    ));

                if ($metadataReady) {
                    public_render_profile_count(
                        'thumbnail_manifest_metadata_bundles',
                    );
                } else {
                    public_render_profile_count(
                        'thumbnail_manifest_legacy_bundles',
                    );
                }

                // $candidateSizes stores generated derivative sizes once for all URL choices below.
                $candidateSizes =
                    public_gallery_media_manifest_candidate_sizes($bundle);
                public_render_profile_count(
                    'thumbnail_manifest_candidate_sizes',
                    count($candidateSizes),
                );
                // $previewUrl stores the lightbox preview URL used by cards, picture manager sharing, and JS metadata.
                $previewUrl = public_gallery_media_manifest_select_url(
                    $bundle,
                    1600,
                    $previewFormat,
                    $candidateSizes,
                );
                public_gallery_media_manifest_record_purpose(
                    'media manifest lightbox preview 1600',
                    1600,
                    $previewFormat,
                );
                // $seoContentUrl stores the crawler content URL selected from the prepared bundle.
                $seoContentUrl = public_gallery_media_manifest_select_url(
                    $bundle,
                    1200,
                    'webp',
                    $candidateSizes,
                );
                public_gallery_media_manifest_record_purpose(
                    'media manifest seo content 1200',
                    1200,
                    'webp',
                );
                // $seoThumbnailUrl stores the crawler thumbnail URL selected from the prepared bundle.
                $seoThumbnailUrl = public_gallery_media_manifest_select_url(
                    $bundle,
                    800,
                    'webp',
                    $candidateSizes,
                );
                public_gallery_media_manifest_record_purpose(
                    'media manifest seo thumbnail 800',
                    800,
                    'webp',
                );

                $manifest[(int) $imageId] = [
                    'image' => $image,
                    'bundle' => $bundle,
                    'preview_url' => $previewUrl,
                    'seo_content_url' => $seoContentUrl,
                    'seo_thumbnail_url' => $seoThumbnailUrl,
                    'seo_content_dimensions' =>
                        public_gallery_media_manifest_content_dimensions(
                            $bundle,
                            $rowsByImage[$imageId] ?? [],
                            $image,
                            $seoContentUrl,
                        ),
                ];
            }

            return $manifest;
        });
    });
}
