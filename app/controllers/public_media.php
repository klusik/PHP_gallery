<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/public_media.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles request-level application logic for the related gallery feature.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Return redirects, rendered views, or HTTP responses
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
 *   2026-09-03
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use finfo;
use InvalidArgumentException;
use function Gallery\Core\current_user;
use function Gallery\Core\admin_anonymous_preview_active;
use function Gallery\Core\public_base_url;
use function Gallery\Core\request_method;
use function Gallery\Services\current_user_is_known_under_18;
use function Gallery\Services\find_gallery;
use function Gallery\Services\find_image;
use function Gallery\Services\gallery_abs_path;
use function Gallery\Services\gallery_access_requirement;
use function Gallery\Services\gallery_branding_asset_abs_path;
use function Gallery\Services\gallery_branding_asset_kind;
use function Gallery\Services\gallery_branding_mime_extension;
use function Gallery\Services\gallery_branding_schema_ready;
use function Gallery\Services\gallery_cover_asset_abs_path;
use function Gallery\Services\gallery_benchmark_media_request_begin;
use function Gallery\Services\gallery_benchmark_media_request_finish;
use function Gallery\Services\gallery_benchmark_media_request_mark;
use function Gallery\Services\gallery_nsfw_requirement;
use function Gallery\Services\image_create_from_path;
use function Gallery\Services\image_nsfw_restricted;
use function Gallery\Services\image_public_display_file;
use function Gallery\Services\public_image_visible_to_current_visitor;
use function Gallery\Services\public_image_visible_to_current_visitor_without_admin_bypass
;
use function Gallery\Services\public_visual_preview_is_active;
use function Gallery\Services\public_media_needs_private_cache;
use function Gallery\Services\public_sitemap_entries;
use function Gallery\Services\resolve_public_gallery_path;
use function Gallery\Services\thumbnail_ensure_image_thumbnail_variant_file;
use function Gallery\Services\thumbnail_readonly_existing_response_file;
use function Gallery\Services\thumbnail_response_file_geometry_status;
use function Gallery\Views\view_render_sitemap_xml;
use function Gallery\Services\thumbnail_sizes;
use function Gallery\Services\telemetry_record_media_served_event;
use function Gallery\Services\visitor_can_access_gallery;
use function Gallery\Services\visitor_can_access_gallery_without_admin_bypass;
use function Gallery\Services\visitor_can_access_nsfw_content;
use function Gallery\Services\visitor_can_access_nsfw_content_without_admin_bypass
;

/**
 * Public media controller model.
 *
 * This module streams thumbnails, media files, cover assets, robots.txt, and sitemap XML. Theme CSS, theme background assets, and favicon assets intentionally remain in the legacy controller file for now.
 */

/**
 * Release the PHP session lock before read-only media generation or streaming.
 *
 * Public media authorization is completed before this helper is called. Closing
 * the session here preserves the in-memory session data for any later read-only
 * checks while allowing pagination and other requests from the same visitor to
 * run concurrently with thumbnail generation and large file delivery.
 *
 * @return void Closes the active session write lock when one is open.
 */
function cms_release_public_media_session_lock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/**
 * Return generated thumbnail geometry status for response headers and cache policy.
 *
 * Invalid geometry is handled by the response resolver before streaming.
 *
 * @param array{id:int|string,gallery_id:int|string,relative_path:string,filename?:string,thumbnail_source_identity_version?:int|string|null,width?:int|string|null,height?:int|string|null} $image Persisted thumbnail source identity and optional fallback geometry.
 * @param array{folder_path:string} $gallery Owning gallery folder used to constrain source and derivative paths.
 * @param int $size Size value.
 * @param string $path Filesystem path.
 * @return array{valid:bool,reason:string} Geometry decision and machine-readable reason.
 */
function cms_thumbnail_file_geometry_status_for_response(
    array $image,
    array $gallery,
    int $size,
    string $path,
): array {
    if (function_exists(
        'Gallery\\Services\\thumbnail_response_file_geometry_status',
    )) {
        return thumbnail_response_file_geometry_status(
            $image,
            $gallery,
            $size,
            $path,
        );
    }

    return ['valid' => true, 'reason' => 'geometry_validation_unavailable'];
}

/**
 * Return true when a generated thumbnail has valid geometry.
 *
 * @param array{id:int|string,gallery_id:int|string,relative_path:string,filename?:string,thumbnail_source_identity_version?:int|string|null,width?:int|string|null,height?:int|string|null} $image Persisted thumbnail source identity and optional fallback geometry.
 * @param array{folder_path:string} $gallery Owning gallery folder used to constrain source and derivative paths.
 * @param int $size Size value.
 * @param string $path Filesystem path.
 * @return bool True when the condition matches.
 */
function cms_thumbnail_file_has_valid_geometry(
    array $image,
    array $gallery,
    int $size,
    string $path,
): bool {
    // $status stores the reusable geometry decision for callers that still need a boolean.
    $status = cms_thumbnail_file_geometry_status_for_response(
        $image,
        $gallery,
        $size,
        $path,
    );
    return !empty($status['valid']);
}

/**
 * Allow inline derivative repair only for authorized administrator browsing.
 *
 * @return bool Whether a GET may use the legacy request-time repair path.
 */
function cms_public_media_can_repair(): bool
{
    return request_method() === 'GET'
        && !public_visual_preview_is_active($_GET)
        && current_user() !== null;
}

/**
 * Resolve a thumbnail response file, preserving exact read-only editor preload and visual preview.
 *
 * The legacy URL serves a concrete derivative and keeps the existing geometry
 * checks. Inline repair is available to authorized administrator GET requests.
 * Public requests, probes and visual preview use existing derivatives.
 *
 * @param array{id:int|string,gallery_id:int|string,relative_path:string,filename?:string,thumbnail_source_identity_version?:int|string|null,width?:int|string|null,height?:int|string|null} $image Persisted thumbnail source identity and optional fallback geometry.
 * @param array{folder_path:string} $gallery Owning gallery folder used to constrain source and derivative paths.
 * @param int $size Size value.
 * @param string $format Format value.
 * @return array{path:string,geometry_status:array{valid:bool,reason:string}}|null Existing thumbnail path and geometry decision, or null when no safe derivative is available.
 */
function cms_resolve_thumbnail_response_file(
    array $image,
    array $gallery,
    int $size,
    string $format,
): ?array {
    // Explicit read-only resource requests retain all route authorization and
    // privacy checks, but must never repair derivatives or fall back to originals.
    if ((string) ($_GET['existing_only'] ?? '') === '1') {
        return thumbnail_readonly_existing_response_file(
            $image,
            $gallery,
            $size,
            $format,
            true,
        );
    }
    if (public_visual_preview_is_active($_GET)) {
        return thumbnail_readonly_existing_response_file(
            $image,
            $gallery,
            $size,
            $format,
        );
    }
    if (function_exists(
        'Gallery\\Services\\thumbnail_ensure_image_thumbnail_variant_file',
    )) {
        return thumbnail_ensure_image_thumbnail_variant_file(
            $image,
            $gallery,
            $size,
            $format,
            cms_public_media_can_repair(),
        );
    }

    return null;
}

/**
 * Stream an authorized image thumbnail, suppressing writes and admin grants in anonymous preview mode.
 * @return void Streams an existing authorized derivative or sends an opaque not-found response.
 */
function cms_thumb(): void
{
    $previewRequest = public_visual_preview_is_active($_GET);
    $anonymousPreview = $previewRequest && admin_anonymous_preview_active();
    $benchmarkMediaRequest = $previewRequest
        ? null
        : gallery_benchmark_media_request_begin('thumb', [
            'size' => (int) ($_GET['size'] ?? 0),
            'format' => substr((string) ($_GET['format'] ?? 'jpg'), 0, 12),
        ]);
    // Variable $image stores this steps working value.
    $image = find_image((int) ($_GET['id'] ?? 0));
    // Variable $size stores this steps working value.
    $size = (int) ($_GET['size'] ?? 0);
    // Variable $format stores this steps working value.
    $format = (string) ($_GET['format'] ?? 'jpg');
    if (
        !$image
        || !in_array($size, thumbnail_sizes(), true)
        || !in_array($format, ['jpg', 'webp'], true)
    ) {
        cms_not_found();
        return;
    }
    // Variable $gallery stores this steps working value.
    $gallery = find_gallery((int) $image['gallery_id']);
    $imageVisible =
        $gallery !== null
        && (
            $anonymousPreview
                ? public_image_visible_to_current_visitor_without_admin_bypass(
                    $image,
                    $gallery,
                )
                : public_image_visible_to_current_visitor($image, $gallery)
        );
    if (
        !$gallery
        || (
            !$anonymousPreview
            && !current_user()
            && !$imageVisible
        )
        || (
            $anonymousPreview
            && !$imageVisible
        )
        || (
            !$anonymousPreview
            && current_user_is_known_under_18()
            && image_nsfw_restricted($image, $gallery)
        )
    ) {
        cms_not_found();
        return;
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'authorized', [
        'gallery_id' => (int) $gallery['id'],
        'image_id' => (int) $image['id'],
        'size' => $size,
        'format' => $format,
    ]);
    // $privateCache stores the access-sensitive cache policy before the read-only session lock is released.
    $privateCache = public_media_needs_private_cache($gallery, $image);
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_begin',
    );
    cms_release_public_media_session_lock();
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_end',
    );
    // $responseFile stores the valid derivative selected for this response.
    $responseFile = cms_resolve_thumbnail_response_file(
        $image,
        $gallery,
        $size,
        $format,
    );
    if ($responseFile === null) {
        cms_not_found();
        return;
    }
    // $path stores this steps working value.
    $path = $responseFile['path'];
    // $geometryStatus stores whether this response is a clean derivative.
    $geometryStatus = $responseFile['geometry_status'];
    header(
        'Content-Type: ' . ($format === 'webp' ? 'image/webp' : 'image/jpeg'),
    );
    header('X-Content-Type-Options: nosniff');
    header(
        'X-Gallery-Thumbnail-Geometry: '
            . (!empty($geometryStatus['valid']) ? 'valid' : 'invalid'),
    );
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    // $cacheControl stores an intermediate value used by the surrounding gallery workflow.
    $cacheControl = !empty($geometryStatus['valid'])
        ? (
            $privateCache
                ? 'private, max-age=300'
                : 'public, max-age=31536000, immutable'
        )
        : 'private, no-cache, max-age=0, must-revalidate';
    // $bytes stores the response body size sent to the browser.
    $bytes = (int) filesize($path);
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'file_ready', [
        'bytes' => $bytes,
        'variant' => 'thumbnail',
        'private_cache' => $privateCache,
    ]);
    send_conditional_file_headers($path, $cacheControl);
    header('Content-Length: ' . $bytes);
    if (request_method() === 'HEAD') {
        gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
            'finish_reason' => 'head',
            'expected_bytes' => 0,
            'readfile_bytes' => 0,
            'http_status' => http_response_code() ?: 200,
        ]);
        return;
    }
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'stream_begin',
    );
    $readBytes = readfile($path);
    if (!$previewRequest && is_int($readBytes) && $readBytes > 0) {
        telemetry_record_media_served_event(
            $image,
            $gallery,
            'media.thumbnail.served',
            $readBytes,
            'thumb_' . $size,
            'unknown',
            (string) ($_GET['page'] ?? 'thumb'),
            isset($_SERVER['HTTP_REFERER'])
                ? (string) $_SERVER['HTTP_REFERER']
                : null,
            http_response_code() ?: 200,
        );
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'stream_end', [
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
    gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
        'finish_reason' => 'normal',
        'expected_bytes' => $bytes,
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
}

/**
 * Stream an authorized public-path thumbnail without preview telemetry or derivative repair.
 * @return void Streams an existing authorized derivative or sends an opaque not-found response.
 */
function cms_public_thumb(): void
{
    $previewRequest = public_visual_preview_is_active($_GET);
    $anonymousPreview = $previewRequest && admin_anonymous_preview_active();
    $benchmarkMediaRequest = $previewRequest
        ? null
        : gallery_benchmark_media_request_begin('public_thumb', [
            'size' => (int) ($_GET['size'] ?? 0),
            'format' => substr((string) ($_GET['format'] ?? 'jpg'), 0, 12),
        ]);
    // $resolved stores an intermediate value used by the surrounding gallery workflow.
    $resolved = resolve_public_gallery_path(
        (string) ($_GET['public_path'] ?? ''),
        !current_user(),
    );
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = $resolved['gallery'];
    // $image stores an intermediate value used by the surrounding gallery workflow.
    $image = $resolved['image'];
    // $size stores an intermediate value used by the surrounding gallery workflow.
    $size = (int) ($_GET['size'] ?? 0);
    // $format stores an intermediate value used by the surrounding gallery workflow.
    $format = (string) ($_GET['format'] ?? 'jpg');

    if (
        !$gallery
        || !$image
        || !in_array($size, thumbnail_sizes(), true)
        || !in_array($format, ['jpg', 'webp'], true)
    ) {
        cms_not_found();
        return;
    }
    $imageVisible = $anonymousPreview
        ? public_image_visible_to_current_visitor_without_admin_bypass(
            $image,
            $gallery,
        )
        : public_image_visible_to_current_visitor($image, $gallery);
    if (
        (
            !$anonymousPreview
            && !current_user()
            && !$imageVisible
        )
        || (
            $anonymousPreview
            && !$imageVisible
        )
        || (
            !$anonymousPreview
            && current_user_is_known_under_18()
            && image_nsfw_restricted($image, $gallery)
        )
    ) {
        cms_not_found();
        return;
    }

    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'authorized', [
        'gallery_id' => (int) $gallery['id'],
        'image_id' => (int) $image['id'],
        'size' => $size,
        'format' => $format,
    ]);
    // $privateCache stores the access-sensitive cache policy before the read-only session lock is released.
    $privateCache = public_media_needs_private_cache($gallery, $image);
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_begin',
    );
    cms_release_public_media_session_lock();
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_end',
    );
    // $responseFile stores the valid derivative selected for this response.
    $responseFile = cms_resolve_thumbnail_response_file(
        $image,
        $gallery,
        $size,
        $format,
    );
    if ($responseFile === null) {
        cms_not_found();
        return;
    }
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = $responseFile['path'];

    // $geometryStatus stores whether this response is a clean derivative.
    $geometryStatus = $responseFile['geometry_status'];
    header(
        'Content-Type: ' . ($format === 'webp' ? 'image/webp' : 'image/jpeg'),
    );
    header('X-Content-Type-Options: nosniff');
    header(
        'X-Gallery-Thumbnail-Geometry: '
            . (!empty($geometryStatus['valid']) ? 'valid' : 'invalid'),
    );
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    // $cacheControl stores an intermediate value used by the surrounding gallery workflow.
    $cacheControl = !empty($geometryStatus['valid'])
        ? (
            $privateCache
                ? 'private, max-age=300'
                : 'public, max-age=31536000, immutable'
        )
        : 'private, no-cache, max-age=0, must-revalidate';
    // $bytes stores the response body size sent to the browser.
    $bytes = (int) filesize($path);
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'file_ready', [
        'bytes' => $bytes,
        'variant' => 'thumbnail',
        'private_cache' => $privateCache,
    ]);
    send_conditional_file_headers($path, $cacheControl);
    header('Content-Length: ' . $bytes);
    if (request_method() === 'HEAD') {
        gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
            'finish_reason' => 'head',
            'expected_bytes' => 0,
            'readfile_bytes' => 0,
            'http_status' => http_response_code() ?: 200,
        ]);
        return;
    }
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'stream_begin',
    );
    $readBytes = readfile($path);
    if (!$previewRequest && is_int($readBytes) && $readBytes > 0) {
        telemetry_record_media_served_event(
            $image,
            $gallery,
            'media.thumbnail.served',
            $readBytes,
            'thumb_' . $size,
            'unknown',
            (string) ($_GET['page'] ?? 'thumb'),
            isset($_SERVER['HTTP_REFERER'])
                ? (string) $_SERVER['HTTP_REFERER']
                : null,
            http_response_code() ?: 200,
        );
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'stream_end', [
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
    gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
        'finish_reason' => 'normal',
        'expected_bytes' => $bytes,
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
}

/**
 * Stream an authorized public-path original while preserving anonymous-preview gallery and NSFW grants.
 * @return void Streams the authorized image file or sends an opaque not-found response.
 */
function cms_public_media(): void
{
    $previewRequest = public_visual_preview_is_active($_GET);
    $anonymousPreview = $previewRequest && admin_anonymous_preview_active();
    $benchmarkMediaRequest = $previewRequest
        ? null
        : gallery_benchmark_media_request_begin('public_media');
    // $resolved stores an intermediate value used by the surrounding gallery workflow.
    $resolved = resolve_public_gallery_path(
        (string) ($_GET['public_path'] ?? ''),
        !current_user(),
    );
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = $resolved['gallery'];
    // $image stores an intermediate value used by the surrounding gallery workflow.
    $image = $resolved['image'];

    if (!$gallery || !$image) {
        cms_not_found();
        return;
    }
    $imageVisible = $anonymousPreview
        ? public_image_visible_to_current_visitor_without_admin_bypass(
            $image,
            $gallery,
        )
        : public_image_visible_to_current_visitor($image, $gallery);
    if (
        (
            !$anonymousPreview
            && !current_user()
            && !$imageVisible
        )
        || (
            $anonymousPreview
            && !$imageVisible
        )
        || (
            !$anonymousPreview
            && current_user_is_known_under_18()
            && image_nsfw_restricted($image, $gallery)
        )
    ) {
        cms_not_found();
        return;
    }

    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'authorized', [
        'gallery_id' => (int) $gallery['id'],
        'image_id' => (int) $image['id'],
    ]);
    // $privateCache stores the access-sensitive cache policy before the read-only session lock is released.
    $privateCache = public_media_needs_private_cache($gallery, $image);
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_begin',
    );
    cms_release_public_media_session_lock();
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_end',
    );
    // $displayFile stores the browser-displayable file selected for public viewing.
    $displayFile = image_public_display_file($image, $gallery, cms_public_media_can_repair());
    if ($displayFile === null) {
        cms_not_found();
        return;
    }
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = (string) $displayFile['path'];
    // $mime stores an intermediate value used by the surrounding gallery workflow.
    $mime = (string) $displayFile['mime'];

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header(
        'Content-Disposition: inline; filename="'
            . basename((string) $displayFile['filename'])
            . '"',
    );
    // $cacheControl stores an intermediate value used by the surrounding gallery workflow.
    $cacheControl = $privateCache
        ? 'private, max-age=300'
        : 'public, max-age=31536000, immutable';
    // $bytes stores the response body size counted for anonymous media telemetry.
    $bytes = (int) filesize($path);
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'file_ready', [
        'bytes' => $bytes,
        'variant' => substr(
            (string) ($displayFile['variant'] ?? 'media'),
            0,
            40,
        ),
        'private_cache' => $privateCache,
    ]);
    send_conditional_file_headers($path, $cacheControl);
    header('Content-Length: ' . $bytes);
    if (request_method() === 'HEAD') {
        gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
            'finish_reason' => 'head',
            'expected_bytes' => 0,
            'readfile_bytes' => 0,
            'http_status' => http_response_code() ?: 200,
        ]);
        return;
    }
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'stream_begin',
    );
    $readBytes = readfile($path);
    if (!$previewRequest && is_int($readBytes) && $readBytes > 0) {
        telemetry_record_media_served_event(
            $image,
            $gallery,
            'media.image.served',
            $readBytes,
            (string) $displayFile['variant'],
            'unknown',
            (string) ($_GET['page'] ?? 'media'),
            isset($_SERVER['HTTP_REFERER'])
                ? (string) $_SERVER['HTTP_REFERER']
                : null,
            http_response_code() ?: 200,
        );
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'stream_end', [
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
    gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
        'finish_reason' => 'normal',
        'expected_bytes' => $bytes,
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
}

/**
 * Stream an authorized gallery cover image from a canonical gallery-local path, applying anonymous-preview access grants.
 *
 * @return void Sends the image or an opaque not-found response.
 */
function cms_gallery_cover_asset(): void
{
    $anonymousPreview =
        public_visual_preview_is_active($_GET)
        && admin_anonymous_preview_active();
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery((int) ($_GET['id'] ?? 0));
    if (!$gallery) {
        cms_not_found();
        return;
    }
    $galleryVisitorAllowed = $anonymousPreview
        ? visitor_can_access_gallery_without_admin_bypass($gallery)
        : visitor_can_access_gallery($gallery);
    if ((!current_user() || $anonymousPreview) && !$galleryVisitorAllowed) {
        cms_not_found();
        return;
    }
    $nsfwVisitorAllowed = $anonymousPreview
        ? visitor_can_access_nsfw_content_without_admin_bypass()
        : visitor_can_access_nsfw_content();
    if (
        (
            $anonymousPreview
            || !current_user()
            || current_user_is_known_under_18()
        )
        && gallery_nsfw_requirement($gallery) !== null
        && !$nsfwVisitorAllowed
    ) {
        cms_not_found();
        return;
    }
    // A persisted cover must resolve to a real file inside this gallery, never to a redirected path.
    $path = gallery_cover_asset_abs_path($gallery);
    if ($path === null) {
        cms_not_found();
        return;
    }
    // $finfo stores an intermediate value used by the surrounding gallery workflow.
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    // $mime stores an intermediate value used by the surrounding gallery workflow.
    $mime = (string) ($finfo->file($path) ?: mime_content_type($path));
    if (gallery_branding_mime_extension($mime) === null) {
        cms_not_found();
        return;
    }
    // $cacheControl stores the access-sensitive policy before expensive image work begins.
    $cacheControl = public_media_needs_private_cache($gallery)
        ? 'private, max-age=300'
        : 'public, max-age=86400';
    cms_release_public_media_session_lock();
    if (extension_loaded('gd')) {
        // $info stores an intermediate value used by the surrounding gallery workflow.
        $info = @getimagesize($path);
        // $source stores an intermediate value used by the surrounding gallery workflow.
        $source = $info !== false
            ? image_create_from_path($path, (string) ($info['mime'] ?? $mime))
            : false;
        if (
            $info !== false
            && $source
            && (
                (int) $info[0] > 800
                || (int) $info[1] > 800
            )
        ) {
            // $scale stores an intermediate value used by the surrounding gallery workflow.
            $scale = min(1.0, 800 / max((int) $info[0], (int) $info[1]));
            // $targetWidth stores an intermediate value used by the surrounding gallery workflow.
            $targetWidth = max(1, (int) round((int) $info[0] * $scale));
            // $targetHeight stores an intermediate value used by the surrounding gallery workflow.
            $targetHeight = max(1, (int) round((int) $info[1] * $scale));
            // $target stores an intermediate value used by the surrounding gallery workflow.
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            // $white stores an intermediate value used by the surrounding gallery workflow.
            $white = imagecolorallocate($target, 255, 255, 255);
            imagefilledrectangle(
                $target,
                0,
                0,
                $targetWidth,
                $targetHeight,
                $white,
            );
            imagecopyresampled(
                $target,
                $source,
                0,
                0,
                0,
                0,
                $targetWidth,
                $targetHeight,
                (int) $info[0],
                (int) $info[1],
            );
            imageinterlace($target, true);
            header('Content-Type: image/jpeg');
            header('X-Content-Type-Options: nosniff');
            send_asset_cache_control($cacheControl);
            imagejpeg($target, null, 82);
            imagedestroy($target);
            imagedestroy($source);
            return;
        }
        if ($source) {
            imagedestroy($source);
        }
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    send_asset_cache_control($cacheControl);
    readfile($path);
}

/**
 * Stream an authorized gallery branding asset with gallery-level cache privacy and anonymous-preview access grants.
 *
 * @return void Sends the image or an opaque not-found response.
 */
function cms_gallery_branding_asset(): void
{
    $anonymousPreview =
        public_visual_preview_is_active($_GET)
        && admin_anonymous_preview_active();
    // $gallery stores an intermediate value used by the surrounding gallery workflow.
    $gallery = find_gallery((int) ($_GET['id'] ?? 0));
    if (!$gallery || !gallery_branding_schema_ready()) {
        cms_not_found();
        return;
    }
    try {
        // $kind stores an intermediate value used by the surrounding gallery workflow.
        $kind = gallery_branding_asset_kind((string) ($_GET['kind'] ?? ''));
    } catch (InvalidArgumentException) {
        cms_not_found();
        return;
    }
    $galleryVisitorAllowed = $anonymousPreview
        ? visitor_can_access_gallery_without_admin_bypass($gallery)
        : visitor_can_access_gallery($gallery);
    if ((!current_user() || $anonymousPreview) && !$galleryVisitorAllowed) {
        cms_not_found();
        return;
    }
    $nsfwVisitorAllowed = $anonymousPreview
        ? visitor_can_access_nsfw_content_without_admin_bypass()
        : visitor_can_access_nsfw_content();
    if (
        (
            $anonymousPreview
            || !current_user()
            || current_user_is_known_under_18()
        )
        && gallery_nsfw_requirement($gallery) !== null
        && !$nsfwVisitorAllowed
    ) {
        cms_not_found();
        return;
    }
    // $path stores an intermediate value used by the surrounding gallery workflow.
    $path = gallery_branding_asset_abs_path($gallery, $kind);
    if ($path === null) {
        cms_not_found();
        return;
    }
    // $finfo stores an intermediate value used by the surrounding gallery workflow.
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    // $mime stores an intermediate value used by the surrounding gallery workflow.
    $mime = (string) ($finfo->file($path) ?: mime_content_type($path));
    if (gallery_branding_mime_extension($mime) === null) {
        cms_not_found();
        return;
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    // $cacheControl stores a conservative policy for protected or restricted galleries.
    $cacheControl = public_media_needs_private_cache($gallery)
        ? 'private, max-age=300'
        : 'public, max-age=86400';
    cms_release_public_media_session_lock();
    send_conditional_file_headers($path, $cacheControl);
    header('Content-Length: ' . (string) filesize($path));
    if (request_method() !== 'HEAD') {
        readfile($path);
    }
}

/**
 * Emit one uniform, binary-safe 404 for a forbidden, absent, or invalid OFP.
 *
 * The response deliberately does not reveal whether a gallery or file exists.
 * Rendering the ordinary HTML 404 page would confuse PDF.js and accidentally
 * load gallery/theme data from a protected media request.
 *
 * @param bool $head Whether the request method is HEAD (no response body).
 * @return void Emit an opaque, non-cacheable plain-text media failure.
 */
function cms_gallery_ofp_pdf_not_found(bool $head = false): void
{
    http_response_code(404);
    clear_response_cache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store, max-age=0');
    if (!$head) {
        echo 'Flight plan unavailable.';
    }
}

/**
 * Stream one saved gallery PDF via the protected gallery-scoped route.
 *
 * Public requests use the original parent gallery's access policy, never an
 * administrator-only endpoint or the visibility of a generated child. Retain
 * compatibility with historical page=media&id=...&ofp=1 links.
 *
 * @return void Emit an authorized inline/attachment PDF, or an opaque media 404.
 */
function cms_gallery_ofp_pdf(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    // The historical media&ofp=1 alias bypasses dedicated-route dispatch.
    if (!\Gallery\Services\feature_capability_effective_enabled(
        'gallery_pdf_documents',
    )) {
        cms_gallery_ofp_pdf_not_found($method === 'HEAD');
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        header('Allow: GET, HEAD');
        http_response_code(405);
        return;
    }

    $gallery = find_gallery((int) ($_GET['id'] ?? 0));
    $user = current_user();
    $isAdmin =
        is_array($user)
        && ($user['role'] ?? '') === 'admin'
        && !\Gallery\Core\admin_anonymous_preview_active()
        && !current_user_is_known_under_18();
    require_once __DIR__ . '/../services/simbrief_ofp_attachments.php';
    require_once __DIR__ . '/../services/gallery_pdf_documents.php';
    if (
        !$gallery
        || !\Gallery\Services\simbrief_ofp_visitor_access_allowed(
            $gallery,
            $isAdmin,
        )
    ) {
        cms_gallery_ofp_pdf_not_found($method === 'HEAD');
        return;
    }

    $documentId = (string) ($_GET['document'] ?? '');
    $filename = 'simbrief-ofp.pdf';
    if ($documentId !== '') {
        try {
            $document = \Gallery\Services\gallery_pdf_documents_read(
                $gallery,
                $documentId,
            );
        } catch (\Throwable) {
            $document = null;
        }
        $path = $document['path'] ?? null;
        $filename = (string) (
            $document['metadata']['filename'] ?? 'document.pdf'
        );
        if (!empty($document['metadata']['hidden']) && !$isAdmin) {
            $path = null;
        }
    } else {
        $path = \Gallery\Services\simbrief_ofp_local_pdf_path($gallery);
        if ($path !== null) $filename = basename($path);
        if (
            \Gallery\Services\gallery_pdf_documents_hidden($gallery, 'ofp')
            && !$isAdmin
        ) {
            $path = null;
        }
    }
    if ($path === null) {
        cms_gallery_ofp_pdf_not_found($method === 'HEAD');
        return;
    }

    $download = (string) ($_GET['download'] ?? '') === '1';
    clear_response_cache_headers();
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: private, no-store, max-age=0');
    header(
        'Content-Disposition: '
            . ($download ? 'attachment' : 'inline')
            . '; filename="document.pdf"; filename*=UTF-8\'\''
            . rawurlencode($filename),
    );
    header('Content-Length: ' . (int) filesize($path));
    cms_release_public_media_session_lock();
    if ($method === 'GET') {
        readfile($path);
    }
}

/**
 * Dispatch authorized public media through gallery visibility, ownership and image-access rules, including the read-only preview policy.
 *
 * @return void Streams permitted media or sends an access-controlled failure.
 */
function cms_media(): void
{
    if ((string) ($_GET['ofp'] ?? '') === '1') {
        // Keep historical OFP links while ordinary photo requests load only their
        // own module. Isolated legacy CLI fixtures supply their dependencies directly.
        if (function_exists('Gallery\\Core\\cms_runtime_kernel')) {
            \Gallery\Core\cms_runtime_kernel()->load('gallery-pdf-documents');
        }
        cms_gallery_ofp_pdf();
        return;
    }
    $previewRequest = public_visual_preview_is_active($_GET);
    $anonymousPreview = $previewRequest && admin_anonymous_preview_active();
    $benchmarkMediaRequest = $previewRequest
        ? null
        : gallery_benchmark_media_request_begin('media');
    // Variable $image stores this steps working value.
    $image = find_image((int) ($_GET['id'] ?? 0));
    if (!$image) {
        cms_not_found();
        return;
    }
    // Variable $gallery stores this steps working value.
    $gallery = find_gallery((int) $image['gallery_id']);
    $imageVisible =
        $gallery !== null
        && (
            $anonymousPreview
                ? public_image_visible_to_current_visitor_without_admin_bypass(
                    $image,
                    $gallery,
                )
                : public_image_visible_to_current_visitor($image, $gallery)
        );
    if (
        !$gallery
        || (
            !$anonymousPreview
            && !current_user()
            && !$imageVisible
        )
        || (
            $anonymousPreview
            && !$imageVisible
        )
        || (
            !$anonymousPreview
            && current_user_is_known_under_18()
            && image_nsfw_restricted($image, $gallery)
        )
    ) {
        cms_not_found();
        return;
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'authorized', [
        'gallery_id' => (int) $gallery['id'],
        'image_id' => (int) $image['id'],
    ]);
    // $privateCache stores the access-sensitive cache policy before the read-only session lock is released.
    $privateCache = public_media_needs_private_cache($gallery, $image);
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_begin',
    );
    cms_release_public_media_session_lock();
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'session_release_end',
    );
    // Variable $displayFile stores the browser-displayable file selected for public viewing.
    $displayFile = image_public_display_file($image, $gallery, cms_public_media_can_repair());
    if ($displayFile === null) {
        cms_not_found();
        return;
    }
    // Variable $path stores this steps working value.
    $path = (string) $displayFile['path'];
    // Variable $mime stores this steps working value.
    $mime = (string) $displayFile['mime'];
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header(
        'Content-Disposition: inline; filename="'
            . basename((string) $displayFile['filename'])
            . '"',
    );
    // $cacheControl stores an intermediate value used by the surrounding gallery workflow.
    $cacheControl = $privateCache
        ? 'private, max-age=300'
        : 'public, max-age=31536000, immutable';
    // $bytes stores the response body size counted for anonymous media telemetry.
    $bytes = (int) filesize($path);
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'file_ready', [
        'bytes' => $bytes,
        'variant' => substr(
            (string) ($displayFile['variant'] ?? 'media'),
            0,
            40,
        ),
        'private_cache' => $privateCache,
    ]);
    send_conditional_file_headers($path, $cacheControl);
    header('Content-Length: ' . $bytes);
    if (request_method() === 'HEAD') {
        gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
            'finish_reason' => 'head',
            'expected_bytes' => 0,
            'readfile_bytes' => 0,
            'http_status' => http_response_code() ?: 200,
        ]);
        return;
    }
    gallery_benchmark_media_request_mark(
        $benchmarkMediaRequest,
        'stream_begin',
    );
    $readBytes = readfile($path);
    if (!$previewRequest && is_int($readBytes) && $readBytes > 0) {
        telemetry_record_media_served_event(
            $image,
            $gallery,
            'media.image.served',
            $readBytes,
            (string) $displayFile['variant'],
            'unknown',
            (string) ($_GET['page'] ?? 'media'),
            isset($_SERVER['HTTP_REFERER'])
                ? (string) $_SERVER['HTTP_REFERER']
                : null,
            http_response_code() ?: 200,
        );
    }
    gallery_benchmark_media_request_mark($benchmarkMediaRequest, 'stream_end', [
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
    gallery_benchmark_media_request_finish($benchmarkMediaRequest, [
        'finish_reason' => 'normal',
        'expected_bytes' => $bytes,
        'readfile_bytes' => is_int($readBytes) ? $readBytes : null,
        'http_status' => http_response_code() ?: 200,
    ]);
}

/**
 * Identify the first public app-linking discovery representation.
 * Type: int. Units: protocol version. Scope: server discovery response.
 * Consumers: native clients parsing app_linking discovery.
 * Rationale: Version 1 identifies the initial, deliberately unavailable contract.
 */
const APP_LINKING_DISCOVERY_CONTRACT_VERSION = 1;

/**
 * Advertise verified linking readiness without exposing account or secret data.
 *
 * @return void Send JSON for GET, matching headers for HEAD, or a 405 refusal.
 */
function cms_app_linking_discovery(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $method = request_method();
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        return;
    }
    http_response_code(200);
    if ($method === 'GET') {
        // Keep robots/media lightweight. Only discovery loads the established
        // auth owner before checking the configured issuer and additive schema.
        $linking = ['available' => false];
        try {
            if (function_exists('Gallery\\Core\\cms_runtime_kernel')) {
                \Gallery\Core\cms_runtime_kernel()->load('domain-admin-auth');
            }
            if (function_exists('Gallery\\Controllers\\app_linking_discovery_model')) {
                $linking = app_linking_discovery_model();
            }
        } catch (\Throwable) {
            // Discovery must keep old/manual installations usable when the
            // optional linking runtime or additive schema is unavailable.
            // The linking owner retains this permanent compatibility path.
        }
        echo json_encode([
            'contract_version' => APP_LINKING_DISCOVERY_CONTRACT_VERSION,
            'app_linking' => $linking,
        ], JSON_THROW_ON_ERROR);
    }
}

/**
 * Emit crawler directives for public and administrative routes.
 *
 * @return void Writes the robots.txt response body and content type.
 */
function cms_robots_txt(): void
{
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\n";
    echo "Allow: /\n";
    echo "Disallow: /index.php?page=admin\n";
    echo "Disallow: /index.php?page=admin_\n";
    echo "Disallow: /admin/\n";
    // Download routes remain publicly usable but should not be crawled or indexed.
    foreach ([
        'download_gallery_start',
        'download_gallery',
        'download_gallery_manifest',
        'download_gallery_file',
        'download_smart_gallery_start',
        'download_smart_gallery',
        'download_smart_gallery_manifest',
        'download_smart_gallery_file',
    ] as $downloadPage) {
        echo 'Disallow: /*?page=' . $downloadPage . "\n";
        echo 'Disallow: /*&page=' . $downloadPage . "\n";
    }
    foreach (['l', 'mod', 'uri', 'name'] as $spamParameter) {
        echo 'Disallow: /*?' . $spamParameter . "=\n";
        echo 'Disallow: /*&' . $spamParameter . "=\n";
    }
    echo 'Sitemap: ' . public_base_url() . "/sitemap.xml\n";
}

/**
 * Emit the public XML sitemap from the current canonical entries.
 *
 * @return void Sets the XML content type and renders the sitemap response.
 */
function cms_sitemap_xml(): void
{
    header('Content-Type: application/xml; charset=utf-8');
    view_render_sitemap_xml(public_sitemap_entries());
}
