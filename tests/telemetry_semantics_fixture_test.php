<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/telemetry_semantics_fixture_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Exercises corrected telemetry session semantics with deterministic event sequences.
 *
 * Responsibilities:
 *   - Prove session.started contributes zero page views
 *   - Prove observed sessions exist even when session.started transport is missing
 *   - Prove one-page sessions remain bounce-like under the current definition
 *   - Prove two-page sessions are not bounce-like
 *   - Prove photo view/time counters remain independent from page views
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - This fixture stubs only the persistence boundary. Production service logic
 *     still computes every upsert increment passed into the fake model.
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return one deterministic SQL timestamp for the telemetry fixture.
     *
     * @return string Fixed datetime stored by production telemetry logic.
     */
    function now_sql(): string
    {
        return '2026-09-19 08:00:00';
    }

    /** Return an empty request bucket because events supply their route.
     *
     * @param ?string $bucket Request-data bucket requested by the service.
     * @return array<never,never> No request metadata is needed by these events.
     */
    function request_data(?string $bucket = null): array
    {
        return [];
    }
}

namespace Gallery\Models {
    /**
     * Emulate the telemetry_sessions INSERT ... ON DUPLICATE KEY UPDATE contract.
     *
     * @param array<string,scalar|null> $params A production session delta keyed by column.
     * @return void Persist the initial row or apply the production counter increments.
     */
    function telemetry_fixture_upsert_session(array $params): void
    {
        $sessionHash = (string) $params['session_hash'];
        $rows = &$GLOBALS['telemetry_semantics_fixture_rows'];
        if (!isset($rows[$sessionHash])) {
            $rows[$sessionHash] = [
                'page_view_count' => (int) $params['page_view_count'],
                'photo_view_count' => (int) $params['photo_view_count'],
                'duration_seconds_capped' => (int) $params['duration_seconds_capped'],
                'bounced' => (int) $params['bounced'],
            ];
            return;
        }

        $rows[$sessionHash]['page_view_count'] += (int) $params['page_view_count'];
        $rows[$sessionHash]['photo_view_count'] += (int) $params['photo_view_count'];
        $rows[$sessionHash]['duration_seconds_capped'] += (int) $params['duration_seconds_capped'];
        $rows[$sessionHash]['bounced'] = $rows[$sessionHash]['page_view_count']
        <= 1
            ? 1
            : 0;
    }
}

namespace Gallery\Services {
    /** Return the fixture's configured visible-time cap.
     *
     * @return int Maximum photo-view duration in milliseconds.
     */
    function telemetry_max_photo_view_ms(): int
    {
        return 900_000;
    }

    /** Disable optional geography for the deterministic fixture.
     *
     * @param string $key Optional telemetry setting being checked.
     * @param string $default Default setting string supplied by the service.
     * @return false Geography stays disabled for every fixture setting.
     */
    function telemetry_setting_enabled(string $key, string $default = '0'): bool
    {
        return false;
    }
}

namespace {
    use function Gallery\Services\telemetry_session_delta;
    use function Gallery\Models\telemetry_fixture_upsert_session;

    /**
     * Throw when one corrected-semantics fixture assertion fails.
     *
     * @param bool $condition Whether the fixture assertion passed.
     * @param string $label Failure message identifying the violated assertion.
     * @return void
     */
    function telemetry_semantics_fixture_assert(
        bool $condition,
        string $label,
    ): void {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    $root = dirname(__DIR__);
    require_once $root . '/app/services/telemetry_privacy.php';
    require_once $root . '/app/services/telemetry.php';

    $GLOBALS['telemetry_semantics_fixture_rows'] = [];

    /** Apply one normalized fixture event through the real session-touch service. */
    $apply = static function (
        string $sessionHash,
        string $eventName,
        int $durationMs = 0,
    ): void {
        $imageId = in_array($eventName, ['public.photo.opened', 'public.photo.visible_time'], true)
            ? 101 : null;
        telemetry_fixture_upsert_session(telemetry_session_delta(
            $sessionHash,
            $eventName,
            '2026-07-01 10:00:00',
            $durationMs,
            [
                'route_name' => 'gallery',
                'gallery_id' => 77,
                'image_id' => $imageId,
                'referrer_category' => 'direct',
                'browser_family' => 'chrome',
                'browser_major_bucket' => null,
                'os_family' => 'windows',
                'device_type' => 'desktop',
                'viewport_class' => 'xxl',
                'locale_bucket' => 'en',
                'country_code' => null,
            ],
        ));
    };

    // Session A: one page view, one photo activation, five seconds visible time.
    $apply('session-a', 'public.session.started');
    $apply('session-a', 'public.gallery.viewed');
    $apply('session-a', 'public.photo.opened');
    $apply('session-a', 'public.photo.visible_time', 5000);

    // Session B: two explicit page views and therefore not a bounce.
    $apply('session-b', 'public.session.started');
    $apply('session-b', 'public.gallery.viewed');
    $apply('session-b', 'public.page.viewed');

    // Session C deliberately has no session.started transport event. Any observed
    // event with a valid session hash must still create the canonical session row.
    $apply('session-c', 'public.gallery.viewed');

    $rows = $GLOBALS['telemetry_semantics_fixture_rows'];
    $sessions = count($rows);
    $pageViews = array_sum(array_column($rows, 'page_view_count'));
    $photoViews = array_sum(array_column($rows, 'photo_view_count'));
    $photoSeconds = array_sum(array_column($rows, 'duration_seconds_capped'));
    $bounces = array_sum(array_column($rows, 'bounced'));

    telemetry_semantics_fixture_assert(
        $sessions === 3,
        'Canonical session reporting must retain a session observed without session.started.',
    );
    telemetry_semantics_fixture_assert(
        $pageViews === 4,
        'Fixture must produce exactly four explicit page views.',
    );
    telemetry_semantics_fixture_assert(
        $photoViews === 1,
        'Fixture must produce exactly one photo view.',
    );
    telemetry_semantics_fixture_assert(
        $photoSeconds === 5,
        'Fixture must accumulate five capped photo-visible seconds.',
    );
    telemetry_semantics_fixture_assert(
        $bounces === 2,
        'Only the one-page sessions A and C must remain bounce-like.',
    );
    telemetry_semantics_fixture_assert(
        $rows['session-a']['page_view_count'] === 1,
        'session.started plus one gallery view must count as one page view.',
    );
    telemetry_semantics_fixture_assert(
        $rows['session-b']['page_view_count'] === 2
            && $rows['session-b']['bounced'] === 0,
        'Two explicit page views must clear bounce state.',
    );
    telemetry_semantics_fixture_assert(
        $rows['session-c']['page_view_count'] === 1,
        'Missing session.started must not erase the observed page view or session.',
    );

    if (PHP_INT_SIZE >= 8) {
        $key = ['2026-09-19 08:00:00', 'page.load', 'gallery', 'gallery', 1, 0,
            'chrome', 'linux', 'desktop', 'lg', '', 'direct', 'unknown', 'unknown'];
        $secondImage = $key;
        $secondImage[5] = 2;
        $contributions = \Gallery\Services\telemetry_coalesce_browser_hourly_rows([
            [...$key, 1, 1, 1.23445, 1.23445, 1.23445, '2026-09-19 08:00:01'],
            [...$key, 1, 1, 1.23444, 1.23444, 1.23444, '2026-09-19 08:00:02'],
            [...$secondImage, 1, 1, 1.0, 1.0, 1.0, '2026-09-19 08:00:03'],
        ]);
        telemetry_semantics_fixture_assert(
            count($contributions) === 2
                && array_slice($contributions[0], 14) === [
                    2, 2, '2.4689', '1.2344', '1.2345', '2026-09-19 08:00:02',
                ]
                && array_slice($contributions[1], 0, 14) === $secondImage,
            'Coalescing must preserve per-sample decimal rounding, receipt time and distinct keys.',
        );
    }

    echo "telemetry_semantics_fixture_test: ok\n";
}
