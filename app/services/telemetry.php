<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/telemetry.php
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
use function Gallery\Core\append_cms_footer_html;
use function Gallery\Core\append_cms_footer_script;
use function Gallery\Core\asset_url;
use function Gallery\Core\current_user;
use function Gallery\Core\e;
use function Gallery\Core\now_sql;
use function Gallery\Core\url_for;
use function Gallery\Models\telemetry_model_browser_mix;
use function Gallery\Models\telemetry_model_cache_mix;
use const Gallery\Models\TELEMETRY_MODEL_COLLECTION_BATCH_ROWS;
use function Gallery\Models\telemetry_model_collection_references;
use function Gallery\Models\telemetry_model_store_collection;
use function Gallery\Models\telemetry_model_longest_viewed_photos;
use function Gallery\Models\telemetry_model_metric_events;
use function Gallery\Models\telemetry_model_metric_sum;
use function Gallery\Models\telemetry_model_report_client_errors;
use function Gallery\Models\telemetry_model_report_daily_sessions;
use function Gallery\Models\telemetry_model_report_daily_trends;
use function Gallery\Models\telemetry_model_report_daily_rollup_consistency;
use function Gallery\Models\telemetry_model_report_database_fingerprints;
use function Gallery\Models\telemetry_model_report_database_summary;
use function Gallery\Models\telemetry_model_report_database_totals;
use function Gallery\Models\telemetry_model_report_job_runs;
use function Gallery\Models\telemetry_model_report_metric_distribution;
use function Gallery\Models\telemetry_model_report_gallery_photo_opens_per_session
;
use function Gallery\Models\telemetry_model_report_photo_open_session_buckets;
use function Gallery\Models\telemetry_model_report_photo_open_origins;
use function Gallery\Models\telemetry_model_report_photo_open_anomaly_summary;
use function Gallery\Models\telemetry_model_report_performance_metrics;
use function Gallery\Models\telemetry_model_report_query_profile;
use function Gallery\Models\telemetry_model_report_query_plans;
use function Gallery\Models\telemetry_model_report_raw_event_cardinality;
use function Gallery\Models\telemetry_model_reset_report_query_profile;
use function Gallery\Models\telemetry_model_report_recent_events;
use function Gallery\Models\telemetry_model_report_session_distribution;
use function Gallery\Models\telemetry_model_report_session_summary;
use function Gallery\Models\telemetry_model_report_hourly_metric_cardinality;
use function Gallery\Models\telemetry_model_report_storage_diagnostics;
use function Gallery\Models\telemetry_model_report_table_count;
use function Gallery\Models\telemetry_model_report_top_galleries;
use function Gallery\Models\telemetry_model_report_top_routes;
use function Gallery\Models\telemetry_model_top_photos;
use function Gallery\Models\telemetry_model_upsert_hourly_metrics;
use function Gallery\Models\telemetry_maintenance_model_latest_run;

/**
 * Anonymous telemetry service.
 *
 * Public telemetry is local-only, disabled by default, and stores only normalized
 * technical buckets. The service rejects unknown events and never stores raw IP
 * addresses, raw user-agent strings, raw referrer URLs, or request bodies.
 */

/**
 * Set the default number of top-viewed photos shown by telemetry reports.
 * Type: integer. Units: photo rows per report.
 * Scope: top-viewed photo report calls that omit the limit.
 * Consumers: telemetry_top_photos() default.
 * Rationale: retain the current concise ranked-photo result while the model caps larger requests.
 */
const TELEMETRY_TOP_PHOTO_DEFAULT_LIMIT = 15;

/**
 * Set the default number of longest-viewed photos shown by telemetry reports.
 * Type: integer. Units: photo rows per report.
 * Scope: longest-viewed photo report calls that omit the limit.
 * Consumers: telemetry_longest_viewed_photos() default.
 * Rationale: keep duration rankings the same size as the top-viewed photo list.
 */
const TELEMETRY_LONGEST_VIEWED_PHOTO_DEFAULT_LIMIT = 15;

/**
 * Set the default strict photo-open count used for session anomaly diagnostics.
 * Type: integer. Units: photo opens per anonymous session.
 * Scope: photo-open anomaly summary calls that omit the threshold.
 * Consumers: telemetry_report_photo_open_anomaly_summary() default.
 * Rationale: preserve the existing diagnostic cutoff without treating it as visitor identity or enforcement policy.
 */
const TELEMETRY_PHOTO_OPEN_ANOMALY_DEFAULT_THRESHOLD = 50;

/**
 * Set the minimum session count for gallery photo-open comparison rows.
 * Type: integer. Units: sessions per gallery.
 * Scope: raw-event gallery photo-open report calls that omit the minimum.
 * Consumers: telemetry_report_gallery_photo_opens_per_session() default.
 * Rationale: retain the existing small-sample exclusion before ranking galleries.
 */
const TELEMETRY_GALLERY_PHOTO_OPEN_DEFAULT_MIN_SESSIONS = 3;

/**
 * Set the default number of galleries returned by photo-open comparison reports.
 * Type: integer. Units: gallery rows per report.
 * Scope: raw-event gallery photo-open report calls that omit the limit.
 * Consumers: telemetry_report_gallery_photo_opens_per_session() default.
 * Rationale: preserve the current bounded comparison list size.
 */
const TELEMETRY_GALLERY_PHOTO_OPEN_DEFAULT_LIMIT = 20;

/**
 * Set the default number of galleries returned by engagement reports.
 * Type: integer. Units: gallery rows per report.
 * Scope: top-gallery report calls that omit the limit.
 * Consumers: telemetry_report_top_galleries() default.
 * Rationale: preserve the existing ranked gallery result size.
 */
const TELEMETRY_TOP_GALLERY_DEFAULT_LIMIT = 25;

/**
 * Set the default number of routes returned by activity reports.
 * Type: integer. Units: route rows per report.
 * Scope: top-route report calls that omit the limit.
 * Consumers: telemetry_report_top_routes() default.
 * Rationale: preserve the existing ranked route result size.
 */
const TELEMETRY_TOP_ROUTE_DEFAULT_LIMIT = 25;

/**
 * Set the default number of dimension values returned by metric reports.
 * Type: integer. Units: dimension rows per report.
 * Scope: hourly metric distribution calls that omit the limit.
 * Consumers: telemetry_report_metric_distribution() default.
 * Rationale: retain the existing bounded distribution size.
 */
const TELEMETRY_METRIC_DISTRIBUTION_DEFAULT_LIMIT = 20;

/**
 * Set the default number of dimension values returned by session reports.
 * Type: integer. Units: dimension rows per report.
 * Scope: session distribution calls that omit the limit.
 * Consumers: telemetry_report_session_distribution() default.
 * Rationale: retain the existing bounded distribution size.
 */
const TELEMETRY_SESSION_DISTRIBUTION_DEFAULT_LIMIT = 20;

/**
 * Set the default number of client-error groups returned by reports.
 * Type: integer. Units: error-group rows per report.
 * Scope: client-error report calls that omit the limit.
 * Consumers: telemetry_report_client_errors() default.
 * Rationale: preserve the existing bounded error list size.
 */
const TELEMETRY_CLIENT_ERROR_DEFAULT_LIMIT = 25;

/**
 * Set the default number of recent anonymized events returned by reports.
 * Type: integer. Units: event rows per report.
 * Scope: recent-event report calls that omit the limit.
 * Consumers: telemetry_report_recent_events() default.
 * Rationale: retain useful recent context while bounding report payload size.
 */
const TELEMETRY_RECENT_EVENT_DEFAULT_LIMIT = 80;

/**
 * Set the default number of database summary groups returned by reports.
 * Type: integer. Units: summary rows per report.
 * Scope: database summary report calls that omit the limit.
 * Consumers: telemetry_report_database_summary() default.
 * Rationale: preserve the existing bounded database summary size.
 */
const TELEMETRY_DATABASE_SUMMARY_DEFAULT_LIMIT = 40;

/**
 * Set the default number of database query fingerprints returned by reports.
 * Type: integer. Units: fingerprint rows per report.
 * Scope: database fingerprint report calls that omit the limit.
 * Consumers: telemetry_report_database_fingerprints() default.
 * Rationale: retain the existing bounded hot-spot list size.
 */
const TELEMETRY_DATABASE_FINGERPRINT_DEFAULT_LIMIT = 30;

/**
 * Set the default number of telemetry job runs returned by reports.
 * Type: integer. Units: job-run rows per report.
 * Scope: telemetry job-run report calls that omit the limit.
 * Consumers: telemetry_report_job_runs() default.
 * Rationale: preserve the existing bounded recent-run list size.
 */
const TELEMETRY_JOB_RUN_DEFAULT_LIMIT = 40;

/**
 * Return whether the core telemetry event table exists.
 *
 * @return bool True when the condition matches.
 */
function telemetry_schema_ready(): bool
{
    return presentation_schema_render_available(
        presentation_telemetry_schema_status(),
        'telemetry_runtime',
    );
}

/**
 * Return a stable request id for this PHP request.
 *
 * @return string Text result for the caller.
 */
function telemetry_request_id(): string
{
    if (!isset($GLOBALS['cms_request_id'])) {
        // $randomPart stores entropy for correlating local logs inside one request only.
        $randomPart = bin2hex(random_bytes(8));
        $GLOBALS['cms_request_id'] = substr(
            date('ymdHis') . $randomPart,
            0,
            26,
        );
    }
    return (string) $GLOBALS['cms_request_id'];
}

/**
 * Return whether the current request should be excluded from public telemetry.
 *
 * @return bool True when the condition matches.
 */
function telemetry_request_excluded(): bool
{
    if (!telemetry_public_usage_enabled() || !telemetry_schema_ready()) {
        return true;
    }
    if (
        telemetry_setting('telemetry_respect_dnt', '1') !== '0'
        && (string) (request_data('server')['HTTP_DNT'] ?? '') === '1'
    ) {
        return true;
    }
    if (
        telemetry_setting('telemetry_admin_excluded', '1') !== '0'
        && current_user()
    ) {
        return true;
    }
    return false;
}

/**
 * Return a normalized event name or null when the event is not supported.
 *
 * @param scalar $eventName Candidate event key; nonscalar inputs are rejected before casting, then scalar text is checked against the supported event allowlist.
 * @return ?string Canonical supported event name, or null when the input is nonscalar or unknown.
 */
function telemetry_event_name(mixed $eventName): ?string
{
    if (!is_scalar($eventName)) {
        return null;
    }
    // $eventName stores the candidate event key supplied by the client or server.
    $eventName = (string) $eventName;
    // $allowedEventNames stores the public telemetry allowlist.
    $allowedEventNames = [
        'public.session.started',
        'public.page.viewed',
        'public.gallery.viewed',
        'public.photo.opened',
        'public.photo.closed',
        'public.photo.visible_time',
        'client.performance.web_vital',
        'client.performance.page_load',
        'client.performance.image_decode',
        'client.performance.image_display',
        'client.error.javascript',
        'media.image.served',
        'media.thumbnail.served',
        'media.download.served',
        'cache.thumbnail.hit',
        'cache.thumbnail.miss',
        'cache.thumbnail.evicted',
        'cache.lightbox.hit',
        'cache.lightbox.miss',
        'cache.lightbox.evicted',
    ];
    return in_array($eventName, $allowedEventNames, true) ? $eventName : null;
}

/**
 * Return the page-view increment contributed by one telemetry event.
 *
 * Session lifecycle events deliberately do not count as page views. Only the
 * explicit public page/gallery view events advance the session page counter.
 *
 * @param string $eventName Event name value.
 * @return int Either zero or one.
 */
function telemetry_session_page_increment_for_event(string $eventName): int
{
    return in_array(
        $eventName,
        ['public.page.viewed', 'public.gallery.viewed'],
        true,
    )
        ? 1
        : 0;
}

/**
 * Return the aggregate metric name used for one raw event.
 *
 * @param string $eventName Event name value.
 * @param array<string,scalar|null|array<array-key,scalar|null>> $event Browser or application event.
 * @return ?string Aggregate metric name for a supported raw event, or null when the event is not aggregated.
 */
function telemetry_metric_name_for_event(
    string $eventName,
    array $event,
): ?string {
    if ($eventName === 'public.session.started') {
        return 'public.sessions';
    }
    if (
        $eventName === 'public.page.viewed'
        || $eventName === 'public.gallery.viewed'
    ) {
        return 'public.page_views';
    }
    if ($eventName === 'public.photo.opened') {
        return 'photo.views';
    }
    if ($eventName === 'public.photo.visible_time') {
        return 'photo.view_seconds';
    }
    if ($eventName === 'client.performance.web_vital') {
        // $metric stores the web vital metric name sent by the client.
        $metric = strtolower((string) ($event['metric'] ?? 'unknown'));
        return in_array($metric, ['lcp', 'cls', 'inp', 'fcp', 'ttfb'], true)
            ? 'web_vital.' . $metric
            : null;
    }
    if ($eventName === 'client.performance.page_load') {
        return 'client.page_load_ms';
    }
    if (str_starts_with($eventName, 'client.performance.image_')) {
        return (
            str_replace('client.performance.', 'client.', $eventName) . '_ms'
        );
    }
    if ($eventName === 'client.error.javascript') {
        return 'client.errors';
    }
    if (str_starts_with($eventName, 'media.')) {
        return str_replace('served', 'bytes', $eventName);
    }
    if (str_starts_with($eventName, 'cache.')) {
        return $eventName;
    }
    return null;
}

/**
 * Validate and persist a bounded first-party browser batch.
 *
 * One request owns one transaction. Raw rows preserve input order, session
 * deltas preserve the first and last metadata for each session, and aggregate
 * rows use a stable lock order. A lost commit acknowledgment is unconfirmed.
 * The wire format has no durable event ID, so a separate POST is a new delivery.
 *
 * @param array<array-key,mixed> $events Candidate browser observations.
 * @return array{accepted:int,stored:?int} Validated and confirmed committed
 *     counts. A null stored count means persistence could not be confirmed.
 */
function telemetry_record_browser_events(array $events): array
{
    $receipt = ['accepted' => 0, 'stored' => 0];
    if (telemetry_request_excluded() || telemetry_collection_sample_rate('telemetry_client_sample_rate', 1.0) === 0.0) {
        return $receipt;
    }
    $performanceEnabled = telemetry_setting_enabled('telemetry_performance_enabled', '1')
        && telemetry_collection_sample_rate('telemetry_performance_sample_rate', 0.25) > 0.0;
    $cacheEnabled = telemetry_setting_enabled('telemetry_cache_enabled', '1');

    $receivedAt = now_sql();
    $accepted = $galleries = $images = [];
    foreach (array_slice($events, 0, TELEMETRY_MODEL_COLLECTION_BATCH_ROWS) as $event) {
        if (!is_array($event)) {
            continue;
        }
        $eventName = telemetry_event_name($event['event_name'] ?? null);
        if ($eventName === null || str_starts_with($eventName, 'media.')) {
            continue; // Only the authorized delivery path can account for transferred bytes.
        }
        if ((!$performanceEnabled && str_starts_with($eventName, 'client.performance.'))
            || (!$cacheEnabled && str_starts_with($eventName, 'cache.'))) {
            continue;
        }
        foreach ($event as $key => $value) {
            if ($key !== 'context' && $value !== null && !is_scalar($value)) {
                continue 2;
            }
        }
        if (
            $eventName === 'client.performance.page_load'
            && (!is_numeric($event['value_ms'] ?? null) || (float) $event['value_ms'] <= 0)
        ) {
            continue;
        }
        $metricValue = $event['value_ms'] ?? $event['value'] ?? 0;
        // The raw timing field is an unsigned SQL integer. Aggregate precision
        // still retains fractional observations within the same supported range.
        if (!is_numeric($metricValue) || !is_finite((float) $metricValue)
            || (float) $metricValue < 0 || (float) $metricValue > 4294967295) {
            continue;
        }
        $sampledRate = $event['sampled_rate'] ?? 1;
        if (!is_numeric($sampledRate) || !is_finite((float) $sampledRate) || (float) $sampledRate <= 0) {
            continue;
        }

        $galleryId = telemetry_nullable_positive_int($event['gallery_id'] ?? null);
        $imageId = telemetry_nullable_positive_int($event['image_id'] ?? null);
        if ($galleryId !== null) {
            $galleries[$galleryId] = $galleryId;
        }
        if ($imageId !== null) {
            $images[$imageId] = $imageId;
        }
        $accepted[] = [$eventName, $event, $galleryId, $imageId];
    }
    $receipt['accepted'] = count($accepted);
    if ($accepted === []) {
        return $receipt;
    }
    try {
        $references = telemetry_model_collection_references(
            array_values($galleries),
            array_values($images),
        );
        telemetry_persist_browser_events($accepted, $references, $receivedAt);
        $receipt['stored'] = $receipt['accepted'];
        telemetry_log_collection_recovery('client');
    } catch (Throwable) {
        telemetry_log_collection_failure('client');
        $receipt['stored'] = null;
    }
    if ($receipt['stored'] !== null) {
        telemetry_ensure_current_semantics_marker();
    }
    return $receipt;
}

/**
 * Build ordered rows and write accepted browser observations in one transaction.
 *
 * @param list<array{string,array<string,mixed>,?int,?int}> $accepted Validated events and candidate references.
 * @param array{gallery_id:array<int,true>,image_id:array<int,true>} $references References resolved by the model.
 * @param string $receivedAt Shared SQL receipt time.
 * @return void Returns after all changes commit.
 */
function telemetry_persist_browser_events(array $accepted, array $references, string $receivedAt): void
{
    $raw = $sessions = $hourly = [];
    foreach ($accepted as [$eventName, $event, $galleryId, $imageId]) {
        $event['gallery_id'] = isset($references['gallery_id'][$galleryId]) ? $galleryId : null;
        $event['image_id'] = isset($references['image_id'][$imageId]) ? $imageId : null;
        $rows = telemetry_collection_rows($eventName, $event, $receivedAt, 'client', true);
        $raw[] = $rows['raw'];
        if ($rows['hourly'] !== null) {
            $hourly[] = $rows['hourly'];
        }
        $session = $rows['session'];
        if ($session === null) {
            continue;
        }
        $key = bin2hex($session['session_hash']);
        if (!isset($sessions[$key])) {
            $sessions[$key] = $session;
            continue;
        }
        $delta = &$sessions[$key];
        $delta['last_route_name'] = $session['last_route_name'];
        $delta['exit_route_name'] = $session['exit_route_name'];
        $delta['last_gallery_id'] = $session['last_gallery_id'] ?? $delta['last_gallery_id'];
        $delta['last_image_id'] = $session['last_image_id'] ?? $delta['last_image_id'];
        $delta['page_view_count'] += $session['page_view_count'];
        $delta['photo_view_count'] += $session['photo_view_count'];
        $delta['duration_seconds_capped'] += $session['duration_seconds_capped'];
        $delta['bounced'] = (int) ($delta['page_view_count'] <= 1);
        unset($delta);
    }
    ksort($sessions, SORT_STRING);
    $hourly = telemetry_coalesce_browser_hourly_rows($hourly);
    // The first fourteen ordered values form the hourly unique key.
    usort($hourly, static fn(array $left, array $right): int =>
        array_slice($left, 0, 14) <=> array_slice($right, 0, 14));
    telemetry_model_store_collection($raw, array_values($sessions), $hourly);
}

/**
 * Coalesce normalized hourly keys without changing per-sample DECIMAL conversion.
 *
 * This only handles the nonnegative values in accepted browser events. Values
 * whose PDO string representation is not a plain decimal retain their original
 * independent SQL rows. Bounded browser inputs keep scaled sums within int64.
 *
 * @param list<list<int|float|string>> $rows Hourly browser rows, one sample per row.
 * @return list<list<int|float|string>> Hourly rows with compatible contributions combined.
 */
function telemetry_coalesce_browser_hourly_rows(array $rows): array
{
    if (PHP_INT_SIZE < 8 || count($rows) < 2) {
        return $rows;
    }

    $aggregates = [];
    $unmerged = [];
    foreach ($rows as $row) {
        if (preg_match('/\A([0-9]{1,10})(?:\.([0-9]+))?\z/', (string) $row[16], $parts) !== 1) {
            $unmerged[] = $row;
            continue;
        }
        // PDO binds these values as decimal strings. Round each contribution to
        // the column's four decimal places before performing exact integer addition.
        $fraction = str_pad($parts[2] ?? '', 5, '0');
        $units = (int) $parts[1] * 10000 + (int) substr($fraction, 0, 4)
            + (int) ($fraction[4] >= '5');
        $key = serialize(array_slice($row, 0, 14));
        if (!isset($aggregates[$key])) {
            $row[16] = $row[17] = $row[18] = $units;
            $aggregates[$key] = $row;
            continue;
        }
        $aggregate = &$aggregates[$key];
        $aggregate[14] += $row[14];
        $aggregate[15] += $row[15];
        $aggregate[16] += $units;
        $aggregate[17] = min($aggregate[17], $units);
        $aggregate[18] = max($aggregate[18], $units);
        $aggregate[19] = max($aggregate[19], $row[19]);
        unset($aggregate);
    }

    foreach ($aggregates as $row) {
        $row[16] = telemetry_format_hourly_decimal($row[16]);
        $row[17] = telemetry_format_hourly_decimal($row[17]);
        $row[18] = telemetry_format_hourly_decimal($row[18]);
        $unmerged[] = $row;
    }
    return $unmerged;
}

/**
 * Format a nonnegative scaled DECIMAL(20,4) without using floating point.
 *
 * @param int $units Count of ten-thousandths.
 * @return string Plain decimal text for PDO binding.
 */
function telemetry_format_hourly_decimal(int $units): string
{
    return intdiv($units, 10000) . '.' . str_pad((string) ($units % 10000), 4, '0', STR_PAD_LEFT);
}

/**
 * Record a bounded collection failure without copying submitted values or SQL.
 *
 * @param string $source Trusted caller category.
 * @return void Writes a best-effort diagnostic independently of collection.
 */
function telemetry_log_collection_failure(string $source): void
{
    try {
        if (function_exists('Gallery\\Core\\admin_log_incident_load')) {
            \Gallery\Core\admin_log_incident_load();
        }
        if (function_exists(__NAMESPACE__ . '\\admin_log_incident_observe')) {
            admin_log_incident_observe('telemetry.ingest_failed', 'write_failed', [], 'warning', $source);
            return;
        }
        admin_log_event(
            'warning',
            'telemetry.ingest_failed',
            'Anonymous telemetry could not be stored.',
            ['source' => $source],
            [
                'category' => 'telemetry',
                'severity' => 'warning',
                'route_name' => 'telemetry_ingest',
            ],
        );
    } catch (Throwable) {
        // Telemetry and its diagnostics cannot interrupt delivery or its HTTP receipt.
    }
}

/**
 * Confirm a successful collection write for this independently recoverable producer.
 *
 * @param 'client'|'server' $source Trusted caller category.
 * @return void Records recovery when a prior incident is present.
 */
function telemetry_log_collection_recovery(string $source): void
{
    try {
        if (function_exists('Gallery\\Core\\admin_log_incident_load_if_present')) {
            \Gallery\Core\admin_log_incident_load_if_present('telemetry.ingest_failed', $source);
        }
        if (function_exists(__NAMESPACE__ . '\\admin_log_incident_recover')) {
            admin_log_incident_recover('telemetry.ingest_failed', $source);
        }
    } catch (Throwable) {
        // A recovery diagnostic cannot change the confirmed collection receipt.
    }
}

/**
 * Prepare the existing raw, session and hourly representations of an observation.
 *
 * @param string $eventName Allowlisted event name.
 * @param array<string,mixed> $event Browser or authorized delivery data.
 * @param string $receivedAt Shared local SQL time for the request's writes.
 * @param string $source Trusted collection source.
 * @param bool $includeRaw Whether the caller needs per-event detail.
 * @return array{raw:?list<scalar|null>,session:?array<string,scalar|null>,hourly:?list<scalar|null>} Prepared storage rows.
 */
function telemetry_collection_rows(
    string $eventName,
    array $event,
    string $receivedAt,
    string $source,
    bool $includeRaw,
): array {
    // $sessionHash stores the anonymized browser session hash.
    $sessionHash = telemetry_session_hash(
        $source === 'client' && isset($event['session_id']) ? (string) $event['session_id'] : null,
    );
    // $durationMs stores capped visible-time style duration.
    $durationMs = isset($event['duration_ms'])
        ? min(
            max(0, (int) $event['duration_ms']),
            telemetry_max_photo_view_ms(),
        )
        : null;
    // $browserFamily stores the normalized browser family bucket.
    $browserFamily = telemetry_enum(
        $event['browser_family'] ?? 'unknown',
        ['chrome', 'edge', 'firefox', 'safari', 'opera', 'other', 'unknown'],
        'unknown',
    );
    // $osFamily stores the normalized operating system family bucket.
    $osFamily = telemetry_enum(
        $event['os_family'] ?? 'unknown',
        [
            'windows',
            'macos',
            'ios',
            'android',
            'linux',
            'chromeos',
            'other',
            'unknown',
        ],
        'unknown',
    );
    // $deviceType stores the normalized device type bucket.
    $deviceType = telemetry_enum(
        $event['device_type'] ?? 'unknown',
        ['desktop', 'tablet', 'phone', 'bot', 'unknown'],
        'unknown',
    );
    // $viewportClass stores a coarse viewport width bucket.
    $viewportClass = telemetry_viewport_class(
        isset($event['viewport_width']) ? (int) $event['viewport_width'] : null,
    );
    // $galleryId stores a nullable local gallery identifier.
    $galleryId = telemetry_nullable_positive_int($event['gallery_id'] ?? null);
    // $imageId stores a nullable local image identifier.
    $imageId = telemetry_nullable_positive_int($event['image_id'] ?? null);
    // $referrerCategory stores a normalized referrer category.
    $referrerCategory = telemetry_enum(
        $event['referrer_category']
        ?? telemetry_referrer_category(
            request_data('server')['HTTP_REFERER'] ?? null,
        ),
        ['direct', 'internal', 'search', 'social', 'external', 'unknown'],
        'unknown',
    );

    $routeName = telemetry_short_identifier(
        $event['route_name'] ?? request_data('query')['page'] ?? 'unknown',
    );
    $browserMajor = telemetry_nullable_positive_int($event['browser_major_bucket'] ?? null);
    // The deployed schema uses an unsigned SMALLINT for these technical fields.
    $browserMajor = $browserMajor !== null && $browserMajor <= 65535 ? $browserMajor : null;
    $httpStatus = telemetry_nullable_positive_int($event['http_status'] ?? null);
    $httpStatus = $httpStatus !== null && $httpStatus <= 599 && $httpStatus >= 100 ? $httpStatus : null;
    $locale = telemetry_locale_bucket(isset($event['locale']) ? (string) $event['locale'] : null);
    $country = telemetry_setting_enabled('telemetry_geo_enabled')
        ? telemetry_short_identifier($event['country_code'] ?? null, 2)
        : null;
    $pageKind = telemetry_enum(
        $event['page_kind'] ?? 'unknown',
        [
            'home', 'gallery', 'subgallery', 'photo', 'media', 'admin',
            'download', 'api', 'other', 'unknown',
        ],
        'unknown',
    );
    $cacheResult = telemetry_enum(
        $event['cache_result'] ?? 'unknown',
        ['hit', 'miss', 'bypass', 'stale', 'evicted', 'discarded', 'unknown'],
        'unknown',
    );
    $mediaVariant = telemetry_enum(
        $event['media_variant'] ?? 'unknown',
        [
            'original', 'thumb_300', 'thumb_600', 'thumb_800', 'thumb_960',
            'thumb_1200', 'thumb_1280', 'thumb_1600', 'webp', 'jpg', 'unknown',
        ],
        'unknown',
    );

    $raw = $includeRaw ? [
        telemetry_datetime_from_event($event['occurred_at'] ?? null),
        $receivedAt,
        $eventName,
        $source,
        $sessionHash,
        telemetry_request_id(),
        $routeName,
        $pageKind,
        $galleryId,
        $imageId,
        $referrerCategory,
        $browserFamily,
        $browserMajor,
        $osFamily,
        $deviceType,
        $viewportClass,
        $locale,
        $country,
        $durationMs,
        telemetry_nullable_positive_int($event['value_count'] ?? null, 4294967295),
        telemetry_nullable_positive_int($event['value_bytes'] ?? null),
        telemetry_nullable_positive_int($event['value_ms'] ?? null, 4294967295),
        telemetry_value_bucket($event['value_bucket'] ?? null),
        $cacheResult,
        $mediaVariant,
        $httpStatus,
        telemetry_error_kind($event['error_kind'] ?? null),
        telemetry_sample_rate($event['sampled_rate'] ?? 1),
        telemetry_context_json($eventName, $event['context'] ?? []),
    ] : null;

    // Preserve the hourly route's older empty fallback when no route was supplied.
    $hourlyRoute = isset($event['route_name']) || isset(request_data('query')['page'])
        ? $routeName : null;
    $hourly = telemetry_hourly_sample($eventName, $event, $receivedAt, [
        'route_name' => $hourlyRoute ?? '',
        'page_kind' => $pageKind,
        'gallery_id' => $galleryId ?? 0,
        'image_id' => $imageId ?? 0,
        'browser_family' => $browserFamily,
        'os_family' => $osFamily,
        'device_type' => $deviceType,
        'viewport_class' => $viewportClass,
        'referrer_category' => $referrerCategory,
        'media_variant' => $mediaVariant,
        'cache_result' => $cacheResult,
    ], $durationMs);
    $session = $sessionHash === null ? null : telemetry_session_delta(
        $sessionHash, $eventName, $receivedAt, $durationMs, [
            'route_name' => $routeName,
            'gallery_id' => $galleryId,
            'image_id' => $imageId,
            'referrer_category' => $referrerCategory,
            'browser_family' => $browserFamily,
            'browser_major_bucket' => $browserMajor,
            'os_family' => $osFamily,
            'device_type' => $deviceType,
            'viewport_class' => $viewportClass,
            'locale_bucket' => $locale,
            'country_code' => $country,
        ],
    );
    return ['raw' => $raw, 'session' => $session, 'hourly' => $hourly];
}

/**
 * Prepare one anonymous session delta with immutable entry and mutable exit data.
 *
 * @param string $sessionHash Binary anonymous session identity.
 * @param string $eventName Canonical event name.
 * @param string $receivedAt Server SQL timestamp.
 * @param ?int $durationMs Normalized capped event duration in milliseconds.
 * @param array<string,scalar|null> $dimensions Normalized session dimensions.
 * @return array<string,scalar|null> Column-ordered session delta.
 */
function telemetry_session_delta(
    string $sessionHash,
    string $eventName,
    string $receivedAt,
    ?int $durationMs,
    array $dimensions,
): array {
    $pageIncrement = telemetry_session_page_increment_for_event($eventName);
    return [
        'session_hash' => $sessionHash,
        'started_at' => $receivedAt,
        'last_seen_at' => $receivedAt,
        'first_route_name' => $dimensions['route_name'],
        'last_route_name' => $dimensions['route_name'],
        'first_gallery_id' => $dimensions['gallery_id'],
        'last_gallery_id' => $dimensions['gallery_id'],
        'first_image_id' => $dimensions['image_id'],
        'last_image_id' => $dimensions['image_id'],
        'entry_referrer_category' => $dimensions['referrer_category'],
        'browser_family' => $dimensions['browser_family'],
        'browser_major_bucket' => $dimensions['browser_major_bucket'],
        'os_family' => $dimensions['os_family'],
        'device_type' => $dimensions['device_type'],
        'viewport_class' => $dimensions['viewport_class'],
        'locale_bucket' => $dimensions['locale_bucket'],
        'country_code' => $dimensions['country_code'],
        'page_view_count' => $pageIncrement,
        'photo_view_count' => (int) ($eventName === 'public.photo.opened'),
        'duration_seconds_capped' => $eventName === 'public.photo.visible_time'
            ? intdiv($durationMs ?? 0, 1000)
            : 0,
        'bounced' => (int) ($pageIncrement <= 1),
        'exit_route_name' => $dimensions['route_name'],
        'created_at' => $receivedAt,
        'updated_at' => $receivedAt,
    ];
}

/**
 * Normalize hourly aggregate dimensions to those that are meaningful for one metric.
 *
 * The hourly table has one wide composite key shared by unrelated metric families.
 * Persisting every request dimension for every metric creates high-cardinality rows
 * without improving the reports that consume them. This helper keeps only dimensions
 * used by the current reporting contract and always preserves device_type so the
 * all/non-bot-classified/bot-classified segment remains available. Unknown future
 * metrics deliberately retain every supplied dimension until they receive an explicit
 * contract here.
 *
 * @param string $metricName Aggregate metric name.
 * @param array<string,mixed> $dimensions Normalized candidate dimensions.
 * @return array<string,mixed> Dimensions safe for the shared hourly aggregate key.
 */
function telemetry_hourly_metric_dimensions(
    string $metricName,
    array $dimensions,
): array {
    $defaults = [
        'route_name' => '',
        'page_kind' => 'unknown',
        'gallery_id' => 0,
        'image_id' => 0,
        'browser_family' => 'unknown',
        'os_family' => 'unknown',
        'device_type' => 'unknown',
        'viewport_class' => 'unknown',
        'country_code' => '',
        'referrer_category' => 'unknown',
        'media_variant' => 'unknown',
        'cache_result' => 'unknown',
    ];
    $normalized = array_merge($defaults, $dimensions);

    if (
        $metricName === 'public.sessions'
        || $metricName === 'public.page_views'
    ) {
        $allowed = ['route_name', 'page_kind', 'gallery_id', 'device_type'];
    } elseif (
        $metricName === 'photo.views'
        || $metricName === 'photo.view_seconds'
    ) {
        $allowed = ['route_name', 'gallery_id', 'image_id', 'device_type'];
    } elseif ($metricName === 'client.errors') {
        $allowed = ['route_name', 'device_type'];
    } elseif (
        str_starts_with($metricName, 'web_vital.')
        || in_array(
            $metricName,
            [
                'client.page_load_ms',
                'client.image_decode_ms',
                'client.image_display_ms',
            ],
            true,
        )
    ) {
        $allowed = ['route_name', 'page_kind', 'device_type'];
    } elseif (str_starts_with($metricName, 'media.')) {
        $allowed = ['route_name', 'gallery_id', 'device_type', 'media_variant'];
    } elseif (str_starts_with($metricName, 'cache.')) {
        $allowed = ['device_type', 'cache_result'];
    } else {
        return $normalized;
    }

    foreach (array_keys($defaults) as $name) {
        if (!in_array($name, $allowed, true)) {
            $normalized[$name] = $defaults[$name];
        }
    }
    return $normalized;
}

/**
 * Prepare one hourly measurement with the canonical dimension policy.
 *
 * @param string $eventName Canonical event name.
 * @param array<string,mixed> $event Browser or authorized media measurement.
 * @param string $receivedAt Server-local SQL datetime shared with the raw receipt.
 * @param array<string,mixed> $dimensions Normalized dimensions for this event.
 * @param ?int $durationMs Normalized capped duration.
 * @return ?list<scalar|null> Column-ordered hourly sample or null for a raw-only event.
 */
function telemetry_hourly_sample(
    string $eventName,
    array $event,
    string $receivedAt,
    array $dimensions,
    ?int $durationMs,
): ?array {
    // $metricName stores the aggregate metric name derived from the event.
    $metricName = telemetry_metric_name_for_event($eventName, $event);
    if ($metricName === null) {
        return null;
    }
    // $value stores the numeric value to aggregate.
    $value = 1.0;
    if ($eventName === 'public.photo.visible_time' && $durationMs !== null) {
        $value = round($durationMs / 1000, 4);
    } elseif (
        str_contains($metricName, '_ms')
        || str_starts_with($metricName, 'web_vital.')
    ) {
        $value = (float) ($event['value_ms'] ?? $event['value'] ?? 0);
    } elseif (str_starts_with($metricName, 'media.')) {
        $value = (int) ($event['value_bytes'] ?? 0);
    }
    // Aggregate by receipt time; late beacons cannot reopen an archived day.
    $bucketStart = substr($receivedAt, 0, 13) . ':00:00';
    $dimensions = telemetry_hourly_metric_dimensions($metricName, $dimensions);
    return [
        $bucketStart,
        $metricName,
        (string) $dimensions['route_name'],
        (string) $dimensions['page_kind'],
        (int) $dimensions['gallery_id'],
        (int) $dimensions['image_id'],
        (string) $dimensions['browser_family'],
        (string) $dimensions['os_family'],
        (string) $dimensions['device_type'],
        (string) $dimensions['viewport_class'],
        (string) $dimensions['country_code'],
        (string) $dimensions['referrer_category'],
        (string) $dimensions['media_variant'],
        (string) $dimensions['cache_result'],
        1,
        1,
        $value,
        $value,
        $value,
        $receivedAt,
    ];
}

/**
 * Record one served public media response for anonymous telemetry.
 *
 * @param array<string,mixed> $image Image row or image data.
 * @param array<string,mixed> $gallery Gallery row or gallery data.
 * @param string $eventName Event name value.
 * @param int $bytes Bytes value.
 * @param string $mediaVariant Media variant value.
 * @param string $cacheResult Cache result value.
 * @param string $routeName Normalized route owning this response.
 * @param ?string $referrer Transient referrer reduced to a coarse category.
 * @param int $httpStatus HTTP status of the observed response.
 * @return void No return value; effects are recorded in the owned state.
 */
function telemetry_record_media_served_event(
    array $image,
    array $gallery,
    string $eventName,
    int $bytes,
    string $mediaVariant,
    string $cacheResult = 'miss',
    string $routeName = 'media',
    ?string $referrer = null,
    int $httpStatus = 200,
): void {
    if ($bytes <= 0 || !str_starts_with($eventName, 'media.')
        || telemetry_event_name($eventName) === null || telemetry_request_excluded()) {
        return;
    }
    $receivedAt = now_sql();
    $event = [
        'occurred_at' => gmdate('c'),
        'route_name' => $routeName !== '' ? $routeName : 'media',
        'page_kind' => 'media',
        'gallery_id' => (int) $gallery['id'],
        'image_id' => (int) $image['id'],
        'referrer_category' => telemetry_referrer_category($referrer),
        'value_bytes' => $bytes,
        'media_variant' => $mediaVariant,
        'cache_result' => $cacheResult,
        'http_status' => max(100, min(599, $httpStatus)),
    ] + telemetry_user_agent_buckets(
        (string) (request_data('server')['HTTP_USER_AGENT'] ?? ''),
    );

    $includeRaw = $httpStatus < 200 || $httpStatus >= 300
        || telemetry_setting_enabled('telemetry_media_detail_enabled');
    try {
        $rows = telemetry_collection_rows($eventName, $event, $receivedAt, 'server', $includeRaw);
        if ($rows['hourly'] === null) {
            return;
        }
        if ($rows['raw'] === null) {
            telemetry_model_upsert_hourly_metrics([$rows['hourly']]);
        } else {
            telemetry_model_store_collection([$rows['raw']], [], [$rows['hourly']]);
        }
        telemetry_log_collection_recovery('server');
        telemetry_ensure_current_semantics_marker();
    } catch (Throwable) {
        telemetry_log_collection_failure('server');
    }

}

/**
 * Format one byte count using 1024-based units.
 *
 * The telemetry dashboard uses binary units so large media totals stay readable
 * without implying decimal SI scaling.
 *
 * @param int|float $bytes Bytes value.
 * @param int $precision Precision value.
 * @return string Text result for the caller.
 */
function telemetry_format_bytes(int|float $bytes, int $precision = 1): string
{
    return \Gallery\Core\format_bytes($bytes, $precision);
}

/**
 * Return public telemetry bootstrap config for the rendered page.
 *
 * @param array<string,scalar|null> $context Context value.
 * @return array{enabled:false}|array{enabled:true,endpoint:string,sampleRate:float,performanceEnabled:bool,cacheEnabled:bool,performanceSampleRate:float,maxPhotoViewSeconds:int,respectDnt:bool,routeName:string,pageKind:string,galleryId:?int,imageId:?int,referrerCategory:string} Disabled state alone for excluded requests, otherwise the full browser bootstrap configuration.
 */
function telemetry_public_config(array $context = []): array
{
    if (telemetry_request_excluded()) {
        return ['enabled' => false];
    }
    return [
        'enabled' => true,
        'endpoint' => url_for('usage_collect'),
        'sampleRate' => telemetry_collection_sample_rate(
            'telemetry_client_sample_rate',
            1.0,
        ),
        'performanceEnabled' => telemetry_setting_enabled(
            'telemetry_performance_enabled',
            '1',
        ),
        'cacheEnabled' => telemetry_setting_enabled(
            'telemetry_cache_enabled',
            '1',
        ),
        'performanceSampleRate' => telemetry_collection_sample_rate(
            'telemetry_performance_sample_rate',
            0.25,
        ),
        'maxPhotoViewSeconds' => (int) telemetry_setting(
            'telemetry_max_photo_view_seconds',
            '900',
        ),
        'respectDnt' => telemetry_setting('telemetry_respect_dnt', '1') !== '0',
        'routeName' =>
            telemetry_short_identifier(
                $context['route_name']
                ?? request_data('query')['page']
                ?? 'unknown',
                80,
            ) ?? 'unknown',
        'pageKind' => telemetry_enum(
            $context['page_kind'] ?? 'unknown',
            [
                'home',
                'gallery',
                'subgallery',
                'photo',
                'media',
                'admin',
                'download',
                'api',
                'other',
                'unknown',
            ],
            'unknown',
        ),
        'galleryId' => telemetry_nullable_positive_int(
            $context['gallery_id'] ?? null,
        ),
        'imageId' => telemetry_nullable_positive_int(
            $context['image_id'] ?? null,
        ),
        'referrerCategory' => telemetry_referrer_category(
            request_data('server')['HTTP_REFERER'] ?? null,
        ),
    ];
}

/**
 * Append the public telemetry script config to the current page footer.
 *
 * @param array<string,scalar|null> $context Context value.
 *
 * @return void No return value; appends the enabled telemetry config and asset to the page footer.
 */
function telemetry_append_public_script(array $context = []): void
{
    // $config stores the minimized browser-side telemetry configuration.
    $config = telemetry_public_config($context);
    if (empty($config['enabled'])) {
        return;
    }
    append_cms_footer_script(
        'window.PHPGalleryTelemetry = '
            . json_encode(
                $config,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )
            . ';',
    );
    // $scriptPath stores the anonymous usage asset path used for cache busting.
    $scriptPath = dirname(__DIR__, 2) . '/public/assets/usage.js';
    append_cms_footer_html(
        '<script src="'
            . e(asset_url('assets/usage.js'))
            . '?v='
            . (is_file($scriptPath) ? filemtime($scriptPath) : time())
            . '"></script>',
    );
}

/**
 * Admin telemetry reporting query helpers.
 *
 * These functions keep anonymous telemetry report reads in the service layer so
 * controllers can focus on request handling and HTML response composition.
 */

/**
 * Normalize one analytics traffic segment for report queries.
 *
 * The value is intentionally a small semantic enum. Model helpers own the SQL
 * predicate and reject unsupported identifiers.
 *
 * @param scalar|array<array-key,mixed>|object|resource|null $value Candidate traffic segment.
 * @return string One of all, non_bot, bot, or unknown.
 */
function telemetry_traffic_segment(mixed $value): string
{
    if (!is_scalar($value)) {
        return 'all';
    }
    $segment = strtolower(trim((string) $value));
    return in_array($segment, ['all', 'non_bot', 'bot', 'unknown'], true)
        ? $segment
        : 'all';
}

/**
 * Return one aggregate metric sum from hourly metrics.
 *
 * @param string $metricName Metric name value.
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return float Numeric result for the caller.
 */
function telemetry_metric_sum(
    string $metricName,
    int $days = 30,
    string $trafficSegment = 'all',
): float {
    if (!telemetry_schema_ready()) {
        return 0.0;
    }
    return telemetry_model_metric_sum(
        $metricName,
        $days,
        telemetry_traffic_segment($trafficSegment),
    );
}

/**
 * Return one aggregate event count from hourly metrics.
 *
 * @param string $metricName Metric name value.
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return int Integer result for the caller.
 */
function telemetry_metric_events(
    string $metricName,
    int $days = 30,
    string $trafficSegment = 'all',
): int {
    if (!telemetry_schema_ready()) {
        return 0;
    }
    return telemetry_model_metric_events(
        $metricName,
        $days,
        telemetry_traffic_segment($trafficSegment),
    );
}

/**
 * Verify route and cache-identity columns needed by ranking destinations.
 *
 * @return bool True only when central inspection confirms the required columns;
 *     missing or unknown observations retain the read-only unlinked report.
 */
function telemetry_ranking_paths_available(): bool
{
    return schema_inspection_is_available(
        schema_inspection_column('galleries', 'url_path'),
    ) && schema_inspection_is_available(
        schema_inspection_column('images', 'url_slug'),
    ) && schema_inspection_is_available(
        schema_inspection_column('images', 'modified_at'),
    );
}

/**
 * Return top viewed photos using hourly aggregates.
 *
 * @param int $days Lookback window in days; defaults to 30.
 * @param int $limit Maximum photo rows returned; defaults to 15.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{id:int|string,filename:string,gallery_id:int|string,
 *     gallery_slug:string,gallery_title:string,image_url_slug:?string,
 *     gallery_url_path:?string,image_modified_at:?string,
 *     photo_views:int|string}> Ranked photos with
 *     verified public-route metadata, or empty when storage is unavailable.
 */
function telemetry_top_photos(
    int $days = 30,
    int $limit = TELEMETRY_TOP_PHOTO_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    if (!telemetry_schema_ready()) {
        return [];
    }
    return telemetry_model_top_photos(
        $days,
        $limit,
        telemetry_traffic_segment($trafficSegment),
        telemetry_ranking_paths_available(),
    );
}

/**
 * Return longest viewed photos using capped view-time aggregates.
 *
 * @param int $days Lookback window in days; defaults to 30.
 * @param int $limit Maximum photo rows returned; defaults to 15.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{id:int|string,filename:string,gallery_id:int|string,
 *     gallery_slug:string,gallery_title:string,image_url_slug:?string,
 *     gallery_url_path:?string,image_modified_at:?string,
 *     avg_view_seconds:float|string,
 *     view_count:int|string}> Ranked durations with verified public-route
 *     metadata, or empty when storage is unavailable.
 */
function telemetry_longest_viewed_photos(
    int $days = 30,
    int $limit = TELEMETRY_LONGEST_VIEWED_PHOTO_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    if (!telemetry_schema_ready()) {
        return [];
    }
    return telemetry_model_longest_viewed_photos(
        $days,
        $limit,
        telemetry_traffic_segment($trafficSegment),
        telemetry_ranking_paths_available(),
    );
}

/**
 * Return a bounded distribution of photo opens per anonymous session.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return list<array{bucket:string,sessions:int,photo_opens:int,avg_opens:float,max_opens:int,bucket_order:int}> Session counts grouped into bounded photo-open buckets, or empty when the query fails.
 */
function telemetry_report_photo_open_session_buckets(
    int $days,
    string $trafficSegment = 'all',
): array {
    try {
        return telemetry_model_report_photo_open_session_buckets(
            $days,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return aggregate diagnostics for unusually high photo-open session counts.
 *
 * @param int $days Lookback window in days.
 * @param int $threshold Strict per-session photo-open cutoff; defaults to 50.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and is not proof of a human visitor.
 * @return array{sessions:int|string,photo_opens:int|string,avg_opens_per_session:float|string,max_opens_per_session:int|string,sessions_above_threshold:int|string,largest_session_share_percent:float}|array{} Aggregate diagnostics, or an empty array when the query fails.
 */
function telemetry_report_photo_open_anomaly_summary(
    int $days,
    int $threshold = TELEMETRY_PHOTO_OPEN_ANOMALY_DEFAULT_THRESHOLD,
    string $trafficSegment = 'all',
): array {
    try {
        $row = telemetry_model_report_photo_open_anomaly_summary(
            $days,
            $threshold,
            telemetry_traffic_segment($trafficSegment),
        );
        $total = max(0, (int) ($row['photo_opens'] ?? 0));
        $maximum = max(0, (int) ($row['max_opens_per_session'] ?? 0));
        $row['largest_session_share_percent'] = $total > 0
            ? (100 * $maximum) / $total
            : 0.0;
        return $row;
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return aggregate galleries ranked by retained raw-event opens per session.
 *
 * @param int $days Days value bounded by the raw-event retention window.
 * @param int $minSessions Minimum sessions required before a gallery is shown; defaults to 3.
 * @param int $limit Maximum number of galleries; defaults to 20.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{gallery_id:int,title:string,sessions:int,photo_opens:int,avg_opens_per_session:float,max_opens_per_session:int}> Gallery aggregate counts ranked by average photo opens per session, or empty when the query fails.
 */
function telemetry_report_gallery_photo_opens_per_session(
    int $days,
    int $minSessions = TELEMETRY_GALLERY_PHOTO_OPEN_DEFAULT_MIN_SESSIONS,
    int $limit = TELEMETRY_GALLERY_PHOTO_OPEN_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    try {
        return telemetry_model_report_gallery_photo_opens_per_session(
            $days,
            $minSessions,
            telemetry_report_bound_int($limit, 1, 100),
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return normalized activation-origin counts from retained raw photo-open events.
 *
 * @param int $days Days value bounded by the raw-event retention window.
 * @return list<array{label:string,events:int}> Structured result data for the caller.
 * @param string $trafficSegment Normalized technical traffic segment, not proof of a human visitor.
 * @param ?bool $available Set false on query failure and true only after successful execution.
 */
function telemetry_report_photo_open_origins(
    int $days,
    string $trafficSegment = 'all',
    ?bool &$available = null,
): array {
    $available = false;
    try {
        $rows = telemetry_model_report_photo_open_origins(
            $days,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
    $available = true;
    $allowed = [
        'click',
        'keyboard',
        'swipe',
        'slideshow',
        'history',
        'direct',
        'fallback',
        'unknown',
        'legacy_unclassified',
    ];
    $normalized = [];
    foreach ($rows as $row) {
        $label = (string) ($row['label'] ?? 'legacy_unclassified');
        if (!in_array($label, $allowed, true)) {
            $label = 'unknown';
        }
        if (!isset($normalized[$label])) {
            $normalized[$label] = ['label' => $label, 'events' => 0];
        }
        $normalized[$label]['events'] += (int) ($row['events'] ?? 0);
    }
    usort(
        $normalized,
        static fn(array $a, array $b): int => (
            $b['events'] <=> $a['events'] ?: strcmp($a['label'], $b['label'])
        ),
    );
    return array_values($normalized);
}

/**
 * Return browser family mix using anonymous session aggregates.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return list<array{browser_family:string,sessions:int}> Browser-family session counts ordered by session volume, or empty when storage is unavailable.
 */
function telemetry_browser_mix(
    int $days = 30,
    string $trafficSegment = 'all',
): array {
    if (!telemetry_schema_ready()) {
        return [];
    }
    return telemetry_model_browser_mix(
        $days,
        telemetry_traffic_segment($trafficSegment),
    );
}

/**
 * Return cache result distribution from hourly metrics.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return list<array{cache_result:?string,events:int}> Hourly cache-result event counts ordered by volume, or empty when storage is unavailable.
 */
function telemetry_cache_mix(
    int $days = 30,
    string $trafficSegment = 'all',
): array {
    if (!telemetry_schema_ready()) {
        return [];
    }
    return telemetry_model_cache_mix(
        $days,
        telemetry_traffic_segment($trafficSegment),
    );
}

/**
 * Return a bounded integer for report query limits and day windows.
 *
 * @param int $value Value to process.
 * @param int $min Min value.
 * @param int $max Max value.
 * @return int Integer result for the caller.
 */
function telemetry_report_bound_int(int $value, int $min, int $max): int
{
    return max($min, min($max, $value));
}

/**
 * Return the table row count when a telemetry table exists.
 *
 * @param string $tableName Table name value.
 * @return int Integer result for the caller.
 */
function telemetry_report_table_count(string $tableName): int
{
    try {
        return telemetry_model_report_table_count($tableName);
    } catch (Throwable) {
        return 0;
    }
}

/**
 * Return a bounded operator-facing snapshot of telemetry storage and cardinality.
 *
 * This is diagnostic evidence only. It does not mutate retention, indexes, or
 * table layout. Approximate row growth is derived from the most recent seven-day
 * row count and is intentionally labelled as an estimate rather than a capacity
 * prediction.
 *
 * @param int $reportDays Selected report window in days.
 * @return array{available:bool,recent_days:int,report_days:int,hourly_retention_days:int,daily_retention_days:int,aggregate_source_state:string,tables:list<array{table_name:string,exact_rows:int,recent_rows:int,overdue_rows:int,oldest_row:?string,newest_row:?string,data_bytes:int,index_bytes:int,total_bytes:int,retention_days:int,approx_rows_per_day:float}>,hourly_metric_cardinality:list<array{metric_name:string,row_count:int|string,route_cardinality:int|string,page_kind_cardinality:int|string,gallery_cardinality:int|string,image_cardinality:int|string,browser_cardinality:int|string,os_cardinality:int|string,device_cardinality:int|string,viewport_cardinality:int|string,referrer_cardinality:int|string,media_variant_cardinality:int|string,cache_cardinality:int|string}>} Storage evidence or unavailable state with empty collections.
 */
function telemetry_report_storage_diagnostics(int $reportDays = 30): array
{
    $reportDays = telemetry_report_bound_int($reportDays, 1, 3650);
    $recentDays = 7;
    try {
        $retentionByTable = [
            'telemetry_events' => telemetry_maintenance_retention_days(
                'telemetry_raw_retention_days',
                7,
                1,
                90,
            ),
            'telemetry_sessions' => telemetry_maintenance_retention_days(
                'telemetry_session_retention_days',
                30,
                1,
                365,
            ),
            'telemetry_hourly_metrics' => telemetry_maintenance_retention_days(
                'telemetry_hourly_retention_days',
                90,
                7,
                730,
            ),
            'telemetry_daily_metrics' => telemetry_maintenance_retention_days(
                'telemetry_daily_retention_days',
                730,
                30,
                3650,
            ),
            'telemetry_db_query_metrics' => telemetry_database_retention_days(true),
            'telemetry_job_runs' => 180,
        ];
        $checkpoint = telemetry_rollup_checkpoint();
        $tables = telemetry_model_report_storage_diagnostics(
            $recentDays,
            $retentionByTable,
            $checkpoint,
        );
        foreach ($tables as &$row) {
            $tableName = (string) ($row['table_name'] ?? '');
            $row['retention_days'] = (int) ($retentionByTable[$tableName] ?? 0);
            $row['approx_rows_per_day'] =
                (int) ($row['recent_rows'] ?? 0) / $recentDays;
        }
        unset($row);

        $hourlyRetentionDays =
            (int) $retentionByTable['telemetry_hourly_metrics'];
        $settings = telemetry_all_settings();
        return [
            'available' => true,
            'recent_days' => $recentDays,
            'report_days' => $reportDays,
            'hourly_retention_days' => $hourlyRetentionDays,
            'daily_retention_days' =>
                (int) $retentionByTable['telemetry_daily_metrics'],
            'aggregate_source_state' => $reportDays <= $hourlyRetentionDays
                ? 'hourly_within_retention'
                : 'daily_required_for_full_window',
            'tables' => $tables,
            'raw_events' => telemetry_model_report_raw_event_cardinality(
                $recentDays,
                $retentionByTable['telemetry_events'],
            ),
            'rollup_checkpoint' => $checkpoint,
            'compaction_checkpoint' => $settings['telemetry_daily_compact_after'] ?? null,
            'latest_maintenance' => telemetry_maintenance_model_latest_run(),
            'hourly_metric_cardinality' => telemetry_model_report_hourly_metric_cardinality(
                $reportDays,
                30,
            ),
        ];
    } catch (Throwable) {
        return [
            'available' => false,
            'recent_days' => $recentDays,
            'report_days' => $reportDays,
            'hourly_retention_days' =>
                (int) ($retentionByTable['telemetry_hourly_metrics'] ?? 0),
            'daily_retention_days' =>
                (int) ($retentionByTable['telemetry_daily_metrics'] ?? 0),
            'aggregate_source_state' => 'unavailable',
            'tables' => [],
            'hourly_metric_cardinality' => [],
        ];
    }
}

/**
 * Compare recent completed-day hourly aggregates with persisted daily rollups.
 *
 * This diagnostic validates the semantic prerequisite for a future long-window
 * report switch. It is read-only and does not select the daily table for current
 * reports. The current partial day is excluded so ordinary rollup lag does not
 * create a false mismatch.
 *
 * @param int $completedDays Number of completed days to compare.
 * @param string $trafficSegment Traffic segment selector.
 * @return array<string,mixed> Rollup readiness summary and per-metric comparisons.
 */
function telemetry_report_daily_rollup_consistency(
    int $completedDays = 7,
    string $trafficSegment = 'all',
): array {
    $completedDays = telemetry_report_bound_int($completedDays, 1, 30);
    try {
        $sourceRows = telemetry_model_report_daily_rollup_consistency(
            $completedDays,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [
            'available' => false,
            'completed_days' => $completedDays,
            'state' => 'unavailable',
            'mismatch_count' => 0,
            'metrics' => [],
        ];
    }

    $hourlyByMetric = [];
    foreach ((array) ($sourceRows['hourly'] ?? []) as $row) {
        $metricName = (string) ($row['metric_name'] ?? '');
        if ($metricName !== '') {
            $hourlyByMetric[$metricName] = $row;
        }
    }
    $dailyByMetric = [];
    foreach ((array) ($sourceRows['daily'] ?? []) as $row) {
        $metricName = (string) ($row['metric_name'] ?? '');
        if ($metricName !== '') {
            $dailyByMetric[$metricName] = $row;
        }
    }

    $metricNames = array_values(array_unique(array_merge(
        array_keys($hourlyByMetric),
        array_keys($dailyByMetric),
    )));
    sort($metricNames, SORT_STRING);
    $metrics = [];
    $mismatchCount = 0;
    $sampledMetricCount = 0;
    foreach ($metricNames as $metricName) {
        $hourly = (array) ($hourlyByMetric[$metricName] ?? []);
        $daily = (array) ($dailyByMetric[$metricName] ?? []);
        $hourlySamples = max(0, (int) ($hourly['sample_count'] ?? 0));
        $dailySamples = max(0, (int) ($daily['sample_count'] ?? 0));
        $hourlyEvents = max(0, (int) ($hourly['event_count'] ?? 0));
        $dailyEvents = max(0, (int) ($daily['event_count'] ?? 0));
        $hourlyValue = (float) ($hourly['value_sum'] ?? 0.0);
        $dailyValue = (float) ($daily['value_sum'] ?? 0.0);
        $sampleDifference = $hourlySamples - $dailySamples;
        $eventDifference = $hourlyEvents - $dailyEvents;
        $valueDifference = $hourlyValue - $dailyValue;
        $valueTolerance = max(0.0001, abs($hourlyValue) * 0.000000001);

        if (
            $hourlySamples === 0
            && $dailySamples === 0
            && $hourlyEvents === 0
            && $dailyEvents === 0
            && abs($hourlyValue) <= $valueTolerance
            && abs($dailyValue) <= $valueTolerance
        ) {
            $status = 'no_samples';
        } elseif (
            (
                $hourlySamples > 0
                || $hourlyEvents > 0
                || abs($hourlyValue) > $valueTolerance
            )
            && $dailySamples === 0
            && $dailyEvents === 0
            && abs($dailyValue) <= $valueTolerance
        ) {
            $status = 'daily_missing';
            $sampledMetricCount++;
            $mismatchCount++;
        } else {
            $sampledMetricCount++;
            $matches =
                $sampleDifference === 0
                && $eventDifference === 0
                && abs($valueDifference) <= $valueTolerance;
            $status = $matches ? 'match' : 'mismatch';
            if (!$matches) {
                $mismatchCount++;
            }
        }

        $metrics[] = [
            'metric_name' => $metricName,
            'status' => $status,
            'hourly_samples' => $hourlySamples,
            'daily_samples' => $dailySamples,
            'sample_difference' => $sampleDifference,
            'hourly_events' => $hourlyEvents,
            'daily_events' => $dailyEvents,
            'event_difference' => $eventDifference,
            'hourly_value_sum' => $hourlyValue,
            'daily_value_sum' => $dailyValue,
            'value_difference' => $valueDifference,
        ];
    }

    $state = $sampledMetricCount === 0
        ? 'no_samples'
        : ($mismatchCount === 0 ? 'match' : 'mismatch');

    return [
        'available' => true,
        'completed_days' => $completedDays,
        'state' => $state,
        'mismatch_count' => $mismatchCount,
        'metrics' => $metrics,
    ];
}

/** Reset request-local SQL runtime evidence before building one telemetry export.
 *
 * @return void Clears the report-query profile through its model owner.
 */
function telemetry_reset_report_query_profile(): void
{
    telemetry_model_reset_report_query_profile();
}

/**
 * Return request-local SQL runtime evidence for telemetry report queries.
 *
 * The model profiler stores timings in memory only. No SQL text, bound values,
 * result data, or database error messages are persisted or returned here.
 *
 * @return array<int,array<string,mixed>> Bounded report-query timing rows.
 */
function telemetry_report_query_profile(): array
{
    try {
        return telemetry_model_report_query_profile();
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return sanitized optimizer plans for fixed telemetry report query families.
 *
 * @param int $days Report window in days.
 * @param string $trafficSegment Normalized traffic segment.
 * @return array<int,array<string,mixed>> Safe EXPLAIN plan rows.
 */
function telemetry_report_query_plans(
    int $days,
    string $trafficSegment = 'all',
): array {
    try {
        return telemetry_model_report_query_plans(
            telemetry_report_bound_int($days, 1, 3650),
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return the session quality summary for the report window.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return array{sessions:int,page_views:int,photo_views:int,duration_seconds:int,avg_pages_per_session:float,avg_photos_per_session:float,avg_duration_seconds:float,bounced_sessions:int,previous_sessions:int,recent_sessions:int}|array{} Session totals and quality metrics, or an empty result when the report query fails.
 */
function telemetry_report_session_summary(
    int $days,
    string $trafficSegment = 'all',
): array {
    try {
        return telemetry_model_report_session_summary(
            $days,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Merge daily aggregate metrics with canonical unique-session counts.
 *
 * @param list<array{report_date:string,page_views:int|string,
 *     photo_views:int|string,photo_seconds:int|float|string,
 *     client_errors:int|string,media_bytes:int|float|string,
 *     image_bytes?:int|float|string}> $metricRows Daily aggregates with optional
 *     image-only byte totals, including numeric SQL scalar strings.
 * @param list<array{report_date:string,sessions:int}> $sessionRows Daily canonical session rows.
 * @return list<array{report_date:string,page_views:int|string,
 *     photo_views:int|string,photo_seconds:int|float|string,
 *     client_errors:int|string,media_bytes:int|float|string,
 *     image_bytes?:int|float|string,sessions:int}> Date-ordered metrics preserving
 *     supplied image-only bytes, merged with canonical session counts.
 */
function telemetry_merge_daily_trends(
    array $metricRows,
    array $sessionRows,
): array {
    $byDate = [];
    foreach ($metricRows as $row) {
        $reportDate = (string) ($row['report_date'] ?? '');
        if ($reportDate === '') {
            continue;
        }
        $row['sessions'] = 0;
        $byDate[$reportDate] = $row;
    }
    foreach ($sessionRows as $row) {
        $reportDate = (string) ($row['report_date'] ?? '');
        if ($reportDate === '') {
            continue;
        }
        if (!isset($byDate[$reportDate])) {
            $byDate[$reportDate] = [
                'report_date' => $reportDate,
                'page_views' => 0,
                'photo_views' => 0,
                'photo_seconds' => 0,
                'client_errors' => 0,
                'media_bytes' => 0,
            ];
        }
        $byDate[$reportDate]['sessions'] = (int) ($row['sessions'] ?? 0);
    }
    ksort($byDate, SORT_STRING);
    return array_values($byDate);
}

/**
 * Return daily trend rows for common report metrics.
 *
 * Session counts come from telemetry_sessions, the canonical unique-session
 * source. Additive event metrics can use finalized daily rows for covered whole
 * days outside hourly retention, with hourly rows on partial boundaries.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return list<array{report_date:string,page_views:int|string,
 *     photo_views:int|string,photo_seconds:int|float|string,
 *     client_errors:int|string,media_bytes:int|float|string,
 *     image_bytes?:int|float|string,sessions:int}> Date-ordered daily totals and
 *     canonical session counts; image-only bytes exclude downloads.
 */
function telemetry_report_daily_trends(
    int $days,
    string $trafficSegment = 'all',
): array {
    $trafficSegment = telemetry_traffic_segment($trafficSegment);
    try {
        $hourlyDays = telemetry_retention_days('telemetry_hourly_retention_days', 90, 7, 730);
        $dailyDays = telemetry_retention_days('telemetry_daily_retention_days', 730, 30, 3650);
        $checkpoint = null;
        if ($days > $hourlyDays) {
            try {
                $checkpoint = telemetry_rollup_checkpoint();
            } catch (Throwable) {
                // Hourly rows remain available even if the historical archive cannot be verified.
            }
        }
        return telemetry_merge_daily_trends(
            telemetry_model_report_daily_trends(
                $days, $trafficSegment, $checkpoint, $hourlyDays, $dailyDays,
            ),
            telemetry_model_report_daily_sessions($days, $trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return cross-source consistency diagnostics for one telemetry report window.
 *
 * @param int $days Days value.
 * @param array{sessions:int,page_views?:int} $sessionSummary Canonical session summary.
 * @param list<array{sessions:int,page_views:int}> $dailyTrends Daily report rows with canonical sessions.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return array{session_summary:int,daily_sessions:int,session_difference:int,hourly_page_views:int,daily_page_views:int,page_view_difference:int,session_row_page_views:int,session_row_page_view_difference:int,semantics_version:int,stored_semantics_version:int,semantics_effective_at:?string} Cross-source counters and differences for session, hourly, and daily reporting semantics.
 */
function telemetry_report_consistency(
    int $days,
    array $sessionSummary,
    array $dailyTrends,
    string $trafficSegment = 'all',
): array {
    $summarySessions = (int) ($sessionSummary['sessions'] ?? 0);
    $dailySessions = 0;
    $dailyPageViews = 0;
    foreach ($dailyTrends as $row) {
        $dailySessions += (int) ($row['sessions'] ?? 0);
        $dailyPageViews += (int) ($row['page_views'] ?? 0);
    }
    $hourlyPageViews = telemetry_metric_events(
        'public.page_views',
        $days,
        telemetry_traffic_segment($trafficSegment),
    );
    $sessionPageViews = (int) ($sessionSummary['page_views'] ?? 0);

    return [
        'session_summary' => $summarySessions,
        'daily_sessions' => $dailySessions,
        'session_difference' => $summarySessions - $dailySessions,
        'hourly_page_views' => $hourlyPageViews,
        'daily_page_views' => $dailyPageViews,
        'page_view_difference' => $hourlyPageViews - $dailyPageViews,
        'session_row_page_views' => $sessionPageViews,
        'session_row_page_view_difference' =>
            $sessionPageViews - $hourlyPageViews,
        'semantics_version' => TELEMETRY_SEMANTICS_VERSION,
        'stored_semantics_version' => telemetry_semantics_version(),
        'semantics_effective_at' => telemetry_semantics_effective_at(),
    ];
}

/**
 * Return top gallery engagement rows for the report window.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum gallery rows returned; defaults to 25.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{id:int,title:string,slug:string,page_views:int,photo_views:int,photo_seconds:int|float,media_bytes:int|float}> Gallery page, photo and media totals ranked by engagement, or empty when the query fails.
 */
function telemetry_report_top_galleries(
    int $days,
    int $limit = TELEMETRY_TOP_GALLERY_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_top_galleries(
            $days,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return top route rows for the report window.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum route rows returned; defaults to 25.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{route_name:string,page_views:int,photo_views:int,client_errors:int,media_bytes:int|float}> Route page, photo, error and media totals ranked by activity, or empty when the query fails.
 */
function telemetry_report_top_routes(
    int $days,
    int $limit = TELEMETRY_TOP_ROUTE_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_top_routes(
            $days,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return a distribution from hourly aggregate dimensions.
 *
 * @param string $dimension Dimension value.
 * @param int $days Lookback window in days.
 * @param string $metricName Metric name value.
 * @param int $limit Maximum dimension rows returned; defaults to 20.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{label:string,events:int,value_sum:int|float}> Dimension labels with event and value totals, or empty when unsupported or unavailable.
 */
function telemetry_report_metric_distribution(
    string $dimension,
    int $days,
    string $metricName,
    int $limit = TELEMETRY_METRIC_DISTRIBUTION_DEFAULT_LIMIT,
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
        return [];
    }
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_metric_distribution(
            $dimension,
            $days,
            $metricName,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return session distribution rows from the session table.
 *
 * @param string $dimension Dimension value.
 * @param int $days Lookback window in days.
 * @param int $limit Maximum dimension rows returned; defaults to 20.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{label:string,sessions:int,page_views:int,photo_views:int,avg_duration_seconds:int|float}> Session dimension labels with session, view and average-duration totals, or empty when unsupported or unavailable.
 */
function telemetry_report_session_distribution(
    string $dimension,
    int $days,
    int $limit = TELEMETRY_SESSION_DISTRIBUTION_DEFAULT_LIMIT,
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
        return [];
    }
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_session_distribution(
            $dimension,
            $days,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return web vital and browser performance aggregates.
 *
 * @param int $days Days value.
 * @param string $trafficSegment Normalized technical traffic segment; allowed values are all, non_bot, bot, or unknown.
 *
 * @return list<array{metric_name:string,samples:int,avg_value:?float,min_value:?float,max_value:?float}> Web-vital and browser-performance aggregates grouped by metric name, or empty when the query fails.
 */
function telemetry_report_performance_metrics(
    int $days,
    string $trafficSegment = 'all',
): array {
    try {
        return telemetry_model_report_performance_metrics(
            $days,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return client error distribution rows.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum error-group rows returned; defaults to 25.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{error_kind:string,route_name:string,events:int,last_seen:string}> Client error kinds and routes ranked by event count, or empty when the query fails.
 */
function telemetry_report_client_errors(
    int $days,
    int $limit = TELEMETRY_CLIENT_ERROR_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_client_errors(
            $days,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return recent anonymized telemetry events for the access log section.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum event rows returned; defaults to 80.
 * @param string $trafficSegment Normalized technical traffic segment; defaults to all and accepts all, non_bot, bot, or unknown.
 *
 * @return list<array{occurred_at:string,event_name:string,source:string,route_name:?string,page_kind:?string,gallery_id:?int,image_id:?int,referrer_category:?string,browser_family:?string,os_family:?string,device_type:?string,viewport_class:?string,media_variant:?string,cache_result:?string,http_status:?int,error_kind:?string,value_bytes:?int,value_ms:?int,duration_ms_capped:?int}> Recent anonymized events ordered newest first, or empty when the query fails.
 */
function telemetry_report_recent_events(
    int $days,
    int $limit = TELEMETRY_RECENT_EVENT_DEFAULT_LIMIT,
    string $trafficSegment = 'all',
): array {
    $limit = telemetry_report_bound_int($limit, 1, 200);
    try {
        return telemetry_model_report_recent_events(
            $days,
            $limit,
            telemetry_traffic_segment($trafficSegment),
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return database telemetry summary rows.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum summary rows returned; defaults to 40.
 * @return list<array<string,mixed>> Database summary rows, or an empty list when the query fails.
 */
function telemetry_report_database_summary(
    int $days,
    int $limit = TELEMETRY_DATABASE_SUMMARY_DEFAULT_LIMIT,
): array
{
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_database_summary($days, $limit);
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return total database telemetry counters for the report window.
 *
 * @param int $days Days value.
 * @return array{query_count:float,fingerprinted_query_count:float,slow_count:float,failed_count:float,first_bucket:?string,last_bucket:?string} Database query totals, fingerprint coverage and first/last bucket timestamps when verified.
 */
function telemetry_report_database_totals(int $days): array
{
    try {
        return telemetry_model_report_database_totals($days);
    } catch (Throwable) {
        return [
            'query_count' => 0.0,
            'fingerprinted_query_count' => 0.0,
            'slow_count' => 0.0,
            'failed_count' => 0.0,
            'first_bucket' => null,
            'last_bucket' => null,
        ];
    }
}

/**
 * Return database fingerprint hot spots.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum fingerprint rows returned; defaults to 30.
 * @param string $ranking One of slow, volume or failed; defaults to slow ordering.
 * @return list<array{query_fingerprint:string,route_name:string,operation:string,table_name:string,query_count:int,failed_count:int,slow_count:int,total_latency_ms:float,avg_latency_ms:float,max_latency_ms:float}> Ranked fingerprint rows, or an empty list when the query fails.
 */
function telemetry_report_database_fingerprints(
    int $days,
    int $limit = TELEMETRY_DATABASE_FINGERPRINT_DEFAULT_LIMIT,
    string $ranking = 'slow',
): array {
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_database_fingerprints(
            $days,
            $limit,
            $ranking,
        );
    } catch (Throwable) {
        return [];
    }
}

/**
 * Return recent telemetry job runs.
 *
 * @param int $days Lookback window in days.
 * @param int $limit Maximum job-run rows returned; defaults to 40.
 * @return list<array<string,mixed>> Recent job-run rows, or an empty list when the query fails.
 */
function telemetry_report_job_runs(
    int $days,
    int $limit = TELEMETRY_JOB_RUN_DEFAULT_LIMIT,
): array
{
    $limit = telemetry_report_bound_int($limit, 1, 100);
    try {
        return telemetry_model_report_job_runs($days, $limit);
    } catch (Throwable) {
        return [];
    }
}
