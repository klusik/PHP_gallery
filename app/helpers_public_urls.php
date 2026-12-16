<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/helpers_public_urls.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Provides public gallery/image URL, SEO metadata, social preview, and sitemap rendering helpers.
 *
 * Responsibilities:
 *   - Support shared project infrastructure
 *   - Keep behavior compatible with existing controllers and services
 *   - Avoid unnecessary coupling to presentation code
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

namespace Gallery\Core;

use PDO;
use RuntimeException;
use function Gallery\Controllers\public_gallery_json_ld_view_model;
use function Gallery\Controllers\public_seo_tags_view_model;
use function Gallery\Services\app_setting;
use function Gallery\Services\application_update_nav_label;
use function Gallery\Services\application_update_pending;
use function Gallery\Services\cms_github_project_url;
use function Gallery\Services\custom_css_path;
use function Gallery\Services\custom_css_url;
use function Gallery\Services\dev_mode_enabled;
use function Gallery\Services\dng_conversion_supported;
use function Gallery\Services\favicon_asset_url;
use function Gallery\Services\feature_flag_enabled;
use function Gallery\Services\find_gallery;
use function Gallery\Services\gallery_branding_asset_url;
use function Gallery\Services\gallery_branding_schema_ready;
use function Gallery\Services\gallery_cover_collage_images;
use function Gallery\Services\gallery_cover_image;
use function Gallery\Services\gallery_nsfw_requirement;
use function Gallery\Services\heic_conversion_supported;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\public_gallery_metadata;
use function Gallery\Services\gallery_description_metadata_text;
use function Gallery\Services\public_gallery_sitemap_entries;
use function Gallery\Services\public_render_profile_count;
use function Gallery\Services\public_render_profile_with_thumbnail_purpose;
use function Gallery\Services\public_sitemap_entries;
use function Gallery\Core\public_visual_preview_url;
use function Gallery\Services\public_sitemap_image_last_modified;
use function Gallery\Services\public_sitemap_lastmod;
use function Gallery\Services\site_name;
use function Gallery\Services\t;
use function Gallery\Services\theme_branding_asset_url;
use function Gallery\Services\theme_favorite_gallery_navigation_items;
use function Gallery\Services\theme_page_width_mode;
use function Gallery\Services\theme_settings;
use function Gallery\Services\thumbnail_abs_path;
use function Gallery\Services\thumbnail_bound_filter_sizes;
use function Gallery\Services\thumbnail_existing_fallback;
use function Gallery\Services\thumbnail_metadata_select_renderable_variant;
use function Gallery\Services\thumbnail_serving_url;
use function Gallery\Services\thumbnail_sizes;
use function Gallery\Services\thumbnail_url;
use function Gallery\Services\translation_active_language;
use function Gallery\Services\translation_default_language;
use function Gallery\Services\translation_load_language;
use function Gallery\Services\url_rewrite_should_emit_clean_urls;
use function Gallery\Views\view_admin_menu_item_is_active;
use function Gallery\Views\view_admin_menu_structure;
use function Gallery\Views\view_cms_browser_i18n_strings;
use function Gallery\Views\view_public_header_branding_model;
use function Gallery\Views\view_render_admin_sidebar;
use function Gallery\Views\view_render_admin_subtab_panel;
use function Gallery\Views\view_render_admin_subtabs;
use function Gallery\Views\view_render_admin_tab_panel;
use function Gallery\Views\view_render_admin_tabs;
use function Gallery\Views\view_render_browser_i18n_script;
use function Gallery\Views\view_render_footer;
use function Gallery\Views\view_render_gallery_json_ld;
use function Gallery\Views\view_render_header;
use function Gallery\Views\view_render_link_tag;
use function Gallery\Views\view_render_meta_tag;
use function Gallery\Views\view_render_missing_admin_email_notice;
use function Gallery\Views\view_render_public_seo_tags;

/**
 * Encode one relative gallery path for clean public URLs while preserving slashes.
 *
 * @param string $folderPath Folder path filesystem path.
 * @return string Encoded public route segment with slash hierarchy preserved.
 */
function gallery_public_path_segment(string $folderPath): string
{
    return public_path_segment($folderPath);
}

/**
 * Build a compact presentation destination in the installation's route mode.
 * @param string $code Registered eight-character presentation code.
 * @return string Root presentation URL or query equivalent without preview,
 *     locale, pagination or playback options, which belong to the stored snapshot.
 */
function presentation_public_url(string $code): string
{
    return base_url(
        (url_rewrite_should_emit_clean_urls() ? '' : 'index.php?')
            . 'presentation=' . rawurlencode($code),
    );
}

/**
 * Build the preferred public URL for one gallery, using its clean public path and active preview audience state when available.
 *
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the preferred route.
 * @return string Public gallery URL in the configured route mode; marked preview uses the actual mount and browser origin while ordinary clean URLs retain the configured public base.
 */
function gallery_public_url(array $gallery): string
{
    // $urlPath stores an intermediate value used by the surrounding gallery workflow.
    $urlPath = trim((string) ($gallery['url_path'] ?? ''), '/');
    if ($urlPath === '') {
        // A globally unique stored slug is a safer legacy fallback than exposing
        // physical folder names containing spaces, accents, or private naming.
        $urlPath = trim((string) ($gallery['slug'] ?? ''), '/');
    }
    if ($urlPath === '') {
        $folderName = basename(str_replace(
            '\\',
            '/',
            trim((string) ($gallery['folder_path'] ?? ''), '/'),
        ));
        $urlPath = slugify(
            (string) ($gallery['title'] ?? '' ?: $folderName ?: 'gallery'),
        );
    }
    if (!url_rewrite_should_emit_clean_urls()) {
        return url_for('gallery', ['public_path' => $urlPath]);
    }
    $routePath = 'gallery/' . public_path_segment($urlPath) . '/';
    $url = (string) ($_GET['preview'] ?? '') === 'visual'
        ? request_mount_url($routePath)
        : public_base_url() . '/' . $routePath;
    return (string) ($_GET['preview'] ?? '') === 'visual'
        ? public_visual_preview_url(
            $url,
            (string) ($_GET['view_as'] ?? '') === 'anonymous',
        )
        : $url;
}

/**
 * Build the route-level public path for one image.
 *
 * The returned value is independent from URL rewrite support so callers can
 * safely choose either clean path routing or index.php query-string routing.
 *
 * @param array{url_slug?:string|null,filename?:string|null} $image Image URL slug or source filename fallback.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the preferred route.
 * @return string Public gallery/image path without a leading or trailing slash.
 */
function image_public_route_path(array $image, array $gallery): string
{
    // $slug stores the stable public image slug used by both routing modes.
    $slug = trim((string) ($image['url_slug'] ?? ''));
    if ($slug === '') {
        $slug = slugify(pathinfo(
            (string) ($image['filename'] ?? 'image'),
            PATHINFO_FILENAME,
        ));
    } else {
        $slug = slugify($slug);
    }

    // $urlPath stores the gallery portion of the public route.
    $urlPath = trim((string) ($gallery['url_path'] ?? ''), '/');
    if ($urlPath === '') {
        $urlPath = trim((string) ($gallery['slug'] ?? ''), '/');
    }
    if ($urlPath === '') {
        $folderName = basename(str_replace(
            '\\',
            '/',
            trim((string) ($gallery['folder_path'] ?? ''), '/'),
        ));
        $urlPath = slugify(
            (string) ($gallery['title'] ?? '' ?: $folderName ?: 'gallery'),
        );
    }

    return trim($urlPath . '/' . $slug, '/');
}

/**
 * Build the public image route without adding visual-preview query markers.
 *
 * Asset URL owners append `/media` or a thumbnail suffix to this undecorated
 * route before adding preview context, so clean-route query strings stay after
 * the complete path.
 *
 * @param array{url_slug?:string|null,filename?:string|null} $image Image URL slug or source filename fallback.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the route.
 * @return string Undecorated public image route; marked preview uses a root-relative request mount and ordinary clean URLs retain the configured public base.
 */
function image_public_route_url(array $image, array $gallery): string
{
    $publicPath = image_public_route_path($image, $gallery);
    if (!url_rewrite_should_emit_clean_urls()) {
        return base_url(
            'index.php?'
                . http_build_query([
                    'page' => 'gallery',
                    'public_path' => $publicPath,
                ]),
        );
    }
    $routePath = 'gallery/' . public_path_segment($publicPath) . '/';
    return (string) ($_GET['preview'] ?? '') === 'visual'
        ? request_mount_url($routePath)
        : public_base_url() . '/' . $routePath;
}

/**
 * Build the preferred public URL for one image detail page, retaining visual-preview navigation state.
 *
 * @param array{url_slug?:string|null,filename?:string|null} $image Image URL slug or source filename fallback.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the preferred route.
 * @return string Public gallery/image URL in the configured route mode.
 */
function image_public_url(array $image, array $gallery): string
{
    $url = image_public_route_url($image, $gallery);
    return (string) ($_GET['preview'] ?? '') === 'visual'
        ? public_visual_preview_url(
            $url,
            (string) ($_GET['view_as'] ?? '') === 'anonymous',
        )
        : $url;
}

/**
 * Build the preferred public media URL for one original image file.
 *
 * Query-string installations must use the dedicated public_media route rather
 * than appending /media after an index.php query string.
 *
 * @param array{url_slug?:string|null,filename?:string|null,id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Public route identity plus source/derivative revision fields used for URL construction and cache invalidation.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the preferred route.
 * @return string Versioned original-media URL with preview markers after the complete route path.
 */
function image_public_media_url(array $image, array $gallery): string
{
    if (!url_rewrite_should_emit_clean_urls()) {
        return image_public_asset_url_with_version(
            url_for('public_media', ['public_path' => image_public_route_path(
                $image,
                $gallery,
            )]),
            $image,
        );
    }
    return image_public_asset_url_with_version(
        rtrim(image_public_route_url($image, $gallery), '/') . '/media',
        $image,
    );
}

/**
 * Return a public media or thumbnail URL with a stable cache-version parameter.
 *
 * Public media responses are intentionally cacheable for a long time. The URL
 * therefore must change when an image row is replaced, rescanned, or its
 * thumbnail derivative generation is invalidated. Appending one ordinary query
 * parameter works in both clean-rewrite and index.php query-string routing modes
 * and prevents a newly uploaded image from inheriting browser-cached bytes from
 * an older deleted image that reused the same public slug. Preview requests also
 * retain their same-origin route and audience markers without decorating external URLs.
 *
 * @param string $url Public media or thumbnail URL.
 * @param array{id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Image identity and source/derivative revision fields used for cache invalidation.
 * @return string Versioned public URL.
 */
function image_public_asset_url_with_version(string $url, array $image): string
{
    return image_public_asset_url_with_cache_version(
        $url,
        image_public_asset_version($image),
    );
}

/**
 * Decorate a complete asset route with preview state and its prepared revision.
 *
 * @param string $url Complete public media or thumbnail route.
 * @param string $version Cache revision prepared from the current image row.
 * @return string Preview-aware URL with the unchanged revision query encoding.
 */
function image_public_asset_url_with_cache_version(
    string $url,
    string $version,
): string {
    if ((string) ($_GET['preview'] ?? '') === 'visual') {
        $url = public_visual_preview_url(
            $url,
            (string) ($_GET['view_as'] ?? '') === 'anonymous',
        );
    }
    // $version represents source/derivative identity, never authorization.
    if ($version === '') {
        return $url;
    }

    // $separator keeps query-string installations valid while clean URLs use the normal first query parameter.
    $separator = str_contains($url, '?') ? '&' : '?';
    return $url . $separator . 'v=' . rawurlencode($version);
}

/**
 * Build a stable cache version for media and thumbnail URLs.
 *
 * The database image id prevents a delete/re-upload cycle from reusing the old
 * immutable browser cache entry. Source checksum/modification metadata detects
 * in-place replacements, while thumbnail_derivative_version follows the existing
 * scanner invalidation lifecycle for regenerated derivatives. The explicit
 * revision prefix invalidates URLs produced before this cache-safety fix.
 *
 * @param array{id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Image identity and source/derivative revision fields used for cache invalidation.
 * @return string Compact cache version.
 */
function image_public_asset_version(array $image): string
{
    // $identity stores only durable image/source fields already present on normal image rows.
    $identity = implode('|', [
        'media-cache-v2',
        (string) (int) ($image['id'] ?? 0),
        (string) ($image['checksum_sha256'] ?? ''),
        (string) ($image['modified_at'] ?? ''),
        (string) (int) ($image['file_size'] ?? 0),
        (string) ($image['relative_path_hash'] ?? ''),
        (string) max(1, (int) ($image['thumbnail_derivative_version'] ?? 1)),
    ]);

    return substr(hash('sha256', $identity), 0, 16);
}

/**
 * Build the preferred public thumbnail URL for one generated image variant.
 *
 * Query-string installations must use the dedicated public_thumb route rather
 * than appending /thumb-N.ext after an index.php query string.
 *
 * @param array{url_slug?:string|null,filename?:string|null,id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Public route identity plus source/derivative revision fields used for URL construction and cache invalidation.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title fields used to build the preferred route.
 * @param int $size Size value.
 * @param string $format Format value.
 * @return string Versioned thumbnail URL with preview markers after the complete route path.
 */
function image_public_thumbnail_url(
    array $image,
    array $gallery,
    int $size,
    string $format = 'jpg',
): string {
    // $format stores an intermediate value used by the surrounding gallery workflow.
    $format = $format === 'webp' ? 'webp' : 'jpg';
    if (!url_rewrite_should_emit_clean_urls()) {
        return image_public_asset_url_with_version(url_for('public_thumb', [
            'public_path' => image_public_route_path($image, $gallery),
            'size' => $size,
            'format' => $format,
        ]), $image);
    }
    return image_public_asset_url_with_version(
        rtrim(image_public_route_url($image, $gallery), '/')
            . '/thumb-'
            . $size
            . '.'
            . $format,
        $image,
    );
}

/**
 * Build one image's public thumbnail URLs using a call-local route context.
 *
 * Route and revision observations live only for this synchronous batch. A later
 * call resolves them again, including after configuration or image mutations.
 *
 * @param array{url_slug?:string|null,filename?:string|null,id?:int|string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null} $image Current image route and revision fields.
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Current owning gallery route fields.
 * @param array<string,list<int>> $sizesByFormat Requested widths grouped by format.
 * @return array<string,array<int,string>> Versioned URLs retaining input format keys and width order.
 */
function image_public_thumbnail_urls(
    array $image,
    array $gallery,
    array $sizesByFormat,
): array {
    $urls = [];
    if ($sizesByFormat === []) {
        return $urls;
    }
    $clean = url_rewrite_should_emit_clean_urls();
    $base = $clean
        ? rtrim(image_public_route_url($image, $gallery), '/')
        : image_public_route_path($image, $gallery);
    $version = image_public_asset_version($image);
    foreach ($sizesByFormat as $format => $sizes) {
        $urls[$format] = [];
        $normalizedFormat = $format === 'webp' ? 'webp' : 'jpg';
        foreach ($sizes as $size) {
            $url = $clean
                ? $base . '/thumb-' . $size . '.' . $normalizedFormat
                : url_for('public_thumb', [
                    'public_path' => $base,
                    'size' => $size,
                    'format' => $normalizedFormat,
                ]);
            $urls[$format][$size] = image_public_asset_url_with_cache_version(
                $url,
                $version,
            );
        }
    }
    return $urls;
}

/**
 * Build the canonical public URL for one gallery.
 *
 * @param array{url_path?:string|null,slug?:string|null,folder_path?:string|null,title?:string|null} $gallery Gallery path, slug, folder and title values used to construct the canonical route.
 * @return string Canonical public URL for the gallery.
 */
function canonical_url_for_gallery(array $gallery): string
{
    return gallery_public_url($gallery);
}

/**
 * Return the best public title for one gallery page.
 *
 * @param array{folder_path?:string,title?:string,description?:string,_content_localization?:array{title?:string,description?:string}} $gallery Gallery metadata fields used for the localized public title.
 * @return string Best public gallery title from localized data, sidecar metadata or the folder name.
 */
function gallery_seo_title(array $gallery): string
{
    // $metadata stores an intermediate value used by the surrounding gallery workflow.
    $metadata = public_gallery_metadata($gallery);
    return $metadata['title'];
}

/**
 * Return the best public description for one gallery page.
 *
 * @param array{folder_path?:string,title?:string,description?:string,_content_localization?:array{title?:string,description?:string}} $gallery Gallery metadata fields used for the localized public description.
 * @return string Plain-text public gallery description with the resolved title as its final fallback.
 */
function gallery_seo_description(array $gallery): string
{
    // $metadata stores an intermediate value used by the surrounding gallery workflow.
    $metadata = public_gallery_metadata($gallery);
    $description = gallery_description_metadata_text($metadata['description']);
    return $description !== '' ? $description : $metadata['title'];
}

/**
 * Build safe alt text for one gallery image.
 *
 * @param array{description?:string|null,title?:string|null,filename?:string|null} $image Caption, authored title and filename-comparison fields.
 * @param array{title?:string|null} $gallery Gallery title used for the final fallback.
 * @param int $index One-based position for the localized numbered fallback.
 * @return string Authored caption/title, or gallery title and photo number.
 */
function image_alt_text(array $image, array $gallery, int $index = 1): string
{
    // $caption stores an intermediate value used by the surrounding gallery workflow.
    $caption = trim((string) ($image['description'] ?? ''));
    if ($caption !== '') {
        return $caption;
    }
    // $title stores an intermediate value used by the surrounding gallery workflow.
    $title = trim((string) ($image['title'] ?? ''));
    // Keep authored titles; recognize technical titles copied from a scan.
    $filename = trim((string) ($image['filename'] ?? ''));
    $stem = (string) pathinfo($filename, PATHINFO_FILENAME);
    if ($title !== '' && $title !== $filename && $title !== $stem) {
        return $title;
    }
    return \Gallery\Services\t('public.image_numbered', '{gallery} — photo {number}', [
        'gallery' => (string) ($gallery['title'] ?? 'Gallery'),
        'number' => $index,
    ]);
}

/**
 * Build the strongest social-preview image candidate for a gallery page.
 *
 * Link-preview crawlers are much stricter than normal browsers. Discord,
 * WhatsApp, Facebook, Slack, X/Twitter, and similar consumers behave most
 * consistently when the first image has a stable absolute URL, a real
 * Content-Type, explicit pixel dimensions, and alt text. This helper prefers a
 * generated JPEG thumbnail when DB metadata says one exists, but it can use a
 * generated WebP thumbnail for WebP-only galleries instead of probing files.
 *
 * @param array{id?:int|string|null,parent_id?:int|string|null,nsfw_enabled?:int|string|null,title?:string|null} $gallery Gallery identity, inherited NSFW state, and title used for candidate selection and alt text.
 * @param array<int,array{id?:int|string|null,gallery_id?:int|string|null,nsfw_enabled?:int|string|null,url_slug?:string|null,filename?:string|null,description?:string|null,title?:string|null,relative_path?:string|null,visibility?:string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null}> $images Ordered image rows considered before cover-image fallbacks.
 * @return array{url:string,type:string,width:int,height:int,alt:string}|null Structured result data for the caller.
 */
function gallery_social_preview_image(
    array $gallery,
    array $images = [],
): ?array {
    if (gallery_nsfw_requirement($gallery) !== null) {
        return null;
    }
    // $candidates stores images in priority order while avoiding duplicate ids.
    $candidates = [];
    // $seenIds stores ids that were already added to the candidate list.
    $seenIds = [];

    foreach ($images as $image) {
        // $imageId stores the normalized image id used for duplicate protection.
        $imageId = (int) ($image['id'] ?? 0);
        if (
            $imageId <= 0
            || isset($seenIds[$imageId])
            || ($image['visibility'] ?? 'public') !== 'public'
            || (int) ($image['nsfw_enabled'] ?? 0) === 1
        ) {
            continue;
        }
        $seenIds[$imageId] = true;
        $candidates[] = $image;
    }

    // $cover stores the configured or inferred direct cover image for this gallery.
    $cover = gallery_cover_image((int) ($gallery['id'] ?? 0), true);
    if ($cover) {
        // $coverId stores the normalized cover image id for duplicate protection.
        $coverId = (int) ($cover['id'] ?? 0);
        if (
            $coverId > 0
            && !isset($seenIds[$coverId])
            && !image_nsfw_restricted(
                $cover,
                find_gallery((int) ($cover['gallery_id'] ?? 0)) ?: $gallery,
            )
        ) {
            $seenIds[$coverId] = true;
            array_unshift($candidates, $cover);
        }
    }

    foreach (gallery_cover_collage_images(
        (int) ($gallery['id'] ?? 0),
        true,
        4,
    ) as $descendantCover) {
        // $descendantCoverId stores the normalized image id used for duplicate protection.
        $descendantCoverId = (int) ($descendantCover['id'] ?? 0);
        if (
            $descendantCoverId <= 0
            || isset($seenIds[$descendantCoverId])
            || (int) ($descendantCover['nsfw_enabled'] ?? 0) === 1
        ) {
            continue;
        }
        $seenIds[$descendantCoverId] = true;
        $candidates[] = $descendantCover;
    }

    foreach ($candidates as $candidate) {
        // $preview stores the crawler-safe metadata for one generated JPEG thumbnail.
        $preview = social_preview_image_from_thumbnail(
            $candidate,
            $gallery,
            1280,
        );
        if ($preview !== null) {
            return $preview;
        }
    }

    return null;
}

/**
 * Build authorized crawler image metadata with a caption in the effective request language.
 *
 * @param array<string,mixed> $image Candidate photo already selected by public listing policy.
 * @param array<string,mixed> $currentGallery Prepared gallery row used for caption fallback.
 * @param int $preferredSize Preferred crawler thumbnail width in pixels.
 * @return array{url:string,type:string,width:int,height:int,alt:string}|null Safe thumbnail metadata, or null for an unavailable or restricted candidate.
 */
function social_preview_image_from_thumbnail(
    array $image,
    array $currentGallery,
    int $preferredSize = 1280,
): ?array {
    // $imageGallery stores the real gallery for the candidate image. Descendant
    // cover images can belong to child galleries, so using only the current
    // gallery would produce an invalid thumbnail path for parent galleries.
    $imageGallery = find_gallery((int) ($image['gallery_id'] ?? 0));
    if (!$imageGallery || image_nsfw_restricted($image, $imageGallery)) {
        return null;
    }

    // $sizes stores the configured thumbnail sizes the preview may use.
    $sizes = function_exists('Gallery\\Services\\thumbnail_bound_filter_sizes')
        ? thumbnail_bound_filter_sizes(thumbnail_sizes(), $image, $imageGallery)
        : thumbnail_sizes();
    // $selected stores the best crawler preview candidate known from DB metadata only.
    $selected = function_exists(
        'Gallery\\Services\\thumbnail_metadata_select_renderable_variant',
    )
        ? thumbnail_metadata_select_renderable_variant(
            $image,
            $sizes,
            $preferredSize,
            'jpg',
            true,
        )
        : null;
    if ($selected === null) {
        try {
            // $fallback stores the closest existing thumbnail for older installations without metadata.
            $fallback = thumbnail_existing_fallback(
                $image,
                $imageGallery,
                $preferredSize,
                'jpg',
            );
            if ($fallback === null) {
                return null;
            }
            // $thumbnailPath stores the local file for legacy dimension extraction only.
            $thumbnailPath = thumbnail_abs_path(
                $image,
                $imageGallery,
                (int) $fallback['size'],
                (string) $fallback['format'],
            );
        } catch (RuntimeException) {
            return null;
        }

        if (!is_file($thumbnailPath)) {
            return null;
        }

        // $imageSize stores the actual thumbnail dimensions from disk for legacy installations.
        $imageSize = @getimagesize($thumbnailPath);
        if (
            $imageSize === false
            || (int) $imageSize[0] < 200
            || (int) $imageSize[1] < 200
        ) {
            return null;
        }

        // $selected stores the legacy fallback represented with the same shape used by metadata rows.
        $selected = [
            'size' => (int) $fallback['size'],
            'format' => (string) $fallback['format'],
            'width' => (int) $imageSize[0],
            'height' => (int) $imageSize[1],
        ];
    }

    if (
        (int) ($selected['width'] ?? 0) < 200
        || (int) ($selected['height'] ?? 0) < 200
    ) {
        return null;
    }

    // $format stores the concrete image format selected from metadata.
    $format = (string) ($selected['format'] ?? 'jpg');
    // $url stores the absolute public URL that social crawlers receive.
    $url = absolute_public_url(thumbnail_serving_url(
        $image,
        $imageGallery,
        (int) $selected['size'],
        $format,
    ));
    // $alt stores descriptive text for Open Graph and Twitter image metadata.
    $localizedImage = \Gallery\Services\content_localize_entity(
        'image',
        $image,
    );
    $alt = gallery_description_metadata_text(
        image_alt_text($localizedImage, $currentGallery),
    );
    if ($alt === '') {
        $alt = image_alt_text(['description' => ''] + $localizedImage, $currentGallery);
    }

    // $previewUrl stores the crawler URL exactly as generated, without adding
    // query parameters. Public thumbnail URLs must remain clean.
    $previewUrl = social_preview_cache_busted_url($url, '');

    return [
        'url' => $previewUrl,
        'type' => $format === 'webp' ? 'image/webp' : 'image/jpeg',
        'width' => (int) $selected['width'],
        'height' => (int) $selected['height'],
        'alt' => $alt,
    ];
}

/**
 * Return the social preview image URL without adding a version marker.
 *
 * Public image URLs must stay parameter-free for normal gallery pages and
 * metadata consumers. The file path is accepted for compatibility with older
 * callers, but it is intentionally not used to append cache markers.
 *
 * @param string $url URL used by this workflow.
 * @param string $filePath File path filesystem path.
 * @return string Text result for the caller.
 */
function social_preview_cache_busted_url(string $url, string $filePath): string
{
    unset($filePath);

    return $url;
}

/**
 * Emit one meta tag followed by a newline so crawler diagnostics are readable.
 *
 * @param string $attributeName Raw HTML meta attribute name inserted by the view.
 * @param string $attributeValue Raw value escaped by the SEO view for its attribute.
 * @param string $content Raw content escaped by the SEO view for the meta tag.
 * @return void Delegate rendering; the view escapes attribute value and content.
 * @throws RuntimeException If the SEO view function has not been loaded.
 */
function render_meta_tag(
    string $attributeName,
    string $attributeValue,
    string $content,
): void {
    if (!function_exists('Gallery\Views\view_render_meta_tag')) {
        throw new RuntimeException(
            'SEO meta-tag view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    view_render_meta_tag($attributeName, $attributeValue, $content);
}

/**
 * Emit one link tag followed by a newline so crawler diagnostics are readable.
 *
 * @param string $rel Raw link relation escaped by the SEO view.
 * @param string $href Raw destination escaped by the SEO view for the `href`.
 * @return void Delegate rendering; the view escapes the relation and destination.
 * @throws RuntimeException If the SEO view function has not been loaded.
 */
function render_link_tag(string $rel, string $href): void
{
    if (!function_exists('Gallery\Views\view_render_link_tag')) {
        throw new RuntimeException(
            'SEO link-tag view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    view_render_link_tag($rel, $href);
}

/**
 * Render SEO tags for a gallery page.
 *
 * @param array{id?:int|string|null,parent_id?:int|string|null,nsfw_enabled?:int|string|null,title?:string|null,description?:string|null,slug?:string|null,url_path?:string|null,folder_path?:string|null} $gallery Gallery identity, public route, inherited NSFW, title, and description fields used by metadata preparation.
 * @param array<int,array{id?:int|string|null,gallery_id?:int|string|null,nsfw_enabled?:int|string|null,url_slug?:string|null,filename?:string|null,description?:string|null,title?:string|null,relative_path?:string|null,visibility?:string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null,width?:int|string|null,height?:int|string|null}> $images Public image rows considered for the social preview image.
 * @return void Prepare and render the public SEO metadata tags.
 * @throws RuntimeException If the SEO view function has not been loaded.
 */
function render_public_seo_tags(array $gallery, array $images = []): void
{
    if (!function_exists('Gallery\Views\view_render_public_seo_tags')) {
        throw new RuntimeException(
            'Public SEO view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    view_render_public_seo_tags(public_seo_tags_view_model($gallery, $images));
}

/**
 * Render JSON-LD for one gallery page.
 *
 * The caller intentionally passes only the images rendered on the current public
 * page. Full-gallery lightbox ordering is handled by hidden source nodes in the
 * body, while crawler metadata stays capped to the visible pagination slice so
 * large galleries do not perform thumbnail resolution for every image during a
 * normal request.
 *
 * @param array{id?:int|string|null,parent_id?:int|string|null,nsfw_enabled?:int|string|null,title?:string|null,description?:string|null,slug?:string|null,url_path?:string|null,folder_path?:string|null} $gallery Gallery identity, public route, inherited NSFW, title, and description fields used by metadata preparation.
 * @param array<int,array{id?:int|string|null,gallery_id?:int|string|null,nsfw_enabled?:int|string|null,url_slug?:string|null,filename?:string|null,description?:string|null,title?:string|null,relative_path?:string|null,visibility?:string|null,checksum_sha256?:string|null,modified_at?:string|null,file_size?:int|string|null,relative_path_hash?:string|null,thumbnail_derivative_version?:int|string|null,width?:int|string|null,height?:int|string|null}> $images Images rendered on the current public page, in display order.
 * @param array<int,array{seo_content_url?:string,seo_thumbnail_url?:string}> $publicMediaManifest Request-local SEO media URLs keyed by image id.
 * @return void Prepare and render JSON-LD for the current gallery page.
 * @throws RuntimeException If the JSON-LD view function has not been loaded.
 */
function render_gallery_json_ld(
    array $gallery,
    array $images = [],
    array $publicMediaManifest = [],
): void {
    if (!function_exists('Gallery\Views\view_render_gallery_json_ld')) {
        throw new RuntimeException(
            'Gallery JSON-LD view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    view_render_gallery_json_ld(public_gallery_json_ld_view_model(
        $gallery,
        $images,
        $publicMediaManifest,
    ));
}

/**
 * Prepare public sitemap entries and delegate their XML output to the SEO view.
 *
 * @return void Render the generated sitemap XML response body.
 * @throws RuntimeException If the sitemap view function has not been loaded.
 */
function output_sitemap_xml(): void
{
    if (!function_exists('Gallery\Views\view_render_sitemap_xml')) {
        throw new RuntimeException(
            'Sitemap XML view is unavailable. Ensure app/views.php is loaded before rendering.',
        );
    }
    $entries = function_exists('Gallery\Services\public_sitemap_entries')
        ? public_sitemap_entries()
        : array_map(static fn(string $url): array => [
            'loc' => $url,
            'images' => [],
        ], public_gallery_sitemap_entries());
    \Gallery\Views\view_render_sitemap_xml($entries);
}
