<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/viewer_feature_wrapper_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Protects the global Admin feature wrapper around the complete viewer-account subsystem.
 *
 * Responsibilities:
 *   - Verify viewer accounts are disabled by default at the global feature layer
 *   - Verify the complete capability registry and thumbnail-batch storage semantics
 *   - Verify the existing viewer mode remains a subordinate gate after the wrapper is enabled
 *   - Verify every current viewer route and Admin viewer-management entry belongs to the wrapper
 *   - Verify hidden Admin navigation and maintained translations are wired to the registered feature
 *   - Audit existing feature-menu and route-map references against the canonical feature registry
 *
 * Author:
 *   Rudolf Klusal
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return mutable viewer configuration for the focused wrapper test.
     *
     * @return array<string,mixed> Viewer-account configuration fixture.
     */
    function cms_config(): array
    {
        return $GLOBALS['viewer_feature_wrapper_config'] ?? [];
    }

    /**
     * Database stub required only for symbol binding in the included viewer service.
     *
     * @return never Always throws when the fixture attempts database access.
     */
    function db(): never
    {
        throw new \RuntimeException(
            'Database access is not expected in viewer_feature_wrapper_test.php.',
        );
    }

    /** Deterministic SQL timestamp stub required only for symbol binding.
     *
     * @return string Fixed SQL datetime used for deterministic service behavior.
     */
    function now_sql(): string
    {
        return '2026-08-19 16:00:00';
    }
}

namespace Gallery\Services {
    /**
     * Minimal translation stub for registry definitions.
     *
     * @param string $key Translation lookup key.
     * @param string|array<string,string|int|float|bool|null>|null $fallback
     *   Text fallback or placeholder values keyed by name.
     * @param array<string,string|int|float|bool|null> $parameters
     *   Placeholder values keyed by name.
     * @return string Fallback text with placeholders replaced, or the lookup key.
     */
    function t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        $text = is_string($fallback) ? $fallback : $key;
        foreach ($parameters as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /**
     * Return one in-memory app setting for the focused feature test.
     *
     * @param string $key Setting name to read.
     * @param string|null $default Value returned when the setting is absent.
     * @return string|null Stored setting value or the supplied default.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return array_key_exists(
            $key,
            $GLOBALS['viewer_feature_wrapper_settings'] ?? [],
        )
            ? (string) $GLOBALS['viewer_feature_wrapper_settings'][$key]
            : $default;
    }

    /** Persist one in-memory app setting for the focused feature test.
     *
     * @param string $key Setting identifier to update.
     * @param string $value Stored setting value.
     * @return void Subsequent fixture reads observe the new value.
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['viewer_feature_wrapper_settings'][$key] = $value;
    }
}

namespace {
    require_once __DIR__ . '/support/php_source.php';
    use function Gallery\Services\feature_flag_default_enabled;
    use function Gallery\Services\feature_flag_definitions;
    use function Gallery\Services\feature_flag_enabled;
    use function Gallery\Services\feature_flag_exists;
    use function Gallery\Services\feature_flag_for_route;
    use function Gallery\Services\feature_flag_route_map;
    use function Gallery\Services\feature_capability_source_setting_key;
    use function Gallery\Services\set_feature_flag_enabled;
    use function Gallery\Services\viewer_accounts_enabled;
    use function Gallery\Services\viewer_registration_mode;

    /** Throw when one global viewer-wrapper expectation fails.
     *
     * @param bool $condition Whether the checked wrapper contract holds.
     * @param string $label Failure context shown when the condition is false.
     * @return void Returns normally when the expectation holds.
     */
    function viewer_feature_wrapper_assert(bool $condition, string $label): void
    {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    $root = dirname(__DIR__);
    require_once $root . '/tests/support/module_source.php';
    require_once $root . '/app/services/feature_flags.php';
    require_once $root . '/app/services/viewer_accounts.php';

    $GLOBALS['viewer_feature_wrapper_settings'] = [];
    $GLOBALS['viewer_feature_wrapper_config'] = [
        'viewer_accounts' => [
            'enabled' => true,
            'registration_mode' => 'invite_only',
        ],
    ];

    viewer_feature_wrapper_assert(
        feature_flag_exists('viewer_accounts'),
        'Viewer accounts must be registered on Admin > Features.',
    );
    viewer_feature_wrapper_assert(
        !feature_flag_default_enabled('viewer_accounts'),
        'The viewer-account master feature must default to disabled.',
    );
    viewer_feature_wrapper_assert(
        !feature_flag_enabled('viewer_accounts'),
        'Missing persisted master state must keep viewer accounts disabled.',
    );
    viewer_feature_wrapper_assert(
        !viewer_accounts_enabled(),
        'An enabled historical viewer mode must not bypass the disabled master wrapper.',
    );
    viewer_feature_wrapper_assert(
        viewer_registration_mode() === 'disabled',
        'The master wrapper must force effective viewer registration mode to disabled.',
    );

    $establishedFeatures = [
        'public_search',
        'lightbox_modes',
        'picture_manager',
        'image_voting',
        'picture_game',
        'downloads',
        'gallery_maps',
        'flight_maps',
        'navigation_data',
        'simbrief',
        'openai_text_assist',
        'ai_image_metadata',
        'upload_api',
        'mobile_webdav',
        'gallery_migration',
        'media_renamer',
        'telemetry',
    ];
    foreach ($establishedFeatures as $feature) {
        viewer_feature_wrapper_assert(
            feature_flag_default_enabled($feature),
            'Existing feature default changed unexpectedly: ' . $feature,
        );
        viewer_feature_wrapper_assert(
            feature_flag_enabled($feature),
            'Existing feature must retain enabled-by-default compatibility: '
                . $feature,
        );
    }

    set_feature_flag_enabled('viewer_accounts', true);
    viewer_feature_wrapper_assert(
        feature_flag_enabled('viewer_accounts'),
        'Admin feature setting must enable the master wrapper.',
    );
    viewer_feature_wrapper_assert(
        viewer_accounts_enabled(),
        'Master wrapper plus historical invite-only mode must enable viewer authentication.',
    );
    viewer_feature_wrapper_assert(
        viewer_registration_mode() === 'invite_only',
        'Enabled wrapper must reveal the existing subordinate invite-only mode.',
    );

    set_feature_flag_enabled('viewer_accounts', false);
    viewer_feature_wrapper_assert(
        !viewer_accounts_enabled(),
        'Disabling the wrapper must immediately fail viewer authority closed.',
    );
    viewer_feature_wrapper_assert(
        viewer_registration_mode() === 'disabled',
        'Disabling the wrapper must hide subordinate registration mode.',
    );

    $definitions = feature_flag_definitions();
    $expectedFeatureKeys = [
        'cooperative_galleries',
        'public_search',
        'lightbox_modes',
        'picture_manager',
        'inline_administration',
        'image_voting',
        'picture_game',
        'smart_galleries',
        'gallery_pdf_documents',
        'gallery_music',
        'thumbnail_batch',
        'downloads',
        'thumbnail_warmup',
        'multilingual_content',
        'public_tag_browsing',
        'viewer_accounts',
        'gallery_maps',
        'flight_maps',
        'navigation_data',
        'simbrief',
        'openai_text_assist',
        'ai_image_metadata',
        'upload_api',
        'mobile_webdav',
        'gallery_migration',
        'gallery_trash',
        'duplicate_photo_detector',
        'metadata_organizer',
        'exif_gallery_date_suggestions',
        'complete_gallery_report',
        'development_diagnostics',
        'remote_favicon_discovery',
        'release_email_notifications',
        'built_in_update_installer',
        'advanced_database_maintenance',
        'media_renamer',
        'telemetry',
        'automatic_cache_cleanup',
        'admin_test_runs',
    ];
    $thumbnailBatch = $definitions['thumbnail_batch'] ?? [];
    viewer_feature_wrapper_assert(
        // The explicit identity vector now contains 39 capabilities, including
        // administrator release mail; retain the exact completeness assertion.
        count($definitions) === 39
            && array_keys($definitions) === $expectedFeatureKeys
            && isset(
                $definitions['automatic_cache_cleanup'],
                $definitions['gallery_pdf_documents'],
                $definitions['gallery_music'],
                $definitions['thumbnail_batch'],
            )
            && ($thumbnailBatch['group'] ?? null) === 'admin_tools'
            && ($thumbnailBatch['default_enabled'] ?? null) === true
            && ($thumbnailBatch['fresh_default_enabled'] ?? null) === true
            && ($thumbnailBatch['routes'] ?? null) === []
            && ($thumbnailBatch['dependencies'] ?? null) === []
            && ($thumbnailBatch['data_disable_policy'] ?? null) === 'preserve'
            && ($thumbnailBatch['behavior_tags'] ?? null) === [
                'admin-only',
                'privacy',
            ]
            && feature_flag_default_enabled('thumbnail_batch')
            && ($thumbnailBatch['source'] ?? null) === [
                'type' => 'domain_adapter',
                'adapter' => 'thumbnail_batch',
            ]
            && feature_capability_source_setting_key(
                'thumbnail_batch',
                $thumbnailBatch,
            ) === 'feature_flag.thumbnail_batch.enabled',
        'Feature registry must include all 39 canonical capabilities and preserve thumbnail-batch Admin ownership.',
    );
    viewer_feature_wrapper_assert(
        !feature_flag_default_enabled('admin_test_runs'),
        'Admin test-run diagnostics must remain disabled by default.',
    );

    $routeMap = feature_flag_route_map();
    foreach ($routeMap as $route => $feature) {
        viewer_feature_wrapper_assert(
            feature_flag_exists($feature),
            'Feature route references an unregistered switch: '
                . $route
                . ' -> '
                . $feature,
        );
    }
    viewer_feature_wrapper_assert(
        feature_flag_for_route('admin_viewer_invitations')
            === 'viewer_accounts',
        'Admin viewer management route must be owned by the master wrapper.',
    );

    $dispatch = (string) file_get_contents($root
        . '/app/bootstrap/dispatch.php');
    preg_match_all(
        "/'(viewer_[a-z0-9_]+)'\\s*=>/",
        $dispatch,
        $viewerRouteMatches,
    );
    $viewerRoutes = array_values(array_unique($viewerRouteMatches[1] ?? []));
    viewer_feature_wrapper_assert(
        count($viewerRoutes) >= 20,
        'Expected the complete current viewer route family to be discoverable in the dispatcher.',
    );
    foreach ($viewerRoutes as $route) {
        viewer_feature_wrapper_assert(
            feature_flag_for_route($route) === 'viewer_accounts',
            'Viewer route escaped the master wrapper: ' . $route,
        );
    }

    $adminChrome = (string) file_get_contents($root
        . '/app/views/admin_chrome.php');
    viewer_feature_wrapper_assert(
        php_source_contains($adminChrome, "'page' => 'admin_viewer_invitations'")
            && php_source_contains($adminChrome, "'feature' => 'viewer_accounts'"),
        'Admin Viewer accounts navigation must be hidden by the master feature switch.',
    );
    preg_match_all(
        "/'feature'\\s*=>\\s*'([a-z0-9_]+)'/",
        $adminChrome,
        $menuFeatureMatches,
    );
    foreach (array_unique($menuFeatureMatches[1] ?? []) as $feature) {
        viewer_feature_wrapper_assert(
            feature_flag_exists($feature),
            'Admin menu references an unregistered feature switch: ' . $feature,
        );
    }

    $publicLayout = (string) file_get_contents($root . '/app/views/layout.php');
    $sharedLayoutController = (string) file_get_contents($root
        . '/app/controllers/shared_layout.php');
    viewer_feature_wrapper_assert(
        php_source_contains(
            $sharedLayoutController,
            "\$viewerAccounts = \$bodyClass === 'public-page' && viewer_accounts_enabled();",
        )
            && php_source_contains(
                $publicLayout,
                "if (\$bodyClass === 'public-page' && !empty(\$model['viewer_accounts_enabled']))",
            ),
        'Public Viewer Login/Account navigation must remain behind the effective viewer-account gate.',
    );

    $featureService = module_source($root . '/app/services/feature_flags.php');
    $dispatchSource = (string) file_get_contents($root
        . '/app/bootstrap/dispatch.php');
    viewer_feature_wrapper_assert(
        ($definitions['viewer_accounts']['route_prefixes'] ?? []) === [
            'viewer_',
        ],
        'The canonical capability registry must own the complete viewer_* route family.',
    );
    viewer_feature_wrapper_assert(
        php_source_contains($featureService, 'if (!$isAdmin)')
            && php_source_contains($featureService, "'status' => 404")
            && php_source_contains($featureService, "'error' => 'not_found'")
            && php_source_contains(
                $dispatchSource,
                'http_response_code((int) ($decision[\'status\'] ?? 404));',
            ),
        'Disabled public viewer routes must look unavailable rather than advertise the hidden subsystem.',
    );

    $servicesLoader = (string) file_get_contents($root . '/app/services.php');
    $featureLoaderPosition = strpos(
        $servicesLoader,
        "'/services/feature_flags.php'",
    );
    $viewerLoaderPosition = strpos(
        $servicesLoader,
        "'/services/viewer_accounts.php'",
    );
    viewer_feature_wrapper_assert(
        is_int($featureLoaderPosition)
            && is_int($viewerLoaderPosition)
            && $featureLoaderPosition < $viewerLoaderPosition,
        'Production service loading must establish the master feature service before viewer_accounts.php.',
    );

    foreach (['en', 'cs', 'de', 'sv'] as $language) {
        $catalog = json_decode(
            (string) file_get_contents(
                $root . '/app/lang/' . $language . '.json',
            ),
            true,
        );
        viewer_feature_wrapper_assert(
            is_array($catalog),
            'Translation catalog failed to decode: ' . $language,
        );
        foreach ([
            'admin.features.group.accounts',
            'admin.features.group.accounts_help',
            'admin.features.viewer_accounts.label',
            'admin.features.viewer_accounts.description',
        ] as $key) {
            viewer_feature_wrapper_assert(
                isset($catalog[$key])
                    && is_string($catalog[$key])
                    && $catalog[$key] !== '',
                'Missing master viewer feature translation '
                    . $key
                    . ' in '
                    . $language
                    . '.',
            );
        }
    }

    echo "Viewer master feature-wrapper tests passed.\n";
}
