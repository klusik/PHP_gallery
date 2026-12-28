<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/models/admin_database_usage.php
 * Module Type: Model
 *
 * Purpose:
 *   Owns database metadata reads and ANALYZE TABLE execution for Admin usage diagnostics.
 *
 * Responsibilities:
 *   - Return the active database/schema name
 *   - Read information_schema table-size metadata
 *   - Execute bounded ANALYZE TABLE operations for validated table names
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
 */

declare(strict_types=1);

namespace Gallery\Models;

use function Gallery\Core\db;

/**
 * Read the active schema name from the shared connection.
 *
 * @return string Trimmed schema name, or an empty string when no schema is selected.
 */
function admin_database_usage_model_current_database_name(): string
{
    $row = db()->query('SELECT DATABASE() AS database_name')->fetch() ?: [];
    return trim((string) ($row['database_name'] ?? ''));
}

/**
 * Default inspector page size and maximum number of rows for its first page.
 * Type: integer. Units: rows. Scope: one inspector metadata request.
 * Consumers: database usage model. Rationale: approved inspector page size.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_PAGE_SIZE = 50;

/**
 * Target server execution limit for inspector metadata.
 * Type: integer. Units: seconds. Scope: one SELECT.
 * Consumers: MySQL and MariaDB statement controls. Rationale: approved SQL budget.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_SQL_SECONDS = 5;

/**
 * Select the connection's statement-level inspector time-budget syntax.
 *
 * @param \PDO $connection Active shared connection.
 * @return string Fixed SELECT prefix with its server-specific execution limit.
 */
function admin_database_usage_model_inspector_select(\PDO $connection): string
{
    $version = (string) $connection->getAttribute(\PDO::ATTR_SERVER_VERSION);
    $seconds = ADMIN_DATABASE_INSPECTOR_SQL_SECONDS;
    return stripos($version, 'MariaDB') !== false
        ? 'SET STATEMENT max_statement_time=' . $seconds . ' FOR SELECT'
        : 'SELECT /*+ MAX_EXECUTION_TIME(' . ($seconds * 1000) . ') */';
}

/**
 * Read a bounded first page of live storage estimates from the active schema.
 *
 * @param string $metric Data-page, index-page or combined size metric.
 * @param list<string> $tables Optional gallery table classification.
 * @return list<array{table_name:string,total_bytes:int|string}> Table names and estimated bytes.
 */
function admin_database_usage_model_inspector_page(
    string $metric,
    array $tables,
): array {
    $size = match ($metric) {
        'data' => 'COALESCE(DATA_LENGTH, 0)',
        'indexes' => 'COALESCE(INDEX_LENGTH, 0)',
        'rows' => 'COALESCE(TABLE_ROWS, 0)',
        'total' => 'COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)',
    };
    $tableFilter = $tables === []
        ? ''
        : ' AND LOWER(TABLE_NAME) IN (' . implode(', ', array_fill(0, count($tables), '?')) . ')';
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection) . ' TABLE_NAME AS table_name, (' . $size . ') AS total_bytes
           FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()' . $tableFilter . '
          ORDER BY total_bytes DESC, CAST(TABLE_NAME AS BINARY) ASC
          LIMIT ?',
    );
    foreach ($tables as $position => $table) {
        $statement->bindValue($position + 1, $table);
    }
    $statement->bindValue(count($tables) + 1, ADMIN_DATABASE_INSPECTOR_PAGE_SIZE, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

/**
 * Read engine-reported statistics for one admitted table in the active schema.
 *
 * @param string $table Table admitted by the inspector's data policy.
 * @return ?array{data_bytes:int|string,index_bytes:int|string,estimated_rows:int|string,engine:string,collation:?string} Table metadata, or null if absent.
 */
function admin_database_usage_model_inspector_statistics(string $table): ?array
{
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' COALESCE(DATA_LENGTH, 0) AS data_bytes,
                COALESCE(INDEX_LENGTH, 0) AS index_bytes,
                COALESCE(TABLE_ROWS, 0) AS estimated_rows,
                ENGINE AS engine, TABLE_COLLATION AS collation
           FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY)
            AND TABLE_TYPE = \'BASE TABLE\'',
    );
    $statement->execute([$table]);
    return $statement->fetch() ?: null;
}

/**
 * Quote an exact schema identifier already admitted by inspector policy.
 *
 * @param string $identifier Approved table or column name.
 * @return string Delimited SQL identifier.
 */
function admin_database_usage_model_inspector_quote(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

/**
 * Read the actual ordered primary key of an admitted base table.
 *
 * @param string $table Exact registered table name.
 * @return list<string> Primary-key columns, empty when the table has no stable primary identity.
 */
function admin_database_usage_model_inspector_identity(string $table): array
{
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . " s.COLUMN_NAME FROM information_schema.STATISTICS s
                JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = s.TABLE_SCHEMA
                AND CAST(t.TABLE_NAME AS BINARY) = CAST(s.TABLE_NAME AS BINARY)
                WHERE s.TABLE_SCHEMA = DATABASE() AND CAST(s.TABLE_NAME AS BINARY) = CAST(? AS BINARY)
                AND s.INDEX_NAME = 'PRIMARY' AND t.TABLE_TYPE = 'BASE TABLE'
                ORDER BY s.SEQ_IN_INDEX",
    );
    $statement->execute([$table]);
    return $statement->fetchAll(\PDO::FETCH_COLUMN);
}

/**
 * Read column names for a bounded table capability check without loading definitions.
 *
 * @param string $table Exact registered table name.
 * @return list<string> Current published column names.
 */
function admin_database_usage_model_inspector_column_names(string $table): array
{
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY) LIMIT ?',
    );
    $statement->bindValue(1, $table);
    $statement->bindValue(2, ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT, \PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll(\PDO::FETCH_COLUMN);
}

/**
 * Count records in one table after an explicit inspector request.
 *
 * @param string $table Exact table name previously admitted by the service.
 * @return string Exact database count, preserved without narrowing large values.
 */
function admin_database_usage_model_inspector_count(string $table): string
{
    $connection = db();
    $identifier = admin_database_usage_model_inspector_quote($table);
    $statement = $connection->query(
        admin_database_usage_model_inspector_select($connection) . ' COUNT(*) FROM ' . $identifier,
    );
    return (string) $statement->fetchColumn();
}

/**
 * Fetch a bounded page using policy-approved projections and typed conditions.
 *
 * @param string $table Exact admitted table name.
 * @param list<string> $columns Approved columns to return.
 * @param list<array{column:string,direction:string}> $sort Validated sort terms with a stable tie breaker.
 * @param list<array{column:string,operator:string,value:string,type:string}> $filters Validated typed filters.
 * @param int $limit Fetch size including the next-page sentinel.
 * @param int $offset Zero-based result offset within the browse window.
 * @return list<array<string,string|int|null>> Bounded projected rows.
 */
function admin_database_usage_model_inspector_rows(
    string $table,
    array $columns,
    array $sort,
    array $filters,
    int $limit,
    int $offset,
): array {
    return admin_database_usage_model_inspector_statement($table, $columns, $sort, $filters, $limit, $offset)
        ->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * Execute an admitted projection with bounded selection.
 *
 * @param string $table Exact admitted table name.
 * @param list<string> $columns Approved columns.
 * @param list<array{column:string,direction:string}> $sort Validated sort and stable tie breaker.
 * @param list<array{column:string,operator:string,value:string,type:string}> $filters Validated filters.
 * @param int $limit Maximum rows for this statement.
 * @param int $offset Zero-based result offset.
 * @return \PDOStatement Executed cursor.
 */
function admin_database_usage_model_inspector_statement(
    string $table,
    array $columns,
    array $sort,
    array $filters,
    int $limit,
    int $offset,
): \PDOStatement {
    $conditions = [];
    $parameters = [];
    foreach ($filters as $filter) {
        $column = admin_database_usage_model_inspector_quote($filter['column']);
        $operator = $filter['operator'];
        $value = $filter['value'];
        if ($operator === 'null' || $operator === 'not-null') {
            $conditions[] = $column . ($operator === 'null' ? ' IS NULL' : ' IS NOT NULL');
            continue;
        }
        if ($operator === 'contains' || $operator === 'starts') {
            $escaped = strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $conditions[] = $column . " LIKE ? ESCAPE '!'";
            $parameters[] = ($operator === 'contains' ? '%' : '') . $escaped . '%';
            continue;
        }
        $parameter = $filter['type'] === 'integer' ? 'CAST(? AS DECIMAL(20,0))' : '?';
        $conditions[] = $column . ' ' . $operator . ' ' . $parameter;
        $parameters[] = $value;
    }
    $order = [];
    foreach ($sort as $term) {
        $order[] = admin_database_usage_model_inspector_quote($term['column']) . ' ' . $term['direction'];
    }
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection)
            . ' ' . implode(', ', array_map(admin_database_usage_model_inspector_quote(...), $columns))
            . ' FROM ' . admin_database_usage_model_inspector_quote($table)
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY ' . implode(', ', $order) . ' LIMIT ? OFFSET ?',
    );
    foreach ($parameters as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($parameters) + 1, $limit, \PDO::PARAM_INT);
    $statement->bindValue(count($parameters) + 2, $offset, \PDO::PARAM_INT);
    $statement->execute();
    return $statement;
}

/**
 * Iterate server rows without buffering the projected result in process memory.
 *
 * @param string $table Exact admitted table name.
 * @param list<string> $columns Approved columns.
 * @param list<array{column:string,direction:string}> $sort Validated sort and stable tie breaker.
 * @param list<array{column:string,operator:string,value:string,type:string}> $filters Validated filters.
 * @param int $limit Maximum rows, including one sentinel.
 * @return \Generator<int,array<string,string|int|null>> Bounded read-only stream.
 */
function admin_database_usage_model_inspector_stream(
    string $table,
    array $columns,
    array $sort,
    array $filters,
    int $limit,
): \Generator {
    $connection = db();
    $previous = $connection->getAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    if (!$connection->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false)) {
        throw new \RuntimeException('Unbuffered inspector reads unavailable');
    }
    $statement = null;
    try {
        $statement = admin_database_usage_model_inspector_statement($table, $columns, $sort, $filters, $limit, 0);
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
    } finally {
        try {
            $statement?->closeCursor();
        } finally {
            $connection->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, (bool) $previous);
        }
    }
}

/**
 * Bound the result size of one metadata section, including its overflow sentinel.
 * Type: integer. Units: rows. Scope: one definition query.
 * Consumers: inspector definition. Rationale: refuse partial schemas at a predictable limit.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT = 1025;

/**
 * Read ordered column, index and constraint metadata for one admitted table.
 *
 * @param string $table Exact admitted table name.
 * @return array<string,list<array<string,string|int|null>>> Metadata sections in physical order.
 * @throws \RuntimeException When the metadata exceeds the definition limit.
 */
function admin_database_usage_model_inspector_definition(string $table): array
{
    $queries = [
        'columns' => 'COLUMN_NAME, COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY) ORDER BY ORDINAL_POSITION',
        'indexes' => 'INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY) ORDER BY INDEX_NAME, SEQ_IN_INDEX',
        'constraints' => 'CONSTRAINT_NAME, CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY) ORDER BY CONSTRAINT_NAME',
        'references' => 'CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND CAST(TABLE_NAME AS BINARY) = CAST(? AS BINARY) AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION',
    ];
    $result = [];
    $connection = db();
    $prefix = admin_database_usage_model_inspector_select($connection);
    foreach ($queries as $section => $query) {
        $statement = $connection->prepare($prefix . ' ' . $query . ' LIMIT ?');
        $statement->bindValue(1, $table);
        $statement->bindValue(2, ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT, \PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) === ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT) {
            throw new \RuntimeException('Inspector definition limit reached');
        }
        $result[$section] = $rows;
    }
    return $result;
}

/**
 * Read the engine's complete CREATE TABLE text with a bounded metadata lock wait.
 *
 * @param string $table Exact admitted table name.
 * @return ?string Engine DDL, or null if no CREATE TABLE text was returned.
 */
function admin_database_usage_model_inspector_ddl(string $table): ?string
{
    $connection = db();
    $previous = (int) $connection->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
    $connection->exec('SET SESSION lock_wait_timeout = ' . ADMIN_DATABASE_INSPECTOR_SQL_SECONDS);
    try {
        $identifier = admin_database_usage_model_inspector_quote($table);
        $row = $connection->query('SHOW CREATE TABLE ' . $identifier)->fetch(\PDO::FETCH_NUM);
        $candidate = is_array($row) && isset($row[1]) ? (string) $row[1] : null;
        return $candidate !== null && str_starts_with($candidate, 'CREATE TABLE ')
            ? $candidate : null;
    } finally {
        $connection->exec('SET SESSION lock_wait_timeout = ' . $previous);
    }
}

/**
 * Read actual foreign-key mappings in a requested direction for one table.
 *
 * @param string $table Exact admitted table name.
 * @param bool $reverse Discover incoming constraints only when explicitly selected.
 * @return list<array{source_table:string,target_table:string,source_column:string,target_column:string,constraint_name:string}> Verified physical mappings.
 */
function admin_database_usage_model_inspector_relationships(string $table, bool $reverse): array
{
    $fields = $reverse
        ? 'REFERENCED_TABLE_NAME AS source_table, TABLE_NAME AS target_table, REFERENCED_COLUMN_NAME AS source_column, COLUMN_NAME AS target_column'
        : 'TABLE_NAME AS source_table, REFERENCED_TABLE_NAME AS target_table, COLUMN_NAME AS source_column, REFERENCED_COLUMN_NAME AS target_column';
    $filter = $reverse ? 'REFERENCED_TABLE_NAME' : 'TABLE_NAME';
    $connection = db();
    $statement = $connection->prepare(
        admin_database_usage_model_inspector_select($connection) . ' ' . $fields . ',
            CONSTRAINT_NAME AS constraint_name
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_SCHEMA = DATABASE()
            AND CAST(' . $filter . ' AS BINARY) = CAST(? AS BINARY)
            ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION LIMIT ?',
    );
    $statement->bindValue(1, $table);
    $statement->bindValue(2, ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT, \PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
    if (count($rows) === ADMIN_DATABASE_INSPECTOR_DEFINITION_LIMIT) {
        throw new \RuntimeException('Inspector relationship limit reached');
    }
    return $rows;
}

/**
 * Return raw table-size rows from information_schema.TABLES.
 *
 * @param string $databaseName Database/schema name to inspect.
 * @return list<array{table_name:string,table_rows:int|string,data_bytes:int|string,index_bytes:int|string,engine:string}> Table size and engine data ordered by storage size.
 */
function admin_database_usage_model_table_rows(string $databaseName): array
{
    $stmt = db()->prepare(
        'SELECT TABLE_NAME AS table_name,
                COALESCE(TABLE_ROWS, 0) AS table_rows,
                COALESCE(DATA_LENGTH, 0) AS data_bytes,
                COALESCE(INDEX_LENGTH, 0) AS index_bytes,
                COALESCE(ENGINE, "") AS engine
           FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = :database_name
          ORDER BY (COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0)) DESC, TABLE_NAME ASC',
    );
    $stmt->execute(['database_name' => $databaseName]);
    return $stmt->fetchAll();
}

/**
 * Execute the database statistics analysis for one table.
 *
 * @param string $tableName Table in the active schema that has been admitted by the caller.
 * @return list<array{Table:string,Op:string,Msg_type:string,Msg_text:string}>
 *     Server status rows from the analysis, or an empty list when no rows are read.
 */
function admin_database_usage_model_analyze_table(string $tableName): array
{
    $quoted = '`' . str_replace('`', '``', $tableName) . '`';
    $stmt = db()->query('ANALYZE TABLE ' . $quoted);
    $rows = $stmt ? $stmt->fetchAll() : [];
    return is_array($rows) ? $rows : [];
}
