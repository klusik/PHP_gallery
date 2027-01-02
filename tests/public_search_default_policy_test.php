<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/public_search_default_policy_test.php
 * Module Type: Regression Test
 * Purpose: Verify the default-on public search preference without overwriting stored choices.
 * Responsibilities:
 *   - Cover unset preferences, explicit enable and disable, and capability gating
 *   - Confirm that reading defaults never writes installation preferences
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return the search fixture's anonymous audience selection.
     * @return bool Whether the fixture is in anonymous preview.
     */
    function admin_anonymous_preview_active(): bool
    {
        return false;
    }

    /**
     * Build the isolated route URL.
     * @param string $page Route identifier.
     * @param array<string,string> $params Route-specific query values.
     * @return string Fixture route URL.
     */
    function url_for(string $page, array $params = []): string
    {
        return '/fixture/index.php?' . http_build_query(['page' => $page] + $params);
    }

    /**
     * Escape presentation data for the rendering fixture.
     * @param string $value Raw presentation text.
     * @return string HTML-escaped text.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

namespace Gallery\Services {
    $GLOBALS['public_search_default_store'] = [];
    $GLOBALS['public_search_default_writes'] = [];
    $GLOBALS['public_search_default_capability'] = true;

    /**
     * Read the fixture's explicit preference or the supplied installation fallback.
     * @param string $key Canonical preference identifier.
     * @param string $fallback Missing-value fallback.
     * @return string Explicit value or fallback.
     */
    function app_setting(string $key, string $fallback): string
    {
        return $GLOBALS['public_search_default_store'][$key] ?? $fallback;
    }

    /**
     * Record an explicit administrator preference in the isolated fixture.
     * @param string $key Canonical preference identifier.
     * @param string $value Persisted scalar preference.
     * @return void
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['public_search_default_store'][$key] = $value;
        $GLOBALS['public_search_default_writes'][] = $key;
    }

    /**
     * Return the fixture capability's effective availability.
     * @param string $key Canonical capability identifier.
     * @return bool Whether the feature may run.
     */
    function feature_capability_effective_enabled(string $key): bool
    {
        return $GLOBALS['public_search_default_capability'];
    }

    /**
     * Supply translated fixture text with characters requiring HTML escaping.
     * @param string $key Translation identifier.
     * @param string $fallback Default translation text.
     * @return string Translated fixture text.
     */
    function t(string $key, string $fallback): string
    {
        return $key === 'search.home_label' ? 'Galleries & photos' : $fallback;
    }

    require_once dirname(__DIR__) . '/app/services/public_search.php';
    require_once dirname(__DIR__) . '/app/services/public_search_progressive.php';
    require_once dirname(__DIR__) . '/app/services/public_search_diagnostics.php';
    require_once dirname(__DIR__) . '/app/controllers/public_search.php';
    require_once dirname(__DIR__) . '/app/views/public_search.php';

    /**
     * Verify a public search default or preference boundary.
     * @param bool $condition Expected outcome.
     * @param string $message Failure description.
     * @return void
     */
    function public_search_default_assert(
        bool $condition,
        string $message,
    ): void {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public_search_default_assert(
        public_home_search_enabled(),
        'An unset fresh or upgraded installation must default to visible search.',
    );
    public_search_default_assert(
        $GLOBALS['public_search_default_writes'] === [],
        'Resolving a default must not seed or overwrite preferences.',
    );
    set_public_home_search_enabled(false);
    $writes = $GLOBALS['public_search_default_writes'];
    public_search_default_assert(
        !public_home_search_enabled(),
        'An explicit saved OFF must override the default.',
    );
    public_search_default_assert(
        $GLOBALS['public_search_default_writes'] === $writes,
        'Reading saved OFF must not rewrite it.',
    );
    set_public_home_search_enabled(true);
    public_search_default_assert(
        public_home_search_enabled(),
        'An explicit saved ON must remain enabled.',
    );
    $GLOBALS['public_search_default_capability'] = false;
    public_search_default_assert(
        !public_home_search_enabled(),
        'An unavailable capability must still gate explicit ON.',
    );
    public_search_default_assert(
        $GLOBALS['public_search_default_store'][PUBLIC_HOME_SEARCH_SETTING]
            === '1',
        'Capability OFF must preserve the saved display preference.',
    );
    $disabledBar = \Gallery\Controllers\public_search_bar_view_model();
    $GLOBALS['public_search_default_capability'] = true;
    $homeBar = \Gallery\Controllers\public_search_bar_view_model();
    public_search_default_assert(
        $homeBar === [
            'enabled' => true,
            'search_url' => '/fixture/index.php?page=public_search',
            'search_id' => 'public-home-search-input',
            'context_id' => '',
            'gallery_id' => null,
            'aria_label' => 'Galleries & photos',
            'placeholder' => 'Search galleries, tags, photos...',
            'context_label' => 'Search only this gallery and its subgalleries',
            'clear_label' => 'Clear search',
            'loading_label' => 'Searching...',
            'empty_label' => 'No matches found.',
            'error_label' => 'Search is temporarily unavailable.',
            'min_length' => 2,
            'delay_ms' => 200,
            'media_delay_ms' => 100,
            'descriptive_delay_ms' => 300,
            'deep_delay_ms' => 550,
        ],
        'Home must prepare the complete bar model and retain its timing.',
    );
    public_search_default_assert(
        $disabledBar === array_replace($homeBar, ['enabled' => false]),
        'The disabled controller model must preserve its prepared fields.',
    );
    ob_start();
    \Gallery\Views\view_render_public_search_bar([]);
    \Gallery\Views\view_render_public_search_bar(['enabled' => false]);
    \Gallery\Views\view_render_public_search_bar($disabledBar);
    public_search_default_assert(
        ob_get_clean() === '',
        'Absent and disabled models must emit no controls.',
    );

    $galleryBar = \Gallery\Controllers\public_search_bar_view_model(['id' => 42]);
    public_search_default_assert(
        $galleryBar === array_replace($homeBar, [
            'search_id' => 'public-gallery-search-input-42',
            'context_id' => 'public-gallery-search-context-42',
            'gallery_id' => 42,
            'aria_label' => 'Search this gallery and all galleries',
            'placeholder' => 'Search this gallery, subgalleries, tags, photos...',
        ]),
        'Gallery context must only affect the scoped bar fields.',
    );
    foreach ([$homeBar, $galleryBar] as $bar) {
        ob_start();
        \Gallery\Views\view_render_public_search_bar($bar);
        $markup = (string) ob_get_clean();
        foreach ([
            'data-search-url="/fixture/index.php?page=public_search"',
            'data-min-length="2"',
            'data-delay-ms="200"',
            'data-media-delay-ms="100"',
            'data-descriptive-delay-ms="300"',
            'data-deep-delay-ms="550"',
            'aria-busy="false"',
            'aria-label="' . \Gallery\Core\e($bar['aria_label']) . '"',
            'for="' . $bar['search_id'] . '"',
            'role="region"',
        ] as $attribute) {
            public_search_default_assert(
                str_contains($markup, $attribute),
                'Search bar must preserve the rendered attribute ' . $attribute,
            );
        }
        public_search_default_assert(
            str_contains($markup, 'data-gallery-id="42"') === ($bar['gallery_id'] !== null)
                && str_contains($markup, 'checked data-public-home-search-context') === ($bar['context_id'] !== ''),
            'Only the gallery bar must expose the checked branch control.',
        );
    }

    foreach (array_keys(array_diff_key($homeBar, ['enabled' => true])) as $field) {
        $incompleteBar = $homeBar;
        unset($incompleteBar[$field]);
        $incompleteRejected = false;
        ob_start();
        try {
            \Gallery\Views\view_render_public_search_bar($incompleteBar);
        } catch (\InvalidArgumentException $exception) {
            $incompleteRejected = $exception->getMessage() === 'Incomplete enabled public search bar.';
        }
        public_search_default_assert(
            ob_get_clean() === '' && $incompleteRejected,
            'An enabled bar must reject a missing ' . $field . ' before rendering.',
        );
    }

    $_GET = ['q' => ' a ', 'phase' => 'unsupported', 'context_only' => '1', 'gallery_id' => '42'];
    ob_start();
    \Gallery\Controllers\cms_public_search();
    public_search_default_assert(
        ob_get_clean() === '{"ok":true,"query":"a","results":[]}',
        'A normalized short query must return before invalid phase and context work.',
    );

    public_search_default_assert(
        public_search_results(' a ') === [] && public_search_results('"a"') === [],
        'Compatibility search must skip short input before and after parsing.',
    );
    foreach (['primary', 'media', 'descriptive', 'deep'] as $phase) {
        public_search_default_assert(
            public_search_phase_results($phase, ' a ') === []
                && public_search_phase_results($phase, '"a"') === [],
            'Every phase must skip short input before and after parsing.',
        );
    }
    foreach ([
        'primary' => public_search_primary_gallery_candidates(' a ', 8),
        'media' => public_search_media_image_candidates(' a ', 8),
        'descriptive' => public_search_descriptive_gallery_candidates(' a ', 8),
        'deep' => public_search_deep_results(' a ', 8),
    ] as $phase => $items) {
        public_search_default_assert(
            $items === [],
            'Direct candidate discovery must skip short input for ' . $phase,
        );
    }
    public_search_default_assert(
        public_search_results(' a ') === []
            && public_search_phase_results('primary', '"a"') === []
            && public_search_hydrate_primary_gallery_candidates([]) === []
            && public_search_hydrate_media_image_candidates([]) === []
            && public_search_hydrate_deep_candidates([]) === [],
        'Lazy content language lookup must retain short and empty-result early returns.',
    );
    $invalidPhaseRejected = false;
    try {
        public_search_phase_results('invalid', 'fixture');
    } catch (\InvalidArgumentException $exception) {
        $invalidPhaseRejected = $exception->getMessage() === 'Unsupported public search phase.';
    }
    public_search_default_assert($invalidPhaseRejected, 'Unsupported phases must reject before language lookup.');
    $diagnosticsRejected = false;
    try {
        public_search_diagnostics_run(' a ');
    } catch (\InvalidArgumentException $exception) {
        $diagnosticsRejected = $exception->getMessage()
            === 'Search diagnostics require at least two query characters.';
    }
    public_search_default_assert($diagnosticsRejected, 'Diagnostics must refuse short input before profiling.');
    echo "Public search default policy tests passed.\n";
}
