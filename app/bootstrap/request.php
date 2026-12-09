<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/bootstrap/request.php
 * Module Type: Core Module
 *
 * Purpose:
 *   Owns request route normalization, SEO guard enforcement, translation initialization, and security-header emission.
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
 *   2026-10-09
 */

declare(strict_types=1);

namespace Gallery\Core;

use function Gallery\Services\seo_request_guard_enforcement_decision;
use function Gallery\Services\public_visual_preview_inherit_referrer_context;
use function Gallery\Services\translation_bootstrap_request;
use const Gallery\Services\CMS_ADMIN_LANGUAGE_COOKIE;
use const Gallery\Services\CMS_LANGUAGE_COOKIE;
use const Gallery\Services\CMS_PUBLIC_LANGUAGE_COOKIE;
use function Gallery\Core\viewer_identity_remember_restore_request;

/**
 * Resolve the route and initialize request-scoped behavior in the legacy startup order, marking preview responses private before SEO redirects.
 *
 * @param Request|null $request Route snapshot already normalized by the kernel, or legacy direct-call input.
 * @return string Resolved page identifier.
 */
function cms_initialize_request(?Request $request = null): string
{
    // Variable $route stores this steps working value.
    $route = $request !== null
        ? $request->routeData()
        : cms_route_from_request();
    // Variable $page stores this steps working value.
    $page = $route['page'];
    $_GET['page'] = $page;
    foreach ($route['params'] as $name => $value) {
        $_GET[$name] = $value;
    }
    $previewReferer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if (
        array_key_exists('preview', $_GET)
        || str_contains($previewReferer, 'preview=visual')
    ) {
        $requestHost = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $requestOrigin = $requestHost === ''
            ? ''
            : (request_is_https() ? 'https://' : 'http://') . $requestHost;
        $previewReferrerContext = public_visual_preview_inherit_referrer_context(
            $_GET,
            request_method(),
            $previewReferer,
            $requestOrigin,
            request_script_base_path(),
        );
        $_GET = $previewReferrerContext['query'];
    }
    cms_prime_gallery_schema_cache($page);
    // Keep every marked workspace response private even if SEO canonicalization returns a redirect before dispatch.
    if (array_key_exists('preview', $_GET) && !headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }
    if (function_exists(
        'Gallery\\Services\\seo_request_guard_enforcement_decision',
    )) {
        $seoDecision = seo_request_guard_enforcement_decision(
            $page,
            request_method(),
            $_GET,
            current_user() !== null,
            (string) ($_SERVER['REQUEST_URI'] ?? ''),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            (string) ($_SERVER['QUERY_STRING'] ?? ''),
        );
        cms_apply_seo_request_guard_decision($seoDecision);
    }
    $languageCookieIntents = translation_bootstrap_request($page, [
        'query' => $_GET,
        'admin_cookie' => (string) ($_COOKIE[CMS_ADMIN_LANGUAGE_COOKIE] ?? ''),
        'legacy_cookie' => (string) ($_COOKIE[CMS_LANGUAGE_COOKIE] ?? ''),
        'public_cookie' => (string) (
            $_COOKIE[CMS_PUBLIC_LANGUAGE_COOKIE] ?? ''
        ),
    ]);
    apply_cookie_intents($languageCookieIntents);
    // Restore only the dedicated viewer persistent credential before response cache classification.
    // The adapter is fail-closed and never mutates administrator identity.
    viewer_identity_remember_restore_request();
    send_security_headers();

    return $page;
}

/**
 * Apply one SEO request-guard decision at the request bootstrap boundary.
 *
 * @param array{action:string,status?:int,location?:string,headers?:array<string,string>,body?:string} $decision Guard decision.
 * @return void Apply the response decision or terminate after emitting it.
 */
function cms_apply_seo_request_guard_decision(array $decision): void
{
    $action = (string) ($decision['action'] ?? 'allow');
    if ($action === 'allow') {
        return;
    }

    $status = (int) (
        $decision['status'] ?? ($action === 'redirect' ? 301 : 404)
    );
    if ($action === 'redirect') {
        $location = (string) ($decision['location'] ?? '');
        if ($location !== '') {
            header('Location: ' . $location, true, $status);
            exit();
        }
        return;
    }

    http_response_code($status);
    if (!headers_sent()) {
        foreach ($decision['headers'] ?? [] as $name => $value) {
            header((string) $name . ': ' . (string) $value);
        }
    }
    echo (string) ($decision['body'] ?? '');
    exit();
}

/**
 * Prime one bounded schema-capability snapshot for high-fanout media requests.
 *
 * Thumbnail/media controllers repeatedly inspect a small set of authentication,
 * public-path, access-policy, NSFW, Viewer, and thumbnail-metadata tables. One
 * information_schema query after the session lock has been released is cheaper
 * and safer under shared-host latency than dozens of independent metadata
 * round-trips per thumbnail. Failure is non-fatal and existing per-object
 * inspection remains the fallback.
 *
 * @param string $page Resolved page identifier.
 * @return void Prime bounded schema observations without authorizing a request.
 */
function cms_prime_read_only_media_schema_cache(string $page): void
{
    if (
        !cms_route_is_read_only_media_asset($page)
        || !function_exists(
            'Gallery\\Services\\schema_inspection_prime_table_snapshots',
        )
    ) {
        return;
    }
    if ($page === 'link_favicon_asset') {
        return;
    }

    $tables = [
        'galleries',
        'images',
        'image_thumbnail_variants',
        'users',
        'admin_remember_tokens',
        'viewer_accounts',
        'viewer_account_state',
        'viewer_sessions',
        'viewer_remember_tokens',
        'viewer_password_reset_tokens',
        'viewer_security_events',
        'viewer_rate_limit_buckets',
        'viewer_rate_limits',
        'viewer_invitations',
        'viewer_registration_state',
        'viewer_registration_requests',
    ];
    if (
        $page === 'cooperative_media'
        && \Gallery\Services\feature_capability_effective_enabled(
            'cooperative_galleries',
        )
    ) {
        $tables = array_merge($tables, [
            'cooperative_identity',
            'cooperative_albums',
            'cooperative_peers',
            'cooperative_groups',
        ]);
    }
    \Gallery\Services\schema_inspection_prime_table_snapshots($tables);
}

/**
 * Start optional request diagnostics before the normal CMS lifecycle marks begin.
 *
 * The helper keeps app/bootstrap.php as a thin coordinator while allowing both the
 * existing gallery benchmark and the opt-in Admin full test run to observe the
 * same lifecycle boundaries.
 *
 * @return void Begin request tracing when an optional collector is available.
 */
function cms_request_trace_begin(): void
{
    if (function_exists(
        'Gallery\\Services\\admin_test_run_bind_request_transport_context',
    )) {
        \Gallery\Services\admin_test_run_bind_request_transport_context([
            'cookie_token' => (string) (
                $_COOKIE[\Gallery\Services\ADMIN_TEST_RUN_COOKIE] ?? ''
            ),
            'request_time_float' => isset($_SERVER['REQUEST_TIME_FLOAT'])
            && is_numeric($_SERVER['REQUEST_TIME_FLOAT'])
                ? (float) $_SERVER['REQUEST_TIME_FLOAT']
                : microtime(true),
            'request_uri' => (string) ($_SERVER['REQUEST_URI'] ?? ''),
            'request_method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            'script_name' => (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
            'protocol' => (string) ($_SERVER['SERVER_PROTOCOL'] ?? ''),
            'https' => request_is_https(),
            'query_keys' => array_keys($_GET),
            'cookie_names' => array_keys($_COOKIE),
        ]);
    }
    if (function_exists('Gallery\\Services\\admin_test_run_request_begin')) {
        \Gallery\Services\admin_test_run_request_begin();
        if (function_exists(
            'Gallery\\Services\\admin_test_run_request_header_intents',
        )) {
            apply_response_header_intents(
                \Gallery\Services\admin_test_run_request_header_intents(),
            );
        }
    }
    cms_request_trace_mark('cms_run_enter');
}

/**
 * Mirror one lifecycle mark into every request diagnostics collector that is active.
 *
 * @param string $name Short lifecycle event name shared by the active collectors.
 * @param array<string,mixed> $context Structured non-secret mark context.
 * @return void Forwards the mark and context to each loaded request diagnostics owner.
 */
function cms_request_trace_mark(string $name, array $context = []): void
{
    if (function_exists('Gallery\\Diagnostics\\admin_test_run_early_mark')) {
        \Gallery\Diagnostics\admin_test_run_early_mark($name, $context);
    }
    if (function_exists('Gallery\\Services\\admin_test_run_mark')) {
        \Gallery\Services\admin_test_run_mark($name, $context);
    }
    if (function_exists('Gallery\\Services\\gallery_benchmark_trace_mark')) {
        \Gallery\Services\gallery_benchmark_trace_mark($name, $context);
    }
}

/**
 * Prime common public page schema once, without resolving optional feature policy.
 *
 * This is an observation-only snapshot. Failed inspection is not cached as
 * absence: the shared inspector retains its normal three-state fallback. The
 * existing mutation/migration invalidation also clears these request snapshots.
 * Media requests keep their separate post-session-unlock priming path.
 * @param string $page Canonical route selected by the request bootstrap.
 * @return void No return value; effects are recorded in the owned state.
 */
function cms_prime_gallery_schema_cache(string $page): void
{
    if (
        !in_array(
            $page,
            [
                'home',
                'gallery',
                'smart_gallery',
                'gallery_lightbox_data',
                'smart_gallery_lightbox_data',
                'tag',
                'public_search',
            ],
            true,
        )
        || !function_exists(
            'Gallery\\Services\\schema_inspection_prime_table_snapshots',
        )
    ) {
        return;
    }
    \Gallery\Services\schema_inspection_prime_table_snapshots([
        'galleries',
        'images',
        'image_thumbnail_variants',
        'users',
        'admin_remember_tokens',
        'gallery_translations',
        'image_translations',
        'tags',
        'gallery_tags',
        'image_tags',
        'image_votes',
        'smart_galleries',
    ]);
}
