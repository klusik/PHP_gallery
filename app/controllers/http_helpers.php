<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/http_helpers.php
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
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use function Gallery\Core\append_cms_head_extras;
use function Gallery\Core\e;
use function Gallery\Core\request_method;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\find_gallery;

use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Services\t;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\telemetry_request_id;
use function Gallery\Views\view_render_back_to_top_button;
use function Gallery\Views\view_render_not_found;
use function Gallery\Views\view_render_public_service_unavailable;

/**
 * Give a transient short-link storage outage a bounded retry hint.
 * Type: int. Units: seconds. Scope: unavailable presentation responses.
 * Consumers: public_presentation_restore.
 * Rationale: Sixty seconds avoids immediate retry loops during an upgrade.
 */
const PUBLIC_PRESENTATION_RETRY_SECONDS = 60;

/**
 * Resolve a root code into the existing gallery dispatcher without a redirect.
 * @param int|null $physicalGalleryId Receives the exact physical gallery ID on
 *     success; null for ordinary requests, Smart dispatch or refusal. Defaults
 *     to null when the caller does not need the physical identity output.
 * @return bool True after a Smart dispatch or controlled error; false when the
 *     ordinary physical gallery controller should continue with prepared identity.
 */
function public_presentation_root(?int &$physicalGalleryId = null): bool
{
    $physicalGalleryId = null;
    if (!array_key_exists('presentation', $_GET)
        || isset($_GET['public_path']) || isset($_GET['gallery_path'])
        || isset($_GET['slug'])) return false;
    if (!in_array(request_method(), ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        return true;
    }
    try {
        $code = $_GET['presentation'];
        $destination = is_string($code)
            ? \Gallery\Services\presentation_link_destination($code) : null;
        if ($destination === null) {
            cms_not_found();
            return true;
        }
        $smart = $destination['gallery_kind'] === 'smart';
        $gallery = $smart
            ? \Gallery\Services\smart_gallery_find_public_by_id(
                (int) $destination['gallery_id'],
            )
            : find_gallery((int) $destination['gallery_id']);
        if ($gallery === null) {
            cms_not_found();
            return true;
        }
        $_GET['slug'] = (string) $gallery['slug'];
        if ($smart) {
            $_GET['page'] = 'smart_gallery';
            // Re-enter the existing dispatcher to retain Smart capability,
            // privacy, NSFW and source authorization before any content output.
            \Gallery\Core\cms_dispatch_page('smart_gallery');
            return true;
        }
        $physicalGalleryId = (int) $gallery['id'];
        return false;
    } catch (Throwable) {
        http_response_code(503);
        header('Cache-Control: private, no-store, max-age=0');
        header('Retry-After: ' . PUBLIC_PRESENTATION_RETRY_SECONDS);
        header('X-Robots-Tag: noindex, nofollow');
        echo e(t('presentation.link_unavailable'));
        return true;
    }
}

/**
 * Restore a short snapshot only after the caller authorizes its gallery.
 * @param string $kind Authorized gallery namespace, gallery or smart.
 * @param array{id:int|string} $gallery Authorized stable gallery identity.
 * @return bool True for ordinary/legacy requests or a resolved snapshot; false
 *     after a uniform not-found or safe unavailable response has been emitted.
 */
function public_presentation_restore(string $kind, array $gallery): bool
{
    if (request_method() !== 'GET' && request_method() !== 'HEAD') return true;
    $code = $_GET['presentation'] ?? '1';
    if ($code === '1') return true; // Permanent support for existing long links.
    if (!is_string($code)) {
        cms_not_found();
        return false;
    }
    try {
        $snapshot = \Gallery\Services\presentation_link_resolve(
            $code, $kind, (int) $gallery['id'],
        );
        if ($snapshot === null || ($kind === 'gallery'
            && $snapshot['source_gallery_id'] !== 0)) {
            cms_not_found();
            return false;
        }
        // Keep the browser's address compact. Only request-local state and
        // prepared metadata receive the complete immutable playback intent.
        $_GET['source_gallery_id'] = (string) $snapshot['source_gallery_id'];
        $_GET['lang'] = $snapshot['lang'];
        \Gallery\Core\apply_cookie_intents(
            \Gallery\Services\translation_bootstrap_request(
                $kind === 'smart' ? 'smart_gallery' : 'gallery',
                ['query' => ['lang' => $snapshot['lang']]],
            ),
        );
        ob_start();
        \Gallery\Views\view_render_presentation_snapshot(
            json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
        append_cms_head_extras((string) ob_get_clean());
        header('Cache-Control: private, no-store, max-age=0');
        return true;
    } catch (Throwable) {
        http_response_code(503);
        header('Cache-Control: private, no-store, max-age=0');
        header('Retry-After: ' . PUBLIC_PRESENTATION_RETRY_SECONDS);
        header('X-Robots-Tag: noindex, nofollow');
        echo e(t('presentation.link_unavailable'));
        return false;
    }
}

/**
 * Identify the explicit presentation-share submission on a gallery route.
 * @return bool True when this request asks to create a short presentation link.
 */
function public_presentation_create_requested(): bool
{
    return request_method() === 'POST'
        && ($_POST['action'] ?? '') === 'presentation_share';
}

/**
 * Handle explicit short-link creation inside an already authorized gallery.
 * @param string $kind Gallery namespace, gallery or smart.
 * @param array{id:int|string,slug?:string,url_path?:string|null,
 *     folder_path?:string|null,title?:string|null} $gallery Authorized identity.
 * @param bool $allowed Whether current photos and capabilities allow sharing.
 * @param int $sourceGalleryId Already validated Smart source filter; zero for
 *     physical galleries or unfiltered Smart results.
 * @return bool False for unrelated requests; true after a JSON response.
 */
function public_presentation_create(
    string $kind,
    array $gallery,
    bool $allowed,
    int $sourceGalleryId = 0,
): bool {
    if (!public_presentation_create_requested()) return false;
    verify_csrf();
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
    try {
        if (!$allowed) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => t('presentation.link_unavailable')]);
            return true;
        }
        $input = [];
        foreach (['autoplay', 'music', 'fullscreen', 'exclusive',
            'interval', 'transition', 'lang'] as $key) {
            if (!is_string($_POST[$key] ?? null)) {
                throw new \InvalidArgumentException('Invalid presentation input.');
            }
            $input[$key] = $_POST[$key];
        }
        $input['source_gallery_id'] = (string) $sourceGalleryId;
        $snapshot = \Gallery\Services\presentation_link_snapshot($input);
        $code = \Gallery\Services\presentation_link_create(
            $kind, (int) $gallery['id'], $snapshot,
        );
        echo json_encode([
            'ok' => true,
            'url' => \Gallery\Core\presentation_public_url($code),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (\InvalidArgumentException) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => t('presentation.link_invalid')]);
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => t('presentation.link_unavailable')]);
    }
    return true;
}

/**
 * Audit event identifier for public requests refused by unknown schema state.
 * Type: string.
 * Units: not applicable.
 * Scope: public schema-policy refusals.
 * Consumers: public schema failure audit logging.
 * Rationale: distinguish unverifiable public schema policy from ordinary route failures.
 */
const PUBLIC_SCHEMA_UNAVAILABLE_EVENT = 'security.public_schema_inspection_unavailable';

/**
 * Audit event identifier for NSFW requests refused by unknown schema state.
 * Type: string.
 * Units: not applicable.
 * Scope: NSFW guard schema-policy refusals.
 * Consumers: NSFW guard failure audit logging.
 * Rationale: distinguish unverifiable NSFW schema policy from ordinary access denial.
 */
const NSFW_GUARD_SCHEMA_UNAVAILABLE_EVENT = 'security.nsfw_schema_inspection_unavailable';

/**
 * Select the safe response representation for an NSFW schema failure.
 *
 * Route classification is centralized so binary media endpoints never receive
 * an HTML document and structured browser clients receive valid JSON.
 *
 * @param string $page Resolved route identifier.
 * @return string One of html, json, or text.
 */
function public_schema_unavailable_response_format(string $page): string
{
    if ($page === 'cooperative_gallery' && ($_GET['fragment'] ?? '') === '1') {
        return 'json';
    }
    if (in_array(
        $page,
        [
            'cooperative_content_api',
            'cooperative_metadata_api',
            'gallery_lightbox_data',
            'smart_gallery_lightbox_data',
            'smart_gallery_map_data',
            'gallery_map_data',
            'public_search',
        ],
        true,
    )) {
        return 'json';
    }
    if (in_array(
        $page,
        [
            'cooperative_media',
            'media',
            'gallery_ofp_pdf',
            'gallery_music',
            'thumb',
            'public_media',
            'public_thumb',
            'thumbnail_warmup',
            'gallery_cover_asset',
            'gallery_branding_asset',
            'download_gallery',
            'sitemap',
            'robots',
        ],
        true,
    )) {
        return 'text';
    }
    return 'html';
}

/**
 * Backward-compatible NSFW response-format wrapper retained for focused tests.
 *
 * @param string $page Resolved route identifier.
 * @return string One of html, json, or text.
 */
function nsfw_guard_unavailable_response_format(string $page): string
{
    return public_schema_unavailable_response_format($page);
}

/**
 * Record one bounded operational event for a protected public schema 503 response.
 *
 * Logging is best-effort because the same database incident may also make the
 * Admin log table unavailable. Context is restricted to stable application
 * identifiers and never includes SQL, credentials, tokens, session values, or
 * raw exception messages.
 *
 * @param string $feature Stable capability key.
 * @param string $page Resolved route identifier.
 * @param string $format Normalized response representation.
 * @param string $requestId Safe request correlation identifier.
 * @param string $schemaState Bounded missing/unknown state.
 * @param string $errorCode Stable bounded failure reason.
 * @return void Best-effort record a bounded operational event for the protected response.
 */
function public_schema_log_unavailable(
    string $feature,
    string $page,
    string $format,
    string $requestId,
    string $schemaState = 'unknown',
    string $errorCode = 'inspection_failed',
): void {
    if (!function_exists('Gallery\Services\admin_log_event')) {
        return;
    }

    $feature = preg_match('/^[A-Za-z0-9_.-]{1,120}$/D', $feature) === 1
        ? $feature
        : 'public_schema';
    $schemaState = in_array($schemaState, ['missing', 'unknown'], true)
        ? $schemaState
        : 'unknown';
    $errorCode = preg_match('/^[a-z0-9_]{1,80}$/D', $errorCode) === 1
        ? $errorCode
        : 'inspection_failed';
    try {
        admin_log_event(
            'error',
            $feature === 'nsfw_guard'
                ? NSFW_GUARD_SCHEMA_UNAVAILABLE_EVENT
                : PUBLIC_SCHEMA_UNAVAILABLE_EVENT,
            'Protected public request was refused because required schema policy could not be verified.',
            [
                'feature' => $feature,
                'schema_state' => $schemaState,
                'error_code' => $errorCode,
                'route' => substr($page, 0, 80),
                'response_format' => $format,
            ],
            [
                'category' => 'security',
                'severity' => 'error',
                'request_id' => $requestId,
                'route_name' => substr($page, 0, 80),
            ],
        );
    } catch (\Throwable) {
        // A secondary observability failure must never weaken the protective response.
    }
}

/**
 * Backward-compatible NSFW logging wrapper.
 *
 * @param string $page Resolved route identifier.
 * @param string $format Normalized response representation.
 * @param string $requestId Safe request correlation identifier.
 * @return void Record the compatibility NSFW schema failure event.
 */
function nsfw_guard_log_schema_unavailable(
    string $page,
    string $format,
    string $requestId,
): void {
    public_schema_log_unavailable('nsfw_guard', $page, $format, $requestId);
}

/**
 * Return a generic 503 response when protected public schema policy cannot be verified.
 *
 * The response intentionally avoids normal page layout rendering because that
 * layout can request additional gallery metadata and re-enter the same policy.
 * No SQL details, schema names, tokens, paths, or exception messages are sent
 * to the visitor.
 *
 * @param string $page Resolved route identifier.
 * @param string $feature Stable capability key for bounded diagnostics.
 * @param string $schemaState Bounded missing/unknown state.
 * @param string $errorCode Stable bounded failure reason.
 * @return void Send the route-appropriate no-store 503 response.
 */
function cms_public_schema_unavailable(
    string $page,
    string $feature,
    string $schemaState = 'unknown',
    string $errorCode = 'inspection_failed',
): void {
    // $requestId stores the safe correlation identifier shown to the visitor.
    $requestId = function_exists('Gallery\Services\telemetry_request_id')
        ? telemetry_request_id()
        : '';
    // $message stores the translated public wording shared by every representation.
    $message = t(
        'public.schema_temporarily_unavailable',
        'The gallery is temporarily unavailable. Please try again later.',
    );
    // $format stores the route-appropriate response representation.
    $format = public_schema_unavailable_response_format($page);

    public_schema_log_unavailable(
        $feature,
        $page,
        $format,
        $requestId,
        $schemaState,
        $errorCode,
    );

    http_response_code(503);
    clear_response_cache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('Retry-After: 60');
    header('X-Robots-Tag: noindex, nofollow');

    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => 'service_unavailable',
            'message' => $message,
            'request_id' => $requestId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return;
    }
    if ($format === 'text') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
        if ($requestId !== '') {
            echo
                "\n"
                    . t('public.request_reference', 'Reference: {request_id}', [
                        'request_id' => $requestId,
                    ]);
        }
        return;
    }

    header('Content-Type: text/html; charset=utf-8');
    $title = t('public.service_unavailable_title', 'Temporarily unavailable');
    $requestReference = $requestId !== ''
        ? t('public.request_reference', 'Reference: {request_id}', [
            'request_id' => $requestId,
        ])
        : '';
    view_render_public_service_unavailable($title, $message, $requestReference);
}

/**
 * Backward-compatible NSFW-specific response wrapper.
 *
 * @param string $page Resolved route identifier.
 * @return void Emits the existing unavailable response for the NSFW guard schema.
 */
function cms_nsfw_guard_schema_unavailable(string $page): void
{
    cms_public_schema_unavailable($page, 'nsfw_guard');
}

/**
 * Send conditional file validators while preventing visual-preview cache reuse.
 * @param string $path Filesystem path of the authorized response asset.
 * @param string $cacheControl Cache policy for ordinary non-preview responses.
 * @return void Sends validators and cache policy, or exits with HTTP 304 for a matching ordinary request.
 */
function send_conditional_file_headers(string $path, string $cacheControl): void
{
    clear_response_cache_headers();
    // $mtime stores an intermediate value used by the surrounding gallery workflow.
    $mtime = (int) filemtime($path);
    // $size stores an intermediate value used by the surrounding gallery workflow.
    $size = (int) filesize($path);
    // $etag stores an intermediate value used by the surrounding gallery workflow.
    $etag = '"' . sha1($path . '|' . $mtime . '|' . $size) . '"';
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
    header(
        'Cache-Control: '
            . (
                (string) ($_GET['preview'] ?? '') === 'visual'
                    ? 'private, no-store, max-age=0'
                    : $cacheControl
            ),
    );

    // $clientEtag stores an intermediate value used by the surrounding gallery workflow.
    $clientEtag = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    // $clientModifiedSince stores an intermediate value used by the surrounding gallery workflow.
    $clientModifiedSince = (string) ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    if (
        (string) ($_GET['preview'] ?? '') !== 'visual'
        && (
            $clientEtag === $etag
            || (
                $clientModifiedSince !== ''
                && (int) strtotime($clientModifiedSince) >= $mtime
            )
        )
    ) {
        http_response_code(304);
        exit();
    }
}

/**
 * Remove inherited PHP/session cache headers before an asset route sets its own policy.
 *
 * @return void Removes Cache-Control, Pragma and Expires response headers.
 */
function clear_response_cache_headers(): void
{
    header_remove('Cache-Control');
    header_remove('Pragma');
    header_remove('Expires');
}

/**
 * Send a cache policy after removing inherited PHP/session cache headers, forcing visual-preview responses private and unstoreable.
 *
 * @param string $cacheControl Cache policy for ordinary non-preview responses.
 * @return void Emits the selected Cache-Control header.
 */
function send_asset_cache_control(string $cacheControl): void
{
    clear_response_cache_headers();
    header(
        'Cache-Control: '
            . (
                (string) ($_GET['preview'] ?? '') === 'visual'
                    ? 'private, no-store, max-age=0'
                    : $cacheControl
            ),
    );
}

/**
 * Prepare translated Up/Down navigation labels for the shared public view.
 *
 * @return void Render both page-edge controls with the active language.
 */
function render_back_to_top_button(): void
{
    view_render_back_to_top_button(
        t('public.back_to_top_label', 'Go back to top'),
        t('public.back_to_top_short', 'Top'),
        t('public.back_to_bottom_label', 'Go to bottom'),
        t('public.back_to_bottom_short', 'Down'),
    );
}

/**
 * Render the standard not-found response for an unavailable route or resource.
 * @return void Render the standard not-found response and terminate route handling.
 */
function cms_not_found(): void
{
    http_response_code(404);
    if (!headers_sent()) {
        header('X-Robots-Tag: noindex, nofollow');
    }
    render_header(t('public.not_found_title', 'Not found'));
    view_render_not_found(
        t('public.not_found_title', 'Not found'),
        t('public.not_found_message', 'The requested page was not found.'),
    );
    render_footer();
}

/** Read only the Range field applicable to this native media request.
 * HEAD ignores Range; without validators, If-Range selects a complete GET.
 * @return string Requested GET range, or empty for a complete representation.
 */
function http_media_range_header(): string
{
    return request_method() === 'GET' && !isset($_SERVER['HTTP_IF_RANGE'])
        ? (string) ($_SERVER['HTTP_RANGE'] ?? '') : '';
}

/** Stream an already authorized audio original with a prepared byte range.
 * Callers own authorization, original verification and range interpretation.
 * @param array{path:string,track:array{filename:string,mime:string,size:int}}|null $document Verified original, or null for an opaque missing response.
 * @param array{start:int,end:int,partial:bool}|null $range Prepared complete or partial range, or null for an unsatisfiable request.
 * @param bool $download Whether delivery is an attachment instead of inline.
 * @param bool $nativeCache Whether the authorized native caller opted in.
 * @return void Emits private GET/HEAD audio, 404, 405 or 416 without exposing paths.
 */
function stream_verified_audio_document(
    ?array $document,
    ?array $range,
    bool $download = false,
    bool $nativeCache = false,
): void {
    $method = \Gallery\Core\request_method();
    clear_response_cache_headers();
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: same-origin');
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        return;
    }
    $handle = $document !== null ? @fopen($document['path'], 'rb') : false;
    if ($document === null || $handle === false) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        if ($method !== 'HEAD')
            echo 'Not found';
        return;
    }
    try {
        $size = $document['track']['size'];
        header('Accept-Ranges: bytes');
        if ($range === null) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            return;
        }
        if ($nativeCache && !$range['partial']) {
            header_remove('Pragma');
            header('Vary: Authorization, X-PHP-Gallery-Track-Cache', false);
            header('X-PHP-Gallery-Track-Cache: 1');
            header('Cache-Control: private, no-cache');
        }
        header('Content-Type: ' . $document['track']['mime']);
        $disposition = $download ? 'attachment' : 'inline';
        header(
            'Content-Disposition: '
                . $disposition
                . '; filename="audio"; filename*=UTF-8\'\''
                . rawurlencode($document['track']['filename']),
        );
        $length = $range['end'] - $range['start'] + 1;
        header('Content-Length: ' . $length);
        if ($range['partial']) {
            http_response_code(206);
            header(
                'Content-Range: bytes '
                    . $range['start']
                    . '-'
                    . $range['end']
                    . '/'
                    . $size,
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE)
            session_write_close();
        if ($method === 'GET' && fseek($handle, $range['start']) === 0) {
            $output = fopen('php://output', 'wb');
            if ($output !== false) {
                stream_copy_to_stream($handle, $output, $length);
                fclose($output);
            }
        }
    } finally {
        fclose($handle);
    }
}
