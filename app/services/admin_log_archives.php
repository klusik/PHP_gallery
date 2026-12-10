<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_log_archives.php
 * Module Type: Service
 *
 * Purpose:
 *   Archives completed Admin log days into immutable filesystem ZIP files while
 *   keeping the live admin_logs table bounded by an administrator-selected window.
 *
 * Responsibilities:
 *   - Keep only the selected recent live-log window in MariaDB
 *   - Stream completed historical days to JSON and static HTML without large buffers
 *   - Verify each ZIP before deleting the represented database rows
 *   - Recover safely when a process stops after archive creation but before cleanup
 *   - Expose filesystem archive metadata for the Admin Logs archive browser
 *   - Discover all legacy and segmented archive days through a bounded read-only catalog
 *   - Run opportunistically after normal page loads on a lightweight 24-hour counter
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
 *   2026-12-09
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\request_data;
use function Gallery\Models\admin_log_archive_model_day_snapshot;
use function Gallery\Models\admin_log_archive_model_oldest_eligible_created_at;
use function Gallery\Models\admin_log_archive_model_eligible_summary;
use function Gallery\Models\admin_log_archive_model_row_batch;
use DateTimeImmutable;
use RuntimeException;
use Throwable;
use ZipArchive;
use function Gallery\Core\now_sql;

require_once __DIR__ . '/admin_log_archive_admission.php';

/**
 * Select the default live-retention period for Admin logs.
 * Type: integer. Units: days.
 * Scope: Admin log retention setting when missing or unsupported.
 * Consumers: retention normalization and settings fallback.
 * Rationale: keep the current 30-day default while allowing explicit supported choices.
 */
const ADMIN_LOG_ARCHIVE_DEFAULT_RETENTION_DAYS = 30;

/**
 * Enumerate supported live-retention periods; zero means retain logs indefinitely.
 * Type: list<int>. Units: days, with zero meaning no automatic archive.
 * Scope: Admin log retention setting and selector.
 * Consumers: retention option presenter and normalization.
 * Rationale: accept only reviewed retention periods, including the Forever choice.
 */
const ADMIN_LOG_ARCHIVE_RETENTION_OPTIONS = [2, 7, 30, 90, 0];

/**
 * Schedule the normal next Admin log archive maintenance check.
 * Type: integer. Units: seconds between scheduled checks.
 * Scope: Admin log archive scheduler.
 * Consumers: request scheduler cadence and maintenance retry state.
 * Rationale: keep routine archival checks on a daily cadence.
 */
const ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS = 86400;

/**
 * Limit the maintenance work requested by one archive opportunity.
 * Type: float. Units: seconds. Scope: a direct Admin archive opportunity.
 * Consumers: orphan scan, archive work and verified deletion.
 * Rationale: share a short budget across cleanup and archive phases.
 */
const ADMIN_LOG_ARCHIVE_MAINTENANCE_SLICE_SECONDS = 5.0;

/**
 * Reserve a bounded tail of an archive opportunity for verified-checkpoint
 * continuation after the orphan scanner has made safe progress.
 * Type: float. Units: seconds. Scope: one maintenance request with a verified
 * active archive checkpoint and incomplete, error-free orphan cleanup.
 * Consumers: orphan scan deadline and verify/publish continuation deadline.
 * Rationale: let both owners advance without extending the existing five-second
 * request budget or admitting another segment while inventory is incomplete.
 */
const ADMIN_LOG_ARCHIVE_CLEANUP_CONTINUATION_RESERVE_SECONDS = 1.0;

/**
 * Require useful time for both the orphan scan and its reserved continuation.
 * Type: float. Units: seconds. Scope: selection of the split archive slice.
 * Consumers: maintenance entrypoint before orphan inventory begins.
 * Rationale: below two one-second windows, give the remaining time to cleanup
 * alone rather than repeatedly starving either bounded owner with tiny slices.
 */
const ADMIN_LOG_ARCHIVE_SPLIT_SLICE_MINIMUM_SECONDS = 2.0;

/**
 * Require repeated archive opportunities without checkpoint progress before
 * labelling the active job stalled in Admin diagnostics.
 * Type: integer. Units: eligible archive attempts. Scope: one active archive
 * date after orphan cleanup has stopped blocking its worker.
 * Consumers: persisted no-progress counter and diagnostic status projection.
 * Rationale: three due owner attempts distinguish a repeated stall from a
 * single shared-host delay or transient no-op opportunity.
 */
const ADMIN_LOG_ARCHIVE_STALLED_ATTEMPT_THRESHOLD = 3;

/**
 * Retry soon when eligible archive backlog remains after a bounded slice.
 * Type: integer. Units: seconds before retry.
 * Scope: Admin log archive scheduler after incomplete progress.
 * Consumers: next-run state calculation.
 * Rationale: continue backlog catch-up without waiting for the normal daily interval.
 */
const ADMIN_LOG_ARCHIVE_BACKLOG_RETRY_SECONDS = 60;

/**
 * Delay another maintenance attempt after an archive operation fails.
 * Type: integer. Units: seconds before retry.
 * Scope: Admin log archive scheduler after failure.
 * Consumers: next-run state calculation.
 * Rationale: avoid tight failure loops while preserving eventual retry.
 */
const ADMIN_LOG_ARCHIVE_FAILURE_RETRY_SECONDS = 3600;

/**
 * Bound rows read into one verified archive-building batch.
 * Type: integer. Units: rows per query batch.
 * Scope: one Admin log archive run.
 * Consumers: archive row batch reader and archive stream loop.
 * Rationale: cap memory use while streaming larger archives in successive batches.
 */
const ADMIN_LOG_ARCHIVE_ROW_BATCH_SIZE = 200;

/**
 * Bound eligible database rows deleted after archive verification.
 * Type: integer. Units: rows per delete batch.
 * Scope: one Admin log archive maintenance slice.
 * Consumers: verified retention deletion loop.
 * Rationale: keep each destructive database operation bounded and resumable.
 */
const ADMIN_LOG_ARCHIVE_DELETE_BATCH_SIZE = 2000;

/**
 * Bound Admin log archive history returned in one page.
 * Type: integer. Units: archive records per page.
 * Scope: Admin archive history listing.
 * Consumers: history page default.
 * Rationale: keep each history response finite while allowing pagination.
 */
const ADMIN_LOG_ARCHIVE_LIST_PAGE_SIZE = 50;

/**
 * Bound the number of dates retained for the archive browser.
 * Type: int. Units: indexed days. Scope: the cached Admin archive browser.
 * Consumers: last-pass archive listing and newly published day receipts.
 * Rationale: let Admin browse approximately a year of recent history without scanning large directories.
 */
const ADMIN_LOG_ARCHIVE_INDEX_DAYS = 366;

/**
 * Identify the durable Admin archive catalog schema.
 * Type: string. Units: schema version identifier. Scope: archive catalog state.
 * Consumers: catalog validation and persisted date index.
 * Rationale: refuse stale or malformed discovery state after schema changes.
 */
const ADMIN_LOG_ARCHIVE_CATALOG_FORMAT = 'php-gallery-admin-log-catalog-v1';

/**
 * Revalidate a completed Admin archive catalog periodically.
 * Type: int. Units: seconds. Scope: completed archive catalog freshness.
 * Consumers: read-only catalog refresh.
 * Rationale: reconcile out-of-band additions and removals without scanning each read.
 */
const ADMIN_LOG_ARCHIVE_CATALOG_REVALIDATE_SECONDS = 86400;

/**
 * Bound synchronous catalog work on one Admin read request.
 * Type: float. Units: seconds. Scope: explicit catalog refresh request.
 * Consumers: read-only discovery continuation.
 * Rationale: let polling make resumable progress without delaying the page.
 */
const ADMIN_LOG_ARCHIVE_CATALOG_REFRESH_SLICE_SECONDS = 0.25;

/**
 * Name the exclusive lock file used by archive maintenance.
 * Type: string. Units: filename within the service state directory.
 * Scope: one installation's Admin log archive worker.
 * Consumers: maintenance lock path construction.
 * Rationale: serialize archive state and deletion across concurrent requests.
 */
const ADMIN_LOG_ARCHIVE_LOCK_FILE = 'admin-log-archive-maintenance.lock';

/**
 * Name the durable scheduler state file for archive maintenance.
 * Type: string. Units: filename within the service state directory.
 * Scope: one installation's Admin log archive scheduler.
 * Consumers: persisted retry/next-run state path construction.
 * Rationale: retain scheduling progress across PHP requests.
 */
const ADMIN_LOG_ARCHIVE_STATE_FILE = 'admin-log-archive-maintenance-state.json';

/**
 * Bound the bytes of durable archive scheduler metadata.
 * Type: int. Units: bytes. Scope: one maintenance checkpoint and scratch.
 * Consumers: Admin status, scheduler and recovery.
 * Rationale: hold bounded job/cursor evidence without admitting unbounded control data.
 */
const ADMIN_LOG_ARCHIVE_STATE_BYTES = 262144;

/**
 * Identify the archive manifest format written by this service.
 * Type: string. Units: manifest schema identifier.
 * Scope: persisted Admin log archive manifests.
 * Consumers: archive writer and manifest reader validation.
 * Rationale: reject unsupported archive metadata before serving or deleting data.
 */
const ADMIN_LOG_ARCHIVE_SCHEMA = 'php-gallery-admin-log-archive-v1';

/**
 * Return the supported Admin log live-retention choices.
 *
 * Zero means that automatic archive maintenance is disabled and all logs remain live.
 *
 * @return array<int,int> Retention choices in their Admin UI order.
 */
function admin_log_archive_retention_options(): array
{
    return ADMIN_LOG_ARCHIVE_RETENTION_OPTIONS;
}

/**
 * Normalize the Admin log live-retention selection to a supported value.
 *
 * @param int $days Requested retention days.
 * @return int Supported retention days, or zero for Forever.
 */
function admin_log_archive_normalize_retention_days(int $days): int
{
    return in_array($days, ADMIN_LOG_ARCHIVE_RETENTION_OPTIONS, true)
        ? $days
        : ADMIN_LOG_ARCHIVE_DEFAULT_RETENTION_DAYS;
}

/**
 * Return the configured Admin log live-retention window.
 *
 * @return int Retention days, or zero when archival is disabled.
 */
function admin_log_archive_retention_days(): int
{
    return admin_log_archive_normalize_retention_days((int) app_setting(
        'admin_log_retention_days',
        (string) ADMIN_LOG_ARCHIVE_DEFAULT_RETENTION_DAYS,
    ));
}

/**
 * Persist the Admin log live-retention choice and make the next archive check due.
 *
 * @param int $days Requested retention days.
 * @return int Persisted supported value.
 */
function admin_log_archive_set_retention_days(int $days): int
{
    $result = admin_log_archive_save_policy($days, null, false, null, null);
    if (!$result['ok']) {
        throw new RuntimeException('Admin log archive policy is busy.');
    }
    return (int) $result['retention_days'];
}

/**
 * Return the persistent archive root directory.
 *
 * The directory is application data rather than cache because archived logs are
 * intentionally permanent until an administrator explicitly deletes a ZIP.
 *
 * @return string Absolute filesystem path.
 */
function admin_log_archive_root_dir(): string
{
    return (
        dirname(__DIR__, 2)
            . DIRECTORY_SEPARATOR
            . 'data'
            . DIRECTORY_SEPARATOR
            . 'admin-log-archives'
    );
}

/**
 * Ensure the archive root exists and carries an Apache deny rule as defense in depth.
 *
 * @return string Absolute archive root path.
 */
function admin_log_archive_ensure_root_dir(): string
{
    $root = admin_log_archive_root_dir();
    if (is_link(dirname($root)) || is_link($root)) {
        throw new RuntimeException('Admin log archive storage path is redirected.');
    }
    if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
        throw new RuntimeException(
            'Unable to create the Admin log archive directory.',
        );
    }

    $denyPath = $root . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($denyPath)) {
        $denyPolicy =
            "# Project: PHP Gallery\n# File: data/admin-log-archives/.htaccess\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
        @file_put_contents($denyPath, $denyPolicy, LOCK_EX);
    }
    return $root;
}

/**
 * Return the cache directory used for the tiny maintenance counter and lock files.
 *
 * @return string Absolute cache directory path.
 */
function admin_log_archive_cache_dir(): string
{
    $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'cache';
    if (
        !is_dir($directory)
        && !@mkdir($directory, 0775, true)
        && !is_dir($directory)
    ) {
        throw new RuntimeException(
            'Unable to create the Admin log archive maintenance cache directory.',
        );
    }
    return $directory;
}

/**
 * Return the archive-maintenance state file path.
 *
 * @return string Absolute filesystem path.
 */
function admin_log_archive_state_path(): string
{
    return (
        admin_log_archive_cache_dir()
            . DIRECTORY_SEPARATOR
            . ADMIN_LOG_ARCHIVE_STATE_FILE
    );
}

/**
 * Return the current lightweight archive-maintenance state.
 *
 * @return array<string, mixed> Decoded archive state fields, or an empty array
 *     when the state cannot be read or decoded.
 */
function admin_log_archive_state(): array
{
    try {
        $path = admin_log_archive_state_path();
    } catch (Throwable) {
        return [];
    }
    if (!is_file($path)) {
        return [];
    }

    $json = @file_get_contents($path, false, null, 0, ADMIN_LOG_ARCHIVE_STATE_BYTES + 1);
    if (!is_string($json) || strlen($json) > ADMIN_LOG_ARCHIVE_STATE_BYTES || trim($json) === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Atomically persist the tiny archive-maintenance state file.
 *
 * @param array<string, mixed> $state Archive state fields to persist.
 * @return void Atomically writes the supplied state to disk.
 */
function admin_log_archive_write_state(array $state): void
{
    $path = admin_log_archive_state_path();
    $temporary = $path . '.tmp';
    $lockPath = $path . '.lock';
    if (is_link($path) || is_link($temporary) || is_link($lockPath)) {
        throw new RuntimeException('Archive maintenance state path is redirected.');
    }
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException(
            'Unable to open the Admin log archive maintenance state lock.',
        );
    }

    try {
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Archive maintenance state is busy.');
        }
        $json = json_encode(
            $state,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($json === false || strlen($json) + 1 > ADMIN_LOG_ARCHIVE_STATE_BYTES
            || @file_put_contents($temporary, $json . "\n") !== strlen($json) + 1) {
            throw new RuntimeException(
                'Unable to write the Admin log archive maintenance state.',
            );
        }
        if (!@rename($temporary, $path)) {
            throw new RuntimeException(
                'Unable to finalize the Admin log archive maintenance state.',
            );
        }
    } finally {
        fclose($lock);
    }
}

/**
 * Return whether one archive date uses the canonical YYYY-MM-DD form.
 *
 * @param string $date Date value.
 * @return bool True for a valid canonical calendar date.
 */
function admin_log_archive_valid_date(string $date): bool
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
        return false;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return (
        $parsed instanceof DateTimeImmutable
            && $parsed->format('Y-m-d') === $date
    );
}

/**
 * Return the canonical immutable ZIP filename for one archive day.
 *
 * @param string $date Canonical archive date.
 * @return string Filename only.
 */
function admin_log_archive_file_name(string $date): string
{
    if (!admin_log_archive_valid_date($date)) {
        throw new RuntimeException('Invalid Admin log archive date.');
    }
    return 'admin-logs-' . $date . '.zip';
}

/**
 * Return the canonical archive ZIP path for one day.
 *
 * @param string $date Canonical archive date.
 * @param bool $ensureDirectory Whether to create the year/month directory.
 * @return string Absolute filesystem path.
 */
function admin_log_archive_path(
    string $date,
    bool $ensureDirectory = false,
): string {
    if (!admin_log_archive_valid_date($date)) {
        throw new RuntimeException('Invalid Admin log archive date.');
    }
    $root = $ensureDirectory
        ? admin_log_archive_ensure_root_dir()
        : admin_log_archive_root_dir();
    $directory =
        $root
        . DIRECTORY_SEPARATOR
        . substr($date, 0, 4)
        . DIRECTORY_SEPARATOR
        . substr($date, 5, 2);
    if (is_link($root) || is_link(dirname($root))
        || is_link(dirname($directory)) || is_link($directory)
    ) {
        throw new RuntimeException('Admin log archive date path is redirected.');
    }
    if (
        $ensureDirectory
        && !is_dir($directory)
        && !@mkdir($directory, 0775, true)
        && !is_dir($directory)
    ) {
        throw new RuntimeException(
            'Unable to create the Admin log archive month directory.',
        );
    }
    return $directory
        . DIRECTORY_SEPARATOR
        . admin_log_archive_file_name($date);
}

/**
 * Return the start and end timestamps for one local calendar day.
 *
 * @param string $date Canonical archive date.
 * @return array{start:string,end:string} Local-time SQL timestamps for the
 *     inclusive start and exclusive next-midnight end; invalid dates throw.
 */
function admin_log_archive_day_bounds(string $date): array
{
    if (!admin_log_archive_valid_date($date)) {
        throw new RuntimeException('Invalid Admin log archive date.');
    }
    $start = new DateTimeImmutable($date . ' 00:00:00');
    return [
        'start' => $start->format('Y-m-d H:i:s'),
        'end' => $start->modify('+1 day')->format('Y-m-d H:i:s'),
    ];
}

/**
 * Return the midnight boundary before which complete days are archive-eligible.
 *
 * A rolling N-day live window is honored without creating partial-day archives:
 * the cutoff is rounded down to local midnight, so the database may retain up to
 * almost one additional day while every ZIP remains one complete immutable day.
 *
 * @param int $retentionDays Retention days.
 * @param ?int $now Optional epoch used by tests and deterministic callers.
 * @return string SQL timestamp boundary, or an empty string when disabled.
 */
function admin_log_archive_eligible_before(
    int $retentionDays,
    ?int $now = null,
): string {
    $days = admin_log_archive_normalize_retention_days($retentionDays);
    if ($days === 0) {
        return '';
    }
    $reference = $now === null
        ? new DateTimeImmutable('now')
        : (new DateTimeImmutable('@' . $now))->setTimezone(
            new \DateTimeZone(date_default_timezone_get()),
        );
    return $reference
        ->modify('-' . $days . ' days')
        ->setTime(0, 0, 0)
        ->format('Y-m-d H:i:s');
}

/**
 * Return the oldest completed day currently eligible for archival.
 *
 * @param string $eligibleBefore Exclusive upper boundary for eligible rows.
 * @return ?string Canonical date or null when there is no backlog.
 */
function admin_log_archive_oldest_eligible_date(string $eligibleBefore): ?string
{
    if ($eligibleBefore === '' || !admin_log_schema_ready()) {
        return null;
    }
    $value =
        admin_log_archive_model_oldest_eligible_created_at($eligibleBefore);
    if ($value === null) {
        return null;
    }
    $date = substr($value, 0, 10);
    return admin_log_archive_valid_date($date) ? $date : null;
}

/**
 * Capture stable scalar metadata for one archive day before streaming starts.
 *
 * @param string $date Canonical archive date.
 * @return array<string,mixed> Snapshot metadata.
 */
function admin_log_archive_day_snapshot(string $date): array
{
    $bounds = admin_log_archive_day_bounds($date);
    $row = admin_log_archive_model_day_snapshot(
        $bounds['start'],
        $bounds['end'],
    );
    return [
        'date' => $date,
        'period_start' => $bounds['start'],
        'period_end' => $bounds['end'],
        'row_count' => max(0, (int) ($row['row_count'] ?? 0)),
        'first_log_id' => max(0, (int) ($row['first_log_id'] ?? 0)),
        'last_log_id' => max(0, (int) ($row['last_log_id'] ?? 0)),
        'first_created_at' => (string) ($row['first_created_at'] ?? ''),
        'last_created_at' => (string) ($row['last_created_at'] ?? ''),
    ];
}

/**
 * Return one bounded keyset page for a captured archive day.
 *
 * @param array<string,mixed> $snapshot Captured day metadata.
 * @param int $afterId Last exported log id.
 * @param int $limit Maximum rows held in memory.
 * @return array<int,array<string,mixed>> Database rows.
 */
function admin_log_archive_row_batch(
    array $snapshot,
    int $afterId,
    int $limit = ADMIN_LOG_ARCHIVE_ROW_BATCH_SIZE,
): array {
    return admin_log_archive_model_row_batch($snapshot, $afterId, $limit);
}

/**
 * Escape one value for the static archive HTML report.
 *
 * @param scalar|\Stringable|array<array-key,mixed>|null $value Value converted with PHP string casting before escaping.
 * @return string HTML-safe text.
 */
function admin_log_archive_html_escape(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8',
    );
}

/**
 * Write the static Admin log archive HTML header.
 *
 * @param resource $handle Writable HTML stream resource.
 * @param array<string, mixed> $snapshot Archive date and row-count metadata.
 * @return void Writes the static HTML document header to the stream.
 */
function admin_log_archive_write_html_header(
    mixed $handle,
    array $snapshot,
): void
{
    $date = admin_log_archive_html_escape((string) ($snapshot['date'] ?? ''));
    $rowCount = admin_log_archive_html_escape(
        (string) ($snapshot['row_count'] ?? 0),
    );
    $language = function_exists(__NAMESPACE__ . '\\translation_active_language')
        ? translation_active_language()
        : 'en';
    $title = t(
        'admin.logs.archive.html.title',
        'PHP Gallery Admin Logs {date}',
        ['date' => (string) ($snapshot['date'] ?? '')],
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '<!doctype html><html lang="'
            . admin_log_archive_html_escape($language)
            . '"><head><meta charset="utf-8">',
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '<meta name="viewport" content="width=device-width,initial-scale=1">',
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '<title>' . admin_log_archive_html_escape($title) . '</title>',
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '<style>body{font-family:system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;margin:0;background:#f4f5f7;color:#17191c}main{max-width:1400px;margin:0 auto;padding:24px}header{margin-bottom:24px}.meta{color:#5b616b}.log{background:#fff;border:1px solid #d9dde3;border-radius:10px;padding:16px;margin:0 0 14px}.log h2{font-size:1rem;margin:0 0 10px;overflow-wrap:anywhere}.fields{display:grid;grid-template-columns:minmax(150px,220px) minmax(0,1fr);gap:6px 14px;margin:0}.fields dt{font-weight:700}.fields dd{margin:0;overflow-wrap:anywhere}.message,.context{white-space:pre-wrap;overflow-wrap:anywhere;background:#f7f8fa;border:1px solid #e2e5e9;border-radius:7px;padding:10px}.context{overflow:auto}code{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}@media(max-width:700px){main{padding:12px}.fields{grid-template-columns:1fr}.fields dd{margin-bottom:8px}}</style>',
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '</head><body><main><header><h1>'
            . admin_log_archive_html_escape(t(
                'admin.logs.archive.html.heading',
                'PHP Gallery Admin Logs: {date}',
                ['date' => (string) ($snapshot['date'] ?? '')],
            ))
            . '</h1>',
    );
    admin_log_archive_write_bounded_fragment(
        $handle,
        '<p class="meta">'
            . admin_log_archive_html_escape(t(
                'admin.logs.archive.html.description',
                'Static archive. {count} log entries. Everything is expanded and requires no JavaScript or server-side code.',
                ['count' => (string) ($snapshot['row_count'] ?? 0)],
            ))
            . '</p></header>',
    );
}

/**
 * Write one fully expanded log entry to the static HTML archive.
 *
 * @param resource $handle Writable HTML stream resource.
 * @param array<string, mixed> $entry Normalized log entry fields, including
 *     context data.
 * @param int $index One-based archive row index.
 * @return void Writes the expanded log entry to the stream.
 */
function admin_log_archive_write_html_entry(
    mixed $handle,
    array $entry,
    int $index,
): void {
    $eventKey = admin_log_archive_html_escape(
        (string) ($entry['event_key'] ?? ''),
    );
    $message = admin_log_archive_html_escape(
        (string) ($entry['message'] ?? ''),
    );
    $context = $entry['context'] ?? [];
    $contextJson = is_array($context)
        ? json_encode(
            $context,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        )
        : '';
    if ($contextJson === false) {
        $contextJson = (string) ($entry['context_json'] ?? '');
    }

    admin_log_archive_write_bounded_fragment(
        $handle,
        '<article class="log"><h2>#'
            . $index
            . ' <code>'
            . $eventKey
            . '</code></h2><dl class="fields">',
    );
    $fields = [
        t('admin.logs.archive.html.log_id', 'Log ID') => $entry['id'] ?? '',
        t('admin.logs.archive.html.created_at', 'Created at') =>
            $entry['created_at'] ?? '',
        t('admin.logs.archive.html.status', 'Status') => $entry['status'] ?? '',
        t('admin.logs.archive.html.status_label', 'Status label') =>
            $entry['status_label'] ?? '',
        t('admin.logs.archive.html.status_updated_at', 'Status updated at') =>
            $entry['status_updated_at'] ?? '',
        t('admin.logs.archive.html.level', 'Level') => $entry['level'] ?? '',
        t('admin.logs.archive.html.severity', 'Severity') =>
            $entry['severity'] ?? '',
        t('admin.logs.archive.html.category', 'Category') =>
            $entry['category'] ?? '',
        t('admin.logs.archive.html.user_id', 'User ID') =>
            $entry['user_id'] ?? '',
        t('admin.logs.archive.html.username', 'Username') =>
            $entry['username'] ?? '',
        t('admin.logs.archive.html.subject_type', 'Subject type') =>
            $entry['subject_type'] ?? '',
        t('admin.logs.archive.html.subject_id', 'Subject ID') =>
            $entry['subject_id'] ?? '',
        t('admin.logs.archive.html.request_id', 'Request ID') =>
            $entry['request_id'] ?? '',
        t('admin.logs.archive.html.route', 'Route') =>
            $entry['route_name'] ?? '',
        t('admin.logs.archive.html.http_method', 'HTTP method') =>
            $entry['http_method'] ?? '',
        'AJAX' => !empty($entry['is_ajax'])
            ? t('admin.logs.archive.html.yes', 'yes')
            : t('admin.logs.archive.html.no', 'no'),
        t('admin.logs.archive.html.fingerprint', 'Fingerprint') =>
            $entry['fingerprint'] ?? '',
        t('admin.logs.archive.html.resolved_at', 'Resolved at') =>
            $entry['resolved_at'] ?? '',
        t('admin.logs.archive.html.resolution_note', 'Resolution note') =>
            $entry['resolution_note'] ?? '',
    ];
    foreach ($fields as $label => $value) {
        admin_log_archive_write_bounded_fragment(
            $handle,
            '<dt>'
                . admin_log_archive_html_escape($label)
                . '</dt><dd>'
                . admin_log_archive_html_escape($value)
                . '</dd>',
        );
    }
    admin_log_archive_write_bounded_fragment(
        $handle,
        '</dl><h3>'
            . admin_log_archive_html_escape(t(
                'admin.logs.archive.html.message',
                'Message',
            ))
            . '</h3><div class="message">'
            . $message
            . '</div><h3>'
            . admin_log_archive_html_escape(t(
                'admin.logs.archive.html.context',
                'Context',
            ))
            . '</h3><pre class="context">'
            . admin_log_archive_html_escape($contextJson)
            . '</pre></article>',
    );
}

/**
 * Write one complete day to temporary JSON and HTML files using bounded row batches.
 *
 * @param array<string,mixed> $snapshot Captured day metadata.
 * @param string $jsonPath Temporary JSON path.
 * @param string $htmlPath Temporary HTML path.
 * @return int Number of rows written.
 */
function admin_log_archive_write_day_files(
    array $snapshot,
    string $jsonPath,
    string $htmlPath,
): int {
    $jsonHandle = @fopen($jsonPath, 'wb');
    $htmlHandle = @fopen($htmlPath, 'wb');
    if ($jsonHandle === false || $htmlHandle === false) {
        if (is_resource($jsonHandle)) {
            fclose($jsonHandle);
        }
        if (is_resource($htmlHandle)) {
            fclose($htmlHandle);
        }
        throw new RuntimeException(
            'Unable to open temporary Admin log archive files.',
        );
    }

    $written = 0;
    try {
        $metadata = [
            'schema' => ADMIN_LOG_ARCHIVE_SCHEMA,
            'date' => (string) ($snapshot['date'] ?? ''),
            'period_start' => (string) ($snapshot['period_start'] ?? ''),
            'period_end' => (string) ($snapshot['period_end'] ?? ''),
            'created_at' => now_sql(),
            'row_count' => max(0, (int) ($snapshot['row_count'] ?? 0)),
            'first_log_id' => max(0, (int) ($snapshot['first_log_id'] ?? 0)),
            'last_log_id' => max(0, (int) ($snapshot['last_log_id'] ?? 0)),
            'columns' => admin_log_export_columns(),
        ];
        $metadataJson = json_encode(
            $metadata,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($metadataJson === false) {
            throw new RuntimeException(
                'Unable to encode Admin log archive metadata.',
            );
        }
        admin_log_archive_write_bounded_fragment(
            $jsonHandle,
            "{\n  \"archive\": " . $metadataJson . ",\n  \"logs\": [",
        );
        admin_log_archive_write_html_header($htmlHandle, $snapshot);

        $afterId = 0;
        $firstJsonRow = true;
        while (true) {
            $batch = admin_log_archive_row_batch(
                $snapshot,
                $afterId,
                ADMIN_LOG_ARCHIVE_ROW_BATCH_SIZE,
            );
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $normalized = admin_log_export_normalize_entry($row);
                $encoded = json_encode(
                    $normalized,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                if ($encoded === false) {
                    throw new RuntimeException(
                        'Unable to encode Admin log archive row: '
                            . json_last_error_msg(),
                    );
                }
                admin_log_archive_write_bounded_fragment(
                    $jsonHandle,
                    ($firstJsonRow ? "\n" : ",\n") . '    ' . $encoded,
                );
                $firstJsonRow = false;
                $written++;
                admin_log_archive_write_html_entry(
                    $htmlHandle,
                    $normalized,
                    $written,
                );
                $afterId = max($afterId, (int) ($row['id'] ?? 0));
            }
            if (count($batch) < ADMIN_LOG_ARCHIVE_ROW_BATCH_SIZE) {
                break;
            }
        }

        admin_log_archive_write_bounded_fragment($jsonHandle, ($firstJsonRow ? '' : "\n") . "  ]\n}\n");
        admin_log_archive_write_bounded_fragment($htmlHandle, '</main></body></html>');
    } finally {
        fclose($jsonHandle);
        fclose($htmlHandle);
    }

    if ($written !== (int) ($snapshot['row_count'] ?? 0)) {
        throw new RuntimeException(
            'Admin log archive row count changed during export. No database rows were deleted.',
        );
    }
    return $written;
}

/**
 * Return the application version string stored in archive manifests.
 *
 * @return string Version label.
 */
function admin_log_archive_application_version(): string
{
    $constant = 'Gallery\\Core\\CMS_VERSION';
    return defined($constant) ? (string) constant($constant) : 'unknown';
}

/**
 * Build the self-describing manifest for one completed day archive.
 *
 * @param array<string,mixed> $snapshot Captured day metadata.
 * @param string $jsonPath Generated JSON file.
 * @param string $htmlPath Generated HTML file.
 * @return array<string,mixed> Manifest data.
 */
function admin_log_archive_manifest(
    array $snapshot,
    string $jsonPath,
    string $htmlPath,
): array {
    return [
        'schema' => ADMIN_LOG_ARCHIVE_SCHEMA,
        'archive_version' => 1,
        'application_version' => admin_log_archive_application_version(),
        'date' => (string) ($snapshot['date'] ?? ''),
        'period_start' => (string) ($snapshot['period_start'] ?? ''),
        'period_end' => (string) ($snapshot['period_end'] ?? ''),
        'created_at' => now_sql(),
        'row_count' => max(0, (int) ($snapshot['row_count'] ?? 0)),
        'first_log_id' => max(0, (int) ($snapshot['first_log_id'] ?? 0)),
        'last_log_id' => max(0, (int) ($snapshot['last_log_id'] ?? 0)),
        'first_created_at' => (string) ($snapshot['first_created_at'] ?? ''),
        'last_created_at' => (string) ($snapshot['last_created_at'] ?? ''),
        'json_file' =>
            'admin-logs-' . (string) ($snapshot['date'] ?? '') . '.json',
        'html_file' =>
            'admin-logs-' . (string) ($snapshot['date'] ?? '') . '.html',
        'json_bytes' => is_file($jsonPath)
            ? max(0, (int) filesize($jsonPath))
            : 0,
        'html_bytes' => is_file($htmlPath)
            ? max(0, (int) filesize($htmlPath))
            : 0,
        'json_sha256' => is_file($jsonPath)
            ? hash_file('sha256', $jsonPath)
            : '',
        'html_sha256' => is_file($htmlPath)
            ? hash_file('sha256', $htmlPath)
            : '',
    ];
}

/**
 * Create and finalize one immutable daily Admin log ZIP archive.
 *
 * @param array<string,mixed> $snapshot Captured day metadata.
 * @return array<string,mixed> Created archive metadata.
 */
function admin_log_archive_create_day_zip(array $snapshot): array
{
    if ((int) ($snapshot['row_count'] ?? 0) > ADMIN_LOG_ARCHIVE_SINGLE_FILE_ROWS) {
        throw new RuntimeException('Archive day requires resumable processing.');
    }
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(
            'ZipArchive is not available. Admin logs cannot be archived safely.',
        );
    }
    $date = (string) ($snapshot['date'] ?? '');
    $finalPath = admin_log_archive_path($date, true);
    if (is_file($finalPath)) {
        throw new RuntimeException(
            'The Admin log archive already exists and must be reconciled instead of overwritten.',
        );
    }

    admin_log_archive_admission_begin($snapshot);
    $directory = admin_log_archive_prepare_single_file_workspace();
    $jsonPath = $directory . '/records.json';
    $htmlPath = $directory . '/report.html';
    $zipPath = $directory . '/archive.zip';

    $zip = null;
    try {
        $written = admin_log_archive_write_day_files(
            $snapshot,
            $jsonPath,
            $htmlPath,
        );
        $manifest = admin_log_archive_manifest($snapshot, $jsonPath, $htmlPath);
        if ($written !== (int) ($manifest['row_count'] ?? -1)) {
            throw new RuntimeException(
                'Admin log archive manifest row count does not match the exported data.',
            );
        }
        $manifestJson = json_encode(
            $manifest,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($manifestJson === false) {
            throw new RuntimeException(
                'Unable to encode the Admin log archive manifest.',
            );
        }

        $zip = new ZipArchive();
        if (
            $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)
            !== true
        ) {
            throw new RuntimeException(
                'Unable to create the Admin log daily ZIP archive.',
            );
        }
        $jsonName = (string) $manifest['json_file'];
        $htmlName = (string) $manifest['html_file'];
        if (
            !$zip->addFile($jsonPath, $jsonName)
            || !$zip->addFile($htmlPath, $htmlName)
            || !$zip->addFromString('manifest.json', $manifestJson . "\n")
        ) {
            throw new RuntimeException(
                'Unable to add files to the Admin log daily ZIP archive.',
            );
        }
        if (!@$zip->close()) {
            throw new RuntimeException(
                'Unable to finalize the Admin log daily ZIP archive.',
            );
        }
        $zip = null;

        $verification = admin_log_archive_verify_file($zipPath, $date);
        if (empty($verification['ok'])) {
            throw new RuntimeException(
                'Admin log archive verification failed: '
                    . (string) ($verification['error'] ?? 'unknown error'),
            );
        }
        if (!@rename($zipPath, $finalPath)) {
            throw new RuntimeException(
                'Unable to atomically publish the verified Admin log archive.',
            );
        }
        $zipPath = '';
        admin_log_archive_admission_complete();

        return [
            'date' => $date,
            'path' => $finalPath,
            'file_name' => basename($finalPath),
            'row_count' => (int) $manifest['row_count'],
            'zip_bytes' => max(0, (int) filesize($finalPath)),
            'manifest' => $manifest,
        ];
    } finally {
        if ($zip instanceof ZipArchive) {
            @$zip->close();
        }
        foreach ([$jsonPath, $htmlPath, $zipPath] as $temporary) {
            if (
                is_string($temporary)
                && $temporary !== ''
                && is_file($temporary)
            ) {
                @unlink($temporary);
            }
        }
    }
}

/**
 * Read only the small manifest member from one archive ZIP.
 *
 * @param string $path Archive path.
 * @return array<string,mixed> Manifest data or an empty array.
 */
function admin_log_archive_read_manifest(string $path): array
{
    if (!class_exists(ZipArchive::class) || !is_file($path)) {
        return [];
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return [];
    }
    try {
        $member = $zip->statName('manifest.json');
        if (!is_array($member)
            || (int) $member['size'] > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_MANIFEST_BYTES) {
            return [];
        }
        $json = $zip->getFromName('manifest.json');
        if (!is_string($json) || $json === '') {
            return [];
        }
        $manifest = json_decode($json, true);
        return is_array($manifest) ? $manifest : [];
    } finally {
        $zip->close();
    }
}

/**
 * Hash one ZIP member without loading the member into PHP memory.
 *
 * @param ZipArchive $zip Open ZIP archive.
 * @param string $entryName Member name.
 * @return string SHA-256 hash or an empty string on failure.
 */
function admin_log_archive_zip_entry_sha256(
    ZipArchive $zip,
    string $entryName,
): string {
    $stream = $zip->getStream($entryName);
    if (!is_resource($stream)) {
        return '';
    }
    $context = hash_init('sha256');
    hash_update_stream($context, $stream);
    fclose($stream);
    return hash_final($context);
}

/**
 * Fully verify one archive ZIP before database cleanup relies on it.
 *
 * @param string $path Archive path.
 * @param string $expectedDate Optional expected archive date.
 * @return array<string,mixed> Verification result and manifest.
 */
function admin_log_archive_verify_file(
    string $path,
    string $expectedDate = '',
): array {
    if (!class_exists(ZipArchive::class)) {
        return [
            'ok' => false,
            'error' => 'ZipArchive is unavailable.',
            'manifest' => [],
        ];
    }
    if (!is_file($path)) {
        return [
            'ok' => false,
            'error' => 'Archive file does not exist.',
            'manifest' => [],
        ];
    }

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return [
            'ok' => false,
            'error' => 'Archive file cannot be opened.',
            'manifest' => [],
        ];
    }
    try {
        $manifestStat = $zip->statName('manifest.json');
        if (!is_array($manifestStat)
            || (int) ($manifestStat['size'] ?? PHP_INT_MAX)
                > ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES
        ) {
            return [
                'ok' => false,
                'error' => 'Archive manifest exceeds its bounded size.',
                'manifest' => [],
            ];
        }
        $manifestJson = $zip->getFromName('manifest.json');
        $manifest = is_string($manifestJson)
            ? json_decode($manifestJson, true)
            : null;
        if (!is_array($manifest)) {
            return [
                'ok' => false,
                'error' => 'manifest.json is missing or invalid.',
                'manifest' => [],
            ];
        }
        $date = (string) ($manifest['date'] ?? '');
        if (
            !admin_log_archive_valid_date($date)
            || (
                $expectedDate !== ''
                && $date !== $expectedDate
            )
        ) {
            return [
                'ok' => false,
                'error' => 'Archive date does not match the expected day.',
                'manifest' => $manifest,
            ];
        }
        if ((string) ($manifest['schema'] ?? '') !== ADMIN_LOG_ARCHIVE_SCHEMA) {
            return [
                'ok' => false,
                'error' => 'Archive schema is unsupported.',
                'manifest' => $manifest,
            ];
        }
        $jsonName = (string) ($manifest['json_file'] ?? '');
        $htmlName = (string) ($manifest['html_file'] ?? '');
        if (
            $jsonName === ''
            || $htmlName === ''
            || $zip->locateName($jsonName) === false
            || $zip->locateName($htmlName) === false
        ) {
            return [
                'ok' => false,
                'error' => 'Archive JSON or HTML member is missing.',
                'manifest' => $manifest,
            ];
        }
        $jsonStat = $zip->statName($jsonName);
        $htmlStat = $zip->statName($htmlName);
        if (!is_array($jsonStat)
            || !is_array($htmlStat)
            || (int) ($jsonStat['size'] ?? PHP_INT_MAX)
                > ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES
            || (int) ($htmlStat['size'] ?? PHP_INT_MAX)
                > ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES
        ) {
            return [
                'ok' => false,
                'error' => 'Archive JSON or HTML member exceeds its bounded size.',
                'manifest' => $manifest,
            ];
        }
        $jsonExpectedHash = strtolower(
            (string) ($manifest['json_sha256'] ?? ''),
        );
        $htmlExpectedHash = strtolower(
            (string) ($manifest['html_sha256'] ?? ''),
        );
        if (
            !preg_match('/^[a-f0-9]{64}$/', $jsonExpectedHash)
            || !preg_match('/^[a-f0-9]{64}$/', $htmlExpectedHash)
        ) {
            return [
                'ok' => false,
                'error' => 'Archive member checksums are missing or invalid.',
                'manifest' => $manifest,
            ];
        }
        $jsonActualHash = admin_log_archive_zip_entry_sha256($zip, $jsonName);
        $htmlActualHash = admin_log_archive_zip_entry_sha256($zip, $htmlName);
        if (
            !preg_match('/^[a-f0-9]{64}$/', $jsonActualHash)
            || !hash_equals($jsonExpectedHash, $jsonActualHash)
        ) {
            return [
                'ok' => false,
                'error' => 'Archive JSON checksum does not match.',
                'manifest' => $manifest,
            ];
        }
        if (
            !preg_match('/^[a-f0-9]{64}$/', $htmlActualHash)
            || !hash_equals($htmlExpectedHash, $htmlActualHash)
        ) {
            return [
                'ok' => false,
                'error' => 'Archive HTML checksum does not match.',
                'manifest' => $manifest,
            ];
        }
        return ['ok' => true, 'error' => '', 'manifest' => $manifest];
    } finally {
        $zip->close();
    }
}

/**
 * Stream and validate the exact legacy v1 log IDs from a verified ZIP member.
 * @param string $path Canonical daily ZIP path.
 * @param array<string,mixed> $manifest Previously verified outer ZIP manifest.
 * @return array{ok:bool,ids:list<int>,reason:string} Bounded exact ID set or a
 *     stable refusal reason; rows are in strict ascending archive order.
 */
function admin_log_archive_legacy_verified_ids(
    string $path,
    array $manifest,
): array {
    $refusal = ['ok' => false, 'ids' => []];
    $date = (string) ($manifest['date'] ?? '');
    $rowLimit = ADMIN_LOG_ARCHIVE_SINGLE_FILE_ROWS;
    $byteLimit = ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES;
    $expectedRows = (int) ($manifest['row_count'] ?? -1);
    $expectedBytes = (int) ($manifest['json_bytes'] ?? -1);
    $expectedHash = strtolower((string) ($manifest['json_sha256'] ?? ''));
    $jsonName = (string) ($manifest['json_file'] ?? '');
    if (!admin_log_archive_valid_date($date)
        || (int) ($manifest['archive_version'] ?? 0) !== 1
        || (string) ($manifest['schema'] ?? '') !== ADMIN_LOG_ARCHIVE_SCHEMA
        || $expectedRows < 1
        || $expectedRows > $rowLimit
        || $expectedBytes < 1
        || $expectedBytes > $byteLimit
        || preg_match('/^[a-f0-9]{64}$/D', $expectedHash) !== 1
        || $jsonName !== 'admin-logs-' . $date . '.json'
    ) {
        return $refusal + ['reason' => 'legacy_manifest_out_of_bounds'];
    }
    $bounds = admin_log_archive_day_bounds($date);
    if ((string) ($manifest['period_start'] ?? '') !== $bounds['start']
        || (string) ($manifest['period_end'] ?? '') !== $bounds['end']
        || (int) ($manifest['first_log_id'] ?? 0) < 1
        || (int) ($manifest['last_log_id'] ?? 0)
            < (int) ($manifest['first_log_id'] ?? 0)
    ) {
        return $refusal + ['reason' => 'legacy_manifest_identity_invalid'];
    }

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return $refusal + ['reason' => 'legacy_zip_unavailable'];
    }
    $stream = false;
    try {
        $embeddedManifestStat = $zip->statName('manifest.json');
        if (!is_array($embeddedManifestStat)
            || (int) ($embeddedManifestStat['size'] ?? PHP_INT_MAX) > $byteLimit
        ) {
            return $refusal + ['reason' => 'legacy_manifest_out_of_bounds'];
        }
        $embeddedJson = $zip->getFromName('manifest.json');
        $embedded = is_string($embeddedJson)
            ? json_decode($embeddedJson, true)
            : null;
        if (!is_array($embedded)) {
            return $refusal + ['reason' => 'legacy_manifest_invalid'];
        }
        foreach ([
            'schema',
            'archive_version',
            'date',
            'period_start',
            'period_end',
            'row_count',
            'first_log_id',
            'last_log_id',
            'json_file',
            'json_bytes',
            'json_sha256',
        ] as $field) {
            if (($embedded[$field] ?? null) !== ($manifest[$field] ?? null)) {
                return $refusal + ['reason' => 'legacy_manifest_identity_invalid'];
            }
        }
        $member = $zip->statName($jsonName);
        if (!is_array($member)
            || (int) ($member['size'] ?? PHP_INT_MAX) !== $expectedBytes
            || (int) ($member['size'] ?? PHP_INT_MAX) > $byteLimit
        ) {
            return $refusal + ['reason' => 'legacy_json_member_out_of_bounds'];
        }
        $stream = $zip->getStream($jsonName);
        if (!is_resource($stream)) {
            return $refusal + ['reason' => 'legacy_json_member_unavailable'];
        }
        $context = hash_init('sha256');
        $bytes = 0;
        $ids = [];
        $previousId = 0;
        $insideLogs = false;
        $closedLogs = false;
        while (!feof($stream)) {
            $line = fgets($stream, $byteLimit + 1);
            if (!is_string($line)) {
                break;
            }
            $lineBytes = strlen($line);
            $bytes += $lineBytes;
            if ($lineBytes > $byteLimit || $bytes > $byteLimit) {
                return $refusal + ['reason' => 'legacy_json_member_out_of_bounds'];
            }
            hash_update($context, $line);
            $trimmed = trim($line);
            if (!$insideLogs) {
                if (preg_match('/^"logs"\s*:\s*\[\s*$/D', $trimmed) === 1) {
                    $insideLogs = true;
                }
                continue;
            }
            if ($closedLogs || $trimmed === '') {
                continue;
            }
            if ($trimmed === ']') {
                $closedLogs = true;
                continue;
            }
            if (str_ends_with($trimmed, ',')) {
                $trimmed = rtrim(substr($trimmed, 0, -1));
            }
            $row = json_decode($trimmed, true);
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            $createdAt = is_array($row) ? ($row['created_at'] ?? null) : null;
            if (!is_int($id)
                || $id <= $previousId
                || !is_string($createdAt)
                || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $createdAt) !== 1
                || substr($createdAt, 0, 10) !== $date
            ) {
                return $refusal + ['reason' => 'legacy_archive_rows_invalid'];
            }
            $ids[] = $id;
            $previousId = $id;
            if (count($ids) > $rowLimit) {
                return $refusal + ['reason' => 'legacy_archive_rows_out_of_bounds'];
            }
        }
        $actualHash = hash_final($context);
        if (!$insideLogs || !$closedLogs
            || $bytes !== $expectedBytes
            || count($ids) !== $expectedRows
            || $ids === []
            || $ids[0] !== (int) $manifest['first_log_id']
            || $ids[array_key_last($ids)] !== (int) $manifest['last_log_id']
            || !hash_equals($expectedHash, $actualHash)
        ) {
            return $refusal + ['reason' => 'legacy_archive_rows_or_digest_invalid'];
        }
        return ['ok' => true, 'ids' => $ids, 'reason' => ''];
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        $zip->close();
    }
}

/**
 * Delete only exact IDs represented by a verified immutable legacy archive.
 * @param array<string,mixed> $manifest Verified archive manifest.
 * @param ?float $deadline Optional runtime deadline.
 * @return array{deleted_rows:int,remaining_rows:int,complete:bool,remaining_live_rows:bool,safe_reason:string} Bounded exact cleanup receipt.
 */
function admin_log_archive_delete_verified_rows(
    array $manifest,
    ?float $deadline = null,
): array {
    $expectedRows = max(0, (int) ($manifest['row_count'] ?? 0));
    $result = [
        'deleted_rows' => 0,
        'remaining_rows' => $expectedRows,
        'complete' => false,
        'remaining_live_rows' => false,
        'safe_reason' => '',
    ];
    $date = (string) ($manifest['date'] ?? '');
    if (!admin_log_archive_valid_date($date)) {
        $result['safe_reason'] = 'legacy_manifest_identity_invalid';
        return $result;
    }
    $path = admin_log_archive_path($date);
    $verification = admin_log_archive_verify_file($path, $date);
    if (empty($verification['ok'])) {
        $result['safe_reason'] = 'legacy_archive_verification_failed';
        return $result;
    }
    $currentManifest = (array) ($verification['manifest'] ?? []);
    foreach ([
        'json_sha256',
        'json_bytes',
        'json_file',
        'row_count',
        'first_log_id',
        'last_log_id',
        'period_start',
        'period_end',
        'schema',
        'archive_version',
    ] as $field) {
        if (($currentManifest[$field] ?? null) !== ($manifest[$field] ?? null)) {
            $result['safe_reason'] = 'legacy_manifest_changed';
            return $result;
        }
    }
    $idRead = admin_log_archive_legacy_verified_ids($path, $currentManifest);
    if (empty($idRead['ok'])) {
        $result['safe_reason'] = (string) ($idRead['reason'] ?? 'legacy_ids_invalid');
        return $result;
    }
    $ids = (array) ($idRead['ids'] ?? []);
    $periodStart = (string) $currentManifest['period_start'];
    $periodEnd = (string) $currentManifest['period_end'];
    $deleted = 0;
    $remaining = 0;
    $safeReason = '';
    try {
        foreach (array_chunk($ids, ADMIN_LOG_ARCHIVE_DELETE_BATCH_SIZE) as $batch) {
            if ($deadline !== null && microtime(true) >= $deadline - 0.25) {
                break;
            }
            $existing = \Gallery\Models\admin_log_archive_model_existing_legacy_ids($batch);
            $deleteIds = [];
            foreach ($existing as $row) {
                if (substr($row['created_at'], 0, 10) !== $date
                    || $row['created_at'] < $periodStart
                    || $row['created_at'] >= $periodEnd
                ) {
                    $safeReason = 'legacy_archive_row_date_changed';
                    break 2;
                }
                $deleteIds[] = $row['id'];
            }
            if ($deleteIds !== []) {
                $deleted += \Gallery\Models\admin_log_archive_model_delete_verified_ids_batch(
                    $deleteIds,
                    $periodStart,
                    $periodEnd,
                );
            }
        }
        foreach (array_chunk($ids, ADMIN_LOG_ARCHIVE_DELETE_BATCH_SIZE) as $batch) {
            $existing = \Gallery\Models\admin_log_archive_model_existing_legacy_ids($batch);
            foreach ($existing as $row) {
                if (substr($row['created_at'], 0, 10) !== $date
                    || $row['created_at'] < $periodStart
                    || $row['created_at'] >= $periodEnd
                ) {
                    $safeReason = 'legacy_archive_row_date_changed';
                    break 2;
                }
            }
            $remaining += count($existing);
        }
        $complete = $safeReason === '' && $remaining === 0;
        $remainingLiveRows = false;
        if ($complete) {
            $dayRows = \Gallery\Models\admin_log_archive_model_count_day_rows(
                $periodStart,
                $periodEnd,
            );
            $remainingLiveRows = $dayRows > 0;
        }
        $result['deleted_rows'] = $deleted;
        $result['remaining_rows'] = $remaining;
        $result['complete'] = $complete;
        $result['remaining_live_rows'] = $remainingLiveRows;
        $result['safe_reason'] = $safeReason;
        return $result;
    } catch (Throwable) {
        $result['deleted_rows'] = $deleted;
        $result['remaining_rows'] = max($remaining, $expectedRows - $deleted);
        $result['safe_reason'] = 'legacy_cleanup_unavailable';
        return $result;
    }
}

/**
 * Reconcile an already-created daily ZIP after an interrupted prior maintenance call.
 *
 * @param string $date Canonical archive date.
 * @param ?float $deadline Optional runtime deadline.
 * @return array<string,mixed> Reconciliation result.
 */
function admin_log_archive_reconcile_existing(
    string $date,
    ?float $deadline = null,
): array {
    $path = admin_log_archive_path($date);
    $verification = admin_log_archive_verify_file($path, $date);
    if (empty($verification['ok'])) {
        return [
            'archive_created' => false,
            'archive_reused' => true,
            'archive_date' => $date,
            'archived_rows' => 0,
            'deleted_rows' => 0,
            'cleanup_remaining_rows' => 0,
            'cleanup_complete' => false,
            'remaining_live_rows' => false,
            'safe_reason' => 'legacy_archive_verification_failed',
            'archive_path' => $path,
        ];
    }
    $manifest = (array) ($verification['manifest'] ?? []);
    $cleanup = admin_log_archive_delete_verified_rows($manifest, $deadline);
    return [
        'archive_created' => false,
        'archive_reused' => true,
        'archive_date' => $date,
        'archived_rows' => max(0, (int) ($manifest['row_count'] ?? 0)),
        'deleted_rows' => (int) ($cleanup['deleted_rows'] ?? 0),
        'cleanup_remaining_rows' => (int) ($cleanup['remaining_rows'] ?? 0),
        'cleanup_complete' => !empty($cleanup['complete']),
        'remaining_live_rows' => !empty($cleanup['remaining_live_rows']),
        'safe_reason' => (string) ($cleanup['safe_reason'] ?? ''),
        'archive_path' => $path,
    ];
}

/**
 * Acquire the non-blocking cross-request archive-maintenance lock.
 *
 * @return resource|false Open locked stream resource, or false when another
 *     invocation owns the lock.
 */
function admin_log_archive_acquire_lock(): mixed
{
    $path =
        admin_log_archive_cache_dir()
        . DIRECTORY_SEPARATOR
        . ADMIN_LOG_ARCHIVE_LOCK_FILE;
    if (is_link($path)) {
        throw new RuntimeException('Admin log archive maintenance lock is redirected.');
    }
    $handle = @fopen($path, 'c+');
    if (!is_resource($handle)) {
        throw new RuntimeException(
            'Unable to open the Admin log archive maintenance lock.',
        );
    }
    clearstatcache(true, $path);
    $current = @lstat($path);
    $opened = fstat($handle);
    if (!is_array($current) || !is_array($opened)
        || ($current['mode'] & 0170000) !== 0100000
        || $current['nlink'] !== 1
        || $opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
        fclose($handle);
        throw new RuntimeException('Admin log archive maintenance lock identity is invalid.');
    }
    if (!@flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return false;
    }
    return $handle;
}

/**
 * Release the cross-request archive-maintenance lock.
 *
 * @param resource|false $handle Lock handle to unlock and close; false or a
 *     non-resource value is ignored.
 * @return void Releases and closes a valid lock resource.
 */
function admin_log_archive_release_lock(mixed $handle): void
{
    if (!is_resource($handle)) {
        return;
    }
    @flock($handle, LOCK_UN);
    fclose($handle);
}

/**
 * Persist the result and next lightweight request-counter deadline.
 *
 * @param array<string, mixed> $result Maintenance outcome fields used to choose
 *     the next retry interval.
 * @param int $retentionDays Current retention days.
 * @return void Persists the result and next run deadline.
 */
function admin_log_archive_schedule_after_result(
    array $result,
    int $retentionDays,
): void {
    $now = time();
    if (empty($result['ok'])) {
        $nextRun = $now + ADMIN_LOG_ARCHIVE_FAILURE_RETRY_SECONDS;
    } elseif (!empty($result['busy']) || !empty($result['has_more'])) {
        $nextRun = $now + ADMIN_LOG_ARCHIVE_BACKLOG_RETRY_SECONDS;
    } else {
        $nextRun = $now + ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS;
    }
    $nextRun = max($nextRun, (int) ($result['next_run_at'] ?? 0));

    $state = admin_log_archive_state();
    $state['retention_days'] = $retentionDays;
    $state['last_attempt_at'] = now_sql();
    if (!empty($result['ok']) && empty($result['busy'])) {
        $state['last_success_at'] = now_sql();
    }
    $state['next_run_at'] = $nextRun;
    $state['last_result'] = $result;
    $archiveResult = is_array($result['archive_continuation'] ?? null)
        ? $result['archive_continuation']
        : (isset($result['worker_state']) ? $result : []);
    $recoveredPublication = false;
    if ($archiveResult !== []
        && !empty($archiveResult['archive_recovered_publication'])) {
        $attempt = is_array($state['segment_attempt'] ?? null)
            ? $state['segment_attempt']
            : [];
        $startedAt = max(0, (int) ($attempt['started_at'] ?? 0));
        $publishedAt = strtotime((string) (
            $archiveResult['published_at'] ?? ''
        ));
        $recoveredPublication = ($attempt['date'] ?? null)
                === ($archiveResult['archive_date'] ?? null)
            && $startedAt > 0
            && $startedAt === (int) (
                $archiveResult['archive_attempt_started_at'] ?? 0
            )
            && is_int($publishedAt)
            && $publishedAt >= $startedAt;
        if ($recoveredPublication) {
            unset($state['segment_attempt']);
        }
    }
    if ($archiveResult !== []) {
        $archive = is_array($state['archive'] ?? null)
            ? $state['archive']
            : [];
        $progress = array_intersect_key($archiveResult, array_flip([
            'archive_date', 'worker_state', 'confirmed_rows', 'verified_rows',
            'total_rows', 'reconciled_rows', 'publication_hash_cursor',
        ]));
        $archive['last_attempt_at'] = now_sql();
        $archive['last_step_at'] = $archive['last_attempt_at'];
        if (!empty($archiveResult['ok']) && empty($archiveResult['busy'])) {
            $archive['last_success_at'] = $archive['last_attempt_at'];
        }
        $archive['phase'] = (string) ($archiveResult['worker_state'] ?? '');
        $archive['date'] = (string) ($archiveResult['archive_date'] ?? '');
        $archive['progress'] = $progress;
        if ($progress !== (array) ($archive['last_progress'] ?? [])) {
            $archive['last_progress_at'] = $archive['last_attempt_at'];
            $archive['last_progress'] = $progress;
            $archive['no_progress_attempts'] = 0;
        } else {
            $archive['no_progress_attempts'] = max(
                0,
                (int) ($archive['no_progress_attempts'] ?? 0),
            ) + 1;
        }
        if (!empty($archiveResult['archive_created'])
            || !empty($archiveResult['published'])
            || $recoveredPublication) {
            $archive['last_published_at'] = (string) (
                $archiveResult['published_at'] ?? $archive['last_attempt_at']
            );
            $archive['last_published_date'] = $archive['date'];
            $archive['last_published_rows'] = max(
                0,
                (int) ($progress['total_rows']
                    ?? $progress['confirmed_rows'] ?? 0),
            );
        }
        if (!empty($archiveResult['busy'])) {
            $archive['retry_reason'] = 'archive_workspace_busy';
        } elseif (empty($archiveResult['ok'])) {
            $archive['retry_reason'] = (string) (
                $archiveResult['reason']
                    ?? $archiveResult['safe_reason']
                    ?? 'archive_step_deferred'
            );
        } else {
            unset($archive['retry_reason']);
        }
        $state['archive'] = $archive;
        $catchUp = is_array($state['archive_catch_up'] ?? null)
            ? $state['archive_catch_up']
            : [
                'started_at' => now_sql(),
                'published_archives' => 0,
                'published_rows' => 0,
                'last_date' => '',
            ];
        if (!empty($archiveResult['archive_created'])
            || $recoveredPublication) {
            $publishedDate = (string) ($archiveResult['archive_date'] ?? '');
            if (admin_log_archive_valid_date($publishedDate)
                && $publishedDate !== ($catchUp['last_date'] ?? '')) {
                $catchUp['published_archives'] = max(
                    0,
                    (int) ($catchUp['published_archives'] ?? 0),
                ) + 1;
                $catchUp['published_rows'] = max(
                    0,
                    (int) ($catchUp['published_rows'] ?? 0),
                ) + max(
                    0,
                    (int) ($archiveResult['total_rows']
                        ?? $archiveResult['confirmed_rows'] ?? 0),
                );
                $catchUp['last_date'] = $publishedDate;
                $catchUp['last_published_at'] = (string) (
                    $archiveResult['published_at'] ?? now_sql()
                );
            }
        }
        $state['archive_catch_up'] = $catchUp;
    } elseif (($result['reason'] ?? '') === 'caught_up') {
        $archive = is_array($state['archive'] ?? null)
            ? $state['archive']
            : [];
        $archive['phase'] = 'caught_up';
        $archive['no_progress_attempts'] = 0;
        unset($archive['retry_reason']);
        $state['archive'] = $archive;
        if (is_array($state['archive_catch_up'] ?? null)) {
            $state['last_archive_catch_up'] = $state['archive_catch_up'] + [
                'completed_at' => now_sql(),
            ];
            unset($state['archive_catch_up']);
        }
    }
    $segmentProgress = $archiveResult !== [] ? $archiveResult : $result;
    if (isset($segmentProgress['reconciled_rows'])
        || isset($segmentProgress['confirmed_rows'])) {
        $state['last_segment_progress'] = array_intersect_key(
            $segmentProgress,
            array_flip([
                'archive_date', 'worker_state', 'confirmed_rows',
                'verified_rows', 'total_rows', 'reconciled_rows',
                'active_work_bytes', 'publication_hash_cursor',
            ]),
        );
    }
    $archivePublished = !empty($archiveResult['archive_created'])
        || ($archiveResult['worker_state'] ?? '') === 'published';
    if ($archivePublished) {
        $dates = (array) ($state['recent_published_dates'] ?? []);
        $date = (string) ($archiveResult['archive_date'] ?? '');
        if (admin_log_archive_valid_date($date)) {
            $dates[] = $date;
            $dates = array_values(array_unique($dates));
            rsort($dates, SORT_STRING);
            $state['recent_published_dates'] = array_slice($dates, 0, ADMIN_LOG_ARCHIVE_INDEX_DAYS);
            $catalog = admin_log_archive_catalog_current($state);
            if ($catalog !== [] && !empty($archiveResult['archive_created'])) {
                // A new publication can change a day the cursor already passed.
                // Keep its links visible while discovery refreshes storage totals.
                $knownDates = array_values(array_unique(array_merge(
                    admin_log_archive_indexed_dates($state),
                    [$date],
                )));
                rsort($knownDates, SORT_STRING);
                $state['catalog'] = array_replace($catalog, [
                    'state' => 'partial',
                    'complete' => false,
                    'cursor' => null,
                    'pending_dates' => [],
                    'prior_date_index' => implode(',', $knownDates),
                    'date_index' => '',
                    'unique_days' => count($knownDates),
                    'archive_count' => null,
                    'observed_zip_bytes' => null,
                    'segment_count' => null,
                    'segment_bytes' => null,
                ]);
            }
            if (!empty($archiveResult['archive_created'])
                && !empty($archiveResult['published_segment_count'])) {
                $recent = (array) ($state['recent_segmented_publications'] ?? []);
                $recent[$date] = [
                    'count' => (int) $archiveResult['published_segment_count'],
                    'bytes' => (int) ($archiveResult['published_zip_bytes'] ?? 0),
                ];
                $state['recent_segmented_publications'] = array_slice($recent, -ADMIN_LOG_ARCHIVE_INDEX_DAYS, null, true);
            }
        }
    }
    admin_log_archive_write_state($state);
    if (empty($result['ok'])
        && function_exists('Gallery\\Core\\admin_log_incident_load')
    ) {
        \Gallery\Core\admin_log_incident_load();
    } elseif (($result['reason'] ?? '') === 'caught_up'
        && function_exists('Gallery\\Core\\admin_log_incident_load_if_present')
    ) {
        \Gallery\Core\admin_log_incident_load_if_present('admin_log.archive_maintenance_failed');
    }
    if (function_exists(__NAMESPACE__ . '\\admin_log_incident_observe') && empty($result['ok'])) {
        $reason = (string) ($result['reason'] ?? '');
        admin_log_incident_observe(
            'admin_log.archive_maintenance_failed',
            $reason === 'orphan_cleanup_blocked' ? $reason : (
                str_contains($reason, 'blocked') ? 'workspace_blocked' : 'worker_error'
            ),
            [],
            'error',
        );
    } elseif (function_exists(__NAMESPACE__ . '\\admin_log_incident_recover')
        && ($result['reason'] ?? '') === 'caught_up'
    ) {
        admin_log_incident_recover('admin_log.archive_maintenance_failed');
    }
}

/**
 * Read an eligible existing verification checkpoint without creating a job.
 *
 * @param int $retentionDays Current live-log retention setting.
 * @return array{date:string,snapshot:array<string,mixed>}|null An existing
 *     verifying/verified checkpoint still within archive retention, or null.
 */
function admin_log_archive_verified_checkpoint(
    int $retentionDays,
): ?array {
    if ($retentionDays <= 0
        || admin_log_archive_retention_mode() !== 'archive') {
        return null;
    }
    $workspace = admin_log_archive_job_workspace();
    if (!is_dir($workspace) || is_link($workspace)
        || realpath($workspace) !== $workspace) {
        return null;
    }
    $checkpoint = admin_log_archive_job_read_state($workspace);
    $snapshot = is_array($checkpoint['snapshot'] ?? null)
        ? $checkpoint['snapshot']
        : [];
    $date = (string) ($checkpoint['date'] ?? '');
    if (!in_array($checkpoint['phase'] ?? '', ['verifying', 'verified'], true)
        || !admin_log_archive_valid_date($date)
        || ($snapshot['date'] ?? '') !== $date
        || admin_log_archive_day_bounds($date)['end']
            > admin_log_archive_eligible_before($retentionDays)) {
        return null;
    }
    return ['date' => $date, 'snapshot' => $snapshot];
}

/**
 * Drain abandoned legacy work in a bounded pass under the archive worker lease.
 * @param float $deadline Absolute microtime deadline for the cleanup opportunity.
 * @param bool $force Whether an explicit Admin opportunity may start a fresh scan.
 * @return array<string,mixed>|null Progress or refusal while cleanup owns the next slice, otherwise null.
 */
function admin_log_archive_drain_orphans(float $deadline, bool $force): ?array
{
    $state = admin_log_archive_state();
    $prior = is_array($state['orphan_cleanup'] ?? null) ? $state['orphan_cleanup'] : [];
    if (!$force && (int) ($prior['next_scan_at'] ?? 0) > time()) {
        return null;
    }
    $rootPath = admin_log_archive_root_dir();
    if (is_link($rootPath) || is_link(dirname($rootPath))) {
        return [
            'ok' => false, 'busy' => false, 'enabled' => true,
            'has_more' => true, 'reason' => 'archive_root_redirected',
        ];
    }
    $root = realpath($rootPath);
    if ($root === false) {
        return null;
    }
    $cleanup = admin_log_archive_orphans_run(
        $root,
        $deadline,
        true,
        is_array($prior['cursor'] ?? null) ? $prior['cursor'] : null,
    );
    $complete = !empty($cleanup['complete']);
    $errors = (int) ($cleanup['errors'] ?? 0);
    $sweepErrors = $errors + (is_array($prior['cursor'] ?? null)
        ? (int) ($prior['sweep_errors'] ?? 0) : 0);
    $removed = (int) ($cleanup['removed'] ?? 0);
    $sweepRemoved = $removed + (is_array($prior['cursor'] ?? null)
        ? (int) ($prior['sweep_removed'] ?? 0) : 0);
    // Recheck the directory from a clean cursor after mutations, including
    // reordering of directory entries that cannot be observed by a read offset.
    $verifyAfterRemoval = $complete && $sweepErrors === 0 && $sweepRemoved > 0;
    $cleanupPhase = (string) ($cleanup['phase'] ?? 'unknown');
    $cleanupSafe = $sweepErrors === 0
        && (in_array($cleanupPhase, ['scan', 'catalog_restart'], true)
            || $verifyAfterRemoval);
    $cleanupCursor = is_array($cleanup['cursor'] ?? null)
        ? $cleanup['cursor']
        : [];
    $cleanupProgress = [
        'phase' => (string) ($cleanup['phase'] ?? 'unknown'),
        'year_index' => max(0, (int) ($cleanupCursor['year_index'] ?? 0)),
        'month_index' => max(0, (int) ($cleanupCursor['month_index'] ?? 0)),
        'entry_index' => max(0, (int) ($cleanupCursor['entry_index'] ?? 0)),
        'removed_files' => (int) ($prior['removed_files'] ?? 0) + $removed,
    ];
    $cleanupLastProgressAt = (string) ($prior['last_progress_at'] ?? '');
    if ($cleanupProgress !== (array) ($prior['last_progress'] ?? [])) {
        $cleanupLastProgressAt = now_sql();
    }
    $state['orphan_cleanup'] = [
        'phase' => $verifyAfterRemoval ? 'verifying_cleanup' : $cleanupPhase,
        'cursor' => $complete ? null : $cleanup['cursor'],
        'inventory' => is_array($cleanup['inventory'] ?? null) ? $cleanup['inventory'] : [],
        'last_attempt_at' => now_sql(),
        'last_progress_at' => $cleanupLastProgressAt,
        'last_progress' => $cleanupProgress,
        'retry_reason' => $cleanupSafe ? '' : 'orphan_cleanup_blocked',
        'sweep_errors' => $sweepErrors,
        'sweep_removed' => $sweepRemoved,
        'last_cleanup_at' => empty($cleanup['removed']) ? ($prior['last_cleanup_at'] ?? null) : now_sql(),
        'removed_files' => (int) ($prior['removed_files'] ?? 0) + (int) ($cleanup['removed'] ?? 0),
        'removed_bytes' => (int) ($prior['removed_bytes'] ?? 0) + (int) ($cleanup['bytes_removed'] ?? 0),
        'next_scan_at' => $complete && !$verifyAfterRemoval
            ? time() + ($sweepErrors === 0 ? ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS : ADMIN_LOG_ARCHIVE_FAILURE_RETRY_SECONDS)
            : 0,
    ];
    if ($complete && !$verifyAfterRemoval) {
        // The scan replaces the previously observed totals and the newer
        // publication receipts. Maintenance owns both under the same lease.
        unset($state['recent_segmented_publications']);
    }
    admin_log_archive_write_state($state);
    if ($complete && $sweepErrors === 0 && !$verifyAfterRemoval) {
        return null;
    }
    return [
        'ok' => $cleanupSafe,
        'busy' => false,
        'enabled' => true,
        'has_more' => !$complete || $verifyAfterRemoval || $sweepErrors > 0,
        'cleanup_errors' => $sweepErrors,
        'safe_to_continue_existing_archive' => $cleanupSafe,
        'reason' => !$cleanupSafe
            ? 'orphan_cleanup_blocked'
            : 'orphan_cleanup_progress',
    ];
}

/**
 * Continue only an existing verified-prefix checkpoint while safe cleanup scans.
 *
 * This narrow path cannot admit a snapshot, write a segment, or delete live rows.
 * The worker rechecks the exact durable phase while holding its workspace lock.
 *
 * @param array<string,mixed> $cleanup Incomplete orphan-cleanup receipt from the
 *     current maintenance opportunity.
 * @param int $retentionDays Current positive archive-retention choice.
 * @param float $deadline Absolute microtime deadline for bounded work.
 * @return array<string,mixed>|null Verified or published checkpoint result, or
 *     null when the cleanup status or existing job phase does not qualify.
 */
function admin_log_archive_continue_verified_checkpoint(
    array $cleanup,
    int $retentionDays,
    float $deadline,
): ?array {
    if (empty($cleanup['safe_to_continue_existing_archive'])
        || ($cleanup['reason'] ?? '') !== 'orphan_cleanup_progress'
        || microtime(true) >= $deadline) {
        return null;
    }
    $checkpoint = admin_log_archive_verified_checkpoint($retentionDays);
    if ($checkpoint === null) {
        return null;
    }
    $snapshot = $checkpoint['snapshot'];
    $date = $checkpoint['date'];
    $step = admin_log_archive_job_run_slice([
        'continuation_mode' => 'verify_publish_only',
        'deadline' => $deadline,
    ]);
    if (!empty($step['published'])) {
        $state = admin_log_archive_state();
        $orphan = is_array($state['orphan_cleanup'] ?? null)
            ? $state['orphan_cleanup']
            : [];
        $inventory = is_array($orphan['inventory'] ?? null)
            ? $orphan['inventory']
            : [];
        $inventory['complete'] = false;
        $inventory['recent_archive_dates_complete'] = false;
        $orphan['phase'] = 'publication_restart';
        $orphan['cursor'] = null;
        $orphan['inventory'] = $inventory;
        $orphan['next_scan_at'] = 0;
        $orphan['last_progress'] = [];
        $state['orphan_cleanup'] = $orphan;
        admin_log_archive_write_state($state);
    }
    return [
        'ok' => !empty($step['ok']),
        'busy' => !empty($step['busy']),
        'archive_date' => $date,
        'worker_state' => (string) ($step['worker_state'] ?? 'blocked'),
        'published_at' => (string) (
            $step['archive']['index']['published_at'] ?? ''
        ),
        'confirmed_rows' => max(0, (int) ($step['confirmed_rows'] ?? 0)),
        'verified_rows' => max(0, (int) ($step['verified_rows'] ?? 0)),
        'total_rows' => max(0, (int) ($snapshot['row_count'] ?? 0)),
        'publication_hash_cursor' => max(
            0,
            (int) ($step['publication_hash_cursor'] ?? 0),
        ),
        'archive_created' => !empty($step['published']),
        'published' => !empty($step['published']),
        'published_segment_count' => count(
            (array) ($step['archive']['index']['segments'] ?? []),
        ),
        'published_zip_bytes' => !empty($step['published'])
            ? max(0, (int) ($step['capped_bytes'] ?? 0))
            : 0,
        'reason' => (string) ($step['safe_reason'] ?? ''),
    ];
}

/**
 * Run one safe Admin log archive maintenance cycle.
 *
 * One invocation handles at most one historical day. This is deliberate: normal
 * gallery requests only need to contribute a bounded amount of background work.
 * When a backlog remains, the lightweight counter becomes due again shortly.
 *
 * @param array<string,mixed> $options Optional force/deadline/source values.
 * @return array<string,mixed> Maintenance result.
 */
function admin_log_archive_maintenance_run(array $options = []): array
{
    if (function_exists('Gallery\\Core\\admin_log_incident_load')) {
        \Gallery\Core\admin_log_incident_load();
    }
    if (function_exists(__NAMESPACE__ . '\\admin_log_incident_buffer')) {
        admin_log_incident_buffer()->flush();
    }
    $source = trim((string) ($options['source'] ?? 'automatic'));
    $force = !empty($options['force']);
    $deadline = isset($options['deadline'])
        ? (float) $options['deadline']
        : null;
    $retentionDays = ADMIN_LOG_ARCHIVE_DEFAULT_RETENTION_DAYS;
    try {
        $lock = admin_log_archive_acquire_lock();
    } catch (RuntimeException) {
        return [
            'ok' => false, 'busy' => false, 'enabled' => true, 'has_more' => true,
            'reason' => 'archive_maintenance_lock_unavailable', 'source' => $source,
        ];
    }
    if ($lock === false) {
        $result = [
            'ok' => true,
            'busy' => true,
            'enabled' => true,
            'retention_days' => $retentionDays,
            'has_more' => true,
            'reason' => 'already_running',
            'source' => $source,
        ];
        return $result;
    }

    try {
        app_settings_reset_request_cache();
        $retentionDays = admin_log_archive_retention_days();
        $deadline = min($deadline ?? INF, microtime(true) + ADMIN_LOG_ARCHIVE_MAINTENANCE_SLICE_SECONDS);
        $singleFileWork = admin_log_archive_root_dir() . '/.single-file-work';
        if (is_dir($singleFileWork) || is_link($singleFileWork)) {
            // The archive lease also owned the earlier single-file writer. Its
            // interrupted payloads must be reconciled before any new admission.
            $reconciled = admin_log_archive_prepare_single_file_workspace();
            if (!@unlink($reconciled . '/.owner') || !@rmdir($reconciled)) {
                throw new RuntimeException('The obsolete single-file workspace could not be retired.');
            }
            admin_log_archive_admission_complete();
        }
        $cleanupDeadline = $deadline;
        $remainingSeconds = $deadline - microtime(true);
        if ($remainingSeconds > ADMIN_LOG_ARCHIVE_SPLIT_SLICE_MINIMUM_SECONDS) {
            try {
                if (admin_log_archive_verified_checkpoint($retentionDays) !== null) {
                    $cleanupDeadline = $deadline
                        - ADMIN_LOG_ARCHIVE_CLEANUP_CONTINUATION_RESERVE_SECONDS;
                }
            } catch (Throwable) {
                // An unreadable active checkpoint never grants the reserved lane.
            }
        }
        $orphans = admin_log_archive_drain_orphans($cleanupDeadline, $force);
        if ($orphans !== null) {
            $result = $orphans + ['retention_days' => $retentionDays, 'source' => $source];
            $continuation = admin_log_archive_continue_verified_checkpoint(
                $result,
                $retentionDays,
                $deadline,
            );
            if ($continuation !== null) {
                $result['archive_continuation'] = $continuation;
                if (empty($continuation['ok'])) {
                    $result['next_run_at'] = time()
                        + ADMIN_LOG_ARCHIVE_FAILURE_RETRY_SECONDS;
                }
            }
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $completedCleanup = admin_log_archive_completed_cleanup($deadline, $force);
        if ($completedCleanup !== null && microtime(true) >= $deadline) {
            $result = $completedCleanup + ['retention_days' => $retentionDays, 'source' => $source];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $mode = admin_log_archive_retention_mode();
        $eligibleBefore = admin_log_archive_eligible_before($retentionDays);
        $active = admin_log_archive_job_read_state(admin_log_archive_job_workspace());
        $activeDate = $active['date'] ?? null;
        if ($retentionDays === 0 || $mode === 'delete'
            || (is_string($activeDate) && admin_log_archive_valid_date($activeDate)
                && admin_log_archive_day_bounds($activeDate)['end'] > $eligibleBefore)) {
            $workspace = admin_log_archive_job_prepare_policy_change(
                $retentionDays > 0 && $mode === 'delete' ? 'reset' : 'preserve',
            );
            if (empty($workspace['ok'])) {
                $result = [
                    'ok' => false, 'enabled' => true, 'has_more' => true,
                    'retention_days' => $retentionDays, 'source' => $source,
                    'reason' => (string) $workspace['safe_reason'],
                ];
                admin_log_archive_schedule_after_result($result, $retentionDays);
                return $result;
            }
        }
        if ($retentionDays === 0 || !admin_log_schema_ready()) {
            $result = [
                'ok' => $retentionDays === 0,
                'busy' => false,
                'enabled' => $retentionDays !== 0,
                'retention_days' => $retentionDays,
                'has_more' => $completedCleanup !== null,
                'reason' => $retentionDays === 0
                    ? ($force ? 'retention_forever' : 'disabled') : 'schema_unavailable',
                'source' => $source,
            ];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $reconciliation = admin_log_archive_state()['segment_cleanup'] ?? [];
        $pendingDate = empty($reconciliation['complete'])
            ? ($reconciliation['date'] ?? null) : null;
        if ($mode === 'delete') {
            $cleanupDate = $pendingDate ?? admin_log_archive_oldest_eligible_date($eligibleBefore);
            if (is_string($cleanupDate) && admin_log_archive_valid_date($cleanupDate)
                && admin_log_archive_day_bounds($cleanupDate)['end'] <= $eligibleBefore) {
                $published = admin_log_archive_job_published_index($cleanupDate);
                if (!empty($published['ok'])
                    && count($published['cleanup']['completed_segments'] ?? [])
                        < count($published['index']['segments'] ?? [])) {
                    $result = admin_log_archive_segmented_slice(['date' => $cleanupDate], $deadline)
                        + ['enabled' => true, 'retention_days' => $retentionDays, 'source' => $source];
                    admin_log_archive_schedule_after_result($result, $retentionDays);
                    return $result;
                }
            }
            $deleted = admin_log_archive_delete_expired_live_batch(new DateTimeImmutable());
            $result = [
                'ok' => true, 'busy' => false, 'enabled' => true,
                'retention_days' => $retentionDays,
                'has_more' => $deleted > 0 || $completedCleanup !== null,
                'reason' => $deleted > 0
                    ? 'expired_live_rows_deleted' : ($completedCleanup['reason'] ?? 'caught_up'),
                'deleted_rows' => $deleted,
                'source' => $source,
            ];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $date = null;
        foreach ([$pendingDate, $activeDate] as $pending) {
            if (is_string($pending) && admin_log_archive_valid_date($pending)
                && admin_log_archive_day_bounds($pending)['end'] <= $eligibleBefore
            ) {
                $date = $pending;
                break;
            }
        }
        $date ??= admin_log_archive_oldest_eligible_date($eligibleBefore);
        if ($date === null) {
            $workspace = admin_log_archive_job_prepare_policy_change('preserve');
            if (empty($workspace['ok']) || ($workspace['worker_state'] ?? '') !== 'idle') {
                $result = [
                    'ok' => !empty($workspace['ok']), 'enabled' => true,
                    'has_more' => empty($workspace['ok']),
                    'retention_days' => $retentionDays, 'source' => $source,
                    'reason' => empty($workspace['ok'])
                        ? (string) $workspace['safe_reason'] : 'archive_workspace_waiting_for_live_retention',
                ];
                admin_log_archive_schedule_after_result($result, $retentionDays);
                return $result;
            }
            if ($completedCleanup !== null) {
                $result = $completedCleanup + ['retention_days' => $retentionDays, 'source' => $source];
                admin_log_archive_schedule_after_result($result, $retentionDays);
                return $result;
            }
            $result = [
                'ok' => true,
                'busy' => false,
                'enabled' => true,
                'retention_days' => $retentionDays,
                'eligible_before' => $eligibleBefore,
                'has_more' => false,
                'reason' => 'caught_up',
                'source' => $source,
            ];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }

        $path = admin_log_archive_path($date);
        $published = admin_log_archive_job_published_index($date);
        if (!empty($published['ok']) || ($published['reason'] ?? '') !== 'index_missing') {
            $result = admin_log_archive_segmented_slice(['date' => $date], $deadline)
                + ['busy' => false, 'enabled' => true, 'retention_days' => $retentionDays, 'source' => $source];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $legacyFollowupDate = admin_log_archive_state()['legacy_segmented_followup_date'] ?? null;
        if (!is_file($path) || $activeDate === $date || $legacyFollowupDate === $date) {
            $snapshot = $activeDate === $date && is_array($active['snapshot'] ?? null)
                ? $active['snapshot'] : admin_log_archive_day_snapshot($date);
            $result = admin_log_archive_segmented_slice($snapshot, $deadline)
                + ['busy' => false, 'enabled' => true, 'retention_days' => $retentionDays, 'source' => $source];
            admin_log_archive_schedule_after_result($result, $retentionDays);
            return $result;
        }
        $dayResult = admin_log_archive_reconcile_existing($date, $deadline);
        if (!empty($dayResult['remaining_live_rows'])) {
            $state = admin_log_archive_state();
            $state['legacy_segmented_followup_date'] = $date;
            admin_log_archive_write_state($state);
        }

        $legacyReason = (string) ($dayResult['safe_reason'] ?? '');
        $hasMore = empty($dayResult['cleanup_complete']) || $completedCleanup !== null;
        if (!$hasMore) {
            $hasMore =
                admin_log_archive_oldest_eligible_date($eligibleBefore)
                !== null;
        }
        $result = array_merge($dayResult, [
            'ok' => $legacyReason === '',
            'busy' => false,
            'enabled' => true,
            'retention_days' => $retentionDays,
            'eligible_before' => $eligibleBefore,
            'has_more' => $hasMore,
            'reason' => $legacyReason !== '' ? $legacyReason : ($hasMore ? 'backlog_remaining' : 'caught_up'),
            'source' => $source,
        ]);
        admin_log_archive_schedule_after_result($result, $retentionDays);

        return $result;
    } catch (Throwable $exception) {
        $result = [
            'ok' => false,
            'busy' => false,
            'enabled' => true,
            'retention_days' => $retentionDays,
            'has_more' => true,
            'reason' => 'failed',
            'source' => $source,
            'error' => 'Archive maintenance could not complete its current checkpoint.',
        ];
        try {
            admin_log_archive_schedule_after_result($result, $retentionDays);
        } catch (Throwable) {
        }
        return $result;
    } finally {
        admin_log_archive_release_lock($lock);
    }
}

/**
 * Return whether the tiny 24-hour request counter says archive maintenance is due.
 *
 * Most requests return after one small protected cache-file read. The DB-backed
 * retention setting is consulted only when that counter is actually due.
 *
 * @param ?int $now Optional epoch used by tests.
 * @return bool True when automatic archive maintenance should be registered.
 */
function admin_log_archive_request_trigger_due(?int $now = null): bool
{
    $now = $now ?? time();
    $state = admin_log_archive_state();
    $nextRunAt = max(0, (int) ($state['next_run_at'] ?? 0));
    if ($nextRunAt > $now) {
        return false;
    }

    return true;
}

/**
 * Return whether one routed request is a normal page load suitable for background archival.
 *
 * @param string $page Route key.
 * @return bool True for normal gallery/Admin page loads.
 */
function admin_log_archive_route_allows_request_trigger(string $page): bool
{
    // Archive creation and verified-row cleanup may continue after the response
    // is detached, but they still own one PHP worker until the shutdown callback
    // exits. Never make anonymous/public browsing the scheduler for that work.
    // This is especially important while an archive backlog uses the short retry
    // interval. Admin visits, explicit maintenance, and cron remain available.
    return in_array($page, ['admin', 'admin_logs'], true);
}

/**
 * Finish the visible response before archive work when the server supports it.
 *
 * @return void Flushes the active HTTP response when supported.
 */
function admin_log_archive_finish_response_before_background_work(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (function_exists('fastcgi_finish_request')) {
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'fastcgi_finish_request',
                'called',
            );
        @fastcgi_finish_request();
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'fastcgi_finish_request',
                'returned',
            );
        return;
    }
    if (function_exists('litespeed_finish_request')) {
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'litespeed_finish_request',
                'called',
            );
        @litespeed_finish_request();
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_note_response_detach'))
            admin_test_run_note_response_detach(
                'litespeed_finish_request',
                'returned',
            );
    }
}

/**
 * Return whether this runtime can detach archive maintenance from the visible
 * browser response.
 *
 * @return bool True when background shutdown work will not keep the client request open.
 */
function admin_log_archive_request_trigger_can_detach_response(): bool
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
 * Register one after-response archive maintenance cycle when the 24-hour counter is due.
 *
 * @param string $page Current route key.
 * @param callable|null $loadDependencies Optional kernel callback for eligible shutdown archive work.
 * @return void Registers the established archive callback after its eligibility checks.
 */
function admin_log_archive_register_request_trigger(
    string $page,
    ?callable $loadDependencies = null,
): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $method = strtoupper(
        (string) (request_data('server')['REQUEST_METHOD'] ?? 'GET'),
    );
    if (
        !in_array($method, ['GET', 'HEAD'], true)
        || !admin_log_archive_route_allows_request_trigger($page)
        || !admin_log_archive_request_trigger_can_detach_response()
        || !admin_log_archive_request_trigger_due()
    ) {
        return;
    }

    if (function_exists(__NAMESPACE__
        . '\\admin_test_run_record_maintenance_event')) {
        admin_test_run_record_maintenance_event(
            'admin_log_archive',
            'scheduled_after_response',
            ['source' => 'request_trigger'],
        );
    }
    register_shutdown_function(static function () use (
        $loadDependencies,
    ): void {
        if (!admin_log_archive_request_trigger_due()) {
            return;
        }
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_record_maintenance_event')) {
            admin_test_run_record_maintenance_event(
                'admin_log_archive',
                'execution_begin',
                ['source' => 'request_trigger'],
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        admin_log_archive_finish_response_before_background_work();
        if ($loadDependencies !== null) {
            $loadDependencies('archive-maintenance-work');
        }
        admin_log_archive_maintenance_run([
            'source' => 'request_trigger',
            'force' => false,
        ]);
        if (function_exists(__NAMESPACE__
            . '\\admin_test_run_record_maintenance_event')) {
            admin_test_run_record_maintenance_event(
                'admin_log_archive',
                'execution_end',
                ['source' => 'request_trigger'],
            );
        }
    });
}

/**
 * Return filesystem archive paths in newest-first order.
 *
 * @return array<int,string> Canonical ZIP paths.
 */
function admin_log_archive_paths(): array
{
    $root = admin_log_archive_root_dir();
    if (!is_dir($root)) {
        return [];
    }
    $paths = glob(
        $root
            . DIRECTORY_SEPARATOR
            . '[0-9][0-9][0-9][0-9]'
            . DIRECTORY_SEPARATOR
            . '[0-9][0-9]'
            . DIRECTORY_SEPARATOR
            . 'admin-logs-????-??-??.zip',
    ) ?: [];
    $paths = array_values(array_filter($paths, static fn(string $path): bool => is_file(
        $path,
    )));
    rsort($paths, SORT_STRING);
    return $paths;
}

/**
 * Return archive inventory totals without opening every ZIP.
 *
 * @return array<string,mixed> Inventory summary.
 */
function admin_log_archive_inventory(): array
{
    $paths = admin_log_archive_paths();
    $totalBytes = 0;
    foreach ($paths as $path) {
        $size = filesize($path);
        if ($size !== false) {
            $totalBytes += max(0, (int) $size);
        }
    }
    $newestDate = $paths !== [] ? substr(basename($paths[0]), 11, 10) : '';
    $oldestDate = $paths !== []
        ? substr(basename($paths[count($paths) - 1]), 11, 10)
        : '';
    return [
        'count' => count($paths),
        'total_bytes' => $totalBytes,
        'newest_date' => admin_log_archive_valid_date($newestDate)
            ? $newestDate
            : '',
        'oldest_date' => admin_log_archive_valid_date($oldestDate)
            ? $oldestDate
            : '',
    ];
}

/**
 * Read the last bounded storage inventory without traversing archive directories.
 * @param array<string,mixed> $state Scheduler state and its orphan-scan receipt.
 * @return array{count:int,total_bytes:int,newest_date:string,oldest_date:string,complete:bool} Last observed completed ZIP totals and scan coverage.
 */
function admin_log_archive_cached_inventory(array $state): array
{
    $inventory = (array) ($state['orphan_cleanup']['inventory'] ?? []);
    $dates = admin_log_archive_indexed_dates($state);
    $recent = (array) ($state['recent_segmented_publications'] ?? []);
    return [
        'count' => (int) ($inventory['ready_zip_count'] ?? 0)
            + (int) ($inventory['ready_segment_count'] ?? 0)
            + (int) array_sum(array_column($recent, 'count')),
        'total_bytes' => (int) ($inventory['ready_zip_bytes'] ?? 0)
            + (int) ($inventory['ready_segment_bytes'] ?? 0)
            + (int) array_sum(array_column($recent, 'bytes')),
        'newest_date' => $dates[0] ?? '',
        'oldest_date' => $dates === [] ? '' : $dates[count($dates) - 1],
        'complete' => !empty($inventory['complete']),
    ];
}

/**
 * Get catalogued archive dates in deterministic newest-first order.
 * @param array<string,mixed> $state Scheduler state and its bounded directory inventory.
 * @return list<string> Valid indexed dates in descending chronological order.
 */
function admin_log_archive_indexed_dates(array $state): array
{
    $catalog = admin_log_archive_catalog_current($state);
    if ($catalog === []) {
        return [];
    }
    if (!empty($catalog['complete'])) {
        $dates = explode(',', (string) ($catalog['date_index'] ?? ''));
    } else {
        $cursorDates = (array) ($catalog['cursor']['inventory']['archive_dates'] ?? []);
        $dates = array_merge(
            array_keys($cursorDates),
            explode(',', (string) ($catalog['prior_date_index'] ?? '')),
        );
        foreach ((array) ($catalog['pending_dates'] ?? []) as $date) {
            $dates[] = $date;
        }
    }
    $dates = array_values(array_unique(array_filter(
        $dates,
        static fn (mixed $date): bool => is_string($date) && admin_log_archive_valid_date($date),
    )));
    rsort($dates, SORT_STRING);
    return $dates;
}

/**
 * Validate and normalize the durable catalog checkpoint before trusting it.
 * @param array<string,mixed>|scalar|null $value Untrusted decoded JSON checkpoint or a malformed scalar value.
 * @return array<string,mixed> Valid checkpoint fields or an unknown empty state.
 */
function admin_log_archive_catalog_normalize(mixed $value): array
{
    if (!is_array($value)
        || ($value['format'] ?? null) !== ADMIN_LOG_ARCHIVE_CATALOG_FORMAT
        || !in_array(($value['state'] ?? null), ['scanning', 'partial', 'blocked', 'complete'], true)
        || !is_bool($value['complete'] ?? null)
        || $value['complete'] !== (($value['state'] ?? null) === 'complete')
        || !is_int($value['unique_days'] ?? null)
        || $value['unique_days'] < 0
        || !is_int($value['cleanup_removed_files'] ?? null)
        || $value['cleanup_removed_files'] < 0
        || !is_int($value['last_refresh_at'] ?? null)
        || $value['last_refresh_at'] < 0
        || !array_key_exists('archive_count', $value)
        || !array_key_exists('observed_zip_bytes', $value)
        || !array_key_exists('segment_count', $value)
        || !array_key_exists('segment_bytes', $value)
        || !is_int($value['archive_count']) && $value['archive_count'] !== null
        || !is_int($value['observed_zip_bytes']) && $value['observed_zip_bytes'] !== null
        || !is_int($value['segment_count']) && $value['segment_count'] !== null
        || !is_int($value['segment_bytes']) && $value['segment_bytes'] !== null
        || (!empty($value['complete']) && (
            !is_int($value['archive_count']) || !is_int($value['observed_zip_bytes'])
            || !is_int($value['segment_count']) || !is_int($value['segment_bytes'])
        ))
        || !is_string($value['date_index'] ?? null)
        || strlen($value['date_index']) > ADMIN_LOG_ARCHIVE_STATE_BYTES
        || !is_array($value['pending_dates'] ?? null)
        || !is_string($value['prior_date_index'] ?? null)
        || strlen($value['prior_date_index']) > ADMIN_LOG_ARCHIVE_STATE_BYTES
        || (!empty($value['cursor']) && !is_array($value['cursor']))) {
        return [];
    }
    foreach (explode(',', $value['date_index']) as $date) {
        if ($date !== '' && !admin_log_archive_valid_date($date)) {
            return [];
        }
    }
    foreach (explode(',', $value['prior_date_index']) as $date) {
        if ($date !== '' && !admin_log_archive_valid_date($date)) {
            return [];
        }
    }
    foreach ($value['pending_dates'] as $date) {
        if (!is_string($date) || !admin_log_archive_valid_date($date)) {
            return [];
        }
    }
    foreach (['archive_count', 'observed_zip_bytes', 'segment_count', 'segment_bytes'] as $metric) {
        if (is_int($value[$metric]) && $value[$metric] < 0) {
            return [];
        }
    }
    if (is_array($value['cursor'] ?? null)) {
        foreach (['year_index', 'month_index', 'entry_index'] as $cursorKey) {
            if (!is_int($value['cursor'][$cursorKey] ?? null)
                || $value['cursor'][$cursorKey] < 0
            ) {
                return [];
            }
        }
        $cursorDates = (array) ($value['cursor']['inventory']['archive_dates'] ?? []);
        foreach ($cursorDates as $date => $observed) {
            if (!is_string($date) || !admin_log_archive_valid_date($date) || $observed !== true) {
                return [];
            }
        }
    }
    if (!empty($value['complete'])
        && count(array_unique(array_filter(explode(',', $value['date_index']))))
            !== $value['unique_days']) {
        return [];
    }
    if (empty($value['complete'])
        && count(array_unique(array_merge(
            array_keys((array) ($value['cursor']['inventory']['archive_dates'] ?? [])),
            $value['pending_dates'],
            array_filter(explode(',', $value['prior_date_index'])),
        ))) !== $value['unique_days']) {
        return [];
    }
    return $value;
}

/**
 * Build a trustworthy empty catalog after confirming a readable canonical parent.
 * @return array<string,mixed> Complete empty catalog snapshot.
 */
function admin_log_archive_catalog_empty(): array
{
    return [
        'format' => ADMIN_LOG_ARCHIVE_CATALOG_FORMAT,
        'state' => 'complete',
        'complete' => true,
        'cursor' => null,
        'pending_dates' => [],
        'prior_date_index' => '',
        'date_index' => '',
        'unique_days' => 0,
        'archive_count' => 0,
        'observed_zip_bytes' => 0,
        'segment_count' => 0,
        'segment_bytes' => 0,
        'last_refresh_at' => time(),
        'cleanup_removed_files' => 0,
    ];
}

/**
 * Return the stable status summary for a validated catalog snapshot.
 * @param array<string,mixed> $catalog Validated catalog snapshot.
 * @return array{state:string,complete:bool,unique_days:?int,archive_count:?int,segment_count:?int,zip_bytes:?int,segment_bytes:?int}
 *     Catalog state and trustworthy observed totals.
 */
function admin_log_archive_catalog_summary(array $catalog): array
{
    return [
        'state' => (string) ($catalog['state'] ?? 'unknown'),
        'complete' => !empty($catalog['complete']),
        'unique_days' => isset($catalog['unique_days']) ? (int) $catalog['unique_days'] : null,
        'archive_count' => isset($catalog['archive_count'])
            ? (int) $catalog['archive_count'] : null,
        'segment_count' => isset($catalog['segment_count'])
            ? (int) $catalog['segment_count'] : null,
        'zip_bytes' => isset($catalog['observed_zip_bytes'])
            ? (int) $catalog['observed_zip_bytes'] : null,
        'segment_bytes' => isset($catalog['segment_bytes'])
            ? (int) $catalog['segment_bytes'] : null,
    ];
}

/**
 * Return the validated catalog only while its retention receipt remains current.
 * @param array<string,mixed> $state Archive maintenance state.
 * @return array<string,mixed> Current catalog or an unknown snapshot after deletions.
 */
function admin_log_archive_catalog_current(array $state): array
{
    $catalog = admin_log_archive_catalog_normalize($state['catalog'] ?? null);
    if ($catalog !== [] && (int) ($state['completed_archive_cleanup']['removed_files'] ?? 0)
        !== (int) ($catalog['cleanup_removed_files'] ?? 0)) {
        return [];
    }
    return $catalog;
}

/**
 * Invalidate derived catalog state after an explicit archive removal.
 * @return bool Whether invalidation persistence succeeded; callers preserve the completed action.
 */
function admin_log_archive_catalog_invalidate(): bool
{
    try {
        $state = admin_log_archive_state();
        unset($state['catalog']);
        admin_log_archive_write_state($state);
        return true;
    } catch (Throwable) {
        // Never report an already completed unlink as failed because cache state could not update.
        return false;
    }
}

/**
 * Continue read-only archive discovery using the maintenance scanner's cursor rules.
 * The separate cursor prevents read requests from inheriting a destructive
 * maintenance checkpoint while both scans share one canonical traversal.
 *
 * @return array{state:string,complete:bool,unique_days:?int,archive_count:?int,segment_count:?int,zip_bytes:?int,segment_bytes:?int}
 *     Discovery state and its current trustworthy observation totals.
 */
function admin_log_archive_catalog_refresh(): array
{
    $state = admin_log_archive_state();
    $catalog = admin_log_archive_catalog_current($state);
    $snapshot = admin_log_archive_catalog_summary($catalog);
    if (!empty($catalog['complete'])
        && time() - (int) ($catalog['last_refresh_at'] ?? 0)
            < ADMIN_LOG_ARCHIVE_CATALOG_REVALIDATE_SECONDS
    ) {
        return $snapshot;
    }
    try {
        $lock = admin_log_archive_acquire_lock();
    } catch (RuntimeException) {
        return array_replace($snapshot, ['state' => 'waiting']);
    }
    if ($lock === false) {
        return array_replace($snapshot, ['state' => 'waiting']);
    }
    try {
        $state = admin_log_archive_state();
        $freshCatalog = admin_log_archive_catalog_current($state);
        if (!empty($freshCatalog['complete'])
            && time() - (int) ($freshCatalog['last_refresh_at'] ?? 0)
                < ADMIN_LOG_ARCHIVE_CATALOG_REVALIDATE_SECONDS
        ) {
            return admin_log_archive_catalog_summary($freshCatalog);
        }
        $catalog = $freshCatalog;
        $snapshot = admin_log_archive_catalog_summary($catalog);
        $previousDateIndex = !empty($catalog['complete'])
            ? (string) ($catalog['date_index'] ?? '')
            : (string) ($catalog['prior_date_index'] ?? '');
        $rootPath = admin_log_archive_root_dir();
        if (!file_exists($rootPath) && !is_link($rootPath)) {
            $parent = dirname($rootPath);
            if (is_dir($parent) && !is_link($parent) && realpath($parent) === $parent
                && is_readable($parent) && is_executable($parent)) {
                $catalog = admin_log_archive_catalog_empty();
                $catalog['cleanup_removed_files'] = (int) ($state['completed_archive_cleanup']['removed_files'] ?? 0);
                $state['catalog'] = $catalog;
                admin_log_archive_write_state($state);
                return admin_log_archive_catalog_summary($catalog);
            }
            return array_replace($snapshot, ['state' => 'blocked']);
        }
        $root = is_link($rootPath) ? false : realpath($rootPath);
        if ($root === false || !is_dir($root) || !is_readable($root) || !is_executable($root)) {
            return array_replace($snapshot, ['state' => 'blocked']);
        }
        $result = admin_log_archive_orphans_run(
            $root,
            microtime(true) + ADMIN_LOG_ARCHIVE_CATALOG_REFRESH_SLICE_SECONDS,
            true,
            is_array($catalog['cursor'] ?? null) ? $catalog['cursor'] : null,
            true,
        );
        $inventory = (array) ($result['inventory'] ?? []);
        $pendingDates = (array) ($catalog['pending_dates'] ?? []);
        $catalogDates = array_keys((array) ($inventory['archive_dates'] ?? []));
        $restart = ($result['phase'] ?? '') === 'catalog_restart';
        $blocked = !empty($result['errors']) || ($result['phase'] ?? '') === 'invalid_root';
        $complete = !$restart && !$blocked && !empty($result['complete']);
        $visibleDates = array_values(array_unique(array_merge(
            $catalogDates,
            $pendingDates,
            $complete ? [] : array_filter(explode(',', $previousDateIndex)),
        )));
        rsort($visibleDates, SORT_STRING);
        $catalog = [
            'format' => ADMIN_LOG_ARCHIVE_CATALOG_FORMAT,
            'state' => match (true) {
                $blocked => 'blocked',
                $complete => 'complete',
                $visibleDates !== [] => 'partial',
                default => 'scanning',
            },
            'complete' => $complete,
            'cursor' => $complete || $restart ? null : ($result['cursor'] ?? null),
            'pending_dates' => $complete ? [] : $pendingDates,
            // Keep already discovered days available while a changed directory is reread.
            'prior_date_index' => match (true) {
                $complete => '',
                $restart => implode(',', $visibleDates),
                default => $previousDateIndex,
            },
            'date_index' => $complete ? implode(',', $visibleDates) : '',
            'unique_days' => count($visibleDates),
            'archive_count' => $restart ? null : (int) ($inventory['catalog_archive_count'] ?? 0),
            'observed_zip_bytes' => $restart ? null : (int) ($inventory['catalog_zip_bytes'] ?? 0),
            'segment_count' => $restart ? null : (int) ($inventory['catalog_segment_count'] ?? 0),
            'segment_bytes' => $restart ? null : (int) ($inventory['catalog_segment_bytes'] ?? 0),
            'last_refresh_at' => time(),
            'cleanup_removed_files' => (int) ($state['completed_archive_cleanup']['removed_files'] ?? 0),
        ];
        $state['catalog'] = $catalog;
        admin_log_archive_write_state($state);
        return admin_log_archive_catalog_summary($catalog);
    } catch (Throwable) {
        return array_replace($snapshot, ['state' => 'blocked']);
    } finally {
        admin_log_archive_release_lock($lock);
    }
}

/**
 * Check whether one exact day currently has a usable indexed archive artifact.
 * @param string $date Canonical archive day.
 * @return bool Whether a nonempty regular ZIP or fully present segment set exists.
 */
function admin_log_archive_catalog_date_available(string $date): bool
{
    if (!admin_log_archive_valid_date($date)) {
        return false;
    }
    $published = admin_log_archive_job_published_index($date);
    if (!empty($published['ok']) && !in_array(
        $published['retirement']['state'] ?? '',
        ['retiring', 'retired'],
        true,
    )) {
        $parts = (array) ($published['index']['segments'] ?? []);
        $allPartsAvailable = $parts !== [];
        foreach ($parts as $part) {
            $partPath = (string) $published['path'] . DIRECTORY_SEPARATOR . (string) ($part['file'] ?? '');
            $stat = @lstat($partPath);
            if ($stat === false || is_link($partPath)
                || (($stat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($stat['size'] ?? 0) <= 0
                || (int) ($stat['size'] ?? 0) !== (int) ($part['bytes'] ?? -1)
                || realpath(dirname($partPath)) !== (string) $published['path']
            ) {
                $allPartsAvailable = false;
                break;
            }
        }
        if ($allPartsAvailable) {
            return true;
        }
    }
    try {
        $zipPath = admin_log_archive_path($date);
    } catch (RuntimeException) {
        return false;
    }
    $zipStat = @lstat($zipPath);
    if ($zipStat === false || is_link($zipPath)
        || (($zipStat['mode'] ?? 0) & 0170000) !== 0100000
        || ($zipStat['nlink'] ?? 0) !== 1 || ($zipStat['size'] ?? 0) <= 0
        || realpath(dirname($zipPath)) !== dirname($zipPath)
    ) {
        return false;
    }
    if (function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')) {
        return admin_log_archive_retention_completed_at($zipPath, $date) !== null;
    }
    if (class_exists(ZipArchive::class)) {
        $manifest = admin_log_archive_read_manifest($zipPath);
        return ($manifest['date'] ?? null) === $date
            && ($manifest['schema'] ?? null) === ADMIN_LOG_ARCHIVE_SCHEMA;
    }
    return function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')
        && admin_log_archive_retention_completed_at($zipPath, $date) !== null;
}

/**
 * Return one paginated filesystem-backed archive listing.
 *
 * Only the requested page's current archive artifacts are opened or checked.
 *
 * @param int $page One-based page number.
 * @param int $perPage Items per page.
 * @param string $dateFilter Optional substring matched against YYYY-MM-DD dates.
 * @return array<string,mixed> Pagination and visible archive metadata.
 */
function admin_log_archive_list(
    int $page = 1,
    int $perPage = ADMIN_LOG_ARCHIVE_LIST_PAGE_SIZE,
    string $dateFilter = '',
): array {
    $archiveState = admin_log_archive_state();
    $catalog = admin_log_archive_catalog_current($archiveState);
    $dates = admin_log_archive_indexed_dates($archiveState);
    $filter = trim($dateFilter);
    if (empty($catalog['complete'])) {
        foreach ((array) ($archiveState['orphan_cleanup']['inventory']['recent_archive_dates'] ?? []) as $candidate) {
            $candidateDate = (string) ($candidate['date'] ?? '');
            if (admin_log_archive_valid_date($candidateDate)) {
                $dates[] = $candidateDate;
            }
        }
        foreach ((array) ($archiveState['recent_published_dates'] ?? []) as $candidateDate) {
            if (is_string($candidateDate) && admin_log_archive_valid_date($candidateDate)) {
                $dates[] = $candidateDate;
            }
        }
    }
    if (admin_log_archive_valid_date($filter) && !in_array($filter, $dates, true)
        && admin_log_archive_catalog_date_available($filter)
    ) {
        $dates[] = $filter;
    }
    $dates = array_values(array_unique($dates));
    rsort($dates, SORT_STRING);
    if ($filter !== '') {
        $dates = array_values(array_filter(
            $dates,
            static fn(string $date): bool => str_contains($date, $filter),
        ));
    }
    $safePerPage = max(10, min(100, $perPage));
    $total = count($dates);
    $pages = max(1, (int) ceil($total / $safePerPage));
    $safePage = max(1, min($pages, $page));
    $slice = array_slice($dates, ($safePage - 1) * $safePerPage, $safePerPage);
    $items = [];
    foreach ($slice as $date) {
        $published = admin_log_archive_job_published_index($date);
        if (!empty($published['ok']) && !in_array(
            $published['retirement']['state'] ?? '',
            ['retiring', 'retired'],
            true,
        )) {
            $index = $published['index'];
            $legacyPath = admin_log_archive_path($date);
            $legacyManifest = [];
            $legacyAvailable = false;
            $legacyStat = @lstat($legacyPath);
            if ($legacyStat !== false && !is_link($legacyPath)
                && (($legacyStat['mode'] ?? 0) & 0170000) === 0100000
                && ($legacyStat['nlink'] ?? 0) === 1 && ($legacyStat['size'] ?? 0) > 0) {
                if (class_exists(ZipArchive::class)) {
                    if (function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')) {
                        $legacyAvailable = admin_log_archive_retention_completed_at($legacyPath, $date) !== null;
                        if ($legacyAvailable) {
                            $legacyManifest = admin_log_archive_read_manifest($legacyPath);
                        }
                    } else {
                        $legacyManifest = admin_log_archive_read_manifest($legacyPath);
                        $legacyAvailable = ($legacyManifest['date'] ?? null) === $date
                            && ($legacyManifest['schema'] ?? null) === ADMIN_LOG_ARCHIVE_SCHEMA;
                    }
                } else {
                    $legacyAvailable = admin_log_archive_retention_completed_at($legacyPath, $date) !== null;
                }
            }
            $partsAvailable = (array) $index['segments'] !== [];
            foreach ((array) $index['segments'] as $segment) {
                $segmentPath = (string) $published['path'] . DIRECTORY_SEPARATOR . (string) ($segment['file'] ?? '');
                $segmentStat = @lstat($segmentPath);
                if ($segmentStat === false || is_link($segmentPath)
                    || (($segmentStat['mode'] ?? 0) & 0170000) !== 0100000
                    || (int) ($segmentStat['size'] ?? 0) <= 0
                    || (int) ($segmentStat['size'] ?? 0) !== (int) ($segment['bytes'] ?? -1)
                    || realpath(dirname($segmentPath)) !== (string) $published['path']) {
                    $partsAvailable = false;
                    break;
                }
            }
            if (!$partsAvailable) {
                $published = [];
            }
        }
        if (!empty($published['ok']) && !in_array(
            $published['retirement']['state'] ?? '',
            ['retiring', 'retired'],
            true,
        )) {
            $index = $published['index'];
            $legacyPath = admin_log_archive_path($date);
            $legacyManifest = $legacyAvailable ? $legacyManifest : [];
            $segmentsBytes = (int) array_sum(array_column($index['segments'], 'bytes'));
            $items[] = [
                'date' => $date,
                'file_name' => admin_log_archive_file_name($date),
                'path' => (string) $published['path'],
                'bytes' => $segmentsBytes + ($legacyAvailable ? max(0, (int) (filesize($legacyPath) ?: 0)) : 0),
                'row_count' => (int) $index['row_count'] + max(0, (int) ($legacyManifest['row_count'] ?? 0)),
                'created_at' => (string) $index['published_at'],
                'manifest_available' => true,
                'segment_count' => count($index['segments']),
                'formats' => ['zip' => $legacyAvailable, 'segmented' => true],
                'segment_bytes' => $segmentsBytes,
                'legacy_bytes' => $legacyAvailable ? max(0, (int) (filesize($legacyPath) ?: 0)) : 0,
            ];
            continue;
        }
        try {
            $path = admin_log_archive_path($date);
        } catch (RuntimeException) {
            continue;
        }
        $zipStat = @lstat($path);
        if ($zipStat === false || is_link($path)
            || (($zipStat['mode'] ?? 0) & 0170000) !== 0100000
            || ($zipStat['nlink'] ?? 0) !== 1 || ($zipStat['size'] ?? 0) <= 0
            || realpath(dirname($path)) !== dirname($path)
        ) {
            continue;
        }
        $manifest = admin_log_archive_read_manifest($path);
        if (class_exists(ZipArchive::class)
            && (($manifest['date'] ?? null) !== $date
                || ($manifest['schema'] ?? null) !== ADMIN_LOG_ARCHIVE_SCHEMA)
        ) {
            continue;
        }
        $items[] = [
            'date' => $date,
            'file_name' => basename($path),
            'path' => $path,
            'bytes' => max(0, (int) (filesize($path) ?: 0)),
            'row_count' => max(0, (int) ($manifest['row_count'] ?? 0)),
            'created_at' => (string) ($manifest['created_at'] ?? ''),
            'manifest_available' => $manifest !== [],
            'segment_count' => 0,
            'formats' => ['zip' => true, 'segmented' => false],
        ];
    }
    return [
        'items' => $items,
        'page' => $safePage,
        'pages' => $pages,
        'per_page' => $safePerPage,
        'total' => $total,
        'catalog' => admin_log_archive_catalog_summary($catalog),
    ];
}

/**
 * Yield one member of a filesystem archive without extracting it permanently.
 *
 * @param string $date Canonical archive date.
 * @param string $kind html or json.
 * @param int $part Verified segment number, or zero for the historical daily ZIP.
 * @return \Generator<int, string> Archive member chunks.
 */
function admin_log_archive_member_chunks(string $date, string $kind, int $part = 0): \Generator
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('ZipArchive is not available.');
    }
    $descriptor = admin_log_archive_zip_descriptor($date, $part);
    if ($descriptor === null) {
        throw new RuntimeException('Admin log archive not found.');
    }
    $path = $descriptor['path'];
    $segmentJson = $part > 0 && $kind === 'json';
    if ($part > 0) {
        $memberName = $segmentJson ? 'logs.jsonl' : 'report.html';
    } else {
        $manifest = admin_log_archive_read_manifest($path);
        $memberName = $kind === 'json'
            ? (string) ($manifest['json_file'] ?? '')
            : (string) ($manifest['html_file'] ?? '');
    }
    if ($memberName === '') {
        throw new RuntimeException(
            'Admin log archive member metadata is missing.',
        );
    }

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Unable to open Admin log archive.');
    }
    $stream = $zip->getStream($memberName);
    if (!is_resource($stream)) {
        $zip->close();
        throw new RuntimeException('Unable to read Admin log archive member.');
    }
    try {
        if ($segmentJson) {
            yield '[';
            $separator = '';
            while (($line = fgets($stream, ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES + 2)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new RuntimeException('Unable to stream the complete Admin log record.');
                }
                yield $separator . rtrim($line, "\r\n");
                $separator = ",\n";
            }
            if (!feof($stream)) {
                throw new RuntimeException('Unable to stream Admin log archive records.');
            }
            yield "]\n";
            return;
        }
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new RuntimeException(
                    'Unable to stream Admin log archive member.',
                );
            }
            if ($chunk !== '') {
                yield $chunk;
            }
        }
    } finally {
        fclose($stream);
        $zip->close();
    }
}

/**
 * Resolve one immutable Admin archive artifact for a controller.
 * @param string $date Canonical archive date identifying the day.
 * @param int $part Verified segment number, or zero for a historical daily ZIP.
 * @return array{path:string,file_name:string,bytes:int}|null Existing authorized-artifact metadata, or null when unavailable.
 */
function admin_log_archive_zip_descriptor(string $date, int $part = 0): ?array
{
    if ($part > 0) {
        $verified = admin_log_archive_job_verify_published_segment($date, $part);
        if (empty($verified['ok'])) {
            return null;
        }
        $path = (string) $verified['path'];
        $name = sprintf('admin-logs-%s-part-%06d.zip', $date, $part);
    } else {
        $path = admin_log_archive_path($date);
        $name = basename($path);
    }
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $size = @filesize($path);
    return is_int($size) && $size > 0 ? ['path' => $path, 'file_name' => $name, 'bytes' => $size] : null;
}

/**
 * Open one immutable archive ZIP before committing download headers.
 *
 * @param string $date Canonical archive date identifying the ZIP to send.
 * @param int $part Verified segment number, or zero for a historical daily ZIP.
 * @return array{handle:resource,file_name:string,bytes:int}|null Open artifact or absence.
 */
function admin_log_archive_open_zip(string $date, int $part = 0): ?array
{
    $descriptor = admin_log_archive_zip_descriptor($date, $part);
    if ($descriptor === null) {
        return null;
    }
    $handle = @fopen($descriptor['path'], 'rb');
    if ($handle === false) {
        return null;
    }
    $opened = fstat($handle);
    if (!is_array($opened) || (int) $opened['size'] !== $descriptor['bytes']) {
        fclose($handle);
        return null;
    }
    return ['handle' => $handle, 'file_name' => $descriptor['file_name'], 'bytes' => $descriptor['bytes']];
}

/**
 * Permanently delete one selected archive ZIP from the filesystem.
 *
 * Automatic maintenance never calls this function. Archive destruction remains
 * an explicit authenticated Admin Logs action only.
 *
 * @param string $date Canonical archive date.
 * @return bool True when a file was deleted.
 */
function admin_log_archive_delete_file(string $date): bool
{
    $lock = admin_log_archive_acquire_lock();
    if ($lock === false) {
        return false;
    }
    try {
        $path = admin_log_archive_path($date);
        $before = @lstat($path);
        if (!is_array($before) || (($before['mode'] ?? 0) & 0170000) !== 0100000
            || ($before['nlink'] ?? 0) !== 1 || ($before['size'] ?? 0) <= 0
            || !is_file($path) || is_link($path)
            || \Gallery\Models\admin_log_archive_model_day_has_live_rows($date) !== false
        ) {
            return false;
        }
        if (!function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')
            || admin_log_archive_retention_completed_at($path, $date) === null
        ) {
            return false;
        }
        clearstatcache(true, $path);
        $current = @lstat($path);
        if (!is_array($current) || is_link($path)
            || ($current['dev'] ?? null) !== ($before['dev'] ?? null)
            || ($current['ino'] ?? null) !== ($before['ino'] ?? null)
            || ($current['size'] ?? null) !== ($before['size'] ?? null)
            || ($current['mtime'] ?? null) !== ($before['mtime'] ?? null)
            || ($current['nlink'] ?? null) !== 1
        ) {
            return false;
        }
        if (!@unlink($path)) {
            throw new RuntimeException('Unable to delete the selected Admin log archive file.');
        }
        $receipt = $path . '.verified.json';
        if (is_file($receipt) && !is_link($receipt)) {
            @unlink($receipt);
        }
        admin_log_archive_catalog_invalidate();
        return true;
    } finally {
        admin_log_archive_release_lock($lock);
    }
}

/**
 * Return Admin-log archive maintenance status for the Logs page.
 *
 * @return array<string,mixed> Status data.
 */
function admin_log_archive_status(): array
{
    $retentionDays = admin_log_archive_retention_days();
    $state = admin_log_archive_state();
    $last = is_array($state['last_result'] ?? null) ? $state['last_result'] : [];
    $archive = is_array($state['archive'] ?? null)
        ? $state['archive']
        : [];
    $jobProgress = $last
        + (array) ($state['last_segment_progress'] ?? [])
        + (array) ($archive['progress'] ?? []);
    return [
        'retention_days' => $retentionDays,
        'enabled' => $retentionDays !== 0,
        'eligible_before' => admin_log_archive_eligible_before($retentionDays),
        'next_run_at' => max(0, (int) ($state['next_run_at'] ?? 0)),
        'last_attempt_at' => (string) ($state['last_attempt_at'] ?? ''),
        'last_success_at' => (string) ($state['last_success_at'] ?? ''),
        'last_result' => $last,
        'archive' => $archive,
        'archive_catch_up' => is_array($state['archive_catch_up'] ?? null)
            ? $state['archive_catch_up']
            : (is_array($state['last_archive_catch_up'] ?? null)
                ? $state['last_archive_catch_up']
                : []),
        'job_progress' => $jobProgress,
        'phase' => (string) ($archive['phase']
            ?? $last['worker_state']
            ?? $last['reason']
            ?? ($state['orphan_cleanup']['phase'] ?? '')),
        'inventory' => admin_log_archive_cached_inventory($state),
        'catalog' => admin_log_archive_catalog_summary(
            admin_log_archive_catalog_current($state),
        ),
        'orphan_cleanup' => (array) ($state['orphan_cleanup'] ?? []),
        'completed_archive_cleanup' => (array) ($state['completed_archive_cleanup'] ?? []),
        'backlog' => admin_log_archive_maintenance_analysis(),
        'zip_available' => class_exists(ZipArchive::class),
    ];
}

/**
 * Return a concrete read-only summary of Admin log live-retention backlog.
 *
 * Archive ZIP creation and row deletion remain exclusively in
 * admin_log_archive_maintenance_run().
 *
 * @return array<string,mixed> Eligible row/day counts and configured policy.
 */
function admin_log_archive_maintenance_analysis(): array
{
    $retentionDays = admin_log_archive_retention_days();
    if ($retentionDays === 0) {
        return [
            'available' => true,
            'enabled' => false,
            'retention_days' => 0,
            'eligible_rows' => 0,
            'eligible_days' => 0,
            'oldest_date' => null,
            'has_work' => false,
        ];
    }
    if (!admin_log_schema_ready()) {
        return [
            'available' => false,
            'enabled' => true,
            'retention_days' => $retentionDays,
            'eligible_rows' => 0,
            'eligible_days' => 0,
            'oldest_date' => null,
            'has_work' => false,
            'reason' => 'schema_unavailable',
        ];
    }
    $eligibleBefore = admin_log_archive_eligible_before($retentionDays);
    if ($eligibleBefore === '') {
        return [
            'available' => true,
            'enabled' => false,
            'retention_days' => $retentionDays,
            'eligible_rows' => 0,
            'eligible_days' => 0,
            'oldest_date' => null,
            'has_work' => false,
        ];
    }
    $summary =
        \Gallery\Models\admin_log_archive_model_eligible_summary(
            $eligibleBefore,
        );
    $oldest = isset($summary['oldest_created_at'])
    && is_string($summary['oldest_created_at'])
        ? substr($summary['oldest_created_at'], 0, 10)
        : null;
    return [
        'available' => true,
        'enabled' => true,
        'retention_days' => $retentionDays,
        'eligible_before' => $eligibleBefore,
        'eligible_rows' => max(0, (int) ($summary['rows'] ?? 0)),
        'eligible_days' => max(0, (int) ($summary['days'] ?? 0)),
        'oldest_date' => $oldest,
        'has_work' => (int) ($summary['rows'] ?? 0) > 0,
    ];
}
