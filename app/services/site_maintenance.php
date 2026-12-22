<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/site_maintenance.php
 * Module Type: Service
 *
 * Purpose:
 *   Provides cron-safe site maintenance orchestration.
 *
 * Responsibilities:
 *   - Keep automatic maintenance configurable from the Admin dashboard
 *   - Run thumbnail generation through the existing thumbnail service layer
 *   - Persist progress between cron invocations so long jobs survive request limits
 *   - Protect the public cron endpoint with a dedicated secret token
 *   - Run lightweight database and cache cleanup after generated media checks finish
 *   - Independently drain deferred updater prune trash before thumbnail scheduling gates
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
 *   2026-09-03
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\request_data;
use function Gallery\Core\response_status_code;
use Throwable;
use function Gallery\Core\absolute_public_url;
use function Gallery\Core\cms_config;
use function Gallery\Core\now_sql;
use function Gallery\Core\pending_migrations_exist;
use function Gallery\Core\url_for;
use function Gallery\Models\site_maintenance_model_count_thumbnail_variants_missing_galleries
;
use function Gallery\Models\site_maintenance_model_count_thumbnail_variants_missing_images
;
use function Gallery\Models\site_maintenance_model_delete_thumbnail_variants_missing_galleries
;
use function Gallery\Models\site_maintenance_model_delete_thumbnail_variants_missing_images
;
use function Gallery\Models\site_maintenance_model_source_images_after_id;
use function Gallery\Models\site_maintenance_model_total_source_image_count;
use function Gallery\Models\maintenance_center_model_mutation_owner;

/**
 * Identify the persisted in-progress site-maintenance state setting.
 * Type: string. Units: application setting key.
 * Scope: this installation's active maintenance cycle.
 * Consumers: state read/write/reset functions.
 * Rationale: retain resumable progress across bounded request slices.
 */
const SITE_MAINTENANCE_STATE_SETTING = 'site_maintenance_run_state';

/**
 * Identify the persisted summary of the most recently completed maintenance run.
 * Type: string. Units: application setting key.
 * Scope: this installation's site-maintenance status.
 * Consumers: result storage and Admin maintenance diagnostics.
 * Rationale: make the last run outcome available after its active state is cleared.
 */
const SITE_MAINTENANCE_LAST_RESULT_SETTING = 'site_maintenance_last_result';

/**
 * Identify the stored successful maintenance outcome.
 * Type: string. Units: application setting key.
 * Scope: this installation's maintenance history.
 * Consumers: last-success read and outcome retention.
 * Rationale: retain success evidence separately from failure diagnostics.
 */
const SITE_MAINTENANCE_LAST_SUCCESS_SETTING = 'site_maintenance_last_success';

/**
 * Identify the stored failed maintenance outcome.
 * Type: string. Units: application setting key.
 * Scope: this installation's maintenance history.
 * Consumers: last-failure read and failure recording.
 * Rationale: keep failure diagnostics independent of the last successful run.
 */
const SITE_MAINTENANCE_LAST_FAILURE_SETTING = 'site_maintenance_last_failure';

/**
 * Identify the date marker for a fully completed daily maintenance cycle.
 * Type: string. Units: application setting key storing a UTC date.
 * Scope: this installation's daily site-maintenance scheduler.
 * Consumers: schedule due checks, completion recording and Admin diagnostics.
 * Rationale: prevent repeating completed work within the same UTC cycle date.
 */
const SITE_MAINTENANCE_LAST_COMPLETED_DATE_SETTING = 'site_maintenance_last_completed_date';

/**
 * Identify the timestamp marker for the latest completed maintenance cycle.
 * Type: string. Units: application setting key storing an SQL timestamp.
 * Scope: this installation's site-maintenance history.
 * Consumers: completion recording and Admin diagnostics.
 * Rationale: retain precise completion time separately from the daily UTC date.
 */
const SITE_MAINTENANCE_LAST_COMPLETED_AT_SETTING = 'site_maintenance_last_completed_at';

/**
 * Name the touch file that throttles request-trigger maintenance attempts.
 * Type: string. Units: filename in the maintenance cache directory.
 * Scope: automatic web-request maintenance trigger.
 * Consumers: request-trigger attempt timestamp path.
 * Rationale: preserve cross-request throttling without database writes.
 */
const SITE_MAINTENANCE_REQUEST_TRIGGER_TOUCH_FILE = 'request-trigger.touch';

/**
 * Reserve execution time below PHP's request deadline for safe shutdown.
 * Type: integer. Units: seconds subtracted from the PHP execution limit.
 * Scope: web-request maintenance time budget.
 * Consumers: effective maintenance budget and web cron slice setup.
 * Rationale: leave time for response and cleanup work before PHP terminates the request.
 */
const SITE_MAINTENANCE_RUNTIME_RESERVE_SECONDS = 8;

/**
 * Require this remaining runtime before a web request starts thumbnail repair.
 * Type: float. Units: seconds remaining in the maintenance deadline.
 * Scope: web-request thumbnail repair admission.
 * Consumers: web repair runtime guard.
 * Rationale: avoid starting repair work that is unlikely to finish before request shutdown.
 */
const SITE_MAINTENANCE_MIN_SECONDS_BEFORE_WEB_REPAIR = 6.0;

/**
 * Bound source bytes read during one web-request thumbnail repair.
 * Type: integer. Units: bytes per source image.
 * Scope: site-maintenance thumbnail repair.
 * Consumers: source image admission check.
 * Rationale: prevent oversized source files from consuming excessive memory.
 */
const SITE_MAINTENANCE_WEB_REPAIR_MAX_BYTES = 25165824;

/**
 * Bound decoded pixel count admitted for web-request thumbnail repair.
 * Type: integer. Units: pixels per source image.
 * Scope: site-maintenance thumbnail repair.
 * Consumers: decoded image dimension admission check.
 * Rationale: limit memory use from very large source image dimensions.
 */
const SITE_MAINTENANCE_WEB_REPAIR_MAX_PIXELS = 36000000;

/**
 * Preserve daily UTC scheduling independently of the local DST clock.
 * Type: int. Units: seconds. Scope: daily site-maintenance schedule.
 * Consumers: schedule calculation and Cron Overview's normalized cadence.
 * Rationale: one UTC day contains 86400 seconds even on local DST changes.
 */
const SITE_MAINTENANCE_DAY_SECONDS = 86400;

/**
 * Set the minimum spacing between successful thumbnail progress summaries.
 * Type: int. Units: seconds. Scope: one maintenance cycle.
 * Consumers: thumbnail cycle progress summaries.
 * Rationale: summarize sustained work without logging every successful slice.
 * Value: 900 seconds.
 */
const SITE_MAINTENANCE_SUMMARY_INTERVAL_SECONDS = 900;

/**
 * Select the default daily scheduled maintenance window duration.
 * Type: integer. Units: minutes per UTC day.
 * Scope: site-maintenance scheduling window setting.
 * Consumers: window normalization and default request budget.
 * Rationale: preserve the existing three-hour daily opportunity for bounded work.
 */
const SITE_MAINTENANCE_DEFAULT_WINDOW_MINUTES = 180;

/**
 * Set the shortest configurable daily maintenance window.
 * Type: integer. Units: minutes per UTC day.
 * Scope: administrator-configurable site-maintenance window.
 * Consumers: window duration normalization.
 * Rationale: retain a useful minimum opportunity for scheduled maintenance.
 */
const SITE_MAINTENANCE_MIN_WINDOW_MINUTES = 15;

/**
 * Set the longest configurable daily maintenance window.
 * Type: integer. Units: minutes per UTC day.
 * Scope: administrator-configurable site-maintenance window.
 * Consumers: window duration normalization.
 * Rationale: cap scheduled work to one day while allowing continuous catch-up.
 */
const SITE_MAINTENANCE_MAX_WINDOW_MINUTES = 1440;

/**
 * Require enough schedule time to queue the next chained maintenance slice.
 * Type: integer. Units: seconds remaining in the scheduled window.
 * Scope: chained web-request maintenance scheduling.
 * Consumers: chain eligibility check.
 * Rationale: avoid queuing a follow-up when the daily maintenance window is nearly over.
 */
const SITE_MAINTENANCE_MIN_CHAIN_SECONDS_LEFT = 10;

/**
 * Return whether scheduled automatic site maintenance is enabled.
 *
 * @return bool True when the condition matches.
 */
function site_maintenance_enabled(): bool
{
    return (string) app_setting('site_maintenance_enabled', '1') !== '0';
}

/**
 * Return a normalized HH:MM UTC maintenance start time.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_utc_time(): string
{
    return site_maintenance_normalize_utc_time((string) app_setting(
        'site_maintenance_utc_time',
        '00:00',
    ));
}

/**
 * Normalize an admin-submitted UTC time into HH:MM format.
 *
 * @param string $value Value to process.
 * @return string Text result for the caller.
 */
function site_maintenance_normalize_utc_time(string $value): string
{
    $value = trim($value);
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $value, $matches) !== 1) {
        return '00:00';
    }

    return sprintf('%02d:%02d', (int) $matches[1], (int) $matches[2]);
}

/**
 * Return the configured daily maintenance window length in minutes.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_window_minutes(): int
{
    return site_maintenance_normalize_window_minutes(
        (int) app_setting(
            'site_maintenance_window_minutes',
            (string) SITE_MAINTENANCE_DEFAULT_WINDOW_MINUTES,
        ),
    );
}

/**
 * Clamp an Admin-submitted maintenance window length to safe bounds.
 *
 * @param int $minutes Minutes value.
 * @return int Integer result for the caller.
 */
function site_maintenance_normalize_window_minutes(int $minutes): int
{
    return max(SITE_MAINTENANCE_MIN_WINDOW_MINUTES, min(
        SITE_MAINTENANCE_MAX_WINDOW_MINUTES,
        $minutes,
    ));
}

/**
 * Convert an Admin-submitted hour value to bounded maintenance-window minutes.
 *
 * @param string $value Value to process.
 * @return int Integer result for the caller.
 */
function site_maintenance_window_hours_to_minutes(string $value): int
{
    $normalized = str_replace(',', '.', trim($value));
    if ($normalized === '' || !is_numeric($normalized)) {
        return SITE_MAINTENANCE_DEFAULT_WINDOW_MINUTES;
    }

    return site_maintenance_normalize_window_minutes((int) round((float) $normalized
        * 60));
}

/**
 * Return an HTML form value for the maintenance window expressed in hours.
 *
 * @param int $minutes Minutes value.
 * @return string Text result for the caller.
 */
function site_maintenance_window_hours_value(int $minutes): string
{
    $value = number_format(
        site_maintenance_normalize_window_minutes($minutes) / 60,
        2,
        '.',
        '',
    );
    return rtrim(rtrim($value, '0'), '.');
}

/**
 * Return the maximum number of images checked in one persisted thumbnail step.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_batch_size(): int
{
    return max(1, min(
        50,
        (int) app_setting('site_maintenance_batch_size', '20'),
    ));
}

/**
 * Return the per-invocation runtime budget in seconds.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_time_budget_seconds(): int
{
    return max(3, min(
        120,
        (int) app_setting('site_maintenance_time_budget_seconds', '20'),
    ));
}

/**
 * Return the PHP request execution limit in seconds, or zero when unlimited.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_php_max_execution_seconds(): int
{
    $limit = (int) ini_get('max_execution_time');
    return max(0, $limit);
}

/**
 * Return a time budget that leaves room before PHP can terminate the request.
 *
 * @param int $requestedSeconds Requested seconds value.
 * @return int Integer result for the caller.
 */
function site_maintenance_effective_time_budget_seconds(int $requestedSeconds): int
{
    $requestedSeconds = max(1, min(120, $requestedSeconds));
    if (PHP_SAPI === 'cli') {
        return $requestedSeconds;
    }

    $phpLimit = site_maintenance_php_max_execution_seconds();
    if ($phpLimit <= 0) {
        return $requestedSeconds;
    }

    $safeLimit = max(1, $phpLimit - SITE_MAINTENANCE_RUNTIME_RESERVE_SECONDS);
    return max(1, min($requestedSeconds, $safeLimit));
}

/**
 * Return a smaller budget for the Admin button, which runs inside the browser request.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_manual_time_budget_seconds(): int
{
    return min(
        12,
        site_maintenance_effective_time_budget_seconds(
            site_maintenance_time_budget_seconds(),
        ),
    );
}

/**
 * Return true while there is enough runtime left to start another image check.
 *
 * @param float $deadline Deadline value.
 * @return bool True when the condition matches.
 */
function site_maintenance_has_runtime(float $deadline): bool
{
    return microtime(true) < ($deadline - 0.25);
}

/**
 * Return the approximate seconds left in this maintenance invocation.
 *
 * @param float $deadline Deadline value.
 * @return float Numeric result for the caller.
 */
function site_maintenance_runtime_remaining_seconds(float $deadline): float
{
    return max(0.0, $deadline - microtime(true));
}

/**
 * Return whether a web request still has enough room to start one thumbnail repair.
 *
 * @param float $deadline Deadline value.
 * @return bool True when the condition matches.
 */
function site_maintenance_has_web_repair_runtime(float $deadline): bool
{
    if (PHP_SAPI === 'cli') {
        return site_maintenance_runtime_remaining_seconds($deadline) > 1.0;
    }

    return (
        site_maintenance_runtime_remaining_seconds($deadline)
            >= SITE_MAINTENANCE_MIN_SECONDS_BEFORE_WEB_REPAIR
    );
}

/**
 * Return whether normal page requests may trigger scheduled maintenance after the response.
 *
 * @return bool True when the condition matches.
 */
function site_maintenance_request_trigger_enabled(): bool
{
    return (
        (string) app_setting('site_maintenance_request_trigger_enabled', '1')
            !== '0'
    );
}

/**
 * Return the minimum delay between automatic request-trigger attempts.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_request_trigger_interval_seconds(): int
{
    return max(30, min(
        1800,
        (int) app_setting(
            'site_maintenance_request_trigger_interval_seconds',
            '60',
        ),
    ));
}

/**
 * Persist Admin-configurable maintenance settings.
 *
 * @param bool $enabled Enabled flag.
 * @param string $utcTime Utc time value.
 * @param int $batchSize Batch size value.
 * @param int $timeBudgetSeconds Time budget seconds value.
 * @param bool $requestTriggerEnabled Request trigger enabled value.
 * @param int $windowMinutes Window minutes value.
 * @return void Saves the normalized maintenance preferences.
 */
function set_site_maintenance_settings(
    bool $enabled,
    string $utcTime,
    int $batchSize,
    int $timeBudgetSeconds,
    bool $requestTriggerEnabled = true,
    int $windowMinutes = SITE_MAINTENANCE_DEFAULT_WINDOW_MINUTES,
): void {
    set_app_setting('site_maintenance_enabled', $enabled ? '1' : '0');
    set_app_setting(
        'site_maintenance_utc_time',
        site_maintenance_normalize_utc_time($utcTime),
    );
    set_app_setting(
        'site_maintenance_batch_size',
        (string) max(1, min(50, $batchSize)),
    );
    set_app_setting(
        'site_maintenance_time_budget_seconds',
        (string) max(3, min(120, $timeBudgetSeconds)),
    );
    set_app_setting(
        'site_maintenance_request_trigger_enabled',
        $requestTriggerEnabled ? '1' : '0',
    );
    set_app_setting(
        'site_maintenance_window_minutes',
        (string) site_maintenance_normalize_window_minutes($windowMinutes),
    );
}

/**
 * Return the persistent secret used by the public cron URL.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_token(): string
{
    $token = trim((string) app_setting('site_maintenance_token', ''));
    if ($token !== '' && preg_match('/^[a-f0-9]{64}$/', $token) === 1) {
        return $token;
    }

    $token = bin2hex(random_bytes(32));
    set_app_setting('site_maintenance_token', $token);
    return $token;
}

/**
 * Replace the public cron token and return the new token.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_rotate_token(): string
{
    $token = bin2hex(random_bytes(32));
    set_app_setting('site_maintenance_token', $token);
    return $token;
}

/**
 * Return true when a submitted cron token matches the stored secret.
 *
 * @param string $token Token value.
 * @return bool True when the condition matches.
 */
function site_maintenance_token_is_valid(string $token): bool
{
    $token = trim($token);
    return $token !== '' && hash_equals(site_maintenance_token(), $token);
}

/**
 * Return the query-string cron endpoint URL displayed in Admin.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_cron_url(): string
{
    return absolute_public_url(url_for('site_maintenance_cron', [
        'token' => site_maintenance_token(),
    ]));
}

/**
 * Resolve the site-maintenance coordination directory for the installation or owned disposable fixture.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_cache_dir(): string
{
    $root = defined('CACHE_LIFECYCLE_TEST_ROOT')
        ? (string) constant('CACHE_LIFECYCLE_TEST_ROOT')
        : dirname(__DIR__, 2);
    $dir =
        $root
        . DIRECTORY_SEPARATOR
        . 'cache'
        . DIRECTORY_SEPARATOR
        . 'site-maintenance';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

/**
 * Return the non-waiting lock file path for site maintenance.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_lock_path(): string
{
    return site_maintenance_cache_dir() . DIRECTORY_SEPARATOR . 'worker.lock';
}

/**
 * Read the persisted maintenance run state.
 *
 * @return array{...} Persisted maintenance checkpoint data, or an empty array when the setting is blank or does not decode to an array.
 */
function site_maintenance_state(): array
{
    $json = trim((string) app_setting(SITE_MAINTENANCE_STATE_SETTING, ''));
    if ($json === '') {
        return [];
    }

    $state = json_decode($json, true);
    return is_array($state) ? $state : [];
}

/**
 * Persist the current maintenance run state.
 *
 * @param array{version?:int,status?:string,cycle_date?:string,source?:string,phase?:string,cursor_image_id?:int,current_image_id?:int,totals?:array<string,mixed>,cleanup?:array<string,mixed>,cleanup_diagnostics?:array<string,mixed>} $state Mutable maintenance checkpoint fields.
 * @return void
 */
function site_maintenance_save_state(array $state): void
{
    $state['updated_at'] = now_sql();
    set_app_setting(SITE_MAINTENANCE_STATE_SETTING, json_encode(
        $state,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ));
}

/**
 * Reset an interrupted maintenance run without changing the daily completion marker.
 *
 * @return void
 */
function site_maintenance_reset_state(): void
{
    delete_app_settings([SITE_MAINTENANCE_STATE_SETTING]);
}

/**
 * Decode the last stored maintenance result for Admin display.
 *
 * @return array<string,mixed> Persisted last-run summary, or an empty array
 *     when no valid result has been stored.
 */
function site_maintenance_last_result(): array
{
    $json = trim((string) app_setting(
        SITE_MAINTENANCE_LAST_RESULT_SETTING,
        '',
    ));
    if ($json === '') {
        return [];
    }

    $result = json_decode($json, true);
    return is_array($result) ? $result : [];
}

/**
 * Store a compact result summary for Admin display.
 *
 * @param array{ok?:bool,busy?:bool,skipped?:bool,done?:bool,has_more?:bool,status?:string,phase?:string,cycle_date?:string,forced?:bool,steps?:int,batch_results?:list<array<string,mixed>>,state?:array<string,mixed>,schedule?:array<string,mixed>,reason?:string,error?:string} $result Compact run result or safe admission failure.
 * @return void
 */
function site_maintenance_store_last_result(array $result): void
{
    set_app_setting(SITE_MAINTENANCE_LAST_RESULT_SETTING, json_encode(
        $result,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ));
}

/**
 * Decode one compact maintenance outcome stored for authenticated Admin diagnostics.
 *
 * @param string $settingKey Application setting key.
 * @return array<string,mixed> Persisted bounded outcome.
 */
function site_maintenance_last_outcome(string $settingKey): array
{
    if (!in_array(
        $settingKey,
        [
            SITE_MAINTENANCE_LAST_SUCCESS_SETTING,
            SITE_MAINTENANCE_LAST_FAILURE_SETTING,
        ],
        true,
    )) {
        return [];
    }
    $json = trim((string) app_setting($settingKey, ''));
    if ($json === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

/** Return the most recent successful maintenance outcome.
 *
 * @return array{...} Persisted success outcome, or an empty array when no valid outcome is stored.
 */
function site_maintenance_last_success(): array
{
    return site_maintenance_last_outcome(SITE_MAINTENANCE_LAST_SUCCESS_SETTING);
}

/** Return the most recent maintenance failure, including isolated cleanup failures.
 *
 * @return array{...} Persisted failure outcome, or an empty array when no valid outcome is stored.
 */
function site_maintenance_last_failure(): array
{
    return site_maintenance_last_outcome(SITE_MAINTENANCE_LAST_FAILURE_SETTING);
}

/**
 * Persist one bounded maintenance outcome without exception messages or request data.
 *
 * @param string $settingKey Constrained success/failure setting key.
 * @param array<string,mixed> $outcome Privacy-safe outcome fields.
 * @return void
 */
function site_maintenance_store_outcome(
    string $settingKey,
    array $outcome,
): void {
    if (!in_array(
        $settingKey,
        [
            SITE_MAINTENANCE_LAST_SUCCESS_SETTING,
            SITE_MAINTENANCE_LAST_FAILURE_SETTING,
        ],
        true,
    )) {
        return;
    }
    $safe = [
        'status' => substr((string) ($outcome['status'] ?? ''), 0, 24),
        'occurred_at' => substr(
            (string) ($outcome['occurred_at'] ?? now_sql()),
            0,
            32,
        ),
        'cycle_date' => substr((string) ($outcome['cycle_date'] ?? ''), 0, 32),
        'source' => substr((string) ($outcome['source'] ?? ''), 0, 32),
        'operation' => substr((string) ($outcome['operation'] ?? ''), 0, 80),
        'error_code' => substr((string) ($outcome['error_code'] ?? ''), 0, 80),
        'exception_class' => substr(
            (string) ($outcome['exception_class'] ?? ''),
            0,
            160,
        ),
        'duration_ms' => max(0, min(
            86_400_000,
            (int) ($outcome['duration_ms'] ?? 0),
        )),
    ];
    set_app_setting($settingKey, json_encode(
        $safe,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ));
}

/** Return a stable, privacy-safe cleanup exception code without exposing its message.
 *
 * @param Throwable $exception Cleanup exception whose details are deliberately discarded.
 * @return 'cleanup_exception' Stable non-sensitive error code.
 */
function site_maintenance_cleanup_error_code(Throwable $exception): string
{
    unset($exception);
    return 'cleanup_exception';
}

/**
 * Run one optional cleanup with bounded diagnostics and failure isolation.
 *
 * @param string $operation Stable operation name.
 * @param callable $callback Cleanup callback.
 * @param array<string,mixed> $state Active maintenance state.
 * @return array{ok:bool,value:mixed,diagnostic:array<string,mixed>} Result and bounded diagnostic.
 */
function site_maintenance_run_cleanup_operation(
    string $operation,
    callable $callback,
    array $state,
): array {
    $startedAt = microtime(true);
    try {
        $value = $callback();
        if (
            $operation === 'cache_lifecycle'
            && is_array($value)
            && ($value['skipped'] ?? false) !== true
            && (empty($value['ok']) || ($value['registry_progressed'] ?? true) === true)
            && function_exists(__NAMESPACE__
                . '\\cache_cleanup_diagnostic_event')
        ) {
            $status = cache_lifecycle_status();
            cache_cleanup_diagnostic_event(
                cache_cleanup_diagnostic_id((string) ($value['id'] ?? '')),
                'lifecycle_scheduled_checkpoint',
                [
                    'source' => (string) ($state['source'] ?? 'scheduled'),
                    'ok' => !empty($value['ok']),
                    'phase' => $status['phase'],
                    'files' => $status['files'],
                    'bytes' => $status['bytes'],
                    'candidates' => $status['candidates'],
                    'candidate_bytes' => $status['candidate_bytes'],
                    'removed' => $status['removed'],
                    'bytes_removed' => $status['bytes_removed'],
                    'errors' => $status['errors'],
                    'blocked' => $status['blocked'],
                    'failure_code' => $status['last_error'],
                ],
            );
        }
        $lifecycleOk =
            $operation !== 'cache_lifecycle'
            || !is_array($value)
            || !array_key_exists('ok', $value)
            || !empty($value['ok']);
        return [
            'ok' => $lifecycleOk,
            'value' => $value,
            'diagnostic' => [
                'operation' => $operation,
                'status' => $lifecycleOk ? 'completed' : 'blocked',
                'duration_ms' => max(
                    0,
                    (int) round((microtime(true) - $startedAt) * 1000),
                ),
            ],
        ];
    } catch (Throwable $exception) {
        $durationMs = max(
            0,
            (int) round((microtime(true) - $startedAt) * 1000),
        );
        $errorCode = site_maintenance_cleanup_error_code($exception);
        $diagnostic = [
            'operation' => $operation,
            'status' => 'failed',
            'error_code' => $errorCode,
            'exception_class' => get_class($exception),
            'duration_ms' => $durationMs,
        ];
        if (
            $operation === 'updater_cache_gc'
            && !empty($state['cache_run_id'])
        ) {
            $safe = cache_cleanup_diagnostic_event(
                (string) $state['cache_run_id'],
                'failed',
                ['reason' => 'worker_owner', 'elapsed_ms' => $durationMs],
                $exception,
            );
            $diagnostic['error_code'] = (string) (
                $safe['failure_code'] ?? $errorCode
            );
        }
        site_maintenance_store_outcome(SITE_MAINTENANCE_LAST_FAILURE_SETTING, [
            'status' => 'failed',
            'occurred_at' => now_sql(),
            'cycle_date' => (string) ($state['cycle_date'] ?? ''),
            'source' => (string) ($state['source'] ?? ''),
            'operation' => $operation,
            'error_code' => $errorCode,
            'exception_class' => get_class($exception),
            'duration_ms' => $durationMs,
        ]);
        site_maintenance_log_event(
            'warning',
            'site_maintenance.cleanup_failed',
            'Optional site maintenance cleanup failed.',
            $diagnostic,
            [
                'severity' => 'warning',
            ],
        );
        return [
            'ok' => false,
            'value' => null,
            'diagnostic' => $diagnostic,
        ];
    }
}

/**
 * Return the maintenance schedule state for the current UTC day.
 *
 * @param ?int $now Now value.
 * @return array{due:bool,within_window:bool,date:string,scheduled_at:string,window_ends_at:string,seconds_until:int,seconds_until_window_end:int} Structured result data for the caller.
 */
function site_maintenance_schedule_due_state(?int $now = null): array
{
    $now = $now ?? time();
    $time = site_maintenance_utc_time();
    $windowSeconds = site_maintenance_window_minutes() * 60;
    $today = gmdate('Y-m-d', $now);
    $todayStart = strtotime($today . ' ' . $time . ':00 UTC');
    if ($todayStart === false) {
        $todayStart = strtotime($today . ' 00:00:00 UTC') ?: $now;
    }

    $candidateStarts = [$todayStart, $todayStart - SITE_MAINTENANCE_DAY_SECONDS];
    $activeStart = null;
    foreach ($candidateStarts as $candidateStart) {
        if (
            $now >= $candidateStart
            && $now < ($candidateStart + $windowSeconds)
        ) {
            $activeStart = $activeStart === null
                ? $candidateStart
                : max($activeStart, $candidateStart);
        }
    }

    if ($activeStart !== null) {
        $windowEnd = $activeStart + $windowSeconds;
        return [
            'due' => true,
            'within_window' => true,
            'date' => gmdate('Y-m-d', $activeStart),
            'scheduled_at' => gmdate('Y-m-d H:i:s', $activeStart),
            'window_ends_at' => gmdate('Y-m-d H:i:s', $windowEnd),
            'seconds_until' => 0,
            'seconds_until_window_end' => max(0, $windowEnd - $now),
        ];
    }

    $nextStart = $now < $todayStart ? $todayStart : $todayStart + SITE_MAINTENANCE_DAY_SECONDS;
    $referenceStart = $now >= $todayStart ? $todayStart : $nextStart;
    $referenceEnd = $referenceStart + $windowSeconds;

    return [
        'due' => $now >= $todayStart,
        'within_window' => false,
        'date' => gmdate('Y-m-d', $referenceStart),
        'scheduled_at' => gmdate('Y-m-d H:i:s', $referenceStart),
        'window_ends_at' => gmdate('Y-m-d H:i:s', $referenceEnd),
        'seconds_until' => max(0, $nextStart - $now),
        'seconds_until_window_end' => 0,
    ];
}

/**
 * Return a fresh running state for one scheduled or manually forced cycle.
 *
 * @param string $cycleDate Cycle date value.
 * @param string $source Source value.
 * @return array<string,mixed> New checkpoint with cycle metadata, image cursor,
 *     counters, cleanup phase data, and thumbnail metadata snapshot.
 */
function site_maintenance_new_state(string $cycleDate, string $source): array
{
    return [
        'version' => 2,
        'status' => 'running',
        'cycle_date' => $cycleDate,
        'source' => $source,
        'phase' => 'thumbnails',
        'window_paused_at' => null,
        'cursor_image_id' => 0,
        'current_image_id' => 0,
        'current_image_started_at' => null,
        'started_at' => now_sql(),
        'updated_at' => now_sql(),
        'finished_at' => null,
        'last_step_at' => null,
        'last_step_summary' => [],
        'totals' => site_maintenance_empty_totals(),
        'cleanup' => [],
        'cleanup_diagnostics' => [],
        'thumbnail_metadata_start_snapshot' => function_exists(
            'Gallery\\Services\\thumbnail_metadata_storage_snapshot',
        )
            ? thumbnail_metadata_storage_snapshot()
            : [],
    ];
}

/**
 * Return zero counters for a maintenance run.
 *
 * @return array{images_seen:int,images_processed:int,images_interrupted:int,images_with_repairs_needed:int,images_deferred:int,thumbs_created:int,thumbs_skipped:int,variants_missing_or_invalid:int,webp_skipped:int,failed:int,invalid_geometry_deleted:int,metadata_rows_refreshed:int,metadata_rows_unchanged:int,metadata_source_syncs:int,errors:list<string>} Zero-valued run counters and an empty error list.
 */
function site_maintenance_empty_totals(): array
{
    return [
        'images_seen' => 0,
        'images_processed' => 0,
        'images_interrupted' => 0,
        'images_with_repairs_needed' => 0,
        'images_deferred' => 0,
        'thumbs_created' => 0,
        'thumbs_skipped' => 0,
        'variants_missing_or_invalid' => 0,
        'webp_skipped' => 0,
        'failed' => 0,
        'invalid_geometry_deleted' => 0,
        'metadata_rows_refreshed' => 0,
        'metadata_rows_unchanged' => 0,
        'metadata_source_syncs' => 0,
        'errors' => [],
    ];
}

/**
 * Return the total number of original image rows in the gallery library.
 *
 * @return int Integer result for the caller.
 */
function site_maintenance_total_source_image_count(): int
{
    try {
        return site_maintenance_model_total_source_image_count();
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Add one error message to a bounded diagnostic list.
 *
 * @param list<string> $errors Existing bounded error messages.
 * @param string $error Error value.
 * @return list<string> Reindexed, unique non-empty messages, each truncated to 300 characters and capped at 20 entries.
 */
function site_maintenance_append_error(array $errors, string $error): array
{
    $error = trim($error);
    if ($error === '') {
        return $errors;
    }

    $errors[] = mb_substr($error, 0, 300);
    $errors = array_values(array_unique($errors));
    return array_slice($errors, 0, 20);
}

/**
 * Run maintenance with a non-waiting filesystem lock.
 *
 * @param callable():array<string,mixed> $callback Operation performed under
 *     the exclusive non-waiting maintenance lock.
 * @return array{ok:false,busy:false,error:string}|array{ok:true,busy:true,skipped:true,reason:string}|array<string,mixed> Callback result or lock admission outcome.
 */
function site_maintenance_with_lock(callable $callback): array
{
    $handle = @fopen(site_maintenance_lock_path(), 'c');
    if (!$handle) {
        return [
            'ok' => false,
            'busy' => false,
            'error' => 'Could not open site maintenance lock file.',
        ];
    }

    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return [
            'ok' => true,
            'busy' => true,
            'skipped' => true,
            'reason' => 'maintenance_already_running',
        ];
    }

    try {
        return $callback();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Return the touch-file path used to throttle automatic request-trigger attempts.
 *
 * @return string Text result for the caller.
 */
function site_maintenance_request_trigger_touch_path(): string
{
    return (
        site_maintenance_cache_dir()
            . DIRECTORY_SEPARATOR
            . SITE_MAINTENANCE_REQUEST_TRIGGER_TOUCH_FILE
    );
}

/**
 * Return whether the request trigger was attempted recently enough to skip it now.
 *
 * @param ?int $now Now value.
 * @return bool True when the condition matches.
 */
function site_maintenance_request_trigger_recently_attempted(?int $now = null): bool
{
    $now = $now ?? time();
    $path = site_maintenance_request_trigger_touch_path();
    if (!is_file($path)) {
        return false;
    }

    $mtime = filemtime($path) ?: 0;
    return (
        $mtime > 0
            && (
                $now - $mtime
            ) < site_maintenance_request_trigger_interval_seconds()
    );
}

/**
 * Mark that a request-triggered maintenance attempt was made.
 *
 * @return void Touches the request-trigger throttle marker.
 */
function site_maintenance_mark_request_trigger_attempt(): void
{
    @touch(site_maintenance_request_trigger_touch_path());
}

/**
 * Return whether a route is suitable for opportunistic maintenance after response.
 *
 * @param string $page Page number or page data.
 * @return bool True when the condition matches.
 */
function site_maintenance_route_allows_request_trigger(string $page): bool
{
    // Opportunistic maintenance deliberately never starts from anonymous/public
    // browsing. fastcgi_finish_request()/litespeed_finish_request() can detach
    // the client, but the PHP worker remains occupied until shutdown work ends.
    // On bounded shared-hosting pools that can queue the next public request for
    // seconds even though the triggering page itself already reached the user.
    // Keep request-trigger fallback confined to the authenticated Admin dashboard;
    // cron and the explicit maintenance action remain the normal execution paths.
    return $page === 'admin';
}

/**
 * Return whether automatic request-triggered maintenance is due right now.
 *
 * @param ?int $now Now value.
 * @return bool True when the condition matches.
 */
function site_maintenance_request_trigger_due(?int $now = null): bool
{
    if (
        !site_maintenance_enabled()
        || !site_maintenance_request_trigger_enabled()
    ) {
        return false;
    }

    if (site_maintenance_request_trigger_recently_attempted($now)) {
        return false;
    }

    $schedule = site_maintenance_schedule_due_state($now);
    if (empty($schedule['within_window'])) {
        return false;
    }

    $state = site_maintenance_state();
    if ((string) ($state['status'] ?? '') === 'running') {
        return true;
    }

    $lastCompletedDate = trim((string) app_setting(
        SITE_MAINTENANCE_LAST_COMPLETED_DATE_SETTING,
        '',
    ));
    return $lastCompletedDate !== $schedule['date'];
}

/**
 * Fire the hidden web cron endpoint without waiting for its JSON response.
 *
 * @param array<string,string|int|float|bool|null> $queryParams Scalar query
 *     parameters added to the private cron URL.
 * @return bool True when the condition matches.
 */
function site_maintenance_fire_web_cron_slice(array $queryParams = []): bool
{
    $queryParams = array_merge([
        'source' => 'request_trigger',
        'time_budget' => site_maintenance_time_budget_seconds(),
    ], $queryParams);
    $url = site_maintenance_cron_url();
    $separator = str_contains($url, '?') ? '&' : '?';
    $url .=
        $separator . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
    $host = (string) $parts['host'];
    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    $target =
        (string) $parts['path']
        . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $transport = $scheme === 'https' ? 'ssl://' . $host : $host;
    $handle = @fsockopen($transport, $port, $errno, $errstr, 2.0);
    if (!$handle) {
        return false;
    }

    stream_set_timeout($handle, 2);
    $hostHeader =
        $host
        . (
            ($scheme === 'https' && $port !== 443)
            || ($scheme === 'http' && $port !== 80)
                ? ':' . $port
                : ''
        );
    $request = 'GET ' . $target . ' HTTP/1.1
';
    $request .= 'Host: ' . $hostHeader . '
';
    $request .= 'User-Agent: PHP-Gallery-Site-Maintenance
';
    $request .= 'Connection: Close

';
    fwrite($handle, $request);
    fclose($handle);
    return true;
}

/**
 * Write one authenticated cache timer request to the configured installation origin.
 * @param string $ticket Single-use sixty-four-character hexadecimal ticket committed by the cache-chain owner.
 * @return bool True only after the complete POST was written; false means unavailable configuration, transport or write. A write is not a worker-arrival receipt.
 */
function site_maintenance_fire_cache_chain(string $ticket): bool
{
    require_once __DIR__ . '/cache_lifecycle_storage.php';
    if (
        !cache_lifecycle_chain_runtime_available()
        || preg_match('/^[a-f0-9]{64}$/', $ticket) !== 1
    ) {
        return false;
    }
    return site_maintenance_fire_background_worker(false, $ticket);
}

/**
 * Dispatch one exclusive maintenance mode to the configured private worker.
 *
 * The visitor sends only a bounded handoff; it never waits for maintenance SQL.
 * @param bool $telemetryOnly True for telemetry admission; false for ticket-based workers.
 * @param string $ticket Private cache continuation ticket; empty for other worker modes.
 * @param string $updateTicket Private updater continuation ticket; empty for other worker modes.
 * @param string $mediaTicket Private attachment-count ticket; empty for other worker modes.
 * @param string $schedulerTicket Private central-scheduler ticket; empty for other modes.
 * @return bool True after the complete authenticated POST is written; not proof of worker arrival.
 */
function site_maintenance_fire_background_worker(
    bool $telemetryOnly,
    string $ticket = '',
    string $updateTicket = '',
    string $mediaTicket = '',
    string $schedulerTicket = '',
): bool {
    $updaterOnly = $updateTicket !== '';
    $mediaOnly = $mediaTicket !== '';
    $schedulerOnly = $schedulerTicket !== '';
    // Exactly one semantic mode is allowed; credentials cannot mix workers.
    $modes = (int) $telemetryOnly + (int) ($ticket !== '')
        + (int) $updaterOnly + (int) $mediaOnly + (int) $schedulerOnly;
    if (!function_exists('stream_socket_client') || $modes !== 1) {
        return false;
    }
    foreach ([$ticket, $updateTicket, $mediaTicket, $schedulerTicket] as $value) {
        if ($value !== '' && preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) {
            return false;
        }
    }
    // Preserve the updater's single-worker protection and admitted-visit
    // fallback. Media hops, like telemetry, return after one bounded slice
    // without waiting for another response or sleeping in a timer loop.
    if ($updaterOnly) {
        require_once __DIR__ . '/cache_lifecycle_storage.php';
        if (!cache_lifecycle_chain_runtime_available()) {
            return false;
        }
    }
    // Use the persisted installation origin, never an incoming Host header or
    // a caller-selected URL, so a public visit cannot redirect the secret.
    $base = rtrim((string) (cms_config()['base_url'] ?? ''), '/');
    $parts = parse_url($base);
    if (
        !is_array($parts)
        || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || preg_match('/[\x00-\x20\x7f]/', $base) === 1
    )
        return false;
    $host = (string) $parts['host'];
    $port = (int) ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80));
    if ($port < 1 || $port > 65535)
        return false;
    if ($schedulerOnly) {
        $payload = ['scheduler_ticket' => $schedulerTicket];
    } elseif ($mediaOnly) {
        $payload = ['media_ticket' => $mediaTicket];
    } elseif ($updaterOnly) {
        $payload = ['update_ticket' => $updateTicket];
    } else {
        $payload = $telemetryOnly
            ? ['telemetry_only' => 1]
            : ['cache_only' => 1, 'cache_ticket' => $ticket];
    }
    $body = http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
    $target =
        rtrim((string) ($parts['path'] ?? ''), '/')
        . '/index.php?page=site_maintenance_cron';
    $hostHeader =
        $host
        . (
            ($parts['scheme'] === 'https' && $port === 443)
            || ($parts['scheme'] === 'http' && $port === 80)
                ? ''
                : ':' . $port
        );
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $host,
        ],
    ]);
    // Bound each connection and the complete write admission.
    // Type: int. Units: seconds. Scope: one asynchronous maintenance handoff.
    // Consumers: stream connection, write timeout and write deadline. Rationale: a one-second limit prevents a stalled loopback from turning the public kickoff into a long network wait.
    $transportSeconds = 1;
    $socket = @stream_socket_client(
        ($parts['scheme'] === 'https' ? 'tls://' : 'tcp://')
            . $host
            . ':'
            . $port,
        $errorCode,
        $errorMessage,
        (float) $transportSeconds,
        STREAM_CLIENT_CONNECT,
        $context,
    );
    if (!is_resource($socket))
        return false;
    try {
        stream_set_timeout($socket, $transportSeconds);
        if ($schedulerOnly) {
            $agent = 'PHP-Gallery-Scheduler-Worker';
        } elseif ($mediaOnly) {
            $agent = 'PHP-Gallery-Media-Counts-Worker';
        } elseif ($updaterOnly) {
            $agent = 'PHP-Gallery-Update-Worker';
        } else {
            $agent = $telemetryOnly
                ? 'PHP-Gallery-Telemetry-Worker'
                : 'PHP-Gallery-Cache-Worker';
        }
        $request =
            'POST '
            . $target
            . " HTTP/1.1\r\nHost: "
            . $hostHeader
            . "\r\nX-Site-Maintenance-Token: "
            . site_maintenance_token()
            . "\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: "
            . strlen($body)
            . "\r\nUser-Agent: "
            . $agent
            . "\r\nConnection: close\r\n\r\n"
            . $body;
        $offset = 0;
        $deadline = microtime(true) + $transportSeconds;
        while ($offset < strlen($request) && microtime(true) < $deadline) {
            $written = @fwrite($socket, substr($request, $offset));
            if ($written === false || $written === 0)
                return false;
            $offset += $written;
        }
        return $offset === strlen($request);
    } finally {
        fclose($socket);
    }
}

/**
 * Load the existing cache owner for one token-authenticated server continuation.
 * @param string $ticket Exact private continuation ticket normalized by the HTTP controller.
 * @return array{ok:bool,queued:bool,reason:string,worked:bool} Cache-chain admission/dispatch evidence without secrets, paths or invented removal counters.
 */
function site_maintenance_cache_chain_run(string $ticket): array
{
    require_once __DIR__ . '/cache_lifecycle.php';
    return cache_lifecycle_chain_run($ticket);
}

/**
 * Finish the visible HTTP response before doing opportunistic background work when the server supports it.
 * @return bool True after a supported primitive finishes the response; false for CLI, unsupported runtimes or explicit finishing failure. The PHP worker remains occupied.
 */
function site_maintenance_finish_response_before_background_work(): bool
{
    static $finished = false;
    if ($finished || PHP_SAPI === 'cli') {
        return $finished;
    }

    if (function_exists('fastcgi_finish_request')) {
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'fastcgi_finish_request',
                'called',
            );
        $finished = @fastcgi_finish_request();
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'fastcgi_finish_request',
                'returned',
            );
        return $finished;
    }

    if (function_exists('litespeed_finish_request')) {
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'litespeed_finish_request',
                'called',
            );
        $finished = @litespeed_finish_request() !== false;
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'litespeed_finish_request',
                'returned',
            );
    }
    return $finished;
}

/**
 * Return whether this PHP runtime can conclusively detach background maintenance
 * from the visible HTTP response.
 *
 * Generic output-buffer flushing is not sufficient on many shared hosts: the
 * client connection remains owned by the PHP request until shutdown finishes.
 * Running a maintenance slice in that environment makes the first gallery
 * request after the trigger interval appear to hang.
 *
 * @return bool True when a supported response-finishing primitive is available.
 */
function site_maintenance_request_trigger_can_detach_response(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }

    return (
        function_exists('fastcgi_finish_request')
            || function_exists('litespeed_finish_request')
    );
}

/**
 * Return whether a maintenance result should immediately queue another safe web slice.
 *
 * @param array{ok?:bool,busy?:bool,has_more?:bool} $result Run status fields
 *     used to decide whether another web slice is safe.
 * @return bool True when the condition matches.
 */
function site_maintenance_should_chain_after_result(array $result): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }

    if (
        !site_maintenance_enabled()
        || !site_maintenance_request_trigger_enabled()
    ) {
        return false;
    }

    if (
        empty($result['ok'])
        || !empty($result['busy'])
        || empty($result['has_more'])
    ) {
        return false;
    }

    $schedule = site_maintenance_schedule_due_state();
    if (empty($schedule['within_window'])) {
        return false;
    }

    return (
        (int) ($schedule['seconds_until_window_end'] ?? 0)
            >= SITE_MAINTENANCE_MIN_CHAIN_SECONDS_LEFT
    );
}

/**
 * Queue the next web maintenance slice so a daily window can keep moving without another visitor.
 *
 * @return bool True when the condition matches.
 */
function site_maintenance_queue_next_chained_slice(): bool
{
    return site_maintenance_fire_web_cron_slice([
        'source' => 'maintenance_chain',
        'time_budget' => site_maintenance_time_budget_seconds(),
        'chain' => 1,
    ]);
}

/**
 * Register public media-count/telemetry/cache opportunities and Admin thumbnails.
 *
 * @param string $page Canonical route identifier.
 * @param callable(string):mixed|null $loadDependencies Optional reviewed kernel module loader for admitted shutdown work.
 * @return void Registers independent private media/telemetry handoffs and bounded cache opportunities; the Admin thumbnail fallback retains its eligibility.
 */
function site_maintenance_register_request_trigger(
    string $page,
    ?callable $loadDependencies = null,
): void {
    site_maintenance_register_attachment_usage_trigger($page, $loadDependencies);
    site_maintenance_register_telemetry_trigger($page);
    site_maintenance_register_cache_trigger($page, $loadDependencies);
    if (PHP_SAPI === 'cli') {
        return;
    }

    $method = strtoupper(
        (string) (request_data('server')['REQUEST_METHOD'] ?? 'GET'),
    );
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return;
    }

    if (
        !site_maintenance_route_allows_request_trigger($page)
        || !site_maintenance_request_trigger_can_detach_response()
        || !site_maintenance_request_trigger_due()
    ) {
        return;
    }

    if (function_exists(__NAMESPACE__
        . '\\admin_test_run_record_maintenance_event')) {
        admin_test_run_record_maintenance_event(
            'site_maintenance',
            'scheduled_after_response',
            ['source' => 'request_trigger_inline'],
        );
    }
    register_shutdown_function(static function () use (
        $loadDependencies,
    ): void {
        if (!site_maintenance_request_trigger_due()) {
            return;
        }

        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_record_maintenance_event')) {
            admin_test_run_record_maintenance_event(
                'site_maintenance',
                'execution_begin',
                ['source' => 'request_trigger_inline'],
            );
        }
        site_maintenance_mark_request_trigger_attempt();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        ignore_user_abort(true);
        site_maintenance_finish_response_before_background_work();
        if ($loadDependencies !== null) {
            $loadDependencies('site-maintenance-work');
        }
        site_maintenance_run([
            'source' => 'request_trigger_inline',
            'force' => false,
            'time_budget_seconds' => site_maintenance_time_budget_seconds(),
            'chain' => true,
        ]);
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_record_maintenance_event')) {
            admin_test_run_record_maintenance_event(
                'site_maintenance',
                'execution_end',
                ['source' => 'request_trigger_inline'],
            );
        }
    });
}

/**
 * Hand unfinished initial media counts to an independent private worker.
 *
 * @param string $page Canonical route; only public gallery HTML GETs qualify.
 * @param callable(string):mixed|null $loadDependencies Optional selective loader for the existing private-worker owner after a successful response.
 * @return void Registers a bounded handoff without reading media files or invoking other maintenance; completed installations do no further work.
 */
function site_maintenance_register_attachment_usage_trigger(
    string $page,
    ?callable $loadDependencies = null,
): void {
    if (
        PHP_SAPI === 'cli'
        || !in_array($page, ['home', 'gallery', 'smart_gallery'], true)
        || strtoupper(
            (string) (request_data('server')['REQUEST_METHOD'] ?? 'GET'),
        ) !== 'GET'
        || array_key_exists('preview', request_data('query'))
    ) {
        return;
    }
    try {
        // This passive gate avoids loading attachment workers on completed or
        // already leased installations. The locked service repeats admission.
        $state = json_decode(
            (string) app_setting('gallery_attachment_usage.background_state', ''),
            true,
        );
        if (
            is_array($state)
            && (
                ($state['status'] ?? '') === 'complete'
                || (int) ($state['queued_until'] ?? 0) > time()
                || (int) ($state['next_attempt_at'] ?? 0) > time()
            )
        ) {
            return;
        }
    } catch (Throwable) {
        // An unavailable settings store cannot change a public response.
        return;
    }
    register_shutdown_function(static function () use ($loadDependencies): void {
        $error = error_get_last();
        if (
            response_status_code() < 200
            || response_status_code() >= 300
            || $error !== null && in_array(
                $error['type'],
                [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR],
                true,
            )
        ) {
            return;
        }
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            site_maintenance_finish_response_before_background_work();
            if ($loadDependencies !== null) {
                $loadDependencies('site-maintenance-work');
            }
            gallery_attachment_usage_background_start(
                static fn(string $ticket): bool =>
                    site_maintenance_fire_background_worker(false, '', '', $ticket),
            );
        } catch (Throwable) {
            // A later visit recovers an unavailable handoff through its lease;
            // never claim completion or run the media scan in the visitor.
        }
    });
}

/**
 * Register a traffic-driven telemetry handoff independently of thumbnail windows.
 *
 * Only successful public HTML GETs may schedule one private server request.
 * Collection preferences and the worker's authoritative throttle remain owners.
 * @param string $page Canonical route; home, gallery and smart_gallery are admitted.
 * @return void Registers a shutdown handoff; never performs retention SQL in the visitor.
 */
function site_maintenance_register_telemetry_trigger(string $page): void
{
    if (
        PHP_SAPI === 'cli'
        || !in_array($page, ['home', 'gallery', 'smart_gallery'], true)
        || strtoupper(
            (string) (request_data('server')['REQUEST_METHOD'] ?? 'GET'),
        ) !== 'GET'
        || array_key_exists('preview', request_data('query'))
        || !feature_capability_effective_enabled('telemetry')
        || !telemetry_setting_enabled('telemetry_enabled', '0')
    ) {
        return;
    }
    register_shutdown_function(static function (): void {
        if (
            response_status_code() < 200
            || response_status_code() >= 300
            || error_get_last() !== null
            && in_array(
                error_get_last()['type'],
                [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR],
                true,
            )
        ) {
            return;
        }
        $lock = false;
        try {
            $root = defined('CACHE_LIFECYCLE_TEST_ROOT')
                ? (string) constant('CACHE_LIFECYCLE_TEST_ROOT')
                : dirname(__DIR__, 2);
            application_update_assert_safe_target(
                $root,
                'cache/site-maintenance/telemetry-trigger.lock',
                true,
            );
            application_update_assert_safe_target(
                $root,
                'cache/site-maintenance/telemetry-trigger.touch',
                true,
            );
            $directory = site_maintenance_cache_dir();
            $lock = @fopen($directory . '/telemetry-trigger.lock', 'c');
            if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            $touch = $directory . '/telemetry-trigger.touch';
            clearstatcache(true, $touch);
            $interval = max(
                1,
                (int) \Gallery\Core\cms_runtime_limit(
                    'telemetry.maintenance_retry_seconds',
                ),
            );
            if (
                is_file($touch)
                && (time() - (int) filemtime($touch)) < $interval
            ) {
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            site_maintenance_finish_response_before_background_work();
            // Throttle failed handoffs too: unavailable loopback must not add
            // a network attempt to every visitor. A later visit retries admission.
            if (@touch($touch)) {
                site_maintenance_fire_background_worker(true);
            }
        } catch (Throwable) {
            // Unavailable coordination or loopback must preserve the public HTML.
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    });
}

/**
 * Admit the private telemetry worker under central ownership and telemetry policy.
 * @param bool $force Bypass only the telemetry due threshold for an authenticated manual slice.
 * @return array{ok:bool,skipped?:bool,reason?:string,has_more?:bool,error?:string,rolled_up?:int,deleted?:array<string,int>,checkpoint?:?string} Bounded progress or a safe unavailable/disabled/busy result.
 */
function site_maintenance_telemetry_worker_run(bool $force = false): array
{
    try {
        if (
            !feature_capability_effective_enabled('telemetry')
            || !telemetry_setting_enabled('telemetry_enabled', '0')
        ) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'disabled'];
        }
        if (maintenance_center_model_mutation_owner(true) !== null) {
            return [
                'ok' => true,
                'skipped' => true,
                'reason' => 'central_maintenance_active',
            ];
        }
        return $force
            ? telemetry_run_maintenance(['force' => true])
            : telemetry_run_scheduled_maintenance();
    } catch (Throwable) {
        return [
            'ok' => false,
            'has_more' => true,
            'error' => 'maintenance_unavailable',
        ];
    }
}

/**
 * Observe foreground traffic without admitting cache work.
 * @param string $page Canonical HTML route; only existing public cache routes qualify.
 * @return array{handle:resource,held:bool,directory:string,root:string}|null Shared foreground lease and guarded paths, or null for excluded/unavailable traffic.
 */
function site_maintenance_cache_foreground_lease(string $page): ?array
{
    if (PHP_SAPI === 'cli'
        || !in_array($page, ['home', 'gallery', 'smart_gallery'], true)
        || strtoupper((string) (request_data('server')['REQUEST_METHOD'] ?? 'GET')) !== 'GET'
        || !feature_capability_effective_enabled('automatic_cache_cleanup')) {
        return null;
    }
    try {
        $root = defined('CACHE_LIFECYCLE_TEST_ROOT')
            ? (string) constant('CACHE_LIFECYCLE_TEST_ROOT')
            : dirname(__DIR__, 2);
        foreach (['visitor.lock', 'visitor-signal', 'visitor-attempt'] as $name) {
            application_update_assert_safe_target(
                $root, 'cache/site-maintenance/' . $name, true);
        }
        $directory = site_maintenance_cache_dir();
        $foreground = @fopen($directory . '/visitor.lock', 'c');
        if (!is_resource($foreground)) {
            return null;
        }
        @file_put_contents($directory . '/visitor-signal', (string) hrtime(true));
        $held = flock($foreground, LOCK_SH | LOCK_NB);
        return ['handle' => $foreground, 'held' => $held,
            'directory' => $directory, 'root' => $root];
    } catch (Throwable) {
        return null;
    }
}

/**
 * Retain foreground priority through rendering without registering a cache job.
 * @param string $page Canonical route of the central visitor lifecycle.
 * @return void Releases only its shared observation lease after the response; scheduler admission remains separate.
 */
function site_maintenance_register_foreground_observation(string $page): void
{
    $lease = site_maintenance_cache_foreground_lease($page);
    if ($lease === null) {
        return;
    }
    register_shutdown_function(static function () use ($lease): void {
        if ($lease['held']) {
            flock($lease['handle'], LOCK_UN);
        }
        fclose($lease['handle']);
    });
}

/**
 * Register a short public cache opportunity and leased server-chain startup independently of thumbnail scheduling.
 * @param string $page Canonical route identity; media, POST, HEAD and cron transports are excluded.
 * @param callable(string):mixed|null $loadDependencies Reviewed kernel loader invoked only after an admitted successful response.
 * @return void Retains a nonblocking foreground lease until shutdown, then optionally advances the existing cache owner and writes one bounded continuation request; failures never replace the page response.
 */
function site_maintenance_register_cache_trigger(
    string $page,
    ?callable $loadDependencies = null,
): void {
    $lease = site_maintenance_cache_foreground_lease($page);
    if ($lease === null) {
        return;
    }
    $foreground = $lease['handle'];
    $held = $lease['held'];
    $directory = $lease['directory'];
    $root = $lease['root'];
    try {
        register_shutdown_function(static function () use (
            $foreground,
            $held,
            $directory,
            $root,
            $loadDependencies,
        ): void {
            if ($held)
                flock($foreground, LOCK_UN);
            fclose($foreground);
            if (
                response_status_code() >= 400
                || error_get_last() !== null
                && in_array(
                    error_get_last()['type'],
                    [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR],
                    true,
                )
            )
                return;
            try {
                // Load the shared interval only inside an admitted shutdown
                // callback; unrelated routes and CLI probes need no cache owner.
                require_once __DIR__ . '/cache_lifecycle_storage.php';
                application_update_assert_safe_target(
                    $root,
                    'cache/site-maintenance/visitor-attempt',
                    true,
                );
                clearstatcache(true, $directory . '/visitor-attempt');
                // Throttle all visitors together; the worker repeats this check
                // under the scheduler lock to close concurrent admission races.
                if (
                    is_file($directory . '/visitor-attempt')
                    && (
                        time()
                        - (int) filemtime($directory . '/visitor-attempt')
                    ) < CACHE_LIFECYCLE_REFRESH_SECONDS
                )
                    return;
                if (session_status() === PHP_SESSION_ACTIVE)
                    session_write_close();
                $detached =
                    site_maintenance_request_trigger_can_detach_response();
                if ($detached) {
                    ignore_user_abort(true);
                    $detached =
                        site_maintenance_finish_response_before_background_work();
                }
                if ($loadDependencies !== null)
                    $loadDependencies('site-maintenance-work');
                else
                    require_once __DIR__ . '/cache_lifecycle.php';
                cache_lifecycle_visitor_run($detached);
                cache_lifecycle_chain_start();
            } catch (Throwable) {
                // Cache failure cannot replace authorized public HTML, leak a
                // private path, or bypass the chain's committed ticket lease.
            }
        });
    } catch (Throwable) {
        // Unavailable/unsafe coordination storage preserves the public response.
    }
}

/**
 * Run one cron-safe maintenance invocation.
 *
 * The caller should invoke this often, for example every five minutes. The
 * configured UTC time only decides when a new daily cycle may start. Active work
 * continues across later calls until all phases complete.
 *
 * @param array{force?:bool,source?:string,time_budget_seconds?:int,chain?:bool,cache_only?:bool,cache_run_id?:string,scheduler_task_only?:bool} $options Controls for one bounded owner call; cache_run_id correlates explicit manual cleanup diagnostics, while scheduler_task_only excludes unrelated telemetry/cache owners without changing thumbnail safety.
 * @return array{
 *   ok:bool,busy?:bool,skipped?:bool,done?:bool,has_more?:bool,reason?:string,
 *   status?:string,phase?:string,cycle_date?:string,forced?:bool,steps?:int,
 *   central_job_id?:int,central_phase?:string,continuation_queued?:bool,
 *   batch_results?:list<array{worked:bool,phase:string,processed_images?:int,
 *     seen_images?:int,created?:int,skipped?:int,failed?:int,deferred?:int,
 *     interrupted?:int,metadata_rows_refreshed?:int,metadata_rows_unchanged?:int,metadata_source_syncs?:int,
 *     duration_seconds?:float,cursor_image_id?:int,next_phase?:string,
 *     cleanup?:array<string,int>,cleanup_diagnostics?:array<string,array{
 *       ok:bool,error_code?:string,exception_class?:string,duration_ms?:int}>}>,
 *   state?:array{status:string,cycle_date:string,source:string,phase:string,
 *     window_paused_at:string,cursor_image_id:int,current_image_id:int,
 *     current_image_started_at:string,started_at:string,updated_at:string,
 *     finished_at:string,error_code:string,exception_class:string,
 *     last_step_at:string,last_step_summary:array<string,int|float|string|bool>,
 *     totals:array<string,int>,cleanup:array<string,int>,
 *     cleanup_diagnostics:array<string,array{ok:bool,error_code?:string,
 *       exception_class?:string,duration_ms?:int}>,
 *     thumbnail_metadata_start_snapshot:array<string,int|string|bool>,
 *     thumbnail_metadata_end_snapshot:array<string,int|string|bool>},
 *   schedule?:array{due:bool,within_window:bool,date:string,scheduled_at:string,
 *     window_ends_at:string,seconds_until:int,seconds_until_window_end:int},
 *   telemetry?:array{ok?:bool,skipped?:bool,reason?:string,error?:string,
 *     has_more?:bool,rolled_up?:int,deleted?:array<string,int>,checkpoint?:?string},
 *   cache_lifecycle?:array{ok:bool,value:CacheLifecycleCheckpoint|null,
 *     diagnostic:array<string,int|float|string|bool>},
 *   cache_gc?:array{ok:bool,value:array{ok:bool,skipped:bool,reason:string,
 *     done:bool,removed:int,bytes_removed:int,visited:int,blocked:bool,
 *     elapsed_ms:float,total_bytes_removed:int,next_due:int,failure_code:string,
 *     failure_operation:string,object_token:string}|null,
 *     diagnostic:array<string,int|float|string|bool>}
 * } Bounded progress, a safe disabled/busy/window skip, or an owner failure;
 *   optional cleanup evidence contains actual reclaimed counters only.
 */
function site_maintenance_run(array $options = []): array
{
    // Explicit workers load their owner; passive/public registration stays lightweight.
    require_once __DIR__ . '/cache_lifecycle.php';
    $force = !empty($options['force']);
    $chain = array_key_exists('chain', $options)
        ? !empty($options['chain'])
        : false;
    $taskOnly = !empty($options['scheduler_task_only']);
    if ($taskOnly && (!site_maintenance_enabled()
        || !site_maintenance_request_trigger_enabled())) {
        return ['ok' => true, 'skipped' => true, 'reason' => 'disabled'];
    }
    $cacheOnly = !empty($options['cache_only']);
    if ($cacheOnly)
        $chain = false;
    $cacheRunId = (string) ($options['cache_run_id'] ?? '');
    $source = trim((string) ($options['source'] ?? 'cron'));
    $requestedTimeBudgetSeconds = isset($options['time_budget_seconds'])
        ? max(1, min(120, (int) $options['time_budget_seconds']))
        : site_maintenance_time_budget_seconds();
    $timeBudgetSeconds = site_maintenance_effective_time_budget_seconds(
        $requestedTimeBudgetSeconds,
    );

    @set_time_limit(max(
        30,
        $timeBudgetSeconds + SITE_MAINTENANCE_RUNTIME_RESERVE_SECONDS,
    ));

    // A durable Maintenance Center job owns the installation-wide mutation claim
    // across browser-driven requests. Scheduled/manual legacy maintenance must
    // yield before telemetry or any other mutation slice begins.
    if ($cacheRunId !== '') {
        cache_cleanup_diagnostic_event($cacheRunId, 'central_claim_check');
    }
    $centralOwner = maintenance_center_model_mutation_owner();
    if (is_array($centralOwner)) {
        if ($cacheOnly && $source !== 'admin_cache_manual')
            cache_lifecycle_scheduler_deferred(
                $source,
                'central_maintenance_active',
            );
        return [
            'ok' => true,
            'busy' => true,
            'skipped' => true,
            'reason' => 'central_maintenance_active',
            'central_job_id' => max(0, (int) ($centralOwner['id'] ?? 0)),
            'central_phase' => (string) ($centralOwner['phase'] ?? ''),
        ];
    }

    // Retention has its own lock, throttle, checkpoint and failure evidence.
    // Run it even when thumbnail work is busy, failed or outside its time window.
    $telemetryStarted = microtime(true);
    $telemetry = !$taskOnly && !$cacheOnly
    && function_exists(__NAMESPACE__ . '\\telemetry_run_scheduled_maintenance')
        ? telemetry_run_scheduled_maintenance()
        : ['skipped' => true];
    $timeBudgetSeconds = max(
        1,
        $timeBudgetSeconds - (int) ceil(microtime(true) - $telemetryStarted),
    );
    $cacheCleanup = null;
    $cacheLifecycle = null;
    $siteLockEntered = false;
    $result = site_maintenance_with_lock(static function () use (
        $force,
        $source,
        $timeBudgetSeconds,
        $cacheOnly,
        $taskOnly,
        $cacheRunId,
        &$cacheCleanup,
        &$cacheLifecycle,
        &$siteLockEntered,
    ): array {
        $siteLockEntered = true;
        if ($cacheRunId !== '') {
            cache_cleanup_diagnostic_event($cacheRunId, 'lock_acquired', [
                'lock' => 'site_maintenance',
            ]);
        }
        // The central claim and this legacy worker lock also cover independent GC.
        // Run before thumbnail enable/window/completion checks, never on a public
        // rendering path. The owner adds its own updater-start lock and throttle.
        $cacheAllowed =
            in_array($source, ['admin_manual', 'admin_cache_manual'], true)
            || feature_capability_effective_enabled('automatic_cache_cleanup');
        if (
            !$taskOnly && $cacheAllowed
            && function_exists(__NAMESPACE__
                . '\\application_update_run_scheduled_cache_cleanup')
        ) {
            $cacheCleanup = site_maintenance_run_cleanup_operation(
                'updater_cache_gc',
                static fn(): array => application_update_run_scheduled_cache_cleanup(
                    $force,
                    $cacheRunId,
                ),
                ['source' => $source, 'cache_run_id' => $cacheRunId],
            );
        }
        if ($cacheOnly) {
            if ($source !== 'admin_cache_manual') {
                $cacheLifecycle = site_maintenance_run_cleanup_operation(
                    'cache_lifecycle',
                    static fn(): array => cache_lifecycle_scheduled_run(
                        $timeBudgetSeconds,
                        $source,
                    ),
                    ['source' => $source],
                );
            }
            return [
                'ok' => $cacheCleanup !== null || $cacheLifecycle !== null,
                'done' =>
                    (
                        $cacheCleanup === null
                        || !empty($cacheCleanup['value']['done'])
                    )
                        && (
                            $cacheLifecycle === null
                            || !empty($cacheLifecycle['value']['done'])
                        ),
                'skipped' =>
                    (
                        $cacheCleanup === null
                        || !empty($cacheCleanup['value']['skipped'])
                    )
                        && (
                            $cacheLifecycle === null
                            || ($cacheLifecycle['value']['skipped'] ?? false)
                            === true
                        ),
                'reason' => 'cache_only',
            ];
        }
        if (!$taskOnly) {
            $cacheLifecycle = site_maintenance_run_cleanup_operation(
                'cache_lifecycle',
                static fn(): array => cache_lifecycle_scheduled_slice($force),
                ['source' => $source],
            );
        }
        if (!site_maintenance_enabled() && !$force) {
            return [
                'ok' => true,
                'busy' => false,
                'skipped' => true,
                'reason' => 'maintenance_disabled',
                'enabled' => false,
            ];
        }

        $state = site_maintenance_state();
        $isRunning = (string) ($state['status'] ?? '') === 'running';
        $schedule = site_maintenance_schedule_due_state();
        $lastCompletedDate = trim((string) app_setting(
            SITE_MAINTENANCE_LAST_COMPLETED_DATE_SETTING,
            '',
        ));

        if (!$force && empty($schedule['within_window'])) {
            if ($isRunning && empty($state['window_paused_at'])) {
                $state['window_paused_at'] = now_sql();
                site_maintenance_save_state($state);
            }

            return [
                'ok' => true,
                'busy' => false,
                'skipped' => true,
                'has_more' => $isRunning,
                'reason' => $isRunning
                    ? 'outside_maintenance_window_active_cycle_paused'
                    : 'outside_maintenance_window',
                'enabled' => site_maintenance_enabled(),
                'scheduled_at_utc' => $schedule['scheduled_at'],
                'window_ends_at_utc' => $schedule['window_ends_at'],
                'seconds_until' => $schedule['seconds_until'],
                'last_completed_date' => $lastCompletedDate,
                'state' => $state ? site_maintenance_public_state($state) : [],
            ];
        }

        if (!$isRunning) {
            if (
                !$force
                && (
                    !$schedule['due']
                    || $lastCompletedDate === $schedule['date']
                )
            ) {
                return [
                    'ok' => true,
                    'busy' => false,
                    'skipped' => true,
                    'reason' => $lastCompletedDate === $schedule['date']
                        ? 'already_completed_today'
                        : 'not_due_yet',
                    'enabled' => site_maintenance_enabled(),
                    'scheduled_at_utc' => $schedule['scheduled_at'],
                    'window_ends_at_utc' => $schedule['window_ends_at'],
                    'seconds_until' => $schedule['seconds_until'],
                    'last_completed_date' => $lastCompletedDate,
                ];
            }

            $cycleDate = $force
                ? 'manual-' . gmdate('Y-m-d-His')
                : $schedule['date'];
            $state = site_maintenance_new_state($cycleDate, $source);
            site_maintenance_save_state($state);
            site_maintenance_log_event(
                'info',
                'site_maintenance.started',
                'Site maintenance cycle started.',
                [
                    'cycle_date' => $cycleDate,
                    'source' => $source,
                    'forced' => $force,
                    'batch_size' => site_maintenance_batch_size(),
                    'time_budget_seconds' => $timeBudgetSeconds,
                    'window_minutes' => site_maintenance_window_minutes(),
                    'window_ends_at_utc' => $schedule['window_ends_at'],
                    'php_max_execution_time' =>
                        site_maintenance_php_max_execution_seconds(),
                    'thumbnail_metadata_start_snapshot' => is_array(
                        $state['thumbnail_metadata_start_snapshot'] ?? null,
                    )
                        ? $state['thumbnail_metadata_start_snapshot']
                        : [],
                ],
            );
        } elseif (!empty($state['window_paused_at'])) {
            $state['window_paused_at'] = null;
            site_maintenance_save_state($state);
        }

        try {
            $result = site_maintenance_run_active_state(
                $state,
                $timeBudgetSeconds,
                $force,
            );
            site_maintenance_store_last_result($result);
            return $result;
        } catch (Throwable $exception) {
            $state['status'] = 'failed';
            $state['finished_at'] = now_sql();
            $state['error_code'] = 'maintenance_exception';
            $state['exception_class'] = get_class($exception);
            site_maintenance_save_state($state);
            $durationMs =
                site_maintenance_state_duration_seconds($state) * 1000;
            $failure = [
                'status' => 'failed',
                'occurred_at' => (string) $state['finished_at'],
                'cycle_date' => (string) ($state['cycle_date'] ?? ''),
                'source' => (string) ($state['source'] ?? ''),
                'operation' => (string) ($state['phase'] ?? 'maintenance'),
                'error_code' => 'maintenance_exception',
                'exception_class' => get_class($exception),
                'duration_ms' => $durationMs,
            ];
            site_maintenance_store_outcome(
                SITE_MAINTENANCE_LAST_FAILURE_SETTING,
                $failure,
            );
            $result = [
                'ok' => false,
                'busy' => false,
                'done' => false,
                'status' => 'failed',
                'error' => 'maintenance_exception',
                'state' => site_maintenance_public_state($state),
            ];
            site_maintenance_store_last_result($result);
            site_maintenance_log_event(
                'error',
                'site_maintenance.failed',
                'Site maintenance cycle failed.',
                [
                    'operation' => (string) ($state['phase'] ?? 'maintenance'),
                    'error_code' => 'maintenance_exception',
                    'exception_class' => get_class($exception),
                    'duration_ms' => $durationMs,
                ],
                ['severity' => 'error'],
            );
            return $result;
        }
    });

    if ($cacheRunId !== '' && $siteLockEntered) {
        cache_cleanup_diagnostic_event($cacheRunId, 'lock_released', [
            'lock' => 'site_maintenance',
        ]);
    }
    if ($cacheOnly && $source !== 'admin_cache_manual' && !$siteLockEntered)
        cache_lifecycle_scheduler_deferred($source, 'site_maintenance_busy');
    if (
        $cacheRunId !== ''
        && $cacheCleanup === null
        && empty($result['busy'])
    ) {
        $failureCode = $siteLockEntered
            ? 'worker_unavailable'
            : 'site_lock_open_failed';
        cache_cleanup_diagnostic_event($cacheRunId, 'failed', [
            'failure_code' => $failureCode,
        ]);
        $result['ok'] = false;
        $result['reason'] = $failureCode;
    }
    $result['telemetry'] = $telemetry;
    if ($cacheLifecycle !== null) {
        $result['cache_lifecycle'] = $cacheLifecycle;
        if (
            empty($cacheLifecycle['ok'])
            || empty($cacheLifecycle['value']['ok'])
        )
            $result['ok'] = false;
    }
    if ($cacheCleanup !== null) {
        $result['cache_gc'] = $cacheCleanup;
        if (empty($cacheCleanup['ok']) || empty($cacheCleanup['value']['ok'])) {
            $result['ok'] = false;
        }
    }
    if ($chain && site_maintenance_should_chain_after_result($result)) {
        $result['continuation_queued'] =
            site_maintenance_queue_next_chained_slice();
    }

    return $result;
}

/**
 * Continue the active maintenance state until the time budget is almost exhausted.
 *
 * @param array<string,mixed> $state Mutable maintenance checkpoint.
 * @param int $timeBudgetSeconds Time budget seconds value.
 * @param bool $forced Forced value.
 * @return array{ok:true,busy:false,skipped:false,done:bool,has_more:bool,status:string,phase:string,cycle_date:string,forced:bool,steps:int,batch_results:list<array<string,mixed>>,state:array<string,mixed>,schedule:array<string,mixed>} Bounded run result and public state snapshot.
 */
function site_maintenance_run_active_state(
    array $state,
    int $timeBudgetSeconds,
    bool $forced,
): array {
    $deadline = microtime(true) + max(1, $timeBudgetSeconds);
    $steps = 0;
    $batchResults = [];

    while (site_maintenance_has_runtime($deadline)) {
        $steps++;
        $stepResult = site_maintenance_run_one_step($state, $deadline);
        $batchResults[] = $stepResult;

        if ((string) ($state['status'] ?? '') !== 'running') {
            break;
        }
        if (empty($stepResult['worked'])) {
            break;
        }
    }

    $done = (string) ($state['status'] ?? '') === 'complete';
    $result = [
        'ok' => true,
        'busy' => false,
        'skipped' => false,
        'done' => $done,
        'has_more' => !$done,
        'status' => (string) ($state['status'] ?? 'running'),
        'phase' => (string) ($state['phase'] ?? ''),
        'cycle_date' => (string) ($state['cycle_date'] ?? ''),
        'forced' => $forced,
        'steps' => $steps,
        'batch_results' => array_slice($batchResults, -5),
        'state' => site_maintenance_public_state($state),
        'schedule' => site_maintenance_schedule_due_state(),
    ];

    if ($done) {
        $cycleDate = (string) ($state['cycle_date'] ?? '');
        if ($cycleDate !== '' && !str_starts_with($cycleDate, 'manual-')) {
            $completionSchedule = site_maintenance_schedule_due_state();
            $completionDate = (string) (
                $completionSchedule['date'] ?? $cycleDate
            );
            set_app_setting(
                SITE_MAINTENANCE_LAST_COMPLETED_DATE_SETTING,
                $completionDate !== '' ? $completionDate : $cycleDate,
            );
        }
        set_app_setting(SITE_MAINTENANCE_LAST_COMPLETED_AT_SETTING, now_sql());
        thumbnail_maintenance_summary_cache_clear();
        $state['thumbnail_metadata_end_snapshot'] = function_exists(
            'Gallery\\Services\\thumbnail_metadata_storage_snapshot',
        )
            ? thumbnail_metadata_storage_snapshot()
            : [];
        site_maintenance_save_state($state);
        site_maintenance_log_event(
            'info',
            'site_maintenance.completed',
            'Site maintenance cycle completed.',
            [
                'cycle_date' => $cycleDate,
                'state' => site_maintenance_public_state($state),
                'duration_from_state_seconds' =>
                    site_maintenance_state_duration_seconds($state),
            ],
        );
        site_maintenance_store_outcome(SITE_MAINTENANCE_LAST_SUCCESS_SETTING, [
            'status' => 'completed',
            'occurred_at' => (string) ($state['finished_at'] ?? now_sql()),
            'cycle_date' => $cycleDate,
            'source' => (string) ($state['source'] ?? ''),
            'operation' => 'site_maintenance_cycle',
            'duration_ms' =>
                site_maintenance_state_duration_seconds($state) * 1000,
        ]);
    }

    return $result;
}

/**
 * Run one persisted maintenance step and mutate the supplied state.
 *
 * @param array<string,mixed> $state Mutable maintenance checkpoint.
 * @param float $deadline Deadline value.
 * @return array{worked:false,phase:string}|array{worked:bool,phase:string,cleanup:array<string,mixed>,cleanup_diagnostics:array<string,mixed>}|array{worked:true,phase:string,processed_images:0,seen_images:0,next_phase:string}|array{worked:bool,phase:string,processed_images:int,seen_images:int,created:int,skipped:int,failed:int,deferred:int,interrupted:int,metadata_rows_refreshed:int,metadata_rows_unchanged:int,metadata_source_syncs:int,duration_seconds:float,cursor_image_id:int} Progress for one thumbnail or cleanup step.
 */
function site_maintenance_run_one_step(array &$state, float $deadline): array
{
    $phase = (string) ($state['phase'] ?? 'thumbnails');
    if ($phase === 'thumbnails') {
        return site_maintenance_process_thumbnail_step($state, $deadline);
    }

    if ($phase === 'cleanups') {
        $result = site_maintenance_process_cleanup_step($state, $deadline);
        site_maintenance_save_state($state);
        return $result;
    }

    $state['status'] = 'complete';
    $state['finished_at'] = now_sql();
    site_maintenance_save_state($state);
    return ['worked' => false, 'phase' => 'complete'];
}

/**
 * Process a bounded thumbnail check and repair step.
 *
 * @param array<string,mixed> $state Mutable maintenance checkpoint.
 * @param float $deadline Deadline value.
 * @return array{worked:true,phase:string,processed_images:0,seen_images:0,next_phase:string}|array{worked:bool,phase:string,processed_images:int,seen_images:int,created:int,skipped:int,failed:int,deferred:int,interrupted:int,metadata_rows_refreshed:int,metadata_rows_unchanged:int,metadata_source_syncs:int,duration_seconds:float,cursor_image_id:int} Thumbnail scan progress or phase-transition marker.
 */
function site_maintenance_process_thumbnail_step(
    array &$state,
    float $deadline,
): array {
    site_maintenance_record_interrupted_thumbnail_attempt($state);

    $cursorImageId = max(0, (int) ($state['cursor_image_id'] ?? 0));
    $batchSize = site_maintenance_batch_size();
    $images = site_maintenance_model_source_images_after_id(
        $cursorImageId,
        $batchSize,
    );

    if (!$images) {
        $state['phase'] = 'cleanups';
        $state['cursor_image_id'] = 0;
        $state['current_image_id'] = 0;
        $state['current_image_started_at'] = null;
        site_maintenance_save_state($state);
        site_maintenance_log_event(
            'info',
            'site_maintenance.thumbnails_checked',
            'Site maintenance thumbnail scan finished.',
            [
                'cycle_date' => (string) ($state['cycle_date'] ?? ''),
                'totals' => is_array($state['totals'] ?? null)
                    ? $state['totals']
                    : site_maintenance_empty_totals(),
                'thumbnail_metadata_snapshot' => function_exists(
                    'Gallery\\Services\\thumbnail_metadata_storage_snapshot',
                )
                    ? thumbnail_metadata_storage_snapshot()
                    : [],
            ],
        );
        return [
            'worked' => true,
            'phase' => 'thumbnails',
            'processed_images' => 0,
            'seen_images' => 0,
            'next_phase' => 'cleanups',
        ];
    }

    $totals = is_array($state['totals'] ?? null)
        ? $state['totals']
        : site_maintenance_empty_totals();
    $galleryCache = [];
    $step = site_maintenance_empty_totals();
    $stepStartedAt = microtime(true);
    $stepImageIds = [];

    foreach ($images as $image) {
        if (!site_maintenance_has_runtime($deadline)) {
            break;
        }

        $imageId = (int) ($image['id'] ?? 0);
        if ($imageId <= 0) {
            continue;
        }
        $stepImageIds[] = $imageId;

        // These snapshots let runtime pauses retry the same image in the next slice.
        $previousCursorImageId = (int) ($state['cursor_image_id'] ?? 0);
        $totalsBeforeImage = $totals;
        $stepBeforeImage = $step;
        $galleryId = (int) ($image['gallery_id'] ?? 0);
        if (!array_key_exists($galleryId, $galleryCache)) {
            $galleryCache[$galleryId] = $galleryId > 0
                ? find_gallery($galleryId)
                : null;
        }

        $state['cursor_image_id'] = max(
            (int) ($state['cursor_image_id'] ?? 0),
            $imageId,
        );
        $state['current_image_id'] = $imageId;
        $state['current_image_started_at'] = now_sql();
        $totals['images_seen'] = (int) ($totals['images_seen'] ?? 0) + 1;
        $step['images_seen'] = (int) ($step['images_seen'] ?? 0) + 1;
        $state['totals'] = $totals;
        site_maintenance_save_state($state);

        if (!$galleryCache[$galleryId]) {
            $message =
                'Gallery row was not found for image id ' . $imageId . '.';
            $totals['failed'] = (int) ($totals['failed'] ?? 0) + 1;
            $step['failed'] = (int) ($step['failed'] ?? 0) + 1;
            $totals['errors'] = site_maintenance_append_error(
                (array) ($totals['errors'] ?? []),
                $message,
            );
            $step['errors'] = site_maintenance_append_error(
                (array) ($step['errors'] ?? []),
                $message,
            );
            site_maintenance_finish_current_image($state, $totals);
            continue;
        }

        $status = thumbnail_maintenance_status(
            $image,
            $galleryCache[$galleryId],
        );
        $required = max(0, (int) ($status['required'] ?? 0));
        $missing = max(0, (int) ($status['missing'] ?? 0));
        $validVariants = max(0, $required - $missing);
        $invalidDeleted = max(
            0,
            (int) ($status['invalid_geometry_deleted'] ?? 0),
        );

        $metadataRowsWritten = (int) ($status['metadata_rows_written'] ?? 0);
        $metadataRowsUnchanged = (int) ($status['metadata_rows_unchanged'] ?? 0);
        $metadataSourceSyncs = (int) ($status['metadata_source_syncs'] ?? 0);
        $totals['webp_skipped'] =
            (int) ($totals['webp_skipped'] ?? 0)
            + (int) ($status['webp_skipped'] ?? 0);
        $totals['invalid_geometry_deleted'] =
            (int) ($totals['invalid_geometry_deleted'] ?? 0) + $invalidDeleted;
        $totals['metadata_rows_refreshed'] =
            (int) ($totals['metadata_rows_refreshed'] ?? 0)
            + $metadataRowsWritten;
        $totals['metadata_rows_unchanged'] =
            (int) ($totals['metadata_rows_unchanged'] ?? 0)
            + $metadataRowsUnchanged;
        $totals['metadata_source_syncs'] =
            (int) ($totals['metadata_source_syncs'] ?? 0)
            + $metadataSourceSyncs;
        $step['webp_skipped'] =
            (int) ($step['webp_skipped'] ?? 0)
            + (int) ($status['webp_skipped'] ?? 0);
        $step['invalid_geometry_deleted'] =
            (int) ($step['invalid_geometry_deleted'] ?? 0) + $invalidDeleted;
        $step['metadata_rows_refreshed'] =
            (int) ($step['metadata_rows_refreshed'] ?? 0)
            + $metadataRowsWritten;
        $step['metadata_rows_unchanged'] =
            (int) ($step['metadata_rows_unchanged'] ?? 0)
            + $metadataRowsUnchanged;
        $step['metadata_source_syncs'] =
            (int) ($step['metadata_source_syncs'] ?? 0) + $metadataSourceSyncs;

        if ($missing <= 0) {
            $totals['thumbs_skipped'] =
                (int) ($totals['thumbs_skipped'] ?? 0) + $validVariants;
            $step['thumbs_skipped'] =
                (int) ($step['thumbs_skipped'] ?? 0) + $validVariants;
            site_maintenance_finish_current_image($state, $totals);
            continue;
        }

        $totals['images_with_repairs_needed'] =
            (int) ($totals['images_with_repairs_needed'] ?? 0) + 1;
        $totals['variants_missing_or_invalid'] =
            (int) ($totals['variants_missing_or_invalid'] ?? 0) + $missing;
        $step['images_with_repairs_needed'] =
            (int) ($step['images_with_repairs_needed'] ?? 0) + 1;
        $step['variants_missing_or_invalid'] =
            (int) ($step['variants_missing_or_invalid'] ?? 0) + $missing;

        $repairDecision = site_maintenance_thumbnail_repair_decision(
            $image,
            $galleryCache[$galleryId],
            $deadline,
            (string) ($state['source'] ?? ''),
        );
        if (empty($repairDecision['allowed'])) {
            if (
                (string) ($repairDecision['reason'] ?? '')
                === 'not_enough_runtime_left'
            ) {
                $totals = $totalsBeforeImage;
                $step = $stepBeforeImage;
                array_pop($stepImageIds);
                $state['cursor_image_id'] = $previousCursorImageId;
                $state['current_image_id'] = 0;
                $state['current_image_started_at'] = null;
                $state['totals'] = $totals;
                site_maintenance_save_state($state);
                break;
            }
            $message =
                'Deferred thumbnail repair for image id '
                . $imageId
                . ': '
                . (string) ($repairDecision['reason'] ?? 'not_allowed');
            $totals['images_deferred'] =
                (int) ($totals['images_deferred'] ?? 0) + 1;
            $totals['thumbs_skipped'] =
                (int) ($totals['thumbs_skipped'] ?? 0) + $validVariants;
            $step['images_deferred'] =
                (int) ($step['images_deferred'] ?? 0) + 1;
            $step['thumbs_skipped'] =
                (int) ($step['thumbs_skipped'] ?? 0) + $validVariants;
            $totals['errors'] = site_maintenance_append_error(
                (array) ($totals['errors'] ?? []),
                $message,
            );
            $step['errors'] = site_maintenance_append_error(
                (array) ($step['errors'] ?? []),
                $message,
            );
            site_maintenance_finish_current_image($state, $totals);
            continue;
        }

        $result = create_image_thumbnails_result(
            $image,
            $galleryCache[$galleryId],
            null,
            [
                'prefer_imagick_webp_exif' => false,
            ],
        );

        $totals['images_processed'] =
            (int) ($totals['images_processed'] ?? 0) + 1;
        $totals['thumbs_created'] =
            (int) ($totals['thumbs_created'] ?? 0)
            + (int) ($result['created'] ?? 0);
        $totals['thumbs_skipped'] =
            (int) ($totals['thumbs_skipped'] ?? 0)
            + (int) ($result['skipped'] ?? 0);
        $totals['webp_skipped'] =
            (int) ($totals['webp_skipped'] ?? 0)
            + (int) ($result['webp_skipped'] ?? 0);
        $totals['failed'] =
            (int) ($totals['failed'] ?? 0) + (int) ($result['failed'] ?? 0);
        $totals['invalid_geometry_deleted'] =
            (int) ($totals['invalid_geometry_deleted'] ?? 0)
            + (int) ($result['invalid_geometry_deleted'] ?? 0);

        $step['images_processed'] = (int) ($step['images_processed'] ?? 0) + 1;
        $step['thumbs_created'] =
            (int) ($step['thumbs_created'] ?? 0)
            + (int) ($result['created'] ?? 0);
        $step['thumbs_skipped'] =
            (int) ($step['thumbs_skipped'] ?? 0)
            + (int) ($result['skipped'] ?? 0);
        $step['webp_skipped'] =
            (int) ($step['webp_skipped'] ?? 0)
            + (int) ($result['webp_skipped'] ?? 0);
        $step['failed'] =
            (int) ($step['failed'] ?? 0) + (int) ($result['failed'] ?? 0);
        $step['invalid_geometry_deleted'] =
            (int) ($step['invalid_geometry_deleted'] ?? 0)
            + (int) ($result['invalid_geometry_deleted'] ?? 0);

        foreach ((array) ($result['errors'] ?? []) as $error) {
            $totals['errors'] = site_maintenance_append_error(
                (array) ($totals['errors'] ?? []),
                (string) $error,
            );
            $step['errors'] = site_maintenance_append_error(
                (array) ($step['errors'] ?? []),
                (string) $error,
            );
        }

        site_maintenance_finish_current_image($state, $totals);
    }

    $step['duration_seconds'] = round(microtime(true) - $stepStartedAt, 4);
    $step['image_ids'] = $stepImageIds;
    $state['totals'] = $totals;
    $state['last_step_at'] = now_sql();
    $state['last_step_summary'] = site_maintenance_step_summary(
        $step,
        (int) ($state['cursor_image_id'] ?? 0),
    );
    $now = time();
    $previousSummary = (int) ($state['last_progress_summary_at'] ?? 0);
    $startedAt = strtotime((string) ($state['started_at'] ?? '') . ' UTC');
    $progressDue = (int) ($step['images_seen'] ?? 0) > 0
        && $now - max($previousSummary, $startedAt ?: $now) >= SITE_MAINTENANCE_SUMMARY_INTERVAL_SECONDS;
    if ($progressDue) {
        $state['last_progress_summary_at'] = $now;
    }
    site_maintenance_save_state($state);

    if ($progressDue) {
        site_maintenance_log_event(
            'info',
            'site_maintenance.progress_summary',
            'Site maintenance checkpointed thumbnail progress.',
            [
                'cycle_date' => (string) ($state['cycle_date'] ?? ''),
                'images_checked' => (int) ($totals['images_seen'] ?? 0),
                'images_processed' => (int) ($totals['images_processed'] ?? 0),
                'thumbnails_created' => (int) ($totals['thumbs_created'] ?? 0),
                'invalid_thumbnails_removed' => (int) ($totals['invalid_geometry_deleted'] ?? 0),
                'metadata_rows_refreshed' => (int) ($totals['metadata_rows_refreshed'] ?? 0),
                'metadata_rows_unchanged' => (int) ($totals['metadata_rows_unchanged'] ?? 0),
                'duration_seconds' => $now - ($startedAt ?: $now),
            ],
        );
    }

    if ((int) ($step['failed'] ?? 0) > 0) {
        site_maintenance_log_event(
            'warning',
            'site_maintenance.thumbnail_slice_failed',
            'Site maintenance encountered thumbnail failures.',
            [
                'cycle_date' => (string) ($state['cycle_date'] ?? ''),
                'step' => $state['last_step_summary'],
            ],
        );
    }

    $worked = (int) ($step['images_seen'] ?? 0) > 0;

    return [
        'worked' => $worked,
        'phase' => 'thumbnails',
        'processed_images' => (int) ($step['images_processed'] ?? 0),
        'seen_images' => (int) ($step['images_seen'] ?? 0),
        'created' => (int) ($step['thumbs_created'] ?? 0),
        'skipped' => (int) ($step['thumbs_skipped'] ?? 0),
        'failed' => (int) ($step['failed'] ?? 0),
        'deferred' => (int) ($step['images_deferred'] ?? 0),
        'interrupted' => (int) ($step['images_interrupted'] ?? 0),
        'metadata_rows_refreshed' => (int) (
            $step['metadata_rows_refreshed'] ?? 0
        ),
        'metadata_rows_unchanged' => (int) ($step['metadata_rows_unchanged'] ?? 0),
        'metadata_source_syncs' => (int) ($step['metadata_source_syncs'] ?? 0),
        'duration_seconds' => (float) ($step['duration_seconds'] ?? 0.0),
        'cursor_image_id' => (int) ($state['cursor_image_id'] ?? 0),
    ];
}

/**
 * Clear the current image marker after one image was safely checked.
 *
 * @param array<string,mixed> $state Mutable maintenance checkpoint.
 * @param array{images_seen?:int,images_processed?:int,images_interrupted?:int,images_with_repairs_needed?:int,images_deferred?:int,thumbs_created?:int,thumbs_skipped?:int,variants_missing_or_invalid?:int,webp_skipped?:int,failed?:int,invalid_geometry_deleted?:int,metadata_rows_refreshed?:int,metadata_rows_unchanged?:int,metadata_source_syncs?:int,errors?:list<string>} $totals Current accumulated counters.
 * @return void
 */
function site_maintenance_finish_current_image(
    array &$state,
    array $totals,
): void {
    $state['current_image_id'] = 0;
    $state['current_image_started_at'] = null;
    $state['totals'] = $totals;
    site_maintenance_save_state($state);
}

/**
 * Return a compact summary for the last thumbnail step.
 *
 * @param array{images_seen?:int,images_processed?:int,images_with_repairs_needed?:int,variants_missing_or_invalid?:int,thumbs_created?:int,thumbs_skipped?:int,invalid_geometry_deleted?:int,metadata_rows_refreshed?:int,metadata_rows_unchanged?:int,metadata_source_syncs?:int,images_deferred?:int,failed?:int,duration_seconds?:int|float,image_ids?:list<int>} $step Thumbnail maintenance step counters and observed image IDs.
 * @param int $cursorImageId Last committed image cursor.
 * @return array{images_checked:int,repair_attempts:int,repairs_needed:int,variants_missing_or_invalid:int,thumbnails_created:int,valid_thumbnails_reused:int,invalid_thumbnails_removed:int,metadata_rows_refreshed:int,metadata_rows_unchanged:int,metadata_source_syncs:int,deferred_images:int,failed_images:int,duration_seconds:float,image_id_range:list<int>,cursor_image_id:int} Compact counters and observed image range for the step.
 */
function site_maintenance_step_summary(array $step, int $cursorImageId): array
{
    return [
        'images_checked' => (int) ($step['images_seen'] ?? 0),
        'repair_attempts' => (int) ($step['images_processed'] ?? 0),
        'repairs_needed' => (int) ($step['images_with_repairs_needed'] ?? 0),
        'variants_missing_or_invalid' => (int) (
            $step['variants_missing_or_invalid'] ?? 0
        ),
        'thumbnails_created' => (int) ($step['thumbs_created'] ?? 0),
        'valid_thumbnails_reused' => (int) ($step['thumbs_skipped'] ?? 0),
        'invalid_thumbnails_removed' => (int) (
            $step['invalid_geometry_deleted'] ?? 0
        ),
        'metadata_rows_refreshed' => (int) (
            $step['metadata_rows_refreshed'] ?? 0
        ),
        'metadata_rows_unchanged' => (int) ($step['metadata_rows_unchanged'] ?? 0),
        'metadata_source_syncs' => (int) ($step['metadata_source_syncs'] ?? 0),
        'deferred_images' => (int) ($step['images_deferred'] ?? 0),
        'failed_images' => (int) ($step['failed'] ?? 0),
        'duration_seconds' => (float) ($step['duration_seconds'] ?? 0.0),
        'image_id_range' => !empty($step['image_ids'])
            ? [min($step['image_ids']), max($step['image_ids'])]
            : [],
        'cursor_image_id' => $cursorImageId,
    ];
}

/**
 * Return whether one maintenance source should attempt full thumbnail repairs.
 *
 * @param string $source Source value.
 * @return bool True when the condition matches.
 */
function site_maintenance_source_allows_full_thumbnail_repair(string $source): bool
{
    $source = strtolower(trim($source));
    return in_array(
        $source,
        [
            'cli_cron',
            'web_cron',
            'request_trigger',
            'request_trigger_inline',
            'maintenance_chain',
        ],
        true,
    );
}

/**
 * Decide whether a missing thumbnail repair may be attempted in this process.
 *
 * @param array{relative_path?:string,filename?:string} $image Source image
 *     path fields used by repair policy.
 * @param array{folder_path:string} $gallery Owning gallery path used to
 *     resolve the source file.
 * @param float $deadline Deadline value.
 * @param string $source Source value.
 * @return array{allowed:bool,reason:string,source_bytes:int,pixels:int} Structured result data for the caller.
 */
function site_maintenance_thumbnail_repair_decision(
    array $image,
    array $gallery,
    float $deadline,
    string $source = '',
): array {
    if (!site_maintenance_has_web_repair_runtime($deadline)) {
        return [
            'allowed' => false,
            'reason' => 'not_enough_runtime_left',
            'source_bytes' => 0,
            'pixels' => 0,
        ];
    }

    if (PHP_SAPI === 'cli') {
        return [
            'allowed' => true,
            'reason' => 'cli_runner',
            'source_bytes' => 0,
            'pixels' => 0,
        ];
    }

    $fullRepairSource =
        site_maintenance_source_allows_full_thumbnail_repair($source);

    try {
        $sourcePath = image_abs_path($image, $gallery);
    } catch (Throwable) {
        return [
            'allowed' => false,
            'reason' => 'source_path_unavailable',
            'source_bytes' => 0,
            'pixels' => 0,
        ];
    }

    if (!is_file($sourcePath)) {
        return [
            'allowed' => false,
            'reason' => 'source_file_missing',
            'source_bytes' => 0,
            'pixels' => 0,
        ];
    }

    $sourceBytes = (int) (filesize($sourcePath) ?: 0);
    $info = @getimagesize($sourcePath);
    $sourcePixels = is_array($info)
        ? max(0, (int) ($info[0] ?? 0) * (int) ($info[1] ?? 0))
        : 0;

    if (image_uses_dng_display_derivatives($image)) {
        if ($fullRepairSource) {
            return [
                'allowed' => true,
                'reason' => 'scheduled_dng_repair_allowed',
                'source_bytes' => $sourceBytes,
                'pixels' => $sourcePixels,
            ];
        }
        return [
            'allowed' => false,
            'reason' => 'dng_repair_requires_scheduled_or_cli_maintenance',
            'source_bytes' => $sourceBytes,
            'pixels' => $sourcePixels,
        ];
    }

    if ($fullRepairSource) {
        return [
            'allowed' => true,
            'reason' => 'scheduled_repair_allowed',
            'source_bytes' => $sourceBytes,
            'pixels' => $sourcePixels,
        ];
    }

    if ($sourceBytes > SITE_MAINTENANCE_WEB_REPAIR_MAX_BYTES) {
        return [
            'allowed' => false,
            'reason' => 'source_file_too_large_for_web_repair',
            'source_bytes' => $sourceBytes,
            'pixels' => $sourcePixels,
        ];
    }

    if ($sourcePixels > SITE_MAINTENANCE_WEB_REPAIR_MAX_PIXELS) {
        return [
            'allowed' => false,
            'reason' => 'source_dimensions_too_large_for_web_repair',
            'source_bytes' => $sourceBytes,
            'pixels' => $sourcePixels,
        ];
    }

    return [
        'allowed' => true,
        'reason' => 'web_repair_allowed',
        'source_bytes' => $sourceBytes,
        'pixels' => $sourcePixels,
    ];
}

/**
 * Convert a previously fatal thumbnail attempt into a recorded failure and move on.
 *
 * @param array<string,mixed> $state Mutable maintenance checkpoint.
 * @return void
 */
function site_maintenance_record_interrupted_thumbnail_attempt(array &$state): void
{
    $currentImageId = (int) ($state['current_image_id'] ?? 0);
    if ($currentImageId <= 0) {
        return;
    }

    $totals = is_array($state['totals'] ?? null)
        ? $state['totals']
        : site_maintenance_empty_totals();
    $message =
        'Previous thumbnail maintenance attempt was interrupted while processing image id '
        . $currentImageId
        . '. The cursor was advanced so the daily cycle cannot get stuck on one hazardous file.';
    $totals['failed'] = (int) ($totals['failed'] ?? 0) + 1;
    $totals['images_interrupted'] =
        (int) ($totals['images_interrupted'] ?? 0) + 1;
    $totals['errors'] = site_maintenance_append_error(
        (array) ($totals['errors'] ?? []),
        $message,
    );

    $state['totals'] = $totals;
    $state['current_image_id'] = 0;
    $state['current_image_started_at'] = null;
    site_maintenance_save_state($state);
}

/**
 * Run lightweight cleanup tasks after thumbnail processing finishes.
 *
 * @param array<string,mixed> $state Maintenance checkpoint with source, phase, totals and cleanup diagnostics, updated in place.
 * @param float $deadline Caller deadline in microtime seconds; registered cleanup owners retain their own bounded admission budgets.
 * @return array{worked:bool,phase:string,cleanup:array<string,mixed>,cleanup_diagnostics:array<string,mixed>} Completed owner outcomes and safe diagnostics; automatic OFF skips cache payload owners while explicit Admin work and unrelated maintenance remain available.
 */
function site_maintenance_process_cleanup_step(
    array &$state,
    float $deadline,
): array {
    unset($deadline); // Cleanup callbacks own their own bounded work limits.
    $cleanup = [];
    $diagnostics = [];
    $cacheAllowed =
        ($state['source'] ?? '') === 'admin_manual'
        || feature_capability_effective_enabled('automatic_cache_cleanup');

    $run = static function (string $operation, callable $callback) use (
        &$cleanup,
        &$diagnostics,
        $state,
    ): void {
        $result = site_maintenance_run_cleanup_operation(
            $operation,
            $callback,
            $state,
        );
        $diagnostics[$operation] = $result['diagnostic'];
        $cleanup[$operation] = !empty($result['ok'])
            ? $result['value']
            : 'failed';
    };

    if (
        $cacheAllowed
        && function_exists(__NAMESPACE__ . '\cleanup_download_manifest_cache')
    ) {
        $run('download_manifests', static fn(): array => cleanup_download_manifest_cache());
    }

    if (
        $cacheAllowed
        && function_exists(__NAMESPACE__
            . '\cleanup_legacy_download_artifact_cache')
    ) {
        $run('legacy_download_artifacts', static fn(): array => cleanup_legacy_download_artifact_cache());
    }

    if (
        $cacheAllowed
        && function_exists(__NAMESPACE__ . '\\cleanup_expired_zip_cache')
    ) {
        $run('zip_cache', static fn(): array => cleanup_expired_zip_cache());
    }

    if (function_exists('Gallery\Services\auth_throttle_cleanup')) {
        $run('auth_rate_limits', static function (): string {
            auth_throttle_cleanup();
            return 'cleaned';
        });
    }

    if (
        function_exists(__NAMESPACE__
            . '\auth_account_cleanup_password_reset_tokens')
        && function_exists(__NAMESPACE__ . '\auth_password_reset_schema_status')
        && function_exists(__NAMESPACE__ . '\auth_schema_assert_known')
        && function_exists(__NAMESPACE__ . '\schema_inspection_is_available')
    ) {
        $run('password_reset_tokens', static function (): string {
            $passwordResetSchemaStatus = auth_password_reset_schema_status();
            auth_schema_assert_known(
                $passwordResetSchemaStatus,
                'auth_password_reset',
            );
            if (!schema_inspection_is_available($passwordResetSchemaStatus)) {
                return 'schema_missing';
            }
            auth_account_cleanup_password_reset_tokens();
            return 'cleaned';
        });
    }

    if (function_exists(
        'Gallery\Services\viewer_security_maintenance_cleanup',
    )) {
        $run('viewer_security', static fn(): array => viewer_security_maintenance_cleanup());
    }

    if (function_exists(
        'Gallery\Services\reconcile_gallery_trash_transitional_entries',
    )) {
        // Recover deterministic stale PREPARING/RESTORING/PURGING operations before
        // selecting new expired entries. Ambiguous states fail closed as BROKEN.
        $run('gallery_trash_reconciliation', static fn(): array => reconcile_gallery_trash_transitional_entries(
            min(100, max(1, gallery_trash_purge_batch_size())),
        ));
    }

    if (function_exists('Gallery\Services\purge_expired_gallery_trash')) {
        // Trashed galleries are destroyed only after their configured retention
        // window. The work is bounded per slice and each candidate is atomically claimed.
        $run('gallery_trash', static fn(): array => purge_expired_gallery_trash());
    }

    // Telemetry now runs independently before the site-maintenance lock/thumbnail phase.

    if (
        function_exists('Gallery\Services\thumbnail_metadata_schema_ready')
        && thumbnail_metadata_schema_ready()
    ) {
        $run('thumbnail_metadata_orphans_deleted', static fn(): int => site_maintenance_delete_orphan_thumbnail_metadata());
    }

    $run('pending_migrations', static fn(): bool => function_exists(
        'Gallery\Core\pending_migrations_exist',
    )
            ? pending_migrations_exist()
            : false);

    $state['cleanup'] = $cleanup;
    $state['cleanup_diagnostics'] = $diagnostics;
    $state['phase'] = 'complete';
    $state['status'] = 'complete';
    $state['finished_at'] = now_sql();

    return [
        'worked' => true,
        'phase' => 'cleanups',
        'cleanup' => $cleanup,
        'cleanup_diagnostics' => $diagnostics,
    ];
}

/**
 * Remove thumbnail metadata rows that no longer have matching image or gallery rows.
 *
 * @param ?int $limitPerRelation Optional per-relation deletion bound for browser-driven maintenance slices.
 * @return int Integer result for the caller.
 */
function site_maintenance_delete_orphan_thumbnail_metadata(?int $limitPerRelation = null): int
{
    if (
        !function_exists('Gallery\Services\db_table_exists')
        || !db_table_exists('image_thumbnail_variants')
    ) {
        return 0;
    }

    $limitPerRelation = $limitPerRelation === null
        ? null
        : max(1, $limitPerRelation);
    $deleted = 0;
    try {
        $deleted +=
            site_maintenance_model_delete_thumbnail_variants_missing_images(
                $limitPerRelation,
            );
    } catch (Throwable) {
        return $deleted;
    }

    if (
        !function_exists('Gallery\Services\db_column_exists')
        || !db_column_exists('image_thumbnail_variants', 'gallery_id')
    ) {
        return $deleted;
    }

    try {
        $deleted +=
            site_maintenance_model_delete_thumbnail_variants_missing_galleries(
                $limitPerRelation,
            );
    } catch (Throwable) {
        return $deleted;
    }

    return $deleted;
}

/**
 * Return a best-effort duration for a persisted maintenance state.
 *
 * @param array{started_at?:string|null,finished_at?:string|null,...} $state Persisted state with optional start and finish timestamps.
 * @return int Nonnegative whole seconds between valid timestamps, or zero when either timestamp is absent or invalid.
 */
function site_maintenance_state_duration_seconds(array $state): int
{
    $startedAt = strtotime((string) ($state['started_at'] ?? ''));
    $finishedAt = strtotime((string) ($state['finished_at'] ?? ''));
    if (!$startedAt || !$finishedAt || $finishedAt < $startedAt) {
        return 0;
    }

    return max(0, $finishedAt - $startedAt);
}

/**
 * Return a compact state object safe to show in Admin or JSON responses.
 *
 * @param array<string,mixed> $state State fields projected for public display.
 * @return array{status:string,cycle_date:string,source:string,phase:string,window_paused_at:string,cursor_image_id:int,current_image_id:int,current_image_started_at:string,started_at:string,updated_at:string,finished_at:string,error_code:string,exception_class:string,last_step_at:string,last_step_summary:array<string,mixed>,totals:array<string,mixed>,cleanup:array<string,mixed>,cleanup_diagnostics:array<string,mixed>,thumbnail_metadata_start_snapshot:array<string,mixed>,thumbnail_metadata_end_snapshot:array<string,mixed>} Safe state summary without private checkpoint fields.
 */
function site_maintenance_public_state(array $state): array
{
    return [
        'status' => (string) ($state['status'] ?? ''),
        'cycle_date' => (string) ($state['cycle_date'] ?? ''),
        'source' => (string) ($state['source'] ?? ''),
        'phase' => (string) ($state['phase'] ?? ''),
        'window_paused_at' => (string) ($state['window_paused_at'] ?? ''),
        'cursor_image_id' => (int) ($state['cursor_image_id'] ?? 0),
        'current_image_id' => (int) ($state['current_image_id'] ?? 0),
        'current_image_started_at' => (string) (
            $state['current_image_started_at'] ?? ''
        ),
        'started_at' => (string) ($state['started_at'] ?? ''),
        'updated_at' => (string) ($state['updated_at'] ?? ''),
        'finished_at' => (string) ($state['finished_at'] ?? ''),
        'error_code' => (string) ($state['error_code'] ?? ''),
        'exception_class' => (string) ($state['exception_class'] ?? ''),
        'last_step_at' => (string) ($state['last_step_at'] ?? ''),
        'last_step_summary' => is_array($state['last_step_summary'] ?? null)
            ? $state['last_step_summary']
            : [],
        'totals' => is_array($state['totals'] ?? null)
            ? $state['totals']
            : site_maintenance_empty_totals(),
        'cleanup' => is_array($state['cleanup'] ?? null)
            ? $state['cleanup']
            : [],
        'cleanup_diagnostics' => is_array($state['cleanup_diagnostics'] ?? null)
            ? $state['cleanup_diagnostics']
            : [],
        'thumbnail_metadata_start_snapshot' => is_array(
            $state['thumbnail_metadata_start_snapshot'] ?? null,
        )
            ? $state['thumbnail_metadata_start_snapshot']
            : [],
        'thumbnail_metadata_end_snapshot' => is_array(
            $state['thumbnail_metadata_end_snapshot'] ?? null,
        )
            ? $state['thumbnail_metadata_end_snapshot']
            : [],
    ];
}

/**
 * Return dashboard-safe site maintenance status.
 *
 * @return array<string,mixed> Schedule, persisted state/results and bounded cache_cleanup evidence with available/pending/blocked booleans and actual bytes_reclaimed.
 */
function site_maintenance_status(): array
{
    // Passive evidence is needed by the dashboard, not by public trigger registration.
    require_once __DIR__ . '/cache_lifecycle_storage.php';
    $schedule = site_maintenance_schedule_due_state();
    $state = site_maintenance_state();

    return [
        'enabled' => site_maintenance_enabled(),
        'utc_time' => site_maintenance_utc_time(),
        'batch_size' => site_maintenance_batch_size(),
        'time_budget_seconds' => site_maintenance_time_budget_seconds(),
        'window_minutes' => site_maintenance_window_minutes(),
        'window_hours_value' => site_maintenance_window_hours_value(
            site_maintenance_window_minutes(),
        ),
        'request_trigger_enabled' => site_maintenance_request_trigger_enabled(),
        'request_trigger_supported' =>
            site_maintenance_request_trigger_can_detach_response(),
        'request_trigger_interval_seconds' =>
            site_maintenance_request_trigger_interval_seconds(),
        'total_source_images' => site_maintenance_total_source_image_count(),
        'cron_url' => site_maintenance_cron_url(),
        'scheduled_at_utc' => $schedule['scheduled_at'],
        'window_ends_at_utc' => $schedule['window_ends_at'],
        'within_window' => !empty($schedule['within_window']),
        'seconds_until' => $schedule['seconds_until'],
        'seconds_until_window_end' => (int) (
            $schedule['seconds_until_window_end'] ?? 0
        ),
        'last_completed_date' => trim((string) app_setting(
            SITE_MAINTENANCE_LAST_COMPLETED_DATE_SETTING,
            '',
        )),
        'last_completed_at' => trim((string) app_setting(
            SITE_MAINTENANCE_LAST_COMPLETED_AT_SETTING,
            '',
        )),
        'state' => $state ? site_maintenance_public_state($state) : [],
        'last_result' => site_maintenance_last_result(),
        'last_success' => site_maintenance_last_success(),
        'last_failure' => site_maintenance_last_failure(),
        'cache_cleanup' => site_maintenance_cache_cleanup_summary(),
        'cache_lifecycle' => cache_lifecycle_status(),
    ];
}

/**
 * Execute an explicit lifecycle preview/approval step under existing installation-wide maintenance ownership.
 * @param string $action One of inventory_start, inventory_step, cleanup_start or cleanup_step.
 * @param string $id Exact preview identity required for continuation and approval.
 * @return array<string,mixed> Lifecycle state or safe busy/refusal marker; no action bypasses a central mutation claim.
 */
function site_maintenance_cache_lifecycle_action(
    string $action,
    string $id,
): array {
    if (is_array(maintenance_center_model_mutation_owner()))
        return ['ok' => false, 'reason' => 'central_maintenance_active'];
    $result = site_maintenance_with_lock(static function () use (
        $action,
        $id,
    ): array {
        return match ($action) {
            'inventory_start' => cache_lifecycle_inventory_start(),
            'inventory_step' => $id !== ''
                ? cache_lifecycle_inventory_slice($id)
                : ['ok' => false, 'reason' => 'missing_cache_preview'],
            'cleanup_start' => cache_lifecycle_cleanup_start($id),
            'cleanup_step' => $id !== ''
                ? cache_lifecycle_cleanup_slice($id)
                : ['ok' => false, 'reason' => 'missing_cache_preview'],
            default => ['ok' => false, 'reason' => 'invalid_cache_action'],
        };
    });
    return (
        !empty($result['busy'])
            ? array_replace($result, ['ok' => false])
            : $result
    );
}

/**
 * Prepare bounded read-only cache evidence for the dashboard without scanning trees.
 * @return array{available:bool,pending:bool,blocked:bool,bytes_reclaimed:int} Committed actual removals and queue presence; unavailable evidence is never a measured empty queue.
 */
function site_maintenance_cache_cleanup_summary(): array
{
    try {
        $status = application_update_cache_cleanup_status();
        return [
            'available' => true,
            'pending' => $status['pending'],
            'blocked' => $status['blocked'],
            'bytes_reclaimed' => $status['bytes_reclaimed'],
        ];
    } catch (Throwable) {
        return [
            'available' => false,
            'pending' => false,
            'blocked' => false,
            'bytes_reclaimed' => 0,
        ];
    }
}

/**
 * Write an operational site-maintenance event when the admin log is available.
 *
 * @param string $level Level value.
 * @param string $eventKey Event key value.
 * @param string $message Message value.
 * @param array<string,mixed> $context Structured operational event context.
 * @param array<string,mixed> $options Optional admin-log category and subject fields.
 * @return void
 */
function site_maintenance_log_event(
    string $level,
    string $eventKey,
    string $message,
    array $context = [],
    array $options = [],
): void {
    if (!function_exists('Gallery\\Services\\admin_log_event')) {
        return;
    }

    $options = array_merge([
        'category' => 'system',
        'severity' => $level === 'error' ? 'error' : 'info',
        'subject_type' => 'site_maintenance',
        'route_name' => 'site_maintenance_cron',
    ], $options);

    admin_log_event($level, $eventKey, $message, $context, $options);
}

/**
 * Count safe orphan thumbnail metadata without deleting rows.
 *
 * @return array{available:bool,missing_images:int,missing_galleries:int,total:int} Availability and safe orphan row counts; counts are zero when inspection is unavailable.
 */
function site_maintenance_thumbnail_orphan_analysis(): array
{
    if (
        !function_exists('Gallery\\Services\\db_table_exists')
        || !db_table_exists('image_thumbnail_variants')
    ) {
        return [
            'available' => false,
            'missing_images' => 0,
            'missing_galleries' => 0,
            'total' => 0,
        ];
    }
    try {
        $missingImages =
            site_maintenance_model_count_thumbnail_variants_missing_images();
        $missingGalleries = 0;
        if (
            function_exists('Gallery\\Services\\db_column_exists')
            && db_column_exists('image_thumbnail_variants', 'gallery_id')
        ) {
            $missingGalleries =
                site_maintenance_model_count_thumbnail_variants_missing_galleries();
        }
        return [
            'available' => true,
            'missing_images' => $missingImages,
            'missing_galleries' => $missingGalleries,
            'total' => $missingImages + $missingGalleries,
        ];
    } catch (Throwable) {
        return [
            'available' => false,
            'missing_images' => 0,
            'missing_galleries' => 0,
            'total' => 0,
        ];
    }
}
