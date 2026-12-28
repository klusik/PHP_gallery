<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_database_usage.php
 * Module Type: Service
 *
 * Purpose:
 *   Measures MySQL/MariaDB table storage used by the gallery database.
 *
 * Responsibilities:
 *   - Read database-size metadata from information_schema.TABLES
 *   - Separate gallery/content tables from operational tables
 *   - Return compact usage rows suitable for Admin dashboard rendering
 *   - Recompute database engine statistics on explicit admin request
 *   - Fail safely when table-size metadata is unavailable on shared hosting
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
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-06-13
 */

declare(strict_types=1);

namespace Gallery\Services;

require_once __DIR__ . '/../runtime/storage_observer.php';

use function Gallery\Core\storage_observer_call;
use function Gallery\Models\admin_database_usage_model_analyze_table;
use function Gallery\Models\admin_database_usage_model_current_database_name;
use function Gallery\Models\admin_database_usage_model_inspector_column_names;
use function Gallery\Models\admin_database_usage_model_inspector_ddl;
use function Gallery\Models\admin_database_usage_model_inspector_definition;
use function Gallery\Models\admin_database_usage_model_inspector_count;
use function Gallery\Models\admin_database_usage_model_inspector_statistics;
use const Gallery\Models\ADMIN_DATABASE_INSPECTOR_PAGE_SIZE;
use function Gallery\Models\admin_database_usage_model_inspector_relationships;
use function Gallery\Models\admin_database_usage_model_inspector_stream;
use function Gallery\Models\admin_database_usage_model_inspector_identity;
use function Gallery\Models\admin_database_usage_model_inspector_rows;
use function Gallery\Models\admin_database_usage_model_inspector_page;
use function Gallery\Models\admin_database_usage_model_table_rows;
use Throwable;
use function Gallery\Core\cms_config;

/** Set the default per-request database statistics batch size.
 * @var int
 * Units: tables passed to ANALYZE TABLE per request.
 * Scope: direct recompute calls that omit the optional batch-size argument.
 * Consumers: admin_database_usage_recompute_statistics_batch(); storage refresh passes its own explicit batch size.
 * Rationale: five table operations provide a bounded default while explicit callers can choose their own safe limit.
 */
const ADMIN_DATABASE_USAGE_ANALYZE_BATCH_SIZE = 5;

/**
 * Limit the dashboard ranking to the largest database tables by default.
 * Type: int
 * Units: ranked database table rows
 * Scope: default dashboard table list size when no explicit limit is supplied
 * Consumers: admin_database_usage_finalize_table_rows
 * Rationale: keep the dashboard ranking compact while explicit callers may request another bound.
 * Value: 10 rows
 */
const ADMIN_DATABASE_USAGE_DEFAULT_TABLE_ROW_LIMIT = 10;

/**
 * Return table names that represent gallery content or gallery-derived metadata.
 *
 * These tables are the database counterpart to the filesystem gallery storage:
 * folders, images, tags, votes, ZIP cache rows, upload tokens, flight-map rows,
 * AI metadata rows, analysis jobs, and tracked thumbnail variants. Runtime logs,
 * telemetry, settings, accounts, and update state remain outside this number.
 *
 * @return list<string> Gallery-content table names included in database usage totals.
 */
function admin_database_usage_gallery_table_names(): array
{
    return [
        'galleries',
        'images',
        'tags',
        'gallery_tags',
        'image_tags',
        'image_votes',
        'picture_game_votes',
        'zip_archives',
        'gallery_upload_tokens',
        'gallery_flight_maps',
        'image_ai_metadata',
        'image_ai_analysis_jobs',
        'image_thumbnail_variants',
    ];
}

/**
 * Return database usage measured from MySQL/MariaDB table metadata.
 *
 * The returned byte values are the database engine estimate for table data pages
 * plus secondary index pages. For InnoDB/MariaDB these numbers are usually close
 * enough for admin capacity planning, but they should not be treated as exact
 * byte-for-byte payload serialization sizes.
 *
 * @return array<string,mixed> Usage summary containing availability, byte and row estimates, largest table, and top table lists; on failure it contains available=false, an error, and empty row lists.
 */
function admin_database_usage_summary(): array
{
    try {
        $databaseName = admin_database_usage_current_database_name();
        if ($databaseName === '') {
            return admin_database_usage_unavailable(
                'Current database name could not be detected.',
            );
        }

        return admin_database_usage_build_summary_from_rows(
            $databaseName,
            admin_database_usage_table_rows($databaseName),
            admin_database_usage_gallery_table_names(),
        );
    } catch (Throwable $exception) {
        return admin_database_usage_unavailable($exception->getMessage());
    }
}

/**
 * Prepare live metadata estimates for an admitted database overview context.
 *
 * @param string $context Admitted database overview context.
 * @return list<array{name:string,size:string,context:string}> Table names and formatted storage estimates.
 */
function admin_database_usage_inspector_page(string $context): array
{
    $metric = match ($context) {
        'database', 'gallery-database' => 'total',
        'database-data' => 'data',
        'database-indexes' => 'indexes',
        'database-rows', 'gallery-database-rows' => 'rows',
    };
    $tables = in_array($context, ['gallery-database', 'gallery-database-rows'], true)
        ? admin_database_usage_gallery_table_names()
        : [];
    return array_map(
        /** Format one admitted table estimate. @param array{table_name:string,total_bytes:int|string} $row Metadata row. @return array{name:string,size:string,context:string} Display values. */
        static fn (array $row): array => [
            'name' => (string) $row['table_name'],
            'size' => $metric === 'rows' ? number_format((int) $row['total_bytes'])
                : \Gallery\Core\format_bytes((int) $row['total_bytes']),
            'context' => admin_database_usage_inspector_allows_table($row['table_name']) ? 'table-data' : 'table-metadata',
        ],
        admin_database_usage_model_inspector_page($metric, $tables),
    );
}

/**
 * Admit only gallery tables whose operational metadata may be drilled into.
 *
 * @param string $table Exact registered table name.
 * @return bool Whether the inspector may show statistics for the table.
 */
function admin_database_usage_inspector_allows_table(string $table): bool
{
    return in_array($table, [
        'galleries', 'images', 'tags', 'gallery_tags', 'image_tags', 'image_thumbnail_variants',
        'schema_migrations', 'gallery_attachment_storage',
    ], true);
}

/**
 * Format statistics for one admitted table.
 *
 * @param string $table Exact registered table name.
 * @return array<string,string> Rendered statistics keyed by localized field identifier.
 */
function admin_database_usage_inspector_statistics(string $table): array
{
    $row = admin_database_usage_model_inspector_statistics($table);
    if ($row === null) {
        return [];
    }
    $data = (int) $row['data_bytes'];
    $indexes = (int) $row['index_bytes'];
    return [
        'data' => \Gallery\Core\format_bytes($data),
        'indexes' => \Gallery\Core\format_bytes($indexes),
        'size' => \Gallery\Core\format_bytes($data + $indexes),
        'rows' => number_format((int) $row['estimated_rows']),
        'engine' => $row['engine'],
        'collation' => $row['collation'] ?? '',
    ];
}

/**
 * Describe safe table views before the client requests any projected records.
 *
 * @param string $table Exact table name selected from the overview.
 * @return array{statistics:array<string,string>,metadataOnly:bool,tableTabs:array{data:bool,definition:bool,statistics:bool}} Safe metadata and tab admission.
 */
function admin_database_usage_inspector_table_entry(string $table): array
{
    $statistics = admin_database_usage_inspector_statistics($table);
    $exists = $statistics !== [];
    $definition = $exists && admin_database_usage_inspector_allows_table($table);
    $data = false;
    if ($definition) {
        [$key] = admin_database_usage_inspector_projection($table);
        $fields = admin_database_usage_inspector_fields($table);
        $data = $key !== [] && admin_database_usage_model_inspector_identity($table) === $key
            && array_diff(array_keys($fields), admin_database_usage_model_inspector_column_names($table)) === [];
    }
    return [
        'statistics' => $statistics,
        'metadataOnly' => !$definition,
        'tableTabs' => ['data' => $data, 'definition' => $definition, 'statistics' => $exists],
    ];
}

/**
 * Revalidate table eligibility before requesting an exact count.
 *
 * @param string $table Exact registered table name.
 * @return ?string Exact count, or null if the current table is absent or not admitted.
 */
function admin_database_usage_inspector_count(string $table): ?string
{
    if (!admin_database_usage_inspector_allows_table($table)
        || admin_database_usage_model_inspector_statistics($table) === null
    ) {
        return null;
    }
    return admin_database_usage_model_inspector_count($table);
}

/**
 * Inspector data-grid bound. Type: integer. Units: rows. Scope: one context.
 * Consumers: inspector data admission. Rationale: approved maximum page size.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_MAX_PAGE = 250;

/**
 * Inspector data-grid bound. Type: integer. Units: columns. Scope: one context.
 * Consumers: inspector data admission. Rationale: approved user sort limit.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_MAX_SORT = 5;

/**
 * Inspector data-grid bound. Type: integer. Units: conditions. Scope: one context.
 * Consumers: inspector data admission. Rationale: approved filter limit.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_MAX_FILTER = 20;

/**
 * Inspector data-grid bound. Type: integer. Units: rows. Scope: one context.
 * Consumers: inspector data admission. Rationale: bound deep offset work.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_BROWSE_ROWS = 10000;

/**
 * Maximum admitted CREATE TABLE text for an admitted table.
 * Type: integer. Units: bytes. Scope: one definition.
 * Consumers: inspector definition. Rationale: refuse unexpected schema growth.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_DDL_BYTES = 65536;

/**
 * Prepare structured schema information without exposing stored or secret defaults.
 *
 * @param string $table Exact admitted table name.
 * @return array{sections:array<string,list<array<string,string|int|null>>>,ddl:?string} Structured definition and admitted engine DDL.
 */
function admin_database_usage_inspector_definition(string $table): array
{
    if (!admin_database_usage_inspector_allows_table($table)
        || admin_database_usage_model_inspector_statistics($table) === null
    ) {
        return ['sections' => [], 'ddl' => null];
    }
    $sections = admin_database_usage_model_inspector_definition($table);
    $defaultsAllowed = true;
    foreach ($sections['columns'] as &$column) {
        if (!admin_database_usage_inspector_public_ddl($column['COLUMN_TYPE'])) {
            $column['COLUMN_TYPE'] = $column['DATA_TYPE'];
            $defaultsAllowed = false;
        }
        unset($column['DATA_TYPE']);
        $value = $column['COLUMN_DEFAULT'];
        if ($value !== null && !admin_database_usage_inspector_public_default(
            $table, $column['COLUMN_NAME'], (string) $value,
        )) {
            unset($column['COLUMN_DEFAULT']);
            $defaultsAllowed = false;
        }
    }
    unset($column);

    $ddl = null;
    if ($defaultsAllowed && $sections['columns'] !== []) {
        $candidate = admin_database_usage_model_inspector_ddl($table);
        if ($candidate !== null && admin_database_usage_inspector_public_ddl($candidate)) {
            $ddl = $candidate;
        }
    }
    return ['sections' => $sections, 'ddl' => $ddl];
}

/**
 * Admit only public defaults recorded by the gallery migrations.
 *
 * @param string $table Exact admitted table name.
 * @param string $column Exact column name.
 * @param string $default Database-reported default representation.
 * @return bool Whether the value can be included in the inspector definition.
 */
function admin_database_usage_inspector_public_default(string $table, string $column, string $default): bool
{
    $default = trim($default, "'");
    if ($default === 'NULL') {
        return true;
    }
    $public = match ($table . '.' . $column) {
        'galleries.visibility' => ['unpublished'],
        'galleries.access_mode' => ['normal'],
        'galleries.access_listing' => ['listed'],
        'images.visibility' => ['public'],
        'tags.media_type' => ['image'],
        'image_thumbnail_variants.status' => ['valid'],
        'image_thumbnail_variants.status_reason' => ['ok'],
        'galleries.sort_order', 'images.sort_order', 'galleries.nsfw_enabled', 'images.nsfw_enabled',
        'galleries.voting_enabled', 'galleries.show_filenames', 'galleries.picture_game_enabled',
        'galleries.newest_uploads_first', 'galleries.gps_map_enabled' => ['0'],
        'galleries.grid_use_for_subgalleries', 'galleries.edit_revision', 'images.thumbnail_derivative_version',
        'image_thumbnail_variants.derivative_version' => ['1'],
        'images.thumbnail_source_identity_version' => ['0', '1'],
        default => [],
    };
    return in_array($default, $public, true);
}

/**
 * Refuse DDL with unreviewed literal content or custom comments.
 *
 * @param string $ddl Exact output from the engine for an admitted table.
 * @return bool Whether the unchanged engine DDL is safe to copy.
 */
function admin_database_usage_inspector_public_ddl(string $ddl): bool
{
    if (strlen($ddl) > ADMIN_DATABASE_INSPECTOR_DDL_BYTES
        || preg_match('/["\\\\]|\bCOMMENT\b|\b0x[0-9a-f]+\b|\/\*/i', $ddl)
    ) {
        return false;
    }
    $literals = [
        'draft', 'unpublished', 'public', 'private', 'normal', 'password', 'listed', 'unlisted',
        'upload', 'existing', 'collage', 'vertical', 'horizontal', 'show', 'hide', 'all', 'both',
        'single', 'strip', 'picture_strip', '3d_carousel', 'image', 'music', 'pdf',
        'jpg', 'webp', 'valid', 'missing', 'invalid', 'stale', 'ok', '0', '1',
    ];
    $withoutLiterals = preg_replace_callback(
        "/'([^']*)'/",
        static fn (array $match): string => in_array($match[1], $literals, true) ? '' : "'",
        $ddl,
    );
    if ($withoutLiterals === null || str_contains($withoutLiterals, "'")) {
        return false;
    }
    preg_match_all('/\bDEFAULT\s+([^\s,]+)/i', $ddl, $defaults);
    foreach ($defaults[1] as $default) {
        if (!str_starts_with(strtoupper($default), 'CHARSET=')
            && !in_array($default, ['NULL', '0', '1'], true)
            && !(str_starts_with($default, "'") && in_array(trim($default, "'"), $literals, true))
        ) {
            return false;
        }
    }
    return true;
}

/**
 * Return the exact stable identity and permitted numeric projection for a table.
 *
 * @param string $table Exact table name.
 * @return array{list<string>,list<string>} Stable key fields followed by additional allowed fields.
 */
function admin_database_usage_inspector_projection(string $table): array
{
    // Each policy maps its stable key first, followed by additional safe numeric fields.
    return match ($table) {
        'galleries' => [['id'], ['parent_id', 'cover_image_id', 'sort_order']],
        'images' => [['id'], ['gallery_id', 'width', 'height', 'file_size', 'sort_order']],
        'tags' => [['id'], []],
        'schema_migrations' => [['version'], []],
        'gallery_attachment_storage' => [['gallery_id', 'kind'], ['file_count', 'file_bytes', 'errors']],
        'gallery_tags' => [['gallery_id', 'tag_id'], []],
        'image_tags' => [['image_id', 'tag_id'], []],
        default => [[], []],
        'image_thumbnail_variants' => [['id'], ['image_id', 'size_px', 'width', 'height', 'file_size']],
    };
}

/**
 * Return explicit types for additional approved gallery record fields.
 *
 * @param string $table Exact admitted table name.
 * @return array<string,string> Text, enum and datetime field types.
 */
function admin_database_usage_inspector_typed_fields(string $table): array
{
    return match ($table) {
        'galleries' => ['title' => 'text', 'slug' => 'text', 'visibility' => 'enum', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
        'images' => ['filename' => 'text', 'title' => 'text', 'mime_type' => 'text', 'visibility' => 'enum', 'modified_at' => 'datetime', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
        'schema_migrations' => ['version' => 'text', 'applied_at' => 'datetime'],
        'gallery_attachment_storage' => ['kind' => 'text'],
        'tags' => ['name' => 'text', 'slug' => 'text', 'media_type' => 'enum', 'created_at' => 'datetime', 'updated_at' => 'datetime'],
        'image_thumbnail_variants' => ['format' => 'enum', 'status' => 'enum', 'modified_at' => 'datetime'],
        default => [],
    };
}

/**
 * Maximum size of a string filter. Type: integer. Units: bytes. Scope: one value.
 * Consumers: inspector filter policy. Rationale: match bounded gallery text projections.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_FILTER_BYTES = 255;

/**
 * Check an exact datetime without depending on the connection or browser time zone.
 *
 * @param string $value Formatted gallery datetime.
 * @return bool Whether the value is a valid SQL datetime in the supported input form.
 */
function admin_database_usage_inspector_valid_datetime(string $value): bool
{
    if (!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value)) {
        return false;
    }
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
    return $date !== false && $date->format('Y-m-d H:i:s') === $value;
}

/**
 * Validate an inspector condition against the admitted column's type.
 *
 * @param string $type Explicit field type.
 * @param string $operator Requested comparison.
 * @param string $value Submitted literal.
 * @return bool Whether the comparison and literal are permitted.
 */
function admin_database_usage_inspector_valid_filter(string $type, string $operator, string $value): bool
{
    if (in_array($operator, ['null', 'not-null'], true)) {
        return $value === '';
    }
    $ordering = ['=', '<', '>', '<=', '>=', '<>'];
    return match ($type) {
        'integer' => in_array($operator, $ordering, true) && preg_match('/\A-?[0-9]{1,20}\z/', $value) === 1,
        'datetime' => in_array($operator, $ordering, true) && admin_database_usage_inspector_valid_datetime($value),
        'text', 'enum' => in_array($operator, ['=', '<>', 'contains', 'starts'], true)
            && strlen($value) <= ADMIN_DATABASE_INSPECTOR_FILTER_BYTES && !str_contains($value, "\0")
            && preg_match('//u', $value) === 1,
        default => false,
    };
}

/**
 * Group verified constraints and the gallery hierarchy when both projections are readable.
 *
 * @param string $table Exact admitted table name.
 * @param bool $reverse Whether to inspect incoming relationships.
 * @return list<array{target:string,fields:array<string,string>}> Admitted targets and composite field mappings.
 */
function admin_database_usage_inspector_relationships(string $table, bool $reverse): array
{
    $groups = [];
    foreach (admin_database_usage_model_inspector_relationships($table, $reverse) as $row) {
        $key = $row['target_table'] . ':' . $row['constraint_name'];
        $groups[$key]['target'] = $row['target_table'];
        $groups[$key]['fields'][$row['source_column']] = $row['target_column'];
    }
    if ($table === 'galleries') {
        // Gallery tree lookups in the galleries model bind parent_id to galleries.id.
        $fields = $reverse ? ['id' => 'parent_id'] : ['parent_id' => 'id'];
        $groups['application:gallery-parent'] = ['target' => 'galleries', 'fields' => $fields];
    }
    $sourceFields = array_merge(...admin_database_usage_inspector_projection($table));
    return array_values(array_filter(
        $groups,
        /** Verify both sides and retain only complete mappings. @param array{target:string,fields:array<string,string>} $group Relationship group. @return bool Whether data links may use the complete mapping. */
        static fn (array $group): bool => admin_database_usage_inspector_allows_table($group['target'])
            && array_diff(array_keys($group['fields']), $sourceFields) === []
            && array_diff(array_values($group['fields']), array_merge(...admin_database_usage_inspector_projection($group['target']))) === [],
    ));
}

/**
 * Read a bounded set of explicitly permitted typed gallery fields.
 *
 * @param string $table Exact admitted table name.
 * @param array<string,mixed> $input Submitted page, sorting and filtering options.
 * @return array{columns:list<string>,fieldTypes:array<string,string>,keyColumns:list<string>,rows:list<array<string,string|null>>,page:int,pageSize:int,hasNext:bool,limited:bool} Data grid page.
 * @throws \InvalidArgumentException When a requested option is invalid.
 */
function admin_database_usage_inspector_data(string $table, array $input): array
{
    [$fieldTypes, $sort, $filters] = admin_database_usage_inspector_plan($table, $input);
    $columns = array_keys($fieldTypes);
    [$keyColumns] = admin_database_usage_inspector_projection($table);
    $pageSize = filter_var($input['pageSize'] ?? ADMIN_DATABASE_INSPECTOR_PAGE_SIZE, FILTER_VALIDATE_INT);
    $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);
    if ($pageSize === false || $pageSize < 1 || $pageSize > ADMIN_DATABASE_INSPECTOR_MAX_PAGE
        || $page === false || $page < 1 || $page > intdiv(ADMIN_DATABASE_INSPECTOR_BROWSE_ROWS, $pageSize)
    ) {
        throw new \InvalidArgumentException('Invalid inspector page');
    }

    $rows = admin_database_usage_model_inspector_rows(
        $table, $columns, $sort, $filters, $pageSize + 1, ($page - 1) * $pageSize,
    );
    $hasMore = count($rows) > $pageSize;
    $hasNext = $hasMore && $page < intdiv(ADMIN_DATABASE_INSPECTOR_BROWSE_ROWS, $pageSize);
    $limited = $hasMore && !$hasNext;
    $rows = array_slice($rows, 0, $pageSize);
    foreach ($rows as &$row) {
        foreach ($row as &$value) {
            $value = $value === null ? null : (string) $value;
        }
        unset($value);
    }
    unset($row);
    return compact('columns', 'fieldTypes', 'keyColumns', 'rows', 'page', 'pageSize', 'hasNext', 'limited');
}

/**
 * Combine the configured numeric and typed column policies for one table.
 *
 * @param string $table Exact registered table name.
 * @return array<string,string> Allowed column types in projection order.
 */
function admin_database_usage_inspector_fields(string $table): array
{
    [$key, $fields] = admin_database_usage_inspector_projection($table);
    return array_replace(
        array_fill_keys(array_merge($key, $fields), 'integer'),
        admin_database_usage_inspector_typed_fields($table),
    );
}

/**
 * Validate shared sorting and filtering options before browsing or exporting.
 *
 * @param string $table Exact admitted table name.
 * @param array<string,mixed> $input Submitted filter and sort options.
 * @return array{array<string,string>,list<array{column:string,direction:string}>,list<array{column:string,operator:string,value:string,type:string}>} Field policy and validated query options.
 */
function admin_database_usage_inspector_plan(string $table, array $input): array
{
    [$key] = admin_database_usage_inspector_projection($table);
    $fieldTypes = admin_database_usage_inspector_fields($table);
    $columns = array_keys($fieldTypes);
    if ($columns === [] || admin_database_usage_model_inspector_identity($table) !== $key) {
        throw new \InvalidArgumentException('Unknown inspector projection');
    }
    $sortInput = $input['sort'] ?? [];
    $filterInput = $input['filters'] ?? [];
    if (!is_array($sortInput) || count($sortInput) > ADMIN_DATABASE_INSPECTOR_MAX_SORT
        || !is_array($filterInput) || count($filterInput) > ADMIN_DATABASE_INSPECTOR_MAX_FILTER
    ) {
        throw new \InvalidArgumentException('Invalid inspector options');
    }
    $sort = [];
    foreach ($sortInput as $term) {
        $column = $term['column'] ?? null;
        $direction = $term['direction'] ?? null;
        if (!is_string($column) || !in_array($column, $columns, true)
            || isset($sort[$column]) || !in_array($direction, ['ASC', 'DESC'], true)
        ) {
            throw new \InvalidArgumentException('Invalid inspector sort');
        }
        $sort[$column] = ['column' => $column, 'direction' => $direction];
    }
    foreach ($key as $column) {
        $sort[$column] ??= ['column' => $column, 'direction' => 'ASC'];
    }

    $filters = [];
    foreach ($filterInput as $term) {
        $column = $term['column'] ?? null;
        $operator = $term['operator'] ?? null;
        $value = $term['value'] ?? null;
        if (!is_string($column) || !isset($fieldTypes[$column]) || !is_string($operator) || !is_string($value)
            || !admin_database_usage_inspector_valid_filter($fieldTypes[$column], $operator, $value)
        ) {
            throw new \InvalidArgumentException('Invalid inspector filter');
        }
        $filters[] = ['column' => $column, 'operator' => $operator, 'value' => $value, 'type' => $fieldTypes[$column]];
    }

    return [$fieldTypes, array_values($sort), $filters];
}

/**
 * Export ceilings. Type: integers. Units: rows, bytes and seconds respectively.
 * Scope: one filtered inspector export. Consumers: the export writer.
 * Rationale: approved output limits and a bounded request processing window.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_EXPORT_ROWS = 10000;
/**
 * Bound the encoded download including its closing delimiter.
 * Type: integer. Units: bytes. Scope: one export.
 * Consumers: spool writer. Rationale: approved 20 MiB limit.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_EXPORT_BYTES = 20 * 1024 * 1024;
/**
 * Limit the time spent formatting a filtered result.
 * Type: integer. Units: seconds. Scope: one export.
 * Consumers: spool writer. Rationale: bound formatting time.
 *
 * @var int
 */
const ADMIN_DATABASE_INSPECTOR_EXPORT_SECONDS = 5;

/**
 * Format one CSV cell with explicit NULL and spreadsheet formula protection.
 *
 * @param ?string $value Projected scalar, or NULL for an empty unquoted cell.
 * @return string RFC 4180 escaped value.
 */
function admin_database_usage_inspector_csv_cell(?string $value): string
{
    if ($value === null) {
        return '';
    }
    if (preg_match('/\A(?:\s*[=+@-]|[\r\n\t])/', $value)) {
        $value = "'" . $value;
    }
    return '"' . str_replace('"', '""', $value) . '"';
}

/**
 * Spool an admitted filtered result, reserving space for the format terminator.
 *
 * @param string $table Exact admitted table name.
 * @param array<string,mixed> $input Format, query options and optional visible-column order.
 * @return array{stream:resource,bytes:int,truncated:bool,format:string} Rewound temporary download.
 */
function admin_database_usage_inspector_export(string $table, array $input): array
{
    $format = $input['format'] ?? '';
    if (!in_array($format, ['csv', 'json'], true)) {
        throw new \InvalidArgumentException('Invalid inspector format');
    }
    [$fieldTypes, $sort, $filters] = admin_database_usage_inspector_plan($table, $input);
    $columns = $input['columns'] ?? array_keys($fieldTypes);
    if (!is_array($columns) || !array_is_list($columns) || $columns === [] || count($columns) > count($fieldTypes)) {
        throw new \InvalidArgumentException('Invalid export fields');
    }
    $seen = [];
    foreach ($columns as $column) {
        if (!is_string($column) || !isset($fieldTypes[$column]) || isset($seen[$column])) {
            throw new \InvalidArgumentException('Invalid export field');
        }
        $seen[$column] = true;
    }
    return admin_database_usage_inspector_spool(
        $format, $columns,
        admin_database_usage_model_inspector_stream(
            $table, $columns, $sort, $filters, ADMIN_DATABASE_INSPECTOR_EXPORT_ROWS + 1,
        ),
    );
}

/**
 * Write complete records to a temporary file within both export ceilings.
 *
 * @param string $format Admitted export format.
 * @param list<string> $columns Ordered permitted projection.
 * @param iterable<array<string,string|int|null>> $rows Unbuffered records.
 * @return array{stream:resource,bytes:int,truncated:bool,format:string} Complete rewound download.
 */
function admin_database_usage_inspector_spool(string $format, array $columns, iterable $rows): array
{
    $stream = tmpfile();
    if ($stream === false) {
        throw new \RuntimeException('Inspector export stream unavailable');
    }
    $json = $format === 'json';
    $prefix = $json ? '[' : implode(',', array_map(admin_database_usage_inspector_csv_cell(...), $columns)) . "\r\n";
    $suffix = $json ? "]\n" : '';
    $deadline = hrtime(true) + ADMIN_DATABASE_INSPECTOR_EXPORT_SECONDS * 1000000000;
    $bytes = 0;
    $count = 0;
    $truncated = false;
    try {
        $bytes += admin_database_usage_inspector_write($stream, $prefix);
        foreach ($rows as $record) {
            if ($count >= ADMIN_DATABASE_INSPECTOR_EXPORT_ROWS || hrtime(true) >= $deadline) {
                $truncated = true;
                break;
            }
            $values = [];
            foreach ($columns as $column) {
                $value = $record[$column] ?? null;
                $values[$column] = $value === null ? null : (string) $value;
            }
            $line = $json
                ? ($count > 0 ? ',' : '') . json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)
                : implode(',', array_map(admin_database_usage_inspector_csv_cell(...), $values)) . "\r\n";
            if ($bytes + strlen($line) + strlen($suffix) > ADMIN_DATABASE_INSPECTOR_EXPORT_BYTES) {
                $truncated = true;
                break;
            }
            $bytes += admin_database_usage_inspector_write($stream, $line);
            $count++;
        }
        $bytes += admin_database_usage_inspector_write($stream, $suffix);
        if (!rewind($stream)) {
            throw new \RuntimeException('Could not rewind inspector export');
        }
        return compact('stream', 'bytes', 'truncated', 'format');
    } catch (\Throwable $exception) {
        fclose($stream);
        throw $exception;
    }
}

/**
 * Write a complete framed unit or fail the export before delivery.
 *
 * @param resource $stream Temporary download stream.
 * @param string $unit Encoded header, record or trailer.
 * @return int Number of written bytes.
 */
function admin_database_usage_inspector_write(mixed $stream, string $unit): int
{
    $length = strlen($unit);
    if ($length !== 0 && fwrite($stream, $unit) !== $length) {
        throw new \RuntimeException('Incomplete inspector export write');
    }
    return $length;
}

/**
 * Recompute database table statistics through ANALYZE TABLE.
 *
 * The storage page normally reads information_schema directly, but some MySQL
 * and MariaDB installations keep row and page estimates stale after DDL. This
 * method deliberately asks the engine to refresh table statistics, then reads
 * the same information_schema summary again for comparison. It does not rebuild
 * tables, optimize storage files, or change gallery data.
 *
 * @return array<string mixed> Structured recompute report.
 */
function admin_database_usage_recompute_statistics(): array
{
    $startedAt = microtime(true);
    $databaseName = admin_database_usage_current_database_name();
    if ($databaseName === '') {
        return [
            'ok' => false,
            'database_name' => '',
            'table_count' => 0,
            'table_reports' => [],
            'duration_seconds' => 0.0,
            'before_summary' => admin_database_usage_unavailable(
                'Current database name could not be detected.',
            ),
            'after_summary' => admin_database_usage_unavailable(
                'Current database name could not be detected.',
            ),
            'error' => 'Current database name could not be detected.',
        ];
    }

    $beforeRows = admin_database_usage_table_rows($databaseName);
    $beforeSummary = admin_database_usage_build_summary_from_rows(
        $databaseName,
        $beforeRows,
        admin_database_usage_gallery_table_names(),
    );
    $tableNames = admin_database_usage_recomputable_table_names($beforeRows);
    $tableReports = [];
    $failedTables = 0;

    foreach ($tableNames as $tableName) {
        $tableStartedAt = microtime(true);
        try {
            $messages = admin_database_usage_model_analyze_table($tableName);
            $tableReports[] = [
                'table_name' => $tableName,
                'status' => 'ok',
                'duration_seconds' => round(
                    microtime(true) - $tableStartedAt,
                    4,
                ),
                'messages' =>
                    admin_database_usage_normalize_analyze_messages($messages),
            ];
        } catch (Throwable $exception) {
            $failedTables++;
            $tableReports[] = [
                'table_name' => $tableName,
                'status' => 'failed',
                'duration_seconds' => round(
                    microtime(true) - $tableStartedAt,
                    4,
                ),
                'messages' => [],
                'error' => $exception->getMessage(),
            ];
        }
    }

    $afterRows = admin_database_usage_table_rows($databaseName);
    $afterSummary = admin_database_usage_build_summary_from_rows(
        $databaseName,
        $afterRows,
        admin_database_usage_gallery_table_names(),
    );

    $report = [
        'ok' => $failedTables === 0,
        'database_name' => $databaseName,
        'table_count' => count($tableNames),
        'failed_table_count' => $failedTables,
        'table_reports' => $tableReports,
        'duration_seconds' => round(microtime(true) - $startedAt, 4),
        'started_at_utc' => gmdate('c', (int) $startedAt),
        'finished_at_utc' => gmdate('c'),
        'php_max_execution_time' => ini_get('max_execution_time'),
        'php_memory_limit' => ini_get('memory_limit'),
        'before_summary' => $beforeSummary,
        'after_summary' => $afterSummary,
        'total_bytes_delta' =>
            (int) ($afterSummary['total_bytes'] ?? 0)
                - (int) ($beforeSummary['total_bytes'] ?? 0),
        'gallery_bytes_delta' =>
            (int) ($afterSummary['gallery_bytes'] ?? 0)
                - (int) ($beforeSummary['gallery_bytes'] ?? 0),
        'row_estimate_delta' =>
            (int) ($afterSummary['table_rows_estimate'] ?? 0)
                - (int) ($beforeSummary['table_rows_estimate'] ?? 0),
        'gallery_row_estimate_delta' =>
            (int) ($afterSummary['gallery_rows_estimate'] ?? 0)
                - (int) ($beforeSummary['gallery_rows_estimate'] ?? 0),
        'error' => '',
    ];

    if (function_exists('Gallery\\Services\\admin_log_event')) {
        admin_log_event(
            'info',
            'database_usage.recomputed',
            'Admin recomputed database table statistics.',
            $report,
            [
                'category' => 'database',
                'severity' => $failedTables === 0 ? 'notice' : 'warning',
            ],
        );
    }

    return $report;
}

/**
 * Recompute one bounded batch of database table statistics through ANALYZE TABLE.
 *
 * @param int $offset Zero-based position of the next table to analyze.
 * @param int $batchSize Maximum number of tables to analyze in this request.
 * @return array{ok:bool,processed:int,total:int,failed_table_count:int,complete:bool,
 *     table_timings:list<array{table:string,seconds:float,ok:bool}>} Batch progress,
 *     failures and bounded per-table timings without SQL or exception text.
 */
function admin_database_usage_recompute_statistics_batch(
    int $offset,
    int $batchSize = ADMIN_DATABASE_USAGE_ANALYZE_BATCH_SIZE,
): array {
    $databaseName = storage_observer_call('db.current_database_name', static fn(): string => admin_database_usage_current_database_name());
    if ($databaseName === '') {
        throw new \RuntimeException(
            'Current database name could not be detected.',
        );
    }

    $rows = storage_observer_call('db.table_metadata', static fn(): array => admin_database_usage_table_rows(
        $databaseName,
    ));
    $tableNames = admin_database_usage_recomputable_table_names($rows);
    // ANALYZE can change size estimates, so use a stable name order for the browser cursor.
    sort($tableNames, SORT_NATURAL | SORT_FLAG_CASE);
    $total = count($tableNames);
    $offset = max(0, min($total, $offset));
    /**
     * Purpose: Bound the number of metadata refresh operations in one request.
     * @var int
     * Units: database tables per ANALYZE request.
     * Scope: resumable database usage recomputation batches.
     * Consumers: admin_database_usage_recompute_statistics_batch().
     * Rationale: cap request duration while allowing the persisted cursor to resume remaining tables.
     */
    $batchSize = max(1, min(
        ADMIN_DATABASE_USAGE_ANALYZE_BATCH_SIZE,
        $batchSize,
    ));
    $batch = array_slice($tableNames, $offset, $batchSize);
    $failed = 0;
    $tableTimings = [];

    foreach ($batch as $tableName) {
        $started = hrtime(true);
        $ok = true;
        try {
            storage_observer_call('db.analyze_table', static fn(): array => admin_database_usage_model_analyze_table(
                $tableName,
            ));
        } catch (Throwable) {
            $failed++;
            $ok = false;
        }
        // Convert monotonic nanoseconds to seconds; one record per bounded table.
        $tableTimings[] = [
            'table' => $tableName,
            'seconds' => max(0.0, (hrtime(true) - $started) / 1e9),
            'ok' => $ok,
        ];
    }

    $processed = $offset + count($batch);
    return [
        'ok' => true,
        'processed' => $processed,
        'total' => $total,
        'failed_table_count' => $failed,
        'complete' => $processed >= $total,
        'table_timings' => $tableTimings,
    ];
}

/**
 * Return table names that can be safely passed to ANALYZE TABLE.
 *
 * @param array<int,array<string,mixed>> $rows Table metadata rows with table_name/TABLE_NAME and engine/ENGINE fields.
 * @return list<string> Unique non-empty table names with a reported engine.
 */
function admin_database_usage_recomputable_table_names(array $rows): array
{
    $tableNames = [];
    foreach ($rows as $row) {
        $tableName = trim(
            (string) ($row['table_name'] ?? $row['TABLE_NAME'] ?? ''),
        );
        $engine = trim((string) ($row['engine'] ?? $row['ENGINE'] ?? ''));
        if ($tableName === '' || $engine === '') {
            continue;
        }
        $tableNames[] = $tableName;
    }
    return array_values(array_unique($tableNames));
}

/**
 * Normalize ANALYZE TABLE rows for admin logs.
 *
 * @param list<array<string,mixed>> $messages Raw ANALYZE TABLE result rows.
 * @return list<array{table:string,operation:string,message_type:string,message_text:string}> Normalized log-safe result rows.
 */
function admin_database_usage_normalize_analyze_messages(array $messages): array
{
    $normalized = [];
    foreach ($messages as $message) {
        $normalized[] = [
            'table' => (string) ($message['Table'] ?? $message['table'] ?? ''),
            'operation' => (string) ($message['Op'] ?? $message['op'] ?? ''),
            'message_type' => (string) (
                $message['Msg_type']
                ?? $message['msg_type']
                ?? ''
            ),
            'message_text' => (string) (
                $message['Msg_text']
                ?? $message['msg_text']
                ?? ''
            ),
        ];
    }
    return $normalized;
}

/**
 * Return the active database/schema name for the shared PDO connection.
 *
 * @return string Text result for the caller.
 */
function admin_database_usage_current_database_name(): string
{
    try {
        $databaseName = admin_database_usage_model_current_database_name();
        if ($databaseName !== '') {
            return $databaseName;
        }
    } catch (Throwable) {
    }
    $config = cms_config();
    return trim((string) ($config['database']['name'] ?? ''));
}

/**
 * Return raw table-size rows from information_schema.TABLES.
 *
 * @param string $databaseName Database name value.
 * @return list<array<string,mixed>> Raw database table metadata rows for the selected schema.
 */
function admin_database_usage_table_rows(string $databaseName): array
{
    return admin_database_usage_model_table_rows($databaseName);
}

/**
 * Build a safe unavailable-state payload.
 *
 * @param string $reason Reason value.
 * @return array<string,mixed> Safe unavailable-state payload with empty rows and the supplied diagnostic reason.
 */
function admin_database_usage_unavailable(string $reason): array
{
    return [
        'available' => false,
        'method' => 'information_schema',
        'database_name' => '',
        'table_count' => 0,
        'total_bytes' => 0,
        'data_bytes' => 0,
        'index_bytes' => 0,
        'gallery_bytes' => 0,
        'gallery_data_bytes' => 0,
        'gallery_index_bytes' => 0,
        'gallery_table_count' => 0,
        'gallery_percent_of_database' => 0.0,
        'operational_bytes' => 0,
        'table_rows_estimate' => 0,
        'gallery_rows_estimate' => 0,
        'largest_table_name' => '',
        'largest_table_bytes' => 0,
        'table_rows' => [],
        'gallery_table_rows' => [],
        'error' => $reason,
    ];
}

/**
 * Build a normalized usage summary from information_schema rows.
 *
 * @param string $databaseName Database name value.
 * @param array<int,array<string,mixed>> $rows Information-schema table rows with name, engine, data/index bytes, and estimated row fields.
 * @param list<string> $galleryTableNames Table names classified as gallery content.
 * @return array<string,mixed> Normalized database usage totals, availability metadata, and finalized overall and gallery table rows.
 */
function admin_database_usage_build_summary_from_rows(
    string $databaseName,
    array $rows,
    array $galleryTableNames,
): array {
    $galleryTableLookup = array_fill_keys(
        array_map('strtolower', $galleryTableNames),
        true,
    );
    $normalizedRows = [];
    $galleryRows = [];

    $totalBytes = 0;
    $dataBytes = 0;
    $indexBytes = 0;
    $galleryBytes = 0;
    $galleryDataBytes = 0;
    $galleryIndexBytes = 0;
    $rowEstimate = 0;
    $galleryRowEstimate = 0;
    $largestTableName = '';
    $largestTableBytes = 0;

    foreach ($rows as $row) {
        $normalized = admin_database_usage_normalize_table_row(
            $row,
            $galleryTableLookup,
        );
        if ((string) ($normalized['table_name'] ?? '') === '') {
            continue;
        }

        $bytes = (int) ($normalized['bytes'] ?? 0);
        $totalBytes += $bytes;
        $dataBytes += (int) ($normalized['data_bytes'] ?? 0);
        $indexBytes += (int) ($normalized['index_bytes'] ?? 0);
        $rowEstimate += (int) ($normalized['count'] ?? 0);

        if ($bytes > $largestTableBytes) {
            $largestTableBytes = $bytes;
            $largestTableName = (string) ($normalized['table_name'] ?? '');
        }

        if (!empty($normalized['is_gallery_table'])) {
            $galleryBytes += $bytes;
            $galleryDataBytes += (int) ($normalized['data_bytes'] ?? 0);
            $galleryIndexBytes += (int) ($normalized['index_bytes'] ?? 0);
            $galleryRowEstimate += (int) ($normalized['count'] ?? 0);
            $galleryRows[] = $normalized;
        }

        $normalizedRows[] = $normalized;
    }

    return [
        'available' => true,
        'method' => 'information_schema',
        'database_name' => $databaseName,
        'table_count' => count($normalizedRows),
        'total_bytes' => $totalBytes,
        'data_bytes' => $dataBytes,
        'index_bytes' => $indexBytes,
        'gallery_bytes' => $galleryBytes,
        'gallery_data_bytes' => $galleryDataBytes,
        'gallery_index_bytes' => $galleryIndexBytes,
        'gallery_table_count' => count($galleryRows),
        'gallery_percent_of_database' => $totalBytes > 0
            ? round(($galleryBytes / $totalBytes) * 100, 1)
            : 0.0,
        'operational_bytes' => max(0, $totalBytes - $galleryBytes),
        'table_rows_estimate' => $rowEstimate,
        'gallery_rows_estimate' => $galleryRowEstimate,
        'largest_table_name' => $largestTableName,
        'largest_table_bytes' => $largestTableBytes,
        'table_rows' => admin_database_usage_finalize_table_rows(
            $normalizedRows,
            $totalBytes,
            10,
        ),
        'gallery_table_rows' => admin_database_usage_finalize_table_rows(
            $galleryRows,
            $galleryBytes,
            10,
        ),
        'error' => '',
    ];
}

/**
 * Normalize one information_schema row for display and aggregation.
 *
 * @param array<string,mixed> $row One information-schema table row using database-native or normalized field names.
 * @param array<string,true> $galleryTableLookup Lowercase gallery table names mapped to true.
 * @return array{key:string,label:string,table_name:string,count:int,bytes:int,data_bytes:int,index_bytes:int,engine:string,is_gallery_table:bool} Normalized table usage row.
 */
function admin_database_usage_normalize_table_row(
    array $row,
    array $galleryTableLookup,
): array {
    $tableName = trim(
        (string) ($row['table_name'] ?? $row['TABLE_NAME'] ?? ''),
    );
    $dataBytes = max(0, (int) ($row['data_bytes'] ?? $row['DATA_LENGTH'] ?? 0));
    $indexBytes = max(
        0,
        (int) ($row['index_bytes'] ?? $row['INDEX_LENGTH'] ?? 0),
    );
    $rowCount = max(0, (int) ($row['table_rows'] ?? $row['TABLE_ROWS'] ?? 0));
    $engine = trim((string) ($row['engine'] ?? $row['ENGINE'] ?? ''));
    $isGalleryTable = isset($galleryTableLookup[strtolower($tableName)]);

    return [
        'key' =>
            'db-table-'
                . preg_replace('/[^a-z0-9_]+/i', '-', strtolower($tableName)),
        'label' => $tableName,
        'table_name' => $tableName,
        'count' => $rowCount,
        'bytes' => $dataBytes + $indexBytes,
        'data_bytes' => $dataBytes,
        'index_bytes' => $indexBytes,
        'engine' => $engine,
        'is_gallery_table' => $isGalleryTable,
    ];
}

/**
 * Sort table rows and add percentage values for chart rendering.
 *
 * @param array<int,array<string,mixed>> $rows Normalized table usage rows.
 * @param int $totalBytes Total bytes value.
 * @param int $limit Maximum number of items.
 * @return list<array{key:string,label:string,table_name:string,count:int,bytes:int,data_bytes:int,index_bytes:int,engine:string,is_gallery_table:bool,percent:float}> Rows sorted by descending bytes and annotated with their percentage of total bytes.
 */
function admin_database_usage_finalize_table_rows(
    array $rows,
    int $totalBytes,
    int $limit = ADMIN_DATABASE_USAGE_DEFAULT_TABLE_ROW_LIMIT,
): array {
    usort($rows, static function (array $left, array $right): int {
        $bytesCompare =
            (int) ($right['bytes'] ?? 0) <=> (int) ($left['bytes'] ?? 0);
        if ($bytesCompare !== 0) {
            return $bytesCompare;
        }
        return strnatcasecmp(
            (string) ($left['label'] ?? ''),
            (string) ($right['label'] ?? ''),
        );
    });

    if ($limit > 0 && count($rows) > $limit) {
        $rows = array_slice($rows, 0, $limit);
    }

    foreach ($rows as $index => $row) {
        $bytes = max(0, (int) ($row['bytes'] ?? 0));
        $rows[$index]['percent'] = $totalBytes > 0
            ? round(($bytes / $totalBytes) * 100, 1)
            : 0.0;
    }

    return $rows;
}
