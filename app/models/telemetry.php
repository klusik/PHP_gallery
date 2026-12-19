<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/telemetry.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns telemetry persistence and reporting queries independently of HTTP and presentation.
 *
 * Responsibilities:
 *   - Persist normalized anonymous telemetry events, sessions, and hourly aggregates
 *   - Persist telemetry settings
 *   - Read bounded telemetry dashboard and report data
 *   - Roll hourly telemetry into daily aggregates and delete expired telemetry rows
 *   - Keep telemetry SQL out of service orchestration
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
 *   - Callers must normalize domain values and validate schema capability before writes.
 *   - Dynamic table/column/dimension identifiers are constrained by explicit allowlists.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Models;

use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;
use function Gallery\Core\db;

/**
 * Bound the compatibility retention helper when no batch size is passed.
 * Type: integer.
 * Units: rows per DELETE statement.
 * Scope: telemetry retention model default only.
 * Consumers: telemetry_model_delete_older_than compatibility callers.
 * Rationale: legacy callers must remain bounded; the scheduled service supplies its configured limit.
 */
const TELEMETRY_MODEL_DEFAULT_DELETE_BATCH = 2000;

/**
 * Bound the small request-local settings snapshot, with room for new settings.
 * Type: integer. Units: settings rows. Scope: one telemetry settings table.
 * Consumers: collection, SQL observation and Admin settings reads.
 * Rationale: The installation has a fixed set of policy and maintenance keys.
 */
const TELEMETRY_MODEL_SETTINGS_MAX_ROWS = 128;

/**
 * Bound distinct raw-event groups returned in an authenticated storage report.
 * Type: integer. Units: event-name/source groups. Scope: one storage report.
 * Consumers: Admin HTML telemetry export.
 * Rationale: Covers the built-in event families while bounding unexpected historical names.
 */
const TELEMETRY_MODEL_RAW_REPORT_GROUP_LIMIT = 100;

/**
 * Bound the anonymous ingestion transaction and its multi-row statements.
 * Type: integer. Units: events per request. Scope: one browser batch.
 * Consumers: browser ingestion, raw history, session and hourly writes.
 * Rationale: Keep the existing HTTP admission bound and at most 870 placeholders.
 */
const TELEMETRY_MODEL_COLLECTION_BATCH_ROWS = 30;

/**
 * Bound database-query telemetry writes without approaching driver parameter limits.
 * Type: integer.
 * Units: aggregate rows per INSERT (thirteen placeholders per row).
 * Scope: one database observer flush or compatibility writer call.
 * Consumers: telemetry_model_upsert_db_query_metric_aggregates.
 * Rationale: 64 rows amortize round trips with 832 parameters, below SQLite's
 * historical 999-variable ceiling and MySQL/MariaDB prepared-statement limits.
 */
const TELEMETRY_MODEL_QUERY_METRIC_BATCH_ROWS = 64;

/**
 * Bound retries for a telemetry statement known to have rolled back.
 * Type: integer.
 * Units: total execute attempts for one atomic batch statement.
 * Scope: database-query telemetry UPSERT only.
 * Consumers: telemetry_model_upsert_db_query_metric_aggregates().
 * Rationale: one retry can recover a transient InnoDB deadlock without replaying
 * earlier committed batches or extending a foreground request without bound.
 */
const TELEMETRY_MODEL_QUERY_METRIC_MAX_ATTEMPTS = 2;

/**
 * Bound the pause before retrying a rolled-back telemetry statement.
 * Type: integer.
 * Units: microseconds.
 * Scope: database-query telemetry UPSERT only.
 * Consumers: telemetry_model_upsert_db_query_metric_aggregates().
 * Rationale: yield briefly after a known lock conflict while limiting request-tail cost.
 */
const TELEMETRY_MODEL_QUERY_METRIC_RETRY_DELAY_US = 5000;

/**
 * Bound the default hourly table cardinality report to its busiest metrics.
 * Type: integer. Units: metric rows per report.
 * Scope: hourly metric cardinality queries with no caller-supplied limit.
 * Consumers: telemetry_model_report_hourly_metric_cardinality().
 * Rationale: Return a compact top-30 summary when the caller uses the model default.
 */
const TELEMETRY_MODEL_HOURLY_CARDINALITY_DEFAULT_LIMIT = 30;

/**
 * Return a constrained SQL predicate for telemetry traffic segmentation.
 *
 * Controllers/services pass only semantic segment names. SQL stays owned here
 * and the qualified device_type column is restricted to known report aliases.
 * @param string $trafficSegment Normalized technical traffic segment, not proof of a human visitor.
 * @param string $deviceColumn Model-owned validated device column identifier.
 * @return string Result of the documented operation.
 */
function telemetry_model_traffic_segment_condition(
    string $trafficSegment,
    string $deviceColumn = 'device_type',
): string {
    if (!in_array($deviceColumn, ['device_type', 'm.device_type'], true)) {
        throw new InvalidArgumentException(
            'Unsupported telemetry traffic-segment column.',
        );
    }
    return match ($trafficSegment) {
        'all' => '',
        'non_bot' => ' AND '
            . $deviceColumn
            . " IN ('desktop', 'tablet', 'phone')",
        'bot' => ' AND ' . $deviceColumn . " = 'bot'",
        'unknown' => ' AND ' . $deviceColumn . " = 'unknown'",
        default => throw new InvalidArgumentException(
            'Unsupported telemetry traffic segment.',
        ),
    };
}

/**
 * Execute one telemetry-report statement while collecting request-local SQL runtime evidence.
 *
 * The profiler is intentionally in-memory only. It stores a bounded operation label and timing
 * counters, never SQL text, bound values, result rows, or database error messages. Production
 * exports can therefore identify expensive report query families without creating recursive
 * telemetry writes or increasing persistent telemetry cardinality.
 * @param \PDOStatement $statement Prepared statement to execute.
 * @param array<array-key,mixed> $params Bound statement parameters.
 * @param string $profileKey Bounded source-owned report operation identifier.
 * @return void No return value; effects are recorded in the owned state.
 */
function telemetry_model_profiled_report_execute(
    \PDOStatement $statement,
    array $params,
    string $profileKey,
): void {
    static $allowedKeys = [
        'metric_sum',
        'metric_events',
        'top_photos',
        'longest_photos',
        'cache_mix',
        'storage_sizes',
        'storage_table_scan',
        'hourly_metric_cardinality',
        'session_summary',
        'daily_trends',
        'daily_sessions',
        'top_galleries',
        'top_routes',
        'metric_distribution',
        'session_distribution',
        'performance_metrics',
        'client_errors',
        'recent_events',
        'database_summary',
        'database_totals',
        'database_fingerprints',
        'job_runs',
        'rollup_consistency_hourly',
        'rollup_consistency_daily',
        'photo_open_origins',
        'database_fingerprints_volume',
        'cache_phases',
    ];
    if (!in_array($profileKey, $allowedKeys, true)) {
        throw new InvalidArgumentException(
            'Unsupported telemetry report query profile key.',
        );
    }

    $startedNs = hrtime(true);
    $ok = false;
    try {
        $statement->execute($params);
        $ok = true;
    } finally {
        $elapsedMs = max(0.0, (hrtime(true) - $startedNs) / 1_000_000);
        if (
            !isset($GLOBALS['cms_telemetry_report_query_profile'])
            || !is_array($GLOBALS['cms_telemetry_report_query_profile'])
        ) {
            $GLOBALS['cms_telemetry_report_query_profile'] = [];
        }
        if (
            !isset($GLOBALS['cms_telemetry_report_query_profile'][$profileKey])
        ) {
            $GLOBALS['cms_telemetry_report_query_profile'][$profileKey] = [
                'operation' => $profileKey,
                'calls' => 0,
                'failed_calls' => 0,
                'total_ms' => 0.0,
                'max_ms' => 0.0,
            ];
        }
        $row = &$GLOBALS['cms_telemetry_report_query_profile'][$profileKey];
        $row['calls'] = (int) $row['calls'] + 1;
        $row['failed_calls'] = (int) $row['failed_calls'] + ($ok ? 0 : 1);
        $row['total_ms'] = (float) $row['total_ms'] + $elapsedMs;
        $row['max_ms'] = max((float) $row['max_ms'], $elapsedMs);
        unset($row);
    }
}

/**
 * Reset request-local telemetry report SQL timing evidence.
 *
 * @return void Clears the current request's operation counters and durations.
 */
function telemetry_model_reset_report_query_profile(): void
{
    $GLOBALS['cms_telemetry_report_query_profile'] = [];
}

/**
 * Return request-local telemetry report SQL timing evidence.
 *
 * @return array<int,array{operation:string,calls:int,failed_calls:int,total_ms:float,avg_ms:float,max_ms:float}> Rows containing operation name and call/failure counts with total, average, and maximum elapsed milliseconds.
 */
function telemetry_model_report_query_profile(): array
{
    $state = $GLOBALS['cms_telemetry_report_query_profile'] ?? [];
    if (!is_array($state)) {
        return [];
    }

    $rows = [];
    foreach ($state as $profileKey => $row) {
        if (!is_array($row)) {
            continue;
        }
        $calls = max(0, (int) ($row['calls'] ?? 0));
        $totalMs = max(0.0, (float) ($row['total_ms'] ?? 0.0));
        $rows[] = [
            'operation' => (string) $profileKey,
            'calls' => $calls,
            'failed_calls' => max(0, (int) ($row['failed_calls'] ?? 0)),
            'total_ms' => $totalMs,
            'avg_ms' => $calls > 0 ? $totalMs / $calls : 0.0,
            'max_ms' => max(0.0, (float) ($row['max_ms'] ?? 0.0)),
        ];
    }
    usort($rows, static function (array $left, array $right): int {
        $totalCompare =
            (float) ($right['total_ms'] ?? 0.0)
            <=> (float) ($left['total_ms'] ?? 0.0);
        if ($totalCompare !== 0) {
            return $totalCompare;
        }
        return strcmp(
            (string) ($left['operation'] ?? ''),
            (string) ($right['operation'] ?? ''),
        );
    });
    return $rows;
}

/**
 * Persist a browser batch atomically across raw, session and hourly storage.
 *
 * @param list<list<scalar|null>> $events Normalized raw event rows in browser order.
 * @param list<array<string,scalar|null>> $sessions Ordered session deltas.
 * @param list<list<scalar|null>> $hourly Ordered hourly samples.
 * @return void Returns after the complete transaction commits.
 */
function telemetry_model_store_collection(
    array $events,
    array $sessions,
    array $hourly,
): void {
    $pdo = db();
    if (!$pdo->beginTransaction()) {
        throw new \RuntimeException('Telemetry transaction could not start.');
    }
    try {
        telemetry_model_write_collection_rows(
            $pdo,
        'INSERT INTO telemetry_events (
        occurred_at, received_at, event_name, source, session_hash, request_id, route_name, page_kind,
        gallery_id, image_id, referrer_category, browser_family, browser_major_bucket, os_family, device_type,
        viewport_class, locale_bucket, country_code, duration_ms_capped, value_count, value_bytes, value_ms,
        value_bucket, cache_result, media_variant, http_status, error_kind, sampled_rate, context_json
            )',
            $events,
            29,
        );
        telemetry_model_upsert_sessions($pdo, $sessions);
        telemetry_model_upsert_hourly_metrics($hourly);
        if (!$pdo->commit()) {
            throw new \RuntimeException('Telemetry transaction commit was unconfirmed.');
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Resolve optional browser-supplied gallery and image references in bulk.
 *
 * Missing references are omitted from telemetry without changing browser
 * receipts. The actual foreign keys still protect against concurrent deletion.
 *
 * @param list<int> $galleryIds Distinct positive gallery identifiers.
 * @param list<int> $imageIds Distinct positive image identifiers.
 * @return array{gallery_id:array<int,true>,image_id:array<int,true>} Existing references.
 */
function telemetry_model_collection_references(array $galleryIds, array $imageIds): array
{
    $found = ['gallery_id' => [], 'image_id' => []];
    foreach (['galleries' => ['gallery_id', $galleryIds], 'images' => ['image_id', $imageIds]]
        as $table => [$key, $ids]) {
        if ($ids === []) {
            continue;
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare('SELECT id FROM ' . $table . ' WHERE id IN (' . $in . ')');
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $found[$key][(int) $id] = true;
        }
    }
    return $found;
}

/**
 * Create or update normalized anonymous telemetry session rows.
 *
 * @param PDO $pdo Shared connection with the collection transaction.
 * @param list<array<string,scalar|null>> $rows Ordered telemetry_sessions upsert rows.
 * @return void Creates the session or advances its counters and last-seen fields.
 */
function telemetry_model_upsert_sessions(PDO $pdo, array $rows): void
{
    telemetry_model_write_collection_rows($pdo, 'INSERT INTO telemetry_sessions (
        session_hash, started_at, last_seen_at, first_route_name, last_route_name, first_gallery_id, last_gallery_id,
        first_image_id, last_image_id, entry_referrer_category, browser_family, browser_major_bucket, os_family,
        device_type, viewport_class, locale_bucket, country_code, page_view_count, photo_view_count,
        duration_seconds_capped, bounced, exit_route_name, created_at, updated_at
    )', $rows, 24, '
    ON DUPLICATE KEY UPDATE
        last_gallery_id = IF(VALUES(last_seen_at) >= last_seen_at,
            COALESCE(VALUES(last_gallery_id), last_gallery_id),
            COALESCE(last_gallery_id, VALUES(last_gallery_id))),
        last_image_id = IF(VALUES(last_seen_at) >= last_seen_at,
            COALESCE(VALUES(last_image_id), last_image_id),
            COALESCE(last_image_id, VALUES(last_image_id))),
        bounced = IF(page_view_count + VALUES(page_view_count) <= 1, 1, 0),
        page_view_count = LEAST(65535, page_view_count + VALUES(page_view_count)),
        photo_view_count = LEAST(65535, photo_view_count + VALUES(photo_view_count)),
        duration_seconds_capped = LEAST(4294967295, duration_seconds_capped + VALUES(duration_seconds_capped)),
        last_route_name = IF(VALUES(last_seen_at) >= last_seen_at, VALUES(last_route_name), last_route_name),
        exit_route_name = IF(VALUES(last_seen_at) >= last_seen_at, VALUES(exit_route_name), exit_route_name),
        last_seen_at = GREATEST(last_seen_at, VALUES(last_seen_at)),
        updated_at = GREATEST(updated_at, VALUES(updated_at))');
}

/**
 * Add normalized samples to hourly telemetry aggregates.
 *
 * @param list<list<scalar|null>> $rows Ordered telemetry_hourly_metrics upsert rows.
 * @return void Accumulates samples and updates the observed extrema.
 */
function telemetry_model_upsert_hourly_metrics(array $rows): void
{
    telemetry_model_write_collection_rows(db(), 'INSERT INTO telemetry_hourly_metrics (
        bucket_start, metric_name, route_name, page_kind, gallery_id, image_id, browser_family, os_family,
        device_type, viewport_class, country_code, referrer_category, media_variant, cache_result,
        sample_count, event_count, value_sum, value_min, value_max, updated_at
    )', $rows, 20, '
    ON DUPLICATE KEY UPDATE
        sample_count = sample_count + VALUES(sample_count),
        event_count = event_count + VALUES(event_count),
        value_sum = value_sum + VALUES(value_sum),
        value_min = IF(value_min IS NULL, VALUES(value_min), LEAST(value_min, VALUES(value_min))),
        value_max = IF(value_max IS NULL, VALUES(value_max), GREATEST(value_max, VALUES(value_max))),
        updated_at = GREATEST(updated_at, VALUES(updated_at))');
}

/**
 * Execute one bounded multi-row statement for an owned collection table.
 *
 * @param PDO $pdo Shared collection connection.
 * @param string $insert Fixed INSERT prefix and column list owned by this model.
 * @param list<array<array-key,scalar|null>> $rows Values in column order.
 * @param int $width Number of fields in one row for the target table.
 * @param string $update Fixed duplicate-key clause, when the table is aggregated.
 * @return void Empty batches perform no SQL.
 */
function telemetry_model_write_collection_rows(
    PDO $pdo,
    string $insert,
    array $rows,
    int $width,
    string $update = '',
): void {
    if ($rows === []) {
        return;
    }
    if (count($rows) > TELEMETRY_MODEL_COLLECTION_BATCH_ROWS) {
        throw new InvalidArgumentException('Telemetry collection batch is too large.');
    }
    $params = [];
    foreach ($rows as $row) {
        if (count($row) !== $width) {
            throw new InvalidArgumentException('Invalid telemetry collection row width.');
        }
        array_push($params, ...array_values($row));
    }
    $tuple = '(' . implode(', ', array_fill(0, $width, '?')) . ')';
    $values = implode(', ', array_fill(0, count($rows), $tuple));
    $stmt = $pdo->prepare($insert . ' VALUES ' . $values . $update);
    if ($stmt === false || !$stmt->execute($params)) {
        throw new \RuntimeException('Telemetry collection statement could not execute.');
    }
}

/**
 * Read one telemetry setting value.
 * @param string $key Setting key.
 * @return string|false Raw database value or false when missing.
 */
function telemetry_model_setting(string $key): string|false
{
    $stmt = db()->prepare(
        'SELECT setting_value FROM telemetry_settings WHERE setting_key = ?',
    );
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? false : (string) $value;
}

/**
 * Persist one telemetry setting value.
 * @param string $key Setting key.
 * @param string $value Setting value.
 * @param string $now SQL timestamp.

 * @return void No value; persists the supplied telemetry event, setting, or query aggregate.
 */
function telemetry_model_set_setting(
    string $key,
    string $value,
    string $now,
): void {
    $stmt = db()->prepare(
        'INSERT INTO telemetry_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
    );
    $stmt->execute([$key, $value, $now]);
}

/**
 * Persist the two settings that select a SQL diagnostic mode atomically.
 *
 * @param bool $enabled Whether SQL observations are enabled.
 * @param bool $fingerprints Whether observations include detailed fingerprints.
 * @param string $now SQL timestamp shared by both settings.
 * @return void Persists both values in one statement.
 */
function telemetry_model_set_database_mode(bool $enabled, bool $fingerprints, string $now): void
{
    $stmt = db()->prepare(
        'INSERT INTO telemetry_settings (setting_key, setting_value, updated_at)'
            . " VALUES ('telemetry_database_enabled', ?, ?),"
            . " ('telemetry_database_fingerprints_enabled', ?, ?)"
            . ' ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
    );
    $stmt->execute([$enabled ? '1' : '0', $now, $fingerprints ? '1' : '0', $now]);
}

/**
 * Return all telemetry setting rows.
 *
 * @return array<int,array<string,mixed>> Setting rows.
 */
function telemetry_model_all_settings(): array
{
    // Read one extra row to fail closed rather than use a truncated policy.
    $rows = db()
        ->query(
            'SELECT setting_key, setting_value FROM telemetry_settings ORDER BY setting_key LIMIT '
                . (TELEMETRY_MODEL_SETTINGS_MAX_ROWS + 1),
        )
        ->fetchAll();
    if (count($rows) > TELEMETRY_MODEL_SETTINGS_MAX_ROWS) {
        throw new \RuntimeException('Telemetry settings exceed the supported snapshot size.');
    }
    return $rows;
}

/**
 * Detect Setup Wizard and other callers holding an active settings transaction.
 *
 * @return bool Whether the shared request connection is in a transaction.
 */
function telemetry_model_settings_in_transaction(): bool
{
    return db()->inTransaction();
}

/**
 * Return the aggregate value sum for one metric in a day window.

 * @param string $metricName Metric name to aggregate or filter.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param int $days Lookback window in days.
 * @return float Aggregate result produced by the telemetry query.
 */
function telemetry_model_metric_sum(
    string $metricName,
    int $days,
    string $trafficSegment = 'all',
): float {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT COALESCE(SUM(value_sum), 0) FROM telemetry_hourly_metrics WHERE metric_name = ? AND bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$metricName, $days],
        'metric_sum',
    );
    return (float) $stmt->fetchColumn();
}

/**
 * Return the aggregate event count for one metric in a day window.

 * @param string $metricName Metric name to aggregate or filter.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param int $days Lookback window in days.
 * @return int Number of matching telemetry rows.
 */
function telemetry_model_metric_events(
    string $metricName,
    int $days,
    string $trafficSegment = 'all',
): int {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT COALESCE(SUM(event_count), 0) FROM telemetry_hourly_metrics WHERE metric_name = ? AND bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$metricName, $days],
        'metric_events',
    );
    return (int) $stmt->fetchColumn();
}

/**
 * Return top viewed photo rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param bool $includePublicPaths Whether verified public-path columns may be read.
 * @return list<array{id:int|string,filename:string,gallery_id:int|string,
 *     gallery_slug:string,gallery_title:string,image_url_slug:?string,
 *     gallery_url_path:?string,image_modified_at:?string,
 *     photo_views:int|string}> Ranked photo identities,
 *     safe route metadata when available, and aggregate view counts.
 */
function telemetry_model_top_photos(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
    bool $includePublicPaths = false,
): array {
    $limit = max(1, min(50, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition(
        $trafficSegment,
        'm.device_type',
    );
    // Optional path columns must not break reports on an older schema.
    $paths = $includePublicPaths
        ? 'i.url_slug AS image_url_slug, g.url_path AS gallery_url_path, i.modified_at AS image_modified_at'
        : 'NULL AS image_url_slug, NULL AS gallery_url_path, NULL AS image_modified_at';
    $groupPaths = $includePublicPaths ? ', i.url_slug, g.url_path, i.modified_at' : '';
    $stmt = db()->prepare(
        'SELECT i.id, i.filename, i.gallery_id, g.slug AS gallery_slug, '
            . $paths . ', g.title AS gallery_title, SUM(m.event_count) AS photo_views
        FROM telemetry_hourly_metrics m
        JOIN images i ON i.id = m.image_id
        JOIN galleries g ON g.id = i.gallery_id
        WHERE m.metric_name = ? AND m.bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND m.image_id > 0'
            . $segmentSql
            . '
        GROUP BY i.id, i.filename, i.gallery_id, g.title, g.slug'
            . $groupPaths . '
        ORDER BY photo_views DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        ['photo.views', $days],
        'top_photos',
    );
    return $stmt->fetchAll();
}

/**
 * Return longest viewed photo rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param bool $includePublicPaths Whether verified public-path columns may be read.
 * @return list<array{id:int|string,filename:string,gallery_id:int|string,
 *     gallery_slug:string,gallery_title:string,image_url_slug:?string,
 *     gallery_url_path:?string,image_modified_at:?string,
 *     avg_view_seconds:float|string,
 *     view_count:int|string}> Ranked photo identities, optional route metadata,
 *     average capped duration and sample counts.
 */
function telemetry_model_longest_viewed_photos(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
    bool $includePublicPaths = false,
): array {
    $limit = max(1, min(50, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition(
        $trafficSegment,
        'm.device_type',
    );
    // Keep the passive legacy report available without optional route columns.
    $paths = $includePublicPaths
        ? 'i.url_slug AS image_url_slug, g.url_path AS gallery_url_path, i.modified_at AS image_modified_at'
        : 'NULL AS image_url_slug, NULL AS gallery_url_path, NULL AS image_modified_at';
    $groupPaths = $includePublicPaths ? ', i.url_slug, g.url_path, i.modified_at' : '';
    $stmt = db()->prepare(
        'SELECT i.id, i.filename, i.gallery_id, g.slug AS gallery_slug, '
            . $paths . ', g.title AS gallery_title, SUM(m.value_sum) / NULLIF(SUM(m.event_count), 0) AS avg_view_seconds, SUM(m.event_count) AS view_count
        FROM telemetry_hourly_metrics m
        JOIN images i ON i.id = m.image_id
        JOIN galleries g ON g.id = i.gallery_id
        WHERE m.metric_name = ? AND m.bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND m.image_id > 0'
            . $segmentSql
            . '
        GROUP BY i.id, i.filename, i.gallery_id, g.title, g.slug'
            . $groupPaths . '
        HAVING view_count > 0
        ORDER BY avg_view_seconds DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        ['photo.view_seconds', $days],
        'longest_photos',
    );
    return $stmt->fetchAll();
}

/**
 * Return a bounded distribution of semantic photo opens per anonymous session.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{bucket:string,sessions:int,photo_opens:int,avg_opens:float,max_opens:int,bucket_order:int}> Rows containing the session-open bucket, session/open counts, average, maximum, and sort order.
 */
function telemetry_model_report_photo_open_session_buckets(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        "SELECT
        CASE
            WHEN photo_view_count = 0 THEN '0'
            WHEN photo_view_count = 1 THEN '1'
            WHEN photo_view_count BETWEEN 2 AND 5 THEN '2_5'
            WHEN photo_view_count BETWEEN 6 AND 10 THEN '6_10'
            WHEN photo_view_count BETWEEN 11 AND 25 THEN '11_25'
            WHEN photo_view_count BETWEEN 26 AND 50 THEN '26_50'
            WHEN photo_view_count BETWEEN 51 AND 100 THEN '51_100'
            ELSE '101_plus'
        END AS bucket,
        COUNT(*) AS sessions,
        COALESCE(SUM(photo_view_count), 0) AS photo_opens,
        COALESCE(AVG(photo_view_count), 0) AS avg_opens,
        COALESCE(MAX(photo_view_count), 0) AS max_opens,
        CASE
            WHEN photo_view_count = 0 THEN 0
            WHEN photo_view_count = 1 THEN 1
            WHEN photo_view_count BETWEEN 2 AND 5 THEN 2
            WHEN photo_view_count BETWEEN 6 AND 10 THEN 3
            WHEN photo_view_count BETWEEN 11 AND 25 THEN 4
            WHEN photo_view_count BETWEEN 26 AND 50 THEN 5
            WHEN photo_view_count BETWEEN 51 AND 100 THEN 6
            ELSE 7
        END AS bucket_order
        FROM telemetry_sessions
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)"
            . $segmentSql
            . '
        GROUP BY bucket, bucket_order
        ORDER BY bucket_order ASC',
    );
    $stmt->execute([$days]);
    return $stmt->fetchAll();
}

/**
 * Return aggregate outlier-oriented photo-open session counters.
 * @param int $threshold Photo-open count above which a session is counted.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array{sessions:int,photo_opens:int,avg_opens_per_session:float,max_opens_per_session:int,sessions_above_threshold:int} Aggregate session and photo-open counters including average, maximum, and above-threshold count.
 */
function telemetry_model_report_photo_open_anomaly_summary(
    int $days,
    int $threshold,
    string $trafficSegment = 'all',
): array {
    $threshold = max(1, min(10000, $threshold));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare('SELECT
        COUNT(*) AS sessions,
        COALESCE(SUM(photo_view_count), 0) AS photo_opens,
        COALESCE(AVG(photo_view_count), 0) AS avg_opens_per_session,
        COALESCE(MAX(photo_view_count), 0) AS max_opens_per_session,
        SUM(CASE WHEN photo_view_count > ? THEN 1 ELSE 0 END) AS sessions_above_threshold
        FROM telemetry_sessions
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
        . $segmentSql);
    $stmt->execute([$threshold, $days]);
    return $stmt->fetch() ?: [];
}

/**
 * Return galleries with unusually high raw-event photo opens per anonymous session.
 *
 * This query intentionally exposes only aggregate counts. Session hashes stay inside
 * the grouping subquery and are never returned to the presentation layer.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param int $minSessions Minimum sessions required for a gallery row.
 * @param int $limit Maximum number of rows returned.
 * @return array<int,array{gallery_id:int,title:string,sessions:int,photo_opens:int,avg_opens_per_session:float,max_opens_per_session:int}> Rows containing gallery identity/title and aggregate session/open counts and averages.
 */
function telemetry_model_report_gallery_photo_opens_per_session(
    int $days,
    int $minSessions,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $minSessions = max(1, min(1000, $minSessions));
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        "SELECT g.id AS gallery_id, g.title,
        COUNT(*) AS sessions,
        SUM(session_opens.photo_opens) AS photo_opens,
        AVG(session_opens.photo_opens) AS avg_opens_per_session,
        MAX(session_opens.photo_opens) AS max_opens_per_session
        FROM (
            SELECT session_hash, gallery_id, COUNT(*) AS photo_opens
            FROM telemetry_events
            WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
              AND event_name = 'public.photo.opened'
              AND session_hash IS NOT NULL
              AND gallery_id IS NOT NULL"
            . $segmentSql
            . '
            GROUP BY session_hash, gallery_id
        ) session_opens
        JOIN galleries g ON g.id = session_opens.gallery_id
        GROUP BY g.id, g.title
        HAVING COUNT(*) >= ?
        ORDER BY avg_opens_per_session DESC, photo_opens DESC
        LIMIT '
            . $limit,
    );
    $stmt->execute([$days, $minSessions]);
    return $stmt->fetchAll();
}

/**
 * Return privacy-safe photo-open activation-origin counts from retained raw events.
 *
 * @return array<int,array{label:string,events:int}> Rows containing activation-origin labels and event counts.
 * @param int $days Report lookback or configured retention age in days.
 * @param string $trafficSegment Normalized technical traffic segment, not proof of a human visitor.
 */
function telemetry_model_report_photo_open_origins(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $originSql = "CASE
        WHEN context_json IS NULL OR JSON_VALID(context_json) = 0 THEN 'legacy_unclassified'
        ELSE COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(context_json, '$.trigger')), ''), 'legacy_unclassified')
    END";
    $stmt = db()->prepare(
        'SELECT '
            . $originSql
            . " AS label, COUNT(*) AS events
        FROM telemetry_events
        WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
          AND event_name = 'public.photo.opened'"
            . $segmentSql
            . "\n        GROUP BY "
            . $originSql
            . "\n        ORDER BY events DESC, label ASC",
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days],
        'photo_open_origins',
    );
    return $stmt->fetchAll();
}

/**
 * Return browser-family mix rows.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{browser_family:string,sessions:int}> Rows containing browser family and session count.
 */
function telemetry_model_browser_mix(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT browser_family, COUNT(*) AS sessions FROM telemetry_sessions WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql
            . ' GROUP BY browser_family ORDER BY sessions DESC',
    );
    $stmt->execute([$days]);
    return $stmt->fetchAll();
}

/**
 * Return cache-result distribution rows.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{cache_result:?string,events:int}> Rows containing cache result and aggregate event count.
 */
function telemetry_model_cache_mix(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT cache_result, SUM(event_count) AS events FROM telemetry_hourly_metrics WHERE metric_name LIKE ? AND bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql
            . ' GROUP BY cache_result ORDER BY events DESC',
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        ['cache.%', $days],
        'cache_mix',
    );
    return $stmt->fetchAll();
}

/**
 * Return a telemetry table row count from the constrained report allowlist.

 * @param string $tableName Table name from the model-owned report allowlist.
 * @return int Number of matching telemetry rows.
 */
function telemetry_model_report_table_count(string $tableName): int
{
    $allowedTables = [
        'telemetry_events',
        'telemetry_sessions',
        'telemetry_hourly_metrics',
        'telemetry_daily_metrics',
        'telemetry_db_query_metrics',
        'telemetry_job_runs',
    ];
    if (!in_array($tableName, $allowedTables, true)) {
        throw new InvalidArgumentException(
            'Unsupported telemetry report table.',
        );
    }
    return (int) db()
        ->query('SELECT COUNT(*) FROM ' . $tableName)
        ->fetchColumn();
}

/**
 * Return bounded storage/growth diagnostics for the persisted telemetry tables.
 *
 * Table and timestamp identifiers are owned by this model and never come from
 * request input. Exact row counts intentionally replace the separate COUNT(*)
 * queries already used by the export so the diagnostic snapshot does not add
 * duplicate table scans merely to show storage metadata.
 * @param int $recentDays Recent growth window in days.
 * @return array<string,mixed> Storage diagnostics keyed as rows for presentation.
 * @param array<string,int> $retentionByTable Configured retention days keyed by the bounded telemetry table names.
 * @param ?string $checkpoint Exclusive archival checkpoint for hourly deletion.
 */
function telemetry_model_report_storage_diagnostics(
    int $recentDays = 7,
    array $retentionByTable = [],
    ?string $checkpoint = null,
): array {
    $recentDays = max(1, min(30, $recentDays));
    $tableColumns = [
        'telemetry_events' => 'occurred_at',
        'telemetry_sessions' => 'last_seen_at',
        'telemetry_hourly_metrics' => 'bucket_start',
        'telemetry_daily_metrics' => 'bucket_date',
        'telemetry_db_query_metrics' => 'bucket_start',
        'telemetry_job_runs' => 'started_at',
    ];

    $sizeStmt = db()->prepare(
        'SELECT table_name AS table_name, COALESCE(data_length, 0) AS data_bytes,'
            . ' COALESCE(index_length, 0) AS index_bytes, data_free AS free_bytes'
            . ' FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE() AND table_name IN ('
            . implode(',', array_fill(0, count($tableColumns), '?'))
            . ')',
    );
    telemetry_model_profiled_report_execute(
        $sizeStmt,
        array_keys($tableColumns),
        'storage_sizes',
    );
    $sizes = [];
    foreach ($sizeStmt->fetchAll() as $row) {
        $tableName = (string) ($row['table_name'] ?? '');
        if (!isset($tableColumns[$tableName])) {
            continue;
        }
        $sizes[$tableName] = [
            'data_bytes' => max(0, (int) ($row['data_bytes'] ?? 0)),
            'index_bytes' => max(0, (int) ($row['index_bytes'] ?? 0)),
            'free_bytes' => isset($row['free_bytes']) ? max(0, (int) $row['free_bytes']) : null,
        ];
    }

    $rows = [];
    foreach ($tableColumns as $tableName => $timestampColumn) {
        $retentionDays = max(1, min(
            3650,
            (int) ($retentionByTable[$tableName] ?? 3650),
        ));
        $hourly = $tableName === 'telemetry_hourly_metrics';
        $eligible = $hourly && $checkpoint !== null
            ? ', COALESCE(SUM(bucket_start < DATE_SUB(NOW(), INTERVAL ? DAY) AND bucket_start < ?), 0) AS eligible_rows'
            : '';
        $stmt = db()->prepare(
            'SELECT COUNT(*) AS exact_rows,'
                . ' MIN('
                . $timestampColumn
                . ') AS oldest_row,'
                . ' MAX('
                . $timestampColumn
                . ') AS newest_row,'
                . ' COALESCE(SUM(CASE WHEN '
                . $timestampColumn
                . ' >= DATE_SUB(NOW(), INTERVAL ? DAY) THEN 1 ELSE 0 END), 0) AS recent_rows'
                . ', COALESCE(SUM(CASE WHEN '
                . $timestampColumn
                . ' < DATE_SUB(NOW(), INTERVAL ? DAY) THEN 1 ELSE 0 END), 0) AS overdue_rows'
                . $eligible . ' FROM ' . $tableName,
        );
        telemetry_model_profiled_report_execute(
            $stmt,
            $eligible === '' ? [$recentDays, $retentionDays] : [$recentDays, $retentionDays, $retentionDays, $checkpoint],
            'storage_table_scan',
        );
        $row = $stmt->fetch() ?: [];
        $dataBytes = (int) ($sizes[$tableName]['data_bytes'] ?? 0);
        $indexBytes = (int) ($sizes[$tableName]['index_bytes'] ?? 0);
        $rows[] = [
            'table_name' => $tableName,
            'exact_rows' => max(0, (int) ($row['exact_rows'] ?? 0)),
            'recent_rows' => max(0, (int) ($row['recent_rows'] ?? 0)),
            'overdue_rows' => max(0, (int) ($row['overdue_rows'] ?? 0)),
            'eligible_rows' => max(0, (int) ($hourly ? ($row['eligible_rows'] ?? 0) : ($row['overdue_rows'] ?? 0))),
            'oldest_row' => $row['oldest_row'] ?? null,
            'newest_row' => $row['newest_row'] ?? null,
            'data_bytes' => max(0, $dataBytes),
            'index_bytes' => max(0, $indexBytes),
            'total_bytes' => max(0, $dataBytes + $indexBytes),
            'free_bytes' => $sizes[$tableName]['free_bytes'] ?? null,
        ];
    }
    return $rows;
}

/**
 * Group retained detailed events for the on-demand storage diagnostic.
 *
 * @param int $recentDays Growth window in days.
 * @param int $retentionDays Effective raw retention in days.
 * @return array{groups:list<array<string,mixed>>,truncated:bool} Raw counts by event
 *     type and source, newest and oldest records, and explicit coverage.
 */
function telemetry_model_report_raw_event_cardinality(int $recentDays, int $retentionDays): array
{
    $stmt = db()->prepare(
        'SELECT event_name, source, COUNT(*) AS exact_rows, MIN(occurred_at) AS oldest_row,'
            . ' MAX(occurred_at) AS newest_row,'
            . ' SUM(occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)) AS recent_rows,'
            . ' SUM(occurred_at < DATE_SUB(NOW(), INTERVAL ? DAY)) AS overdue_rows'
            . ' FROM telemetry_events GROUP BY event_name, source'
            . ' ORDER BY exact_rows DESC, event_name, source LIMIT '
            . (TELEMETRY_MODEL_RAW_REPORT_GROUP_LIMIT + 1),
    );
    telemetry_model_profiled_report_execute($stmt, [$recentDays, $retentionDays], 'storage_raw_groups');
    $rows = $stmt->fetchAll();
    return [
        'groups' => array_slice($rows, 0, TELEMETRY_MODEL_RAW_REPORT_GROUP_LIMIT),
        'truncated' => count($rows) > TELEMETRY_MODEL_RAW_REPORT_GROUP_LIMIT,
    ];
}

/**
 * Return bounded per-metric row and dimension cardinality for the hourly table.
 *
 * The query is intentionally restricted to the selected report window so an
 * administrator can measure whether Stage 6 dimension normalization is reducing
 * new aggregate growth without scanning historical retention unnecessarily.
 * @param int $days Report window in days.
 * @param int $limit Maximum metric rows returned, clamped to 1–50 and defaulting to 30.
 * @return array<int,array<string,mixed>> Metric cardinality diagnostics.
 */
function telemetry_model_report_hourly_metric_cardinality(
    int $days,
    int $limit = TELEMETRY_MODEL_HOURLY_CARDINALITY_DEFAULT_LIMIT,
): array {
    $days = max(1, min(3650, $days));
    $limit = max(1, min(50, $limit));
    $stmt = db()->prepare('SELECT metric_name,
        COUNT(*) AS row_count,
        COUNT(DISTINCT route_name) AS route_cardinality,
        COUNT(DISTINCT page_kind) AS page_kind_cardinality,
        COUNT(DISTINCT gallery_id) AS gallery_cardinality,
        COUNT(DISTINCT image_id) AS image_cardinality,
        COUNT(DISTINCT browser_family) AS browser_cardinality,
        COUNT(DISTINCT os_family) AS os_cardinality,
        COUNT(DISTINCT device_type) AS device_cardinality,
        COUNT(DISTINCT viewport_class) AS viewport_cardinality,
        COUNT(DISTINCT referrer_category) AS referrer_cardinality,
        COUNT(DISTINCT media_variant) AS media_variant_cardinality,
        COUNT(DISTINCT cache_result) AS cache_cardinality
        FROM telemetry_hourly_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)
        GROUP BY metric_name
        ORDER BY row_count DESC, metric_name ASC
        LIMIT ' . $limit);
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days],
        'hourly_metric_cardinality',
    );
    return $stmt->fetchAll();
}

/**
 * Return hourly and daily aggregate totals for completed-day rollup validation.
 *
 * The comparison deliberately excludes the current partial day so a normal daily
 * rollup schedule is not reported as inconsistent merely because today's hourly
 * buckets have not yet been condensed. Traffic segmentation is applied to both
 * aggregate tables using the same bounded device_type contract.
 * @param int $completedDays Number of completed calendar days to compare.
 * @param string $trafficSegment Traffic segment selector.
 * @return array{hourly:array<int,array{metric_name:string,sample_count:int,event_count:int,value_sum:float}>,daily:array<int,array{metric_name:string,sample_count:int,event_count:int,value_sum:float}>} Hourly and daily rows keyed by metric name, with sample counts, event counts, and value sums.
 */
function telemetry_model_report_daily_rollup_consistency(
    int $completedDays,
    string $trafficSegment = 'all',
): array {
    $completedDays = max(1, min(30, $completedDays));
    $hourlySegmentSql =
        telemetry_model_traffic_segment_condition($trafficSegment);
    $dailySegmentSql =
        telemetry_model_traffic_segment_condition($trafficSegment);

    $hourlyStmt = db()->prepare(
        'SELECT metric_name,
        SUM(sample_count) AS sample_count,
        SUM(event_count) AS event_count,
        SUM(value_sum) AS value_sum
        FROM telemetry_hourly_metrics
        WHERE bucket_start >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
          AND bucket_start < CURDATE()'
            . $hourlySegmentSql
            . '
        GROUP BY metric_name
        ORDER BY metric_name ASC',
    );
    telemetry_model_profiled_report_execute(
        $hourlyStmt,
        [$completedDays],
        'rollup_consistency_hourly',
    );

    $dailyStmt = db()->prepare(
        'SELECT metric_name,
        SUM(sample_count) AS sample_count,
        SUM(event_count) AS event_count,
        SUM(value_sum) AS value_sum
        FROM telemetry_daily_metrics
        WHERE bucket_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
          AND bucket_date < CURDATE()'
            . $dailySegmentSql
            . '
        GROUP BY metric_name
        ORDER BY metric_name ASC',
    );
    telemetry_model_profiled_report_execute(
        $dailyStmt,
        [$completedDays],
        'rollup_consistency_daily',
    );

    return [
        'hourly' => $hourlyStmt->fetchAll(),
        'daily' => $dailyStmt->fetchAll(),
    ];
}

/**
 * Return sanitized EXPLAIN plans for a fixed set of telemetry report queries.
 *
 * This operator diagnostic never returns SQL text, bound values, database error
 * messages, or result data. Query definitions and profile names are source-owned,
 * while the returned plan fields are restricted to ordinary optimizer metadata.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{operation:string,status:string,select_id:?int,select_type:string,table_name:string,access_type:string,possible_keys:string,key_used:string,key_length:string,ref:string,rows_estimate:?int,filtered_percent:?float,extra:string}> Sanitized optimizer-plan rows.
 */
function telemetry_model_report_query_plans(
    int $days,
    string $trafficSegment = 'all',
): array {
    $days = max(1, min(3650, $days));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $gallerySegmentSql = telemetry_model_traffic_segment_condition(
        $trafficSegment,
        'm.device_type',
    );
    $plans = [
        'session_summary' => [
            'sql' =>
                'EXPLAIN SELECT COUNT(*) AS sessions, COALESCE(SUM(page_view_count), 0) AS page_views FROM telemetry_sessions WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
                    . $segmentSql,
            'params' => [$days],
        ],
        'daily_trends' => [
            'sql' =>
                'EXPLAIN SELECT DATE(bucket_start) AS report_date, SUM(event_count) AS event_count FROM telemetry_hourly_metrics WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)'
                    . $segmentSql
                    . ' GROUP BY DATE(bucket_start)',
            'params' => [$days],
        ],
        'top_galleries' => [
            'sql' =>
                'EXPLAIN SELECT g.id, SUM(m.event_count) AS event_count FROM telemetry_hourly_metrics m JOIN galleries g ON g.id = m.gallery_id WHERE m.bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND m.gallery_id > 0'
                    . $gallerySegmentSql
                    . ' GROUP BY g.id',
            'params' => [$days],
        ],
        'page_kind_distribution' => [
            'sql' =>
                'EXPLAIN SELECT page_kind, SUM(event_count) AS event_count FROM telemetry_hourly_metrics WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND metric_name = ?'
                    . $segmentSql
                    . ' GROUP BY page_kind',
            'params' => [$days, 'public.page_views'],
        ],
    ];

    $rows = [];
    foreach ($plans as $profileKey => $plan) {
        try {
            $stmt = db()->prepare((string) $plan['sql']);
            $stmt->execute((array) $plan['params']);
            $planRows = $stmt->fetchAll();
            if ($planRows === []) {
                $rows[] = [
                    'operation' => $profileKey,
                    'status' => 'unavailable',
                    'select_id' => null,
                    'select_type' => '',
                    'table_name' => '',
                    'access_type' => '',
                    'possible_keys' => '',
                    'key_used' => '',
                    'key_length' => '',
                    'ref' => '',
                    'rows_estimate' => null,
                    'filtered_percent' => null,
                    'extra' => '',
                ];
                continue;
            }
            foreach ($planRows as $planRow) {
                if (!is_array($planRow)) {
                    continue;
                }
                $rows[] = [
                    'operation' => $profileKey,
                    'status' => 'available',
                    'select_id' => isset($planRow['id'])
                        ? (int) $planRow['id']
                        : null,
                    'select_type' => substr(
                        (string) ($planRow['select_type'] ?? ''),
                        0,
                        40,
                    ),
                    'table_name' => substr(
                        (string) ($planRow['table'] ?? ''),
                        0,
                        80,
                    ),
                    'access_type' => substr(
                        (string) ($planRow['type'] ?? ''),
                        0,
                        40,
                    ),
                    'possible_keys' => substr(
                        (string) ($planRow['possible_keys'] ?? ''),
                        0,
                        255,
                    ),
                    'key_used' => substr(
                        (string) ($planRow['key'] ?? ''),
                        0,
                        120,
                    ),
                    'key_length' => substr(
                        (string) ($planRow['key_len'] ?? ''),
                        0,
                        40,
                    ),
                    'ref' => substr((string) ($planRow['ref'] ?? ''), 0, 120),
                    'rows_estimate' => isset($planRow['rows'])
                        ? max(0, (int) $planRow['rows'])
                        : null,
                    'filtered_percent' => isset($planRow['filtered'])
                        ? max(0.0, min(100.0, (float) $planRow['filtered']))
                        : null,
                    'extra' => substr(
                        (string) ($planRow['Extra'] ?? $planRow['extra'] ?? ''),
                        0,
                        255,
                    ),
                ];
            }
        } catch (\Throwable) {
            $rows[] = [
                'operation' => $profileKey,
                'status' => 'unavailable',
                'select_id' => null,
                'select_type' => '',
                'table_name' => '',
                'access_type' => '',
                'possible_keys' => '',
                'key_used' => '',
                'key_length' => '',
                'ref' => '',
                'rows_estimate' => null,
                'filtered_percent' => null,
                'extra' => '',
            ];
        }
    }
    return $rows;
}

/**
 * Return session quality summary data.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array{sessions:int,page_views:int,photo_views:int,duration_seconds:int,avg_pages_per_session:float,avg_photos_per_session:float,avg_duration_seconds:float,bounced_sessions:int,previous_sessions:int,recent_sessions:int} One associative row of session, view, duration, bounce, and recent/previous-period aggregates.
 */
function telemetry_model_report_session_summary(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare('SELECT
        COUNT(*) AS sessions,
        COALESCE(SUM(page_view_count), 0) AS page_views,
        COALESCE(SUM(photo_view_count), 0) AS photo_views,
        COALESCE(SUM(duration_seconds_capped), 0) AS duration_seconds,
        COALESCE(AVG(page_view_count), 0) AS avg_pages_per_session,
        COALESCE(AVG(photo_view_count), 0) AS avg_photos_per_session,
        COALESCE(AVG(duration_seconds_capped), 0) AS avg_duration_seconds,
        COALESCE(SUM(CASE WHEN page_view_count <= 1 THEN 1 ELSE 0 END), 0) AS bounced_sessions,
        COALESCE(SUM(CASE WHEN started_at < DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END), 0) AS previous_sessions,
        COALESCE(SUM(CASE WHEN started_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) THEN 1 ELSE 0 END), 0) AS recent_sessions
        FROM telemetry_sessions
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
        . $segmentSql);
    telemetry_model_profiled_report_execute($stmt, [$days], 'session_summary');
    return $stmt->fetch() ?: [];
}

/**
 * Return daily trend report rows from disjoint hourly and finalized daily ranges.
 *
 * @param int $days Rolling lookback in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param ?string $checkpoint Exclusive archival checkpoint for fully rebuilt daily rows.
 * @param int $hourlyDays Configured hourly retention used to choose the archive range.
 * @param int $dailyDays Configured daily retention used to avoid replacing older hourly coverage.
 * @return list<array{report_date:string,page_views:int|string,
 *     photo_views:int|string,photo_seconds:int|float|string,
 *     client_errors:int|string,media_bytes:int|float|string,
 *     image_bytes:int|float|string}>
 *     Daily counts and sums; image bytes exclude download traffic.
 */
function telemetry_model_report_daily_trends(
    int $days,
    string $trafficSegment = 'all',
    ?string $checkpoint = null,
    int $hourlyDays = 90,
    int $dailyDays = 730,
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $counts = "SUM(CASE WHEN metric_name = 'public.page_views' THEN event_count ELSE 0 END) AS page_views,
        SUM(CASE WHEN metric_name = 'photo.views' THEN event_count ELSE 0 END) AS photo_views,
        SUM(CASE WHEN metric_name = 'photo.view_seconds' THEN value_sum ELSE 0 END) AS photo_seconds,
        SUM(CASE WHEN metric_name = 'client.errors' THEN event_count ELSE 0 END) AS client_errors,
        SUM(CASE WHEN metric_name IN ('media.image.bytes', 'media.thumbnail.bytes') THEN value_sum ELSE 0 END) AS image_bytes,
        SUM(CASE WHEN metric_name IN ('media.image.bytes', 'media.thumbnail.bytes', 'media.download.bytes') THEN value_sum ELSE 0 END) AS media_bytes";
    $hourly = 'SELECT DATE(bucket_start) AS report_date, ' . $counts
        . ' FROM telemetry_hourly_metrics WHERE bucket_start >= ';
    $hourlyGroup = $segmentSql . ' GROUP BY DATE(bucket_start)';
    $params = [$days];
    $sql = $hourly . 'DATE_SUB(NOW(), INTERVAL ? DAY)' . $hourlyGroup;
    if ($checkpoint !== null && $days > $hourlyDays) {
        $clock = db()->query('SELECT NOW()')->fetchColumn();
        $now = new \DateTimeImmutable((string) $clock);
        $start = $now->modify('-' . $days . ' days');
        // A daily bucket is usable only if the entire local calendar day
        // belongs to the rolling window. Keep the oldest partial day hourly.
        if ($start->format('H:i:s') !== '00:00:00') {
            $start = $start->modify('+1 day');
        }
        $from = max($start->format('Y-m-d'), $now->modify('-' . $dailyDays . ' days')->format('Y-m-d'));
        $to = min($checkpoint, $now->modify('-' . $hourlyDays . ' days')->modify('+1 day')->format('Y-m-d'));
        if ($from < $to) {
            $sql = $hourly . '? AND (bucket_start < ? OR bucket_start >= ?)' . $hourlyGroup
                . ' UNION ALL SELECT bucket_date AS report_date, ' . $counts
                . ' FROM telemetry_daily_metrics WHERE bucket_date >= ? AND bucket_date < ?'
                . $segmentSql . ' GROUP BY bucket_date';
            $params = [$now->modify('-' . $days . ' days')->format('Y-m-d H:i:s'), $from, $to, $from, $to];
        }
    }
    $stmt = db()->prepare($sql . ' ORDER BY report_date ASC');
    telemetry_model_profiled_report_execute($stmt, $params, 'daily_trends');
    return $stmt->fetchAll();
}

/**
 * Return canonical daily unique-session counts from telemetry_sessions.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{report_date:string,sessions:int}> Daily rows containing report date and unique session count.
 */
function telemetry_model_report_daily_sessions(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT DATE(started_at) AS report_date, COUNT(*) AS sessions
        FROM telemetry_sessions
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql
            . '
        GROUP BY DATE(started_at)
        ORDER BY report_date ASC',
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'daily_sessions');
    return $stmt->fetchAll();
}

/**
 * Return top gallery engagement rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{id:int,title:string,slug:string,page_views:int,photo_views:int,photo_seconds:float,media_bytes:float}> Rows containing gallery identity and title/slug with page, photo, duration, and media totals.
 */
function telemetry_model_report_top_galleries(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition(
        $trafficSegment,
        'm.device_type',
    );
    $stmt = db()->prepare(
        'SELECT g.id, g.title, g.slug,
        SUM(CASE WHEN m.metric_name = \'public.page_views\' THEN m.event_count ELSE 0 END) AS page_views,
        SUM(CASE WHEN m.metric_name = \'photo.views\' THEN m.event_count ELSE 0 END) AS photo_views,
        SUM(CASE WHEN m.metric_name = \'photo.view_seconds\' THEN m.value_sum ELSE 0 END) AS photo_seconds,
        SUM(CASE WHEN m.metric_name IN (\'media.image.bytes\', \'media.thumbnail.bytes\', \'media.download.bytes\') THEN m.value_sum ELSE 0 END) AS media_bytes
        FROM telemetry_hourly_metrics m
        JOIN galleries g ON g.id = m.gallery_id
        WHERE m.bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND m.gallery_id > 0'
            . $segmentSql
            . '
        GROUP BY g.id, g.title, g.slug
        ORDER BY page_views DESC, photo_views DESC, media_bytes DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'top_galleries');
    return $stmt->fetchAll();
}

/**
 * Return top route rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{route_name:string,page_views:int,photo_views:int,client_errors:int,media_bytes:float}> Rows containing route name and page, photo, error, and media totals.
 */
function telemetry_model_report_top_routes(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT route_name,
        SUM(CASE WHEN metric_name = \'public.page_views\' THEN event_count ELSE 0 END) AS page_views,
        SUM(CASE WHEN metric_name = \'photo.views\' THEN event_count ELSE 0 END) AS photo_views,
        SUM(CASE WHEN metric_name = \'client.errors\' THEN event_count ELSE 0 END) AS client_errors,
        SUM(CASE WHEN metric_name IN (\'media.image.bytes\', \'media.thumbnail.bytes\', \'media.download.bytes\') THEN value_sum ELSE 0 END) AS media_bytes
        FROM telemetry_hourly_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND route_name <> \'\''
            . $segmentSql
            . '
        GROUP BY route_name
        ORDER BY page_views DESC, photo_views DESC, client_errors DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'top_routes');
    return $stmt->fetchAll();
}

/**
 * Return a constrained hourly metric dimension distribution.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param string $dimension Dimension name from the model-owned report allowlist.
 * @param string $metricName Metric name to aggregate or filter.
 * @param int $limit Maximum number of rows returned.
 * @return array<int,array{label:string,events:int,value_sum:float}> Rows containing the selected dimension label, event count, and value sum.
 */
function telemetry_model_report_metric_distribution(
    string $dimension,
    int $days,
    string $metricName,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $allowed = [
        'page_kind',
        'browser_family',
        'os_family',
        'device_type',
        'viewport_class',
        'referrer_category',
        'media_variant',
        'cache_result',
    ];
    if (!in_array($dimension, $allowed, true)) {
        throw new InvalidArgumentException(
            'Unsupported telemetry metric dimension.',
        );
    }
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT '
            . $dimension
            . ' AS label, SUM(event_count) AS events, SUM(value_sum) AS value_sum
        FROM telemetry_hourly_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY) AND metric_name = ?'
            . $segmentSql
            . '
        GROUP BY '
            . $dimension
            . '
        ORDER BY events DESC, value_sum DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days, $metricName],
        'metric_distribution',
    );
    return $stmt->fetchAll();
}

/**
 * Return a constrained session dimension distribution.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @param string $dimension Dimension name from the model-owned report allowlist.
 * @param int $limit Maximum number of rows returned.
 * @return array<int,array{label:string,sessions:int,page_views:int,photo_views:int,avg_duration_seconds:float}> Rows containing the selected dimension label and session, view, and average-duration totals.
 */
function telemetry_model_report_session_distribution(
    string $dimension,
    int $days,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $allowed = [
        'entry_referrer_category',
        'browser_family',
        'os_family',
        'device_type',
        'viewport_class',
        'first_route_name',
        'last_route_name',
        'exit_route_name',
    ];
    if (!in_array($dimension, $allowed, true)) {
        throw new InvalidArgumentException(
            'Unsupported telemetry session dimension.',
        );
    }
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT COALESCE(NULLIF('
            . $dimension
            . ', \'\'), \'unknown\') AS label,
        COUNT(*) AS sessions,
        COALESCE(SUM(page_view_count), 0) AS page_views,
        COALESCE(SUM(photo_view_count), 0) AS photo_views,
        COALESCE(AVG(duration_seconds_capped), 0) AS avg_duration_seconds
        FROM telemetry_sessions
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql
            . '
        GROUP BY COALESCE(NULLIF('
            . $dimension
            . ', \'\'), \'unknown\')
        ORDER BY sessions DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days],
        'session_distribution',
    );
    return $stmt->fetchAll();
}

/**
 * Return performance metric report rows.
 *
 * @return array<int,array{metric_name:string,samples:int,avg_value:?float,min_value:?float,max_value:?float}> Rows containing metric name, sample count, and average/minimum/maximum values.
 * @param int $days Report lookback or configured retention age in days.
 * @param string $trafficSegment Normalized technical traffic segment, not proof of a human visitor.
 */
function telemetry_model_report_performance_metrics(
    int $days,
    string $trafficSegment = 'all',
): array {
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT metric_name,
        SUM(event_count) AS samples,
        SUM(value_sum) / NULLIF(SUM(event_count), 0) AS avg_value,
        MIN(value_min) AS min_value,
        MAX(value_max) AS max_value
        FROM telemetry_hourly_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)
          AND (metric_name LIKE \'web_vital.%\' OR metric_name IN (\'client.page_load_ms\', \'client.image_decode_ms\', \'client.image_display_ms\'))
          AND (metric_name <> \'client.page_load_ms\' OR value_min > 0)'
            . $segmentSql
            . '
        GROUP BY metric_name
        ORDER BY metric_name ASC',
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days],
        'performance_metrics',
    );
    return $stmt->fetchAll();
}

/**
 * Return client error report rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{error_kind:string,route_name:string,events:int,last_seen:string}> Rows containing error kind, route, event count, and latest occurrence.
 */
function telemetry_model_report_client_errors(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $limit = max(1, min(100, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT COALESCE(NULLIF(error_kind, \'\'), \'unknown\') AS error_kind,
        COALESCE(NULLIF(route_name, \'\'), \'unknown\') AS route_name,
        COUNT(*) AS events,
        MAX(occurred_at) AS last_seen
        FROM telemetry_events
        WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY) AND event_name = \'client.error.javascript\''
            . $segmentSql
            . '
        GROUP BY COALESCE(NULLIF(error_kind, \'\'), \'unknown\'), COALESCE(NULLIF(route_name, \'\'), \'unknown\')
        ORDER BY events DESC, last_seen DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'client_errors');
    return $stmt->fetchAll();
}

/**
 * Return recent anonymized event rows.
 * @param int $limit Maximum number of rows returned.
 * @param int $days Lookback window in days.
 * @param string $trafficSegment Normalized technical traffic segment used to select rows.
 * @return array<int,array{occurred_at:string,event_name:string,source:string,route_name:?string,page_kind:?string,gallery_id:?int,image_id:?int,referrer_category:?string,browser_family:?string,os_family:?string,device_type:?string,viewport_class:?string,media_variant:?string,cache_result:?string,http_status:?int,error_kind:?string,value_bytes:?int,value_ms:?int,duration_ms_capped:?int}> Anonymized event rows with selected time, event, route, dimension, status, and value fields.
 */
function telemetry_model_report_recent_events(
    int $days,
    int $limit,
    string $trafficSegment = 'all',
): array {
    $limit = max(1, min(200, $limit));
    $segmentSql = telemetry_model_traffic_segment_condition($trafficSegment);
    $stmt = db()->prepare(
        'SELECT occurred_at, event_name, source, route_name, page_kind, gallery_id, image_id,
        referrer_category, browser_family, os_family, device_type, viewport_class, media_variant,
        cache_result, http_status, error_kind, value_bytes, value_ms, duration_ms_capped
        FROM telemetry_events
        WHERE occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $segmentSql
            . '
        ORDER BY occurred_at DESC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'recent_events');
    return $stmt->fetchAll();
}

/**
 * Return database telemetry summary rows.
 *
 * @param int $days Rolling query lookback in days.
 * @param int $limit Maximum grouped rows, clamped to 1–100.
 * @return list<array{
 *     route_name:string,operation:string,table_name:string,
 *     query_count:int|float|string,failed_count:int|float|string,
 *     slow_count:int|float|string,latency_ms_sum:int|float|string,
 *     latency_ms_max:int|string,rows_returned_sum:int|float|string,
 *     rows_affected_sum:int|float|string
 * }> Route, operation and table groups ranked by total latency then query count.
 */
function telemetry_model_report_database_summary(int $days, int $limit): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare('SELECT route_name, operation, table_name,
        SUM(query_count) AS query_count,
        SUM(failed_count) AS failed_count,
        SUM(slow_count) AS slow_count,
        SUM(latency_ms_sum) AS latency_ms_sum,
        MAX(latency_ms_max) AS latency_ms_max,
        SUM(rows_returned_sum) AS rows_returned_sum,
        SUM(rows_affected_sum) AS rows_affected_sum
        FROM telemetry_db_query_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)
        GROUP BY route_name, operation, table_name
        ORDER BY latency_ms_sum DESC, query_count DESC
        LIMIT ' . $limit);
    telemetry_model_profiled_report_execute($stmt, [$days], 'database_summary');
    return $stmt->fetchAll();
}

/**
 * Return total database telemetry counters for a report window.
 *
 * @return array{query_count:float,fingerprinted_query_count:float,slow_count:float,failed_count:float,first_bucket:?string,last_bucket:?string} Database counters, fingerprint coverage and first/last bucket in scope.
 * @param int $days Report lookback or configured retention age in days.
 */
function telemetry_model_report_database_totals(int $days): array
{
    $stmt = db()->prepare(
        'SELECT
        COALESCE(SUM(query_count), 0) AS query_count,
        COALESCE(SUM(CASE WHEN query_fingerprint <> \'\' THEN query_count ELSE 0 END), 0) AS fingerprinted_query_count,
        COALESCE(SUM(slow_count), 0) AS slow_count,
        COALESCE(SUM(failed_count), 0) AS failed_count,
        MIN(bucket_start) AS first_bucket, MAX(bucket_start) AS last_bucket
        FROM telemetry_db_query_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)',
    );
    telemetry_model_profiled_report_execute($stmt, [$days], 'database_totals');
    $row = $stmt->fetch() ?: [];
    return [
        'query_count' => (float) ($row['query_count'] ?? 0),
        'fingerprinted_query_count' => (float) ($row['fingerprinted_query_count'] ?? 0),
        'slow_count' => (float) ($row['slow_count'] ?? 0),
        'failed_count' => (float) ($row['failed_count'] ?? 0),
        'first_bucket' => $row['first_bucket'] ?? null,
        'last_bucket' => $row['last_bucket'] ?? null,
    ];
}

/**
 * Return database query-fingerprint hot spots.
 *
 * @return list<array{query_fingerprint:string,route_name:string,operation:string,table_name:string,query_count:int,failed_count:int,slow_count:int,total_latency_ms:float,avg_latency_ms:float,max_latency_ms:float}> Rows containing fingerprint identity and query/failure/latency aggregates.
 * @param int $days Report lookback or configured retention age in days.
 * @param int $limit Maximum rows or items processed by this call.
 * @param string $ranking One of slow, volume or failed; unsupported values are rejected.
 */
function telemetry_model_report_database_fingerprints(
    int $days,
    int $limit,
    string $ranking = 'slow',
): array {
    $limit = max(1, min(100, $limit));
    $order = match ($ranking) {
        'slow' => 'slow_count DESC, avg_latency_ms DESC, query_count DESC',
        'volume' => 'query_count DESC, total_latency_ms DESC',
        'failed' => 'failed_count DESC, query_count DESC',
        default => throw new InvalidArgumentException(
            'Unsupported fingerprint ranking.',
        ),
    };
    $having = $ranking === 'failed' ? ' HAVING SUM(failed_count) > 0' : '';
    $stmt = db()->prepare(
        'SELECT query_fingerprint, route_name, operation, table_name,
        SUM(query_count) AS query_count,
        SUM(failed_count) AS failed_count,
        SUM(slow_count) AS slow_count,
        SUM(latency_ms_sum) AS total_latency_ms,
        SUM(latency_ms_sum) / NULLIF(SUM(query_count), 0) AS avg_latency_ms,
        MAX(latency_ms_max) AS max_latency_ms
        FROM telemetry_db_query_metrics
        WHERE bucket_start >= DATE_SUB(NOW(), INTERVAL ? DAY)
            AND query_fingerprint <> \'\'
        GROUP BY query_fingerprint, route_name, operation, table_name'
            . $having
            . '
        ORDER BY '
            . $order
            . ', query_fingerprint ASC
        LIMIT '
            . $limit,
    );
    telemetry_model_profiled_report_execute(
        $stmt,
        [$days],
        $ranking === 'volume'
            ? 'database_fingerprints_volume'
            : 'database_fingerprints',
    );
    return $stmt->fetchAll();
}

/**
 * Return recent telemetry job runs.
 *
 * @param int $days Rolling lookback from each job's start timestamp.
 * @param int $limit Maximum job rows, clamped to 1–100.
 * @return list<array{
 *     job_name:string,status:string,started_at:string,finished_at:string|null,
 *     duration_ms:int|string|null,gallery_id:int|string|null,
 *     image_id:int|string|null,item_count:int|string|null,retry_count:int|string,
 *     error_kind:string|null
 * }> Most recently started jobs, with nulls for unavailable outcomes and associations.
 */
function telemetry_model_report_job_runs(int $days, int $limit): array
{
    $limit = max(1, min(100, $limit));
    $stmt = db()->prepare('SELECT job_name, status, started_at, finished_at, duration_ms, gallery_id, image_id, item_count, retry_count, error_kind
        FROM telemetry_job_runs
        WHERE started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
        ORDER BY started_at DESC
        LIMIT ' . $limit);
    telemetry_model_profiled_report_execute($stmt, [$days], 'job_runs');
    return $stmt->fetchAll();
}

/**
 * Build the normalized daily aggregation for one fixed telemetry source.
 *
 * Known metrics discard dimensions already neutralized by hourly ingestion.
 * Future metrics retain every dimension until their reporting contract is known.
 * @param bool $hourly True for hourly archival; false for daily compaction.
 * @return string SQL SELECT with start/end timestamp bindings in that order.
 */
function telemetry_model_daily_select(bool $hourly): string
{
    $source = $hourly ? 'telemetry_hourly_metrics' : 'telemetry_daily_metrics';
    $time = $hourly ? 'bucket_start' : 'bucket_date';
    // The ten-character web_vital. prefix is a structural metric namespace.
    $known =
        "(metric_name IN ('public.sessions', 'public.page_views',"
        . " 'photo.views', 'photo.view_seconds', 'client.errors',"
        . " 'client.page_load_ms', 'client.image_decode_ms',"
        . " 'client.image_display_ms')"
        . " OR LEFT(metric_name, 10) = 'web_vital.'"
        . " OR metric_name LIKE 'media.%' OR metric_name LIKE 'cache.%')";
    $groups = [
        'DATE(' . $time . ')',
        'metric_name',
        'route_name',
        'page_kind',
        'gallery_id',
        'image_id',
    ];
    foreach (['browser_family', 'os_family'] as $dimension) {
        $groups[] =
            'CASE WHEN '
            . $known
            . " THEN 'unknown' ELSE "
            . $dimension
            . ' END';
    }
    $groups[] = 'device_type';
    foreach ([
        'viewport_class',
        'country_code',
        'referrer_category',
    ] as $dimension) {
        $neutral = $dimension === 'country_code' ? "''" : "'unknown'";
        $groups[] =
            'CASE WHEN '
            . $known
            . ' THEN '
            . $neutral
            . ' ELSE '
            . $dimension
            . ' END';
    }
    $groups[] = 'media_variant';
    $groups[] = 'cache_result';
    $groupSql = implode(', ', $groups);
    return (
        'SELECT '
            . $groupSql
            . ', SUM(sample_count), SUM(event_count), SUM(value_sum),'
            . ' MIN(value_min), MAX(value_max), MAX(updated_at) FROM '
            . $source
            . ' WHERE '
            . $time
            . ' >= ? AND '
            . $time
            . ' < ?'
            . ' GROUP BY '
            . $groupSql
    );
}

/**
 * Return the explicit daily payload columns, excluding physical row identity.
 * @return string Fixed SQL column list shared by archival and compaction.
 */
function telemetry_model_daily_columns(): string
{
    return (
        'bucket_date, metric_name, route_name, page_kind, gallery_id, image_id,'
            . ' browser_family, os_family, device_type, viewport_class, country_code,'
            . ' referrer_category, media_variant, cache_result, sample_count,'
            . ' event_count, value_sum, value_min, value_max, updated_at'
    );
}

/**
 * Read the monotonic size of one complete, unpurged hourly source day.
 *
 * @param string $day Calendar day in the aggregate's SQL time basis.
 * @return ?string Exact signature of row, sample and event counts, or null when empty.
 */
function telemetry_model_hourly_day_signature(string $day): ?string
{
    $next = date('Y-m-d', strtotime($day . ' +1 day'));
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS row_count, SUM(sample_count) AS sample_count,'
            . ' SUM(event_count) AS event_count FROM telemetry_hourly_metrics'
            . ' WHERE bucket_start >= ? AND bucket_start < ?',
    );
    $stmt->execute([$day, $next]);
    $row = $stmt->fetch();
    return (int) $row['row_count'] === 0
        ? null
        : implode(':', [$day, $row['row_count'], $row['sample_count'], $row['event_count']]);
}

/**
 * Replace a complete hourly date window with normalized daily aggregates.
 *
 * Delete and replacement are atomic, so retries cannot leave duplicate legacy
 * dimensions or partially refreshed totals. Maintenance holds the telemetry lock.
 * @param string $fromDate Inclusive local SQL date with complete hourly source.
 * @param string $toDate Inclusive local SQL date with complete hourly source.
 * @param string $now Compatibility timestamp; source timestamps remain authoritative.
 * @return int Number of daily aggregate rows inserted.
 */
function telemetry_model_rollup_daily(
    string $fromDate,
    string $toDate,
    string $now,
): int {
    unset($now);
    $end = date('Y-m-d', strtotime($toDate . ' +1 day'));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'DELETE FROM telemetry_daily_metrics'
                . ' WHERE bucket_date >= ? AND bucket_date < ?',
        );
        $stmt->execute([$fromDate, $end]);
        $stmt = $pdo->prepare(
            'INSERT INTO telemetry_daily_metrics ('
                . telemetry_model_daily_columns()
                . ') '
                . telemetry_model_daily_select(true),
        );
        $stmt->execute([$fromDate . ' 00:00:00', $end . ' 00:00:00']);
        $rows = $stmt->rowCount();
        $pdo->commit();
        return $rows;
    } catch (\Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Find the next historical daily partition to compact under the maintenance lock.
 * @param ?string $after Last successfully compacted date, exclusive.
 * @param string $before Exclusive stable-day boundary.
 * @return ?string Next populated date, or null when the archive is caught up.
 */
function telemetry_model_next_daily_compaction_day(
    ?string $after,
    string $before,
): ?string {
    $parsed = $after === null
        ? false
        : \DateTimeImmutable::createFromFormat('!Y-m-d', $after);
    if (
        $after !== null
        && (
            $parsed === false
            || $parsed->format('Y-m-d') !== $after
        )
    ) {
        throw new \RuntimeException('Invalid telemetry compaction checkpoint.');
    }
    $stmt = db()->prepare(
        'SELECT MIN(bucket_date) FROM telemetry_daily_metrics'
            . ' WHERE bucket_date < ?'
            . ($after !== null ? ' AND bucket_date > ?' : ''),
    );
    $stmt->execute($after === null ? [$before] : [$before, $after]);
    $value = $stmt->fetchColumn();
    return is_string($value) && $value !== '' ? $value : null;
}

/**
 * Compact one historical daily partition without needing expired hourly data.
 *
 * A connection-private temporary table preserves the full partition before its
 * atomic replacement. A crash rolls back the replacement; replay is idempotent.
 * @param string $day Local SQL date selected by the maintenance owner.
 * @return void Preserves counts, sums, extrema and all report-owned dimensions.
 */
function telemetry_model_compact_daily(string $day): void
{
    $pdo = db();
    $columns = telemetry_model_daily_columns();
    $end = date('Y-m-d', strtotime($day . ' +1 day'));
    // Temporary DDL does not implicitly commit a MySQL/MariaDB transaction.
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS telemetry_daily_compact_work');
    $pdo->exec(
        'CREATE TEMPORARY TABLE telemetry_daily_compact_work'
            . ' LIKE telemetry_daily_metrics',
    );
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO telemetry_daily_compact_work ('
                . $columns
                . ') '
                . telemetry_model_daily_select(false),
        );
        $stmt->execute([$day, $end]);
        $stmt = $pdo->prepare(
            'DELETE FROM telemetry_daily_metrics WHERE bucket_date = ?',
        );
        $stmt->execute([$day]);
        $pdo->exec(
            'INSERT INTO telemetry_daily_metrics ('
                . $columns
                . ') SELECT '
                . $columns
                . ' FROM telemetry_daily_compact_work',
        );
        $pdo->commit();
    } catch (\Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        $pdo->exec(
            'DROP TEMPORARY TABLE IF EXISTS telemetry_daily_compact_work',
        );
    }
}

/**
 * Delete telemetry rows older than the supplied day count from a constrained table/column pair.
 * @param string $tableName Allowlisted telemetry table.
 * @param string $columnName Allowlisted timestamp column for that table.
 * @param int $days Report lookback or configured retention age in days.
 * @param int $limit Maximum rows or items processed by this call.
 * @param ?string $before Exclusive date boundary already covered by durable daily rollup.
 * @return int Result of the documented operation.
 * The default batch bounds one DELETE when a compatibility caller omits a limit.
 * Type: integer.
 * Units: rows per statement.
 * Scope: one allowlisted telemetry retention target.
 * Consumers: bounded maintenance and the compatibility purge helper.
 * Rationale: cap row-lock work while allowing catch-up over repeated slices.
 */
function telemetry_model_delete_older_than(
    string $tableName,
    string $columnName,
    int $days,
    int $limit = TELEMETRY_MODEL_DEFAULT_DELETE_BATCH,
    ?string $before = null,
): int {
    $safeTables = [
        'telemetry_events' => ['occurred_at'],
        'telemetry_sessions' => ['last_seen_at'],
        'telemetry_hourly_metrics' => ['bucket_start'],
        'telemetry_daily_metrics' => ['bucket_date'],
        'telemetry_db_query_metrics' => ['bucket_start'],
        'telemetry_job_runs' => ['started_at'],
    ];
    if (
        !isset($safeTables[$tableName])
        || !in_array($columnName, $safeTables[$tableName], true)
    ) {
        throw new InvalidArgumentException(
            'Unsupported telemetry retention target.',
        );
    }
    $limit = max(1, min(10000, $limit));
    // Never delete an hourly bucket unless a durable completed-day checkpoint
    // proves it was rolled up. Partial deletion must not be re-aggregated later.
    if ($tableName === 'telemetry_hourly_metrics' && $before === null) {
        return 0;
    }
    $params = [$days];
    $where = '';
    if ($before !== null) {
        $where = ' AND ' . $columnName . ' < ?';
        $params[] = $before;
    }
    $stmt = db()->prepare(
        'DELETE FROM '
            . $tableName
            . ' WHERE '
            . $columnName
            . ' < DATE_SUB(NOW(), INTERVAL ? DAY)'
            . $where
            . ' ORDER BY '
            . $columnName
            . ' ASC LIMIT '
            . $limit,
    );
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * Upsert one privacy-safe hourly database query metric aggregate.
 *
 * Counts arrive pre-aggregated; retain the historical ordered caller contract.
 * @param array{0:string,1:string,2:string,3:string,4:string,5:int,6:int,7:int,8:int,9:int,10:int,11:int,12:string} $params Bucket, route, operation, table, fingerprint,
 *   query/failed/slow counts, latency sum/max, returned/affected sums, update time.
 * @return void Adds supplied counters and retains the greatest latency.
 */
function telemetry_model_upsert_db_query_metric_aggregate(array $params): void
{
    telemetry_model_upsert_db_query_metric_aggregates([$params]);
}

/**
 * Return whether a telemetry UPSERT failed with a known rollback and no open transaction.
 *
 * @param PDOException $exception PDO failure raised by one telemetry statement.
 * @param PDO $pdo Connection used by that statement.
 * @return bool True only for MySQL/MariaDB deadlock or lock-timeout rollbacks
 *     when the connection is in autocommit mode; false for ambiguous failures.
 */
function telemetry_model_query_metric_failure_is_retryable(
    PDOException $exception,
    PDO $pdo,
): bool {
    try {
        if ($pdo->inTransaction()) {
            return false;
        }
    } catch (Throwable) {
        return false;
    }

    $errorInfo = $exception->errorInfo;
    $sqlState = is_array($errorInfo) && is_string($errorInfo[0] ?? null)
        ? $errorInfo[0]
        : (is_string($exception->getCode()) ? $exception->getCode() : '');
    $driverCode = is_array($errorInfo) && is_numeric($errorInfo[1] ?? null)
        ? (int) $errorInfo[1]
        : 0;

    return $sqlState === '40001' || in_array($driverCode, [1205, 1213], true);
}

/**
 * Persist bounded groups of privacy-safe hourly database query aggregates.
 *
 * Each statement adds every supplied count/sum and retains the greatest latency.
 * One retry is limited to a known InnoDB lock/deadlock rollback on the exact
 * statement; ambiguous outcomes propagate to the fail-open observer. Earlier
 * completed batches are never replayed.
 * @param list<array{0:string,1:string,2:string,3:string,4:string,5:int,6:int,7:int,8:int,9:int,10:int,11:int,12:string}> $rows Ordered aggregate rows: bucket, route,
 *   operation, table, fingerprint, query/failed/slow counts, latency sum/max,
 *   returned/affected sums and update time. An empty list performs no SQL.
 * @return void Persists supplied aggregates or propagates a database failure.
 */
function telemetry_model_upsert_db_query_metric_aggregates(array $rows): void
{
    // Thirteen fields are structural schema columns, not a tunable row budget.
    foreach ($rows as $row) {
        if (count($row) !== 13) {
            throw new InvalidArgumentException(
                'Unexpected database telemetry aggregate parameter count.',
            );
        }
    }
    foreach (array_chunk($rows, TELEMETRY_MODEL_QUERY_METRIC_BATCH_ROWS) as $batch) {
        $pdo = db();
        $sql = 'INSERT INTO telemetry_db_query_metrics (
        bucket_start, route_name, operation, table_name, query_fingerprint, query_count, failed_count,
        slow_count, latency_ms_sum, latency_ms_max, rows_returned_sum, rows_affected_sum, updated_at
    ) VALUES ' . implode(', ', array_fill(0, count($batch),
            '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')) . '
    ON DUPLICATE KEY UPDATE
        query_count = query_count + VALUES(query_count),
        failed_count = failed_count + VALUES(failed_count),
        slow_count = slow_count + VALUES(slow_count),
        latency_ms_sum = latency_ms_sum + VALUES(latency_ms_sum),
        latency_ms_max = GREATEST(latency_ms_max, VALUES(latency_ms_max)),
        rows_returned_sum = rows_returned_sum + VALUES(rows_returned_sum),
        rows_affected_sum = rows_affected_sum + VALUES(rows_affected_sum),
        updated_at = VALUES(updated_at)';
        $params = [];
        foreach ($batch as $row) {
            array_push($params, ...$row);
        }
        $attempt = 0;
        while (true) {
            // Preparing is not retried: only a failed atomic execute can establish
            // that MySQL/MariaDB rolled this exact batch back.
            $stmt = $pdo->prepare($sql);
            try {
                $stmt->execute($params);
                break;
            } catch (PDOException $exception) {
                $attempt++;
                if (
                    $attempt >= TELEMETRY_MODEL_QUERY_METRIC_MAX_ATTEMPTS
                    || !telemetry_model_query_metric_failure_is_retryable(
                        $exception,
                        $pdo,
                    )
                ) {
                    throw $exception;
                }
                usleep(TELEMETRY_MODEL_QUERY_METRIC_RETRY_DELAY_US);
            }
        }
    }
}

/**
 * Backward-compatible single-execution database query metric writer.
 * @param array<int,mixed> $params Historical ordered parameter list without query_count.

 * @return void No value; persists the supplied telemetry event, setting, or query aggregate.
 */
function telemetry_model_upsert_db_query_metric(array $params): void
{
    if (count($params) !== 12) {
        throw new InvalidArgumentException(
            'Unexpected database telemetry parameter count.',
        );
    }

    $aggregateParams = array_merge(
        array_slice($params, 0, 5),
        [1],
        array_slice($params, 5),
    );
    telemetry_model_upsert_db_query_metric_aggregate($aggregateParams);
}
