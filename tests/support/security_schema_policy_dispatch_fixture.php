<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/support/security_schema_policy_dispatch_fixture.php
 * Module Type: Test Support Fixture
 *
 * Purpose:
 *   Exercises the real public dispatcher for Phase 9 access and visibility schema policy.
 *
 * Responsibilities:
 *   - Simulate complete, partial, and operationally unknown security schema states
 *   - Prove protected gallery, media, thumbnail, metadata, and download handlers fail before output
 *   - Capture bounded 503 logging without using a database or web server
 *   - Keep simulated secrets and SQL text confined to inspection exceptions
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - This support file is invoked by tests/gallery_access_schema_policy_test.php.
 *   - Keep comments and docstrings intact when modifying this file.
 *
 * Last Updated:
 *   2026-08-12
 */

declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return no authenticated user for the public security-policy fixture.
     *
     * @return ?array Always null.
     */
    function current_user(): ?array
    {
        return null;
    }

    /**
     * Model the dispatcher without a delegated PHP session.
     *
     * This narrowly scoped fixture bypasses only the unused support-principal
     * input; the real public schema authorization guard still executes.
     *
     * @return ?array Null because the fixture has no delegated Admin principal.
     */
    function admin_support_assert_session(): ?array
    {
        return null;
    }
}

namespace Gallery\Services {
    /**
     * Keep crawler-header policy inert for this dispatcher fixture.
     *
     * @param string $page Route identifier.
     * @return ?string No robots directive for fixture routes.
     */
    function seo_request_guard_route_robots_header_value(string $page): ?string
    {
        return null;
    }

    /**
     * Return deterministic translated wording for the dispatcher fixture.
     *
     * @param string $key Translation key.
     * @param string|int|float|bool|null|array<string,scalar> $fallback Fallback wording or replacement values keyed by placeholder.
     * @param array<string,scalar> $replacements Placeholder values keyed by name.
     * @return string Resolved fixture text.
     */
    function t(
        string $key,
        mixed $fallback = '',
        array $replacements = [],
    ): string {
        if (is_array($fallback)) {
            $replacements = $fallback;
            $fallback = $key;
        }
        $text = '[translated] ' . (string) $fallback;
        foreach ($replacements as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }

    /**
     * Return a deterministic request identifier for 503 correlation checks.
     *
     * @return string Request identifier.
     */
    function telemetry_request_id(): string
    {
        return 'request-phase9-503';
    }

    /**
     * Capture one bounded operational log event in memory.
     *
     * @param string $level Event level.
     * @param string $eventKey Stable event key.
     * @param string $message Safe event message.
     * @param array<string,scalar|null|array<string,scalar|null>> $context Structured bounded context fields.
     * @param array<string,scalar|null> $options Event classification and correlation options.
     * @return void Append the event fields to fixture log state.
     */
    function admin_log_event(
        string $level,
        string $eventKey,
        string $message,
        array $context = [],
        array $options = [],
    ): void {
        $GLOBALS['security_schema_fixture_logs'][] = compact(
            'level',
            'eventKey',
            'message',
            'context',
            'options',
        );
    }

    /**
     * Keep every fixture route enabled so dispatcher policy runs.
     *
     * @param string $page Route identifier.
     * @return bool Always true.
     */
    function feature_flag_route_enabled(string $page): bool
    {
        return true;
    }

    /**
     * Record an unexpected disabled-route decision request.
     *
     * @param string $page Route identifier.
     * @param bool $wantsJson Whether JSON was requested.
     * @param bool $isAdmin Whether the current principal is Admin.
     * @return array<string,mixed> Disabled-route decision.
     */
    function feature_flag_disabled_route_decision(
        string $page,
        bool $wantsJson,
        bool $isAdmin,
    ): array {
        $GLOBALS['security_schema_fixture_disabled_route'] = $page;
        return [
            'status' => 404,
            'representation' => $wantsJson ? 'json' : 'html',
            'headers' => [],
            'payload' => ['ok' => false],
            'title' => 'Not found',
            'message' => 'Not found',
            'admin' => false,
        ];
    }
}

namespace Gallery\Controllers {
    /**
     * Record that one protected fixture handler was reached.
     *
     * @param string $route Route identifier.
     * @return void Mark the protected handler reached and emit its sentinel body.
     */
    function security_schema_fixture_handler(string $route): void
    {
        $GLOBALS['security_schema_fixture_handler_reached'] = true;
        echo 'protected-handler-output:' . $route;
    }

    /** Handle the public gallery fixture route.
     *
     * @return void Record that dispatch reached the gallery sentinel.
     */
    function cms_gallery(): void
    {
        security_schema_fixture_handler('gallery');
    }

    /** Handle the protected public-media fixture route.
     *
     * @return void Record that dispatch reached the media sentinel.
     */
    function cms_public_media(): void
    {
        security_schema_fixture_handler('public_media');
    }

    /** Handle the protected public-thumbnail fixture route.
     *
     * @return void Record that dispatch reached the thumbnail sentinel.
     */
    function cms_public_thumb(): void
    {
        security_schema_fixture_handler('public_thumb');
    }

    /** Handle the lazy lightbox metadata fixture route.
     *
     * @return void Record that dispatch reached the lightbox sentinel.
     */
    function cms_gallery_lightbox_data(): void
    {
        security_schema_fixture_handler('gallery_lightbox_data');
    }

    /** Handle the protected gallery-download fixture route.
     *
     * @return void Record that dispatch reached the download sentinel.
     */
    function cms_download_gallery(): void
    {
        security_schema_fixture_handler('download_gallery');
    }
}

namespace {
    $projectRoot = dirname(__DIR__, 2);
    require_once $projectRoot . '/app/services/schema_inspection.php';
    require_once $projectRoot . '/app/services/gallery_access.php';
    require_once $projectRoot . '/app/views/http.php';
    require_once $projectRoot . '/app/controllers/http_helpers.php';
    require_once $projectRoot . '/app/helpers_request.php';
    require_once $projectRoot . '/app/bootstrap/dispatch.php';
    require_once __DIR__ . '/dispatch_kernel.php';

    use function Gallery\Core\cms_dispatch_page;
    use function Gallery\Services\schema_inspection_set_query_executor_for_tests
    ;

    $state = (string) ($argv[1] ?? 'unknown_access');
    $route = (string) ($argv[2] ?? 'gallery');

    if (!in_array(
        $state,
        ['available', 'partial_access', 'unknown_access', 'unknown_visibility'],
        true,
    )) {
        fwrite(STDERR, "Invalid fixture schema state.\n");
        exit(2);
    }
    if (!in_array(
        $route,
        [
            'gallery',
            'public_media',
            'public_thumb',
            'gallery_lightbox_data',
            'download_gallery',
        ],
        true,
    )) {
        fwrite(STDERR, "Invalid fixture route.\n");
        exit(2);
    }

    $GLOBALS['security_schema_fixture_handler_reached'] = false;
    $GLOBALS['security_schema_fixture_logs'] = [];

    schema_inspection_set_query_executor_for_tests(static function (
        string $objectType,
        string $table,
        string $object,
        string $token = '',
    ) use ($state): bool {
        if (
            $state === 'partial_access'
            && $objectType === 'column'
            && $table === 'galleries'
            && $object === 'access_token_expires_at'
        ) {
            return false;
        }
        if (
            $state === 'unknown_access'
            && $objectType === 'column'
            && $table === 'galleries'
            && $object === 'access_mode'
        ) {
            throw new \RuntimeException(
                'fixture-secret password=phase9 SELECT access_mode FROM galleries',
            );
        }
        if (
            $state === 'unknown_visibility'
            && $objectType === 'column_definition_contains'
            && $table === 'galleries'
            && $object === 'visibility'
            && $token === 'unpublished'
        ) {
            throw new \RuntimeException(
                'fixture-secret dsn=mysql:private visibility enum inspection failed',
            );
        }
        return true;
    });

    http_response_code(200);
    ob_start();
    cms_dispatch_page($route, \Gallery\Tests\dispatch_fixture_kernel());
    $body = (string) ob_get_clean();

    $result = [
        'state' => $state,
        'route' => $route,
        'status' => http_response_code(),
        'body' => $body,
        'handler_reached' =>
            (bool) $GLOBALS['security_schema_fixture_handler_reached'],
        'log' => $GLOBALS['security_schema_fixture_logs'][0] ?? [],
    ];

    schema_inspection_set_query_executor_for_tests(null);
    echo json_encode(
        $result,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );
}
