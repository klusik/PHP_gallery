<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/seo_request_guard.php
 * Module Type: Service
 *
 * Purpose:
 *   Defends public crawler-facing routes against query-string spam and duplicate URL pollution.
 *
 * Responsibilities:
 *   - Keep public GET parameter validation centralized
 *   - Build explicit redirect/reject decisions for suspicious public query strings before controllers render content
 *   - Return stable fallback canonical URLs for public pages that do not own a richer SEO model
 *   - Keep rejection logging sampled so crawler abuse cannot flood the admin log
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

use Throwable;
use function Gallery\Core\absolute_public_url;
use function Gallery\Core\canonical_url_for_gallery;
use function Gallery\Core\public_base_url;
use function Gallery\Core\url_for;

/**
 * Type: int
 * Units: sampled rejection events per UTC day
 * Scope: SEO request guard Admin log emissions
 * Consumers: seo_request_guard_log_rejection
 * Rationale: prevent repeated rejected query traffic from filling the Admin log.
 * Value: 25 events
 */
const CMS_SEO_REQUEST_GUARD_LOG_LIMIT_PER_DAY = 25;

/**
 * Return whether public query-string spam protection is active.
 *
 * @return bool True when the condition matches.
 */
function seo_request_guard_enabled(): bool
{
    return app_setting('seo_request_guard_enabled', '1') === '1';
}

/**
 * Persist whether public query-string spam protection is active.
 *
 * @param bool $enabled Enabled flag.
 * @return void Persists the public query-string spam protection setting.
 */
function set_seo_request_guard_enabled(bool $enabled): void
{
    set_app_setting('seo_request_guard_enabled', $enabled ? '1' : '0');
}

/**
 * Return whether sampled rejected-query events should be written into Admin logs.
 *
 * @return bool True when the condition matches.
 */
function seo_request_guard_logging_enabled(): bool
{
    return app_setting('seo_request_guard_logging_enabled', '1') === '1';
}

/**
 * Persist whether sampled rejected-query events should be written into Admin logs.
 *
 * @param bool $enabled Enabled flag.
 * @return void Persists whether sampled rejections are written to Admin logs.
 */
function set_seo_request_guard_logging_enabled(bool $enabled): void
{
    set_app_setting('seo_request_guard_logging_enabled', $enabled ? '1' : '0');
}

/**
 * Return a compact status model for Admin dashboard rendering.
 *
 * @return array{enabled:bool,logging_enabled:bool,log_day:string,log_count:int,log_limit:int} Current enforcement and bounded logging status for Admin.
 */
function seo_request_guard_status(): array
{
    return [
        'enabled' => seo_request_guard_enabled(),
        'logging_enabled' => seo_request_guard_logging_enabled(),
        'log_day' => (string) app_setting('seo_request_guard_log_day', ''),
        'log_count' => max(
            0,
            (int) app_setting('seo_request_guard_log_count', '0'),
        ),
        'log_limit' => CMS_SEO_REQUEST_GUARD_LOG_LIMIT_PER_DAY,
    ];
}

/**
 * Return whether a public route is an explicit non-indexable download endpoint.
 *
 * This is crawler hygiene only. Authorization remains entirely in the route
 * controllers/services and must not depend on robots metadata.
 *
 * @param string $page Public route identifier.
 * @return bool Whether this route serves a non-indexable download.
 */
function seo_request_guard_route_is_non_indexable_download(string $page): bool
{
    return in_array(
        $page,
        [
            'gallery_ofp_pdf',
            'gallery_music',
            'download_gallery_start',
            'download_gallery',
            'download_gallery_manifest',
            'download_gallery_file',
            'download_smart_gallery_start',
            'download_smart_gallery',
            'download_smart_gallery_manifest',
            'download_smart_gallery_file',
        ],
        true,
    );
}

/**
 * Emit standards-compatible crawler exclusion for download route responses.
 *
 * The dispatcher calls this before the download controller so successful ZIP,
 * JSON manifest, source-stream, controlled error, and authorization responses
 * consistently remain outside search indexes. Normal gallery pages are not
 * affected.
 *
 * @param string $page Public route identifier.
 * @return ?string `noindex, nofollow` for non-indexable download routes, otherwise null.
 */
function seo_request_guard_route_robots_header_value(string $page): ?string
{
    return seo_request_guard_route_is_non_indexable_download($page)
        ? 'noindex, nofollow'
        : null;
}

/**
 * Return route names where strict public query validation must not run.
 *
 * @param string $page Public route identifier.
 * @return bool True when strict public query validation is exempt for this route.
 */
function seo_request_guard_route_is_exempt(string $page): bool
{
    if (str_starts_with($page, 'admin')) {
        return true;
    }
    // Viewer account routes own strict bearer/pre-auth validation and may carry security tokens.
    // Exempt them so the SEO guard cannot reject or log complete secret-bearing query URLs.
    if (str_starts_with($page, 'viewer_')) {
        return true;
    }

    return in_array(
        $page,
        [
            'setup',
            'mobile_webdav',
            'site_maintenance_cron',
            'upload_automation_upload',
            'cooperative_gallery',
            'cooperative_content_api',
            'cooperative_media',
            'cooperative_metadata_api',
            'cooperative_peer_api',
            'cooperative_proposal_api',
            'gallery_migration_manifest',
            'gallery_migration_asset',
            'gallery_migration_package',
            'gallery_migration_receive_manifest',
            'gallery_migration_receive_asset',
            'gallery_migration_receive_package',
            'gallery_migration_receive_complete',
            'gallery_migration_receive_status',
        ],
        true,
    );
}

/**
 * Return known analytics parameters that do not change rendered content.
 *
 * @return array<string,bool> Map of recognized analytics parameter names to true.
 */
function seo_request_guard_ignored_tracking_parameters(): array
{
    return [
        'utm_source' => true,
        'utm_medium' => true,
        'utm_campaign' => true,
        'utm_content' => true,
        'utm_term' => true,
        'gclid' => true,
        'gbraid' => true,
        'wbraid' => true,
        'fbclid' => true,
        'msclkid' => true,
    ];
}

/**
 * Return accepted public query keys, including gallery presentation intent.
 *
 * @param string $page Public route identifier.
 * @return array<int,string> Allowed query parameter names for this route.
 */
function seo_request_guard_allowed_parameters_for_page(string $page): array
{
    $global = ['page', 'lang', 'preview'];
    $map = [
        // The controller accepts only the canonical nonauthorizing handle.
        // Keep unknown queries subject to this guard before Admin login.
        'app_linking_start' => ['request_handle'],
        // These are bearer routes; their controllers validate exact query syntax.
        // The tree-v1 endpoint owns canonical tree/revision syntax and bearer
        // authorization. The SEO guard validates only parameter names here.
        'app_linking_galleries' => ['after', 'tree', 'revision'],
        'app_linking_gallery_detail' => ['gallery_id'],
        'app_linking_media' => ['gallery_id', 'kind', 'after', 'image_id', 'track_id'],
        'home' => ['gallery_page', 'view_as'],
        // Presentation changes client playback only; the gallery controller
        // still enforces the same visibility, password, share and NSFW gates.
        'gallery' => [
            'public_path',
            'gallery_path',
            'slug',
            'gallery_page',
            'photo_page',
            'share',
            'token',
            'q',
            'view_as',
            'presentation',
            'autoplay',
            'presentation_music',
            'presentation_interval',
            'presentation_transition',
            'presentation_fullscreen',
            'presentation_exclusive',
            'benchmark_token',
            'benchmark_run',
            'benchmark_cache_bust',
            'benchmark_phase',
        ],
        'smart_gallery' => [
            'slug',
            'photo_page',
            'source_gallery_id',
            'view_as',
            'presentation',
            'autoplay',
            'presentation_music',
            'presentation_interval',
            'presentation_transition',
            'presentation_fullscreen',
            'presentation_exclusive',
        ],
        'tag' => ['slug', 'view_as'],
        'public_search' => ['q', 'context_only', 'gallery_id', 'phase'],
        'gallery_lightbox_data' => [
            'id',
            'limit',
            'offset',
            'target_image_id',
            'view_as',
            'benchmark_token',
            'benchmark_run',
            'benchmark_phase',
        ],
        'smart_gallery_lightbox_data' => [
            'id',
            'limit',
            'offset',
            'target_image_id',
            'source_gallery_id',
            'view_as',
        ],
        'smart_gallery_map_data' => ['id', 'source_gallery_id', 'view_as'],
        'gallery_map_data' => ['id', 'view_as'],
        'picture_game' => ['id', 'view_as'],
        'vote' => ['id'],
        'gallery_access' => ['id', 'token', 'share', 'return'],
        'share' => ['token', 'id', 'view_as'],
        'media' => ['id', 'v', 'ofp', 'download', 'share', 'token'],
        'gallery_ofp_pdf' => ['id', 'document', 'download', 'share', 'token'],
        'gallery_music' => [
            'id',
            'track',
            'playlist',
            'download',
            'share',
            'token',
            'view_as',
        ],
        'thumb' => ['id', 'size', 'format', 'v'],
        'public_media' => ['public_path', 'v'],
        'public_thumb' => ['public_path', 'size', 'format', 'v'],
        'gallery_cover_asset' => ['id', 'v'],
        'gallery_branding_asset' => ['id', 'kind', 'v'],
        'theme_background_asset' => ['variant', 'v'],
        'theme_branding_asset' => ['kind', 'v'],
        'favicon_asset' => ['s', 'v'],
        'link_favicon_asset' => ['f'],
        'theme_css' => ['v'],
        'browser_i18n' => ['scope', 'lang', 'v'],
        'download_gallery_start' => ['id', 'token', 'share'],
        'download_gallery' => ['id', 'token', 'share', 'capability'],
        'download_gallery_manifest' => ['id', 'token', 'share', 'capability'],
        'download_gallery_file' => [
            'gallery_id',
            'image_id',
            'v',
            'mr',
            's',
            'token',
            'share',
            'capability',
        ],
        'download_smart_gallery_start' => ['id'],
        'download_smart_gallery' => ['id', 'capability'],
        'download_smart_gallery_manifest' => ['id', 'capability'],
        'download_smart_gallery_file' => [
            'smart_gallery_id',
            'image_id',
            'v',
            'mr',
            's',
            'capability',
        ],
        'robots' => [],
        'sitemap' => [],
        'not_found' => [],
    ];

    return array_values(array_unique(array_merge($global, $map[$page] ?? [])));
}

/**
 * Return unexpected public query keys, accepting the fixed fallback notice only with its preview markers.
 *
 * @param string $page Normalized public route identifier.
 * @param array<array-key,scalar|array<array-key,mixed>|null> $query Parsed request query values; bracket-syntax arrays are not valid notice tokens.
 * @return list<string> Unexpected parameter names, including invalid fallback-notice values.
 */
function seo_request_guard_unexpected_query_parameters(
    string $page,
    array $query,
): array {
    $allowed = array_fill_keys(
        seo_request_guard_allowed_parameters_for_page($page),
        true,
    );
    $tracking = seo_request_guard_ignored_tracking_parameters();
    $unexpected = [];

    foreach (array_keys($query) as $rawName) {
        $name = (string) $rawName;
        $lowerName = strtolower($name);
        $validAnonymousFallbackNotice =
            $page === 'home'
            && $name === 'visual_notice'
            && ($query['visual_notice'] ?? null) === 'anonymous_fallback'
            && ($query['preview'] ?? null) === 'visual'
            && ($query['view_as'] ?? null) === 'anonymous';
        if (
            isset($allowed[$name])
            || isset($tracking[$lowerName])
            || $validAnonymousFallbackNotice
        ) {
            continue;
        }
        $unexpected[] = $name;
    }

    sort($unexpected, SORT_STRING);
    return $unexpected;
}

/**
 * Build the public GET query-string enforcement decision before route handlers render content.
 *
 * @param string $page Route identifier.
 * @param string $method HTTP request method supplied by the bootstrap boundary.
 * @param array<array-key,scalar|array<array-key,mixed>|null> $query Parsed query values supplied by the bootstrap boundary; invalid or mismatched fallback-notice values remain unexpected.
 * @param bool $authenticated Whether an authenticated administrator is already available.
 * @param string $requestUri Raw request URI used only for redacted sampled logging.
 * @param string $remoteAddress Remote address used only for sampled security logging.
 * @param string $userAgent User-Agent used only for sampled security logging.
 * @return array{action:string,status?:int,location?:string,headers?:array<string,string>,body?:string} Allow, redirect or reject decision with only the response fields required by that action.
 */
function seo_request_guard_enforcement_decision(
    string $page,
    string $method,
    array $query,
    bool $authenticated,
    string $requestUri = '',
    string $remoteAddress = '',
    string $userAgent = '',
): array {
    if (strtoupper($method) !== 'GET' || !seo_request_guard_enabled()) {
        return ['action' => 'allow'];
    }
    if (seo_request_guard_route_is_exempt($page)) {
        return ['action' => 'allow'];
    }

    $unexpected = seo_request_guard_unexpected_query_parameters($page, $query);
    if ($page === 'home' && $unexpected !== []) {
        return [
            'action' => 'redirect',
            'status' => 301,
            'location' => seo_request_guard_home_redirect_location($query),
        ];
    }
    if ($authenticated || $unexpected === []) {
        return ['action' => 'allow'];
    }

    seo_request_guard_log_rejection(
        $page,
        $unexpected,
        $requestUri,
        $remoteAddress,
        $userAgent,
    );
    return [
        'action' => 'reject',
        'status' => 404,
        'headers' => [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ],
        'body' => "Not found.\n",
    ];
}

/**
 * Build the canonical homepage redirect while retaining supported parameters and an exact anonymous fallback notice.
 *
 * @param array<array-key,scalar|array<array-key,mixed>|null> $query Parsed request query values; nested values are retained only for established generic parameters.
 * @return string Absolute canonical homepage URL with supported parameters, preview/audience markers, and the fixed notice only when all three notice conditions match.
 */
function seo_request_guard_home_redirect_location(array $query): string
{
    $supported = array_fill_keys([
        'gallery_page',
        'view_as',
        'lang',
        'preview',
    ], true);
    $retained = [];
    foreach ($query as $name => $value) {
        if (isset($supported[(string) $name])) {
            $retained[(string) $name] = $value;
        }
    }
    if (
        ($query['preview'] ?? null) === 'visual'
        && ($query['view_as'] ?? null) === 'anonymous'
        && ($query['visual_notice'] ?? null) === 'anonymous_fallback'
    ) {
        $retained['visual_notice'] = 'anonymous_fallback';
    }

    $location = rtrim(public_base_url(), '/') . '/';
    if ($retained !== []) {
        $location .= '?' . http_build_query($retained);
    }
    return $location;
}

/**
 * Return a bounded request target safe for security logging.
 *
 * Query-string values are intentionally omitted because public routes may carry
 * bearer credentials such as download capabilities or share/access tokens. The
 * unexpected parameter-name list is logged separately, so retaining query
 * values adds credential-exposure risk without useful diagnostic value.
 *
 * @param string $requestUri Original request URI; query values are omitted.
 * @return string Request path with a marker when a query string was present.
 */
function seo_request_guard_safe_request_target_for_log(string $requestUri): string
{
    $requestUri = (string) $requestUri;
    if ($requestUri === '') {
        return '';
    }

    $queryPosition = strpos($requestUri, '?');
    $hasQuery = $queryPosition !== false;
    $path = $hasQuery ? substr($requestUri, 0, $queryPosition) : $requestUri;
    if ($path === '') {
        $path = '/';
    }

    $suffix = $hasQuery ? '?[query-redacted]' : '';
    $maxPathLength = max(0, 500 - strlen($suffix));
    return substr($path, 0, $maxPathLength) . $suffix;
}

/**
 * Log sampled query rejections without allowing crawler floods to fill the log table.
 *
 * @param string $page Page number or page data.
 * @param list<string> $unexpected Unexpected query parameter names.
 * @param string $requestUri Original request URI; query values are redacted.
 * @param string $remoteAddress Client address truncated for sampled security logs.
 * @param string $userAgent Client User-Agent truncated for sampled security logs.
 * @return void Records a rate-limited rejection event when logging is enabled.
 */
function seo_request_guard_log_rejection(
    string $page,
    array $unexpected,
    string $requestUri = '',
    string $remoteAddress = '',
    string $userAgent = '',
): void {
    if (
        !seo_request_guard_logging_enabled()
        || !function_exists('Gallery\\Services\\admin_log_event')
    ) {
        return;
    }

    $today = gmdate('Y-m-d');
    $storedDay = (string) app_setting('seo_request_guard_log_day', '');
    $count = max(0, (int) app_setting('seo_request_guard_log_count', '0'));
    try {
        if ($storedDay !== $today) {
            set_app_setting('seo_request_guard_log_day', $today);
            set_app_setting('seo_request_guard_log_count', '0');
            $count = 0;
        }

        $limit = CMS_SEO_REQUEST_GUARD_LOG_LIMIT_PER_DAY;
        if ($count > $limit) {
            return;
        }

        set_app_setting('seo_request_guard_log_count', (string) ($count + 1));
    } catch (Throwable) {
        return;
    }
    if ($count === $limit) {
        admin_log_event(
            'warning',
            'seo.request_guard_log_limit_reached',
            'SEO request guard reached its daily sampled log limit.',
            [
                'day' => $today,
                'limit' => $limit,
            ],
            [
                'category' => 'security',
                'severity' => 'warning',
                'route_name' => $page,
            ],
        );
        return;
    }

    admin_log_event(
        'warning',
        'seo.request_guard_rejected',
        'Rejected suspicious public query string before rendering.',
        [
            'page' => $page,
            'unexpected_parameters' => $unexpected,
            'request_uri' =>
                seo_request_guard_safe_request_target_for_log($requestUri),
            'remote_addr' => substr($remoteAddress, 0, 80),
            'user_agent' => substr($userAgent, 0, 300),
        ],
        [
            'category' => 'security',
            'severity' => 'warning',
            'route_name' => $page,
        ],
    );
}

/**
 * Build a fallback canonical URL for public pages that do not already emit one.
 *
 * @param string $page Page number or page data.
 * @param ?array<string,mixed> $currentGallery Resolved gallery row for a gallery route.
 * @param array<array-key,scalar|array<array-key,mixed>|null> $query Current route query values used for canonical slugs.
 * @return string Absolute canonical URL, or an empty string when the route has no supported canonical mapping.
 */
function seo_request_guard_public_canonical_url(
    string $page,
    ?array $currentGallery = null,
    array $query = [],
): string {
    if ($page === 'home') {
        return rtrim(public_base_url(), '/') . '/';
    }
    if ($page === 'gallery' && $currentGallery !== null) {
        return canonical_url_for_gallery($currentGallery);
    }
    if ($page === 'smart_gallery') {
        $slug = trim((string) ($query['slug'] ?? ''));
        if ($slug !== '') {
            return absolute_public_url(url_for('smart_gallery', [
                'slug' => $slug,
            ]));
        }
    }
    if ($page === 'tag') {
        $slug = trim((string) ($query['slug'] ?? ''));
        if ($slug !== '') {
            return absolute_public_url(url_for('tag', ['slug' => $slug]));
        }
    }

    return '';
}
