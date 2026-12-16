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
 *   2026-12-09
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\absolute_public_url;
use function Gallery\Core\canonical_url_for_gallery;
use function Gallery\Core\public_base_url;
use function Gallery\Core\url_for;

/**
 * Bound accepted pagination keys for public tag galleries.
 * Type: int
 * Units: tag result pages
 * Scope: accepted public tag pagination query values
 * Consumers: seo_request_guard_tag_page_is_valid
 * Rationale: bound page arithmetic and reject unreasonable crawler inputs.
 * Value: 1,000,000 pages
 */
const CMS_SEO_REQUEST_GUARD_TAG_PAGE_MAX = 1000000;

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
 * Return the lower-bound expected-refusal summary for Admin dashboard rendering.
 *
 * @return array{enabled:bool,logging_enabled:bool,observed_lower_bound:int,reason_counts:array{unexpected_parameter:int,invalid_tag_gallery_page:int,duplicate_tag_gallery_page:int}} Current enforcement and bounded expected-refusal summary for Admin.
 */
function seo_request_guard_status(): array
{
    $reasons = [
        'unexpected_parameter' => 0,
        'invalid_tag_gallery_page' => 0,
        'duplicate_tag_gallery_page' => 0,
    ];
    $observed = 0;
    if (function_exists('Gallery\\Core\\admin_log_incident_load_if_present')) {
        \Gallery\Core\admin_log_incident_load_if_present('seo.request_guard_rejected');
    }
    if (function_exists(__NAMESPACE__ . '\\admin_log_incident_buffer')) {
        foreach (admin_log_incident_buffer()->snapshots() as $snapshot) {
            if (($snapshot['event_key'] ?? '') !== 'seo.request_guard_rejected') {
                continue;
            }
            $observed = max(0, (int) ($snapshot['occurrences'] ?? 0));
            foreach ($reasons as $reason => $_count) {
                $reasons[$reason] = max(
                    0,
                    (int) ($snapshot['reasons'][$reason] ?? 0),
                );
            }
            break;
        }
    }
    return [
        'enabled' => seo_request_guard_enabled(),
        'logging_enabled' => seo_request_guard_logging_enabled(),
        'observed_lower_bound' => $observed,
        'reason_counts' => $reasons,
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
        'tag' => ['slug', 'view_as', 'tag_gallery_page'],
        'public_search' => ['q', 'context_only', 'gallery_id', 'phase', 'view_as'],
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
        'browser_i18n' => ['scope', 'lang', 'v', 'features'],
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
 * @param string $rawQueryString Raw query component used to detect repeated tag pagination keys.
 * @return list<string> Unexpected parameter names, including invalid fallback-notice values.
 */
function seo_request_guard_unexpected_query_parameters(
    string $page,
    array $query,
    string $rawQueryString = '',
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

    if (
        $page === 'tag'
        && array_key_exists('tag_gallery_page', $query)
        && !seo_request_guard_tag_page_is_valid($query['tag_gallery_page'])
    ) {
        $unexpected[] = 'tag_gallery_page';
    }
    if (
        $page === 'tag'
        && seo_request_guard_tag_page_is_duplicated($rawQueryString)
    ) {
        $unexpected[] = 'tag_gallery_page';
    }

    sort($unexpected, SORT_STRING);
    return array_values(array_unique($unexpected));
}

/**
 * Validate the scalar, canonical positive page syntax used by tag pagination.
 *
 * @param scalar|array<array-key,mixed>|null $value Parsed tag page query value.
 * @return bool Whether the value is one canonical decimal page from 1 through 1,000,000.
 */
function seo_request_guard_tag_page_is_valid(mixed $value): bool
{
    if (!is_string($value) && !is_int($value)) {
        return false;
    }
    $text = (string) $value;
    if (!preg_match('/^[1-9][0-9]{0,6}$/D', $text)) {
        return false;
    }
    return (int) $text <= CMS_SEO_REQUEST_GUARD_TAG_PAGE_MAX;
}

/**
 * Detect repeated tag pagination keys in the raw query string.
 *
 * @param string $rawQueryString Raw query component supplied by the request adapter.
 * @return bool Whether the tag page key occurs more than once, including encoded key spellings.
 */
function seo_request_guard_tag_page_is_duplicated(string $rawQueryString): bool
{
    $matches = 0;
    foreach (preg_split('/[&;]/', $rawQueryString) ?: [] as $pair) {
        $separator = strpos($pair, '=');
        $rawName = $separator === false ? $pair : substr($pair, 0, $separator);
        if (rawurldecode(str_replace('+', ' ', $rawName)) !== 'tag_gallery_page') {
            continue;
        }
        $matches++;
        if ($matches > 1) {
            return true;
        }
    }
    return false;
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
 * @param string $rawQueryString Raw query component used to detect duplicate tag page keys.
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
    string $rawQueryString = '',
): array {
    if (
        !in_array(strtoupper($method), ['GET', 'HEAD'], true)
        || !seo_request_guard_enabled()
    ) {
        return ['action' => 'allow'];
    }
    if (seo_request_guard_route_is_exempt($page)) {
        return ['action' => 'allow'];
    }

    $unexpected = seo_request_guard_unexpected_query_parameters(
        $page,
        $query,
        $rawQueryString,
    );
    if ($page === 'home' && $unexpected !== []) {
        return [
            'action' => 'redirect',
            'status' => 301,
            'location' => seo_request_guard_home_redirect_location($query),
        ];
    }
    $invalidTagPage = $page === 'tag'
        && (
            (array_key_exists('tag_gallery_page', $query)
                && !seo_request_guard_tag_page_is_valid(
                    $query['tag_gallery_page'],
                ))
            || seo_request_guard_tag_page_is_duplicated($rawQueryString)
        );
    if (($authenticated && !$invalidTagPage) || $unexpected === []) {
        return ['action' => 'allow'];
    }

    seo_request_guard_log_rejection(
        $page,
        $unexpected,
        $requestUri,
        $remoteAddress,
        $userAgent,
        $rawQueryString,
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
 * @param string $userAgent Client User-Agent retained only for legacy sampling compatibility.
 * @param string $rawQueryString Raw query component used to select a bounded reason code.
 * @return void Records a bounded rejection event when logging is enabled.
 */
function seo_request_guard_log_rejection(
    string $page,
    array $unexpected,
    string $requestUri = '',
    string $remoteAddress = '',
    string $userAgent = '',
    string $rawQueryString = '',
): void {
    if (!seo_request_guard_logging_enabled()) {
        return;
    }
    if (function_exists('Gallery\\Core\\admin_log_incident_load')) {
        \Gallery\Core\admin_log_incident_load();
    }
    if (function_exists('Gallery\\Services\\admin_log_incident_observe')) {
        $reason = $page === 'tag'
            && in_array('tag_gallery_page', $unexpected, true)
                ? (seo_request_guard_tag_page_is_duplicated(
                    $rawQueryString,
                )
                    ? 'duplicate_tag_gallery_page'
                    : 'invalid_tag_gallery_page')
                : 'unexpected_parameter';
        \Gallery\Services\admin_log_incident_observe(
            'seo.request_guard_rejected',
            $reason,
            [],
            'info',
        );
    }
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
            $canonical = url_for('tag', ['slug' => $slug]);
            $tagPage = $query['tag_gallery_page'] ?? null;
            if (
                seo_request_guard_tag_page_is_valid($tagPage)
                && (int) $tagPage > 1
            ) {
                $canonical .= str_contains($canonical, '?') ? '&' : '?';
                $canonical .= 'tag_gallery_page=' . (int) $tagPage;
            }
            return absolute_public_url($canonical);
        }
    }

    return '';
}
