<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/telemetry_settings.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides reusable application logic for gallery data, media, settings, or maintenance workflows.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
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
 *   2026-09-29
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once __DIR__ . '/configuration_audit_policy.php';

/**
 * Keep SQL fingerprints as short-lived technical diagnostics.
 * Type: integer.
 * Units: days.
 * Scope: default for this installation's database telemetry only.
 * Consumers: settings, storage diagnostics and retention maintenance.
 * Rationale: seven days supports recent diagnosis without a 90-day SQL archive.
 */
const TELEMETRY_DATABASE_RETENTION_DEFAULT_DAYS = 7;

/**
 * Bound configurable SQL diagnostic history independently of usage history.
 * Type: integer.
 * Units: days.
 * Scope: SQL diagnostic settings validation and maintenance.
 * Consumers: the telemetry preference form and strict retention reader.
 * Rationale: 90 days is the supported ceiling for this short-term diagnostic store.
 */
const TELEMETRY_DATABASE_RETENTION_MAX_DAYS = 90;

/**
 * Identify the current anonymous telemetry event semantics contract.
 * Type: string. Units: telemetry semantics version. Scope: one installation.
 * Consumers: semantics marker read and write helpers.
 * Rationale: Version 2 marks events produced under the corrected consent and
 *     sampling semantics while retaining legacy rows for diagnosis.
 */
const TELEMETRY_SEMANTICS_VERSION = '2';

/**
 * Name the setting storing the telemetry semantics version marker.
 * Type: string. Units: telemetry setting key. Scope: one installation.
 * Consumers: semantics version read and write helpers.
 * Rationale: Keep the persisted marker key stable across application requests.
 */
const TELEMETRY_SEMANTICS_VERSION_KEY = 'telemetry_semantics_version';

/**
 * Name the setting storing the first timestamp recorded under current semantics.
 * Type: string. Units: telemetry setting key. Scope: one installation.
 * Consumers: effective-time read and write helpers.
 * Rationale: Preserve a diagnostic boundary without affecting event admission.
 */
const TELEMETRY_SEMANTICS_EFFECTIVE_AT_KEY = 'telemetry_semantics_v2_effective_at';

use InvalidArgumentException;
use Throwable;
use RuntimeException;
use function Gallery\Core\now_sql;
use function Gallery\Models\telemetry_model_all_settings;
use function Gallery\Models\telemetry_model_set_database_mode;
use function Gallery\Models\telemetry_model_set_setting;
use function Gallery\Models\telemetry_model_setting;
use function Gallery\Models\telemetry_model_settings_in_transaction;

/**
 * Telemetry settings service.
 *
 * The telemetry subsystem intentionally stores its settings separately from the
 * general app settings because privacy, retention, and sampling controls need a
 * clear administrative surface. Every helper fails closed so a missing migration
 * disables public telemetry instead of breaking the public gallery.
 */

/**
 * Return whether the telemetry settings table exists.
 *
 * @return bool True when the condition matches.
 */
function telemetry_settings_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_telemetry_settings_schema_status(),
        'telemetry_settings_render',
    );
}

/**
 * Load the installation's settings once per PHP request outside transactions.
 *
 * A locked Setup Wizard read and any uncommitted values use the live connection.
 * The request cache is never populated by a transaction. The loading state also
 * lets SQL observation defer its own configuration while these queries execute.
 *
 * @param bool $invalidate Clear the cached snapshot after a write attempt.
 * @return array{status:string,settings:array<string,string>} Available rows keyed
 *     by setting ID, or loading, missing, unknown, read_failed or unloaded state.
 */
function telemetry_settings_snapshot(bool $invalidate = false): array
{
    static $snapshot = null;
    static $loading = false;
    if ($invalidate) {
        $snapshot = null;
        return ['status' => 'unloaded', 'settings' => []];
    }
    if ($loading) {
        return ['status' => 'loading', 'settings' => []];
    }

    $loading = true;
    try {
        $status = presentation_telemetry_settings_schema_status();
        if (!presentation_schema_render_available($status, 'telemetry_settings_render')) {
            return [
                'status' => schema_inspection_is_missing($status) ? 'missing' : 'unknown',
                'settings' => [],
            ];
        }

        $inTransaction = telemetry_model_settings_in_transaction();
        if (!$inTransaction && $snapshot !== null) {
            return $snapshot;
        }
        $settings = [];
        foreach (telemetry_model_all_settings() as $row) {
            $settings[(string) $row['setting_key']] = (string) $row['setting_value'];
        }
        $result = ['status' => 'available', 'settings' => $settings];
        if (!$inTransaction) {
            $snapshot = $result;
        }
        return $result;
    } catch (Throwable) {
        return ['status' => 'read_failed', 'settings' => []];
    } finally {
        $loading = false;
    }
}

/**
 * Read one telemetry setting value, returning a safe default if unavailable.
 *
 * @param string $key Lookup key.
 * @param ?string $default Default value when no explicit value is available.
 * @return ?string Text result for the caller.
 */
function telemetry_setting(string $key, ?string $default = null): ?string
{
    return telemetry_settings_snapshot()['settings'][$key] ?? $default;
}

/**
 * Resolve the SQL diagnostic preference from persisted flags.
 *
 * Collection still requires the separate telemetry master preference and
 * verified storage. A legacy installation without a detail setting is light.
 *
 * @param array<string,string> $settings Verified stored telemetry settings.
 * @return string Off, lightweight or full as stable preference values.
 */
function telemetry_database_mode(array $settings): string
{
    if (($settings['telemetry_database_enabled'] ?? '1') !== '1') {
        return 'off';
    }
    return ($settings['telemetry_database_fingerprints_enabled'] ?? '0') === '1'
        ? 'full' : 'lightweight';
}

/**
 * Require conclusive settings schema before a telemetry preference write.
 *
 * @return void Returns only when preference storage is writable.
 */
function telemetry_assert_settings_write_available(): void
{
    presentation_schema_assert_write_available(
        presentation_telemetry_settings_schema_status(),
        'telemetry_setting_save',
        'Telemetry settings schema is not ready. Run migrations first.',
        'Telemetry settings schema could not be verified. No telemetry setting was changed.',
    );
}

/**
 * Store one telemetry setting value.
 *
 * @param string $key Lookup key.
 * @param string $value Value to process.
 * @return void Persists one setting after schema write readiness is verified.
 */
function telemetry_set_setting(string $key, string $value): void
{
    telemetry_assert_settings_write_available();
    try {
        telemetry_model_set_setting($key, $value, now_sql());
        if ($key === 'telemetry_database_fingerprints_enabled'
            || isset(telemetry_admin_editable_setting_definitions()[$key])
        ) {
            configuration_audit_mark_changed();
        }
    } finally {
        // A connection failure can leave the result of an autocommit write unknown.
        telemetry_settings_snapshot(true);
    }
}

/**
 * Return all known telemetry settings as a key-value map.
 *
 * @return array<string,string> Stored telemetry settings keyed by setting ID;
 *     empty when the settings schema is unavailable.
 */
function telemetry_all_settings(): array
{
    return telemetry_settings_snapshot()['settings'];
}

/**
 * Return true when a string setting is enabled.
 *
 * @param string $key Lookup key.
 * @param string $default Default value when no explicit value is available.
 * @return bool True when the condition matches.
 */
function telemetry_setting_enabled(string $key, string $default = '0'): bool
{
    return telemetry_setting($key, $default) === '1';
}

/**
 * Resolve a configured browser probability, preserving explicit zero.
 *
 * @param string $key Telemetry sampling setting.
 * @param float $default Probability used for a confirmed absent setting.
 * @return float Finite supported probability, or zero when invalid or unavailable.
 */
function telemetry_collection_sample_rate(string $key, float $default): float
{
    $snapshot = telemetry_settings_snapshot();
    if ($snapshot['status'] !== 'available') {
        return 0.0;
    }
    $value = $snapshot['settings'][$key] ?? $default;
    if (!is_numeric($value)) {
        return 0.0;
    }
    $rate = (float) $value;
    return is_finite($rate) && $rate >= 0.0 && $rate <= 1.0 ? $rate : 0.0;
}

/**
 * Return the strict allowlist and validation metadata for safe telemetry preferences.
 *
 * @return array<string,array{input_type:string,default:string,validation:array<string,int>}> Safe setting definitions.
 */
function telemetry_admin_editable_setting_definitions(): array
{
    return [
        'telemetry_enabled' => [
            'input_type' => 'checkbox',
            'default' => '0',
            'validation' => [],
        ],
        'telemetry_public_usage_enabled' => [
            'input_type' => 'checkbox',
            'default' => '0',
            'validation' => [],
        ],
        'telemetry_performance_enabled' => [
            'input_type' => 'checkbox',
            'default' => '0',
            'validation' => [],
        ],
        'telemetry_cache_enabled' => [
            'input_type' => 'checkbox',
            'default' => '1',
            'validation' => [],
        ],
        'telemetry_database_enabled' => [
            'input_type' => 'checkbox',
            'default' => '1',
            'validation' => [],
        ],
        'telemetry_database_mode' => [
            'input_type' => 'select',
            'default' => 'lightweight',
            'validation' => [],
        ],
        'telemetry_media_detail_enabled' => [
            'input_type' => 'checkbox',
            'default' => '0',
            'validation' => [],
        ],
        'telemetry_respect_dnt' => [
            'input_type' => 'checkbox',
            'default' => '1',
            'validation' => [],
        ],
        'telemetry_admin_excluded' => [
            'input_type' => 'checkbox',
            'default' => '1',
            'validation' => [],
        ],
        'telemetry_max_photo_view_seconds' => [
            'input_type' => 'number',
            'default' => '900',
            'validation' => ['min' => 10, 'max' => 3600, 'step' => 1],
        ],
        'telemetry_raw_retention_days' => [
            'input_type' => 'number',
            'default' => '7',
            'validation' => ['min' => 1, 'max' => 90, 'step' => 1],
        ],
        'telemetry_hourly_retention_days' => [
            'input_type' => 'number',
            'default' => '90',
            'validation' => ['min' => 7, 'max' => 730, 'step' => 1],
        ],
        'telemetry_database_retention_days' => [
            'input_type' => 'number',
            'default' => (string) TELEMETRY_DATABASE_RETENTION_DEFAULT_DAYS,
            'validation' => [
                'min' => 1,
                'max' => TELEMETRY_DATABASE_RETENTION_MAX_DAYS,
                'step' => 1,
            ],
        ],
        'telemetry_daily_retention_days' => [
            'input_type' => 'number',
            'default' => '730',
            'validation' => ['min' => 30, 'max' => 3650, 'step' => 1],
        ],
    ];
}

/**
 * Return telemetry preferences safe for reuse by guided administrative settings flows.
 *
 * Export, maintenance, sampling, and other operational controls deliberately remain on the
 * dedicated telemetry surface. The availability flag fails closed when schema inspection
 * cannot prove that the telemetry settings table is writable.
 *
 * @return array<string,array{input_type:string,current:string,validation:array<string,int>,available:bool}> Safe setting definitions.
 */
function telemetry_admin_editable_settings(): array
{
    $snapshot = telemetry_settings_snapshot();
    $available = $snapshot['status'] === 'available';
    $stored = $snapshot['settings'];
    $settings = [];
    foreach (telemetry_admin_editable_setting_definitions() as $id => $definition) {
        $default = (string) $definition['default'];
        $settings[$id] = [
            'input_type' => (string) $definition['input_type'],
            'current' => $id === 'telemetry_database_mode'
                ? telemetry_database_mode($stored)
                : (string) ($stored[$id] ?? $default),
            'validation' => (array) $definition['validation'],
            'available' => $available,
        ];
    }
    return $settings;
}

/**
 * Strictly normalize one safe telemetry preference.
 *
 * @param string $id Stable key from the editable telemetry setting registry.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Candidate checkbox, diagnostic mode, or bounded decimal input.
 * @return string Canonical checkbox, diagnostic mode, or bounded decimal string; invalid input throws InvalidArgumentException.
 */
function telemetry_admin_setting_normalize(string $id, mixed $value): string
{
    $definitions = telemetry_admin_editable_setting_definitions();
    if (!isset($definitions[$id])) {
        throw new InvalidArgumentException('Unsupported telemetry setting.');
    }
    if ($id === 'telemetry_database_mode') {
        if (in_array($value, ['off', 'lightweight', 'full'], true)) {
            return $value;
        }
        throw new InvalidArgumentException('Invalid database telemetry mode.');
    }
    if (($definitions[$id]['input_type'] ?? '') === 'checkbox') {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return (string) $value;
        }
        if (is_string($value) && in_array(trim($value), ['0', '1'], true)) {
            return trim($value);
        }
        throw new InvalidArgumentException('Invalid telemetry checkbox value.');
    }
    if (!is_scalar($value)) {
        throw new InvalidArgumentException('Invalid telemetry numeric value.');
    }
    $candidate = trim((string) $value);
    if ($candidate === '' || !ctype_digit($candidate)) {
        throw new InvalidArgumentException('Invalid telemetry numeric value.');
    }
    $number = (int) $candidate;
    $validation = $definitions[$id]['validation'];
    if (
        $number < (int) ($validation['min'] ?? 0)
        || $number > (int) ($validation['max'] ?? PHP_INT_MAX)
    ) {
        throw new InvalidArgumentException(
            'Telemetry value is outside the supported range.',
        );
    }
    return (string) $number;
}

/**
 * Persist one safe telemetry preference through the telemetry settings owner.
 *
 * @param string $id Stable telemetry setting id.
 * @param scalar|array<array-key,mixed>|object{}|resource|null $value Candidate
 *     checkbox, diagnostic mode or numeric preference; normalization rejects unsupported types,
 *     malformed values, and values outside the registered bounds.
 * @return string Persisted canonical scalar.
 */
function telemetry_admin_setting_save(string $id, mixed $value): string
{
    $normalized = telemetry_admin_setting_normalize($id, $value);
    if ($id === 'telemetry_database_mode') {
        telemetry_assert_settings_write_available();
        try {
            telemetry_model_set_database_mode($normalized !== 'off', $normalized === 'full', now_sql());
            configuration_audit_mark_changed();
        } finally {
            telemetry_settings_snapshot(true);
        }
    } else {
        telemetry_set_setting($id, $normalized);
    }
    return $normalized;
}

/**
 * Return whether anonymous public telemetry may be collected.
 *
 * @return bool True when the condition matches.
 */
function telemetry_public_usage_enabled(): bool
{
    if (
        function_exists(__NAMESPACE__
            . '\\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('telemetry')
    ) {
        return false;
    }

    return telemetry_setting_enabled('telemetry_enabled')
        && telemetry_setting_enabled('telemetry_public_usage_enabled');
}

/**
 * Return the configured maximum photo view duration in milliseconds.
 *
 * @return int Integer result for the caller.
 */
function telemetry_max_photo_view_ms(): int
{
    // $seconds stores the bounded visible-time cap configured by the admin.
    $seconds = (int) telemetry_setting(
        'telemetry_max_photo_view_seconds',
        '900',
    );
    $seconds = max(10, min(3600, $seconds));
    return $seconds * 1000;
}

/**
 * Return one bounded integer retention setting.
 *
 * @param string $key Lookup key.
 * @param int $default Default value when no explicit value is available.
 * @param int $minimum Minimum value.
 * @param int $maximum Maximum value.
 * @return int Integer result for the caller.
 */
function telemetry_retention_days(
    string $key,
    int $default,
    int $minimum,
    int $maximum,
): int {
    // $days stores the bounded retention duration in days.
    $days = (int) telemetry_setting($key, (string) $default);
    return max($minimum, min($maximum, $days));
}

/**
 * Return the stored telemetry semantics version.
 *
 * Installations without a marker are treated as legacy version 1 until the
 * first event is accepted by the corrected version 2 producer.
 *
 * @return string Version identifier.
 */
function telemetry_semantics_version(): string
{
    $version = trim((string) telemetry_setting(
        TELEMETRY_SEMANTICS_VERSION_KEY,
        '1',
    ));
    return $version !== '' ? $version : '1';
}

/**
 * Return the first recorded timestamp for telemetry semantics version 2.
 *
 * @return ?string SQL timestamp or null when the boundary has not been recorded.
 */
function telemetry_semantics_effective_at(): ?string
{
    $value = trim((string) telemetry_setting(
        TELEMETRY_SEMANTICS_EFFECTIVE_AT_KEY,
        '',
    ));
    return $value !== '' ? $value : null;
}

/**
 * Persist the version 2 telemetry semantics boundary once per request.
 *
 * Marker persistence is diagnostic metadata only. Failure to write the marker
 * must never make an otherwise valid anonymous telemetry event fail.
 *
 * @return void Attempts the version/effective-time markers at most once per
 *     request and tolerates persistence failures.
 */
function telemetry_ensure_current_semantics_marker(): void
{
    static $attempted = false;
    if ($attempted || !telemetry_settings_schema_ready()) {
        return;
    }
    $attempted = true;

    try {
        $effectiveAt = telemetry_semantics_effective_at();
        if ($effectiveAt === null) {
            telemetry_set_setting(
                TELEMETRY_SEMANTICS_EFFECTIVE_AT_KEY,
                now_sql(),
            );
        }
        if (telemetry_semantics_version() !== TELEMETRY_SEMANTICS_VERSION) {
            telemetry_set_setting(
                TELEMETRY_SEMANTICS_VERSION_KEY,
                TELEMETRY_SEMANTICS_VERSION,
            );
        }
    } catch (Throwable) {
        // The event ingestion path deliberately continues without the marker.
    }
}

/**
 * Resolve independent SQL diagnostic retention without hiding maintenance errors.
 *
 * Missing settings permanently support upgrades before the seed migration.
 * Strict maintenance propagates read failures so they cannot authorize deletion.
 * @param bool $strict Whether a database read failure must stop maintenance.
 * @return int Retention in days, bounded to the supported one-to-90-day interval.
 */
function telemetry_database_retention_days(bool $strict = false): int
{
    if (!$strict) {
        return telemetry_retention_days(
            'telemetry_database_retention_days',
            TELEMETRY_DATABASE_RETENTION_DEFAULT_DAYS,
            1,
            TELEMETRY_DATABASE_RETENTION_MAX_DAYS,
        );
    }
    $value = telemetry_model_setting('telemetry_database_retention_days');
    if ($value === false) {
        return TELEMETRY_DATABASE_RETENTION_DEFAULT_DAYS;
    }
    if (
        !ctype_digit((string) $value)
        || (int) $value < 1
        || (int) $value > TELEMETRY_DATABASE_RETENTION_MAX_DAYS
    ) {
        throw new RuntimeException('Invalid database telemetry retention.');
    }
    return (int) $value;
}
