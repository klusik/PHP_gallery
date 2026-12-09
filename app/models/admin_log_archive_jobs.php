<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_log_archive_jobs.php
 * Module Type: Model
 *
 * Purpose:
 *   Provides exact-row verification and deletion for segmented Admin log archives.
 *
 * Responsibilities:
 *   - Fingerprint the persisted fields represented by a segment
 *   - Preflight and load bounded keyset batches
 *   - Transactionally delete only matching archived row IDs
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in this repository)
 *
 * Notes:
 *   Exact ID deletion requires a fully verified segment manifest.
 */

declare(strict_types=1);

namespace Gallery\Models;

use function Gallery\Core\db;
use RuntimeException;

/**
 * Fingerprint the persisted fields represented by a segmented archive row.
 * Usernames are excluded because they belong to the joined users table.
 *
 * @param array<string,mixed> $row Raw admin_logs row.
 * @return string Stable SHA-256 digest.
 */
function admin_log_archive_job_row_fingerprint(array $row): string
{
    $fields = [
        'id', 'user_id', 'level', 'event_key', 'message', 'context_json',
        'created_at', 'status', 'category', 'status_updated_at', 'resolved_at',
        'resolution_note', 'subject_type', 'subject_id', 'request_id',
        'route_name', 'fingerprint', 'http_method', 'is_ajax', 'severity',
    ];
    $stable = [];
    foreach ($fields as $field) {
        $stable[$field] = array_key_exists($field, $row) && $row[$field] !== null
            ? (string) $row[$field]
            : null;
    }
    return hash('sha256', json_encode(
        $stable,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
    ) ?: '');
}

/**
 * Preflight and load a small keyset batch without fetching large text columns
 * until their byte sizes have been checked. The byte ceiling bounds PHP memory
 * independently from the row-count ceiling.
 *
 * @param array{period_start:string,period_end:string,last_log_id:int|string} $snapshot Captured day bounds.
 * @param int $afterId Exclusive keyset cursor.
 * @param int $limit Maximum rows requested.
 * @return list<array<string,mixed>> Rows whose combined message/context payload is at most 2 MiB.
 */
function admin_log_archive_job_model_row_batch(array $snapshot, int $afterId, int $limit): array
{
    $limit = max(1, min(500, $limit));
    $stmt = db()->prepare(
        'SELECT id, COALESCE(OCTET_LENGTH(message), 0) + COALESCE(OCTET_LENGTH(context_json), 0) AS payload_bytes'
            . ' FROM admin_logs WHERE created_at >= ? AND created_at < ? AND id > ? AND id <= ?'
            . ' ORDER BY id ASC LIMIT ' . $limit,
    );
    $stmt->execute([
        (string) ($snapshot['period_start'] ?? ''),
        (string) ($snapshot['period_end'] ?? ''),
        max(0, $afterId),
        max(0, (int) ($snapshot['last_log_id'] ?? 0)),
    ]);
    $ids = [];
    $payloadBytes = 0;
    while ($row = $stmt->fetch()) {
        $id = max(0, (int) ($row['id'] ?? 0));
        $size = max(0, (int) ($row['payload_bytes'] ?? 0));
        if ($size > 1048576) {
            throw new RuntimeException('row_exceeds_1_mib_limit');
        }
        if ($ids !== [] && $payloadBytes + $size > 2097152) {
            break;
        }
        $ids[] = $id;
        $payloadBytes += $size;
    }
    if ($ids === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $rowStmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . ' WHERE l.id IN (' . $marks . ') ORDER BY l.id ASC',
    );
    $rowStmt->execute($ids);
    $rows = $rowStmt->fetchAll();
    if (!is_array($rows) || count($rows) !== count($ids)) {
        throw new RuntimeException('The Admin log archive snapshot changed during batch loading.');
    }
    foreach ($ids as $index => $id) {
        if ((int) ($rows[$index]['id'] ?? 0) !== $id) {
            throw new RuntimeException('The Admin log archive row batch order changed.');
        }
    }
    return $rows;
}

/**
 * Delete only IDs in a fully verified segment whose persisted fields still
 * match their archived fingerprints. The whole bounded batch is transactional.
 * Missing IDs are already reconciled and are treated idempotently.
 *
 * @param list<array{id:int|string,fingerprint:string}> $rows Exact archived ID/fingerprint pairs.
 * @return array{deleted:int,already_missing:int} Confirmed database changes.
 */
function admin_log_archive_job_delete_exact_rows(array $rows): array
{
    if ($rows === [] || count($rows) > 500) {
        throw new RuntimeException('Invalid segmented archive cleanup batch.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $ids = [];
        foreach ($rows as $item) {
            $id = max(0, (int) ($item['id'] ?? 0));
            $expected = strtolower((string) ($item['fingerprint'] ?? ''));
            if ($id < 1 || preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1) {
                throw new RuntimeException('Invalid segmented archive row identity.');
            }
            if ($ids !== [] && $id <= $ids[count($ids) - 1]) {
                throw new RuntimeException('Segmented archive row IDs must be unique and ordered.');
            }
            $ids[] = $id;
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $sizeSelect = $pdo->prepare(
            'SELECT id, COALESCE(OCTET_LENGTH(message), 0) + COALESCE(OCTET_LENGTH(context_json), 0) AS payload_bytes'
                . ' FROM admin_logs WHERE id IN (' . $marks . ') ORDER BY id ASC FOR UPDATE',
        );
        $sizeSelect->execute($ids);
        $presentIds = [];
        $payloadBytes = 0;
        while ($sizeRow = $sizeSelect->fetch()) {
            $presentIds[] = (int) ($sizeRow['id'] ?? 0);
            $rowBytes = max(0, (int) ($sizeRow['payload_bytes'] ?? 0));
            if ($rowBytes > 1048576 || $payloadBytes + $rowBytes > 2097152) {
                throw new RuntimeException('An archived row grew beyond the bounded cleanup read budget.');
            }
            $payloadBytes += $rowBytes;
        }
        $missing = count($ids) - count($presentIds);
        if ($presentIds === []) {
            $pdo->commit();
            return ['deleted' => 0, 'already_missing' => $missing];
        }
        $rowMarks = implode(',', array_fill(0, count($presentIds), '?'));
        $select = $pdo->prepare(
            'SELECT * FROM admin_logs WHERE id IN (' . $rowMarks . ') ORDER BY id ASC FOR UPDATE',
        );
        $select->execute($presentIds);
        $currentRows = $select->fetchAll();
        if (!is_array($currentRows) || count($currentRows) !== count($presentIds)) {
            throw new RuntimeException('The locked Admin log cleanup set changed unexpectedly.');
        }
        $expectedById = [];
        foreach ($rows as $item) {
            $expectedById[(int) $item['id']] = strtolower((string) $item['fingerprint']);
        }
        foreach ($currentRows as $current) {
            $currentId = (int) ($current['id'] ?? 0);
            if (!isset($expectedById[$currentId])
                || !hash_equals($expectedById[$currentId], admin_log_archive_job_row_fingerprint($current))) {
                throw new RuntimeException('An archived Admin log row changed; segment cleanup was stopped.');
            }
        }
        $delete = $pdo->prepare('DELETE FROM admin_logs WHERE id IN (' . $rowMarks . ')');
        $delete->execute($presentIds);
        $deleted = max(0, (int) $delete->rowCount());
        $pdo->commit();
        return ['deleted' => $deleted, 'already_missing' => $missing];
    } catch (\Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
