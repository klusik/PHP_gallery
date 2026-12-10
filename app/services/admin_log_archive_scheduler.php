<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_archive_scheduler.php
 * Module Type: Service
 * Purpose: Advance or reconcile one bounded part of a segmented archive.
 * Responsibilities: Join the archive worker lease, verified artifacts and deletion receipts.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use function Gallery\Core\now_sql;

/**
 * Persist all archive policies as one change under the maintenance lease.
 * @param int $liveDays Requested live retention days.
 * @param string|null $mode Requested live expiry mode, or null to keep the current mode.
 * @param bool $confirmed Whether the administrator confirmed direct deletion.
 * @param bool|null $cleanup Whether to expire completed archives, or null to keep the current setting.
 * @param int|null $archiveDays Requested completed retention days, or null to keep the current setting.
 * @return array{ok:bool,reason:string,retention_days?:int} Policy save result.
 */
function admin_log_archive_save_policy(
    int $liveDays,
    ?string $mode,
    bool $confirmed,
    ?bool $cleanup,
    ?int $archiveDays,
): array {
    $lock = admin_log_archive_acquire_lock();
    if ($lock === false) {
        return ['ok' => false, 'reason' => 'busy'];
    }
    try {
        app_settings_reset_request_cache();
        $existingMode = admin_log_archive_retention_mode();
        $mode = $mode ?? $existingMode;
        $mode = $mode === 'delete' ? 'delete' : 'archive';
        if ($mode === 'delete' && $existingMode !== 'delete' && !$confirmed) {
            return ['ok' => false, 'reason' => 'confirmation_required'];
        }
        $liveDays = admin_log_archive_normalize_retention_days($liveDays);
        $cleanup = $cleanup ?? admin_log_completed_archive_cleanup_enabled();
        $archiveDays = admin_log_completed_archive_retention_normalize(
            $archiveDays ?? admin_log_completed_archive_retention_days(),
        );
        $state = admin_log_archive_state();
        $state['next_run_at'] = 0;
        $state['retention_days'] = $liveDays;
        $state['completed_archive_cleanup']['next_scan_at'] = 0;
        set_app_settings_atomically([
            'admin_log_retention_days' => (string) $liveDays,
            'admin_log_retention_mode' => $mode,
            'admin_log_archive_cleanup_enabled' => $cleanup ? '1' : '0',
            'admin_log_archive_retention_days' => (string) $archiveDays,
        ], static function () use ($state): void {
            // Prompt reevaluation under the worker's own persisted policy.
            admin_log_archive_write_state($state);
        });
        return ['ok' => true, 'reason' => '', 'retention_days' => $liveDays];
    } finally {
        admin_log_archive_release_lock($lock);
    }
}

/**
 * Advance the completed-archive retention scan independently of live-log retention.
 * @param float $deadline Absolute microtime deadline for the current opportunity.
 * @param bool $force Whether Admin explicitly requested a maintenance opportunity.
 * @return array<string,mixed>|null Progress while retained archives still need scanning, otherwise null.
 */
function admin_log_archive_completed_cleanup(float $deadline, bool $force): ?array
{
    $days = admin_log_completed_archive_retention_days();
    if ($days === 0 || !admin_log_completed_archive_cleanup_enabled()) {
        return null;
    }
    $state = admin_log_archive_state();
    $prior = is_array($state['completed_archive_cleanup'] ?? null)
        ? $state['completed_archive_cleanup'] : [];
    if (!$force && (int) ($prior['next_scan_at'] ?? 0) > time()) {
        return null;
    }
    $root = admin_log_archive_job_canonical_root();
    if ($root === null) {
        return null;
    }
    $active = admin_log_archive_job_read_state(admin_log_archive_job_workspace());
    $protected = isset($active['date']) ? [(string) $active['date']] : [];
    $retention = admin_log_archive_cleanup_completed_slice(
        $root,
        time() - $days * ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS,
        $deadline,
        $protected,
    );
    $done = !empty($retention['done']);
    $state['completed_archive_cleanup'] = [
        'removed_files' => (int) ($prior['removed_files'] ?? 0) + $retention['deleted_files'],
        'removed_bytes' => (int) ($prior['removed_bytes'] ?? 0) + $retention['deleted_bytes'],
        'last_cleanup_at' => $retention['deleted_files'] > 0 ? now_sql() : ($prior['last_cleanup_at'] ?? null),
        'next_scan_at' => $done ? time() + ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS : 0,
    ];
    admin_log_archive_write_state($state);
    return $done ? null : [
        'ok' => true, 'busy' => false, 'enabled' => true,
        'has_more' => true, 'reason' => 'completed_archive_cleanup_progress',
    ];
}

/**
 * Advance or reconcile one segmented daily archive while holding the archive lease.
 * @param array<string,mixed> $snapshot Captured day metadata, or the published day's date.
 * @param float $deadline Absolute microtime deadline for the current opportunity.
 * @return array<string,mixed> Progress with phase, date, bounded counters and safe reason.
 */
function admin_log_archive_segmented_slice(array $snapshot, float $deadline): array
{
    $date = (string) $snapshot['date'];
    $published = admin_log_archive_job_published_index($date);
    if (empty($published['ok'])) {
        if (($published['reason'] ?? '') !== 'index_missing') {
            return ['ok' => false, 'has_more' => true, 'reason' => 'archive_index_invalid'];
        }
        $admission = admin_log_archive_job_begin_or_resume($snapshot);
        if (empty($admission['ok'])) {
            return [
                'ok' => false,
                'has_more' => true,
                'reason' => (string) ($admission['reason'] ?? 'archive_job_blocked'),
            ];
        }
        $state = admin_log_archive_state();
        $attempt = $state['segment_attempt'] ?? [];
        $retryAt = (int) ($attempt['retry_not_before'] ?? 0);
        if (($attempt['date'] ?? null) === $date && $retryAt > time()) {
            $workspace = admin_log_archive_job_prepare_policy_change('preserve');
            if (empty($workspace['ok'])) {
                return [
                    'ok' => false, 'has_more' => true, 'archive_date' => $date,
                    'reason' => (string) $workspace['safe_reason'],
                ];
            }
            return [
                'ok' => true, 'has_more' => true, 'busy' => true,
                'reason' => 'previous_attempt_cooldown', 'next_run_at' => $retryAt,
                'archive_date' => $date,
                'confirmed_rows' => (int) ($workspace['confirmed_rows'] ?? 0),
                'verified_rows' => (int) ($workspace['verified_rows'] ?? 0),
                'active_work_bytes' => (int) ($workspace['active_bytes'] ?? 0),
            ];
        }
        $state['segment_attempt'] = [
            'date' => $date,
            'last_log_id' => (int) ($snapshot['last_log_id'] ?? 0),
            'started_at' => time(),
            'retry_not_before' => time() + ADMIN_LOG_ARCHIVE_CRASH_RETRY_SECONDS,
        ];
        admin_log_archive_write_state($state);
        $step = admin_log_archive_job_run_slice(['deadline' => $deadline]);
        $state = admin_log_archive_state();
        unset($state['segment_attempt']);
        admin_log_archive_write_state($state);
        return [
            'ok' => !empty($step['ok']),
            'has_more' => true,
            'reason' => (string) ($step['safe_reason'] ?? 'archive_job_progress'),
            'archive_date' => $date,
            'worker_state' => (string) ($step['worker_state'] ?? ''),
            'published_at' => (string) (
                $step['archive']['index']['published_at'] ?? ''
            ),
            'confirmed_rows' => (int) ($step['confirmed_rows'] ?? 0),
            'verified_rows' => (int) ($step['verified_rows'] ?? 0),
            'publication_hash_cursor' => max(
                0,
                (int) ($step['publication_hash_cursor'] ?? 0),
            ),
            'total_rows' => (int) ($snapshot['row_count'] ?? 0),
            'active_work_bytes' => empty($step['published']) ? (int) ($step['capped_bytes'] ?? 0) : 0,
            'archive_created' => !empty($step['published']),
            'published_segment_count' => count($step['archive']['index']['segments'] ?? []),
            'published_zip_bytes' => empty($step['published']) ? 0 : (int) ($step['capped_bytes'] ?? 0),
        ];
    }

    $index = $published['index'];
    $directory = (string) $published['path'];
    $state = admin_log_archive_state();
    $attempt = is_array($state['segment_attempt'] ?? null)
        ? $state['segment_attempt']
        : [];
    $attemptStartedAt = max(0, (int) ($attempt['started_at'] ?? 0));
    $indexPublishedAt = (string) ($index['published_at'] ?? '');
    $indexPublishedTimestamp = strtotime($indexPublishedAt);
    $recoveredPublication = ($attempt['date'] ?? null) === $date
        && $attemptStartedAt > 0
        && is_int($indexPublishedTimestamp)
        && $indexPublishedTimestamp >= $attemptStartedAt;
    foreach (['checkpoint.json', '.worker.lock'] as $name) {
        if (!admin_log_archive_job_safe_unlink($directory, $directory . DIRECTORY_SEPARATOR . $name, $name)) {
            return [
                'ok' => false, 'has_more' => true, 'reason' => 'published_workspace_cleanup_blocked',
                'archive_date' => $date,
            ];
        }
    }

    $state = admin_log_archive_state();
    $progress = $state['segment_cleanup'] ?? [];
    $part = ($progress['date'] ?? null) === $date
        ? max(1, (int) ($progress['next_part'] ?? 1)) : 1;
    $partCount = count($index['segments'] ?? []);
    $confirmedDeleted = (int) ($published['cleanup']['confirmed_deleted_rows'] ?? 0);
    if ($part <= $partCount && microtime(true) < $deadline) {
        // Keep this day discoverable even if a process stops after deleting
        // the last live row and before recording its reconciliation receipt.
        $state['segment_cleanup'] = ['date' => $date, 'next_part' => $part, 'complete' => false];
        admin_log_archive_write_state($state);
        $cleanup = admin_log_archive_job_delete_published_segment($date, $part);
        if (empty($cleanup['ok'])) {
            return [
                'ok' => false,
                'has_more' => true,
                'reason' => 'segment_cleanup_blocked',
                'archive_date' => $date,
            ];
        }
        $confirmedDeleted = (int) ($cleanup['confirmed_deleted_rows'] ?? $confirmedDeleted);
        $part++;
        $state['segment_cleanup'] = [
            'date' => $date, 'next_part' => $part, 'complete' => $part > $partCount,
        ];
        admin_log_archive_write_state($state);
    }
    $reconciled = 0;
    foreach (array_slice($index['segments'], 0, $part - 1) as $segment) {
        $reconciled += (int) $segment['row_count'];
    }
    return [
        'ok' => true,
        'has_more' => true,
        'reason' => $part <= $partCount ? 'segment_cleanup_progress' : 'segment_cleanup_complete',
        'archive_date' => $date,
        'worker_state' => 'published',
        'published_at' => $indexPublishedAt,
        'archive_recovered_publication' => $recoveredPublication,
        'archive_attempt_started_at' => $recoveredPublication
            ? $attemptStartedAt
            : 0,
        'confirmed_rows' => (int) ($index['row_count'] ?? 0),
        'reconciled_rows' => $reconciled,
        'confirmed_deleted_rows' => $confirmedDeleted,
        'total_rows' => (int) ($index['row_count'] ?? 0),
        'cleanup_complete' => $part > $partCount,
    ];
}
