<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/seo_request_guard_preview_test.php
 * Module Type: Regression Test
 * Purpose: Preserve visual-preview context through public SEO canonicalization.
 * Responsibilities:
 *   - Verify the protected preview marker is accepted on public routes.
 *   - Verify the exact anonymous fallback notice survives a canonical homepage redirect only with valid preview markers.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Return the subdirectory application URL used to prove canonical path preservation.
     * @return string Absolute fixture base URL ending at the application directory.
     */
    function public_base_url(): string
    {
        return 'https://example.test/gallery';
    }

    /**
     * Build the tag-path fixture used by canonical page assertions.
     * @param string $page Requested fixture route.
     * @param array{slug?:string} $params Optional tag slug for the route.
     * @return string Relative fixture URL.
     */
    function url_for(string $page, array $params = []): string
    {
        return $page === 'tag'
            ? '/gallery/tag/' . rawurlencode((string) ($params['slug'] ?? ''))
            : '/gallery/';
    }

    /**
     * Expand a relative public canonical path in the fixture origin.
     * @param string $path Relative public URL.
     * @return string Absolute fixture URL.
     */
    function absolute_public_url(string $path): string
    {
        return 'https://example.test' . $path;
    }
}

namespace Gallery\Services {
    $GLOBALS['seo_request_guard_observed_incidents'] = [];
    $GLOBALS['seo_request_guard_logging_fixture'] = true;

    /** Enable request policy while preserving each caller's documented default.
     * @param string $key Requested fixture setting.
     * @param string $default Policy fallback supplied by production code.
     * @return string The supplied policy fallback value.
     */
    function app_setting(string $key, string $default = ''): string
    {
        if ($key === 'seo_request_guard_logging_enabled') {
            return $GLOBALS['seo_request_guard_logging_fixture'] ? '1' : '0';
        }
        return $default;
    }

    /**
     * Capture legacy telemetry writes for the regression.
     * @param string $key Requested setting key.
     * @param string $value Candidate value to persist.
     * @return void Records any unexpected setting write without persistence.
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['seo_request_guard_legacy_setting_writes'][] = [$key, $value];
    }

    /** Capture the production incident-observer integration contract.
     * @param string $eventKey Fixed event taxonomy key.
     * @param string $reason Bounded reason code.
     * @param array<string,mixed> $diagnostics Safe diagnostic context.
     * @param string $severity Intended incident severity.
     * @param string $scope Aggregation scope.
     * @return void Stores the call shape for assertions without persistence.
     */
    function admin_log_incident_observe(
        string $eventKey,
        string $reason,
        array $diagnostics = [],
        string $severity = 'warning',
        string $scope = 'default',
    ): void {
        $GLOBALS['seo_request_guard_observed_incidents'][] = [
            $eventKey,
            $reason,
            $diagnostics,
            $severity,
            $scope,
        ];
    }
}

namespace {
    require dirname(__DIR__) . '/app/services/seo_request_guard.php';

    $query = [
        'page' => 'home',
        'preview' => 'visual',
        'view_as' => 'anonymous',
        'visual_notice' => 'anonymous_fallback',
    ];
    $unexpected = \Gallery\Services\seo_request_guard_unexpected_query_parameters(
        'home',
        $query,
    );
    if ($unexpected !== []) {
        throw new RuntimeException(
            'The exact anonymous fallback notice must be accepted only with both preview markers.',
        );
    }
    $markedDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'home',
        'GET',
        $query,
        true,
    );
    if (($markedDecision['action'] ?? '') !== 'allow') {
        throw new RuntimeException(
            'A valid visual fallback notice must not be canonicalized away.',
        );
    }

    $unsafeQuery = $query + ['unrelated' => 'discard'];
    $unsafeDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'home',
        'GET',
        $unsafeQuery,
        true,
    );
    if (
        ($unsafeDecision['action'] ?? '') !== 'redirect'
        || !is_string($unsafeDecision['location'] ?? null)
    ) {
        throw new RuntimeException(
            'Unrelated homepage parameters must retain the existing canonical redirect behavior.',
        );
    }
    $redirect = $unsafeDecision['location'];
    $parts = parse_url($redirect);
    $redirectQuery = [];
    parse_str((string) ($parts['query'] ?? ''), $redirectQuery);
    if (
        ($parts['path'] ?? '') !== '/gallery/'
        || ($redirectQuery['preview'] ?? '') !== 'visual'
        || ($redirectQuery['view_as'] ?? '') !== 'anonymous'
        || ($redirectQuery['visual_notice'] ?? '') !== 'anonymous_fallback'
        || isset($redirectQuery['unrelated'])
    ) {
        throw new RuntimeException(
            'A canonical homepage redirect must retain the exact fallback notice and preview context without unrelated keys.',
        );
    }

    $invalidNoticeQueries = [
        array_replace($query, [
            'unrelated' => 'discard',
            'visual_notice' => 'other',
        ]),
        array_replace($query, ['visual_notice' => 'other']),
        array_replace($query, ['view_as' => 'administrator']),
        array_replace($query, ['preview' => 'other']),
        array_replace($query, ['visual_notice' => ['anonymous_fallback']]),
    ];
    foreach ($invalidNoticeQueries as $invalidNoticeQuery) {
        $unexpected = \Gallery\Services\seo_request_guard_unexpected_query_parameters(
            'home',
            $invalidNoticeQuery,
        );
        if (!in_array('visual_notice', $unexpected, true)) {
            throw new RuntimeException(
                'Unknown, nonscalar, or mismatched fallback notice values must remain unexpected Home parameters.',
            );
        }
    }
    $invalidNoticeDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'home',
        'GET',
        array_replace($query, ['visual_notice' => 'other']),
        true,
    );
    if (
        ($invalidNoticeDecision['action'] ?? '') !== 'redirect'
        || !is_string($invalidNoticeDecision['location'] ?? null)
    ) {
        throw new RuntimeException(
            'An invalid fallback notice must use the existing canonical cleanup redirect.',
        );
    }
    $invalidNoticeParts = parse_url($invalidNoticeDecision['location']);
    $invalidNoticeRedirectQuery = [];
    parse_str(
        (string) (
            is_array($invalidNoticeParts)
                ? $invalidNoticeParts['query'] ?? ''
                : ''
        ),
        $invalidNoticeRedirectQuery,
    );
    if (isset($invalidNoticeRedirectQuery['visual_notice'])) {
        throw new RuntimeException(
            'Canonical Home cleanup must strip an invalid fallback notice.',
        );
    }

    $tagNextUrl = 'https://example.test/tags/aviation?tag_gallery_page=2';
    $tagParts = parse_url($tagNextUrl);
    $tagQuery = [];
    parse_str((string) ($tagParts['query'] ?? ''), $tagQuery);
    $tagPageDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'tag',
        'GET',
        $tagQuery,
        false,
        '',
        '',
        '',
        (string) ($tagParts['query'] ?? ''),
    );
    if (($tagPageDecision['action'] ?? '') !== 'allow') {
        throw new RuntimeException(
            'An anonymous request following a generated tag page link must pass the request guard.',
        );
    }
    $tagPageTwoCanonical = \Gallery\Services\seo_request_guard_public_canonical_url(
        'tag',
        null,
        ['slug' => 'sample-tag', 'tag_gallery_page' => '2'],
    );
    $tagPageOneCanonical = \Gallery\Services\seo_request_guard_public_canonical_url(
        'tag',
        null,
        ['slug' => 'sample-tag', 'tag_gallery_page' => '1'],
    );
    if (
        $tagPageTwoCanonical !== 'https://example.test/gallery/tag/sample-tag?tag_gallery_page=2'
        || $tagPageOneCanonical !== 'https://example.test/gallery/tag/sample-tag'
    ) {
        throw new RuntimeException(
            'Tag canonical URLs must preserve pages above one and omit the first-page key.',
        );
    }
    $tagHeadDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'tag',
        'HEAD',
        $tagQuery,
        false,
        '',
        '',
        '',
        (string) ($tagParts['query'] ?? ''),
    );
    if (($tagHeadDecision['action'] ?? '') !== 'allow') {
        throw new RuntimeException(
            'HEAD probes of a valid tag page must use the same allow policy as GET.',
        );
    }

    foreach ([
        ['tag_gallery_page' => ['2']],
        ['tag_gallery_page' => '0'],
        ['tag_gallery_page' => '01'],
        ['tag_gallery_page' => '+2'],
        ['tag_gallery_page' => '1000001'],
    ] as $invalidTagQuery) {
        $tagDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
            'tag',
            'GET',
            $invalidTagQuery,
            false,
        );
        if (($tagDecision['action'] ?? '') !== 'reject') {
            throw new RuntimeException(
                'Malformed, noncanonical, or out-of-range tag pages must fail closed.',
            );
        }
    }
    $invalidTagIncident = end(
        $GLOBALS['seo_request_guard_observed_incidents'],
    );
    if ($invalidTagIncident !== [
        'seo.request_guard_rejected',
        'invalid_tag_gallery_page',
        [],
        'info',
        'default',
    ]) {
        throw new RuntimeException(
            'Invalid tag pagination must use the bounded central security-observation contract.',
        );
    }
    $duplicateTagDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'tag',
        'GET',
        ['tag_gallery_page' => '2'],
        false,
        '',
        '',
        '',
        'tag_gallery_page=2&%74ag_gallery_page=3',
    );
    if (($duplicateTagDecision['action'] ?? '') !== 'reject') {
        throw new RuntimeException(
            'Repeated encoded tag page keys must be rejected before rendering.',
        );
    }
    $duplicateTagIncident = end(
        $GLOBALS['seo_request_guard_observed_incidents'],
    );
    if (($duplicateTagIncident[1] ?? '') !== 'duplicate_tag_gallery_page') {
        throw new RuntimeException(
            'Duplicate tag pagination must use its fixed bounded reason code.',
        );
    }
    $observedBeforeOptOut = count(
        $GLOBALS['seo_request_guard_observed_incidents'],
    );
    $GLOBALS['seo_request_guard_logging_fixture'] = false;
    \Gallery\Services\seo_request_guard_log_rejection(
        'tag',
        ['invalid_tag_gallery_page'],
    );
    $GLOBALS['seo_request_guard_logging_fixture'] = true;
    if (count($GLOBALS['seo_request_guard_observed_incidents']) !== $observedBeforeOptOut) {
        throw new RuntimeException(
            'The explicit request-guard logging opt-out must suppress incident observations.',
        );
    }
    if (!empty($GLOBALS['seo_request_guard_legacy_setting_writes'])) {
        throw new RuntimeException(
            'Expected request refusals must not update legacy app-setting counters.',
        );
    }
    $unrelatedRouteDecision = \Gallery\Services\seo_request_guard_enforcement_decision(
        'gallery',
        'GET',
        ['source_gallery_id' => '7'],
        false,
    );
    if (($unrelatedRouteDecision['action'] ?? '') !== 'reject') {
        throw new RuntimeException(
            'A Smart Gallery source filter must not become valid on a physical gallery route.',
        );
    }

    echo
        "SEO preview redirect context: accepted markers and subdirectory target passed.\n";
}
