<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_logs.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns Admin log schema inspection, persistence, filtering, grouping, and status updates.
 *
 * Responsibilities:
 *   - Inspect legacy and current admin_logs schema capabilities
 *   - Insert only fields supported by the installed schema
 *   - Build and execute filtered/grouped log queries from semantic filter input
 *   - Keep export reads and workflow status mutations inside the data-access layer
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
 *   - Callers supply semantic filters and normalized values, never SQL fragments.
 *
 * Last Updated:
 *   2026-09-14
 */

declare(strict_types=1);

namespace Gallery\Models;

use Throwable;
use function Gallery\Core\db;

/**
 * Return all currently available Admin log columns keyed by column name.
 *
 * @return array<string,bool> Available columns.
 */
function admin_log_model_columns(): array
{
    static $columns = null;
    if ($columns !== null) {
        return $columns;
    }
    $columns = [];
    try {
        $stmt = db()->query('SHOW COLUMNS FROM admin_logs');
        foreach ($stmt->fetchAll() as $column) {
            $name = (string) ($column['Field'] ?? '');
            if ($name !== '') {
                $columns[$name] = true;
            }
        }
    } catch (Throwable) {
        $columns = [];
    }
    return $columns;
}

/**
 * Check whether the request-local Admin log schema inventory knows a column.
 *
 * @param string $columnName Unqualified name in the Admin log table.
 * @return bool True when column inspection confirmed the column is present.
 */
function admin_log_model_column_exists(string $columnName): bool
{
    return isset(admin_log_model_columns()[$columnName]);
}

/**
 * Check whether the Admin log workflow status field is available.
 *
 * @return bool True when the inspected schema contains the status column.
 */
function admin_log_model_schema_ready(): bool
{
    return admin_log_model_column_exists('status');
}

/**
 * Ensure the historical Admin log status columns/index exist.
 *
 * This compatibility repair remains intentionally explicit because older
 * installations may reach the logs screen before the corresponding migration.

 * @return bool True when the table and required workflow columns/index are available; false on inspection or repair failure.
 */
function admin_log_model_ensure_status_schema(): bool
{
    try {
        $tableExists = db()->query("SHOW TABLES LIKE 'admin_logs'");
        if (!$tableExists || !$tableExists->fetch()) {
            return false;
        }
        $statusColumn = db()->query(
            "SHOW COLUMNS FROM admin_logs LIKE 'status'",
        );
        if (!$statusColumn || !$statusColumn->fetch()) {
            db()->exec(
                "ALTER TABLE admin_logs ADD COLUMN status ENUM('todo','doing','done','waiting') NOT NULL DEFAULT 'todo' AFTER level",
            );
        }
        $statusUpdatedAtColumn = db()->query(
            "SHOW COLUMNS FROM admin_logs LIKE 'status_updated_at'",
        );
        if (!$statusUpdatedAtColumn || !$statusUpdatedAtColumn->fetch()) {
            db()->exec(
                'ALTER TABLE admin_logs ADD COLUMN status_updated_at DATETIME NULL AFTER status',
            );
        }
        $statusIndex = db()->query(
            "SHOW INDEX FROM admin_logs WHERE Key_name = 'admin_logs_status_created_index'",
        );
        if (!$statusIndex || !$statusIndex->fetch()) {
            db()->exec(
                'ALTER TABLE admin_logs ADD KEY admin_logs_status_created_index (status, created_at)',
            );
        }
        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Best-effort insert of an Admin log row using only available columns.
 *
 * @param array<string,mixed> $values Candidate values keyed by admin_logs column.
 * @param array{failure_code?:string,exception_class?:string,sqlstate?:string,driver_code?:int,field?:string}|null $diagnostic Optional safe receipt without raw SQL/messages; field is restricted to known log-column identifiers.
 * @return bool True when an insert was executed successfully.
 */
function admin_log_model_insert_available(
    array $values,
    ?array &$diagnostic = null,
): bool {
    $diagnostic = [];
    try {
        $columnsAvailable = admin_log_model_columns();
        if ($columnsAvailable === []) {
            $diagnostic['failure_code'] = 'log_schema_unavailable';
            return false;
        }

        $insertColumns = [];
        $placeholders = [];
        $params = [];
        foreach ($values as $column => $value) {
            if (!isset($columnsAvailable[$column])) {
                continue;
            }
            $insertColumns[] = $column;
            $placeholders[] = '?';
            $params[] = $value;
        }
        if ($insertColumns === []) {
            $diagnostic['failure_code'] = 'no_supported_log_fields';
            return false;
        }

        $stmt = db()->prepare(
            'INSERT INTO admin_logs ('
                . implode(', ', $insertColumns)
                . ') VALUES ('
                . implode(', ', $placeholders)
                . ')',
        );
        $ok = $stmt->execute($params);
        if (!$ok) {
            $diagnostic['failure_code'] = 'log_insert_refused';
        }
        return $ok;
    } catch (Throwable $exception) {
        $diagnostic = [
            'failure_code' => 'log_insert_exception',
            'exception_class' => $exception::class,
        ];
        if ($exception instanceof \PDOException) {
            $state = (string) $exception->getCode();
            if (preg_match('/^[A-Z0-9]{5}$/D', $state) === 1) {
                $diagnostic['sqlstate'] = $state;
            }
            $diagnostic['driver_code'] = (int) ($exception->errorInfo[1] ?? 0);
            if (
                $diagnostic['driver_code'] === 1406
                && preg_match(
                    "/Data too long for column '([a-z_]+)'/i",
                    $exception->getMessage(),
                    $match,
                ) === 1
                && in_array(
                    $match[1],
                    [
                        'request_id',
                        'event_key',
                        'message',
                        'route_name',
                        'subject_type',
                        'category',
                        'severity',
                        'level',
                        'context_json',
                    ],
                    true,
                )
            ) {
                $diagnostic['field'] = $match[1];
            }
        }
        return false;
    }
}

/**
 * Select the dimensions that form an Admin log group.
 *
 * @return list<string> Event key and level followed by category and severity when present.
 */
function admin_log_model_group_columns(): array
{
    $columns = ['event_key', 'level'];
    foreach (['category', 'severity'] as $optionalColumn) {
        if (admin_log_model_column_exists($optionalColumn)) {
            $columns[] = $optionalColumn;
        }
    }
    return $columns;
}

/**
 * Build the SQL expression that identifies an Admin log group.
 *
 * @param string $tableAlias SQL alias owned by the model query, defaulting to `l`.
 * @return string SHA-256 expression over the schema-supported group dimensions.
 */
function admin_log_model_group_hash_sql(string $tableAlias = 'l'): string
{
    $parts = [];
    foreach (admin_log_model_group_columns() as $column) {
        $parts[] = 'COALESCE(' . $tableAlias . '.' . $column . ", '')";
    }
    return 'SHA2(CONCAT_WS(\'|\', ' . implode(', ', $parts) . '), 256)';
}

/**
 * Normalize the Admin log timestamp ordering to a fixed SQL token.
 *
 * @param array{time_sort?:string|null,...} $filters Admin log filters including the optional sort preference.
 * @return 'ASC'|'DESC' Ascending for a case-insensitive `asc` preference, descending otherwise.
 */
function admin_log_model_time_sort(array $filters): string
{
    return strtolower((string) ($filters['time_sort'] ?? 'desc')) === 'asc'
        ? 'ASC'
        : 'DESC';
}

/**
 * Compile the shared local timestamp bounds for listings and selected exports.
 *
 * @param array{created_from?:string,created_before?:string,created_intervals?:list<array{from:string,before:string}>,invalid_time_range?:bool,...} $filters Validated time scope.
 * @return array{predicates:list<string>,params:list<string>} Bound predicates on the Admin Logs table alias.
 */
function admin_log_model_time_range_predicates(array $filters): array
{
    if (!empty($filters['invalid_time_range'])) {
        return ['predicates' => ['1 = 0'], 'params' => []];
    }
    if (!empty($filters['created_intervals'])) {
        $intervals = [];
        $params = [];
        foreach ($filters['created_intervals'] as $interval) {
            $intervals[] = '(l.created_at >= ? AND l.created_at < ?)';
            array_push($params, $interval['from'], $interval['before']);
        }
        return ['predicates' => ['(' . implode(' OR ', $intervals) . ')'], 'params' => $params];
    }
    $predicates = [];
    $params = [];
    foreach (['created_from' => '>=', 'created_before' => '<'] as $name => $operator) {
        if (isset($filters[$name])) {
            $predicates[] = 'l.created_at ' . $operator . ' ?';
            $params[] = $filters[$name];
        }
    }
    return ['predicates' => $predicates, 'params' => $params];
}

/**
 * Build a model-owned filter clause from semantic Admin log filters.
 *
 * @param ?string $status Requested workflow status.
 * @param array<string,mixed> $filters Semantic filter values.
 * @param array<int,string> $validStatuses Allowed workflow statuses.
 * @param array<int,string> $validCategories Allowed categories.
 * @param array<int,string> $validSeverities Allowed severities.

 * @return array{where_sql:string,params:list<string>} SQL predicate generated from semantic filters and its bound values.
 */
function admin_log_model_filter_sql(
    ?string $status,
    array $filters,
    array $validStatuses,
    array $validCategories,
    array $validSeverities,
): array {
    $time = admin_log_model_time_range_predicates($filters);
    $params = $time['params'];
    $where = $time['predicates'];
    if ($status !== null && in_array($status, $validStatuses, true)) {
        $where[] = 'l.status = ?';
        $params[] = $status;
    }
    $category = (string) ($filters['category'] ?? '');
    if (
        admin_log_model_column_exists('category')
        && $category !== ''
        && in_array($category, $validCategories, true)
    ) {
        $where[] = 'l.category = ?';
        $params[] = $category;
    }
    if (admin_log_model_column_exists('severity')) {
        $selectedSeverities = [];
        if (isset($filters['severities']) && is_array($filters['severities'])) {
            $selectedSeverities = $filters['severities'];
        } elseif (!empty($filters['severity'])) {
            $selectedSeverities = [(string) $filters['severity']];
        }
        $normalized = [];
        foreach ($validSeverities as $severity) {
            if (in_array($severity, $selectedSeverities, true)) {
                $normalized[] = $severity;
            }
        }
        if ($normalized !== []) {
            $where[] =
                'l.severity IN ('
                . implode(', ', array_fill(0, count($normalized), '?'))
                . ')';
            array_push($params, ...$normalized);
        }
    }
    $query = trim((string) ($filters['q'] ?? ''));
    if ($query !== '') {
        $searchColumns = [
            'l.event_key LIKE ?',
            'l.message LIKE ?',
            'l.context_json LIKE ?',
        ];
        $needle = '%' . $query . '%';
        $params[] = $needle;
        $params[] = $needle;
        $params[] = $needle;
        foreach (['request_id', 'route_name', 'subject_type'] as $column) {
            if (!admin_log_model_column_exists($column)) {
                continue;
            }
            $searchColumns[] = 'l.' . $column . ' LIKE ?';
            $params[] = $needle;
        }
        $where[] = '(' . implode(' OR ', $searchColumns) . ')';
    }
    return [
        'where_sql' => $where ? ' WHERE ' . implode(' AND ', $where) : '',
        'params' => $params,
    ];
}

/**
 * Return recent Admin log rows with usernames.
 * @param int $limit Maximum recent rows to return before the model safety clamp.
 * @return list<array<string,int|string|null>> Recent log rows joined with usernames.
 */
function admin_log_model_recent(int $limit): array
{
    $safeLimit = max(1, min(50, $limit));
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.created_at DESC, l.id DESC LIMIT '
            . $safeLimit,
    );
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Return filtered Admin log rows.
 * @param ?string $status Optional workflow status filter.
 * @param int $limit Maximum rows to return before the model safety clamp.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic category, severity, query, and time-order filters.
 * @param int $offset Nonnegative result offset.
 * @param list<string> $validStatuses Allowed workflow status values.
 * @param list<string> $validCategories Allowed category values.
 * @param list<string> $validSeverities Allowed severity values.
 * @return list<array<string,int|string|null>> Filtered log rows with grouping and time-boundary metadata.
 */
function admin_log_model_list(
    ?string $status,
    int $limit,
    array $filters,
    int $offset,
    array $validStatuses,
    array $validCategories,
    array $validSeverities,
): array {
    $filter = admin_log_model_filter_sql(
        $status,
        $filters,
        $validStatuses,
        $validCategories,
        $validSeverities,
    );
    $timeSort = admin_log_model_time_sort($filters);
    $idSort = $timeSort === 'ASC' ? 'ASC' : 'DESC';
    $sql =
        'SELECT l.*, u.username, 1 AS group_count, '
        . admin_log_model_group_hash_sql('l')
        . ' AS group_hash, l.created_at AS first_created_at, l.created_at AS latest_created_at FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
        . $filter['where_sql']
        . ' ORDER BY l.created_at '
        . $timeSort
        . ', l.id '
        . $idSort
        . ' LIMIT '
        . max(1, min(500, $limit))
        . ' OFFSET '
        . max(0, $offset);
    $stmt = db()->prepare($sql);
    $stmt->execute($filter['params']);
    return $stmt->fetchAll();
}

/**
 * Return the number of filtered Admin log rows.
 * @param ?string $status Optional workflow status filter.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic category, severity, and query filters.
 * @param list<string> $validStatuses Allowed workflow status values.
 * @param list<string> $validCategories Allowed category values.
 * @param list<string> $validSeverities Allowed severity values.
 * @return int Number of rows matching the supplied filters.
 */
function admin_log_model_count(
    ?string $status,
    array $filters,
    array $validStatuses,
    array $validCategories,
    array $validSeverities,
): int {
    $filter = admin_log_model_filter_sql(
        $status,
        $filters,
        $validStatuses,
        $validCategories,
        $validSeverities,
    );
    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM admin_logs l' . $filter['where_sql'],
    );
    $stmt->execute($filter['params']);
    return max(0, (int) $stmt->fetchColumn());
}

/**
 * Read a chronological keyset batch of raw logs matching the export filters.
 * @param array{category:string,severities:array<int,string>,q:string,time_sort:string} $filters Validated semantic filters.
 * @param string|null $cursorTime Last emitted timestamp, or null for the first batch.
 * @param int $cursorId Last emitted ID paired with the timestamp.
 * @param int $limit Maximum rows retained in one batch.
 * @param array<int,string> $categories Supported category keys.
 * @param array<int,string> $severities Supported severity keys.
 * @return array<int,array<string,int|string|null>> Raw log rows including usernames.
 */
function admin_log_model_filtered_export_batch(
    array $filters,
    ?string $cursorTime,
    int $cursorId,
    int $limit,
    array $categories,
    array $severities,
): array {
    $filter = admin_log_model_filter_sql(
        null,
        $filters,
        [],
        $categories,
        $severities,
    );
    $order = admin_log_model_time_sort($filters);
    $comparison = $order === 'ASC' ? '>' : '<';
    $where = $filter['where_sql'];
    $params = $filter['params'];
    if ($cursorTime !== null) {
        $where .=
            ($where === '' ? ' WHERE ' : ' AND ')
            . '(l.created_at '
            . $comparison
            . ' ? OR (l.created_at = ? AND l.id '
            . $comparison
            . ' ?))';
        array_push($params, $cursorTime, $cursorTime, $cursorId);
    }
    $statement = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . $where
            . ' ORDER BY l.created_at '
            . $order
            . ', l.id '
            . $order
            . ' LIMIT '
            . max(1, $limit),
    );
    $statement->execute($params);
    return $statement->fetchAll();
}

/**
 * Return grouped Admin log rows.
 * @param ?string $status Optional workflow status filter.
 * @param int $limit Maximum groups to return before the model safety clamp.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic filters including sort direction.
 * @param int $offset Nonnegative result offset.
 * @param list<string> $validStatuses Allowed workflow status values.
 * @param list<string> $validCategories Allowed category values.
 * @param list<string> $validSeverities Allowed severity values.
 * @return list<array<string,int|string|null>> Representative grouped log rows with count/hash and date boundaries.
 */
function admin_log_model_grouped_list(
    ?string $status,
    int $limit,
    array $filters,
    int $offset,
    array $validStatuses,
    array $validCategories,
    array $validSeverities,
): array {
    $filter = admin_log_model_filter_sql(
        $status,
        $filters,
        $validStatuses,
        $validCategories,
        $validSeverities,
    );
    $timeSort = admin_log_model_time_sort($filters);
    $idSort = $timeSort === 'ASC' ? 'ASC' : 'DESC';
    $groupBy = array_map(
        static fn(string $column): string => 'l.' . $column,
        admin_log_model_group_columns(),
    );
    $representativeIdSql = $timeSort === 'ASC' ? 'MIN(l.id)' : 'MAX(l.id)';
    $sortColumn = $timeSort === 'ASC'
        ? 'grouped.first_created_at'
        : 'grouped.latest_created_at';
    $groupSql =
        'SELECT '
        . $representativeIdSql
        . ' AS representative_id, '
        . admin_log_model_group_hash_sql('l')
        . ' AS group_hash, COUNT(*) AS group_count, MIN(l.created_at) AS first_created_at, MAX(l.created_at) AS latest_created_at FROM admin_logs l'
        . $filter['where_sql']
        . ' GROUP BY '
        . implode(', ', $groupBy);
    $sql =
        'SELECT l.*, u.username, grouped.group_count, grouped.group_hash, grouped.first_created_at, grouped.latest_created_at FROM ('
        . $groupSql
        . ') grouped'
        . ' INNER JOIN admin_logs l ON l.id = grouped.representative_id'
        . ' LEFT JOIN users u ON u.id = l.user_id'
        . ' ORDER BY '
        . $sortColumn
        . ' '
        . $timeSort
        . ', grouped.representative_id '
        . $idSort
        . ' LIMIT '
        . max(1, min(500, $limit))
        . ' OFFSET '
        . max(0, $offset);
    $stmt = db()->prepare($sql);
    $stmt->execute($filter['params']);
    return $stmt->fetchAll();
}

/**
 * Return the number of grouped Admin log rows.
 * @param ?string $status Optional workflow status filter.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string,time_sort?:string} $filters Validated semantic category, severity, and query filters.
 * @param list<string> $validStatuses Allowed workflow status values.
 * @param list<string> $validCategories Allowed category values.
 * @param list<string> $validSeverities Allowed severity values.
 * @return int Number of grouped buckets matching the supplied filters.
 */
function admin_log_model_grouped_count(
    ?string $status,
    array $filters,
    array $validStatuses,
    array $validCategories,
    array $validSeverities,
): int {
    $filter = admin_log_model_filter_sql(
        $status,
        $filters,
        $validStatuses,
        $validCategories,
        $validSeverities,
    );
    $groupBy = array_map(
        static fn(string $column): string => 'l.' . $column,
        admin_log_model_group_columns(),
    );
    $sql =
        'SELECT COUNT(*) FROM (SELECT 1 FROM admin_logs l'
        . $filter['where_sql']
        . ' GROUP BY '
        . implode(', ', $groupBy)
        . ') grouped_count';
    $stmt = db()->prepare($sql);
    $stmt->execute($filter['params']);
    return max(0, (int) $stmt->fetchColumn());
}

/**
 * Build indexed predicates matching the group represented by one log row.
 * @param array<string,int|string|null> $entry Representative grouped log row whose event/category/severity fields define the group.
 * @param string $tableAlias SQL alias for the Admin log table.
 * @return array{where_sql:string,params:list<string>} Group-member predicate and bound group values.
 */
function admin_log_model_group_member_filter(
    array $entry,
    string $tableAlias = 'l',
): array {
    $where = [];
    $params = [];
    foreach (admin_log_model_group_columns() as $column) {
        $where[] = $tableAlias . '.' . $column . ' = ?';
        $params[] = isset($entry[$column]) ? (string) $entry[$column] : '';
    }
    return ['where_sql' => implode(' AND ', $where), 'params' => $params];
}

/**
 * Build a group predicate intersected with the active export filters.
 *
 * @param array<string,int|string|null> $entry Representative row defining its group.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string} $filters Active semantic Admin log filters.
 * @param list<string> $categories Supported log categories.
 * @param list<string> $severities Supported log severities.
 * @return array{where_sql:string,params:list<string>} Group and filter predicates with bound values.
 */
function admin_log_model_group_export_filter(
    array $entry,
    array $filters,
    array $categories,
    array $severities,
): array {
    $group = admin_log_model_group_member_filter($entry, 'l');
    $active = admin_log_model_filter_sql(
        null,
        $filters,
        [],
        $categories,
        $severities,
    );
    $activeWhere = trim((string) $active['where_sql']);
    if (str_starts_with(strtoupper($activeWhere), 'WHERE ')) {
        $activeWhere = substr($activeWhere, 6);
    }
    $where = '(' . $group['where_sql'] . ')';
    if ($activeWhere !== '') {
        $where .= ' AND (' . $activeWhere . ')';
    }
    return [
        'where_sql' => $where,
        'params' => array_merge($group['params'], $active['params']),
    ];
}

/**
 * Build the complete raw text byte expression for one log row.
 *
 * @return string SQL expression containing fixed, schema-checked column names.
 */
function admin_log_model_export_row_length_sql(): string
{
    $parts = [];
    foreach (['message', 'context_json', 'resolution_note'] as $column) {
        if (admin_log_model_column_exists($column)) {
            $parts[] = 'COALESCE(OCTET_LENGTH(l.' . $column . '), 0)';
        }
    }
    return $parts === [] ? '0' : '(' . implode(' + ', $parts) . ')';
}

/**
 * Return one bounded page of raw rows represented by a grouped Admin log entry.
 * @param array<string,int|string|null> $entry Representative grouped log row defining the group.
 * @param int $limit Maximum rows in the page before the model safety clamp.
 * @param int $offset Nonnegative result offset.
 * @param array<string,mixed>|null $filters Active filters from the grouped listing.
 * @param list<string> $categories Supported log categories.
 * @param list<string> $severities Supported log severities.
 * @return list<array<string,int|string|null>> Descending raw log rows for the requested group page.
 */
function admin_log_model_group_member_page(
    array $entry,
    int $limit,
    int $offset,
    ?array $filters = null,
    array $categories = [],
    array $severities = [],
): array {
    $filter = $filters === null
        ? admin_log_model_group_member_filter($entry, 'l')
        : admin_log_model_group_export_filter($entry, $filters, $categories, $severities);
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . ' WHERE '
            . $filter['where_sql']
            . ' ORDER BY l.created_at DESC, l.id DESC'
            . ' LIMIT '
            . max(1, min(500, $limit))
            . ' OFFSET '
            . max(0, $offset),
    );
    $stmt->execute($filter['params']);
    return $stmt->fetchAll();
}

/**
 * Return one descending keyset batch of grouped members for streaming exports.
 * @param array<string,int|string|null> $entry Representative grouped log row defining the group.
 * @param ?string $beforeCreatedAt Exclusive timestamp cursor, or null for the first batch.
 * @param int $beforeId Exclusive log-id cursor paired with the timestamp.
 * @param int $limit Maximum batch size before the model safety clamp.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string}|null $filters Active semantic filters, or null to preserve the unfiltered group export.
 * @param list<string> $categories Supported log categories used to validate filters.
 * @param list<string> $severities Supported log severities used to validate filters.
 * @param int $maxRowBytes Optional raw payload byte ceiling, or zero to omit it.
 * @return list<array<string,int|string|null>> Descending keyset batch of raw group members.
 */
function admin_log_model_group_member_export_batch(
    array $entry,
    ?string $beforeCreatedAt,
    int $beforeId,
    int $limit,
    ?array $filters = null,
    array $categories = [],
    array $severities = [],
    int $maxRowBytes = 0,
): array {
    $filter = $filters === null
        ? admin_log_model_group_member_filter($entry, 'l')
        : admin_log_model_group_export_filter(
            $entry,
            $filters,
            $categories,
            $severities,
        );
    $whereSql = $filter['where_sql'];
    $params = $filter['params'];
    if ($beforeCreatedAt !== null && $beforeCreatedAt !== '' && $beforeId > 0) {
        $whereSql .= ' AND (l.created_at < ? OR (l.created_at = ? AND l.id < ?))';
        $params[] = $beforeCreatedAt;
        $params[] = $beforeCreatedAt;
        $params[] = $beforeId;
    }
    if ($maxRowBytes > 0) {
        $whereSql .= ' AND ' . admin_log_model_export_row_length_sql() . ' <= ?';
        $params[] = $maxRowBytes;
    }
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . ' WHERE '
            . $whereSql
            . ' ORDER BY l.created_at DESC, l.id DESC LIMIT '
            . max(50, min(2000, $limit)),
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Return aggregate timestamps and count for one grouped Admin log entry.
 * @param array<string,int|string|null> $entry Representative grouped log row defining the group.
 * @param array{category?:string,severity?:string,severities?:list<string>,q?:string}|null $filters Active semantic filters, or null to preserve the unfiltered group summary.
 * @param list<string> $categories Supported log categories used to validate filters.
 * @param list<string> $severities Supported log severities used to validate filters.
 * @return array{group_count:int,first_created_at:string,latest_created_at:string,max_row_bytes:int} Aggregate size and timestamp boundaries for the group.
 */
function admin_log_model_group_member_summary(
    array $entry,
    ?array $filters = null,
    array $categories = [],
    array $severities = [],
): array
{
    $filter = $filters === null
        ? admin_log_model_group_member_filter($entry, 'l')
        : admin_log_model_group_export_filter(
            $entry,
            $filters,
            $categories,
            $severities,
        );
    $stmt = db()->prepare(
        'SELECT COUNT(*) AS group_count, MIN(l.created_at) AS first_created_at, MAX(l.created_at) AS latest_created_at, COALESCE(MAX('
            . admin_log_model_export_row_length_sql()
            . '), 0) AS max_row_bytes'
            . ' FROM admin_logs l WHERE '
            . $filter['where_sql'],
    );
    $stmt->execute($filter['params']);
    $summary = $stmt->fetch();
    if (!is_array($summary)) {
        return [
            'group_count' => 0,
            'first_created_at' => '',
            'latest_created_at' => '',
            'max_row_bytes' => 0,
        ];
    }
    return [
        'group_count' => max(0, (int) ($summary['group_count'] ?? 0)),
        'first_created_at' => (string) ($summary['first_created_at'] ?? ''),
        'latest_created_at' => (string) ($summary['latest_created_at'] ?? ''),
        'max_row_bytes' => max(0, (int) ($summary['max_row_bytes'] ?? 0)),
    ];
}

/**
 * Return raw rows belonging to the requested grouped hashes.
 * @param list<string> $groupHashes Group hashes whose raw rows are requested.
 * @param int $limit Maximum rows returned before the model safety clamp.
 * @return list<array<string,int|string|null>> Descending raw rows matching the requested group hashes.
 */
function admin_log_model_group_member_rows(
    array $groupHashes,
    int $limit,
): array {
    $normalized = [];
    foreach ($groupHashes as $groupHash) {
        $groupHash = trim((string) $groupHash);
        if ($groupHash !== '')
            $normalized[$groupHash] = true;
    }
    $hashes = array_keys($normalized);
    if ($hashes === [])
        return [];
    $hashSql = admin_log_model_group_hash_sql('l');
    $sql =
        'SELECT l.*, u.username, '
        . $hashSql
        . ' AS group_hash FROM admin_logs l'
        . ' LEFT JOIN users u ON u.id = l.user_id'
        . ' WHERE '
        . $hashSql
        . ' IN ('
        . implode(', ', array_fill(0, count($hashes), '?'))
        . ')'
        . ' ORDER BY l.created_at DESC, l.id DESC'
        . ' LIMIT '
        . max(1, min(2000, $limit));
    $stmt = db()->prepare($sql);
    $stmt->execute($hashes);
    return $stmt->fetchAll();
}

/**
 * Return every Admin log row for full exports.
 * @return list<array<string,int|string|null>> All raw log rows joined with usernames in chronological order.
 */
function admin_log_model_export_rows(): array
{
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id ORDER BY l.created_at ASC, l.id ASC',
    );
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Return one ascending id-based export batch.
 * @param int $afterId Exclusive log-id cursor.
 * @param int $limit Maximum rows in the batch before the model safety clamp.
 * @return list<array<string,int|string|null>> Ascending log-id batch joined with usernames.
 */
function admin_log_model_export_row_batch(int $afterId, int $limit): array
{
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id'
            . ' WHERE l.id > ? ORDER BY l.id ASC LIMIT '
            . max(50, min(2000, $limit)),
    );
    $stmt->execute([max(0, $afterId)]);
    return $stmt->fetchAll();
}

/**
 * Return one Admin log entry with username data.
 * @param int $logId Stable Admin log row identifier.
 * @return ?array<string,int|string|null> Matching log row joined with its username, or null when absent.
 */
function admin_log_model_find(int $logId): ?array
{
    $stmt = db()->prepare(
        'SELECT l.*, u.username FROM admin_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.id = ? LIMIT 1',
    );
    $stmt->execute([$logId]);
    $entry = $stmt->fetch();
    return is_array($entry) ? $entry : null;
}

/**
 * Update one Admin log row status and verify the stored value.
 * @param int $logId Stable Admin log row identifier.
 * @param string $status New normalized workflow status.
 * @param string $now SQL timestamp recorded for the status update.
 * @return bool True when the requested status was persisted and verified; false when no matching row changed.
 */
function admin_log_model_update_status(
    int $logId,
    string $status,
    string $now,
): bool {
    if ($status === 'done' && admin_log_model_column_exists('resolved_at')) {
        $stmt = db()->prepare(
            'UPDATE admin_logs SET status = ?, status_updated_at = ?, resolved_at = COALESCE(resolved_at, ?) WHERE id = ?',
        );
        $stmt->execute([$status, $now, $now, $logId]);
    } else {
        $stmt = db()->prepare(
            'UPDATE admin_logs SET status = ?, status_updated_at = ? WHERE id = ?',
        );
        $stmt->execute([$status, $now, $logId]);
    }
    if ((int) $stmt->rowCount() <= 0) {
        return false;
    }
    $check = db()->prepare('SELECT status FROM admin_logs WHERE id = ?');
    $check->execute([$logId]);
    return $check->fetchColumn() === $status;
}

/**
 * Update every Admin log row represented by one grouped hash.
 * @param string $groupHash Stable hash identifying the grouped log bucket.
 * @param string $status New normalized workflow status.
 * @param string $now SQL timestamp recorded for the status update.
 * @return int Number of log rows whose group status was updated.
 */
function admin_log_model_update_group_status(
    string $groupHash,
    string $status,
    string $now,
): int {
    $hashSql = admin_log_model_group_hash_sql('admin_logs');
    if ($status === 'done' && admin_log_model_column_exists('resolved_at')) {
        $stmt = db()->prepare(
            'UPDATE admin_logs SET status = ?, status_updated_at = ?, resolved_at = COALESCE(resolved_at, ?) WHERE '
                . $hashSql
                . ' = ?',
        );
        $stmt->execute([$status, $now, $now, $groupHash]);
    } else {
        $stmt = db()->prepare(
            'UPDATE admin_logs SET status = ?, status_updated_at = ? WHERE '
                . $hashSql
                . ' = ?',
        );
        $stmt->execute([$status, $now, $groupHash]);
    }
    return (int) $stmt->rowCount();
}
