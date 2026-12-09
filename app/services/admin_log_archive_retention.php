<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_archive_retention.php
 * Module Type: Service
 * Purpose: Apply independent live-log and completed-archive retention policies.
 * Responsibilities: Normalize explicit policy settings, delete expired rows in bounded batches, and safely expire completed daily ZIPs.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use DateTimeImmutable;
use RuntimeException;
use ZipArchive;
use function Gallery\Models\admin_log_archive_model_delete_expired_live_batch;
use function Gallery\Models\admin_log_archive_model_day_has_live_rows;

require_once __DIR__ . '/admin_log_archive_segment_retention.php';

/**
 * Limit database rows deleted by one direct-expiry statement.
 * Type: int. Units: rows. Scope: one retention worker batch.
 * Consumers: direct live-log expiry.
 * Rationale: cap SQL work per bounded maintenance slice.
 */
const ADMIN_LOG_RETENTION_DELETE_BATCH = 1000;

/**
 * Bound canonical day-path probes in one ZIP-retention slice.
 * Type: int. Units: directory entries. Scope: one archive cleanup tick.
 * Consumers: incremental archive inventory and expiry.
 * Rationale: resume large archive trees over multiple scheduler slices.
 */
const ADMIN_LOG_RETENTION_ENTRY_SLICE = 256;

/**
 * Start the forward cursor at the first Unix-era supported archive day.
 * Type: string. Units: canonical calendar day.
 * Scope: initial completed archive cleanup traversal cursor.
 * Consumers: bounded day-by-day ZIP retention sweep.
 * Rationale: cover ordinary Unix-era archives without walking arbitrary directories.
 */
const ADMIN_LOG_RETENTION_CURSOR_START = '1970-01-01';

/**
 * Set the inactive fallback age for completed ZIP expiry.
 * Type: int. Units: days. Scope: completed archive cleanup fallback.
 * Consumers: missing or invalid new archive-retention setting.
 * Rationale: show a useful policy window without authorizing deletion until
 * the administrator explicitly enables completed archive cleanup.
 */
const ADMIN_LOG_ARCHIVE_RETENTION_DEFAULT_DAYS = 30;

/** Validate a canonical Gregorian YYYY-MM-DD archive identity.
 * @param string $date Candidate day string from a filename or caller.
 * @return bool True only for an exact valid calendar date.
 */
function admin_log_archive_retention_valid_date(string $date): bool
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $match) !== 1) {
        return false;
    }
    return checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
}

/** Return supported completed ZIP retention choices, with zero meaning Forever.
 * @return list<int> Supported retention periods in days.
 */
function admin_log_completed_archive_retention_options(): array
{
    return [7, 14, 30, 60, 90, 180, 0];
}

/** Normalize the completed archive retention setting.
 * @param int $days Requested retention days, or zero for Forever.
 * @return int Supported period, falling back to thirty days.
 */
function admin_log_completed_archive_retention_normalize(int $days): int
{
    return in_array($days, admin_log_completed_archive_retention_options(), true)
        ? $days
        : ADMIN_LOG_ARCHIVE_RETENTION_DEFAULT_DAYS;
}

/** Return the persisted automatic completed archive cleanup preference.
 * @return bool True when automatic cleanup is enabled; missing values fail closed.
 */
function admin_log_completed_archive_cleanup_enabled(): bool
{
    // Older installations have no explicit archive-expiry preference. Treat
    // absence as opt-out so an upgrade cannot silently begin deleting history.
    $value = app_setting('admin_log_archive_cleanup_enabled', '0');
    return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
}

/** Persist the automatic completed archive cleanup preference.
 * @param bool $enabled Whether to enable scheduled completed ZIP expiry.
 * @return bool Persisted value.
 */
function admin_log_completed_archive_set_cleanup_enabled(bool $enabled): bool
{
    set_app_setting('admin_log_archive_cleanup_enabled', $enabled ? '1' : '0');
    return $enabled;
}

/** Return the configured completed archive retention window.
 * @return int Days, or zero when completed archives are retained forever.
 */
function admin_log_completed_archive_retention_days(): int
{
    return admin_log_completed_archive_retention_normalize((int) app_setting(
        'admin_log_archive_retention_days',
        (string) ADMIN_LOG_ARCHIVE_RETENTION_DEFAULT_DAYS,
    ));
}

/** Persist a reviewed completed archive retention period.
 * @param int $days Requested period, zero for Forever.
 * @return int Persisted normalized period.
 */
function admin_log_completed_archive_set_retention_days(int $days): int
{
    $normalized = admin_log_completed_archive_retention_normalize($days);
    set_app_setting('admin_log_archive_retention_days', (string) $normalized);
    return $normalized;
}

/** Normalize the explicit live-log processing policy, failing safely to archive.
 * @return string Either archive or delete.
 */
function admin_log_archive_retention_mode(): string
{
    $mode = (string) app_setting('admin_log_retention_mode', 'archive');
    return in_array($mode, ['archive', 'delete'], true) ? $mode : 'archive';
}

/** Persist a reviewed live-log processing policy.
 * @param string $mode Requested archive or delete policy.
 * @return string Persisted normalized policy.
 */
function admin_log_archive_set_retention_mode(string $mode): string
{
    $normalized = in_array($mode, ['archive', 'delete'], true) ? $mode : 'archive';
    set_app_setting('admin_log_retention_mode', $normalized);
    return $normalized;
}

/** Delete expired live rows after rechecking explicit policy and cutoff for each batch.
 * Caller must hold the shared archive-maintenance worker lock and supply whether
 * an active archive reconciliation is protected.
 * @param DateTimeImmutable $now Current time sampled for this batch.
 * @param int $limit Maximum rows for one indexed SQL statement.
 * @param bool $reconciliationClear True only when no live reconciliation is protected; defaults true.
 * @return int Rows deleted, or zero when policy or reconciliation blocks the batch.
 */
function admin_log_archive_delete_expired_live_batch(
    DateTimeImmutable $now,
    int $limit = ADMIN_LOG_RETENTION_DELETE_BATCH,
    bool $reconciliationClear = true,
): int {
    if (admin_log_archive_retention_mode() !== 'delete'
        || !$reconciliationClear
    ) {
        return 0;
    }
    $configuredDays = (string) app_setting('admin_log_retention_days', '30');
    if (!in_array($configuredDays, ['2', '7', '30', '90'], true)) {
        return 0;
    }
    $days = (int) $configuredDays;
    // Re-read policy immediately before the destructive statement.
    if (admin_log_archive_retention_mode() !== 'delete'
        || !$reconciliationClear
    ) {
        return 0;
    }
    $currentConfiguredDays = (string) app_setting('admin_log_retention_days', '30');
    if (!in_array($currentConfiguredDays, ['2', '7', '30', '90'], true)
        || $currentConfiguredDays !== $configuredDays
    ) {
        return 0;
    }
    $currentDays = (int) $currentConfiguredDays;
    $cutoff = $now->modify('-' . $currentDays . ' days')->format('Y-m-d H:i:s');
    return admin_log_archive_model_delete_expired_live_batch($cutoff, $limit);
}

/** Return the persistent cursor file for bounded completed archive cleanup.
 * @return string Absolute cursor file path.
 */
function admin_log_archive_retention_cursor_path(): string
{
    return admin_log_archive_cache_dir() . '/admin-log-retention-cursor.txt';
}

/** Read the cleanup traversal cursor; invalid state restarts safely.
 * @return string Last relative path inspected.
 */
function admin_log_archive_retention_cursor_read(): string
{
    $path = admin_log_archive_retention_cursor_path();
    if (is_link($path) || !is_file($path)) {
        return '';
    }
    $cursor = @file_get_contents($path, false, null, 0, 32);
    $candidate = is_string($cursor) ? trim($cursor) : '';
    return admin_log_archive_retention_valid_date($candidate)
        ? $candidate
        : ADMIN_LOG_RETENTION_CURSOR_START;
}

/** Persist the bounded cleanup traversal cursor atomically.
 * @param string $cursor Next canonical day to inspect.
 * @return void
 */
function admin_log_archive_retention_cursor_write(string $cursor): void
{
    $path = admin_log_archive_retention_cursor_path();
    $temporary = $path . '.tmp';
    if (!admin_log_archive_retention_valid_date($cursor)
        || is_link($path) || is_link($temporary)
        || @file_put_contents($temporary, $cursor, LOCK_EX) !== strlen($cursor)
        || !@rename($temporary, $path)
    ) {
        throw new RuntimeException('Archive retention cursor unavailable.');
    }
}

/** Validate a legacy daily archive and return its positive completion timestamp.
 * @param string $path Candidate file under the canonical archive root.
 * @param string $date Date encoded by the canonical filename.
 * @return int|null Validated manifest completion time or legacy mtime fallback.
 */
function admin_log_archive_retention_completed_at(string $path, string $date): ?int
{
    if (!admin_log_archive_retention_valid_date($date)
        || !is_file($path) || is_link($path)
    ) {
        return null;
    }
    $stat = @lstat($path);
    if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000
        || ($stat['nlink'] ?? 0) !== 1 || ($stat['size'] ?? 0) <= 0
    ) {
        return null;
    }
    if (class_exists(ZipArchive::class)) {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) === true) {
            try {
                $manifestStat = $zip->statName('manifest.json');
                $raw = is_array($manifestStat)
                    && ($manifestStat['size'] ?? PHP_INT_MAX) <= 2048
                    ? $zip->getFromName('manifest.json')
                    : false;
                $manifest = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($manifest)
                    && ($manifest['date'] ?? null) === $date
                    && ($manifest['schema'] ?? null) === ADMIN_LOG_ARCHIVE_SCHEMA
                    && is_string($manifest['created_at'] ?? null)
                    && is_string($manifest['json_file'] ?? null)
                    && is_string($manifest['html_file'] ?? null)
                    && $zip->statName((string) $manifest['json_file']) !== false
                    && $zip->statName((string) $manifest['html_file']) !== false
                ) {
                    try {
                        $created = (new DateTimeImmutable($manifest['created_at']))->getTimestamp();
                        return max($created, (int) ($stat['mtime'] ?? 0));
                    } catch (\Throwable) {
                        return null;
                    }
                }
                return null;
            } finally {
                $zip->close();
            }
        }
        return null;
    }
    // Without ZipArchive, only a publication receipt written by the publisher
    // can prove that this daily ZIP was completed and matches its identity.
    $receiptPath = $path . '.verified.json';
    if (is_link($receiptPath) || !is_file($receiptPath)) {
        return null;
    }
    $rawReceipt = @file_get_contents($receiptPath, false, null, 0, 2049);
    $receipt = is_string($rawReceipt) && strlen($rawReceipt) <= 2048
        ? json_decode($rawReceipt, true)
        : null;
    if (!is_array($receipt)
        || ($receipt['schema'] ?? null) !== 'php-gallery-admin-log-verified-receipt-v1'
        || ($receipt['date'] ?? null) !== $date
        || ($receipt['basename'] ?? null) !== basename($path)
        || ($receipt['byte_size'] ?? null) !== (int) ($stat['size'] ?? -1)
        || ($receipt['mtime'] ?? null) !== (int) ($stat['mtime'] ?? -1)
        || ($receipt['dev'] ?? null) !== (int) ($stat['dev'] ?? -1)
        || ($receipt['inode'] ?? null) !== (int) ($stat['ino'] ?? -1)
        || !is_int($receipt['published_at'] ?? null)
        || !preg_match('/^[a-f0-9]{64}$/D', (string) ($receipt['manifest_sha256'] ?? ''))
    ) {
        return null;
    }
    return max($receipt['published_at'], (int) ($stat['mtime'] ?? 0));
}

/** Write the bounded positive publication receipt after ZIP verification.
 * @param string $zipPath Canonical published daily ZIP path.
 * @param string $date Canonical YYYY-MM-DD archive day identity.
 * @param array<string,mixed> $manifest Verified bounded archive manifest.
 * @param int $publishedAt Unix time after atomic publication.
 * @return bool True when receipt was atomically committed beside the ZIP.
 */
function admin_log_archive_retention_write_verified_receipt(
    string $zipPath,
    string $date,
    array $manifest,
    int $publishedAt,
): bool {
    $root = realpath(admin_log_archive_root_dir());
    $parent = realpath(dirname($zipPath));
    $expectedName = 'admin-logs-' . $date . '.zip';
    if ($root === false || $parent === false
        || !str_starts_with($parent . DIRECTORY_SEPARATOR, $root . DIRECTORY_SEPARATOR)
        || !admin_log_archive_retention_valid_date($date)
        || basename($zipPath) !== $expectedName || is_link($zipPath)
        || !is_file($zipPath) || ($manifest['date'] ?? null) !== $date
        || ($manifest['schema'] ?? null) !== ADMIN_LOG_ARCHIVE_SCHEMA
    ) {
        return false;
    }
    $stat = @lstat($zipPath);
    if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000
        || ($stat['nlink'] ?? 0) !== 1 || ($stat['size'] ?? 0) <= 0
    ) {
        return false;
    }
    try {
        $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $receipt = json_encode([
            'schema' => 'php-gallery-admin-log-verified-receipt-v1',
            'date' => $date,
            'basename' => $expectedName,
            'published_at' => max(0, $publishedAt),
            'byte_size' => (int) $stat['size'],
            'dev' => (int) $stat['dev'],
            'inode' => (int) $stat['ino'],
            'mtime' => (int) $stat['mtime'],
            'manifest_sha256' => hash('sha256', $manifestJson),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    } catch (\Throwable) {
        return false;
    }
    $receiptPath = $zipPath . '.verified.json';
    $temporary = $receiptPath . '.tmp';
    return !is_link($receiptPath) && !is_link($temporary)
        && @file_put_contents($temporary, $receipt . "\n", LOCK_EX) === strlen($receipt) + 1
        && @rename($temporary, $receiptPath);
}

/** Expire a bounded slice of positively identified completed legacy and segmented archives.
 * @param string $canonicalRoot Expected canonical archive root.
 * @param int $cutoff Unix completion cutoff; older archives are eligible.
 * @param float $deadline Absolute microtime deadline for this maintenance slice.
 * @param list<string> $protectedIdentities Canonical YYYY-MM-DD identities needed by reconciliation.
 * @return array{deleted_files:int,deleted_bytes:int,examined:int,next_cursor:string,done:bool} Confirmed file and byte reclamation, cursor position, and sweep completion status.
 */
function admin_log_archive_cleanup_completed_slice(
    string $canonicalRoot,
    int $cutoff,
    float $deadline,
    array $protectedIdentities = [],
): array {
    $retentionDays = admin_log_completed_archive_retention_days();
    $configuredCutoff = time() - ($retentionDays * 86400);
    if (!admin_log_completed_archive_cleanup_enabled() || $retentionDays === 0
        || $cutoff > $configuredCutoff
    ) {
        return ['deleted_files' => 0, 'deleted_bytes' => 0, 'examined' => 0, 'next_cursor' => '', 'done' => true];
    }
    $configuredRoot = admin_log_archive_root_dir();
    $protectedParent = dirname($configuredRoot);
    $realRoot = realpath($canonicalRoot);
    $configuredRealRoot = realpath($configuredRoot);
    if ($realRoot === false || $configuredRealRoot === false
        || $configuredRoot !== $configuredRealRoot
        || $canonicalRoot !== $configuredRealRoot
        || is_link($configuredRoot) || is_link($protectedParent)
        || realpath($protectedParent) !== $protectedParent
    ) {
        return ['deleted_files' => 0, 'deleted_bytes' => 0, 'examined' => 0, 'next_cursor' => '', 'done' => true];
    }
    $cursor = admin_log_archive_retention_cursor_read();
    $deletedFiles = 0;
    $deletedBytes = 0;
    $examined = 0;
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $next = $cursor;
    $done = false;
    while ($examined < ADMIN_LOG_RETENTION_ENTRY_SLICE && microtime(true) < $deadline) {
        if ($next > $today) {
            $done = true;
            $next = ADMIN_LOG_RETENTION_CURSOR_START;
            break;
        }
        $date = $next;
        $examined++;
        $next = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        if (in_array($date, $protectedIdentities, true)) {
            continue;
        }
        $year = substr($date, 0, 4);
        $month = substr($date, 5, 2);
        $monthDirectory = $realRoot . DIRECTORY_SEPARATOR . $year . DIRECTORY_SEPARATOR . $month;
        $expectedParent = $realRoot . DIRECTORY_SEPARATOR . $year . DIRECTORY_SEPARATOR . $month;
        if (is_link($monthDirectory) || !is_dir($monthDirectory)
            || realpath($monthDirectory) !== $expectedParent
        ) {
            continue;
        }
        $segmented = admin_log_archive_segment_retention_slice($date, $cutoff, $deadline);
        $deletedFiles += max(0, (int) ($segmented['deleted_files'] ?? 0));
        $deletedBytes += max(0, (int) ($segmented['deleted_bytes'] ?? 0));
        if (empty($segmented['done'])
            && in_array((string) ($segmented['reason'] ?? ''), [
                'segment_validation_progress',
                'segment_retirement_progress',
                'metadata_cleanup_progress',
            ], true)
        ) {
            $next = $date;
            break;
        }
        $absolute = $monthDirectory . DIRECTORY_SEPARATOR . 'admin-logs-' . $date . '.zip';
        $dayHasRows = admin_log_archive_model_day_has_live_rows($date);
        if ($dayHasRows !== false) {
            continue;
        }
        $completed = admin_log_archive_retention_completed_at($absolute, $date);
        if ($completed === null || $completed >= $cutoff) {
            continue;
        }
        clearstatcache(true, $absolute);
        $before = @lstat($absolute);
        if (!is_array($before) || (($before['mode'] ?? 0) & 0170000) !== 0100000
            || ($before['nlink'] ?? 0) !== 1 || is_link($absolute)
        ) {
            continue;
        }
        // Reconfirm the exact file identity immediately before unlinking it.
        clearstatcache(true, $absolute);
        $current = @lstat($absolute);
        if (!is_array($current) || is_link($absolute)
            || ($current['dev'] ?? null) !== ($before['dev'] ?? null)
            || ($current['ino'] ?? null) !== ($before['ino'] ?? null)
            || ($current['size'] ?? null) !== ($before['size'] ?? null)
            || ($current['mtime'] ?? null) !== ($before['mtime'] ?? null)
            || ($current['nlink'] ?? null) !== 1
        ) {
            continue;
        }
        clearstatcache(true, $monthDirectory);
        if (is_link($monthDirectory) || realpath($monthDirectory) !== $expectedParent) {
            continue;
        }
        if (@unlink($absolute)) {
            $deletedFiles++;
            $deletedBytes += max(0, (int) ($before['size'] ?? 0));
            $receipt = $absolute . '.verified.json';
            if (is_file($receipt) && !is_link($receipt)) {
                clearstatcache(true, $receipt);
                $receiptBefore = @lstat($receipt);
                clearstatcache(true, $receipt);
                $receiptCurrent = @lstat($receipt);
                if (is_array($receiptBefore) && is_array($receiptCurrent)
                    && ($receiptBefore['dev'] ?? null) === ($receiptCurrent['dev'] ?? null)
                    && ($receiptBefore['ino'] ?? null) === ($receiptCurrent['ino'] ?? null)
                    && ($receiptBefore['size'] ?? null) === ($receiptCurrent['size'] ?? null)
                    && !is_link($receipt) && @unlink($receipt)
                ) {
                    $deletedFiles++;
                    $deletedBytes += max(0, (int) ($receiptBefore['size'] ?? 0));
                }
            }
        }
    }
    admin_log_archive_retention_cursor_write($next);
    return ['deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'examined' => $examined, 'next_cursor' => $next, 'done' => $done];
}
