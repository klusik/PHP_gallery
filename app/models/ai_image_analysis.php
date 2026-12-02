<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/ai_image_analysis.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns AI image-analysis queue and metadata persistence.
 *
 * Responsibilities:
 *   - Insert missing queue jobs and release expired leases
 *   - Claim one job atomically with row locking and compare-and-set state changes
 *   - Validate and atomically update live worker claims
 *   - Persist successful metadata and retry/failure state atomically
 *   - Support bounded gallery reprocess and read-only metadata inspection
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
 *   - Token generation, hashing, retry policy, provider logic, and filesystem access remain services.
 */

declare(strict_types=1);

namespace Gallery\Models;

use PDO;
use PDOException;
use Throwable;
use function Gallery\Core\db;
use function Gallery\Core\now_sql;

/**
 * Insert missing queue jobs for one gallery and model generation.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $modelName Model name.
 * @param string $modelVersion Model version.
 * @param int $limit Maximum inserted candidates.
 * @param string $now Current SQL timestamp.
 * @param ?PDO $pdo Optional active transaction connection.
 * @return int Number of inserted jobs.
 */
function ai_image_analysis_model_enqueue_missing_jobs(
    int $galleryId,
    string $modelName,
    string $modelVersion,
    int $limit,
    string $now,
    ?PDO $pdo = null,
): int {
    $limit = max(1, min(100, $limit));
    $sql = "INSERT IGNORE INTO image_ai_analysis_jobs (
            gallery_id, image_id, job_key, model_name, model_version,
            source_checksum_sha256, source_file_size, source_modified_at,
            state, attempt_count, available_at, created_at, updated_at
        )
        SELECT
            i.gallery_id,
            i.id,
            SHA2(CONCAT_WS('|', i.id, ?, ?, COALESCE(i.checksum_sha256, ''), COALESCE(i.file_size, ''), COALESCE(i.modified_at, '')), 256),
            ?, ?, i.checksum_sha256, i.file_size, i.modified_at,
            'queued', 0, ?, ?, ?
        FROM images i
        LEFT JOIN image_ai_metadata m
               ON m.image_id = i.id
              AND m.model_name = ?
              AND m.model_version = ?
              AND (m.source_checksum_sha256 <=> i.checksum_sha256)
              AND (m.source_file_size <=> i.file_size)
              AND (m.source_modified_at <=> i.modified_at)
        WHERE i.gallery_id = ?
          AND m.id IS NULL
          AND NOT EXISTS (
              SELECT 1
              FROM image_ai_analysis_jobs j
              WHERE j.image_id = i.id
                AND j.model_name = ?
                AND j.model_version = ?
                AND (j.source_checksum_sha256 <=> i.checksum_sha256)
                AND (j.source_file_size <=> i.file_size)
                AND (j.source_modified_at <=> i.modified_at)
                AND j.state IN ('queued', 'claimed', 'failed')
          )
        ORDER BY i.updated_at ASC, i.id ASC
        LIMIT " . $limit;
    $stmt = ($pdo ?? db())->prepare($sql);
    $stmt->execute([
        $modelName,
        $modelVersion,
        $modelName,
        $modelVersion,
        $now,
        $now,
        $now,
        $modelName,
        $modelVersion,
        $galleryId,
        $modelName,
        $modelVersion,
    ]);
    return max(0, (int) $stmt->rowCount());
}

/**
 * Release expired claimed jobs for one gallery.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $now Current SQL timestamp.
 * @return int Number of released jobs.
 */
function ai_image_analysis_model_release_expired_claims(
    int $galleryId,
    string $now,
): int {
    $stmt = db()->prepare(
        "UPDATE image_ai_analysis_jobs
        SET state = 'queued', claim_owner = NULL, claim_token_hash = NULL,
            claim_expires_at = NULL, progress_message = 'Lease expired before completion.', updated_at = ?
        WHERE gallery_id = ? AND state = 'claimed'
          AND claim_expires_at IS NOT NULL AND claim_expires_at < ?",
    );
    $stmt->execute([$now, $galleryId, $now]);
    return max(0, (int) $stmt->rowCount());
}

/**
 * Atomically claim one eligible queue job.
 *
 * @param int $galleryId Gallery identifier.
 * @param string $modelName Model name.
 * @param string $modelVersion Model version.
 * @param string $workerId Normalized worker identifier.
 * @param string $claimTokenHash Hash of the raw claim token.
 * @param string $now Current SQL timestamp.
 * @param string $claimUntil Lease expiry timestamp.
 * @return ?int Claimed job identifier, or null when no eligible work exists.
 */
function ai_image_analysis_model_claim_next_job(
    int $galleryId,
    string $modelName,
    string $modelVersion,
    string $workerId,
    string $claimTokenHash,
    string $now,
    string $claimUntil,
): ?int {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $release = $pdo->prepare(
            "UPDATE image_ai_analysis_jobs
            SET state = 'queued', claim_owner = NULL, claim_token_hash = NULL,
                claim_expires_at = NULL, progress_message = 'Lease expired before completion.', updated_at = ?
            WHERE gallery_id = ? AND state = 'claimed'
              AND claim_expires_at IS NOT NULL AND claim_expires_at < ?",
        );
        $release->execute([$now, $galleryId, $now]);

        $stmt = $pdo->prepare("SELECT j.*
            FROM image_ai_analysis_jobs j
            WHERE j.gallery_id = ?
              AND j.model_name = ?
              AND j.model_version = ?
              AND j.state = 'queued'
              AND (j.available_at IS NULL OR j.available_at <= ?)
            ORDER BY j.attempt_count ASC, j.created_at ASC, j.id ASC
            LIMIT 1
            FOR UPDATE");
        $stmt->execute([$galleryId, $modelName, $modelVersion, $now]);
        $job = $stmt->fetch();
        if (!is_array($job)) {
            $pdo->commit();
            return null;
        }

        $update = $pdo->prepare("UPDATE image_ai_analysis_jobs
            SET state = 'claimed', claim_owner = ?, claim_token_hash = ?, claim_expires_at = ?,
                claimed_at = ?, heartbeat_at = ?, progress_percent = 0,
                progress_message = 'Claimed by worker.', attempt_count = attempt_count + 1, updated_at = ?
            WHERE id = ? AND state = 'queued'");
        $update->execute([
            $workerId,
            $claimTokenHash,
            $claimUntil,
            $now,
            $now,
            $now,
            (int) $job['id'],
        ]);
        if ($update->rowCount() < 1) {
            $pdo->rollBack();
            return null;
        }
        $pdo->commit();
        return (int) $job['id'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Lock and advance one upload key's monotonic admission clock.
 *
 * The floor survives attempt-row pruning and PHP clock rollback. It is scoped
 * per upload key, so unrelated galleries and clients do not serialize.
 *
 * @param PDO $pdo Active recovery transaction connection.
 * @param int $uploadTokenId Exact authenticated upload-key row identifier.
 * @param int $admissionSeconds Maximum first-admission age.
 * @param bool $advance Whether to persist the current admission floor.
 * @param ?int $wallTimeOverride Historical clock sample for deterministic fixtures; production callers omit it.
 * @return array{server_time:int,admission_floor_epoch:int} Logical server clock and durable lower admission bound.
 */
function ai_image_analysis_model_claim_recovery_clock(
    PDO $pdo,
    int $uploadTokenId,
    int $admissionSeconds,
    bool $advance,
    ?int $wallTimeOverride = null,
): array {
    $wallTime = $wallTimeOverride ?? time();
    $floor = 0;
    if ($advance) {
        $now = date('Y-m-d H:i:s', $wallTime);
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO image_ai_claim_recovery_clocks '
                . '(upload_token_id, admission_floor_epoch, updated_at) '
                . 'VALUES (?, 0, ?)',
        );
        $insert->execute([$uploadTokenId, $now]);
        $clock = $pdo->prepare(
            'SELECT admission_floor_epoch '
                . 'FROM image_ai_claim_recovery_clocks '
                . 'WHERE upload_token_id = ? LIMIT 1 FOR UPDATE',
        );
    } else {
        $clock = $pdo->prepare(
            'SELECT admission_floor_epoch '
                . 'FROM image_ai_claim_recovery_clocks '
                . 'WHERE upload_token_id = ? LIMIT 1 FOR UPDATE',
        );
    }
    $clock->execute([$uploadTokenId]);
    $storedFloor = $clock->fetchColumn();
    if ($storedFloor !== false) {
        $floor = (int) $storedFloor;
    } elseif ($advance) {
        throw new RuntimeException(
            'AI claim recovery clock could not be established for this key.',
        );
    }
    $logicalTime = max($wallTime, $floor + $admissionSeconds);
    $nextFloor = max($floor, $logicalTime - $admissionSeconds);
    if ($advance && $nextFloor > $floor) {
        $update = $pdo->prepare(
            'UPDATE image_ai_claim_recovery_clocks '
                . 'SET admission_floor_epoch = ?, updated_at = ? '
                . 'WHERE upload_token_id = ?',
        );
        $update->execute([
            $nextFloor,
            date('Y-m-d H:i:s', $wallTime),
            $uploadTokenId,
        ]);
    }

    return [
        'server_time' => $logicalTime,
        'admission_floor_epoch' => $nextFloor,
    ];
}

/**
 * Read the monotonic logical server time for one upload key.
 *
 * The model owns the database connection; the read takes no write authority
 * and does not advance the persisted admission floor.
 *
 * @param int $uploadTokenId Exact authenticated upload-key row identifier.
 * @param int $admissionSeconds Maximum first-admission age.
 * @return int Logical server time derived from the durable per-key floor.
 */
function ai_image_analysis_model_claim_recovery_server_time(
    int $uploadTokenId,
    int $admissionSeconds,
): int {
    $clock = ai_image_analysis_model_claim_recovery_clock(
        db(),
        $uploadTokenId,
        $admissionSeconds,
        false,
    );

    return $clock['server_time'];
}

/**
 * Claim one job idempotently for a scoped client recovery attempt.
 *
 * The unique attempt row is inserted before queue selection in the same
 * transaction. An empty result is retained too, so a replay cannot claim work
 * that appeared after the original request.
 *
 * @param int $galleryId Gallery authorized by the upload key.
 * @param int $uploadTokenId Exact authenticated upload-key row identifier.
 * @param string $workerId Normalized worker identifier.
 * @param string $modelName Normalized model name.
 * @param string $modelVersion Normalized model version.
 * @param int $leaseSeconds Requested lease duration.
 * @param string $attemptHash SHA-256 hash of the non-secret attempt ID.
 * @param string $claimTokenHash SHA-256 hash of the derived claim token.
 * @param int $attemptEpoch Server-time seconds embedded in the attempt ID.
 * @param int $admissionSeconds Maximum first-admission age.
 * @param int $terminalRetentionSeconds Retention after claim/terminal expiry.
 * @param int $enqueueLimit Maximum missing jobs to materialize in this claim transaction.
 * @return array{state:string,job_id:?int,lease_seconds:int,claim_token_hash:string,job:?array<string,mixed>,server_time:int} Exact persisted attempt outcome, verified job snapshot, and logical server clock.
 */
function ai_image_analysis_model_claim_next_job_with_attempt(
    int $galleryId,
    int $uploadTokenId,
    string $workerId,
    string $modelName,
    string $modelVersion,
    int $leaseSeconds,
    string $attemptHash,
    string $claimTokenHash,
    int $attemptEpoch,
    int $admissionSeconds,
    int $terminalRetentionSeconds,
    int $enqueueLimit,
): array {
    $pdo = db();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        $tokenLock = $pdo->prepare(
            'SELECT id FROM gallery_upload_tokens '
                . 'WHERE id = ? AND gallery_id = ? AND active = 1 '
                . 'AND revoked_at IS NULL LIMIT 1 FOR UPDATE',
        );
        $tokenLock->execute([$uploadTokenId, $galleryId]);
        if ($tokenLock->fetchColumn() === false) {
            $pdo->rollBack();
            return [
                'state' => 'rejected',
                'job_id' => null,
                'lease_seconds' => $leaseSeconds,
                'claim_token_hash' => $claimTokenHash,
                'job' => null,
                'server_time' => time(),
            ];
        }
        $clock = ai_image_analysis_model_claim_recovery_clock(
            $pdo,
            $uploadTokenId,
            $admissionSeconds,
            true,
        );
        $now = now_sql();
        $pdo->prepare('DELETE FROM image_ai_claim_attempts '
            . 'WHERE upload_token_id = ? AND retain_until < ?')
            ->execute([$uploadTokenId, $now]);

        $insert = $pdo->prepare("INSERT IGNORE INTO image_ai_claim_attempts (
            attempt_hash, upload_token_id, gallery_id, worker_id, model_name,
            model_version, lease_seconds, job_id, claim_token_hash, state,
            retain_until, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 'pending', ?, ?, ?)");
        $insert->execute([
            $attemptHash,
            $uploadTokenId,
            $galleryId,
            $workerId,
            $modelName,
            $modelVersion,
            $leaseSeconds,
            $claimTokenHash,
            $now,
            $now,
            $now,
        ]);
        if ($insert->rowCount() < 1) {
            $attemptQuery = $pdo->prepare(
                'SELECT * FROM image_ai_claim_attempts '
                    . 'WHERE attempt_hash = ? LIMIT 1 FOR UPDATE',
            );
            $attemptQuery->execute([$attemptHash]);
            $attempt = $attemptQuery->fetch();
            if (!is_array($attempt)) {
                $pdo->rollBack();
                return [
                    'state' => 'unknown',
                    'job_id' => null,
                    'lease_seconds' => $leaseSeconds,
                    'claim_token_hash' => $claimTokenHash,
                    'job' => null,
                    'server_time' => $clock['server_time'],
                ];
            }
            if (!ai_image_analysis_model_attempt_scope_matches(
                $attempt,
                $uploadTokenId,
                $galleryId,
                $workerId,
                $modelName,
                $modelVersion,
                $leaseSeconds,
                $claimTokenHash,
            )) {
                $pdo->rollBack();
                return [
                    'state' => 'scope_mismatch',
                    'job_id' => null,
                    'lease_seconds' => $leaseSeconds,
                    'claim_token_hash' => $claimTokenHash,
                    'job' => null,
                    'server_time' => $clock['server_time'],
                ];
            }
            $result = ai_image_analysis_model_attempt_result(
                $pdo,
                $attempt,
                $now,
            );
            $result['server_time'] = $clock['server_time'];
            $pdo->commit();
            return $result;
        }

        $attemptId = $pdo->lastInsertId();
        if (
            $attemptEpoch < $clock['admission_floor_epoch']
            || !ai_image_analysis_model_attempt_epoch_is_admissible(
            $attemptEpoch,
            $clock['server_time'],
            $admissionSeconds,
            )
        ) {
            $pdo->prepare(
                'DELETE FROM image_ai_claim_attempts WHERE id = ?',
            )->execute([(int) $attemptId]);
            $pdo->commit();
            return [
                'state' => 'rejected',
                'job_id' => null,
                'lease_seconds' => $leaseSeconds,
                'claim_token_hash' => $claimTokenHash,
                'job' => null,
                'server_time' => $clock['server_time'],
            ];
        }

        $admittedAt = time();
        $now = date('Y-m-d H:i:s', $admittedAt);
        $claimUntil = date(
            'Y-m-d H:i:s',
            $admittedAt + $leaseSeconds,
        );

        ai_image_analysis_model_enqueue_missing_jobs(
            $galleryId,
            $modelName,
            $modelVersion,
            $enqueueLimit,
            $now,
            $pdo,
        );
        $release = $pdo->prepare(
            "UPDATE image_ai_analysis_jobs
            SET state = 'queued', claim_owner = NULL, claim_token_hash = NULL,
                claim_expires_at = NULL,
                progress_message = 'Lease expired before completion.', updated_at = ?
            WHERE gallery_id = ? AND state = 'claimed'
              AND claim_expires_at IS NOT NULL AND claim_expires_at < ?",
        );
        $release->execute([$now, $galleryId, $now]);

        $queue = $pdo->prepare("SELECT j.*
            FROM image_ai_analysis_jobs j
            WHERE j.gallery_id = ?
              AND j.model_name = ?
              AND j.model_version = ?
              AND j.state = 'queued'
              AND (j.available_at IS NULL OR j.available_at <= ?)
            ORDER BY j.attempt_count ASC, j.created_at ASC, j.id ASC
            LIMIT 1 FOR UPDATE");
        $queue->execute([$galleryId, $modelName, $modelVersion, $now]);
        $job = $queue->fetch();
        if (!is_array($job)) {
            $emptyUntil = date(
                'Y-m-d H:i:s',
                $clock['server_time'] + $admissionSeconds,
            );
            $empty = $pdo->prepare("UPDATE image_ai_claim_attempts
                SET state = 'empty', retain_until = ?, updated_at = ?
                WHERE id = ? AND state = 'pending'");
            $empty->execute([$emptyUntil, $now, (int) $attemptId]);
            $pdo->commit();
            return [
                'state' => 'empty',
                'job_id' => null,
                'lease_seconds' => $leaseSeconds,
                'claim_token_hash' => $claimTokenHash,
                'job' => null,
                'server_time' => $clock['server_time'],
            ];
        }

        $claim = $pdo->prepare("UPDATE image_ai_analysis_jobs
            SET state = 'claimed', claim_owner = ?, claim_token_hash = ?,
                claim_expires_at = ?, claimed_at = ?, heartbeat_at = ?,
                progress_percent = 0, progress_message = 'Claimed by worker.',
                attempt_count = attempt_count + 1, updated_at = ?
            WHERE id = ? AND state = 'queued'");
        $claim->execute([
            $workerId,
            $claimTokenHash,
            $claimUntil,
            $now,
            $now,
            $now,
            (int) $job['id'],
        ]);
        if ($claim->rowCount() < 1) {
            $pdo->rollBack();
            return [
                'state' => 'unknown',
                'job_id' => null,
                'lease_seconds' => $leaseSeconds,
                'claim_token_hash' => $claimTokenHash,
                'job' => null,
                'server_time' => $clock['server_time'],
            ];
        }

        $retainUntil = date(
            'Y-m-d H:i:s',
            max(
                $admittedAt + $terminalRetentionSeconds,
                strtotime($claimUntil) + $terminalRetentionSeconds,
                $clock['server_time'] + $admissionSeconds,
                $attemptEpoch + $admissionSeconds,
            ),
        );
        $record = $pdo->prepare("UPDATE image_ai_claim_attempts
            SET state = 'claimed', job_id = ?, retain_until = ?, updated_at = ?
            WHERE id = ? AND state = 'pending'");
        $record->execute([
            (int) $job['id'],
            $retainUntil,
            $now,
            (int) $attemptId,
        ]);
        $job['state'] = 'claimed';
        $job['claim_owner'] = $workerId;
        $job['claim_token_hash'] = $claimTokenHash;
        $job['claim_expires_at'] = $claimUntil;
        $job['claimed_at'] = $now;
        $job['heartbeat_at'] = $now;
        $job['progress_percent'] = 0;
        $job['progress_message'] = 'Claimed by worker.';
        $job['attempt_count'] = (int) $job['attempt_count'] + 1;
        $job['updated_at'] = $now;
        $pdo->commit();
        return [
            'state' => 'claimed',
            'job_id' => (int) $job['id'],
            'lease_seconds' => $leaseSeconds,
            'claim_token_hash' => $claimTokenHash,
            'job' => $job,
            'server_time' => $clock['server_time'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Read or safely reject one attempt under its unique-key admission fence.
 *
 * @param int $uploadTokenId Exact authenticated upload-key row identifier.
 * @param int $galleryId Gallery authorized by the upload key.
 * @param string $workerId Normalized worker identifier.
 * @param string $modelName Normalized model name.
 * @param string $modelVersion Normalized model version.
 * @param string $attemptHash SHA-256 hash of the non-secret attempt ID.
 * @param string $claimTokenHash SHA-256 hash of the derived claim token.
 * @param int $attemptEpoch Server-time seconds embedded in the attempt ID.
 * @param int $admissionSeconds Maximum first-admission age.
 * @return array{state:string,job_id:?int,lease_seconds:int,claim_token_hash:string,job:?array<string,mixed>,server_time:int} Exact persisted attempt and verified job snapshot.
 */
function ai_image_analysis_model_claim_attempt_status(
    int $uploadTokenId,
    int $galleryId,
    string $workerId,
    string $modelName,
    string $modelVersion,
    string $attemptHash,
    string $claimTokenHash,
    int $attemptEpoch,
    int $admissionSeconds,
): array {
    $pdo = db();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->beginTransaction();
    try {
        $tokenLock = $pdo->prepare(
            'SELECT id FROM gallery_upload_tokens '
                . 'WHERE id = ? AND gallery_id = ? AND active = 1 '
                . 'AND revoked_at IS NULL LIMIT 1 FOR UPDATE',
        );
        $tokenLock->execute([$uploadTokenId, $galleryId]);
        if ($tokenLock->fetchColumn() === false) {
            $pdo->rollBack();
            return [
                'state' => 'rejected',
                'job_id' => null,
                'lease_seconds' => 0,
                'claim_token_hash' => '',
                'job' => null,
                'server_time' => time(),
            ];
        }
        $clock = ai_image_analysis_model_claim_recovery_clock(
            $pdo,
            $uploadTokenId,
            $admissionSeconds,
            true,
        );
        $now = now_sql();
        $pdo->prepare('DELETE FROM image_ai_claim_attempts '
            . 'WHERE upload_token_id = ? AND retain_until < ?')
            ->execute([$uploadTokenId, $now]);
        $attemptQuery = $pdo->prepare(
            'SELECT * FROM image_ai_claim_attempts '
                . 'WHERE attempt_hash = ? LIMIT 1',
        );
        $attemptQuery->execute([$attemptHash]);
        $attempt = $attemptQuery->fetch();
        if (is_array($attempt)) {
            $lock = $pdo->prepare(
                'SELECT * FROM image_ai_claim_attempts '
                    . 'WHERE id = ? LIMIT 1 FOR UPDATE',
            );
            $lock->execute([(int) $attempt['id']]);
            $lockedAttempt = $lock->fetch();
            if (!is_array($lockedAttempt)) {
                $attempt = null;
            } else {
                $attempt = $lockedAttempt;
                $now = now_sql();
            }
        }
        if (is_array($attempt)) {
            if (!ai_image_analysis_model_attempt_scope_matches(
                $attempt,
                $uploadTokenId,
                $galleryId,
                $workerId,
                $modelName,
                $modelVersion,
                (int) $attempt['lease_seconds'],
                $claimTokenHash,
            )) {
                $pdo->rollBack();
                return [
                    'state' => 'scope_mismatch',
                    'job_id' => null,
                    'lease_seconds' => 0,
                    'claim_token_hash' => '',
                    'job' => null,
                    'server_time' => $clock['server_time'],
                ];
            }
            $result = ai_image_analysis_model_attempt_result(
                $pdo,
                $attempt,
                $now,
            );
            if (
                $result['state'] !== 'claimed'
                && (string) $attempt['retain_until'] < $now
            ) {
                $pdo->commit();
                return [
                    'state' => 'rejected',
                    'job_id' => null,
                    'lease_seconds' => 0,
                    'claim_token_hash' => '',
                    'job' => null,
                    'server_time' => $clock['server_time'],
                ];
            }
            $result['server_time'] = $clock['server_time'];
            $pdo->commit();
            return $result;
        }

        // Insert under the same unique key used by claims, then check age only
        // after acquiring the fence. This serializes stale rejection against a
        // claim that began before the cutoff without retaining stale tombstones.
        $fence = $pdo->prepare("INSERT IGNORE INTO image_ai_claim_attempts (
            attempt_hash, upload_token_id, gallery_id, worker_id, model_name,
            model_version, lease_seconds, job_id, claim_token_hash, state,
            retain_until, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, 0, NULL, ?, 'pending', ?, ?, ?)");
        $fence->execute([
            $attemptHash,
            $uploadTokenId,
            $galleryId,
            $workerId,
            $modelName,
            $modelVersion,
            $claimTokenHash,
            $now,
            $now,
            $now,
        ]);
        if ($fence->rowCount() < 1) {
            $attemptQuery = $pdo->prepare(
                'SELECT * FROM image_ai_claim_attempts '
                    . 'WHERE attempt_hash = ? LIMIT 1 FOR UPDATE',
            );
            $attemptQuery->execute([$attemptHash]);
            $attempt = $attemptQuery->fetch();
            if (is_array($attempt)) {
                if (!ai_image_analysis_model_attempt_scope_matches(
                    $attempt,
                    $uploadTokenId,
                    $galleryId,
                    $workerId,
                    $modelName,
                    $modelVersion,
                    (int) $attempt['lease_seconds'],
                    $claimTokenHash,
                )) {
                    $pdo->rollBack();
                    return [
                        'state' => 'scope_mismatch',
                        'job_id' => null,
                        'lease_seconds' => 0,
                        'claim_token_hash' => '',
                        'job' => null,
                        'server_time' => $clock['server_time'],
                    ];
                }
                $now = now_sql();
                $result = ai_image_analysis_model_attempt_result(
                    $pdo,
                    $attempt,
                    $now,
                );
                if (
                    $result['state'] === 'claimed'
                    || (string) $attempt['retain_until'] >= $now
                ) {
                    $result['server_time'] = $clock['server_time'];
                    $pdo->commit();
                    return $result;
                }
            }
            $pdo->rollBack();
            return [
                'state' => 'rejected',
                'job_id' => null,
                'lease_seconds' => 0,
                'claim_token_hash' => '',
                'job' => null,
                'server_time' => $clock['server_time'],
            ];
        }

        $admissible = $attemptEpoch >= $clock['admission_floor_epoch']
            && ai_image_analysis_model_attempt_epoch_is_admissible(
            $attemptEpoch,
            $clock['server_time'],
            $admissionSeconds,
        );
        $pdo->prepare(
            "DELETE FROM image_ai_claim_attempts WHERE attempt_hash = ? "
                . "AND upload_token_id = ? AND lease_seconds = 0 "
                . "AND state = 'pending'",
        )->execute([$attemptHash, $uploadTokenId]);
        $pdo->commit();
        return [
            'state' => $admissible ? 'unknown' : 'rejected',
            'job_id' => null,
            'lease_seconds' => 0,
            'claim_token_hash' => '',
            'job' => null,
            'server_time' => $clock['server_time'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Check whether one persisted attempt row matches the authenticated request.
 *
 * @param array<string,mixed> $attempt Stored claim-attempt row.
 * @param int $uploadTokenId Exact authenticated upload-key row identifier.
 * @param int $galleryId Gallery authorized by the upload key.
 * @param string $workerId Normalized worker identifier.
 * @param string $modelName Normalized model name.
 * @param string $modelVersion Normalized model version.
 * @param int $leaseSeconds Requested lease duration.
 * @param string $claimTokenHash SHA-256 hash of the derived claim token.
 * @return bool True when all persisted attempt scope fields match.
 */
function ai_image_analysis_model_attempt_scope_matches(
    array $attempt,
    int $uploadTokenId,
    int $galleryId,
    string $workerId,
    string $modelName,
    string $modelVersion,
    int $leaseSeconds,
    string $claimTokenHash,
): bool {
    return (int) ($attempt['upload_token_id'] ?? 0) === $uploadTokenId
        && (int) ($attempt['gallery_id'] ?? 0) === $galleryId
        && (string) ($attempt['worker_id'] ?? '') === $workerId
        && (string) ($attempt['model_name'] ?? '') === $modelName
        && (string) ($attempt['model_version'] ?? '') === $modelVersion
        && (int) ($attempt['lease_seconds'] ?? -1) === $leaseSeconds
        && hash_equals(
            (string) ($attempt['claim_token_hash'] ?? ''),
            $claimTokenHash,
        );
}

/**
 * Resolve one attempt row without locking its queue job in reverse lock order.
 *
 * @param PDO $pdo Active transaction connection.
 * @param array<string,mixed> $attempt Stored claim-attempt row.
 * @param string $now Current SQL timestamp.
 * @return array{state:string,job_id:?int,lease_seconds:int,claim_token_hash:string} Resolved state and internal claim metadata.
 */
function ai_image_analysis_model_attempt_result(
    PDO $pdo,
    array $attempt,
    string $now,
): array {
    $state = (string) ($attempt['state'] ?? '');
    $jobId = (int) ($attempt['job_id'] ?? 0);
    if ($state !== 'claimed' || $jobId <= 0) {
        return [
            'state' => in_array(
                $state,
                ['empty', 'succeeded', 'failed'],
                true,
            ) ? $state : 'expired',
            'job_id' => null,
            'lease_seconds' => (int) ($attempt['lease_seconds'] ?? 0),
            'claim_token_hash' => (string) ($attempt['claim_token_hash'] ?? ''),
            'job' => null,
        ];
    }

    $jobQuery = $pdo->prepare(
        'SELECT * '
            . 'FROM image_ai_analysis_jobs WHERE id = ? AND gallery_id = ? LIMIT 1',
    );
    $jobQuery->execute([$jobId, (int) $attempt['gallery_id']]);
    $job = $jobQuery->fetch();
    if (!is_array($job)) {
        $state = 'expired';
    } elseif ((string) $job['state'] === 'succeeded') {
        $state = 'succeeded';
    } elseif ((string) $job['state'] === 'failed') {
        $state = 'failed';
    } elseif (
        (string) $job['state'] === 'claimed'
        && (string) ($job['claim_owner'] ?? '')
            === (string) ($attempt['worker_id'] ?? '')
        && hash_equals(
            (string) ($attempt['claim_token_hash'] ?? ''),
            (string) ($job['claim_token_hash'] ?? ''),
        )
        && (string) ($job['claim_expires_at'] ?? '') >= $now
    ) {
        $state = 'claimed';
    } else {
        $state = 'expired';
    }

    return [
        'state' => $state,
        'job_id' => $state === 'claimed' ? $jobId : null,
        'lease_seconds' => (int) ($attempt['lease_seconds'] ?? 0),
        'claim_token_hash' => (string) ($attempt['claim_token_hash'] ?? ''),
        'job' => $state === 'claimed' ? $job : null,
    ];
}

/**
 * Decide whether a new attempt may enter the unique-key transaction fence.
 *
 * @param int $attemptEpoch Server-time seconds embedded in the identifier.
 * @param int $serverEpoch Current server-time seconds after acquiring its key lock.
 * @param int $admissionSeconds Maximum permitted identifier age.
 * @return bool True only for a nonfuture identifier inside the admission window.
 */
function ai_image_analysis_model_attempt_epoch_is_admissible(
    int $attemptEpoch,
    int $serverEpoch,
    int $admissionSeconds,
): bool {
    return $attemptEpoch > 0
        && $attemptEpoch <= $serverEpoch
        && $serverEpoch - $attemptEpoch <= $admissionSeconds;
}

/**
 * Refresh optional attempt status when the additive recovery schema is present.
 *
 * Legacy clients may complete jobs before the additive migration is installed.
 * Only confirmed missing-table/column SQL states are ignored; connection,
 * permission, deadlock, and other unknown failures still abort the transaction.
 *
 * @param int $jobId Completed or failed queue job identifier.
 * @param string $claimTokenHash Hash of the exact claim bearer.
 * @param string $state Terminal attempt state, succeeded or failed.
 * @param string $now Current SQL timestamp.
 * @param int $retentionSeconds Bounded terminal status retention.
 * @return void Keep the optional attempt state in the queue transaction.
 */
function ai_image_analysis_model_update_claim_attempt_terminal_state(
    int $jobId,
    string $claimTokenHash,
    string $state,
    string $now,
    int $retentionSeconds,
): void {
    try {
        $retainUntil = date(
            'Y-m-d H:i:s',
            strtotime($now) + $retentionSeconds,
        );
        db()->prepare("UPDATE image_ai_claim_attempts
            SET state = ?,
                retain_until = GREATEST(retain_until, ?), updated_at = ?
            WHERE job_id = ? AND claim_token_hash = ? AND state = 'claimed'")
            ->execute([
                $state,
                $retainUntil,
                $now,
                $jobId,
                $claimTokenHash,
            ]);
    } catch (PDOException $exception) {
        if (!in_array($exception->getCode(), ['42S02', '42S22'], true)) {
            throw $exception;
        }
    }
}

/**
 * Return one AI-analysis job row.
 *
 * @param int $jobId Job identifier.
 * @return ?array<string,mixed> Job row or null.
 */
function ai_image_analysis_model_find_job(int $jobId): ?array
{
    $stmt = db()->prepare('SELECT * FROM image_ai_analysis_jobs WHERE id = ?');
    $stmt->execute([$jobId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return one live claimed job matching a hashed claim token.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $jobId Job identifier.
 * @param string $claimTokenHash Hashed claim token.
 * @param string $now Current SQL timestamp.
 * @return ?array<string,mixed> Matching job row or null.
 */
function ai_image_analysis_model_validate_claim(
    int $galleryId,
    int $jobId,
    string $claimTokenHash,
    string $now,
): ?array {
    $stmt = db()->prepare("SELECT * FROM image_ai_analysis_jobs
        WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
          AND state = 'claimed' AND claim_expires_at IS NOT NULL AND claim_expires_at >= ?
        LIMIT 1");
    $stmt->execute([$jobId, $galleryId, $claimTokenHash, $now]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Return whether a succeeded job still carries the supplied claim-token hash.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $jobId Job identifier.
 * @param string $claimTokenHash Hashed claim token.
 * @return bool True when a matching completed job exists.
 */
function ai_image_analysis_model_claim_completed(
    int $galleryId,
    int $jobId,
    string $claimTokenHash,
): bool {
    $stmt = db()->prepare(
        "SELECT id FROM image_ai_analysis_jobs
        WHERE id = ? AND gallery_id = ? AND claim_token_hash = ? AND state = 'succeeded' LIMIT 1",
    );
    $stmt->execute([$jobId, $galleryId, $claimTokenHash]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Extend one live claim heartbeat.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $jobId Job identifier.
 * @param string $claimTokenHash Hash of the raw claim token.
 * @param int $leaseSeconds Number of seconds to extend the lease.
 * @param int $progressPercent Progress percentage.
 * @param string $message Bounded progress message.
 * @return bool True when the exact live claim was extended.
 */
function ai_image_analysis_model_heartbeat(
    int $galleryId,
    int $jobId,
    string $claimTokenHash,
    int $leaseSeconds,
    int $progressPercent,
    string $message,
): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $select = $pdo->prepare("SELECT claim_expires_at
            FROM image_ai_analysis_jobs
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'
            LIMIT 1 FOR UPDATE");
        $select->execute([$jobId, $galleryId, $claimTokenHash]);
        $claim = $select->fetch();
        if (
            !is_array($claim)
            || (string) ($claim['claim_expires_at'] ?? '') < now_sql()
        ) {
            $pdo->rollBack();
            return false;
        }

        $now = now_sql();
        $claimUntil = date('Y-m-d H:i:s', time() + $leaseSeconds);
        $update = $pdo->prepare("UPDATE image_ai_analysis_jobs
            SET heartbeat_at = ?, claim_expires_at = ?, progress_percent = ?,
                progress_message = ?, updated_at = ?
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'");
        $update->execute([
            $now,
            $claimUntil,
            $progressPercent,
            $message,
            $now,
            $jobId,
            $galleryId,
            $claimTokenHash,
        ]);
        $pdo->commit();
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Persist one successful analysis result and complete its job atomically.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $jobId Job identifier.
 * @param string $claimTokenHash Hash of the raw claim token.
 * @param int $imageId Image identifier.
 * @param string $modelName Model name.
 * @param string $modelVersion Model version.
 * @param ?string $checksum Nullable SHA-256 checksum of the analyzed source.
 * @param int|string|null $fileSize Nullable source byte length as stored or fetched from the database.
 * @param ?string $modifiedAt Nullable source modification timestamp.
 * @param string $metadataJson Encoded metadata JSON.
 * @param string $searchableText Derived searchable text.
 * @param string $now Current SQL timestamp.
 * @param int $attemptTerminalRetentionSeconds Retention seconds for a matching recovery attempt.

 * @return bool True when this exact live claim completed; false after ownership loss.
 */
function ai_image_analysis_model_complete_success(
    int $galleryId,
    int $jobId,
    string $claimTokenHash,
    int $imageId,
    string $modelName,
    string $modelVersion,
    mixed $checksum,
    mixed $fileSize,
    mixed $modifiedAt,
    string $metadataJson,
    string $searchableText,
    string $now,
    int $attemptTerminalRetentionSeconds = 0,
): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $imageLock = $pdo->prepare(
            'SELECT id FROM images WHERE id = ? AND gallery_id = ? LIMIT 1 FOR UPDATE',
        );
        $imageLock->execute([$imageId, $galleryId]);
        if ($imageLock->fetchColumn() === false) {
            $pdo->rollBack();
            return false;
        }

        $claimStmt = $pdo->prepare("SELECT claim_expires_at
            FROM image_ai_analysis_jobs
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'
            LIMIT 1 FOR UPDATE");
        $claimStmt->execute([$jobId, $galleryId, $claimTokenHash]);
        $claim = $claimStmt->fetch();
        if (
            !is_array($claim)
            || (string) ($claim['claim_expires_at'] ?? '') < now_sql()
        ) {
            $pdo->rollBack();
            return false;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO image_ai_metadata (
                image_id, model_name, model_version, source_checksum_sha256, source_file_size,
                source_modified_at, metadata_json, searchable_text, generated_at, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                source_checksum_sha256 = VALUES(source_checksum_sha256),
                source_file_size = VALUES(source_file_size),
                source_modified_at = VALUES(source_modified_at),
                metadata_json = VALUES(metadata_json), searchable_text = VALUES(searchable_text),
                generated_at = VALUES(generated_at), updated_at = VALUES(updated_at)',
        );
        $stmt->execute([
            $imageId,
            $modelName,
            $modelVersion,
            $checksum,
            $fileSize,
            $modifiedAt,
            $metadataJson,
            $searchableText,
            $now,
            $now,
            $now,
        ]);

        $update = $pdo->prepare("UPDATE image_ai_analysis_jobs
            SET state = 'succeeded', heartbeat_at = ?, progress_percent = 100,
                progress_message = 'Completed.', completed_at = ?, last_error = NULL, updated_at = ?
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'");
        $update->execute([
            $now,
            $now,
            $now,
            $jobId,
            $galleryId,
            $claimTokenHash,
        ]);
        if ($update->rowCount() < 1) {
            $pdo->rollBack();
            return false;
        }

        if ($attemptTerminalRetentionSeconds > 0) {
            ai_image_analysis_model_update_claim_attempt_terminal_state(
                $jobId,
                $claimTokenHash,
                'succeeded',
                $now,
                $attemptTerminalRetentionSeconds,
            );
        }

        $cancel = $pdo->prepare(
            "UPDATE image_ai_analysis_jobs
            SET state = 'cancelled', updated_at = ?, last_error = 'Superseded by a completed result.'
            WHERE image_id = ? AND model_name = ? AND model_version = ? AND id <> ?
              AND state IN ('queued', 'claimed')",
        );
        $cancel->execute([$now, $imageId, $modelName, $modelVersion, $jobId]);
        $pdo->commit();
        return true;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Record one failed attempt and either queue retry or mark permanent failure.
 *
 * @param int $galleryId Gallery identifier.
 * @param int $jobId Job identifier.
 * @param string $claimTokenHash Hash of the raw claim token.
 * @param bool $finalFailure Whether maximum attempts were reached.
 * @param string $now Current SQL timestamp.
 * @param ?string $availableAt Next retry timestamp, or null for final failure.
 * @param string $errorMessage Bounded error message.
 * @param int $attemptTerminalRetentionSeconds Retention seconds for a matching recovery attempt.
 * @return bool True when the exact live claim reached a terminal state.
 */
function ai_image_analysis_model_complete_failure(
    int $galleryId,
    int $jobId,
    string $claimTokenHash,
    bool $finalFailure,
    string $now,
    ?string $availableAt,
    string $errorMessage,
    int $attemptTerminalRetentionSeconds = 0,
): bool {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $select = $pdo->prepare("SELECT claim_expires_at
            FROM image_ai_analysis_jobs
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'
            LIMIT 1 FOR UPDATE");
        $select->execute([$jobId, $galleryId, $claimTokenHash]);
        $claim = $select->fetch();
        if (
            !is_array($claim)
            || (string) ($claim['claim_expires_at'] ?? '') < now_sql()
        ) {
            $pdo->rollBack();
            return false;
        }

        $update = $pdo->prepare("UPDATE image_ai_analysis_jobs
            SET state = ?, claim_owner = NULL, claim_token_hash = NULL,
                claim_expires_at = NULL, heartbeat_at = ?, progress_percent = 0,
                progress_message = ?, available_at = ?,
                completed_at = CASE WHEN ? = 1 THEN ? ELSE completed_at END,
                last_error = ?, updated_at = ?
            WHERE id = ? AND gallery_id = ? AND claim_token_hash = ?
              AND state = 'claimed'");
        $update->execute([
            $finalFailure ? 'failed' : 'queued',
            $now,
            $finalFailure ? 'Failed permanently.' : 'Retry scheduled.',
            $availableAt,
            $finalFailure ? 1 : 0,
            $now,
            $errorMessage,
            $now,
            $jobId,
            $galleryId,
            $claimTokenHash,
        ]);
        $updated = $update->rowCount() > 0;
        if ($updated && $attemptTerminalRetentionSeconds > 0) {
            ai_image_analysis_model_update_claim_attempt_terminal_state(
                $jobId,
                $claimTokenHash,
                'failed',
                $now,
                $attemptTerminalRetentionSeconds,
            );
        }
        $pdo->commit();
        return $updated;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Return ordered image identifiers belonging to selected galleries.
 *

 * @param list<int> $galleryIds Positive physical gallery identifiers.
 * @return list<int> Image identifiers ordered by gallery id and then image id.
 */
function ai_image_analysis_model_image_ids_for_galleries(array $galleryIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $galleryIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        'SELECT id FROM images WHERE gallery_id IN ('
            . $placeholders
            . ') ORDER BY gallery_id ASC, id ASC',
    );
    $stmt->execute($ids);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

/**
 * Delete metadata and queue jobs for selected images atomically.
 *

 * @param list<int> $imageIds Positive image identifiers whose metadata and queue jobs are deleted.
 * @return array{metadata_deleted:int,jobs_deleted:int} Counts of removed metadata rows and queue jobs.
 */
function ai_image_analysis_model_reset_images(array $imageIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return ['metadata_deleted' => 0, 'jobs_deleted' => 0];
    }
    sort($ids, SORT_NUMERIC);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $imageLocks = $pdo->prepare(
            'SELECT id FROM images WHERE id IN ('
                . $placeholders
                . ') ORDER BY id ASC FOR UPDATE',
        );
        $imageLocks->execute($ids);
        $imageLocks->fetchAll(PDO::FETCH_COLUMN);
        $jobs = $pdo->prepare(
            'DELETE FROM image_ai_analysis_jobs WHERE image_id IN ('
                . $placeholders
                . ')',
        );
        $jobs->execute($ids);
        $metadata = $pdo->prepare(
            'DELETE FROM image_ai_metadata WHERE image_id IN ('
                . $placeholders
                . ')',
        );
        $metadata->execute($ids);
        $result = [
            'metadata_deleted' => max(0, (int) $metadata->rowCount()),
            'jobs_deleted' => max(0, (int) $jobs->rowCount()),
        ];
        $pdo->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/**
 * Return one gallery branch in stable parent-first order.
 *
 * @param string $folderPath Normalized root folder path.
 * @return array<int,int> Gallery identifiers.
 */
function ai_image_analysis_model_gallery_branch_ids(string $folderPath): array
{
    if ($folderPath === '') {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT id FROM galleries WHERE folder_path = ? OR folder_path LIKE ? ORDER BY CHAR_LENGTH(folder_path), folder_path, id',
    );
    $stmt->execute([$folderPath, $folderPath . '/%']);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

/**
 * Return distinct historical model/version pairs for selected images.
 *

 * @param list<int> $imageIds Positive image identifiers whose historical model/version pairs are requested.
 * @return list<array{model_name:string,model_version:string}> Distinct historical model/version pairs.
 */
function ai_image_analysis_model_reprocess_pairs(array $imageIds): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $imageIds),
        static fn(int $id): bool => $id > 0,
    )));
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $pairs = [];
    foreach (['image_ai_metadata', 'image_ai_analysis_jobs'] as $table) {
        $stmt = db()->prepare(
            'SELECT DISTINCT model_name, model_version FROM '
                . $table
                . ' WHERE image_id IN ('
                . $placeholders
                . ')',
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key =
                (string) ($row['model_name'] ?? '')
                . "\0"
                . (string) ($row['model_version'] ?? '');
            $pairs[$key] = [
                'model_name' => (string) ($row['model_name'] ?? ''),
                'model_version' => (string) ($row['model_version'] ?? ''),
            ];
        }
    }
    return array_values($pairs);
}

/**
 * Return the newest internal AI metadata row for one image.
 *
 * @param int $imageId Image identifier.
 * @return ?array<string,mixed> Metadata row or null.
 */
function ai_image_analysis_model_latest_metadata(int $imageId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM image_ai_metadata WHERE image_id = ? ORDER BY generated_at DESC, id DESC LIMIT 1',
    );
    $stmt->execute([$imageId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
