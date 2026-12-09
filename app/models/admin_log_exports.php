<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_log_exports.php
 * Module Type: Model Module
 *
 * Purpose:
 *   Provides bounded database reads used by Admin log exports.
 *
 * Responsibilities:
 *   - Read a bounded set of representative rows for one validated log group
 *   - Keep export sampling SQL inside the model layer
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
 * Read the newest bounded representatives for one existing log group.
 *
 * @param array<string,int|string|null> $entry Representative log row that
 *     defines the group using the model-owned log grouping dimensions.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated filters that selected the group.
 * @param int $limit Maximum rows to return, clamped to the export sample cap.
 * @param list<string> $categories Supported log categories.
 * @param list<string> $severities Supported log severities.
 * @param int $contextFetchBytes Maximum context prefix selected for the sample.
 * @return list<array<string,int|string|null>> Newest representative rows with
 *     optional username data, ordered by timestamp and id descending.
 */
function admin_log_export_model_diagnostic_samples(
    array $entry,
    array $filters,
    int $limit,
    array $categories,
    array $severities,
    int $contextFetchBytes,
): array {
    $selection = admin_log_model_filter_sql(
        null,
        $filters,
        [],
        $categories,
        $severities,
    );
    $group = admin_log_model_group_member_filter($entry, 'l');
    $selectionWhere = trim($selection['where_sql']);
    if (str_starts_with(strtoupper($selectionWhere), 'WHERE ')) {
        $selectionWhere = substr($selectionWhere, 6);
    }
    $columns = [
        'id', 'created_at', 'status', 'status_updated_at', 'level',
        'severity', 'category', 'event_key', 'message', 'user_id',
        'subject_type', 'subject_id', 'request_id', 'route_name',
        'fingerprint', 'http_method', 'is_ajax', 'resolved_at',
        'resolution_note',
    ];
    $selectedColumns = [];
    foreach ($columns as $column) {
        $selectedColumns[] = admin_log_model_column_exists($column)
            ? 'l.' . $column
            : 'NULL AS ' . $column;
    }
    $hasContext = admin_log_model_column_exists('context_json');
    $selectedColumns[] = $hasContext
        ? 'SUBSTRING(l.context_json, 1, ' . max(1, min(8192, $contextFetchBytes))
            . ') AS context_json'
        : 'NULL AS context_json';
    $selectedColumns[] = $hasContext
        ? 'LENGTH(l.context_json) AS context_json_bytes'
        : '0 AS context_json_bytes';
    $hasUserId = admin_log_model_column_exists('user_id');
    $selectedColumns[] = $hasUserId ? 'u.username' : 'NULL AS username';
    $statement = db()->prepare(
        'SELECT ' . implode(', ', $selectedColumns) . ' FROM admin_logs l'
            . ($hasUserId ? ' LEFT JOIN users u ON u.id = l.user_id' : '')
            . ' WHERE ('
            . $selectionWhere
            . ($selectionWhere === '' ? '' : ') AND (')
            . $group['where_sql']
            . ')'
            . ' ORDER BY l.created_at DESC, l.id DESC LIMIT '
            . max(1, min(20, $limit)),
    );
    $statement->execute(array_merge(
        $selection['params'],
        $group['params'],
    ));
    return $statement->fetchAll();
}
