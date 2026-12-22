<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/logs.php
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
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\request_data;
use Throwable;
use RuntimeException;
use ZipArchive;
use function Gallery\Core\current_user;
use function Gallery\Core\now_sql;
use function Gallery\Models\admin_log_model_column_exists;
use function Gallery\Models\admin_log_model_count;
use function Gallery\Models\admin_log_model_ensure_status_schema;
use function Gallery\Models\admin_log_model_export_row_batch;
use function Gallery\Models\admin_log_model_export_rows;
use function Gallery\Models\admin_log_model_filter_sql;
use function Gallery\Models\admin_log_model_filtered_export_batch;
use function Gallery\Models\admin_log_model_find;
use function Gallery\Models\admin_log_model_group_columns;
use function Gallery\Models\admin_log_model_group_hash_sql;
use function Gallery\Models\admin_log_model_group_member_export_batch;
use function Gallery\Models\admin_log_model_group_member_filter;
use function Gallery\Models\admin_log_model_group_member_page;
use function Gallery\Models\admin_log_model_group_member_rows;
use function Gallery\Models\admin_log_model_group_member_summary;
use function Gallery\Models\admin_log_model_grouped_count;
use function Gallery\Models\admin_log_model_grouped_list;
use function Gallery\Models\admin_log_model_insert_available;
use function Gallery\Models\admin_log_model_list;
use function Gallery\Models\admin_log_model_recent;
use function Gallery\Models\admin_log_model_schema_ready;
use function Gallery\Models\admin_log_model_time_sort;
use function Gallery\Models\admin_log_model_update_group_status;
use function Gallery\Models\admin_log_model_update_status;
use function Gallery\Services\translation_interpolate;
use function Gallery\Services\translation_load_language;

require_once dirname(__DIR__) . '/policy_constants.php';
use const Gallery\Core\ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE;
use const Gallery\Core\ADMIN_LOG_EXPORT_BATCH_SIZE;
use const Gallery\Core\ADMIN_LOG_GROUP_CLIPBOARD_MAX_BYTES;
use const Gallery\Core\ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES;
use const Gallery\Core\ADMIN_LOG_DEFAULT_RETENTION_DAYS;
use const Gallery\Core\ADMIN_LOG_MIN_RETENTION_DAYS;
use const Gallery\Core\ADMIN_LOG_MAX_RETENTION_DAYS;
use const Gallery\Core\ADMIN_LOG_RETENTION_DELETE_BATCH_SIZE;
use const Gallery\Core\ADMIN_LOG_RETENTION_MAX_DELETE_PER_RUN;

/**
 * Bound rows returned by the compatibility recent-log service call.
 * Type: integer. Units: log rows per result.
 * Scope: admin_log_recent() when callers omit a limit.
 * Consumers: recent-log model query default.
 * Rationale: preserve the existing twelve-row result for lightweight log summaries.
 */
const ADMIN_LOG_RECENT_DEFAULT_LIMIT = 12;

/**
 * Bound the default rows returned by the ungrouped Admin log listing.
 * Type: integer. Units: log rows per list call.
 * Scope: direct admin_log_list() callers that omit a limit.
 * Consumers: filtered log model query default.
 * Rationale: keep a finite compatibility default while controllers may request a specific page.
 */
const ADMIN_LOG_LIST_DEFAULT_LIMIT = 100;

/**
 * Bound the default representative rows returned by grouped Admin log listing.
 * Type: integer. Units: group rows per list call.
 * Scope: direct admin_log_grouped_list() callers that omit a limit.
 * Consumers: grouped log model query default.
 * Rationale: preserve the existing bounded default independently of raw-row details.
 */
const ADMIN_LOG_GROUPED_LIST_DEFAULT_LIMIT = 100;

/**
 * Bound rows fetched by the compatibility helper that expands grouped logs.
 * Type: integer. Units: raw log rows across requested groups.
 * Scope: admin_log_group_member_rows() calls that omit a limit.
 * Consumers: admin_log_attach_group_members() compatibility path.
 * Rationale: cap materialized member rows while interactive detail uses paginated ownership.
 */
const ADMIN_LOG_GROUP_MEMBER_ROWS_DEFAULT_LIMIT = 500;

/**
 * Administrative log service model.
 *
 * This module owns the persistent admin log data model and status workflow.
 * It was separated from app/services.php so diagnostic storage can evolve without
 * changing gallery discovery, thumbnail generation, theme handling, or public path logic.
 *
 * The functions intentionally keep their original names and signatures. Existing
 * controllers and templates can keep calling admin_log_event(), admin_log_list(),
 * and related helpers without any routing or bootstrap migration.
 */

/**
 * Translate admin-log diagnostics with the English language pack regardless of
 * the selected public or admin UI language. Logs are support artifacts, so their
 * labels must stay stable across installations and screenshots.
 */
if (!function_exists('admin_log_english_t')) {
    /**
     * Translate a diagnostic string using the English catalog and interpolate parameters.
     *
     * Part of the related application service.
     *
     * @param string $key Lookup key.
     * @param string|array<string,string|int|float>|null $fallback Fallback text, legacy parameter map, or null to use the key.
     * @param array<string,string|int|float> $parameters Scalar placeholder values.
     * @return string English diagnostic text with supplied placeholders interpolated.
     */
    function admin_log_english_t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        if (is_array($fallback)) {
            $parameters = $fallback;
            $fallback = null;
        }

        $text = null;
        if (function_exists('Gallery\\Services\\translation_load_language')) {
            $englishStrings = translation_load_language('en');
            if (
                array_key_exists($key, $englishStrings)
                && is_string($englishStrings[$key])
            ) {
                $text = $englishStrings[$key];
            }
        }

        if ($text === null) {
            $text = $fallback ?? $key;
        }

        if (function_exists('Gallery\\Services\\translation_interpolate')) {
            return translation_interpolate($text, $parameters);
        }

        foreach ($parameters as $name => $value) {
            $text = str_replace(
                '{' . (string) $name . '}',
                (string) $value,
                $text,
            );
        }
        return $text;
    }
}

/**
 * Handle admin log schema ready.
 *
 * Part of the related application service.
 *
 * @return bool True when the condition matches.
 */
function admin_log_schema_ready(): bool
{
    return admin_log_model_schema_ready();
}

/**
 * Return whether an optional admin log column is available.
 *
 * @param string $columnName Column name value.
 * @return bool True when the condition matches.
 */
function admin_log_column_exists(string $columnName): bool
{
    return admin_log_model_column_exists($columnName);
}

/**
 * Return all admin log categories exposed by the observability layer.
 *
 * @return array<string,string> Localized labels keyed by the stable category identifiers.
 */
function admin_log_category_options(): array
{
    return [
        'system' => admin_log_english_t('admin.logs.category.system', 'System'),
        'gallery' => admin_log_english_t(
            'admin.logs.category.gallery',
            'Gallery',
        ),
        'media' => admin_log_english_t('admin.logs.category.media', 'Media'),
        'upload' => admin_log_english_t('admin.logs.category.upload', 'Upload'),
        'thumbnail' => admin_log_english_t(
            'admin.logs.category.thumbnail',
            'Thumbnails',
        ),
        'update' => admin_log_english_t(
            'admin.logs.category.update',
            'Updates',
        ),
        'security' => admin_log_english_t(
            'admin.logs.category.security',
            'Security',
        ),
        'database' => admin_log_english_t(
            'admin.logs.category.database',
            'Database',
        ),
        'telemetry' => admin_log_english_t(
            'admin.logs.category.telemetry',
            'Telemetry',
        ),
        'admin' => admin_log_english_t('admin.logs.category.admin', 'Admin'),
        'other' => admin_log_english_t('admin.logs.category.other', 'Other'),
    ];
}

/**
 * Return all admin log severities exposed by the observability layer.
 *
 * @return array<string,string> Localized labels keyed by the stable severity identifiers.
 */
function admin_log_severity_options(): array
{
    return [
        'debug' => admin_log_english_t('admin.logs.severity.debug', 'Debug'),
        'info' => admin_log_english_t('admin.logs.severity.info', 'Info'),
        'notice' => admin_log_english_t('admin.logs.severity.notice', 'Notice'),
        'warning' => admin_log_english_t(
            'admin.logs.severity.warning',
            'Warning',
        ),
        'error' => admin_log_english_t('admin.logs.severity.error', 'Error'),
        'critical' => admin_log_english_t(
            'admin.logs.severity.critical',
            'Critical',
        ),
    ];
}

/**
 * Return a safe admin log route name for the current request.
 *
 * @return string Text result for the caller.
 */
function admin_log_current_route_name(): string
{
    // $page stores the current route key without query parameters.
    $page = request_data('query')['page'] ?? 'unknown';
    $page = is_string($page) ? substr($page, 0, 80) : 'unknown';
    $page = preg_replace('/[^a-zA-Z0-9_.:-]/', '_', $page) ?? 'unknown';
    return substr($page, 0, 80);
}

/**
 * Ensure the Admin log workflow columns and index are available.
 *
 * @return bool True when status storage is available after inspection or repair; false when unavailable or repair fails.
 */
function ensure_admin_log_status_schema(): bool
{
    return admin_log_model_ensure_status_schema();
}

/**
 * Preserve the historical best-effort Admin log API for all existing event owners.
 *
 * @param string $level Event level: info, warning or error.
 * @param string $eventKey Stable owner-qualified event key.
 * @param string $message Human-readable safe event explanation.
 * @param array<string,mixed> $context Event-owned JSON fields, such as run_id:string, stage:string and removed:int; nested shapes remain the emitting owner's contract.
 * @param array{severity?:string,category?:string,subject_type?:string,subject_id?:int,request_id?:string,route_name?:string,actor_user_id?:?int,initial_status?:string} $options Presentation and correlation metadata. An explicit actor ID or null uses the caller's resolved identity without consulting the browser session. Completed events can explicitly request initial status `done`.
 * @return void Attempts persistence without making a caller's operation depend on logging.
 */
function admin_log_event(
    string $level,
    string $eventKey,
    string $message,
    array $context = [],
    array $options = [],
): void {
    admin_log_event_result($level, $eventKey, $message, $context, $options);
}

/**
 * Persist an Admin event through the existing owner and return a safe storage receipt.
 * @param string $level Event level: info, warning or error.
 * @param string $eventKey Stable owner-qualified event key.
 * @param string $message Safe human-readable event explanation.
 * @param array<string,mixed> $context Owner-defined JSON fields; cache events document run_id, stage, counters and failure enums at their emitting owner.
 * @param array{severity?:string,category?:string,subject_type?:string,subject_id?:int,request_id?:string,route_name?:string,actor_user_id?:?int,initial_status?:string} $options Presentation and correlation metadata. An explicit actor ID or null uses the caller's resolved identity without consulting the browser session. Completed events can explicitly request initial status `done`.
 * @return array{ok:bool,failure_code?:string,exception_class?:string,sqlstate?:string,driver_code?:int,field?:string} Confirmed insertion or safe failure; field is an approved log-column identifier, never raw SQL/PDO text.
 */
function admin_log_event_result(
    string $level,
    string $eventKey,
    string $message,
    array $context = [],
    array $options = [],
): array {
    static $writing = false;
    if ($writing) {
        return ['ok' => false, 'failure_code' => 'log_reentrant'];
    }
    $writing = true;
    $observerAvailable = function_exists(__NAMESPACE__ . '\\telemetry_database_observer_state');
    $previousSuppression = false;
    if ($observerAvailable) {
        $observer = &telemetry_database_observer_state();
        $previousSuppression = (bool) ($observer['suppressed'] ?? false);
        $observer['suppressed'] = true;
    }

    try {
        return admin_log_persist_event($level, $eventKey, $message, $context, $options);
    } catch (Throwable $exception) {
        return [
            'ok' => false,
            'failure_code' => 'log_service_exception',
            'exception_class' => $exception::class,
        ];
    } finally {
        if ($observerAvailable) {
            $observer['suppressed'] = $previousSuppression;
        }
        $writing = false;
    }
}

/**
 * Persist one event inside the guarded log writer.
 * @param string $level Event level: info, warning or error.
 * @param string $eventKey Stable owner-qualified key.
 * @param string $message Safe human-readable explanation.
 * @param array<string,mixed> $context Event-owned, JSON-serializable metadata.
 * @param array{severity?:string,category?:string,subject_type?:string,subject_id?:int,request_id?:string,route_name?:string,actor_user_id?:?int,initial_status?:string} $options Typed event attribution, severity, correlation and optional completed status.
 * @return array{ok:bool,failure_code?:string,exception_class?:string,sqlstate?:string,driver_code?:int,field?:string} Confirmed insertion or safe storage failure.
 */
function admin_log_persist_event(
    string $level,
    string $eventKey,
    string $message,
    array $context,
    array $options,
): array {
    if (!admin_log_schema_ready()) {
        return ['ok' => false, 'failure_code' => 'log_schema_unavailable'];
    }
    $allowedLevels = ['info', 'warning', 'error'];
    $level = in_array($level, $allowedLevels, true) ? $level : 'error';
    $severity = (string) ($options['severity'] ?? $level);
    if ($severity === 'warning' && $level === 'info') {
        $level = 'warning';
    }
    if (in_array($severity, ['error', 'critical'], true)) {
        $level = 'error';
    }
    $category = (string) ($options['category'] ?? 'other');
    $categories = array_keys(admin_log_category_options());
    $severities = array_keys(admin_log_severity_options());
    $category = in_array($category, $categories, true) ? $category : 'other';
    $severity = in_array($severity, $severities, true) ? $severity : $level;

    try {
        $resolvedActor = array_key_exists('actor_user_id', $options);
        $user = $resolvedActor ? null : current_user();
        if (is_array($user) && !empty($user['support_access'])) {
            // Stored user_id is the grant owner, not the delegated actor.
            $context['support_actor'] = [
                'type' => 'delegate',
                'grant_id' => (int) $user['support_grant_id'],
                'owner_user_id' => (int) $user['id'],
            ];
        }
        $values = [
            'user_id' => $resolvedActor
                ? $options['actor_user_id']
                : ($user ? (int) $user['id'] : null),
            'level' => $level,
            'category' => $category,
            'severity' => $severity,
            'event_key' => $eventKey,
            'message' => $message,
            'subject_type' => isset($options['subject_type'])
                ? substr((string) $options['subject_type'], 0, 40)
                : null,
            'subject_id' => isset($options['subject_id'])
                ? (int) $options['subject_id']
                : null,
            'request_id' => (string) (
                $options['request_id']
                ?? (
                    function_exists('telemetry_request_id')
                        ? telemetry_request_id()
                        : null
                )
            ),
            'route_name' => substr(
                (string) (
                    $options['route_name'] ?? admin_log_current_route_name()
                ),
                0,
                80,
            ),
            'context_json' => $context
                ? json_encode(
                    $context,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                )
                : null,
            'created_at' => now_sql(),
        ];
        if (($options['initial_status'] ?? null) === 'done') {
            $values['status'] = 'done';
        }
        $diagnostic = [];
        $ok = admin_log_model_insert_available($values, $diagnostic);
        return ['ok' => $ok] + $diagnostic;
    } catch (Throwable $exception) {
        return [
            'ok' => false,
            'failure_code' => 'log_service_exception',
            'exception_class' => $exception::class,
        ];
    }
}

/**
 * Return the supported admin-log workflow statuses and their labels.
 *
 * @return array<string,string> Localized labels keyed by `todo`, `doing`, `waiting`, and `done`.
 */
function admin_log_status_options(): array
{
    return [
        'todo' => admin_log_english_t('admin.logs.status.todo', 'To be done'),
        'doing' => admin_log_english_t(
            'admin.logs.status.doing',
            'Will be done',
        ),
        'waiting' => admin_log_english_t(
            'admin.logs.status.waiting',
            'Waiting',
        ),
        'done' => admin_log_english_t('admin.logs.status.done', 'Done'),
    ];
}

/**
 * Return the localized label for a known Admin log status, preserving unknown values.
 *
 * @param string $status Workflow status key.
 * @return string Localized status label, or the original key when it is unknown.
 */
function admin_log_status_label(string $status): string
{
    // $statuses stores an intermediate value used by the surrounding gallery workflow.
    $statuses = admin_log_status_options();
    return $statuses[$status] ?? $status;
}

/**
 * Return the most recent Admin log rows for a compact summary.
 *
 * @param int $limit Maximum rows returned; defaults to 12.
 * @return list<array{id?:int|string|null,created_at?:string|null,level?:string|null,severity?:string|null,category?:string|null,event_key?:string|null,message?:string|null,user_id?:int|string|null,username?:string|null,...}> Recent rows joined with usernames, or an empty list when log storage is unavailable.
 */
function admin_log_recent(int $limit = ADMIN_LOG_RECENT_DEFAULT_LIMIT): array
{
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_recent($limit);
}

/**
 * Return reusable SQL fragments for admin log list filters.
 *
 * @param ?string $status Status value.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated category, severity, search, and time-order filters.
 * @return array{where_sql:string,params:list<string>} Model-generated predicate and bound filter values.
 */
function admin_log_filter_sql(
    ?string $status = null,
    array $filters = [],
): array {
    return admin_log_model_filter_sql(
        $status,
        $filters,
        array_keys(admin_log_status_options()),
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Return the normalized SQL sort direction for admin log time ordering.
 *
 * @param array{time_sort?:string,...} $filters Validated time-sort filter and any other list filters.
 * @return 'ASC'|'DESC' SQL ordering direction.
 */
function admin_log_time_sort_sql(array $filters): string
{
    return admin_log_model_time_sort($filters);
}

/**
 * Return columns used for default grouped admin log rows.
 *
 * @return list<string> Grouping column names available in the current Admin log schema.
 */
function admin_log_group_columns(): array
{
    return admin_log_model_group_columns();
}

/**
 * Return the SQL expression used to identify one grouped admin log bucket.
 *
 * @param string $tableAlias Table alias value.
 * @return string Text result for the caller.
 */
function admin_log_group_hash_sql(string $tableAlias = 'l'): string
{
    return admin_log_model_group_hash_sql($tableAlias);
}

/**
 * Return filtered admin-log rows in the requested order and page.
 *
 * @param ?string $status Optional workflow status filter.
 * @param int $limit Maximum number of rows requested before the model clamp; defaults to 100.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated category, severity, search, and time-order filters; defaults to no filters.
 * @param int $offset Starting offset; defaults to zero.
 * @return list<array<string,int|string|null>> Filtered log rows with username and grouping metadata, or an empty list when schema is unavailable.
 */
function admin_log_list(
    ?string $status = null,
    int $limit = ADMIN_LOG_LIST_DEFAULT_LIMIT,
    array $filters = [],
    int $offset = 0,
): array {
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_list(
        $status,
        $limit,
        $filters,
        $offset,
        array_keys(admin_log_status_options()),
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Return the number of admin log rows matching the active filters.
 *
 * @param ?string $status Status value.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic filters.
 * @return int Integer result for the caller.
 */
function admin_log_count(?string $status = null, array $filters = []): int
{
    if (!admin_log_schema_ready()) {
        return 0;
    }
    return admin_log_model_count(
        $status,
        $filters,
        array_keys(admin_log_status_options()),
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Return grouped admin log rows matching the active filters.
 *
 * @param ?string $status Status value.
 * @param int $limit Maximum representative rows returned; defaults to 100.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated category, severity, search, and time-order filters; defaults to no filters.
 * @param int $offset Starting offset; defaults to zero.
 * @return list<array<string,int|string|null>> Representative rows with group hash, count and timestamp boundaries.
 */
function admin_log_grouped_list(
    ?string $status = null,
    int $limit = ADMIN_LOG_GROUPED_LIST_DEFAULT_LIMIT,
    array $filters = [],
    int $offset = 0,
): array {
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_grouped_list(
        $status,
        $limit,
        $filters,
        $offset,
        array_keys(admin_log_status_options()),
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Return the number of grouped admin log rows matching the active filters.
 *
 * @param ?string $status Status value.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic filters.
 * @return int Integer result for the caller.
 */
function admin_log_grouped_count(
    ?string $status = null,
    array $filters = [],
): int {
    if (!admin_log_schema_ready()) {
        return 0;
    }
    return admin_log_model_grouped_count(
        $status,
        $filters,
        array_keys(admin_log_status_options()),
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Return the deterministic grouped hash for one already-fetched admin log row.
 *
 * @param array{event_key?:string|null,level?:string|null,category?:string|null,severity?:string|null,...} $entry Representative log row fields used to form its group hash.
 * @return string Lowercase hexadecimal SHA-256 hash of the normalized grouping values.
 */
function admin_log_group_hash_for_entry(array $entry): string
{
    // $parts mirrors admin_log_group_hash_sql() so lazy group requests can validate
    // their representative row without scanning the complete log table first.
    $parts = [];
    foreach (admin_log_group_columns() as $column) {
        $parts[] = isset($entry[$column]) ? (string) $entry[$column] : '';
    }
    return hash('sha256', implode('|', $parts));
}

/**
 * Return an indexed WHERE clause matching the group represented by one log row.
 *
 * @param array<string,int|string|null> $entry Representative admin-log row defining the group.
 * @param string $tableAlias Table alias value.
 * @return array{where_sql:string,params:list<string>} Group-member predicate and bound grouping values.
 */
function admin_log_group_member_filter(
    array $entry,
    string $tableAlias = 'l',
): array {
    return admin_log_model_group_member_filter($entry, $tableAlias);
}

/**
 * Return one bounded page of raw rows represented by a grouped admin log entry.
 *
 * @param array<string,int|string|null> $entry Representative grouped admin-log row.
 * @param int $limit Maximum number of items.
 * @param int $offset Starting offset.
 * @param array<string,mixed>|null $filters Active filters from the grouped listing.
 * @return list<array<string,int|string|null>> Descending raw log rows in the requested group page.
 */
function admin_log_group_member_page(
    array $entry,
    int $limit = ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE,
    int $offset = 0,
    ?array $filters = null,
): array {
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_group_member_page(
        $entry,
        $limit,
        $offset,
        $filters,
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Resolve a time range to the local DATETIME representation stored by Admin Logs.
 *
 * @param array<string,string> $input Filter form fields.
 * @param ?\DateTimeImmutable $now Optional clock in the log storage timezone.
 * @return array{created_from?:string,created_before?:string,created_intervals?:list<array{from:string,before:string}>,invalid_time_range?:true} Inclusive lower and exclusive upper bounds.
 */
function admin_log_resolve_time_range(array $input, ?\DateTimeImmutable $now = null): array
{
    $preset = $input['time_range'] ?? 'all';
    if ($preset === 'all' || $preset === '') {
        return [];
    }

    $now ??= new \DateTimeImmutable();
    $today = $now->setTime(0, 0);
    $month = $today->modify('first day of this month')->setTime(0, 0);
    $exclusiveNow = $now->setTimestamp($now->getTimestamp() + 1);
    [$from, $before] = match ($preset) {
        'hour' => [$now->sub(new \DateInterval('PT1H')), $exclusiveNow],
        'day' => [$now->sub(new \DateInterval('PT24H')), $exclusiveNow],
        'week' => [$now->sub(new \DateInterval('PT168H')), $exclusiveNow],
        'month_rolling' => [$now->sub(new \DateInterval('PT720H')), $exclusiveNow],
        'today' => [$today, $today->modify('tomorrow')],
        'yesterday' => [$today->modify('yesterday'), $today],
        'month' => [$month, $month->modify('first day of next month')->setTime(0, 0)],
        'previous_month' => [$month->modify('first day of previous month')->setTime(0, 0), $month],
        'custom' => [
            admin_log_custom_time_boundary($input['time_from_date'] ?? '', $input['time_from_clock'] ?? '', $now->getTimezone(), false),
            admin_log_custom_time_boundary($input['time_to_date'] ?? '', $input['time_to_clock'] ?? '', $now->getTimezone(), true),
        ],
        default => [null, null],
    };
    if ($from === null || $before === null) {
        return ['invalid_time_range' => true];
    }
    if (in_array($preset, ['hour', 'day', 'week', 'month_rolling'], true)) {
        return admin_log_rolling_datetime_range($from, $before);
    }
    $fromSql = $from->format('Y-m-d H:i:s');
    $beforeSql = $before->format('Y-m-d H:i:s');
    if ($fromSql >= $beforeSql || strlen($fromSql) !== 19 || strlen($beforeSql) !== 19) {
        return ['invalid_time_range' => true];
    }
    return ['created_from' => $fromSql, 'created_before' => $beforeSql];
}

/**
 * Project an elapsed-time interval onto the local DATETIME stored in the log.
 *
 * A forward clock change creates a gap in wall time. A backward clock change
 * overlaps wall times, so either occurrence may match the same stored value.
 *
 * @param \DateTimeImmutable $from Inclusive start in the storage timezone.
 * @param \DateTimeImmutable $before Exclusive end in the same timezone.
 * @return array{created_from:string,created_before:string,created_intervals?:list<array{from:string,before:string}>} Merged local wall-time intervals.
 */
function admin_log_rolling_datetime_range(\DateTimeImmutable $from, \DateTimeImmutable $before): array
{
    $end = $before->getTimestamp();
    $transitions = $from->getTimezone()->getTransitions($from->getTimestamp(), $end);
    if ($transitions === false || count($transitions) < 2) {
        return ['created_from' => $from->format('Y-m-d H:i:s'), 'created_before' => $before->format('Y-m-d H:i:s')];
    }

    $segments = [];
    foreach ($transitions as $index => $transition) {
        $next = $transitions[$index + 1]['ts'] ?? $end;
        if ($next <= $transition['ts']) {
            continue;
        }
        $segments[] = [
            'from' => gmdate('Y-m-d H:i:s', $transition['ts'] + $transition['offset']),
            'before' => gmdate('Y-m-d H:i:s', $next + $transition['offset']),
        ];
    }
    usort($segments, static fn(array $left, array $right): int => strcmp($left['from'], $right['from']));
    $intervals = [];
    foreach ($segments as $segment) {
        $last = array_key_last($intervals);
        if ($last !== null && $segment['from'] <= $intervals[$last]['before']) {
            $intervals[$last]['before'] = max($intervals[$last]['before'], $segment['before']);
        } else {
            $intervals[] = $segment;
        }
    }
    $range = ['created_from' => $intervals[0]['from'], 'created_before' => end($intervals)['before']];
    return count($intervals) > 1 ? $range + ['created_intervals' => $intervals] : $range;
}

/**
 * Parse a custom date and optional time without silently normalizing invalid inputs.
 *
 * @param string $day Calendar date.
 * @param string $clock Optional local time at minute precision.
 * @param \DateTimeZone $timezone Timezone used by stored log timestamps.
 * @param bool $end Whether a date-only value ends after the entire selected calendar day.
 * @return ?\DateTimeImmutable Local filter boundary, or null for a malformed date or time.
 */
function admin_log_custom_time_boundary(
    string $day,
    string $clock,
    \DateTimeZone $timezone,
    bool $end,
): ?\DateTimeImmutable {
    $input = $day . ' ' . ($clock === '' ? '00:00' : $clock);
    if (preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}\z/', $input) !== 1) {
        return null;
    }
    $boundary = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $input, $timezone);
    if ($boundary === false
        || $boundary->format($clock === '' ? 'Y-m-d' : 'Y-m-d H:i') !== ($clock === '' ? $day : $input)) {
        return null;
    }
    return $end && $clock === '' ? $boundary->modify('tomorrow') : $boundary;
}

/**
 * Check whether a directly selected row lies in the same time range as the listing.
 *
 * @param array<string,int|string|null> $entry Selected raw log row.
 * @param array{created_from?:string,created_before?:string,created_intervals?:list<array{from:string,before:string}>,invalid_time_range?:bool}|null $filters Active semantic scope.
 * @return bool Whether the row satisfies the stored time boundaries.
 */
function admin_log_entry_matches_time_range(array $entry, ?array $filters): bool
{
    if (!empty($filters['invalid_time_range'])) {
        return false;
    }
    $time = (string) ($entry['created_at'] ?? '');
    if (isset($filters['created_intervals'])) {
        foreach ($filters['created_intervals'] as $interval) {
            if ($time >= $interval['from'] && $time < $interval['before']) {
                return true;
            }
        }
        return false;
    }
    return (!isset($filters['created_from']) || $time >= $filters['created_from'])
        && (!isset($filters['created_before']) || $time < $filters['created_before']);
}

/**
 * Return one descending keyset batch of grouped members for streaming exports.
 *
 * @param array<string,int|string|null> $entry Representative grouped admin-log row.
 * @param ?string $beforeCreatedAt Created-at cursor; null starts at the newest row.
 * @param int $beforeId Id cursor paired with beforeCreatedAt.
 * @param int $limit Maximum number of rows.
 * @param array{category?:string,severities?:list<string>,q?:string,time_sort?:string}|null $filters Active filters to intersect with group members.
 * @param int $maxRowBytes Raw payload byte ceiling, or zero to omit it.
 * @return list<array<string,int|string|null>> Descending keyset batch of raw log rows for the group.
 */
function admin_log_group_member_export_batch(
    array $entry,
    ?string $beforeCreatedAt = null,
    int $beforeId = 0,
    int $limit = ADMIN_LOG_EXPORT_BATCH_SIZE,
    ?array $filters = null,
    int $maxRowBytes = 0,
): array {
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_group_member_export_batch(
        $entry,
        $beforeCreatedAt,
        $beforeId,
        $limit,
        $filters,
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
        $maxRowBytes,
    );
}

/**
 * Return aggregate timestamps and count for one grouped admin log entry.
 *
 * @param array<string,int|string|null> $entry Representative grouped admin-log row.
 * @param array{category?:string,severities?:list<string>,q?:string,time_sort?:string}|null $filters Active filters to intersect with group members.
 * @return array{group_count:int,first_created_at:string,latest_created_at:string,max_row_bytes:int} Aggregate member count, timestamp boundaries and greatest raw row size.
 */
function admin_log_group_member_summary(
    array $entry,
    ?array $filters = null,
): array
{
    if (!admin_log_schema_ready()) {
        return [
            'group_count' => 0,
            'first_created_at' => '',
            'latest_created_at' => '',
            'max_row_bytes' => 0,
        ];
    }
    return admin_log_model_group_member_summary(
        $entry,
        $filters,
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
}

/**
 * Capture one small, filtered group as complete clipboard text.
 *
 * @param list<array{entry:array<string,int|string|null>,group:bool}> $selection One validated group selection.
 * @param array{category?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Active semantic log filters.
 * @return ?string Complete text when the group fits the synchronous copy bound; null when it must use a resumable job.
 */
function admin_log_small_group_clipboard_text(
    array $selection,
    array $filters,
): ?string {
    if (count($selection) !== 1 || empty($selection[0]['group'])) {
        return null;
    }
    $entry = $selection[0]['entry'] ?? null;
    if (!is_array($entry)) {
        return null;
    }
    $summary = admin_log_group_member_summary($entry, $filters);
    $expectedRows = max(0, (int) ($summary['group_count'] ?? 0));
    if ($expectedRows < 1
        || $expectedRows > ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE
        || (int) ($summary['max_row_bytes'] ?? 0)
            > ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES) {
        return null;
    }
    $rows = admin_log_group_member_export_batch(
        $entry,
        null,
        0,
        ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE + 1,
        $filters,
        ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
    );
    if (count($rows) !== $expectedRows) {
        return null;
    }
    $lastRow = end($rows);
    $entry['first_created_at'] = is_array($lastRow)
        ? (string) ($lastRow['created_at'] ?? '')
        : '';
    $entry['latest_created_at'] = (string) ($rows[0]['created_at'] ?? '');
    $text = admin_log_export_group_header_text($entry, $expectedRows);
    foreach ($rows as $index => $row) {
        $chunk = '[' . ($index + 1) . '/' . $expectedRows . "]\n"
            . admin_log_export_text($row)
            . "\n";
        if (strlen($text) + strlen($chunk) > ADMIN_LOG_GROUP_CLIPBOARD_MAX_BYTES) {
            return null;
        }
        $text .= $chunk;
    }
    return $text;
}

/**
 * Return every log row that belongs to the requested grouped hashes.
 *
 * This compatibility helper is intentionally bounded. Interactive grouped log
 * details and exports use representative-row pagination instead, which prevents a
 * single noisy event from materializing an arbitrarily large result in PHP memory.
 *
 * @param list<string> $groupHashes Stable grouped-event hashes to expand.
 * @param int $limit Maximum number of raw rows returned across all groups; defaults to 500.
 * @return list<array<string,int|string|null>> Descending raw log rows matching the requested hashes.
 */
function admin_log_group_member_rows(
    array $groupHashes,
    int $limit = ADMIN_LOG_GROUP_MEMBER_ROWS_DEFAULT_LIMIT,
): array {
    if ($groupHashes === [] || !admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_group_member_rows($groupHashes, $limit);
}

/**
 * Attach grouped member rows to grouped summary entries.
 *
 * @param list<array{group_count?:int|string|null,group_hash?:string|null,...}> $logs Representative grouped log rows.
 * @return list<array{group_count?:int|string|null,group_hash?:string|null,group_members?:list<array{...}>,...}> The same rows with their fetched member rows attached when a group has multiple entries.
 */
function admin_log_attach_group_members(array $logs): array
{
    // $groupHashes stores visible grouped hashes that need a member listing.
    $groupHashes = [];
    foreach ($logs as $entry) {
        if (
            (int) ($entry['group_count'] ?? 1) > 1
            && !empty($entry['group_hash'])
        ) {
            $groupHashes[] = (string) $entry['group_hash'];
        }
    }
    if ($groupHashes === []) {
        return $logs;
    }
    // $groupMembers stores fetched member rows bucketed by grouped hash.
    $groupMembers = [];
    foreach (admin_log_group_member_rows($groupHashes) as $member) {
        $groupHash = (string) ($member['group_hash'] ?? '');
        if ($groupHash === '') {
            continue;
        }
        if (!isset($groupMembers[$groupHash])) {
            $groupMembers[$groupHash] = [];
        }
        $groupMembers[$groupHash][] = $member;
    }
    foreach ($logs as &$entry) {
        $groupHash = (string) ($entry['group_hash'] ?? '');
        $entry['group_members'] = $groupMembers[$groupHash] ?? [];
    }
    unset($entry);
    return $logs;
}

/**
 * Normalize the configured admin log retention in days. Zero disables automatic retention.
 *
 * @param int $days Retention days value.
 * @return int Integer result for the caller.
 */
function admin_log_normalize_retention_days(int $days): int
{
    if ($days <= 0) {
        return 0;
    }
    return max(ADMIN_LOG_MIN_RETENTION_DAYS, min(
        ADMIN_LOG_MAX_RETENTION_DAYS,
        $days,
    ));
}

/**
 * Return the configured automatic admin log retention in days.
 *
 * @return int Integer result for the caller.
 */
function admin_log_retention_days(): int
{
    return admin_log_normalize_retention_days((int) app_setting(
        'admin_log_retention_days',
        (string) ADMIN_LOG_DEFAULT_RETENTION_DAYS,
    ));
}

/**
 * Preserve the legacy direct-retention function without deleting unarchived data.
 *
 * Admin log retention is now owned by the filesystem archive service. Historical
 * rows may be removed only after a verified daily ZIP containing JSON and static
 * HTML exists. Keeping this compatibility function as a no-op prevents older or
 * custom maintenance callers from bypassing that archive-first safety contract.
 *
 * @param ?int $retentionDays Retention days value or null for the saved setting.
 * @param ?float $deadline Optional maintenance deadline expressed as microtime(true).
 * @param int $maxDeletes Legacy maximum rows argument, retained for call compatibility.
 * @param int $batchSize Legacy batch-size argument, retained for call compatibility.
 * @return array{enabled:false,retention_days:int,deleted_rows:0,batches:0,cutoff:string,has_more:false,time_exhausted:false,reason:string} Compatibility result confirming that archive-first retention performed no deletion.
 */
function admin_log_cleanup_retention(
    ?int $retentionDays = null,
    ?float $deadline = null,
    int $maxDeletes = ADMIN_LOG_RETENTION_MAX_DELETE_PER_RUN,
    int $batchSize = ADMIN_LOG_RETENTION_DELETE_BATCH_SIZE,
): array {
    unset($deadline, $maxDeletes, $batchSize);
    $days = admin_log_normalize_retention_days(
        $retentionDays ?? admin_log_retention_days(),
    );
    return [
        'enabled' => false,
        'retention_days' => $days,
        'deleted_rows' => 0,
        'batches' => 0,
        'cutoff' => '',
        'has_more' => false,
        'time_exhausted' => false,
        'reason' => 'archive_service_required',
    ];
}

/**
 * Return every admin log row available to the logs subsystem for full exports.
 *
 * @return list<array{id?:int|string|null,created_at?:string|null,status?:string|null,level?:string|null,severity?:string|null,category?:string|null,event_key?:string|null,message?:string|null,user_id?:int|string|null,context_json?:string|null,...}> Raw Admin log database rows available for full export, or an empty list when schema is unavailable.
 */
function admin_log_export_rows(): array
{
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_export_rows();
}

/**
 * Return the stable admin log export column order used by CSV and JSON metadata.
 *
 * @return list<string> Stable field names in the CSV and JSON export order.
 */
function admin_log_export_columns(): array
{
    return [
        'id',
        'created_at',
        'status',
        'status_label',
        'status_updated_at',
        'level',
        'severity',
        'category',
        'event_key',
        'message',
        'user_id',
        'username',
        'subject_type',
        'subject_id',
        'request_id',
        'route_name',
        'fingerprint',
        'http_method',
        'is_ajax',
        'resolved_at',
        'resolution_note',
        'context',
        'context_json',
    ];
}

/**
 * Normalize one admin log database row for reusable export payloads.
 *
 * @param array<string,int|string|null> $entry Raw admin-log row to normalize.
 * @return array{id:?int,created_at:string,status:string,status_label:string,status_updated_at:string,level:string,severity:string,category:string,event_key:string,message:string,user_id:?int,username:string,subject_type:string,subject_id:?int,request_id:string,route_name:string,fingerprint:string,http_method:string,is_ajax:int,resolved_at:string,resolution_note:string,context:array<string,mixed>,context_json:string} Export-ready row with decoded context and stable scalar fields.
 */
function admin_log_export_normalize_entry(array $entry): array
{
    // $context stores decoded structured data while context_json preserves the original serialized value.
    $context = admin_log_context_array($entry);
    return [
        'id' => isset($entry['id']) ? (int) $entry['id'] : null,
        'created_at' => (string) ($entry['created_at'] ?? ''),
        'status' => (string) ($entry['status'] ?? 'todo'),
        'status_label' => admin_log_status_label(
            (string) ($entry['status'] ?? 'todo'),
        ),
        'status_updated_at' => (string) ($entry['status_updated_at'] ?? ''),
        'level' => (string) ($entry['level'] ?? ''),
        'severity' => (string) ($entry['severity'] ?? $entry['level'] ?? ''),
        'category' => (string) ($entry['category'] ?? 'other'),
        'event_key' => (string) ($entry['event_key'] ?? ''),
        'message' => (string) ($entry['message'] ?? ''),
        'user_id' => isset($entry['user_id']) && $entry['user_id'] !== null
            ? (int) $entry['user_id']
            : null,
        'username' => (string) ($entry['username'] ?? ''),
        'subject_type' => (string) ($entry['subject_type'] ?? ''),
        'subject_id' => isset($entry['subject_id'])
        && $entry['subject_id'] !== null
            ? (int) $entry['subject_id']
            : null,
        'request_id' => (string) ($entry['request_id'] ?? ''),
        'route_name' => (string) ($entry['route_name'] ?? ''),
        'fingerprint' => (string) ($entry['fingerprint'] ?? ''),
        'http_method' => (string) ($entry['http_method'] ?? ''),
        'is_ajax' => !empty($entry['is_ajax']) ? 1 : 0,
        'resolved_at' => (string) ($entry['resolved_at'] ?? ''),
        'resolution_note' => (string) ($entry['resolution_note'] ?? ''),
        'context' => $context,
        'context_json' => isset($entry['context_json'])
        && $entry['context_json'] !== null
            ? (string) $entry['context_json']
            : '',
    ];
}

/**
 * Build the reusable JSON-ready admin log export payload.
 *
 * @param ?list<array{id?:int|string|null,created_at?:string|null,status?:string|null,level?:string|null,severity?:string|null,category?:string|null,event_key?:string|null,message?:string|null,user_id?:int|string|null,context_json?:string|null,...}> $rows Optional raw Admin log rows; null loads all rows from storage.
 * @return array{schema:'php-gallery-admin-logs-v1',generated_at:string,row_count:int,columns:list<string>,logs:list<array{id:?int,created_at:string,status:string,status_label:string,status_updated_at:string,level:string,severity:string,category:string,event_key:string,message:string,user_id:?int,username:string,subject_type:string,subject_id:?int,request_id:string,route_name:string,fingerprint:string,http_method:string,is_ajax:int,resolved_at:string,resolution_note:string,context:array{...},context_json:string}>} JSON-ready export payload with normalized log rows.
 */
function admin_log_export_payload(?array $rows = null): array
{
    // $rows may be supplied by a ZIP export so the database is read only once.
    $rows = $rows ?? admin_log_export_rows();
    return [
        'schema' => 'php-gallery-admin-logs-v1',
        'generated_at' => now_sql(),
        'row_count' => count($rows),
        'columns' => admin_log_export_columns(),
        'logs' => array_map(admin_log_export_normalize_entry(...), $rows),
    ];
}

/**
 * Encode the reusable admin log JSON export payload.
 *
 * @param ?array $payload Payload value.
 * @return string Text result for the caller.
 */
function admin_log_export_json(?array $payload = null): string
{
    $payload = $payload ?? admin_log_export_payload();
    $json = json_encode(
        $payload,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    );
    if ($json === false) {
        throw new RuntimeException(
            'Unable to encode admin log JSON export: ' . json_last_error_msg(),
        );
    }
    return $json . "\n";
}

/**
 * Build a CSV export from the same normalized payload used for JSON.
 *
 * @param array{logs?:list<array<string,mixed>>} $payload Normalized log export payload.
 * @return string CSV document with stable export columns and nested values JSON-encoded in cells.
 */
function admin_log_export_csv(array $payload): string
{
    // $handle stores CSV content in memory because the export is immediately inserted into a ZIP archive.
    $handle = fopen('php://temp', 'w+');
    if ($handle === false) {
        throw new RuntimeException('Unable to open temporary CSV stream.');
    }
    $columns = admin_log_export_columns();
    fputcsv($handle, $columns, ',', '"', '');
    foreach ($payload['logs'] ?? [] as $entry) {
        $row = [];
        foreach ($columns as $column) {
            $value = $entry[$column] ?? '';
            if (is_array($value)) {
                // CSV cannot hold nested arrays directly, so structured values are faithfully JSON-encoded in one cell.
                $encoded = json_encode(
                    $value,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                $row[] = $encoded === false ? '' : $encoded;
                continue;
            }
            $row[] = $value;
        }
        // Disable PHP's legacy CSV escape character so JSON backslashes remain RFC-4180-safe.
        fputcsv($handle, $row, ',', '"', '');
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    if ($csv === false) {
        throw new RuntimeException('Unable to read generated CSV export.');
    }
    return $csv;
}

/**
 * Return one ascending id-based export batch without holding the complete log table in memory.
 *
 * @param int $afterId Last exported id.
 * @param int $limit Maximum number of rows.
 * @return list<array<string,int|string|null>> Ascending id-based log batch joined with usernames, or an empty list when schema is unavailable.
 */
function admin_log_export_row_batch(
    int $afterId,
    int $limit = ADMIN_LOG_EXPORT_BATCH_SIZE,
): array {
    if (!admin_log_schema_ready()) {
        return [];
    }
    return admin_log_model_export_row_batch($afterId, $limit);
}

/**
 * Create a complete CSV and JSON ZIP export using bounded database and file-stream batches.
 *
 * @param string $filePath File path filesystem path.
 * @param int $batchSize Maximum rows held in PHP memory at once.
 * @param ?array{row_count:int,byte_limit:int,read_batch:\Closure(int,int):array} $snapshot Bounded source for a synchronous request.
 * @return void Writes the completed CSV and JSON archive to the requested path; throws when export cannot be completed.
 */
function admin_log_create_export_zip_streamed(
    string $filePath,
    int $batchSize = ADMIN_LOG_EXPORT_BATCH_SIZE,
    ?array $snapshot = null,
): void {
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('ZipArchive is not available.');
    }
    if (!admin_log_schema_ready()) {
        throw new RuntimeException('Admin log schema is not available.');
    }

    // $csvPath and $jsonPath keep large export payloads on disk instead of PHP memory.
    $csvPath = tempnam(sys_get_temp_dir(), 'php-gallery-admin-logs-csv-');
    $jsonPath = tempnam(sys_get_temp_dir(), 'php-gallery-admin-logs-json-');
    if ($csvPath === false || $jsonPath === false) {
        if (is_string($csvPath) && is_file($csvPath)) {
            @unlink($csvPath);
        }
        if (is_string($jsonPath) && is_file($jsonPath)) {
            @unlink($jsonPath);
        }
        throw new RuntimeException(
            'Unable to allocate temporary admin log export streams.',
        );
    }

    $csvHandle = null;
    $jsonHandle = null;
    $zip = null;
    try {
        $csvHandle = fopen($csvPath, 'wb');
        $jsonHandle = fopen($jsonPath, 'wb');
        if ($csvHandle === false || $jsonHandle === false) {
            throw new RuntimeException(
                'Unable to open temporary admin log export streams.',
            );
        }

        // $columns stores the stable shared CSV/JSON column contract.
        $columns = admin_log_export_columns();
        fputcsv($csvHandle, $columns, ',', '"', '');

        // $rowCount is scalar metadata only and does not materialize row payloads.
        $rowCount = $snapshot === null ? admin_log_count() : $snapshot['row_count'];
        $schemaJson = json_encode(
            'php-gallery-admin-logs-v1',
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $generatedAtJson = json_encode(
            now_sql(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        $columnsJson = json_encode(
            $columns,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if (
            $schemaJson === false
            || $generatedAtJson === false
            || $columnsJson === false
        ) {
            throw new RuntimeException(
                'Unable to encode admin log export metadata.',
            );
        }
        fwrite(
            $jsonHandle,
            "{\n  \"schema\": "
                . $schemaJson
                . ",\n  \"generated_at\": "
                . $generatedAtJson
                . ",\n  \"row_count\": "
                . $rowCount
                . ",\n  \"columns\": "
                . $columnsJson
                . ",\n  \"logs\": [",
        );

        $afterId = 0;
        $firstJsonRow = true;
        $exportedRows = 0;
        while (true) {
            // $batch stores only one bounded keyset page at a time.
            $batch = $snapshot === null
                ? admin_log_export_row_batch($afterId, $batchSize)
                : ($snapshot['read_batch'])($afterId, $batchSize);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $entry) {
                $normalized = admin_log_export_normalize_entry($entry);
                $csvRow = [];
                foreach ($columns as $column) {
                    $value = $normalized[$column] ?? '';
                    if (is_array($value)) {
                        $value = json_encode(
                            $value,
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                        );
                        if ($value === false) {
                            $value = '';
                        }
                    }
                    $csvRow[] = $value;
                }
                if (fputcsv($csvHandle, $csvRow, ',', '"', '') === false) {
                    throw new RuntimeException('Unable to write the admin log CSV export.');
                }

                $encoded = json_encode(
                    $normalized,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                if ($encoded === false) {
                    throw new RuntimeException(
                        'Unable to encode admin log JSON export row: '
                            . json_last_error_msg(),
                    );
                }
                $jsonLine = ($firstJsonRow ? "\n" : ",\n") . '    ' . $encoded;
                if (fwrite($jsonHandle, $jsonLine) !== strlen($jsonLine)) {
                    throw new RuntimeException('Unable to write the admin log JSON export.');
                }
                $exportedRows++;
                if ($snapshot !== null && ($exportedRows > $rowCount
                    || ftell($csvHandle) + ftell($jsonHandle) > $snapshot['byte_limit'])) {
                    throw new \LengthException('Synchronous ZIP export exceeded its budget.');
                }
                $firstJsonRow = false;
                $afterId = max($afterId, (int) ($entry['id'] ?? 0));
            }
            if ($snapshot === null && count($batch) < max(50, min(2000, $batchSize))) {
                break;
            }
        }
        if ($snapshot !== null && $exportedRows !== $rowCount) {
            throw new \LengthException('The synchronous ZIP snapshot changed.');
        }
        fwrite($jsonHandle, ($firstJsonRow ? '' : "\n") . "  ]\n}\n");
        fclose($csvHandle);
        $csvHandle = null;
        fclose($jsonHandle);
        $jsonHandle = null;

        $zip = new ZipArchive();
        if (
            $zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE)
            !== true
        ) {
            throw new RuntimeException(
                'Unable to create admin log ZIP export.',
            );
        }
        if (
            !$zip->addFile($csvPath, 'logs.csv')
            || !$zip->addFile($jsonPath, 'logs.json')
        ) {
            throw new RuntimeException(
                'Unable to add streamed admin log export files to ZIP.',
            );
        }
        $closed = $zip->close();
        $zip = null;
        if (!$closed || !is_file($filePath) || filesize($filePath) === 0) {
            throw new RuntimeException(
                'Unable to finalize admin log ZIP export.',
            );
        }
    } finally {
        if (is_resource($csvHandle)) {
            fclose($csvHandle);
        }
        if (is_resource($jsonHandle)) {
            fclose($jsonHandle);
        }
        if ($zip instanceof ZipArchive) {
            $zip->close();
        }
        @unlink($csvPath);
        @unlink($jsonPath);
    }
}

/**
 * Create a ZIP archive containing CSV and JSON exports of the same admin log payload.
 *
 * @param string $filePath File path filesystem path.
 * @param array{schema:'php-gallery-admin-logs-v1',generated_at:string,row_count:int,columns:list<string>,logs:list<array{id:?int,created_at:string,status:string,status_label:string,status_updated_at:string,level:string,severity:string,category:string,event_key:string,message:string,user_id:?int,username:string,subject_type:string,subject_id:?int,request_id:string,route_name:string,fingerprint:string,http_method:string,is_ajax:int,resolved_at:string,resolution_note:string,context:array{...},context_json:string}>} $payload Reusable normalized Admin log export payload.
 * @return void Attempts to write CSV and JSON members; throws when ZipArchive is unavailable, the archive cannot be opened, or the output is absent after close.
 */
function admin_log_create_export_zip(string $filePath, array $payload): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('ZipArchive is not available.');
    }
    $zip = new ZipArchive();
    if (
        $zip->open($filePath, ZipArchive::CREATE | ZipArchive::OVERWRITE)
        !== true
    ) {
        throw new RuntimeException('Unable to create admin log ZIP export.');
    }
    $zip->addFromString('logs.csv', admin_log_export_csv($payload));
    $zip->addFromString('logs.json', admin_log_export_json($payload));
    $zip->close();
    if (!is_file($filePath)) {
        throw new RuntimeException('Unable to finalize admin log ZIP export.');
    }
}

/**
 * Describe a generated Admin log ZIP export for the HTTP controller.
 *
 * @param string $filePath File path filesystem path.
 * @param string $downloadName Download name value.
 * @return array{path:string,filename:string,size:int} Existing archive path, sanitized download filename, and file size in bytes.
 */
function admin_log_export_zip_descriptor(
    string $filePath,
    string $downloadName,
): array {
    if (!is_file($filePath)) {
        throw new RuntimeException('Admin log export not found.');
    }
    return [
        'path' => $filePath,
        'filename' => str_replace('"', '', $downloadName),
        'size' => max(0, (int) filesize($filePath)),
    ];
}

/**
 * Return a temporary path for an admin log ZIP export.
 *
 * @return string Text result for the caller.
 */
function admin_log_export_temp_path(): string
{
    $filePath = tempnam(sys_get_temp_dir(), 'php-gallery-admin-logs-');
    if ($filePath === false) {
        throw new RuntimeException(
            'Unable to allocate temporary admin log export file.',
        );
    }
    $owned = &admin_log_export_owned_paths();
    $owned[$filePath] = true;
    return $filePath;
}

/**
 * Track only temporary exports allocated by this request, never arbitrary paths.
 * @return array<string,true> Request-local ownership registry returned by reference.
 */
function &admin_log_export_owned_paths(): array
{
    static $paths = [];
    return $paths;
}

/**
 * Release an export allocated by this request after streaming or a failed build.
 * @param string $path Exact path returned by admin_log_export_temp_path(), or empty.
 * @return void Unknown paths are ignored; cleanup failure never hides the primary response.
 */
function admin_log_export_release(string $path): void
{
    $owned = &admin_log_export_owned_paths();
    if (!isset($owned[$path])) {
        return;
    }
    if (!file_exists($path) || @unlink($path)) {
        unset($owned[$path]);
    }
}

/**
 * Return a safe downloadable filename for a complete admin log export.
 *
 * @return string Text result for the caller.
 */
function admin_log_export_zip_filename(): string
{
    return 'php-gallery-admin-logs-' . date('Ymd-His') . '.zip';
}

/**
 * Return one admin log entry with user information for detail display or export.
 *
 * @param int $logId Log id identifier.
 * @return ?array Structured result data for the caller.
 */
function admin_log_find(int $logId): ?array
{
    if (!admin_log_schema_ready()) {
        return null;
    }
    return admin_log_model_find($logId);
}

/**
 * Decode the structured context stored on an admin log entry.
 *
 * @param array<string,int|string|null> $entry Log row containing serialized context JSON.
 * @return array<string,mixed> Decoded structured context, or a bounded raw JSON/error pair when decoding fails.
 */
function admin_log_context_array(array $entry): array
{
    if (empty($entry['context_json'])) {
        return [];
    }
    // $decoded stores the parsed diagnostic context for safe display.
    $decoded = json_decode((string) $entry['context_json'], true);
    return (
        is_array($decoded)
            ? $decoded
            : [
                'raw_context_json' => (string) $entry['context_json'],
                'json_error' => json_last_error_msg(),
            ]
    );
}

/**
 * Build a deterministic text export for one admin log entry.
 *
 * @param array<string,int|string|null> $entry Admin-log row to render as a diagnostic text report.
 * @return string Deterministic plain-text report for one log event.
 */
function admin_log_export_text(array $entry): string
{
    // $context stores structured event data, including updater diagnostics when present.
    $context = admin_log_context_array($entry);
    // $lines stores the text report line by line to keep formatting predictable.
    $lines = [
        admin_log_english_t(
            'admin.logs.export.title',
            'PHP Gallery admin log event',
        ),
        '',
        'ID: ' . (string) ($entry['id'] ?? ''),
        admin_log_english_t(
            'admin.logs.export.created_at',
            'Created at: {value}',
            ['value' => (string) ($entry['created_at'] ?? '')],
        ),
        admin_log_english_t('admin.logs.export.status', 'Status: {value}', [
            'value' => admin_log_status_label(
                (string) ($entry['status'] ?? 'todo'),
            ),
        ]),
        admin_log_english_t('admin.logs.export.level', 'Level: {value}', [
            'value' => (string) ($entry['level'] ?? ''),
        ]),
        admin_log_english_t('admin.logs.export.severity', 'Severity: {value}', [
            'value' => (string) ($entry['severity'] ?? $entry['level'] ?? ''),
        ]),
        admin_log_english_t('admin.logs.export.category', 'Category: {value}', [
            'value' => (string) ($entry['category'] ?? 'other'),
        ]),
        admin_log_english_t(
            'admin.logs.export.event_key',
            'Event key: {value}',
            ['value' => (string) ($entry['event_key'] ?? '')],
        ),
        admin_log_english_t('admin.logs.export.message', 'Message: {value}', [
            'value' => (string) ($entry['message'] ?? ''),
        ]),
        admin_log_english_t(
            'admin.logs.export.admin_user',
            'Admin user: {value}',
            ['value' => (string) ($entry['username'] ?? '')],
        ),
        admin_log_english_t('admin.logs.export.subject', 'Subject: {value}', [
            'value' => trim(
                (string) ($entry['subject_type'] ?? '')
                    . ' '
                    . (string) ($entry['subject_id'] ?? ''),
            ),
        ]),
        admin_log_english_t(
            'admin.logs.export.request_id',
            'Request ID: {value}',
            ['value' => (string) ($entry['request_id'] ?? '')],
        ),
        admin_log_english_t('admin.logs.export.route', 'Route: {value}', [
            'value' => (string) ($entry['route_name'] ?? ''),
        ]),
        admin_log_english_t(
            'admin.logs.export.resolved_at',
            'Resolved at: {value}',
            ['value' => (string) ($entry['resolved_at'] ?? '')],
        ),
        admin_log_english_t(
            'admin.logs.export.resolution_note',
            'Resolution note: {value}',
            ['value' => (string) ($entry['resolution_note'] ?? '')],
        ),
        '',
        admin_log_english_t('admin.logs.export.context', 'Context:'),
        $context
            ? json_encode(
                $context,
                JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES,
            )
            : admin_log_english_t('admin.logs.export.none', '(none)'),
        '',
    ];
    return implode("\n", $lines);
}

/**
 * Validate and deduplicate export selections before any response bytes are sent.
 * @param array<int,string> $tokens Row IDs optionally followed by a colon and group hash.
 * @return array<int,array{entry:array<string,int|string|null>,group:bool}> Resolved entries with overlapping individual rows removed.
 * @throws RuntimeException When a row disappeared or its group identity is invalid.
 */
function admin_log_export_selection(array $tokens): array
{
    if ($tokens === [] || count($tokens) > 500) {
        throw new RuntimeException('Invalid log selection.');
    }
    $resolved = [];
    $groups = [];
    foreach (array_unique($tokens) as $token) {
        if (
            preg_match('/^([1-9][0-9]*)(?::([a-f0-9]{64}))?$/D', $token, $match)
            !== 1
        ) {
            throw new RuntimeException('Invalid log selection.');
        }
        $entry = admin_log_find((int) $match[1]);
        if ($entry === null) {
            throw new RuntimeException(
                'A selected log is no longer available.',
            );
        }
        $group = isset($match[2]);
        $hash = admin_log_group_hash_for_entry($entry);
        if ($group && !hash_equals($hash, $match[2])) {
            throw new RuntimeException(
                'The selected log group does not match its representative.',
            );
        }
        if ($group) {
            $groups[$hash] = true;
        }
        $resolved[] = ['entry' => $entry, 'group' => $group];
    }
    $emittedGroups = [];
    return array_values(array_filter($resolved, static function (array $item) use (
        $groups,
        &$emittedGroups,
    ): bool {
        $hash = admin_log_group_hash_for_entry($item['entry']);
        if (!$item['group']) {
            return !isset($groups[$hash]);
        }
        if (isset($emittedGroups[$hash])) {
            return false;
        }
        $emittedGroups[$hash] = true;
        return true;
    }));
}

/**
 * Yield complete diagnostic text for selected rows and entire selected groups.
 * @param array<int,array{entry:array<string,int|string|null>,group:bool}> $selection Validated, deduplicated selection.
 * @param array{category?:string,severities?:list<string>,q?:string,time_sort?:string}|null $filters Active category, severity and query filters for groups, or null for the historical unfiltered selection behavior.
 * @return \Generator<int,string> Complete text chunks using bounded group reads.
 */
function admin_log_selection_text_chunks(
    array $selection,
    ?array $filters = null,
): \Generator
{
    foreach ($selection as $item) {
        $entry = $item['entry'];
        if (!$item['group']) {
            if (admin_log_entry_matches_time_range($entry, $filters)) {
                yield admin_log_export_text($entry) . "\n";
            }
            continue;
        }
        $summary = admin_log_group_member_summary($entry, $filters);
        $entry = array_merge($entry, $summary);
        yield admin_log_export_group_header_text(
            $entry,
            (int) $summary['group_count'],
        );
        $cursorTime = null;
        $cursorId = 0;
        $written = 0;
        do {
            $batch = admin_log_group_member_export_batch(
                $entry,
                $cursorTime,
                $cursorId,
                ADMIN_LOG_EXPORT_BATCH_SIZE,
                $filters,
            );
            foreach ($batch as $member) {
                $written++;
                yield '['
                    . $written
                    . '/'
                    . (int) $summary['group_count']
                    . "]\n";
                yield admin_log_export_text($member) . "\n";
                $cursorTime = (string) $member['created_at'];
                $cursorId = (int) $member['id'];
            }
        } while (count($batch) === ADMIN_LOG_EXPORT_BATCH_SIZE);
    }
}

/**
 * Yield every raw log matching the filters in the requested chronological order.
 * @param array{category:string,severities:array<int,string>,q:string,time_sort:string} $filters Validated semantic filters, independent of pagination.
 * @return \Generator<int,string> Complete diagnostic text chunks; no display-page truncation.
 */
function admin_log_filtered_text_chunks(array $filters): \Generator
{
    if (!admin_log_schema_ready()) {
        return;
    }
    $cursorTime = null;
    $cursorId = 0;
    do {
        $batch = admin_log_model_filtered_export_batch(
            $filters,
            $cursorTime,
            $cursorId,
            ADMIN_LOG_EXPORT_BATCH_SIZE,
            array_keys(admin_log_category_options()),
            array_keys(admin_log_severity_options()),
        );
        foreach ($batch as $entry) {
            yield admin_log_export_text($entry) . "\n";
            $cursorTime = (string) $entry['created_at'];
            $cursorId = (int) $entry['id'];
        }
    } while (count($batch) === ADMIN_LOG_EXPORT_BATCH_SIZE);
}

/**
 * Build the fixed header used by grouped plain-text log exports.
 *
 * @param array<string,int|string|null> $entry Representative grouped log row.
 * @param int $groupCount Group count value.
 * @return string Fixed text header describing the grouped event and its count/time boundaries.
 */
function admin_log_export_group_header_text(
    array $entry,
    int $groupCount,
): string {
    $lines = [
        admin_log_english_t(
            'admin.logs.export.title',
            'PHP Gallery admin log event',
        ),
        str_repeat('=', 60),
        admin_log_english_t(
            'admin.logs.export.event_key',
            'Event key: {value}',
            ['value' => (string) ($entry['event_key'] ?? '')],
        ),
        admin_log_english_t('admin.logs.group_count', 'Grouped entries')
            . ': '
            . max(0, $groupCount),
        admin_log_english_t('admin.logs.first_seen', 'First seen')
            . ': '
            . (string) (
                $entry['first_created_at']
                ?? $entry['created_at']
                ?? ''
            ),
        admin_log_english_t('admin.logs.latest_seen', 'Latest seen')
            . ': '
            . (string) (
                $entry['latest_created_at']
                ?? $entry['created_at']
                ?? ''
            ),
        '',
    ];
    return implode("\n", $lines) . "\n";
}

/**
 * Build a plain-text diagnostic export for a grouped admin log summary.
 *
 * @param array<string,int|string|null> $entry Representative grouped log row.
 * @param list<array<string,int|string|null>> $groupMembers Raw log rows belonging to the group.
 * @return string Text result for the caller.
 */
function admin_log_export_group_text(array $entry, array $groupMembers): string
{
    $groupCount = count($groupMembers);
    $text = admin_log_export_group_header_text($entry, $groupCount);
    foreach ($groupMembers as $index => $member) {
        $text .= '[' . ($index + 1) . '/' . $groupCount . "]\n";
        $text .= admin_log_export_text($member) . "\n";
    }
    return $text;
}

/**
 * Update one admin-log status through the constrained legacy predicate bridge.
 *
 * @param string $whereSql Legacy predicate, accepted only as `id = ?`.
 * @param list<int|string> $whereParams Single log identifier parameter.
 * @param string $status Target workflow status key.
 * @return int Number of rows updated (zero or one).
 */
function admin_log_update_status_where(
    string $whereSql,
    array $whereParams,
    string $status,
): int {
    // Compatibility bridge retained for historical internal callers. New code must
    // use semantic status operations instead of passing SQL predicates across layers.
    if (trim($whereSql) === 'id = ?' && count($whereParams) === 1) {
        $logId = (int) $whereParams[0];
        if ($logId <= 0) {
            return 0;
        }
        return admin_log_model_update_status($logId, $status, now_sql())
            ? 1
            : 0;
    }
    throw new RuntimeException(
        'Direct Admin log SQL predicates are no longer supported by the service layer.',
    );
}

/**
 * Update one Admin log's workflow status, failing when the status, schema, or row update is invalid.
 *
 * @param int $logId Admin log identifier.
 * @param string $status Target key from the supported workflow statuses.
 * @return void Returns normally only after the row update succeeds; throws on an invalid status, unavailable schema, or missing row.
 */
function admin_log_update_status(int $logId, string $status): void
{
    if (!isset(admin_log_status_options()[$status])) {
        throw new RuntimeException('Invalid log status.');
    }
    if (!admin_log_schema_ready() && !ensure_admin_log_status_schema()) {
        throw new RuntimeException('Admin log schema is not ready.');
    }
    if (!admin_log_model_update_status($logId, $status, now_sql())) {
        throw new RuntimeException('Admin log entry was not updated.');
    }
}

/**
 * Update every admin log row that belongs to one grouped hash.
 *
 * @param string $groupHash Group hash value.
 * @param string $status Status value.
 * @return int Integer result for the caller.
 */
function admin_log_update_group_status(string $groupHash, string $status): int
{
    $groupHash = trim($groupHash);
    if ($groupHash === '') {
        throw new RuntimeException('Grouped admin log selection is invalid.');
    }
    if (!isset(admin_log_status_options()[$status])) {
        throw new RuntimeException('Invalid log status.');
    }
    if (!admin_log_schema_ready() && !ensure_admin_log_status_schema()) {
        throw new RuntimeException('Admin log schema is not ready.');
    }
    $updatedRows = admin_log_model_update_group_status(
        $groupHash,
        $status,
        now_sql(),
    );
    if ($updatedRows <= 0) {
        throw new RuntimeException('Grouped admin log rows were not updated.');
    }
    return $updatedRows;
}
