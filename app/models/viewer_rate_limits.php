<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/viewer_rate_limits.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns atomic persistence for viewer anti-automation rate-limit buckets.
 *
 * Responsibilities:
 *   - Serialize new-subject creation through per-bucket counter row locks
 *   - Enforce bounded subject storage while consuming attempts atomically
 *   - Reclaim stale subjects and repair bucket counters
 *   - Keep SQL/PDO transaction ownership out of viewer rate-limit services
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
 *   - Bucket names are application-owned and validated by the service before model calls.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Models;

use RuntimeException;
use Throwable;
use function Gallery\Core\db;

/**
 * Consume one bounded rate-limit cost atomically.
 *
 * @param string $bucket Application-owned rate-limit bucket identifier.
 * @param string $subjectHash Privacy-safe hash identifying the limited subject.
 * @param array{window_seconds:int,max_attempts:int,lock_seconds:int} $policy Window length, attempt threshold, and lock duration in seconds.
 * @param int $subjectCap Maximum distinct subject rows retained for this bucket.
 * @param string $now Current SQL timestamp for persistence updates.
 * @param int $nowTimestamp Current Unix timestamp used for window comparisons.
 * @param int $cost Positive admitted work units, defaulting to one request;
 *     no operation may exceed the selected policy's complete window budget.
 * @return array{allowed:bool,retry_after_seconds:int,attempts:int,reason:string} Admission decision, retry delay, attempt count, and result reason.
 * @throws \InvalidArgumentException When work cost is outside the fixed policy.
 */
function viewer_rate_limit_model_consume(
    string $bucket,
    string $subjectHash,
    array $policy,
    int $subjectCap,
    string $now,
    int $nowTimestamp,
    int $cost = 1,
): array {
    if ($cost < 1 || $cost > (int) $policy['max_attempts']) {
        throw new \InvalidArgumentException('Rate-limit cost exceeds its policy.');
    }
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $pdo->prepare(
            'INSERT INTO viewer_rate_limit_buckets (bucket, entry_count, updated_at) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE updated_at = updated_at',
        )
            ->execute([$bucket, $now]);

        $bucketStmt = $pdo->prepare(
            'SELECT entry_count FROM viewer_rate_limit_buckets WHERE bucket = ? LIMIT 1 FOR UPDATE',
        );
        $bucketStmt->execute([$bucket]);
        $entryCount = (int) $bucketStmt->fetchColumn();

        $rowStmt = $pdo->prepare(
            'SELECT * FROM viewer_rate_limits WHERE bucket = ? AND subject_hash = ? LIMIT 1',
        );
        $rowStmt->execute([$bucket, $subjectHash]);
        $row = $rowStmt->fetch();

        if (!$row && $entryCount >= $subjectCap) {
            $entryCount = viewer_rate_limit_model_cleanup_bucket_locked(
                $bucket,
                date('Y-m-d H:i:s', $nowTimestamp - 86400),
                $now,
                $entryCount,
            );
            if ($entryCount >= $subjectCap) {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return [
                    'allowed' => false,
                    'retry_after_seconds' => 60,
                    'attempts' => 0,
                    'reason' => 'storage_cap',
                ];
            }
        }

        if (!$row) {
            $pdo->prepare(
                'INSERT INTO viewer_rate_limits (bucket, subject_hash, attempts, first_attempt_at, last_attempt_at, locked_until) VALUES (?, ?, ?, ?, ?, NULL)',
            )
                ->execute([$bucket, $subjectHash, $cost, $now, $now]);
            $pdo->prepare(
                'UPDATE viewer_rate_limit_buckets SET entry_count = entry_count + 1, updated_at = ? WHERE bucket = ?',
            )
                ->execute([$now, $bucket]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return [
                'allowed' => true,
                'retry_after_seconds' => 0,
                'attempts' => $cost,
                'reason' => 'ok',
            ];
        }

        $lockedUntilTimestamp = !empty($row['locked_until'])
            ? strtotime((string) $row['locked_until'])
            : false;
        if (
            $lockedUntilTimestamp !== false
            && $lockedUntilTimestamp > $nowTimestamp
        ) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return [
                'allowed' => false,
                'retry_after_seconds' => max(
                    1,
                    $lockedUntilTimestamp - $nowTimestamp,
                ),
                'attempts' => (int) $row['attempts'],
                'reason' => 'locked',
            ];
        }

        $firstAttemptTimestamp = strtotime((string) $row['first_attempt_at']);
        if (
            $firstAttemptTimestamp === false
            || $firstAttemptTimestamp
                <= ($nowTimestamp - (int) $policy['window_seconds'])
        ) {
            $pdo->prepare(
                'UPDATE viewer_rate_limits SET attempts = ?, first_attempt_at = ?, last_attempt_at = ?, locked_until = NULL WHERE bucket = ? AND subject_hash = ?',
            )
                ->execute([$cost, $now, $now, $bucket, $subjectHash]);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return [
                'allowed' => true,
                'retry_after_seconds' => 0,
                'attempts' => $cost,
                'reason' => 'ok',
            ];
        }

        $attempts = (int) $row['attempts'] + $cost;
        $lockedUntil = $attempts > (int) $policy['max_attempts']
            ? date('Y-m-d H:i:s', $nowTimestamp + (int) $policy['lock_seconds'])
            : null;
        $pdo->prepare(
            'UPDATE viewer_rate_limits SET attempts = ?, last_attempt_at = ?, locked_until = ? WHERE bucket = ? AND subject_hash = ?',
        )
            ->execute([$attempts, $now, $lockedUntil, $bucket, $subjectHash]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return [
            'allowed' => $lockedUntil === null,
            'retry_after_seconds' => $lockedUntil === null
                ? 0
                : (int) $policy['lock_seconds'],
            'attempts' => $attempts,
            'reason' => $lockedUntil === null ? 'ok' : 'locked',
        ];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Delete stale subjects from an already locked bucket and repair its counter.
 *
 * @param string $bucket Application-owned rate-limit bucket identifier.
 * @param string $cutoff SQL timestamp before which unlocked subjects are stale.
 * @param string $now Current SQL timestamp for the bucket update.
 * @param ?int $lockedCount Previously observed counter value under the current lock, when available.
 * @return int Recounted number of subjects remaining in the bucket.
 */
function viewer_rate_limit_model_cleanup_bucket_locked(
    string $bucket,
    string $cutoff,
    string $now,
    ?int $lockedCount = null,
): int {
    $pdo = db();
    $pdo->prepare(
        'DELETE FROM viewer_rate_limits WHERE bucket = ? AND last_attempt_at < ? AND (locked_until IS NULL OR locked_until < ?)',
    )
        ->execute([$bucket, $cutoff, $now]);
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM viewer_rate_limits WHERE bucket = ?',
    );
    $countStmt->execute([$bucket]);
    $count = (int) $countStmt->fetchColumn();
    if ($count === $lockedCount) {
        return $count;
    }
    $pdo->prepare(
        'UPDATE viewer_rate_limit_buckets SET entry_count = ?, updated_at = ? WHERE bucket = ?',
    )
        ->execute([$count, $now, $bucket]);
    return $count;
}

/**
 * Lock and clean one fixed bucket in a self-owned transaction.
 *
 * @param string $bucket Application-owned rate-limit bucket identifier.
 * @param string $cutoff SQL timestamp before which unlocked subjects are stale.
 * @param string $now Current SQL timestamp for the bucket update.
 * @return int Recounted number of subjects remaining in the bucket.
 */
function viewer_rate_limit_model_cleanup_bucket(
    string $bucket,
    string $cutoff,
    string $now,
): int {
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare(
            'INSERT INTO viewer_rate_limit_buckets (bucket, entry_count, updated_at) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE updated_at = updated_at',
        )
            ->execute([$bucket, $now]);
        $stmt = $pdo->prepare(
            'SELECT entry_count FROM viewer_rate_limit_buckets WHERE bucket = ? LIMIT 1 FOR UPDATE',
        );
        $stmt->execute([$bucket]);
        $lockedCount = $stmt->fetchColumn();
        if ($lockedCount === false) {
            throw new RuntimeException(
                'Viewer rate-limit bucket could not be locked.',
            );
        }
        $count = viewer_rate_limit_model_cleanup_bucket_locked(
            $bucket,
            $cutoff,
            $now,
            (int) $lockedCount,
        );
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $count;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
