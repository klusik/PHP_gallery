<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/site_maintenance_diagnostics_contract_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects bounded Stage 10 site-maintenance failure diagnostics and cleanup isolation.
 *
 * Responsibilities:
 *   - Verify successful and failed optional cleanup operations return stable diagnostics
 *   - Verify cleanup exceptions do not escape into the surrounding maintenance cycle
 *   - Verify persisted/logged failure metadata excludes raw exception messages
 *   - Verify authenticated Admin status exposes separate last-success and last-failure records
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return deterministic SQL time for the isolated maintenance fixture.
     *
     * @return string Fixed MySQL DATETIME value used in diagnostic tests.
     */
    function now_sql(): string
    {
        return '2026-09-19 10:00:00';
    }

    /** Return empty request data for the isolated maintenance fixture.
     *
     * @param string|null $bucket Request-data source bucket requested by the service.
     * @return array{} No request values are configured in this diagnostics fixture.
     */
    function request_data(?string $bucket = null): array
    {
        return [];
    }
}

namespace Gallery\Models {
    /**
     * Supply a missing-gallery image followed by a slice with no valid image identity.
     *
     * @param int $cursorImageId Last image identity examined.
     * @param int $limit Maximum rows requested by maintenance.
     * @return list<array{id:int,gallery_id:int}> One synthetic row per slice.
     */
    function site_maintenance_model_source_images_after_id(int $cursorImageId, int $limit): array
    {
        return [['id' => $cursorImageId === 0 ? 1 : 0, 'gallery_id' => 0]];
    }
}

namespace Gallery\Services {
    /** Read one isolated maintenance fixture setting.
     *
     * @param string $key Setting identifier requested by the maintenance service.
     * @param string|null $default Fallback used when the setting is absent.
     * @return string|null Stored fixture value, or the supplied fallback.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return $GLOBALS['site_maintenance_test_settings'][$key] ?? $default;
    }

    /** Persist one isolated maintenance fixture setting.
     *
     * @param string $key Setting identifier to update.
     * @param string $value New serialized value.
     * @return void Store the value in fixture state.
     */
    function set_app_setting(string $key, string $value): void
    {
        $GLOBALS['site_maintenance_test_settings'][$key] = $value;
        if ($key === SITE_MAINTENANCE_STATE_SETTING) {
            $GLOBALS['site_maintenance_test_checkpoints'][] = json_decode($value, true);
        }
    }

    /** Delete isolated maintenance fixture settings.
     *
     * @param list<string> $keys Setting identifiers to remove from fixture state.
     * @return void Unset each supplied key.
     */
    function delete_app_settings(array $keys): void
    {
        foreach ($keys as $key) {
            unset($GLOBALS['site_maintenance_test_settings'][(string) $key]);
        }
    }

    /**
     * Capture one maintenance log event without external persistence.
     *
     * @param string $level Event severity.
     * @param string $eventKey Stable event identifier.
     * @param string $message Safe event summary.
     * @param array<string,scalar|null|array<string,scalar|null>> $context Structured maintenance event fields.
     * @param array<string,scalar|null> $options Event classification and correlation options.
     * @return void Append the event fields to the fixture log collection.
     */
    function admin_log_event(
        string $level,
        string $eventKey,
        string $message,
        array $context = [],
        array $options = [],
    ): void {
        $GLOBALS['site_maintenance_test_logs'][] = compact(
            'level',
            'eventKey',
            'message',
            'context',
            'options',
        );
    }
}

namespace {
    use function Gallery\Services\site_maintenance_last_failure;
    use function Gallery\Services\site_maintenance_run_cleanup_operation;

    /**
     * Throw when one maintenance diagnostic contract fails.
     *
     * @param bool $condition Whether the expected diagnostic contract holds.
     * @param string $label Failure description.
     * @return void Throw when the condition is false.
     */
    function site_maintenance_diagnostics_assert(
        bool $condition,
        string $label,
    ): void {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    $root = dirname(__DIR__);
    $GLOBALS['site_maintenance_test_settings'] = [];
    $GLOBALS['site_maintenance_test_logs'] = [];
    $GLOBALS['site_maintenance_test_checkpoints'] = [];
    require_once $root . '/app/services/site_maintenance.php';

    $state = ['cycle_date' => 'manual-2026-09-19-100000', 'source' => 'admin'];
    $success = site_maintenance_run_cleanup_operation(
        'fixture_success',
        static fn(): array => ['deleted' => 2],
        $state,
    );
    site_maintenance_diagnostics_assert(
        $success['ok'] === true && ($success['value']['deleted'] ?? 0) === 2,
        'Successful cleanup must return its existing result value.',
    );
    site_maintenance_diagnostics_assert(
        ($success['diagnostic']['status'] ?? '') === 'completed'
            && ($success['diagnostic']['operation'] ?? '')
                === 'fixture_success',
        'Successful cleanup must expose stable operation/result diagnostics.',
    );

    $failure = site_maintenance_run_cleanup_operation(
        'fixture_failure',
        static function (): never {
            throw new RuntimeException(
                'private path /secret/example and SQL SELECT * FROM users',
            );
        },
        $state,
    );
    site_maintenance_diagnostics_assert(
        $failure['ok'] === false,
        'Optional cleanup failure must be isolated rather than thrown to the whole cycle.',
    );
    site_maintenance_diagnostics_assert(
        ($failure['diagnostic']['error_code'] ?? '') === 'cleanup_exception',
        'Failed cleanup must expose a stable safe error code.',
    );
    site_maintenance_diagnostics_assert(
        ($failure['diagnostic']['exception_class'] ?? '')
            === RuntimeException::class,
        'Failed cleanup may expose only the bounded exception class, not the message.',
    );

    $serialized = json_encode(
        [
            $failure,
            $GLOBALS['site_maintenance_test_settings'],
            $GLOBALS['site_maintenance_test_logs'],
        ],
        JSON_UNESCAPED_SLASHES,
    );
    site_maintenance_diagnostics_assert(
        is_string($serialized)
            && !str_contains($serialized, '/secret/example')
            && !str_contains($serialized, 'SELECT * FROM users'),
        'Exception messages containing paths or SQL must not be persisted or logged.',
    );

    $lastFailure = site_maintenance_last_failure();
    site_maintenance_diagnostics_assert(
        ($lastFailure['operation'] ?? '') === 'fixture_failure'
            && ($lastFailure['error_code'] ?? '') === 'cleanup_exception',
        'Most recent isolated cleanup failure must be persisted for authenticated Admin diagnostics.',
    );

    $serviceSource = (string) file_get_contents($root
        . '/app/services/site_maintenance.php');
    $viewSource = (string) file_get_contents($root
        . '/app/views/admin_dashboard_sections.php');
    site_maintenance_diagnostics_assert(
        str_contains(
            $serviceSource,
            "'last_success' => site_maintenance_last_success()",
        )
            && str_contains(
                $serviceSource,
                "'last_failure' => site_maintenance_last_failure()",
            )
            && str_contains(
                $viewSource,
                'admin.site_maintenance.last_success_summary',
            )
            && str_contains(
                $viewSource,
                'admin.site_maintenance.last_failure_summary',
            ),
        'Authenticated Admin diagnostics must surface distinct most-recent success and failure outcomes.',
    );

    site_maintenance_diagnostics_assert(
        str_contains($serviceSource, 'SITE_MAINTENANCE_SUMMARY_INTERVAL_SECONDS')
            && str_contains($serviceSource, "'last_progress_summary_at'")
            && str_contains($serviceSource, "'site_maintenance.progress_summary'")
            && str_contains($serviceSource, "'site_maintenance.thumbnail_slice_failed'")
            && !str_contains($serviceSource, "'site_maintenance.slice_progress'"),
        'Routine thumbnail summaries must use the persisted interval while preserving failure events.',
    );

    $cycle = Gallery\Services\site_maintenance_new_state('2026-09-19', 'cli_cron');
    Gallery\Services\site_maintenance_run_active_state($cycle, 5, false);
    $checkpoints = $GLOBALS['site_maintenance_test_checkpoints'];
    site_maintenance_diagnostics_assert(
        count($checkpoints) === 4
            && array_column($checkpoints, 'current_image_id') === [1, 0, 0, 0]
            && ($checkpoints[2]['last_step_summary']['failed_images'] ?? 0) === 1
            && ($checkpoints[3]['totals']['failed'] ?? 0) === 1,
        'Each slice must persist its summary once and retain both per-image recovery checkpoints.',
    );

    require_once $root . '/app/services/thumbnail_metadata.php';
    $existing = [
        'width' => null, 'file_size' => '0', 'status_reason' => '',
        'gallery_id' => '7', 'thumbnail_rel_path' => 'thumbs/legacy.webp',
        'checked_at' => '2026-09-18 00:00:00',
    ];
    $observed = array_replace($existing, ['file_size' => 0, 'gallery_id' => 7, 'checked_at' => '2026-09-19 00:00:00']);
    site_maintenance_diagnostics_assert(
        Gallery\Services\thumbnail_metadata_variant_payload_matches($existing, $observed)
            && !Gallery\Services\thumbnail_metadata_variant_payload_matches($existing, ['width' => ''])
            && !Gallery\Services\thumbnail_metadata_variant_payload_matches($existing, ['file_size' => null])
            && !Gallery\Services\thumbnail_metadata_variant_payload_matches($existing, ['status' => null])
            && !Gallery\Services\thumbnail_metadata_variant_payload_matches($existing, ['thumbnail_rel_path' => 'thumbs/new.webp']),
        'Variant equality must preserve semantic NULL, zero, empty and missing values and include legacy fields.',
    );

    echo "site_maintenance_diagnostics_contract_test: ok\n";
}
