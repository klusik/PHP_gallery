<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_log_archives.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns database reads and verified cleanup for immutable Admin log archives.
 *
 * Responsibilities:
 *   - Locate the oldest archive-eligible Admin log day
 *   - Capture bounded day snapshots and keyset export batches
 *   - Count and delete only rows represented by verified archive manifests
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
 *   - Filesystem ZIP creation and verification remain service responsibilities.
 */

declare(strict_types=1);

namespace Gallery\Models;

use function Gallery\Core\db;

/** Limit one explicit legacy-archive ID lookup or deletion.
 * Type: int. Units: IDs per SQL statement. Scope: one legacy ZIP reconciliation.
 * Consumers: explicit archive ID lookup and bounded deletion helpers.
 * Rationale: two thousand binds keep MariaDB operations bounded while matching
 *     the legacy single-file writer's maximum row count.
 */
const ADMIN_LOG_ARCHIVE_MODEL_EXPLICIT_ID_BATCH_ROWS = 2000;

/**
 * Return the oldest completed day before one exclusive timestamp boundary.
 * @param string $eligibleBefore Exclusive SQL timestamp; earlier complete days are eligible.
 * @return ?string Oldest eligible SQL timestamp, or null when no earlier row exists.
 */
function admin_log_archive_model_oldest_eligible_created_at(string $eligibleBefore): ?string
{
    $stmt = db()->prepare(
        'SELECT MIN(created_at) FROM admin_logs WHERE created_at < ?',
    );
    $stmt->execute([$eligibleBefore]);
    $value = $stmt->fetchColumn();
    return is_string($value) && $value !== '' ? $value : null;
}

/**
 * Return aggregate metadata for one bounded Admin log archive day.
 * @param string $periodStart Inclusive SQL timestamp for the archive day.
 * @param string $periodEnd Exclusive SQL timestamp ending the archive day.
 * @return array{row_count:int|string,first_log_id:int|string|null,last_log_id:int|string|null,first_created_at:string|null,last_created_at:string|null} Aggregate counts and boundaries for the requested interval; an empty result is an empty array.
 */
function admin_log_archive_model_day_snapshot(
    string $periodStart,
    string $periodEnd,
): array {
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS row_count, MIN(id) AS first_log_id, MAX(id) AS last_log_id,'
            . ' MIN(created_at) AS first_created_at, MAX(created_at) AS last_created_at'
            . ' FROM admin_logs WHERE created_at >= ? AND created_at < ?',
    );
    $stmt->execute([$periodStart, $periodEnd]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : [];
}

/**
 * Return one bounded keyset batch represented by one archive snapshot.
 * @param array{period_start:string,period_end:string,last_log_id:int|string} $snapshot Verified archive-day bounds and final log id.
 * @param int $afterId Exclusive log-id keyset cursor.
 * @param int $limit Maximum batch size before the model safety clamp.
 * @return list<array<string,int|string|null>> Ordered log rows with username fields, or an empty list.
 */
function admin_log_archive_model_row_batch(
    array $snapshot,
    int $afterId,
    int $limit,
): array {
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . ' WHERE l.created_at >= ? AND l.created_at < ? AND l.id > ? AND l.id <= ?'
            . ' ORDER BY l.id ASC LIMIT '
            . max(25, min(1000, $limit)),
    );
    $stmt->execute([
        (string) ($snapshot['period_start'] ?? ''),
        (string) ($snapshot['period_end'] ?? ''),
        max(0, $afterId),
        max(0, (int) ($snapshot['last_log_id'] ?? 0)),
    ]);
    $rows = $stmt->fetchAll();
    return is_array($rows) ? $rows : [];
}

/**
 * Find existing log rows by explicit IDs from a verified legacy archive.
 * @param list<int> $ids Unique positive IDs parsed from the verified ZIP member.
 * @return list<array{id:int,created_at:string}> Existing rows ordered by ID.
 * @throws \InvalidArgumentException When the batch is oversized or invalid.
 */
function admin_log_archive_model_existing_legacy_ids(array $ids): array
{
    $boundedIds = admin_log_archive_model_validate_legacy_ids($ids);
    if ($boundedIds === []) {
        return [];
    }
    $placeholders = implode(', ', array_fill(0, count($boundedIds), '?'));
    $stmt = db()->prepare(
        'SELECT id, created_at FROM admin_logs WHERE id IN ('
            . $placeholders . ') ORDER BY id ASC',
    );
    $stmt->execute($boundedIds);
    $rows = $stmt->fetchAll();
    $result = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $id = (int) ($row['id'] ?? 0);
        $createdAt = $row['created_at'] ?? null;
        if ($id > 0 && is_string($createdAt)) {
            $result[] = ['id' => $id, 'created_at' => $createdAt];
        }
    }
    return $result;
}

/**
 * Delete a bounded, date-checked set of explicit IDs from a verified ZIP.
 * @param list<int> $ids Explicit IDs parsed from the verified ZIP member.
 * @param string $periodStart Inclusive expected archive timestamp boundary.
 * @param string $periodEnd Exclusive expected archive timestamp boundary.
 * @return int Number of exact date-matching IDs deleted by this statement.
 * @throws \InvalidArgumentException When the batch is oversized or invalid.
 */
function admin_log_archive_model_delete_verified_ids_batch(
    array $ids,
    string $periodStart,
    string $periodEnd,
): int {
    $boundedIds = admin_log_archive_model_validate_legacy_ids($ids);
    if ($boundedIds === []) {
        return 0;
    }
    $placeholders = implode(', ', array_fill(0, count($boundedIds), '?'));
    $stmt = db()->prepare(
        'DELETE FROM admin_logs WHERE id IN (' . $placeholders . ')'
            . ' AND created_at >= ? AND created_at < ?',
    );
    $stmt->execute(array_merge($boundedIds, [$periodStart, $periodEnd]));
    return max(0, (int) $stmt->rowCount());
}

/**
 * Count all live rows for one complete archive day after exact-ID cleanup.
 * @param string $periodStart Inclusive expected archive timestamp boundary.
 * @param string $periodEnd Exclusive expected archive timestamp boundary.
 * @return int Number of rows still live in the day, including late arrivals.
 */
function admin_log_archive_model_count_day_rows(
    string $periodStart,
    string $periodEnd,
): int {
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM admin_logs WHERE created_at >= ? AND created_at < ?',
    );
    $stmt->execute([$periodStart, $periodEnd]);
    return max(0, (int) $stmt->fetchColumn());
}

/**
 * Validate and normalize a bounded explicit legacy-ID batch.
 * @param list<int> $ids Candidate IDs parsed by the archive service.
 * @return list<int> The same strictly ascending IDs after validation.
 * @throws \InvalidArgumentException When the batch is oversized or invalid.
 */
function admin_log_archive_model_validate_legacy_ids(array $ids): array
{
    if (count($ids) > ADMIN_LOG_ARCHIVE_MODEL_EXPLICIT_ID_BATCH_ROWS) {
        throw new \InvalidArgumentException('Invalid legacy archive ID batch.');
    }
    $previous = 0;
    foreach ($ids as $id) {
        if (!is_int($id) || $id <= $previous) {
            throw new \InvalidArgumentException('Invalid legacy archive ID batch.');
        }
        $previous = $id;
    }
    return $ids;
}

/**
 * Count complete-day Admin log archival backlog before one exclusive boundary.
 *

 * @param string $eligibleBefore Exclusive SQL timestamp; only older rows are counted.
 * @return array{rows:int,days:int,oldest_created_at:?string} Read-only backlog summary.
 */
function admin_log_archive_model_eligible_summary(string $eligibleBefore): array
{
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS row_count, COUNT(DISTINCT DATE(created_at)) AS day_count, MIN(created_at) AS oldest_created_at'
            . ' FROM admin_logs WHERE created_at < ?',
    );
    $stmt->execute([$eligibleBefore]);
    $row = $stmt->fetch();
    return [
        'rows' => max(0, (int) ($row['row_count'] ?? 0)),
        'days' => max(0, (int) ($row['day_count'] ?? 0)),
        'oldest_created_at' => isset($row['oldest_created_at'])
        && is_string($row['oldest_created_at'])
            ? $row['oldest_created_at']
            : null,
    ];
}

/**
 * Delete one bounded batch of expired live logs using an indexed cutoff.
 * Active incident summaries are owned by the independent incident ledger.
 * @param string $exclusiveCutoff SQL timestamp; only earlier rows are eligible.
 * @param int $limit Maximum rows removed in this statement.
 * @return int Number of rows deleted by the database.
 */
function admin_log_archive_model_delete_expired_live_batch(
    string $exclusiveCutoff,
    int $limit,
): int {
    $boundedLimit = max(1, min(2000, $limit));
    $stmt = db()->prepare(
        'DELETE FROM admin_logs WHERE created_at < ?'
            . ' ORDER BY created_at ASC, id ASC LIMIT ' . $boundedLimit,
    );
    $stmt->execute([$exclusiveCutoff]);
    return max(0, (int) $stmt->rowCount());
}

/**
 * Determine whether a canonical application-local archive day has live rows.
 * @param string $day Canonical YYYY-MM-DD archive identity.
 * @return bool|null True when rows remain, false when absence was established, null on query failure.
 */
function admin_log_archive_model_day_has_live_rows(string $day): ?bool
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $match) !== 1
        || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])
    ) {
        return null;
    }
    try {
        $start = $day . ' 00:00:00';
        $end = (new \DateTimeImmutable($start))
            ->modify('+1 day')->format('Y-m-d H:i:s');
        $stmt = db()->prepare(
            'SELECT 1 FROM admin_logs WHERE created_at >= ? AND created_at < ? LIMIT 1',
        );
        $stmt->execute([$start, $end]);
        return $stmt->fetchColumn() !== false;
    } catch (\Throwable) {
        return null;
    }
}
