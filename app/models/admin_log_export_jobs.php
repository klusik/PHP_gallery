<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_log_export_jobs.php
 * Module Type: Model Module
 *
 * Purpose:
 *   Provides high-water snapshot and keyset reads for complete Admin log jobs.
 *
 * Responsibilities:
 *   - Capture filtered row counts behind a fixed log-id high-water mark
 *   - Read bounded export batches in stable ascending id order
 *   - Keep query filtering and persistence inside the model layer
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Models;

use function Gallery\Core\db;

/**
 * Compile a validated immutable row/group selection into model-owned predicates.
 *
 * @param array{row_ids?:list<int>,groups?:list<array<string,int|string|null>>}|null $selection Optional server-verified group and individual selection.
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Filters applied to grouped selections; explicit IDs remain exact.
 * @param list<string> $categories Supported log categories used to validate filters.
 * @param list<string> $severities Supported log severities used to validate filters.
 * @return array{where_sql:string,params:list<string|int>} SQL predicate and bound selector values.
 */
function admin_log_export_job_model_selection_where(
    ?array $selection,
    array $filters,
    array $categories,
    array $severities,
): array {
    if ($selection === null) {
        return ['where_sql' => '', 'params' => []];
    }
    $parts = [];
    $params = [];
    $rowIds = array_values(array_filter(
        (array) ($selection['row_ids'] ?? []),
        static fn(mixed $id): bool => is_int($id) && $id > 0,
    ));
    if ($rowIds !== []) {
        $time = admin_log_model_time_range_predicates($filters);
        $rowPredicate = 'l.id IN (' . implode(
            ', ',
            array_fill(0, count($rowIds), '?'),
        ) . ')';
        $parts[] = '(' . implode(' AND ', [$rowPredicate, ...$time['predicates']]) . ')';
        array_push($params, ...$rowIds, ...$time['params']);
    }
    foreach ((array) ($selection['groups'] ?? []) as $group) {
        if (!is_array($group)) {
            continue;
        }
        $predicate = admin_log_model_group_export_filter(
            $group,
            $filters,
            $categories,
            $severities,
        );
        $parts[] = '(' . $predicate['where_sql'] . ')';
        array_push($params, ...$predicate['params']);
    }
    return $parts === []
        ? ['where_sql' => ' WHERE 1 = 0', 'params' => []]
        : [
            'where_sql' => ' WHERE (' . implode(' OR ', $parts) . ')',
            'params' => $params,
        ];
}

/**
 * Capture the visible high-water ID and matching row count for a new job.
 *
 * The high-water mark excludes ordinary future inserts. A later verification
 * pass detects lower-ID transactions that commit after this observation.
 *
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string} $filters Immutable semantic selection.
 * @param list<string> $categories Supported log categories.
 * @param list<string> $severities Supported log severities.
 * @param array{row_ids?:list<int>,groups?:list<array<string,int|string|null>>}|null $selection Optional server-verified row/group selection.
 * @return array{high_water_id:int,row_count:int} Snapshot bounds from two short
 *     reads; no transaction spans an HTTP request.
 */
function admin_log_export_job_model_snapshot(
    array $filters,
    array $categories,
    array $severities,
    ?array $selection = null,
): array {
    $highWater = db()->query(
        'SELECT COALESCE(MAX(id), 0) FROM admin_logs',
    )->fetchColumn();
    $highWaterId = max(0, (int) $highWater);
    if ($highWaterId === 0) {
        return ['high_water_id' => 0, 'row_count' => 0];
    }

    $filter = $selection === null
        ? admin_log_model_filter_sql(
            null,
            $filters,
            [],
            $categories,
            $severities,
        )
        : admin_log_export_job_model_selection_where(
            $selection,
            $filters,
            $categories,
            $severities,
        );
    $where = trim($filter['where_sql']);
    if ($where === '') {
        $where = ' WHERE l.id <= ?';
    } else {
        $where = ' ' . $where . ' AND l.id <= ?';
    }
    $rowLength = admin_log_model_export_row_length_sql();
    $statement = db()->prepare(
        'SELECT COUNT(*) AS row_count, COALESCE(MAX('
            . $rowLength
            . '), 0) AS max_row_bytes'
            . ' FROM admin_logs l' . $where,
    );
    $statement->execute(array_merge($filter['params'], [$highWaterId]));
    $summary = $statement->fetch();
    if (!is_array($summary)) {
        return [
            'high_water_id' => $highWaterId,
            'row_count' => 0,
            'max_row_bytes' => 0,
        ];
    }
    return [
        'high_water_id' => $highWaterId,
        'row_count' => max(0, (int) ($summary['row_count'] ?? 0)),
        'max_row_bytes' => max(0, (int) ($summary['max_row_bytes'] ?? 0)),
    ];
}

/**
 * Read one ascending ID-keyset export batch bounded by the snapshot high-water.
 *
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string} $filters Immutable semantic selection.
 * @param int $highWaterId Captured maximum visible log id.
 * @param int $afterId Exclusive last emitted id.
 * @param int $limit Maximum rows, clamped to 200.
 * @param list<string> $categories Supported log categories.
 * @param list<string> $severities Supported log severities.
 * @param array{row_ids?:list<int>,groups?:list<array<string,int|string|null>>}|null $selection Optional server-verified row/group selection.
 * @param int $maxRowBytes Maximum complete raw payload for one selected row.
 * @return list<array<string,int|string|null>> Ordered selected rows joined with
 *     usernames for canonical TXT formatting and mutation verification.
 */
function admin_log_export_job_model_batch(
    array $filters,
    int $highWaterId,
    int $afterId,
    int $limit,
    array $categories,
    array $severities,
    ?array $selection,
    int $maxRowBytes,
): array {
    if ($highWaterId <= 0) {
        return [];
    }
    $filter = $selection === null
        ? admin_log_model_filter_sql(
            null,
            $filters,
            [],
            $categories,
            $severities,
        )
        : admin_log_export_job_model_selection_where(
            $selection,
            $filters,
            $categories,
            $severities,
        );
    $where = trim($filter['where_sql']);
    if ($where === '') {
        $where = ' WHERE l.id > ? AND l.id <= ?';
    } else {
        $where = ' ' . $where . ' AND l.id > ? AND l.id <= ?';
    }
    $rowLength = admin_log_model_export_row_length_sql();
    $where .= ' AND ' . $rowLength . ' <= ?';
    $selectedColumns = [];
    $columns = [
        'id', 'created_at', 'status', 'status_updated_at', 'level',
        'severity', 'category', 'event_key', 'message', 'user_id',
        'subject_type', 'subject_id', 'request_id', 'route_name',
        'fingerprint', 'http_method', 'is_ajax', 'resolved_at',
        'resolution_note', 'context_json',
    ];
    foreach ($columns as $column) {
        $selectedColumns[] = admin_log_model_column_exists($column)
            ? 'l.' . $column
            : 'NULL AS ' . $column;
    }
    $selectedColumns[] = 'u.username';
    $selectedColumns[] = $rowLength . ' AS export_row_bytes';
    $statement = db()->prepare(
        'SELECT ' . implode(', ', $selectedColumns) . ' FROM admin_logs l'
            . ' LEFT JOIN users u ON u.id = l.user_id'
            . $where
            . ' ORDER BY l.id ASC LIMIT '
            . max(1, min(200, $limit)),
    );
    $statement->execute(array_merge(
        $filter['params'],
        [max(0, $afterId), $highWaterId, max(0, $maxRowBytes)],
    ));
    return $statement->fetchAll();
}
