<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_logs.php
 * Module Type: Controller
 *
 * Purpose:
 *   Handles request-level application logic for the related gallery feature.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Save explicit archive retention policies and authorize bounded archive parts
 *   - Return redirects, rendered views, or HTTP responses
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
 *   2026-12-10
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use RuntimeException;
use function Gallery\Controllers\cms_not_found;
use function Gallery\Core\base_url;
use function Gallery\Core\csrf_field;
use function Gallery\Core\e;
use function Gallery\Core\flash_message;
use function Gallery\Core\redirect_to;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Core\require_admin;
use function Gallery\Core\url_for;
use function Gallery\Core\verify_csrf;
use function Gallery\Services\app_setting;
use function Gallery\Services\delete_app_settings;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\set_app_setting;
use function Gallery\Services\t;
use function Gallery\Services\translation_interpolate;
use function Gallery\Services\translation_load_language;
use function Gallery\Views\view_render_admin_feature_flag;
use function Gallery\Views\view_render_admin_log_empty;
use function Gallery\Views\view_render_admin_log_page_heading;
use function Gallery\Views\view_render_admin_log_section_tabs;
use function Gallery\Views\view_render_admin_logs_live;
use function Gallery\Views\view_render_admin_log_incidents;
use function Gallery\Services\admin_log_incident_buffer;
use Gallery\Services\AdminLogIncidents;
use function Gallery\Views\view_render_admin_log_group_member_rows;
use function Gallery\Views\view_render_admin_log_table_rows;
use function Gallery\Views\view_render_admin_log_legacy_row;
use function Gallery\Views\view_render_admin_log_pagination;
use function Gallery\Views\view_render_admin_log_archive_pagination;
use function Gallery\Views\view_render_admin_log_archive_panel;
use function Gallery\Views\view_render_admin_log_archive_results;
use function Gallery\Views\view_render_admin_log_archive_segment_picker;
use function Gallery\Services\admin_log_archive_catalog_refresh;
use function Gallery\Services\admin_log_archive_delete_file;
use function Gallery\Services\admin_log_archive_file_name;
use function Gallery\Services\admin_log_archive_list;
use function Gallery\Services\admin_log_archive_maintenance_run;
use function Gallery\Services\admin_log_archive_path;
use function Gallery\Services\admin_log_archive_retention_options;
use function Gallery\Services\admin_log_archive_save_policy;
use function Gallery\Services\admin_log_archive_retention_mode;
use function Gallery\Services\admin_log_completed_archive_cleanup_enabled;
use function Gallery\Services\admin_log_completed_archive_retention_days;
use function Gallery\Services\admin_log_completed_archive_retention_options;
use function Gallery\Services\admin_log_archive_status;
use function Gallery\Services\admin_log_archive_member_chunks;
use function Gallery\Services\admin_log_archive_open_zip;
use function Gallery\Services\admin_log_archive_valid_date;
use function Gallery\Services\admin_log_archive_job_published_index;
use function Gallery\Services\admin_dashboard_format_bytes;
use function Gallery\Services\admin_log_event;
use function Gallery\Services\admin_log_category_options;
use function Gallery\Services\admin_log_context_array;
use function Gallery\Services\admin_log_count;
use function Gallery\Services\admin_log_create_export_zip_streamed;
use function Gallery\Services\admin_log_export_group_header_text;
use function Gallery\Services\admin_log_diagnostic_write_export;
use function Gallery\Services\admin_log_diagnostic_write_selection_export;
use function Gallery\Services\admin_log_export_temp_path;
use function Gallery\Services\admin_log_export_text;
use function Gallery\Services\admin_log_export_selection;
use function Gallery\Services\admin_log_selection_text_chunks;
use function Gallery\Services\admin_log_small_group_clipboard_text;
use function Gallery\Services\admin_log_filtered_text_chunks;
use function Gallery\Services\admin_log_export_zip_filename;
use function Gallery\Services\admin_log_find;
use function Gallery\Services\admin_log_group_hash_for_entry;
use function Gallery\Services\admin_log_group_member_export_batch;
use function Gallery\Services\admin_log_group_member_page;
use function Gallery\Services\admin_log_group_member_summary;
use function Gallery\Services\admin_log_grouped_count;
use function Gallery\Services\admin_log_grouped_list;
use function Gallery\Services\admin_log_list;
use function Gallery\Services\admin_log_export_zip_descriptor;
use function Gallery\Services\admin_log_severity_options;
use function Gallery\Services\admin_log_status_label;
use function Gallery\Services\admin_log_status_options;
use function Gallery\Services\admin_log_update_group_status;
use function Gallery\Services\admin_log_update_status;
use const Gallery\Core\ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE;
use const Gallery\Services\ADMIN_LOG_ARCHIVE_LIST_PAGE_SIZE;

/**
 * Administrative log controller model.
 *
 * This module renders and updates the admin log screen. It is deliberately small
 * and depends on the existing admin_log_* service functions. Keeping it separate
 * lets the diagnostics UI be improved later without touching the main dashboard,
 * public gallery rendering, uploads, or theme customisation code.
 *
 * Function names and request semantics are unchanged. This is a structural split,
 * not a behaviour rewrite.
 */

/**
 * Bound the number of ordered group members materialized during log export.
 * Type: int. Units: rows per page. Scope: one grouped Admin log export.
 * Consumers: admin_log_export() keyset paging loop.
 * Rationale: preserve the existing batch bound while limiting memory use.
 */
const ADMIN_LOG_GROUP_MEMBER_EXPORT_BATCH_SIZE = 250;

/**
 * Bound the archive links shown per expanded day.
 * Type: int. Units: archive parts per page. Scope: the Admin archive browser.
 * Consumers: Admin archive day view model and its server-side paging links.
 * Rationale: provide direct access while keeping expanded rows easy to scan.
 */
const ADMIN_LOG_ARCHIVE_PARTS_PER_PAGE = 10;

/**
 * Translate Admin log UI labels using the active language.
 *
 * The explicit English dictionary fallback keeps the logs page alive if only
 * this controller is updated during a partial deployment where the translation
 * service or active language pack is incomplete.
 */
if (!function_exists('admin_log_english_t')) {
    /**
     * Handle admin log translation with a safe partial-deployment fallback.
     *
     * Used by HTTP controller routing for this workflow.
     *
     * @param string $key Lookup key.
     * @param string|array<string,string|int|float>|null $fallback Translation fallback text or interpolation values.
     * @param array<string,string|int|float> $parameters Interpolation values keyed by placeholder name.
     * @return string Text result for the caller.
     */
    function admin_log_english_t(
        string $key,
        string|array|null $fallback = null,
        array $parameters = [],
    ): string {
        if (is_array($fallback)) {
            $parameters = $fallback;
            $fallback = null;
        }

        if (function_exists('Gallery\\Services\\t')) {
            return t($key, $fallback, $parameters);
        }

        $text = null;
        if (function_exists('Gallery\\Services\\translation_load_language')) {
            $englishStrings = translation_load_language('en');
            if (
                array_key_exists($key, $englishStrings)
                && is_string($englishStrings[$key])
            ) {
                $text = $englishStrings[$key];
            }
        }

        if ($text === null) {
            $text = $fallback ?? $key;
        }

        if (function_exists('Gallery\\Services\\translation_interpolate')) {
            return translation_interpolate($text, $parameters);
        }

        foreach ($parameters as $name => $value) {
            $text = str_replace(
                '{' . (string) $name . '}',
                (string) $value,
                $text,
            );
        }
        return $text;
    }
}

/**
 * Render admin log row.
 *
 * Used by HTTP controller routing for this workflow.
 *
 * @param array<string,mixed> $entry Log row fields, including optional context_json.
 * @param bool $withActions With actions value.
 * @return string Text result for the caller.
 */
function render_admin_log_row(array $entry, bool $withActions = false): string
{
    unset($withActions);
    $contextJson = '';
    if (!empty($entry['context_json'])) {
        $decoded = json_decode((string) $entry['context_json'], true);
        if (is_array($decoded) && $decoded !== []) {
            $encoded = json_encode(
                $decoded,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
            $contextJson = $encoded === false ? '' : $encoded;
        }
    }
    return view_render_admin_log_legacy_row($entry, $contextJson);
}

/**
 * Render a feature state indicator using the shared Admin feature-flag view.
 *
 * @param bool $enabled Whether the feature is enabled.
 * @param string $symbol Escaped symbol displayed with the feature state.
 * @param string $label Visible feature label.
 * @return string Rendered feature-state HTML.
 */
function render_admin_feature_flag(
    bool $enabled,
    string $symbol,
    string $label,
): string {
    return view_render_admin_feature_flag($enabled, e($symbol), $label);
}

/**
 * Return a normalized admin log time order key.
 *
 * @param ?string $timeSort Time sort value.
 * @return string Text result for the caller.
 */
function admin_log_normalize_time_sort(?string $timeSort): string
{
    return strtolower((string) $timeSort) === 'asc' ? 'asc' : 'desc';
}

/**
 * Collect the bounded filter coordinates shared by forms, links, and export requests.
 *
 * @param array<string,mixed> $input Request values or prepared filter coordinates.
 * @return array<string,string> Time range preset and its custom inputs when needed.
 */
function admin_log_time_range_input(array $input): array
{
    $preset = $input['time_range'] ?? 'all';
    $range = ['time_range' => is_string($preset) && strlen($preset) <= 16 ? $preset : 'invalid'];
    if ($range['time_range'] === 'custom') {
        foreach (['time_from_date', 'time_from_clock', 'time_to_date', 'time_to_clock'] as $name) {
            $value = $input[$name] ?? '';
            $range[$name] = is_string($value) && strlen($value) <= 10 ? $value : 'invalid';
        }
    }
    return $range;
}

/**
 * Resolve active filters for member listing and export routes with no persisted UI defaults.
 *
 * @param array<string,mixed> $input Request filter fields.
 * @return array<string,mixed> Validated semantic filters with fixed timestamp bounds.
 */
function admin_log_export_request_filters(array $input): array
{
    return [
        'category' => is_string($input['category'] ?? null) ? $input['category'] : '',
        'severities' => admin_log_normalize_severity_filter($input['severities'] ?? []),
        'q' => is_string($input['q'] ?? null) ? trim($input['q']) : '',
        'time_sort' => admin_log_normalize_time_sort(is_string($input['time_sort'] ?? null) ? $input['time_sort'] : null),
    ] + \Gallery\Services\admin_log_resolve_time_range(admin_log_time_range_input($input));
}

/**
 * Return the app-settings key used for the persistent admin log severity filter.
 *
 * @return string Text result for the caller.
 */
function admin_log_severity_filter_setting_key(): string
{
    return 'admin_logs_severity_filter_json';
}

/**
 * Return validated severity values while preserving the visible option order.
 *
 * @param scalar|null|array<array-key,scalar|null|array<array-key,scalar|null>> $rawValues Submitted severity value or a parsed nested query list.
 * @return list<string> Supported severity values in display order.
 */
function admin_log_normalize_severity_filter(mixed $rawValues): array
{
    // $values stores the submitted or decoded values before validation.
    $values = is_array($rawValues) ? $rawValues : [$rawValues];
    // $submitted stores normalized string values keyed for quick lookup.
    $submitted = [];
    foreach ($values as $value) {
        if (is_array($value)) {
            foreach ($value as $nestedValue) {
                $submitted[(string) $nestedValue] = true;
            }
            continue;
        }
        // Accept comma-separated values as a defensive fallback for hand-written URLs.
        foreach (explode(',', (string) $value) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $submitted[$part] = true;
            }
        }
    }

    // $normalized stores only severities that are supported by the current schema/UI.
    $normalized = [];
    foreach (array_keys(admin_log_severity_options()) as $severity) {
        if (isset($submitted[$severity])) {
            $normalized[] = $severity;
        }
    }
    return $normalized;
}

/**
 * Decode the persistent severity filter from app settings.
 *
 * @return list<string> Supported severity values in display order.
 */
function admin_log_persisted_severity_filter(): array
{
    // $encoded stores the JSON payload written by the logs filter form.
    $encoded = app_setting(admin_log_severity_filter_setting_key(), '[]');
    // $decoded stores candidate values before option validation.
    $decoded = json_decode((string) $encoded, true);
    return admin_log_normalize_severity_filter(
        is_array($decoded) ? $decoded : [],
    );
}

/**
 * Persist or clear the severity filter depending on the selected values.
 *
 * @param list<string> $severities Validated severity values; an empty list clears the saved filter.
 * @return void Saves the selected values or removes the setting for an empty selection.
 */
function admin_log_save_severity_filter(array $severities): void
{
    // Empty selection is explicit and means the default all-severities state.
    if ($severities === []) {
        delete_app_settings([admin_log_severity_filter_setting_key()]);
        return;
    }
    set_app_setting(admin_log_severity_filter_setting_key(), json_encode(
        array_values($severities),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ));
}

/**
 * Return true when the current request intentionally changes the severity filter.
 *
 * @return bool True when the condition matches.
 */
function admin_log_request_has_severity_filter_input(): bool
{
    return (
        array_key_exists('severity_filter_submitted', $_GET)
            || array_key_exists('severities', $_GET)
            || array_key_exists('severity', $_GET)
    );
}

/**
 * Resolve selected severities from reset action, request data, or persisted settings.
 *
 * @return list<string> Selected supported severity values in display order.
 */
function admin_log_resolve_selected_severities(): array
{
    if ((string) ($_GET['reset_severity'] ?? '') === '1') {
        admin_log_save_severity_filter([]);
        return [];
    }

    if (admin_log_request_has_severity_filter_input()) {
        // $rawValues stores the new multi-select field first, then legacy single severity values.
        $rawValues = $_GET['severities'] ?? $_GET['severity'] ?? [];
        $severities = admin_log_normalize_severity_filter($rawValues);
        admin_log_save_severity_filter($severities);
        return $severities;
    }

    return admin_log_persisted_severity_filter();
}

/**
 * Build compact human-readable text for the active severity filter.
 *
 * @param list<string> $selectedSeverities Selected supported severity identifiers.
 * @return string Text result for the caller.
 */
function admin_log_severity_filter_summary(array $selectedSeverities): string
{
    if ($selectedSeverities === []) {
        return admin_log_english_t(
            'admin.logs.severity_filter_all_summary',
            'All severities are shown.',
        );
    }

    // $labels stores labels in the same order as the checkbox list.
    $labels = [];
    foreach (admin_log_severity_options() as $value => $label) {
        if (in_array($value, $selectedSeverities, true)) {
            $labels[] = $label;
        }
    }
    return admin_log_english_t(
        'admin.logs.severity_filter_active_summary',
        'Active severities: {values}',
        ['values' => implode(', ', $labels)],
    );
}

/**
 * Return supported admin log page-size choices.
 *
 * @return list<int> Supported page-size choices in ascending order.
 */
function admin_log_page_size_options(): array
{
    return [10, 50, 150, 500];
}

/**
 * Return a validated admin log page size.
 *
 * @param scalar|null $value Requested row count before allowlist normalization.
 * @return int Integer result for the caller.
 */
function admin_log_normalize_page_size(mixed $value): int
{
    // $pageSize stores the requested visible row count.
    $pageSize = (int) $value;
    return in_array($pageSize, admin_log_page_size_options(), true)
        ? $pageSize
        : 150;
}

/**
 * Return a validated admin log page number.
 *
 * @param scalar|null $value Requested one-based page number.
 * @return int Integer result for the caller.
 */
function admin_log_normalize_page_number(mixed $value): int
{
    return max(1, (int) $value);
}

/**
 * Return whether similar admin log events should be grouped.
 *
 * @param scalar|null $value Submitted group-toggle value.
 * @return bool True when the condition matches.
 */
function admin_log_grouping_enabled(mixed $value): bool
{
    return (string) $value !== '0';
}

/**
 * Return the compact result count text used above the admin log table.
 *
 * @param int $shown Shown value.
 * @param int $total Total value.
 * @param bool $grouped Grouped value.
 * @return string Text result for the caller.
 */
function admin_log_result_count_text(
    int $shown,
    int $total,
    bool $grouped,
): string {
    // $unit stores the visible item type so grouped counts are not confused with raw log rows.
    $unit = $grouped
        ? admin_log_english_t('admin.logs.grouped_rows', 'groups')
        : admin_log_english_t('admin.logs.raw_rows', 'log rows');
    return admin_log_english_t(
        'admin.logs.result_count',
        '{shown} shown of {total} {unit}',
        [
            'shown' => $shown,
            'total' => $total,
            'unit' => $unit,
        ],
    );
}

/**
 * Return the visible range text for the current admin log page.
 *
 * @param int $page Page number or page data.
 * @param int $perPage Items per page.
 * @param int $total Total value.
 * @return string Text result for the caller.
 */
function admin_log_page_range_text(int $page, int $perPage, int $total): string
{
    if ($total <= 0) {
        return admin_log_english_t(
            'admin.logs.page_range_empty',
            'No matching log rows.',
        );
    }
    // $from stores the first one-based visible row number.
    $from = (($page - 1) * $perPage) + 1;
    // $to stores the last one-based visible row number.
    $to = min($total, $from + $perPage - 1);
    return admin_log_english_t(
        'admin.logs.page_range',
        'Showing {from}-{to} of {total}',
        [
            'from' => $from,
            'to' => $to,
            'total' => $total,
        ],
    );
}

/**
 * Render admin log pagination controls.
 *
 * @param int $page Page number or page data.
 * @param int $totalPages Total pages value.
 * @param int $total Total value.
 * @param int $perPage Items per page.
 * @return string Text result for the caller.
 */
function render_admin_log_pagination(
    int $page,
    int $totalPages,
    int $total,
    int $perPage,
): string {
    $page = max(1, $page);
    $totalPages = max(1, $totalPages);
    $previousPage = max(1, $page - 1);
    $nextPage = min($totalPages, $page + 1);
    $pages = [1, $page - 1, $page, $page + 1, $totalPages];
    $pages = array_values(array_unique(array_filter(
        $pages,
        static fn(int $candidate): bool => (
            $candidate >= 1 && $candidate <= $totalPages
        ),
    )));
    sort($pages);
    $links = [];
    $lastPage = 0;
    foreach ($pages as $pageNumber) {
        $links[] = [
            'page' => $pageNumber,
            'current' => $pageNumber === $page,
            'gap_before' => $lastPage > 0 && $pageNumber > ($lastPage + 1),
            'url' => $pageNumber === $page
                ? ''
                : admin_log_filter_url(['log_page' => $pageNumber]),
        ];
        $lastPage = $pageNumber;
    }
    return view_render_admin_log_pagination([
        'page' => $page,
        'total_pages' => $totalPages,
        'range_label' => admin_log_page_range_text($page, $perPage, $total),
        'aria_label' => admin_log_english_t('pagination.label', 'Pagination'),
        'previous_url' => admin_log_filter_url(['log_page' => $previousPage]),
        'previous_label' => admin_log_english_t(
            'pagination.previous',
            'Previous',
        ),
        'next_url' => admin_log_filter_url(['log_page' => $nextPage]),
        'next_label' => admin_log_english_t('pagination.next', 'Next'),
        'status_label' => admin_log_english_t(
            'pagination.status',
            'Page {current} of {total}',
            ['current' => $page, 'total' => $totalPages],
        ),
        'links' => $links,
    ]);
}

/**
 * Build the admin log URL while preserving active filters.
 *
 * @param array<string,string|int|bool|array> $overrides Query parameters that replace preserved filter values.
 * @return string Text result for the caller.
 */
function admin_log_filter_url(array $overrides = []): string
{
    // $params stores query parameters that should remain stable across filter and sort clicks.
    $params = [
        'category' => (string) ($_GET['category'] ?? ''),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'time_sort' => admin_log_normalize_time_sort(
            (string) ($_GET['time_sort'] ?? 'desc'),
        ),
        'per_page' => admin_log_normalize_page_size($_GET['per_page'] ?? 150),
        'grouped' => admin_log_grouping_enabled($_GET['grouped'] ?? '1')
            ? '1'
            : '0',
        'log_page' => admin_log_normalize_page_number($_GET['log_page'] ?? 1),
    ];

    $params += admin_log_time_range_input($_GET);

    // Preserve multi-select severities when building sort links. Legacy single severity links
    // are normalized into the new array-shaped query parameter.
    $activeSeverities = admin_log_request_has_severity_filter_input()
        ? admin_log_normalize_severity_filter(
            $_GET['severities'] ?? $_GET['severity'] ?? [],
        )
        : admin_log_persisted_severity_filter();
    if ($activeSeverities !== []) {
        $params['severities'] = $activeSeverities;
        $params['severity_filter_submitted'] = '1';
    }

    foreach ($overrides as $key => $value) {
        $params[(string) $key] = $value;
    }
    foreach ($params as $key => $value) {
        if ($value === '' || $value === null || $value === []) {
            unset($params[$key]);
        }
    }
    return url_for('admin_logs', $params);
}

/**
 * Prepare one bounded chunk of raw grouped Admin log instances for the view.
 *
 * @param array<int,array<string,int|string|null>> $members Raw group rows with scalar database fields.
 * @param int $startIndex Zero-based index of the first rendered member.
 * @return array<int,array<string,int|string|null>> Member rows with export URLs, indexes and serialized contexts.
 */
function admin_log_group_member_view_models(
    array $members,
    int $startIndex = 0,
): array {
    $viewModels = [];
    foreach ($members as $index => $member) {
        if (!is_array($member)) {
            continue;
        }
        $context = admin_log_context_array($member);
        $member['display_index'] = max(0, $startIndex) + $index + 1;
        $member['export_url'] = url_for('admin_log_export', [
            'id' => (int) ($member['id'] ?? 0),
        ]);
        $member['context_compact_json'] = $context !== []
            ? (string) json_encode(
                $context,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )
            : '';
        $viewModels[] = $member;
    }
    return $viewModels;
}

/**
 * Render one bounded chunk of raw grouped admin log instances.
 *
 * @param array<int,array<string,int|string|null>> $members Raw group rows with scalar database fields.
 * @param int $startIndex Zero-based index of the first rendered member.
 * @return string Text result for the caller.
 */
function render_admin_log_group_member_rows(
    array $members,
    int $startIndex = 0,
): string {
    return view_render_admin_log_group_member_rows(
        admin_log_group_member_view_models($members, $startIndex),
        admin_log_english_t('admin.logs.request_prefix', 'Request'),
        admin_log_export_labels(),
    );
}

/**
 * Return labels shared by Admin log table row rendering.
 *
 * @return array<string, string> Localized presentation labels.
 */
function admin_log_table_row_labels(): array
{
    return array_merge(admin_log_export_labels(), [
        'group_count_one' => admin_log_english_t(
            'admin.logs.group_count_one',
            'entry',
        ),
        'group_count_many' => admin_log_english_t(
            'admin.logs.group_count_many',
            'entries',
        ),
        'save_details_txt' => admin_log_english_t(
            'admin.logs.save_details_txt',
            'Save details as TXT',
        ),
        'log_id' => admin_log_english_t('admin.logs.log_id', 'Log ID'),
        'group_count' => admin_log_english_t(
            'admin.logs.group_count',
            'Grouped entries',
        ),
        'first_seen' => admin_log_english_t(
            'admin.logs.first_seen',
            'First seen',
        ),
        'latest_seen' => admin_log_english_t(
            'admin.logs.latest_seen',
            'Latest seen',
        ),
        'created_at' => admin_log_english_t(
            'admin.logs.created_at',
            'Created at',
        ),
        'level' => admin_log_english_t('admin.logs.level', 'Level'),
        'severity' => admin_log_english_t('admin.logs.severity', 'Severity'),
        'category' => admin_log_english_t('admin.logs.category', 'Category'),
        'route' => admin_log_english_t('admin.logs.route', 'Route'),
        'request_id' => admin_log_english_t(
            'admin.logs.request_id',
            'Request ID',
        ),
        'all_instances' => admin_log_english_t(
            'admin.logs.all_instances',
            'All grouped instances',
        ),
        'instances_lazy_hint' => admin_log_english_t(
            'admin.logs.instances_lazy_hint',
            'Open this section to load raw instances in small batches.',
        ),
        'load_more_instances' => admin_log_english_t(
            'admin.logs.load_more_instances',
            'Load more instances',
        ),
        'grouped_row_note' => admin_log_english_t(
            'admin.logs.grouped_row_note',
            'Grouped row; showing one representative entry.',
        ),
        'message' => admin_log_english_t('admin.logs.message', 'Message'),
        'details' => admin_log_english_t('admin.logs.details', 'Details'),
        'context_match' => admin_log_english_t(
            'admin.logs.context_match',
            'Match in details',
        ),
        'request_prefix' => admin_log_english_t(
            'admin.logs.request_prefix',
            'Request',
        ),
    ]);
}

/**
 * Prepare localized labels for compact log export controls and feedback.
 * @return array<string,string> Labels shared by live and lazy-rendered controls.
 */
function admin_log_export_labels(): array
{
    $defaults = [
        'copy' => 'Copy log',
        'save' => 'Save log',
        'copy_group' => 'Copy entire group',
        'save_group' => 'Save entire group',
        'copy_logs' => 'Copy logs',
        'save_logs' => 'Save logs',
        'save_diagnostic' => 'Save diagnostic summary',
        'selected' => 'Selected',
        'this_page' => 'This page',
        'all_filtered' => 'All filtered',
        'select_page' => 'Select this page',
        'select_log' => 'Select log',
        'export_scope' => 'Export scope',
        'selection_count' => '{count} selected',
        'copying' => 'Copying…',
        'copied' => 'Copied.',
        'export_failed' => 'Unable to export logs. Please try again.',
        'export_session_expired' => 'Your Admin session ended. Sign in again and retry the export.',
        'select_first' => 'Select at least one log.',
        'manual_copy' => 'Copy the text below with Ctrl+C or ⌘C.',
        'close' => 'Close',
        'preparing' => 'TXT download started.',
    ];
    $labels = [];
    foreach ($defaults as $key => $fallback) {
        $labels[$key] = admin_log_english_t(
            'admin.logs.actions.' . $key,
            $fallback,
        );
    }
    foreach ([
        'title' => 'Export jobs',
        'pause' => 'Pause',
        'resume' => 'Resume',
        'download' => 'Download',
        'cancel' => 'Cancel',
        'delete' => 'Delete',
        'clear' => 'Clear completed exports',
        'replace' => 'Replace my oldest completed export if full',
        'start_complete' => 'Start complete TXT export',
        'manifest' => 'Download manifest',
        'bundle' => 'Download complete ZIP',
        'parts' => 'ZIP parts',
        'storage' => '{retained}/{limit} retained · {active} active · {used}/{quota} MiB',
        'estimating' => 'Estimating',
        'estimate' => '{rate} records/s · about {seconds} s left',
        'all' => 'All logs',
        'start_zip' => 'Start the resumable ZIP export from Admin Logs.',
        'queued' => 'Preparing',
        'building' => 'Exporting',
        'verifying' => 'Verifying',
        'assembling' => 'Assembling',
        'hashing' => 'Finalizing',
        'publishing' => 'Finalizing',
        'retrying' => 'Waiting to retry',
        'completed' => 'Completed',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
    ] as $key => $fallback) {
        $labels['job_' . $key] = t(
            'admin.logs.export_jobs.' . $key,
            $fallback,
        );
    }
    $labels['clipboard_limit'] = t(
        'admin.logs.actions.clipboard_limit',
        'This selection is too large to copy at once. Narrow the selection or use Complete TXT export.',
    );
    foreach ([
        'busy' => 'Another complete export is active. Try again when it finishes.',
        'recovery' => 'Export storage needs recovery. Existing work was left unchanged.',
        'job_limit' => 'The export job limit was reached. Delete a previous export and try again.',
        'byte_limit' => 'The export storage quota was reached. Delete a previous export and try again.',
        'artifact_limit' => 'A log record exceeds the export size limit.',
    ] as $code => $fallback) {
        $labels['export_queue_' . $code] = t(
            'admin.logs.export_queue_' . $code,
            $fallback,
        );
    }
    return $labels;
}

/**
 * Prepare Admin log entries for presentation without leaking service calls into the view.
 *
 * @param array<int,array<string,int|string|null>> $logs Raw or grouped database rows with scalar fields.
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Active filters preserved by grouped export actions.
 * @return array<int,array<string,int|string|null>> Rows with selection tokens, export URLs and serialized presentation contexts.
 */
function admin_log_table_row_view_models(
    array $logs,
    array $filters = [],
): array
{
    $viewModels = [];
    foreach ($logs as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $context = [];
        if (!empty($entry['context_json'])) {
            $decoded = json_decode((string) $entry['context_json'], true);
            $context = is_array($decoded) ? $decoded : [];
        }
        $groupCount = max(1, (int) ($entry['group_count'] ?? 1));
        $entry['selection_value'] = $groupCount > 1
        && !empty($entry['group_hash'])
            ? 'group:' . (string) $entry['group_hash']
            : (string) (int) ($entry['id'] ?? 0);
        $exportParams = ['id' => (int) ($entry['id'] ?? 0)];
        if ($groupCount > 1 && !empty($entry['group_hash'])) {
            $exportParams['group'] = (string) $entry['group_hash'];
            foreach ([
                'category' => (string) ($filters['category'] ?? ''),
                'severities' => (array) ($filters['severities'] ?? []),
                'q' => (string) ($filters['q'] ?? ''),
            ] + admin_log_time_range_input($filters) as $name => $value) {
                if ($value !== '' && $value !== []) {
                    $exportParams[$name] = $value;
                }
            }
        }
        $entry['export_url'] = url_for('admin_log_export', $exportParams);
        $entry['export_token'] =
            (string) (int) ($entry['id'] ?? 0)
            . (
                isset($exportParams['group'])
                    ? ':' . $exportParams['group']
                    : ''
            );
        $entry['single_export_url'] = url_for('admin_log_export', [
            'id' => (int) ($entry['id'] ?? 0),
        ]);
        $entry['members_url'] = $groupCount > 1 && !empty($entry['group_hash'])
            ? url_for('admin_log_group_members', [
                'id' => (int) ($entry['id'] ?? 0),
                'group' => (string) $entry['group_hash'],
            ] + array_intersect_key($exportParams, array_flip([
                'category', 'severities', 'q', 'time_range',
                'time_from_date', 'time_from_clock', 'time_to_date', 'time_to_clock',
            ])))
            : '';
        $entry['context_pretty_json'] = $context !== []
            ? (string) json_encode(
                $context,
                JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES,
            )
            : '';
        $viewModels[] = $entry;
    }
    return $viewModels;
}

/**
 * Render the admin log table rows for normal page loads and live search responses.
 *
 * @param list<array<string,int|string|null>> $logs Raw or grouped log rows with id, event_key, message, context_json and optional category, timing and transport metadata.
 * @param string $query Active controller-normalized search text, empty for an unfiltered listing.
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Active filters preserved by grouped export actions.
 * @return string Escaped table-row markup with an optional indication of a match inside collapsed details.
 */
function render_admin_log_table_rows(
    array $logs,
    string $query = '',
    array $filters = [],
): string
{
    return view_render_admin_log_table_rows(
        admin_log_table_row_view_models($logs, $filters),
        admin_log_table_row_labels(),
        $query,
    );
}

/**
 * Normalize the filesystem archive browser page number.
 *
 * @param scalar|array<int|string,mixed>|null $value Request scalar or unusable value from the query string.
 * @return int One-based page number.
 */
function admin_log_archive_page_number(mixed $value): int
{
    return is_scalar($value) ? max(1, (int) $value) : 1;
}

/**
 * Normalize an archive date filter to a year, month, day or empty selection.
 * @param scalar|array<int|string,mixed>|null $value Submitted date prefix, with non-text values treated as empty.
 * @return string Canonical ISO date prefix, or an empty string for all dates.
 */
function admin_log_archive_date_filter(mixed $value): string
{
    $value = is_string($value) ? trim($value) : '';
    return preg_match('/\A[0-9]{4}(?:-(?:0[1-9]|1[0-2])(?:-[0-9]{2})?)?\z/', $value) === 1
        && (strlen($value) !== 10 || admin_log_archive_valid_date($value))
        ? $value : '';
}

/**
 * Build an Admin Logs URL for one archive browser page with its date filter.
 *
 * @param int $archivePage Archive browser page number.
 * @return string URL for the caller.
 */
function admin_log_archive_page_url(int $archivePage): string
{
    $params = ['section' => 'maintenance', 'archive_page' => max(1, $archivePage)];
    $filter = admin_log_archive_date_filter($_GET['archive_date'] ?? null);
    if ($filter !== '') {
        $params['archive_date'] = $filter;
    }
    return url_for('admin_logs', $params);
}

/**
 * Build filesystem archive pagination presentation state.
 *
 * @param int $page Current archive page.
 * @param int $pages Total archive pages.
 * @return array<string, mixed> Presentation-only pagination model.
 */
function admin_log_archive_pagination_view_model(int $page, int $pages): array
{
    $page = max(1, $page);
    $pages = max(1, $pages);
    return [
        'visible' => $pages > 1,
        'previous_url' => $page > 1
            ? admin_log_archive_page_url($page - 1)
            : '',
        'next_url' => $page < $pages
            ? admin_log_archive_page_url($page + 1)
            : '',
        'aria_label' => admin_log_english_t(
            'admin.logs.archive.pagination_aria',
            'Archived log pages',
        ),
        'previous_label' => admin_log_english_t(
            'pagination.previous',
            'Previous',
        ),
        'next_label' => admin_log_english_t('pagination.next', 'Next'),
        'status_label' => admin_log_english_t(
            'pagination.page_of',
            'Page {page} of {pages}',
            [
                'page' => (string) $page,
                'pages' => (string) $pages,
            ],
        ),
    ];
}

/**
 * Render Admin log archive pagination.
 *
 * @param int $page Current archive page.
 * @param int $pages Total archive pages.
 * @return string Rendered pagination HTML.
 */
function render_admin_log_archive_pagination(int $page, int $pages): string
{
    return view_render_admin_log_archive_pagination(admin_log_archive_pagination_view_model(
        $page,
        $pages,
    ));
}

/**
 * Prepare localized retention settings and archive observability for the view.
 *
 * @param array{retention_days?:int,orphan_cleanup?:array<string,mixed>,job_progress?:array<string,mixed>,last_result?:array<string,mixed>,archive?:array<string,mixed>,archive_catch_up?:array<string,mixed>,catalog?:array<string,mixed>,completed_archive_cleanup?:array<string,mixed>,backlog?:array<string,mixed>,next_run_at?:int,phase?:string,blocked_reason?:string,safe_reason?:string,active_work_bytes?:int} $status Current scheduler observations, job and cleanup receipts, and configured live retention.
 * @return array{settings:array<string,int|string|bool>,summary:array<string,string>,status:array<string,mixed>,labels:array<string,string>,live_retention_options:list<array{value:string,label:string}>,archive_retention_options:list<array{value:string,label:string}>,action_url:string,csrf_html:string,run_effect:string,editing:bool} Localized policy controls, compact progress and maintenance evidence.
 */
function admin_log_archive_policy_view_model(array $status): array
{
    $orphan = is_array($status['orphan_cleanup'] ?? null)
        ? $status['orphan_cleanup']
        : [];
    $orphanInventory = is_array($orphan['inventory'] ?? null)
        ? $orphan['inventory']
        : (is_array($orphan['cursor']['inventory'] ?? null)
            ? $orphan['cursor']['inventory']
            : []);
    $job = is_array($status['job_progress'] ?? null)
        ? $status['job_progress']
        : (is_array($status['last_result'] ?? null)
            ? $status['last_result']
            : []);
    $catalog = (array) ($status['catalog'] ?? []);
    $zipCount = isset($catalog['archive_count'], $catalog['segment_count'])
        ? (int) $catalog['archive_count'] + (int) $catalog['segment_count'] : null;
    $completedCleanup = is_array($status['completed_archive_cleanup'] ?? null)
        ? $status['completed_archive_cleanup']
        : [];
    $archive = is_array($status['archive'] ?? null)
        ? $status['archive']
        : [];
    $archiveCatchUp = is_array($status['archive_catch_up'] ?? null)
        ? $status['archive_catch_up']
        : [];
    $analysis = is_array($status['backlog'] ?? null)
        ? $status['backlog']
        : [];
    $eligibleBacklogRows = ($analysis['available'] ?? true) !== false
        && array_key_exists('eligible_rows', $analysis)
        && $analysis['eligible_rows'] !== null
        ? max(0, (int) $analysis['eligible_rows'])
        : null;
    $liveDays = max(0, (int) ($status['retention_days'] ?? 30));
    $mode = admin_log_archive_retention_mode();
    $archivingOff = $mode === 'delete' || $liveDays === 0;
    $cleanupEnabled = admin_log_completed_archive_cleanup_enabled();
    $archiveDays = admin_log_completed_archive_retention_days();
    $nextRunAt = max(0, (int) ($status['next_run_at'] ?? 0));
    $archiveNextRunAt = $nextRunAt;
    $orphanNextAt = max(0, (int) ($orphan['next_scan_at'] ?? 0));
    if ($orphanNextAt > 0 && ($nextRunAt === 0 || $orphanNextAt < $nextRunAt)) {
        $nextRunAt = $orphanNextAt;
    }
    $blockedReason = (string) (
        $status['blocked_reason'] ?? $status['safe_reason'] ?? ''
    );
    if ($blockedReason === '') {
        $blockedReason = (string) ($job['safe_reason'] ?? '');
    }
    if (
        $blockedReason === ''
        && (array_key_exists('ok', $job) && empty($job['ok']) || !empty($job['busy']))
    ) {
        $blockedReason = (string) ($job['reason'] ?? '');
    }
    $cleanupPhase = (string) ($orphan['phase'] ?? '');
    $cleanupPhaseLabel = $cleanupPhase === ''
        ? null
        : admin_log_english_t(
            'admin.logs.archive_policy.cleanup_phase.' . $cleanupPhase,
            $cleanupPhase,
        );
    $archivePhase = (string) ($archive['phase'] ?? '');
    $archivePhaseLabel = $archivePhase === ''
        ? null
        : admin_log_english_t(
            'admin.logs.archive_policy.phase.' . $archivePhase,
            $archivePhase,
        );
    $cleanupInventory = is_array($orphan['inventory'] ?? null)
        ? $orphan['inventory']
        : [];
    $cleanupPending = empty($cleanupInventory['complete'])
        || !empty($orphan['cursor'])
        || (string) ($orphan['retry_reason'] ?? '') !== '';
    if ((string) ($archive['retry_reason'] ?? '') !== ''
        && ($archive['retry_reason'] ?? '') !== 'archive_workspace_busy') {
        $archiveState = 'failed';
    } elseif (($archive['retry_reason'] ?? '') === 'archive_workspace_busy') {
        $archiveState = 'waiting';
    } elseif (($archive['phase'] ?? '') === 'caught_up'
        && $eligibleBacklogRows === 0) {
        $archiveState = 'caught_up';
    } elseif ((int) ($archive['no_progress_attempts'] ?? 0)
            >= \Gallery\Services\ADMIN_LOG_ARCHIVE_STALLED_ATTEMPT_THRESHOLD
        && ($archive['phase'] ?? '') !== 'caught_up'
        && !$cleanupPending) {
        $archiveState = 'stalled';
    } elseif ($cleanupPending || $nextRunAt > time()) {
        $archiveState = 'waiting';
    } else {
        $archiveState = ($archive['last_attempt_at'] ?? '') !== ''
            ? 'due'
            : 'waiting';
    }
    $cleanupNextScan = $orphanNextAt > 0
        ? date('Y-m-d H:i:s', $orphanNextAt)
        : ((string) ($orphan['retry_reason'] ?? '') !== ''
            && $nextRunAt > 0
            ? date('Y-m-d H:i:s', $nextRunAt)
            : ($cleanupPending
                ? admin_log_english_t(
                'admin.logs.archive_policy.next_eligible_request',
                'Next eligible request',
            )
                : null));
    $archiveNextRun = $archiveNextRunAt > 0
        ? date('Y-m-d H:i:s', $archiveNextRunAt)
        : ($archiveState === 'due'
            ? admin_log_english_t(
                'admin.logs.archive_policy.next_eligible_request',
                'Next eligible request',
            )
            : null);
    $archiveDisplayState = $archivingOff ? 'disabled' : $archiveState;
    $storedPhase = (string) (
        $status['phase']
        ?? $job['worker_state']
        ?? $job['reason']
        ?? $orphan['phase']
        ?? ''
    );

    $liveOptions = [];
    foreach (admin_log_archive_retention_options() as $days) {
        $liveOptions[] = [
            'value' => (string) $days,
            'label' => $days === 0
                ? admin_log_english_t('common.forever', 'Forever')
                : admin_log_english_t('common.days_count', '{count} days', [
                    'count' => (string) $days,
                ]),
        ];
    }
    $archiveOptions = [];
    foreach (admin_log_completed_archive_retention_options() as $days) {
        $archiveOptions[] = [
            'value' => (string) $days,
            'label' => $days === 0
                ? admin_log_english_t('common.forever', 'Forever')
                : admin_log_english_t('common.days_count', '{count} days', [
                    'count' => (string) $days,
                ]),
        ];
    }

    $statusValues = [
        'completed_zip_count' => $zipCount !== null && ($zipCount > 0 || !empty($catalog['complete']))
            ? (string) $zipCount : null,
        'temporary_inventory_state' => array_key_exists('complete', $orphanInventory)
            ? admin_log_english_t(
                !empty($orphanInventory['complete'])
                    ? 'admin.logs.archive_policy.inventory_complete'
                    : 'admin.logs.archive_policy.inventory_partial',
                !empty($orphanInventory['complete']) ? 'Complete' : 'Partial',
            )
            : null,
        'inventory_state' => match ($catalog['state'] ?? null) {
            'complete' => admin_log_english_t('admin.logs.archive_policy.inventory_complete', 'Complete'),
            'partial' => admin_log_english_t('admin.logs.archive_policy.inventory_partial', 'Partial'),
            default => null,
        },
        'active_work_bytes' => isset($status['active_work_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $status['active_work_bytes']))
            : (isset($job['active_work_bytes'])
                ? admin_dashboard_format_bytes(max(0, (int) $job['active_work_bytes']))
                : null),
        'orphan_work_bytes' => isset($orphanInventory['orphan_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $orphanInventory['orphan_bytes']))
            : null,
        'unknown_bytes' => isset($orphanInventory['unknown_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $orphanInventory['unknown_bytes']))
            : null,
        'eligible_bytes' => isset($orphanInventory['eligible_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $orphanInventory['eligible_bytes']))
            : null,
        'confirmed_removed_files' => isset($orphan['removed_files'])
            ? (string) max(0, (int) $orphan['removed_files']) : null,
        'confirmed_removed_bytes' => isset($orphan['removed_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $orphan['removed_bytes']))
            : null,
        'expired_archives_removed' => isset($completedCleanup['removed_files'])
            ? (string) max(0, (int) $completedCleanup['removed_files']) : null,
        'expired_archive_bytes_removed' => isset($completedCleanup['removed_bytes'])
            ? admin_dashboard_format_bytes(max(0, (int) $completedCleanup['removed_bytes']))
            : null,
        'last_cleanup_at' => $orphan['last_cleanup_at'] ?? null,
        'cleanup_phase' => $cleanupPhaseLabel,
        'cleanup_phase_raw' => $cleanupPhase !== '' ? $cleanupPhase : null,
        'cleanup_last_attempt_at' => $orphan['last_attempt_at'] ?? null,
        'cleanup_last_progress_at' => $orphan['last_progress_at'] ?? null,
        'cleanup_retry_reason' => (string) ($orphan['retry_reason'] ?? '') !== ''
            ? (string) $orphan['retry_reason']
            : null,
        'cleanup_next_scan_at' => $cleanupNextScan,
        'next_check_at' => $nextRunAt > 0
            ? date('Y-m-d H:i:s', $nextRunAt)
            : null,
        'archive_last_attempt_at' => $archive['last_attempt_at'] ?? null,
        'archive_state' => admin_log_english_t(
            'admin.logs.archive_policy.archive_state.' . $archiveDisplayState,
            $archiveDisplayState === 'disabled'
                ? 'Archiving is off by policy'
                : ucfirst($archiveDisplayState),
        ),
        'archive_policy_off' => $archivingOff,
        'archive_last_success_at' => $archive['last_success_at'] ?? null,
        'archive_last_progress_at' => $archive['last_progress_at'] ?? null,
        'archive_last_published_at' => $archive['last_published_at'] ?? null,
        'archive_next_run_at' => $archiveNextRun,
        'archive_retry_reason' => (string) ($archive['retry_reason'] ?? '') !== ''
            ? (string) $archive['retry_reason']
            : null,
        'archive_phase' => $archivePhaseLabel,
        'archive_phase_raw' => $archivePhase !== '' ? $archivePhase : null,
        'archive_phase_summary' => $archivingOff
            || $archivePhase === '' || $archivePhase === 'caught_up'
            ? null
            : $archivePhaseLabel,
        'archive_published_date' => (string) (
            $archive['last_published_date'] ?? ''
        ),
        'archive_published_rows' => isset($archive['last_published_rows'])
            ? (string) max(0, (int) $archive['last_published_rows'])
            : null,
        'catch_up_published_archives' => isset(
            $archiveCatchUp['published_archives'],
        )
            ? (string) max(0, (int) $archiveCatchUp['published_archives'])
            : null,
        'catch_up_published_rows' => isset($archiveCatchUp['published_rows'])
            ? (string) max(0, (int) $archiveCatchUp['published_rows'])
            : null,
        'backlog_rows' => $eligibleBacklogRows !== null
            ? (string) $eligibleBacklogRows
            : null,
        'job_progress' => $job,
        'reconciled_rows' => isset($job['reconciled_rows'])
            ? (string) max(0, (int) $job['reconciled_rows'])
            : null,
        'phase' => $storedPhase !== '' ? $storedPhase : null,
        'blocked_reason' => $blockedReason !== '' ? $blockedReason : null,
        'archive_retry_message' => !$archivingOff
            && ($archive['retry_reason'] ?? '') === 'archive_workspace_busy'
            ? admin_log_english_t(
                'admin.logs.archive_policy.archive_waiting_busy',
                'Archive work is waiting for the workspace to become available.',
            )
            : null,
        'cleanup_retry_message' => ($orphan['retry_reason'] ?? '') === 'orphan_cleanup_blocked'
            ? admin_log_english_t(
                'admin.logs.archive_policy.cleanup_waiting_safe',
                'Temporary files are waiting for a safe cleanup check.',
            )
            : null,
    ];

    $labels = [
        'title' => admin_log_english_t('admin.logs.archive_policy.title', 'Maintenance & archives'),
        'retention_title' => admin_log_english_t('admin.logs.archive_workspace.retention', 'Retention policy'),
        'edit_policy' => admin_log_english_t('admin.logs.archive_workspace.edit_policy', 'Edit retention'),
        'diagnostics' => admin_log_english_t('admin.logs.archive_workspace.diagnostics', 'Advanced maintenance diagnostics'),
        'archive_processing' => admin_log_english_t('admin.logs.archive_policy.archive_processing', 'Archive processing'),
        'inventory_cleanup' => admin_log_english_t('admin.logs.archive_policy.inventory_cleanup', 'Inventory & cleanup'),
        'evidence_troubleshooting' => admin_log_english_t('admin.logs.archive_policy.evidence_troubleshooting', 'Evidence and troubleshooting'),
        'archive_evidence' => admin_log_english_t('admin.logs.archive_policy.archive_evidence', 'Archive job and throughput'),
        'inventory_evidence' => admin_log_english_t('admin.logs.archive_policy.inventory_evidence', 'Temporary-file inventory and confirmed removal receipts'),
        'workspace_evidence' => admin_log_english_t('admin.logs.archive_policy.workspace_evidence', 'ZIP/workspace observations and expiry receipts'),
        'live_retention' => admin_log_english_t('admin.logs.archive_policy.live_retention', 'Keep live logs'),
        'processing_mode' => admin_log_english_t('admin.logs.archive_policy.processing_mode', 'Process expired logs'),
        'mode_archive' => admin_log_english_t('admin.logs.archive_policy.mode_archive', 'Archive to ZIP'),
        'mode_delete' => admin_log_english_t('admin.logs.archive_policy.mode_delete', 'Delete without archiving'),
        'cleanup_enabled' => admin_log_english_t('admin.logs.archive_policy.cleanup_enabled', 'Automatic archive cleanup'),
        'archive_retention' => admin_log_english_t('admin.logs.archive_policy.archive_retention', 'Keep completed archives'),
        'delete_confirmation' => admin_log_english_t('admin.logs.archive_policy.delete_confirmation', 'I understand this irreversible choice deletes expired live logs without an archive; required only for Delete without archiving.'),
        'save_policy' => admin_log_english_t('admin.logs.archive_policy.save_policy', 'Save policy'),
        'run_cleanup' => admin_log_english_t('admin.logs.archive_workspace.run_maintenance', 'Run maintenance step'),
        'policy_help' => admin_log_english_t('admin.logs.archive_policy.help', 'Policy help'),
        'policy_help_text' => admin_log_english_t('admin.logs.archive_policy.help_text', 'Live-log retention, expired-log processing and completed-archive retention are separate settings. Direct deletion is irreversible and only applies after explicit selection and confirmation.'),
        'completed_zip_count' => admin_log_english_t('admin.logs.archive_policy.completed_zip_count', 'Completed ZIPs observed'),
        'inventory_state' => admin_log_english_t('admin.logs.archive_policy.inventory_state', 'Inventory status'),
        'temporary_inventory_state' => admin_log_english_t('admin.logs.archive_policy.temporary_inventory_state', 'Temporary inventory status'),
        'archive_catalog_status' => admin_log_english_t('admin.logs.archive_policy.archive_catalog_status', 'Archive catalog status'),
        'active_work_bytes' => admin_log_english_t('admin.logs.archive_policy.active_work_bytes', 'Active work files'),
        'orphan_work_bytes' => admin_log_english_t('admin.logs.archive_policy.orphan_work_bytes', 'Orphan work files'),
        'unknown_bytes' => admin_log_english_t('admin.logs.archive_policy.unknown_bytes', 'Unknown or unverified data'),
        'eligible_bytes' => admin_log_english_t('admin.logs.archive_policy.eligible_bytes', 'Eligible orphan work files'),
        'confirmed_removed_files' => admin_log_english_t('admin.logs.archive_policy.confirmed_removed_files', 'Temporary files removed'),
        'confirmed_removed_bytes' => admin_log_english_t('admin.logs.archive_policy.confirmed_removed_bytes', 'Temporary file bytes removed'),
        'expired_archives_removed' => admin_log_english_t('admin.logs.archive_workspace.expired_archives_removed', 'Files removed by archive expiry'),
        'expired_archive_bytes_removed' => admin_log_english_t('admin.logs.archive_workspace.expired_zip_bytes_removed', 'Bytes removed by archive expiry'),
        'last_cleanup_at' => admin_log_english_t('admin.logs.archive_policy.last_cleanup_at', 'Last confirmed removal'),
        'cleanup_phase' => admin_log_english_t('admin.logs.archive_policy.cleanup_phase', 'Temporary inventory phase'),
        'raw_cleanup_phase' => admin_log_english_t('admin.logs.archive_policy.raw_cleanup_phase', 'Stored temporary inventory phase'),
        'cleanup_last_attempt_at' => admin_log_english_t('admin.logs.archive_policy.cleanup_last_attempt_at', 'Last inventory attempt'),
        'cleanup_last_progress_at' => admin_log_english_t('admin.logs.archive_policy.cleanup_last_progress_at', 'Last inventory progress'),
        'cleanup_retry_reason' => admin_log_english_t('admin.logs.archive_policy.cleanup_retry_reason', 'Inventory retry reason'),
        'cleanup_next_scan_at' => admin_log_english_t('admin.logs.archive_policy.cleanup_next_scan_at', 'Next inventory scan'),
        'next_check_at' => admin_log_english_t('admin.logs.archive_policy.next_check_at', 'Next scheduled check'),
        'archive_last_attempt_at' => admin_log_english_t('admin.logs.archive_policy.archive_last_attempt_at', 'Last archive attempt'),
        'archive_state' => admin_log_english_t('admin.logs.archive_policy.archive_state', 'Archive state'),
        'archive_last_success_at' => admin_log_english_t('admin.logs.archive_policy.archive_last_success_at', 'Last successful archive step'),
        'archive_last_progress_at' => admin_log_english_t('admin.logs.archive_policy.archive_last_progress_at', 'Last archive progress'),
        'archive_last_published_at' => admin_log_english_t('admin.logs.archive_policy.archive_last_published_at', 'Last published archive'),
        'archive_next_run_at' => admin_log_english_t('admin.logs.archive_policy.archive_next_run_at', 'Next archive opportunity'),
        'archive_retry_reason' => admin_log_english_t('admin.logs.archive_policy.archive_retry_reason', 'Archive retry reason'),
        'archive_phase' => admin_log_english_t('admin.logs.archive_policy.archive_phase', 'Archive phase'),
        'raw_archive_phase' => admin_log_english_t('admin.logs.archive_policy.raw_archive_phase', 'Stored archive phase'),
        'archive_published_date' => admin_log_english_t('admin.logs.archive_policy.archive_published_date', 'Last published date'),
        'archive_published_rows' => admin_log_english_t('admin.logs.archive_policy.archive_published_rows', 'Rows in last published archive'),
        'catch_up_published_archives' => admin_log_english_t('admin.logs.archive_policy.catch_up_published_archives', 'Archives published in tracked backlog'),
        'catch_up_published_rows' => admin_log_english_t('admin.logs.archive_policy.catch_up_published_rows', 'Rows published in tracked backlog'),
        'backlog_rows' => admin_log_english_t('admin.logs.archive_policy.backlog_rows', 'Eligible live-log backlog'),
        'current_job' => admin_log_english_t('admin.logs.archive_policy.current_job', 'Current archive job'),
        'stored_job_phase' => admin_log_english_t('admin.logs.archive_policy.stored_job_phase', 'Persisted job phase'),
        'reconciled_prefix' => admin_log_english_t('admin.logs.archive_policy.reconciled_prefix', 'Confirmed processed prefix'),
        'prepared_prefix' => admin_log_english_t('admin.logs.archive_policy.prepared_prefix', 'Prepared'),
        'verified_prefix' => admin_log_english_t('admin.logs.archive_policy.verified_prefix', 'Verified'),
        'total_rows' => admin_log_english_t('admin.logs.archive_policy.total_rows', 'Total rows'),
        'blocked_reason' => admin_log_english_t('admin.logs.archive_policy.blocked_reason', 'Safely deferred'),
        'plan_parts' => admin_log_english_t('admin.logs.archive_policy.plan_parts', 'Archive segments'),
        'browse_segments' => admin_log_english_t('admin.logs.archive_policy.browse_segments', 'Browse segments'),
        'view_part' => admin_log_english_t('admin.logs.archive_policy.view_part', 'View'),
        'download_part' => admin_log_english_t('admin.logs.archive_policy.download_part', 'Download'),
        'part_label' => admin_log_english_t('admin.logs.archive_policy.part_label', '{date}, part {part}'),
        'rows' => admin_log_english_t('admin.logs.archive_policy.rows', 'rows'),
        'idle' => admin_log_english_t('admin.logs.archive_policy.idle', 'Idle'),
        'unknown' => admin_log_english_t('common.unknown', 'Unknown'),
    ];

    $liveLabel = $liveDays === 0
        ? admin_log_english_t('common.forever', 'Forever')
        : admin_log_english_t('common.days_count', '{count} days', ['count' => (string) $liveDays]);
    $archiveLabel = $archiveDays === 0 || !$cleanupEnabled
        ? admin_log_english_t('common.forever', 'Forever')
        : admin_log_english_t('common.days_count', '{count} days', ['count' => (string) $archiveDays]);
    $runEffect = $mode === 'delete' && $liveDays > 0
        ? admin_log_english_t(
            'admin.logs.archive_workspace.run_expire_live',
            'This step can permanently delete expired live logs under the current policy.',
        )
        : admin_log_english_t(
            'admin.logs.archive_workspace.run_effect',
            'One maintenance step applies the current retention policy and checks temporary files.',
        );
    if ($cleanupEnabled && $archiveDays > 0) {
        $runEffect .= ' ' . admin_log_english_t(
            'admin.logs.archive_workspace.run_expire_archives',
            'Expired ZIP archives can be permanently deleted.',
        );
    }
    return [
        'settings' => [
            'live_retention_days' => $liveDays,
            'processing_mode' => $mode,
            'archive_cleanup_enabled' => $cleanupEnabled,
            'archive_retention_days' => $archiveDays,
        ],
        'summary' => [
            'live_retention' => $liveLabel,
            'processing_mode' => $labels[$mode === 'delete' ? 'mode_delete' : 'mode_archive'],
            'archive_retention' => $archiveLabel,
            'cleanup_enabled' => $cleanupEnabled
                ? admin_log_english_t('admin.logs.archive_workspace.enabled', 'Enabled')
                : admin_log_english_t('admin.logs.archive_workspace.disabled', 'Disabled'),
        ],
        'status' => $statusValues,
        'labels' => $labels,
        'live_retention_options' => $liveOptions,
        'archive_retention_options' => $archiveOptions,
        'action_url' => url_for('admin_log_archive_maintenance'),
        'csrf_html' => csrf_field(),
        'run_effect' => $runEffect,
        'editing' => ($_GET['edit_retention'] ?? null) === '1',
    ];
}

/**
 * Build the authenticated HTML, JSON and ZIP links for one archive artifact.
 *
 * @param string $date Archived log day in ISO format.
 * @param int $part Part number, or zero to explicitly target the legacy ZIP.
 * @return array{html_url:string,json_url:string,download_url:string} Artifact links.
 */
function admin_log_archive_artifact_links(string $date, int $part): array
{
    $params = ['date' => $date, 'part' => $part];
    return [
        'html_url' => url_for('admin_log_archive_view', $params + ['kind' => 'html']),
        'json_url' => url_for('admin_log_archive_view', $params + ['kind' => 'json']),
        'download_url' => url_for('admin_log_archive_download', $params),
    ];
}

/**
 * Prepare one archived day and its current page of part links.
 *
 * @param array{date:string,file_name?:string,bytes?:int,row_count?:int,created_at?:string,manifest_available?:bool,segment_count?:int,formats?:array{zip:bool,segmented:bool}} $item Catalog entry consolidated by archive day.
 * @param array{section:string,archive_page:int,archive_date?:string} $browserParams Current result page and search state.
 * @param string $expandedDate Day whose parts are explicitly expanded by the URL.
 * @param int $expandedPage Requested page of parts for that day.
 * @return array<string,string|int|bool|list<array{label:string,view_url:string,json_url:string,download_url:string}>> Archive row, bounded part navigation and authorized routes.
 */
function admin_log_archive_day_view_model(
    array $item,
    array $browserParams,
    string $expandedDate,
    int $expandedPage,
): array {
    $date = $item['date'];
    $fileName = $item['file_name'] ?? admin_log_archive_file_name($date);
    $partCount = max(0, $item['segment_count'] ?? 0);
    $legacy = !empty($item['formats']['zip']);
    $open = $expandedDate === $date && $partCount > 0;
    $partPages = max(1, (int) ceil($partCount / ADMIN_LOG_ARCHIVE_PARTS_PER_PAGE));
    $partPage = $open ? min($expandedPage, $partPages) : 1;
    $first = ($partPage - 1) * ADMIN_LOG_ARCHIVE_PARTS_PER_PAGE + 1;
    $last = min($partCount, $first + ADMIN_LOG_ARCHIVE_PARTS_PER_PAGE - 1);
    $parts = [];
    for ($number = $first; $number <= $last; $number++) {
        $links = admin_log_archive_artifact_links($date, $number);
        $parts[] = [
            'label' => admin_log_english_t(
                'admin.logs.archive_workspace.part_number',
                'Part {number}',
                ['number' => (string) $number],
            ),
            'view_url' => $links['html_url'],
            'json_url' => $links['json_url'],
            'download_url' => $links['download_url'],
        ];
    }
    $partParams = $browserParams + ['archive_parts' => $date];
    $confirmation = admin_log_english_t(
        'admin.logs.archive.delete_confirm',
        'Permanently delete {file}? This archived log data cannot be recovered from PHP Gallery.',
        ['file' => $fileName],
    );

    return [
        'date' => $date,
        'file_name' => $fileName,
        'legacy' => $legacy,
        'manifest_value' => !empty($item['manifest_available'])
            ? (string) max(0, $item['row_count'] ?? 0)
            : admin_log_english_t('common.unknown', 'Unknown'),
        'size_label' => admin_dashboard_format_bytes(max(0, $item['bytes'] ?? 0)),
        'created_at_label' => !empty($item['created_at'])
            ? $item['created_at']
            : admin_log_english_t('common.unknown', 'Unknown'),
        'segment_count' => $partCount,
        'segmented' => $partCount > 0,
        'segments_open' => $open,
        'segment_items' => $parts,
        'segment_count_label' => admin_log_english_t(
            'admin.logs.archive_workspace.parts_count',
            'Parts ({count})',
            ['count' => (string) $partCount],
        ),
        'segment_url' => $partCount > 0
            ? url_for('admin_logs', $partParams) . '#archive-' . $date
            : '',
        'segment_previous_url' => $partPage > 1
            ? url_for('admin_logs', $partParams + ['parts_page' => $partPage - 1]) . '#archive-' . $date
            : '',
        'segment_next_url' => $partPage < $partPages
            ? url_for('admin_logs', $partParams + ['parts_page' => $partPage + 1]) . '#archive-' . $date
            : '',
        'delete_confirmation' => $confirmation,
    ] + admin_log_archive_artifact_links($date, $legacy ? 0 : 1);
}

/**
 * Summarize the most recent confirmed maintenance state in user-facing terms.
 *
 * @param array{last_result?:array<string,mixed>,next_run_at?:int,zip_available?:bool,orphan_cleanup?:array<string,mixed>,backlog?:array<string,mixed>} $status Observed scheduler state, next scheduled check and available capabilities.
 * @param array{settings:array<string,int|string|bool>} $policy Effective retention configuration.
 * @return array{label:string,note:string,pending:bool} Brief maintenance status and whether a further observation is useful.
 */
function admin_log_archive_activity_view_model(array $status, array $policy): array
{
    $last = (array) ($status['last_result'] ?? []);
    $continuation = is_array($last['archive_continuation'] ?? null)
        ? $last['archive_continuation']
        : [];
    $continuationWorker = (string) ($continuation['worker_state'] ?? '');
    $reason = (string) ($last['reason'] ?? '');
    $worker = (string) ($last['worker_state'] ?? '');
    $nextCheck = (int) ($status['next_run_at'] ?? 0);
    $orphans = (array) ($status['orphan_cleanup'] ?? []);
    $backlog = (array) ($status['backlog'] ?? []);
    $archiveMode = ($policy['settings']['processing_mode'] ?? '') === 'archive';
    $liveEnabled = ($policy['settings']['live_retention_days'] ?? 0) > 0;
    $pending = !empty($last['has_more']) || !empty($backlog['has_work']);
    $scheduledTime = '';
    $now = time();
    if ($nextCheck > $now) {
        $checkFormat = date('Y-m-d', $nextCheck) === date('Y-m-d', $now) ? 'H:i' : 'Y-m-d H:i';
        $scheduledTime = date($checkFormat, $nextCheck);
    }
    $note = '';
    if (isset($orphans['removed_bytes'], $orphans['removed_files'])
        && $orphans['removed_files'] > 0
    ) {
        $note = admin_log_english_t(
            'admin.logs.archive_workspace.confirmed_temporary_cleanup',
            'Temporary files removed: {count} ({size}).',
            [
                'count' => (string) $orphans['removed_files'],
                'size' => admin_dashboard_format_bytes((int) $orphans['removed_bytes']),
            ],
        );
    }
    if ($continuation !== []) {
        if (empty($continuation['ok'])) {
            $continuationNote = admin_log_english_t(
                'admin.logs.archive_workspace.continuation_deferred',
                'Archive continuation is safely deferred; both saved checkpoints are retained.',
            );
        } elseif (!empty($continuation['busy'])) {
            $continuationNote = admin_log_english_t(
                'admin.logs.archive_workspace.continuation_busy',
                'The archive workspace is busy; the saved checkpoint will be retried.',
            );
        } elseif (!empty($continuation['published'])) {
            $continuationNote = admin_log_english_t(
                'admin.logs.archive_workspace.published_during_cleanup',
                'The verified archive was published while the temporary inventory continues.',
            );
        } elseif ($continuationWorker === 'verified') {
            $continuationNote = admin_log_english_t(
                'admin.logs.archive_workspace.verified_during_cleanup',
                'Archive verification is complete; publication will continue with the next safe opportunity.',
            );
        } else {
            $continuationNote = admin_log_english_t(
                'admin.logs.archive_workspace.verifying_during_cleanup',
                'The existing archive is being verified while temporary inventory continues.',
            );
        }
        $note = trim($note . ' ' . $continuationNote);
    }

    $issue = match (true) {
        $reason === 'schema_unavailable' => admin_log_english_t(
            'admin.logs.archive_workspace.check_database',
            'Log storage is unavailable. Check database health.',
        ),
        $reason === 'archive_root_redirected' || $reason === 'archive_maintenance_lock_unavailable' => admin_log_english_t(
            'admin.logs.archive_workspace.check_storage',
            'Archive storage is unavailable. Check its location and permissions.',
        ),
        $reason === 'orphan_cleanup_blocked' => admin_log_english_t(
            'admin.logs.archive_workspace.check_cleanup',
            'Some temporary files could not be removed. Review maintenance diagnostics.',
        ),
        in_array($reason, ['archive_index_invalid', 'legacy_archive_verification_failed', 'segment_cleanup_blocked'], true) => admin_log_english_t(
            'admin.logs.archive_workspace.check_archive',
            'An archive needs verification. Review maintenance diagnostics.',
        ),
        $archiveMode && $liveEnabled && empty($status['zip_available']) => admin_log_english_t(
            'admin.logs.archive.zip_unavailable',
            'Enable the PHP ZIP extension to archive older logs.',
        ),
        $worker === 'blocked' => admin_log_english_t(
            'admin.logs.archive_workspace.check_checkpoint',
            'Archive work is paused at a checkpoint. Review maintenance diagnostics.',
        ),
        default => '',
    };

    $label = match (true) {
        $issue !== '' => admin_log_english_t('admin.logs.archive_workspace.needs_attention', 'Needs attention'),
        $continuation !== [] && empty($continuation['ok']) => admin_log_english_t(
            'admin.logs.archive_workspace.continuation_deferred_label',
            'Archive continuation deferred; cleanup continues',
        ),
        !empty($continuation['busy']) => admin_log_english_t(
            'admin.logs.archive_workspace.continuation_busy_label',
            'Archive workspace busy; cleanup continues',
        ),
        !empty($continuation['published']) => admin_log_english_t(
            'admin.logs.archive_workspace.published_during_cleanup_label',
            'Archive published; temporary inventory continues',
        ),
        $continuationWorker === 'verified' => admin_log_english_t(
            'admin.logs.archive_workspace.verified_during_cleanup_label',
            'Archive verified; publication is next',
        ),
        $continuationWorker === 'verifying' => admin_log_english_t(
            'admin.logs.archive_workspace.verifying_during_cleanup_label',
            'Verifying archive while inventory continues',
        ),
        $reason === 'orphan_cleanup_progress'
            || ($orphans['phase'] ?? '') === 'verifying_cleanup' => admin_log_english_t(
                'admin.logs.archive_workspace.cleaning_temporary',
                'Cleaning up temporary files',
            ),
        $reason === 'completed_archive_cleanup_progress' => admin_log_english_t(
            'admin.logs.archive_workspace.expiring_archives',
            'Expiring completed archives',
        ),
        $reason === 'expired_live_rows_deleted' && $pending => admin_log_english_t(
            'admin.logs.archive_workspace.expiring_live',
            'Removing expired live logs',
        ),
        $reason === 'unverified_segment_discarded_resume_confirmed_checkpoint' => admin_log_english_t(
            'admin.logs.archive_workspace.recovering',
            'Recovering interrupted archive work',
        ),
        in_array($worker, ['writing', 'verifying', 'verified', 'published'], true) && $pending => admin_log_english_t(
            'admin.logs.archive_workspace.archiving',
            'Archiving older logs',
        ),
        $reason === 'caught_up' && !$pending => admin_log_english_t('admin.logs.archive_workspace.up_to_date', 'Up to date'),
        in_array($reason, ['disabled', 'retention_forever'], true) && !$pending => admin_log_english_t(
            'admin.logs.archive_workspace.nothing_pending',
            'No maintenance pending',
        ),
        $scheduledTime !== '' => admin_log_english_t(
            'admin.logs.archive_workspace.check_scheduled',
            'Next automatic check {time}',
            ['time' => $scheduledTime],
        ),
        $last === [] => admin_log_english_t(
            'admin.logs.archive_workspace.first_check_pending',
            'First automatic check pending',
        ),
        default => admin_log_english_t('admin.logs.archive_workspace.waiting_maintenance', 'Automatic check due'),
    };

    return [
        'label' => $label,
        'note' => trim($issue . ' ' . $note),
        'pending' => $pending,
    ];
}

/**
 * Build filesystem-backed Admin log archive presentation state.
 *
 * @param array<string,mixed> $status Scheduler, catalog and backlog observations from the archive service.
 * @param array{items:list<array<string,mixed>>,page:int,pages:int,total:int,catalog?:array<string,mixed>} $archiveList Paginated archive entries and result counts.
 * @param string $notice Optional controller flash notice.
 * @param string $discoveryState State of the current bounded discovery opportunity.
 * @return array<string,mixed> Retention policy, passive refresh parameters and localized archive rows/metrics.
 */
function admin_log_archive_panel_view_model(
    array $status,
    array $archiveList,
    string $notice = '',
    string $discoveryState = '',
): array {
    $archivePage = max(1, (int) ($archiveList['page'] ?? 1));
    $archivePages = max(1, (int) ($archiveList['pages'] ?? 1));
    $filter = admin_log_archive_date_filter($_GET['archive_date'] ?? null);
    $expandedDate = admin_log_archive_date_filter($_GET['archive_parts'] ?? null);
    $expandedPage = admin_log_archive_page_number($_GET['parts_page'] ?? 1);
    $browserParams = ['section' => 'maintenance', 'archive_page' => $archivePage];
    if ($filter !== '') {
        $browserParams['archive_date'] = $filter;
    }
    $refreshParams = $browserParams + ['ajax' => 'archive_status'];
    if ($expandedDate !== '') {
        $refreshParams += ['archive_parts' => $expandedDate, 'parts_page' => $expandedPage];
    }

    $items = [];
    foreach ($archiveList['items'] ?? [] as $item) {
        if (is_string($item['date'] ?? null) && admin_log_archive_valid_date($item['date'])) {
            $items[] = admin_log_archive_day_view_model($item, $browserParams, $expandedDate, $expandedPage);
        }
    }

    $catalog = (array) ($archiveList['catalog'] ?? $status['catalog'] ?? []);
    $state = $discoveryState !== '' ? $discoveryState : ($catalog['state'] ?? 'unknown');
    $complete = $state === 'complete';
    $inventoryBusy = in_array($state, ['unknown', 'scanning', 'partial'], true);
    $unknown = admin_log_english_t('common.unknown', 'Unknown');
    $days = isset($catalog['unique_days']) ? max(0, (int) $catalog['unique_days']) : null;
    $bytes = isset($catalog['zip_bytes'], $catalog['segment_bytes'])
        ? max(0, (int) $catalog['zip_bytes']) + max(0, (int) $catalog['segment_bytes']) : null;
    $daysLabel = $days !== null && ($days > 0 || $complete) ? (string) $days : $unknown;
    $storageLabel = $bytes !== null && ($bytes > 0 || $complete)
        ? admin_dashboard_format_bytes($bytes) : $unknown;
    if (!$complete && $days !== null && $days > 0) {
        $daysLabel = admin_log_english_t(
            'admin.logs.archive_workspace.observed_value',
            '{value} so far',
            ['value' => $daysLabel],
        );
    }
    if (!$complete && $bytes !== null && $bytes > 0) {
        $storageLabel = admin_log_english_t(
            'admin.logs.archive_workspace.observed_value',
            '{value} so far',
            ['value' => $storageLabel],
        );
    }

    $inventoryLabel = match ($state) {
        'complete' => '',
        'partial' => admin_log_english_t('admin.logs.archive_workspace.discovering_more', 'Discovering more archives'),
        'waiting' => admin_log_english_t('admin.logs.archive_workspace.discovery_deferred', 'Discovery will continue shortly'),
        'blocked' => admin_log_english_t('admin.logs.archive_workspace.discovery_blocked', 'Archive storage could not be checked'),
        default => admin_log_english_t('admin.logs.archive_workspace.discovering', 'Discovering existing archives'),
    };
    $emptyMessage = match (true) {
        $complete && $filter !== '' => admin_log_english_t('admin.logs.archive_workspace.no_matches', 'No archived days match this date.'),
        $complete && $days === 0 => admin_log_english_t('admin.logs.archive_workspace.empty', 'No archived logs.'),
        $state === 'blocked' => admin_log_english_t(
            'admin.logs.archive_workspace.discovery_blocked_help',
            'Check that the archive directory is available and readable, then revisit this page.',
        ),
        $complete => admin_log_english_t('admin.logs.archive_workspace.no_page_results', 'This page has no available archives.'),
        default => admin_log_english_t('admin.logs.archive_workspace.discovery_empty', 'Archives appear here as they are found.'),
    };
    $policy = admin_log_archive_policy_view_model($status);
    $activity = admin_log_archive_activity_view_model($status, $policy);
    $poll = match (true) {
        $inventoryBusy => 'active',
        $state === 'waiting' || $activity['pending'] => 'waiting',
        default => 'idle',
    };
    $revision = hash('sha256', serialize([$items, $archivePage, $archivePages, $emptyMessage]));

    return [
        'notice' => $notice,
        'policy' => $policy,
        'zip_available' => !empty($status['zip_available']),
        'maintenance_url' => url_for('admin_log_archive_maintenance'),
        'maintenance_note' => $activity['note'],
        'csrf_html' => $policy['csrf_html'],
        'pagination_html' => render_admin_log_archive_pagination($archivePage, $archivePages),
        'metrics' => [
            'storage' => $storageLabel,
            'days' => $daysLabel,
            'backlog' => $policy['status']['backlog_rows'] ?? $unknown,
            'maintenance' => $activity['label'],
        ],
        'inventory_label' => $inventoryLabel,
        'inventory_busy' => $inventoryBusy,
        'archive_poll' => $poll,
        'archive_revision' => $revision,
        'archive_refresh_url' => url_for('admin_logs', $refreshParams),
        'empty_message' => $emptyMessage,
        'search' => [
            'value' => $filter,
            'action_url' => url_for('admin_logs'),
            'clear_url' => url_for('admin_logs', ['section' => 'maintenance']),
        ],
        'items' => $items,
        'labels' => [
            'days' => admin_log_english_t('admin.logs.archive_workspace.days', 'Archived days'),
            'storage' => admin_log_english_t('admin.logs.archive.storage', 'Archive storage'),
            'backlog' => admin_log_english_t('admin.logs.archive_workspace.backlog', 'Expired live logs'),
            'maintenance' => admin_log_english_t('admin.logs.archive_workspace.maintenance', 'Automatic maintenance'),
            'unknown' => $unknown,
            'inventory_working' => $inventoryLabel,
            'search_date' => admin_log_english_t('admin.logs.archive_workspace.search_date', 'Archive date'),
            'search_placeholder' => admin_log_english_t('admin.logs.archive_workspace.search_placeholder', 'YYYY-MM-DD'),
            'search' => admin_log_english_t('admin.logs.archive_workspace.search', 'Find'),
            'clear_search' => admin_log_english_t('admin.logs.archive_workspace.clear_search', 'Clear date'),
            'files_title' => admin_log_english_t('admin.logs.archive.files_title', 'Archived logs'),
            'more_actions' => admin_log_english_t('admin.logs.archive_workspace.more_actions', 'More actions'),
            'show_new_results' => admin_log_english_t('admin.logs.archive_workspace.show_results', 'Show updated results'),
            'open_first_part' => admin_log_english_t('admin.logs.archive_workspace.open_first_part', 'Open first part'),
            'download_first_part' => admin_log_english_t('admin.logs.archive_workspace.download_first_part', 'Download first part'),
            'parts' => admin_log_english_t('admin.logs.archive_workspace.parts', 'Parts'),
            'previous' => admin_log_english_t('pagination.previous', 'Previous'),
            'next' => admin_log_english_t('pagination.next', 'Next'),
            'confirm_delete' => admin_log_english_t('admin.logs.archive_workspace.confirm_delete', 'Confirm permanent deletion'),
            'date' => admin_log_english_t('common.date', 'Date'),
            'records' => admin_log_english_t('admin.logs.archive.records', 'Records'),
            'zip_size' => admin_log_english_t('admin.logs.archive.zip_size', 'ZIP size'),
            'created' => admin_log_english_t('common.created', 'Created'),
            'actions' => admin_log_english_t('common.actions', 'Actions'),
            'view_html' => admin_log_english_t('admin.logs.archive.view_html', 'View HTML'),
            'view_json' => admin_log_english_t('admin.logs.archive.view_json', 'View JSON'),
            'download_zip' => admin_log_english_t('admin.logs.archive.download_zip', 'Download ZIP'),
            'delete' => admin_log_english_t('common.delete', 'Delete'),
        ],
    ];
}

/**
 * Send refreshed archive observations without replacing the active editor.
 *
 * @param array{archive_revision:string,archive_poll:string,inventory_busy:bool,inventory_label:string,metrics:array<string,string>,maintenance_note:string,pagination_html:string} $viewModel Prepared archive pane, status and result metadata.
 * @param scalar|array<int|string,mixed>|null $knownRevision Revision already displayed by the browser, if supplied as text.
 * @return void Writes private JSON with a result fragment only when it changed.
 */
function admin_log_archive_refresh_response(array $viewModel, mixed $knownRevision): void
{
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $changed = $knownRevision !== $viewModel['archive_revision'];
    echo json_encode([
        'ok' => true,
        'revision' => $viewModel['archive_revision'],
        'poll' => $viewModel['archive_poll'],
        'inventory_busy' => $viewModel['inventory_busy'],
        'inventory_label' => $viewModel['inventory_label'],
        'metrics' => $viewModel['metrics'],
        'maintenance_note' => $viewModel['maintenance_note'],
        'results_html' => $changed ? view_render_admin_log_archive_results($viewModel) : null,
        'pagination_html' => $changed ? $viewModel['pagination_html'] : null,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Normalize the selected Admin Logs subsection.
 *
 * @param scalar|null $value Submitted subsection identifier.
 * @return string Stable subsection identifier.
 */
function admin_log_section(mixed $value): string
{
    return strtolower(trim((string) $value)) === 'maintenance'
        ? 'maintenance'
        : 'logs';
}

/**
 * Build the shared Admin Logs page heading presentation model.
 *
 * The controller owns request-state preservation and capability policy so the
 * view only receives labels and already-resolved navigation URLs.
 *
 * @param string $activeSection Current normalized subsection.
 * @return array<string, mixed> Controller-prepared heading view model.
 */
function admin_log_page_heading_view_model(string $activeSection): array
{
    // $preservedParams keeps live-log filter state when temporarily opening maintenance.
    $preservedParams = $_GET;
    unset(
        $preservedParams['page'],
        $preservedParams['section'],
        $preservedParams['ajax'],
        $preservedParams['archive_page'],
    );

    return [
        'active_section' => $activeSection,
        'telemetry_enabled' => feature_capability_effective_enabled(
            'telemetry',
        ),
        'urls' => [
            'admin' => url_for('admin'),
            'telemetry' => url_for('admin_telemetry'),
            'logs' => url_for('admin_logs', $preservedParams),
            'maintenance' => url_for('admin_logs', array_merge($preservedParams, [
                'section' => 'maintenance',
            ])),
        ],
        'labels' => [
            'title' => admin_log_english_t('admin.logs.title', 'Admin log'),
            'intro' => admin_log_english_t(
                'admin.logs.intro',
                'Operational events, failures, and maintenance actions.',
            ),
            'back_to_dashboard' => admin_log_english_t(
                'admin.logs.back_to_dashboard',
                'Back to dashboard',
            ),
            'anonymous_telemetry' => admin_log_english_t(
                'admin.logs.anonymous_telemetry',
                'Anonymous telemetry',
            ),
            'sections_aria' => admin_log_english_t(
                'admin.logs.sections_aria',
                'Admin log sections',
            ),
            'section_logs' => admin_log_english_t(
                'admin.logs.section_logs',
                'Logs',
            ),
            'section_maintenance' => admin_log_english_t(
                'admin.logs.section_maintenance',
                'Maintenance & archives',
            ),
        ],
    ];
}

/**
 * Render server-backed Admin Logs subtabs.
 *
 * Compatibility wrapper retained for existing controller call sites.
 *
 * @param string $activeSection Current normalized subsection.
 * @return void Renders the Admin Logs subsection navigation.
 */
function render_admin_log_section_tabs(string $activeSection): void
{
    view_render_admin_log_section_tabs(admin_log_page_heading_view_model(
        $activeSection,
    ));
}

/**
 * Render the shared Admin Logs page heading and subsection navigation.
 *
 * @param string $activeSection Current normalized subsection.
 * @return void Renders the shared Admin Logs heading and navigation.
 */
function render_admin_log_page_heading(string $activeSection): void
{
    view_render_admin_log_page_heading(admin_log_page_heading_view_model(
        $activeSection,
    ));
}

/**
 * Render the authenticated log workspace or return filtered rows for live updates.
 * @return void Sends the selected log section or its JSON row response.
 */
function cms_admin_logs(): void
{
    if (function_exists('Gallery\\Core\\admin_log_incident_load')) {
        \Gallery\Core\admin_log_incident_load();
    }
    require_admin();
    // $section stores the server-backed Admin Logs subsection selected by the user.
    $section = admin_log_section($_GET['section'] ?? 'logs');

    if ($section === 'maintenance') {
        $refresh = ($_GET['ajax'] ?? null) === 'archive_status';
        // $archivePage stores the filesystem archive browser page independently of live-log pagination.
        $archivePage = admin_log_archive_page_number(
            $_GET['archive_page'] ?? 1,
        );
        // The passive AJAX transport advances discovery without admitting maintenance jobs.
        $discovery = admin_log_archive_catalog_refresh();
        // $archiveStatus stores the lightweight counter state and filesystem inventory.
        $archiveStatus = admin_log_archive_status();
        // $archiveList opens manifests only for the currently visible archive page.
        $archiveList = admin_log_archive_list(
            $archivePage,
            ADMIN_LOG_ARCHIVE_LIST_PAGE_SIZE,
            admin_log_archive_date_filter($_GET['archive_date'] ?? null),
        );
        // Passive status reads leave the next navigation's action notice available.
        $viewModel = admin_log_archive_panel_view_model(
            $archiveStatus,
            $archiveList,
            $refresh ? '' : (string) flash_message('admin_notice'),
            (string) ($discovery['state'] ?? ''),
        );
        if ($refresh) {
            admin_log_archive_refresh_response($viewModel, $_GET['archive_revision'] ?? null);
            return;
        }

        render_header(admin_log_english_t('admin.logs.title', 'Admin log'));
        render_admin_log_page_heading($section);
        view_render_admin_log_archive_panel($viewModel);
        render_footer();
        return;
    }

    // $notice stores the result of retention, manual maintenance, and archive file actions.
    $notice = (string) flash_message('admin_notice');
    // $status remains available to the service layer but is intentionally hidden from the admin log UI.
    $status = null;
    // $category stores the operational category filter.
    $category = isset($_GET['category']) ? (string) $_GET['category'] : '';
    // $selectedSeverities stores the persistent multi-select severity filter.
    $selectedSeverities = admin_log_resolve_selected_severities();
    // $query stores the text search filter.
    $query = trim((string) ($_GET['q'] ?? ''));
    // $timeSort stores the selected chronological order.
    $timeSort = admin_log_normalize_time_sort(
        (string) ($_GET['time_sort'] ?? 'desc'),
    );
    // $pageSize stores the requested number of visible rows per page.
    $pageSize = admin_log_normalize_page_size($_GET['per_page'] ?? 150);
    // $grouped stores whether repeated log events are collapsed before pagination.
    $grouped = admin_log_grouping_enabled($_GET['grouped'] ?? '1');
    // $currentPage stores the requested admin log pagination page.
    $currentPage = admin_log_normalize_page_number($_GET['log_page'] ?? 1);
    // $filters stores active filters shared by the count and list queries.
    $filters = [
        'category' => $category,
        'severities' => $selectedSeverities,
        'q' => $query,
        'time_sort' => $timeSort,
    ];
    // $totalRows stores the filtered row count after optional grouping.
    $rangeInput = admin_log_time_range_input($_GET);
    $filters += $rangeInput + \Gallery\Services\admin_log_resolve_time_range($rangeInput);
    $rangeError = empty($filters['invalid_time_range'])
        ? ''
        : t('admin.logs.time_range.invalid', 'Enter a valid start and end for the time range.');
    $totalRows = $grouped
        ? admin_log_grouped_count($status, $filters)
        : admin_log_count($status, $filters);
    // $totalPages stores the bounded number of available pages.
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    if ($currentPage > $totalPages) {
        $currentPage = $totalPages;
    }
    // $offset stores the SQL offset for the current page.
    $offset = ($currentPage - 1) * $pageSize;
    // $logs stores the filtered admin log entries.
    $logs = $grouped
        ? admin_log_grouped_list($status, $pageSize, $filters, $offset)
        : admin_log_list($status, $pageSize, $filters, $offset);
    // $countText stores the compact result count shown in the page heading.
    $countText = admin_log_result_count_text(
        count($logs),
        $totalRows,
        $grouped,
    );
    // $paginationHtml stores the current pagination controls for normal and live responses.
    $paginationHtml = render_admin_log_pagination(
        $currentPage,
        $totalPages,
        $totalRows,
        $pageSize,
    );

    $diagnosticExportUrl = url_for('admin_log_export', [
        'diagnostic' => '1',
        'category' => $category,
        'severities' => $selectedSeverities,
        'q' => $query,
        'time_sort' => $timeSort,
    ] + $rangeInput);

    if ((string) ($_GET['ajax'] ?? '') === '1') {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => true,
            'rows_html' => render_admin_log_table_rows($logs, $query, $filters),
            'count' => count($logs),
            'total' => $totalRows,
            'count_text' => $countText,
            'pagination_html' => $paginationHtml,
            'log_page' => $currentPage,
            'per_page' => $pageSize,
            'grouped' => $grouped ? 1 : 0,
            'time_sort' => $timeSort,
            'range_error' => $rangeError,
            'diagnostic_url' => $diagnosticExportUrl,
            'empty_html' => view_render_admin_log_empty(admin_log_english_t(
                'admin.logs.no_entries_match',
                'No log entries match the current filters.',
            )),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return;
    }

    // Prepare the live-log presentation model after all filtering/query work is complete.
    $nextTimeSort = $timeSort === 'desc' ? 'asc' : 'desc';
    $liveViewModel = [
        'notice' => $notice,
        'category' => $category,
        'selected_severities' => $selectedSeverities,
        'query' => $query,
        'time_sort' => $timeSort,
        'range_input' => $rangeInput,
        'range_error' => $rangeError,
        'range_timezone' => date_default_timezone_get(),
        'range_options' => [
            'all' => t('admin.logs.time_range.all', 'All time'),
            'hour' => t('admin.logs.time_range.hour', 'Last hour'),
            'day' => t('admin.logs.time_range.day', 'Last 24 hours'),
            'today' => t('admin.logs.time_range.today', 'Today'),
            'yesterday' => t('admin.logs.time_range.yesterday', 'Yesterday'),
            'week' => t('admin.logs.time_range.week', 'Last 7 days'),
            'month_rolling' => t('admin.logs.time_range.month_rolling', 'Last 30 days'),
            'month' => t('admin.logs.time_range.month', 'This month'),
            'previous_month' => t('admin.logs.time_range.previous_month', 'Previous month'),
            'custom' => t('admin.logs.time_range.custom', 'Custom range'),
        ],
        'next_time_sort' => $nextTimeSort,
        'time_sort_symbol' => $timeSort === 'desc' ? '↓' : '↑',
        'page_size' => $pageSize,
        'page_size_options' => admin_log_page_size_options(),
        'grouped' => $grouped,
        'current_page' => $currentPage,
        'count_text' => $countText,
        'has_logs' => $logs !== [],
        'export_jobs' => \Gallery\Services\admin_log_export_job_list(
            (int) (\Gallery\Core\current_user()['id'] ?? 0),
        ),
        'export_storage' => \Gallery\Services\admin_log_export_job_storage_status(),
        'export_job_download_url' => url_for('admin_log_export', [
            'category' => $category,
            'q' => $query,
            'severities' => $selectedSeverities,
            'time_sort' => $timeSort,
            'grouped' => $grouped ? '1' : '0',
            'per_page' => $pageSize,
            'log_page' => $currentPage,
        ] + $rangeInput),
        'pagination_html' => $paginationHtml,
        'rows_html' => render_admin_log_table_rows($logs, $query, $filters),
        'export_tokens' => array_column(
            admin_log_table_row_view_models($logs, $filters),
            'export_token',
            'selection_value',
        ),
        'severity_summary' =>
            admin_log_severity_filter_summary($selectedSeverities),
        'category_options' => admin_log_category_options(),
        'severity_options' => admin_log_severity_options(),
        'status_options' => admin_log_status_options(),
        'csrf_html' => csrf_field(),
        'urls' => [
            'index' => base_url('index.php'),
            'live' => url_for('admin_logs'),
            'export_all_zip' => url_for('admin_logs_export_zip'),
            'export_text' => url_for('admin_log_export'),
            'export_diagnostic' => $diagnosticExportUrl,
            'reset_severity' => url_for('admin_logs', [
                'reset_severity' => '1',
            ]),
            'time_sort' => admin_log_filter_url([
                'time_sort' => $nextTimeSort,
                'log_page' => 1,
            ]),
            'update' => url_for('admin_log_update'),
        ],
        'labels' => array_merge(admin_log_export_labels(), [
            'time_range' => t('admin.logs.time_range.label', 'Time range'),
            'time_from_date' => t('admin.logs.time_range.from_date', 'From date'),
            'time_from_clock' => t('admin.logs.time_range.from_clock', 'Start time'),
            'time_to_date' => t('admin.logs.time_range.to_date', 'To date'),
            'time_to_clock' => t('admin.logs.time_range.to_clock', 'End time'),
            'reset_filters' => t('admin.logs.time_range.reset', 'Reset filters'),
            'filtered_zip' => t('admin.logs.export_jobs.scoped_zip', 'Queue ZIP for scope'),
            'complete_export' => admin_log_english_t(
                'admin.logs.complete_export',
                'Queue complete TXT export',
            ),
            'filters' => admin_log_english_t('admin.logs.filters', 'Filters'),
            'filters_intro' => admin_log_english_t(
                'admin.logs.filters_intro',
                'Refine the operational log by category, severity, grouping, and row count.',
            ),
            'export_all_zip' => admin_log_english_t(
                'admin.logs.export_all_zip',
                'Export all logs ZIP',
            ),
            'export_diagnostic' => admin_log_english_t(
                'admin.logs.export_diagnostic',
                'Download diagnostic summary',
            ),
            'searching' => admin_log_english_t(
                'admin.logs.searching',
                'Searching...',
            ),
            'updated' => admin_log_english_t('admin.logs.updated', 'Updated.'),
            'live_search_failed' => admin_log_english_t(
                'admin.logs.live_search_failed',
                'Live search failed. Use Apply filters.',
            ),
            'shown_suffix' => admin_log_english_t(
                'admin.logs.shown_suffix',
                'shown',
            ),
            'when' => admin_log_english_t('admin.logs.when', 'When'),
            'filter_scope' => admin_log_english_t(
                'admin.logs.filter_scope',
                'Log scope',
            ),
            'category' => admin_log_english_t(
                'admin.logs.category',
                'Category',
            ),
            'all_categories' => admin_log_english_t(
                'admin.logs.all_categories',
                'All categories',
            ),
            'time_order' => admin_log_english_t(
                'admin.logs.time_order',
                'Time order',
            ),
            'newest_first' => admin_log_english_t(
                'admin.logs.newest_first',
                'Newest first',
            ),
            'oldest_first' => admin_log_english_t(
                'admin.logs.oldest_first',
                'Oldest first',
            ),
            'grouping' => admin_log_english_t(
                'admin.logs.grouping',
                'Grouping',
            ),
            'group_similar' => admin_log_english_t(
                'admin.logs.group_similar',
                'Group similar events',
            ),
            'show_individual' => admin_log_english_t(
                'admin.logs.show_individual',
                'Show individual rows',
            ),
            'per_page' => admin_log_english_t(
                'admin.logs.per_page',
                'Rows per page',
            ),
            'severity_filter_all_summary' => admin_log_english_t(
                'admin.logs.severity_filter_all_summary',
                'All severities are shown.',
            ),
            'severity_filter_active_summary' => admin_log_english_t(
                'admin.logs.severity_filter_active_summary',
                'Active severities: {values}',
            ),
            'severity' => admin_log_english_t(
                'admin.logs.severity',
                'Severity',
            ),
            'severity_filter_hint' => admin_log_english_t(
                'admin.logs.severity_filter_hint',
                'Pick one or more severities. Empty means all.',
            ),
            'search' => admin_log_english_t('admin.logs.search', 'Search'),
            'search_placeholder' => admin_log_english_t(
                'admin.logs.search_placeholder',
                'Event key, message, context, request, or route',
            ),
            'apply_filters' => admin_log_english_t(
                'admin.logs.apply_filters',
                'Apply filters',
            ),
            'reset_severity_filter' => admin_log_english_t(
                'admin.logs.reset_severity_filter',
                'Reset severity filter',
            ),
            'entries' => admin_log_english_t('admin.logs.entries', 'Entries'),
            'no_entries_match' => admin_log_english_t(
                'admin.logs.no_entries_match',
                'No log entries match the current filters.',
            ),
            'select' => admin_log_english_t('admin.logs.select', 'Select'),
            'instances' => admin_log_english_t(
                'admin.logs.instances',
                'Instances',
            ),
            'event' => admin_log_english_t('admin.logs.event', 'Event'),
            'message' => admin_log_english_t('admin.logs.message', 'Message'),
            'by' => admin_log_english_t('admin.logs.by', 'By'),
            'bulk_set_selected' => admin_log_english_t(
                'admin.logs.bulk_set_selected',
                'Bulk set selected',
            ),
            'apply_to_selected' => admin_log_english_t(
                'admin.logs.apply_to_selected',
                'Apply to selected',
            ),
            'bulk_grouping_hint' => admin_log_english_t(
                'admin.logs.bulk_grouping_hint',
                'Selecting a grouped row applies the state to every matching instance in that group.',
            ),
        ]),
    ];

    render_header(admin_log_english_t('admin.logs.title', 'Admin log'));
    render_admin_log_page_heading($section);
    $incidents = admin_log_incident_buffer()->snapshots();
    foreach ($incidents as &$incident) {
        $incident['correlation'] = AdminLogIncidents::correlation($incident);
    }
    unset($incident);
    view_render_admin_log_incidents($incidents, [
        'heading' => admin_log_english_t('admin.logs.incident.heading', 'Incident status'),
        'active' => admin_log_english_t('admin.logs.incident.active', 'Active · review'),
        'recovered' => admin_log_english_t('admin.logs.incident.recovered', 'Recovered'),
        'observed' => admin_log_english_t('admin.logs.incident.observed', 'Expected security traffic'),
        'count' => admin_log_english_t('admin.logs.incident.count', 'Recorded occurrences (lower bound)'),
        'first' => admin_log_english_t('admin.logs.first_seen', 'First seen'),
        'last' => admin_log_english_t('admin.logs.incident.last', 'Last sampled'),
        'reason' => admin_log_english_t('admin.logs.incident.reason', 'Sampled reasons'),
        'reference' => admin_log_english_t('admin.logs.request_id', 'Reference'),
        'severity' => admin_log_english_t('admin.logs.severity', 'Severity'),
    ]);
    view_render_admin_logs_live($liveViewModel);
    render_footer();
}

/**
 * Return one bounded lazy-loaded page of raw instances for a grouped Admin log row.
 *
 * @return void Emits the requested group members as JSON or a not-found response.
 */
function cms_admin_log_group_members(): void
{
    require_admin();
    // $logId stores the representative grouped row id supplied by the server-rendered table.
    $logId = max(0, (int) ($_GET['id'] ?? 0));
    // $groupHash stores the deterministic group identity supplied by the server-rendered table.
    $groupHash = strtolower(trim((string) ($_GET['group'] ?? '')));
    // $offset stores the next bounded raw-instance position requested by the browser.
    $offset = max(0, (int) ($_GET['offset'] ?? 0));

    $entry = $logId > 0 ? admin_log_find($logId) : null;
    if (
        $entry === null
        || preg_match('/^[a-f0-9]{64}$/', $groupHash) !== 1
        || !hash_equals(admin_log_group_hash_for_entry($entry), $groupHash)
    ) {
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => admin_log_english_t(
                'admin.logs.group_not_found',
                'Grouped log entry not found.',
            ),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return;
    }

    // Fetch one extra row so the response can expose has_more without a separate COUNT query.
    $page = admin_log_group_member_page(
        $entry,
        ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE + 1,
        $offset,
        admin_log_export_request_filters($_GET),
    );
    $hasMore = count($page) > ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE;
    if ($hasMore) {
        $page = array_slice($page, 0, ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE);
    }
    $nextOffset = $offset + count($page);

    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => true,
        'html' => render_admin_log_group_member_rows($page, $offset),
        'loaded' => count($page),
        'next_offset' => $nextOffset,
        'has_more' => $hasMore,
        'state_text' => admin_log_english_t(
            'admin.logs.instances_loaded',
            '{count} raw instances loaded.',
            ['count' => (string) $nextOffset],
        ),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Save Admin log retention, force one archive cycle, or explicitly delete an archive file.
 *
 * @return void Redirects to the archive maintenance subsection after handling the action.
 */
function cms_admin_log_archive_maintenance(): void
{
    require_admin();
    verify_csrf();
    $action = trim((string) (
        $_POST['archive_action'] ?? $_POST['action'] ?? ''
    ));

    if ($action === 'save_retention') {
        $policy = admin_log_archive_save_policy(
            (int) ($_POST['retention_days'] ?? 30),
            isset($_POST['processing_mode']) && is_string($_POST['processing_mode'])
                ? $_POST['processing_mode'] : null,
            ($_POST['confirm_direct_delete'] ?? '') === '1',
            isset($_POST['archive_retention_days'])
                ? ($_POST['archive_cleanup_enabled'] ?? '') === '1' : null,
            isset($_POST['archive_retention_days'])
                ? (int) $_POST['archive_retention_days'] : null,
        );
        if ($policy['reason'] === 'confirmation_required') {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive_policy.delete_confirmation_required',
                'Select the confirmation checkbox before enabling irreversible deletion without an archive.',
            ));
            redirect_to(url_for('admin_logs', ['section' => 'maintenance', 'edit_retention' => '1']));
            return;
        }
        if (!$policy['ok']) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive.already_running',
                'Admin log archive maintenance is already running in another request.',
            ));
            redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
            return;
        }
        $days = (int) $policy['retention_days'];
        $label = $days === 0
            ? admin_log_english_t('common.forever', 'Forever')
            : admin_log_english_t('common.days_count', '{count} days', [
                'count' => (string) $days,
            ]);
        flash_message('admin_notice', admin_log_english_t(
            'admin.logs.archive_policy.saved',
            'Admin log retention policy saved. Live log retention: {retention}.',
            [
                'retention' => $label,
            ],
        ));
        redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
    }

    if ($action === 'run_now') {
        $result = admin_log_archive_maintenance_run([
            'source' => 'admin_manual',
            'force' => true,
        ]);
        if (!empty($result['busy'])) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive.already_running',
                'Admin log archive maintenance is already running in another request.',
            ));
        } elseif (empty($result['ok'])) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive_workspace.step_incomplete',
                'The maintenance step could not finish. Check maintenance diagnostics for its status.',
            ));
        } elseif (
            !empty($result['worker_state'])
            || in_array($result['reason'] ?? '', [
                'orphan_cleanup_progress', 'completed_archive_cleanup_progress',
                'expired_live_rows_deleted', 'retention_forever',
            ], true)
        ) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive_policy.slice_finished',
                'The maintenance step finished. The panel shows the confirmed progress.',
            ));
        } elseif (!empty($result['archive_date'])) {
            $message = admin_log_english_t(
                'admin.logs.archive.cycle_archived',
                'Admin log maintenance archived {date}: {archived} rows preserved in ZIP, {deleted} represented live rows removed.',
                [
                    'date' => (string) $result['archive_date'],
                    'archived' => (string) max(
                        0,
                        (int) ($result['archived_rows'] ?? 0),
                    ),
                    'deleted' => (string) max(
                        0,
                        (int) ($result['deleted_rows'] ?? 0),
                    ),
                ],
            );
            if (!empty($result['has_more'])) {
                $message .= ' '
                . admin_log_english_t(
                    'admin.logs.archive.more_days',
                    'More eligible days remain and will continue in later safe cycles.',
                );
            } else {
                $message .= ' '
                . admin_log_english_t(
                    'admin.logs.archive.backlog_caught_up',
                    'The archive backlog is caught up.',
                );
            }
            flash_message('admin_notice', $message);
        } else {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive.nothing_to_archive',
                'Admin log maintenance found no completed days old enough to archive.',
            ));
        }
        redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
    }

    if ($action === 'delete_archive') {
        if (($_POST['confirm_archive_delete'] ?? null) !== '1') {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive_workspace.confirm_delete_required',
                'Confirm permanent deletion before removing the archive.',
            ));
            redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
            return;
        }
        $date = is_string($_POST['date'] ?? null) ? trim($_POST['date']) : '';
        if (!admin_log_archive_valid_date($date)) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive.invalid_date',
                'Invalid Admin log archive date.',
            ));
            redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
        }
        try {
            $deleted = admin_log_archive_delete_file($date);
            if ($deleted) {
                admin_log_event(
                    'warning',
                    'admin_log.archive_deleted',
                    'An Admin log archive ZIP was deleted manually.',
                    [
                        'archive_date' => $date,
                        'file_name' => admin_log_archive_file_name($date),
                    ],
                    [
                        'severity' => 'warning',
                        'category' => 'admin',
                    ],
                );
                flash_message('admin_notice', admin_log_english_t(
                    'admin.logs.archive.deleted_file',
                    'Deleted archived Admin log file {file}.',
                    [
                        'file' => admin_log_archive_file_name($date),
                    ],
                ));
            } else {
                flash_message('admin_notice', admin_log_english_t(
                    'admin.logs.archive_workspace.deletion_unavailable',
                    'The archive could not be removed. Check whether the day is still listed and maintenance has finished.',
                ));
            }
        } catch (Throwable $exception) {
            flash_message('admin_notice', admin_log_english_t(
                'admin.logs.archive.delete_failed',
                'Unable to delete the selected Admin log archive: {error}',
                [
                    'error' => $exception->getMessage(),
                ],
            ));
        }
        redirect_to(url_for('admin_logs', ['section' => 'maintenance']));
    }

    cms_not_found();
}

/**
 * Stream the static HTML or canonical JSON member of one archived Admin log day.
 *
 * @return void Streams the selected archive member or returns not found.
 */
function cms_admin_log_archive_view(): void
{
    require_admin();
    $dateValue = $_GET['date'] ?? '';
    $kindValue = $_GET['kind'] ?? 'html';
    if (!is_scalar($dateValue) || !is_scalar($kindValue)) {
        cms_not_found();
        return;
    }
    $date = trim((string) $dateValue);
    $kind = strtolower(trim((string) $kindValue));
    $hasPart = array_key_exists('part', $_GET);
    $partValue = $_GET['part'] ?? '0';
    if (!is_scalar($partValue) || preg_match('/\A[0-9]{1,6}\z/D', (string) $partValue) !== 1) {
        cms_not_found();
        return;
    }
    $part = (int) $partValue;
    if (
        !admin_log_archive_valid_date($date)
        || !in_array($kind, ['html', 'json'], true)
    ) {
        cms_not_found();
        return;
    }
    if (!$hasPart) {
        $published = admin_log_archive_job_published_index($date);
        $segments = (array) ($published['index']['segments'] ?? []);
        if (!empty($published['ok']) && $segments !== [] && !in_array(
            $published['retirement']['state'] ?? '',
            ['retiring', 'retired'],
            true,
        )) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: private, no-store');
            header('X-Content-Type-Options: nosniff');
            $pickerTitle = admin_log_english_t(
                'admin.logs.archive_policy.segment_picker_title',
                'Segmented Admin log archive',
            );
            render_header($pickerTitle, null, false);
            view_render_admin_log_archive_segment_picker([
                'date' => $date,
                'kind' => $kind,
                'segment_count' => count($segments),
                'view_action' => url_for('admin_log_archive_view'),
                'download_action' => url_for('admin_log_archive_download'),
                'labels' => [
                    'title' => admin_log_english_t(
                        'admin.logs.archive_policy.segment_picker_title',
                        'Segmented Admin log archive',
                    ),
                    'date_label' => admin_log_english_t(
                        'admin.logs.archive_policy.segment_picker_date',
                        'Archive date',
                    ),
                    'kind_label' => admin_log_english_t(
                        'admin.logs.archive_policy.segment_picker_kind',
                        'Format',
                    ),
                    'part_label' => admin_log_english_t(
                        'admin.logs.archive_policy.segment_picker_part',
                        'Part number',
                    ),
                    'part_count' => admin_log_english_t(
                        'admin.logs.archive_policy.segment_picker_count',
                        'Parts',
                    ),
                    'view_part' => admin_log_english_t(
                        'admin.logs.archive_policy.view_part',
                        'View part',
                    ),
                    'download_part' => admin_log_english_t(
                        'admin.logs.archive_policy.download_part',
                        'Download part',
                    ),
                    'html' => admin_log_english_t(
                        'admin.logs.archive_policy.html_format',
                        'HTML report',
                    ),
                    'json' => admin_log_english_t(
                        'admin.logs.archive_policy.json_format',
                        'JSON data',
                    ),
                ],
            ]);
            render_footer();
            return;
        }
    }
    try {
        $chunks = admin_log_archive_member_chunks($date, $kind, $part);
        $chunks->rewind();
    } catch (RuntimeException) {
        cms_not_found();
        return;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header(
        'Content-Type: '
            . ($kind === 'json' ? 'application/json' : 'text/html')
            . '; charset=utf-8',
    );
    header(
        'Content-Disposition: inline; filename="admin-logs-'
            . $date
            . ($part > 0 ? '-part-' . sprintf('%06d', $part) : '')
            . '.'
            . $kind
            . '"',
    );
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    if ($kind === 'html') {
        header(
            "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        );
    }
    try {
        foreach ($chunks as $chunk) {
            echo $chunk;
            if (connection_aborted()) {
                break;
            }
        }
    } catch (Throwable) {
        // The file existed when headers were prepared but could have become unavailable concurrently.
    }
}

/**
 * Download one immutable daily Admin log ZIP archive.
 *
 * @return void Streams the selected ZIP or returns not found.
 */
function cms_admin_log_archive_download(): void
{
    require_admin();
    $dateValue = $_GET['date'] ?? '';
    $partValue = $_GET['part'] ?? '0';
    if (
        !is_scalar($dateValue)
        || !is_scalar($partValue)
        || preg_match('/\A[0-9]{1,6}\z/D', (string) $partValue) !== 1
    ) {
        cms_not_found();
        return;
    }
    $date = trim((string) $dateValue);
    if (!admin_log_archive_valid_date($date)) {
        cms_not_found();
        return;
    }
    $part = (int) $partValue;
    $descriptor = admin_log_archive_open_zip($date, $part);
    if ($descriptor === null) {
        cms_not_found();
        return;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header(
        'Content-Disposition: attachment; filename="'
            . (string) $descriptor['file_name']
            . '"',
    );
    header('Content-Length: ' . max(0, (int) $descriptor['bytes']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        fpassthru($descriptor['handle']);
    } finally {
        fclose($descriptor['handle']);
    }
}

/**
 * Handle authenticated single or grouped Admin log status updates.
 *
 * @return void Emits a JSON result when requested, otherwise redirects after the update.
 */
function cms_admin_log_update(): void
{
    require_admin();
    verify_csrf();
    // Variable $wantsJson stores this steps working value.
    $wantsJson = str_contains(
        (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
        'application/json',
    );
    // Variable $action stores this steps working value.
    $action = (string) ($_POST['action'] ?? '');
    // Variable $status stores this steps working value.
    $status = (string) ($_POST['status'] ?? '');
    if ($action === 'single') {
        // Variable $logId stores this steps working value.
        $logId = (int) ($_POST['log_id'] ?? 0);
        try {
            admin_log_update_status($logId, $status);
            if ($wantsJson) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true,
                    'status' => $status,
                    'label' => admin_log_status_label($status),
                ]);
                return;
            }
        } catch (RuntimeException $exception) {
            admin_log_event(
                'error',
                'admin_log.update_failed',
                'Admin log status update failed.',
                [
                    'log_id' => $logId,
                    'status' => $status,
                    'error' => $exception->getMessage(),
                ],
            );
            if ($wantsJson) {
                if (ob_get_level() > 0) {
                    ob_end_clean();
                }
                http_response_code(422);
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => false,
                    'error' => $exception->getMessage(),
                ]);
                return;
            }
        }
        redirect_to(url_for('admin_logs'));
    }
    if (
        $action === 'bulk'
        && !empty($_POST['log_ids'])
        && is_array($_POST['log_ids'])
    ) {
        foreach ($_POST['log_ids'] as $selectedValue) {
            try {
                $selectedValue = trim((string) $selectedValue);
                if (str_starts_with($selectedValue, 'group:')) {
                    admin_log_update_group_status(
                        substr($selectedValue, 6),
                        $status,
                    );
                    continue;
                }
                admin_log_update_status((int) $selectedValue, $status);
            } catch (RuntimeException $exception) {
                admin_log_event(
                    'error',
                    'admin_log.bulk_update_failed',
                    'Bulk admin log status update failed.',
                    [
                        'log_id' => $selectedValue,
                        'status' => $status,
                        'error' => $exception->getMessage(),
                    ],
                );
            }
        }
        redirect_to(url_for('admin_logs'));
    }
    cms_not_found();
    return;
}

/**
 * Export one event, an entire group, or a submitted selection as diagnostic text.
 * @return void Sends an authenticated text response or a missing-entry response.
 */
function cms_admin_log_export(): void
{
    require_admin();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (isset($_POST['export_all_zip'])) {
            cms_admin_logs_export_zip();
            return;
        }
        if (isset($_POST['export_job_action'])) {
            cms_admin_log_export_job_mutation();
            return;
        }
        if (isset($_POST['process_export_job'])) {
            cms_admin_log_export_job_process();
            return;
        }
        if (is_string($_POST['diagnostic'] ?? null)
            && $_POST['diagnostic'] === 'selection') {
            cms_admin_log_diagnostic_selection_export();
            return;
        }
        if (in_array($_POST['complete_export'] ?? null, ['1', 'zip'], true)) {
            cms_admin_log_complete_export_selection();
            return;
        }
        cms_admin_log_export_selection();
        return;
    }
    if (isset($_GET['job_status']) || isset($_GET['export_storage'])) {
        cms_admin_log_export_job_read_response();
        return;
    }
    if (is_string($_GET['job_id'] ?? null)
        && preg_match('/^[a-f0-9]{32}$/D', $_GET['job_id']) === 1) {
        $part = $_GET['part'] ?? '0';
        if (!is_string($part) || preg_match('/^[0-9]{1,4}$/D', $part) !== 1) {
            cms_not_found();
            return;
        }
        cms_admin_log_export_job_download($_GET['job_id'], (int) $part, ($_GET['bundle'] ?? '') === '1');
        return;
    }
    if (is_string($_GET['diagnostic'] ?? null)
        && $_GET['diagnostic'] === '1') {
        cms_admin_log_diagnostic_export();
        return;
    }
    // $logId stores the requested admin log identifier from the query string.
    $logId = max(0, (int) ($_GET['id'] ?? 0));
    // $groupHash stores the optional grouped admin log hash from the query string.
    $groupHash = strtolower(trim((string) ($_GET['group'] ?? '')));
    if ($logId <= 0) {
        cms_not_found();
        return;
    }
    // $entry stores the exported admin log entry.
    $entry = admin_log_find($logId);
    if ($entry === null) {
        cms_not_found();
        return;
    }

    // $isGroupedExport is true only when the supplied group hash matches the representative row.
    $isGroupedExport = false;
    if ($groupHash !== '') {
        if (
            preg_match('/^[a-f0-9]{64}$/', $groupHash) !== 1
            || !hash_equals(admin_log_group_hash_for_entry($entry), $groupHash)
        ) {
            cms_not_found();
            return;
        }
        $isGroupedExport = true;
    }
    $groupFilters = admin_log_export_request_filters($_GET);

    // $fileName stores a filesystem-safe diagnostic export name.
    $fileName =
        'php-gallery-log-'
        . $logId
        . '-'
        . preg_replace(
            '/[^0-9A-Za-z_-]/',
            '-',
            (string) ($entry['event_key'] ?? 'event'),
        )
        . '.txt';
    if ($isGroupedExport) {
        $fileName =
            'php-gallery-log-group-'
            . substr($groupHash, 0, 12)
            . '-'
            . preg_replace(
                '/[^0-9A-Za-z_-]/',
                '-',
                (string) ($entry['event_key'] ?? 'event'),
            )
            . '.txt';
    }

    // Remove all application output buffers so a very large grouped export can stream directly.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileName . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    if (!$isGroupedExport) {
        echo admin_log_export_text($entry);
        return;
    }

    // $summary stores scalar group metadata without materializing raw LONGTEXT contexts.
    $summary = admin_log_group_member_summary($entry, $groupFilters);
    $groupCount = max(0, (int) ($summary['group_count'] ?? 0));
    $entry['first_created_at'] = (string) ($summary['first_created_at'] ?? '');
    $entry['latest_created_at'] = (string) (
        $summary['latest_created_at'] ?? ''
    );
    echo admin_log_export_group_header_text($entry, $groupCount);

    $beforeCreatedAt = null;
    $beforeId = 0;
    $written = 0;
    $batchSize = ADMIN_LOG_GROUP_MEMBER_EXPORT_BATCH_SIZE;
    while (true) {
        // $members stores one indexed keyset page, keeping memory bounded regardless of group size.
        $members = admin_log_group_member_export_batch(
            $entry,
            $beforeCreatedAt,
            $beforeId,
            $batchSize,
            $groupFilters,
        );
        if ($members === []) {
            break;
        }
        foreach ($members as $member) {
            $written++;
            echo '[' . $written . '/' . $groupCount . "]\n";
            echo admin_log_export_text($member) . "\n";
        }
        $lastMember = end($members);
        $beforeCreatedAt = is_array($lastMember)
            ? (string) ($lastMember['created_at'] ?? '')
            : '';
        $beforeId = is_array($lastMember)
            ? max(0, (int) ($lastMember['id'] ?? 0))
            : 0;
        if (
            count($members) < $batchSize
            || $beforeCreatedAt === ''
            || $beforeId <= 0
            || connection_aborted()
        ) {
            break;
        }
        if (function_exists('flush')) {
            flush();
        }
    }
}

/**
 * Stage and send a bounded sampled diagnostic for the active Admin log filters.
 * @return void Sends the complete sampled TXT file or a generic failure response.
 */
function cms_admin_log_diagnostic_export(): void
{
    $filePath = '';
    try {
        $filters = admin_log_export_request_filters($_GET);
        $filePath = admin_log_export_temp_path();
        $size = admin_log_diagnostic_write_export($filePath, $filters);
        $handle = @fopen($filePath, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to open staged diagnostic export.');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header(
            'Content-Disposition: attachment; filename="php-gallery-log-diagnostic.txt"',
        );
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        fpassthru($handle);
        fclose($handle);
        \Gallery\Services\admin_log_export_release($filePath);
    } catch (Throwable) {
        \Gallery\Services\admin_log_export_release($filePath);
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Unable to prepare the diagnostic export. Please try again.';
    }
}

/**
 * Validate and stage a diagnostic for selected rows, groups, or current filters.
 * @return void Sends the sampled attachment or a generic validation failure.
 */
function cms_admin_log_diagnostic_selection_export(): void
{
    verify_csrf();
    $scope = is_string($_POST['export_scope'] ?? null)
        ? $_POST['export_scope']
        : 'selected';
    $selection = [];
    try {
        if (!in_array($scope, ['selected', 'page', 'filtered'], true)) {
            throw new RuntimeException('Invalid diagnostic scope.');
        }
        if ($scope !== 'filtered') {
            $decoded = json_decode(
                is_string($_POST['export_tokens_json'] ?? null)
                    ? $_POST['export_tokens_json']
                    : '{}',
                true,
            );
            $mapping = is_array($decoded) ? $decoded : [];
            $values = $scope === 'page' ? array_values($mapping) : [];
            if ($scope === 'selected') {
                foreach ((array) ($_POST['log_ids'] ?? []) as $selectedId) {
                    if (!is_string($selectedId)) {
                        throw new RuntimeException('Invalid diagnostic selection.');
                    }
                    $values[] = $mapping[$selectedId] ?? $selectedId;
                }
                array_push(
                    $values,
                    ...(array) ($_POST['export_members'] ?? []),
                );
            }
            $tokens = [];
            foreach ($values as $value) {
                if (!is_string($value)) {
                    throw new RuntimeException('Invalid diagnostic selection.');
                }
                $tokens[] = $value;
            }
            if ($tokens === []) {
                throw new RuntimeException('Empty diagnostic selection.');
            }
            $selection = admin_log_export_selection($tokens);
        }
    } catch (RuntimeException) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Unable to prepare the diagnostic export. Please try again.';
        return;
    }

    $filters = admin_log_export_request_filters($_POST);
    $filePath = '';
    try {
        $filePath = admin_log_export_temp_path();
        $size = $scope === 'filtered'
            ? admin_log_diagnostic_write_export($filePath, $filters)
            : admin_log_diagnostic_write_selection_export(
                $filePath,
                $selection,
                $filters,
            );
        $handle = @fopen($filePath, 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to open staged diagnostic export.');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="php-gallery-log-diagnostic.txt"');
        header('Content-Length: ' . $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        fpassthru($handle);
        fclose($handle);
        \Gallery\Services\admin_log_export_release($filePath);
    } catch (Throwable) {
        \Gallery\Services\admin_log_export_release($filePath);
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo 'Unable to prepare the diagnostic export. Please try again.';
    }
}

/**
 * Return whether this export request asks for a negotiated JSON job receipt.
 *
 * @return bool True only when the caller explicitly accepts application/json.
 */
function cms_admin_log_export_wants_json(): bool
{
    return str_contains(
        (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
        'application/json',
    );
}

/**
 * Retain the current Admin Logs browse coordinates on form fallback.
 *
 * @param ?string $jobId Optional accepted export to highlight.
 * @return string Installation-local route assembled by the existing URL owner.
 */
function cms_admin_log_export_return_url(?string $jobId = null): string
{
    $params = $jobId === null ? [] : ['export_job' => $jobId];
    $params += admin_log_time_range_input($_POST + $_GET);
    foreach (['category', 'q', 'time_sort', 'grouped', 'per_page', 'log_page'] as $name) {
        $raw = $_POST[$name] ?? $_GET[$name] ?? null;
        if (is_string($raw)) {
            $params[$name] = $raw;
        }
    }
    $severities = $_POST['severities'] ?? $_GET['severities'] ?? null;
    if (is_array($severities)) {
        $params['severities'] = admin_log_normalize_severity_filter($severities);
        $params['severity_filter_submitted'] = '1';
    }
    return url_for('admin_logs', $params);
}

/**
 * Send a safe accepted-job response for browser clipboard requests or native forms.
 *
 * @param array<string,mixed> $job Safe owner-scoped export job status.
 * @param bool $json Whether to return a negotiated JSON receipt instead of redirecting.
 * @return void Returns a 202 receipt or redirects to the resumable job page.
 */
function cms_admin_log_export_job_accepted(array $job, bool $json): void
{
    flash_message('success', t(
        'admin.logs.export_job_started',
        'Complete export queued. This page will show its progress and download when ready.',
    ));
    $jobUrl = cms_admin_log_export_return_url((string) ($job['id'] ?? ''));
    if (!$json) {
        redirect_to($jobUrl);
        return;
    }
    http_response_code(202);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'status' => 'queued',
        'id' => (string) ($job['id'] ?? ''),
        'url' => $jobUrl,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * Return a bounded queue failure without exposing exception or filesystem details.
 *
 * @param Throwable $exception Internal queue refusal or storage failure.
 * @param bool $json Whether the caller accepts the JSON status contract.
 * @return void Sends an authenticated, no-store busy or unavailable response.
 */
function cms_admin_log_export_job_failure_response(
    Throwable $exception,
    bool $json,
): void {
    $code = match ($exception->getMessage()) {
        'Another complete log export is active.' => 'busy',
        'Another export job is being created.' => 'busy',
        'An export result is in use.' => 'busy',
        'Export job storage requires recovery.' => 'recovery',
        'Export job count limit reached.' => 'job_limit',
        'Export job byte limit reached.' => 'byte_limit',
        'An export row exceeds the complete job limit.' => 'artifact_limit',
        default => 'unavailable',
    };
    $fallback = match ($code) {
        'busy' => 'Another complete export is active. Try again when it finishes.',
        'recovery' => 'Export storage needs recovery. Existing work was left unchanged.',
        'job_limit' => 'The export job limit was reached. Delete a previous export and try again.',
        'byte_limit' => 'The export storage quota was reached. Delete a previous export and try again.',
        'artifact_limit' => 'A log record exceeds the export size limit.',
        default => 'Unable to queue the complete export. Please try again.',
    };
    $message = t(
        'admin.logs.export_queue_' . $code,
        $fallback,
    );
    http_response_code($code === 'busy' ? 409 : 503);
    header('Cache-Control: no-store');
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'error',
            'code' => $code,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return;
    }
    flash_message('admin_notice', $message);
    redirect_to(cms_admin_log_export_return_url());
}

/**
 * Queue a complete export using the same validated filter and selector tokens
 * as the existing TXT download action.
 * @return void Redirects to the Admin logs page with an owner-scoped receipt.
 */
function cms_admin_log_complete_export_selection(): void
{
    verify_csrf();
    $wantsJson = cms_admin_log_export_wants_json();
    $scope = is_string($_POST['export_scope'] ?? null)
        ? $_POST['export_scope']
        : 'selected';
    $selection = null;
    try {
        if (!in_array($scope, ['selected', 'page', 'filtered'], true)) {
            throw new RuntimeException('Invalid export scope.');
        }
        if ($scope !== 'filtered') {
            $decoded = json_decode(
                is_string($_POST['export_tokens_json'] ?? null)
                    ? $_POST['export_tokens_json']
                    : '{}',
                true,
            );
            $mapping = is_array($decoded) ? $decoded : [];
            $values = $scope === 'page' ? array_values($mapping) : [];
            if ($scope === 'selected') {
                foreach ((array) ($_POST['log_ids'] ?? []) as $selectedId) {
                    if (!is_string($selectedId)) {
                        throw new RuntimeException('Invalid export selection.');
                    }
                    $values[] = $mapping[$selectedId] ?? $selectedId;
                }
                array_push($values, ...(array) ($_POST['export_members'] ?? []));
            }
            $tokens = [];
            foreach ($values as $value) {
                if (!is_string($value)) {
                    throw new RuntimeException('Invalid export selection.');
                }
                $tokens[] = $value;
            }
            if ($tokens === []) {
                throw new RuntimeException('Empty export selection.');
            }
            $selection = admin_log_export_selection($tokens);
        }
        $filters = admin_log_export_request_filters($_POST);
        $job = \Gallery\Services\admin_log_export_job_create(
            $filters,
            (int) (\Gallery\Core\current_user()['id'] ?? 0),
            $selection,
            ($_POST['complete_export'] ?? '') === 'zip' ? 'zip' : 'txt',
            ($_POST['replace_oldest_export'] ?? '') === '1',
            $scope,
        );
        cms_admin_log_export_job_accepted($job, $wantsJson);
    } catch (Throwable $exception) {
        cms_admin_log_export_job_failure_response($exception, $wantsJson);
    }
}

/**
 * Return only public owner status or aggregate installation storage.
 *
 * @return void Sends the authenticated, non-cacheable JSON read response.
 */
function cms_admin_log_export_job_read_response(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (isset($_GET['job_status'])) {
        $jobId = is_string($_GET['job_status']) ? $_GET['job_status'] : '';
        $data = \Gallery\Services\admin_log_export_job_status(
            $jobId,
            (int) (\Gallery\Core\current_user()['id'] ?? 0),
        );
        if ($data === null) {
            http_response_code(404);
            $data = ['code' => 'job_unavailable'];
        }
    } else {
        $data = \Gallery\Services\admin_log_export_job_storage_status();
        if ($data === null) {
            http_response_code(503);
            $data = ['code' => 'unavailable'];
        }
    }
    echo json_encode($data, JSON_THROW_ON_ERROR);
}

/**
 * Route cancellation and deletion through the export lifecycle owner.
 *
 * @return void Returns a safe JSON outcome or redirects a native form submission.
 */
function cms_admin_log_export_job_mutation(): void
{
    verify_csrf();
    $jobId = is_string($_POST['process_export_job'] ?? null)
        ? $_POST['process_export_job']
        : '';
    $action = is_string($_POST['export_job_action'] ?? null)
        ? $_POST['export_job_action']
        : '';
    $actorId = (int) (\Gallery\Core\current_user()['id'] ?? 0);
    $code = $action === 'clear'
        ? \Gallery\Services\admin_log_export_job_clear_results($actorId)
        : \Gallery\Services\admin_log_export_job_mutate($jobId, $actorId, $action);
    if (!cms_admin_log_export_wants_json()) {
        if ($code !== 'ok') {
            flash_message('admin_notice', t(
                'admin.logs.export_job_failed',
                'The export could not be updated. Please try again.',
            ));
        }
        redirect_to(cms_admin_log_export_return_url());
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code(match ($code) {
        'ok' => 200,
        'job_unavailable' => 404,
        'busy', 'invalid_state' => 409,
        default => 503,
    });
    echo json_encode([
        'code' => $code,
        'storage' => $code === 'ok' ? \Gallery\Services\admin_log_export_job_storage_status() : null,
    ], JSON_THROW_ON_ERROR);
}

/**
 * Advance a single owner-authorized export using the scheduler's worker lease.
 *
 * @return void Sends the latest public status as a JSON response.
 */
function cms_admin_log_export_job_process(): void
{
    verify_csrf();
    $jobId = is_string($_POST['process_export_job'] ?? null)
        ? $_POST['process_export_job']
        : '';
    $actorId = (int) (\Gallery\Core\current_user()['id'] ?? 0);
    $job = \Gallery\Services\admin_log_export_job_status($jobId, $actorId);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($job === null) {
        http_response_code(404);
        echo '{"code":"job_unavailable"}';
        return;
    }
    if (!in_array($job['status'], ['completed', 'failed', 'cancelled'], true)) {
        // Release the session before a bounded batch so other Admin tabs remain usable.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $started = hrtime(true);
        $hint = filter_var($_POST['batch_rows'] ?? null, FILTER_VALIDATE_INT);
        $result = \Gallery\Services\admin_log_export_job_process_one(
            $jobId,
            null,
            is_int($hint) ? $hint : null,
        );
        $job = \Gallery\Services\admin_log_export_job_status($jobId, $actorId);
        if ($job === null) {
            http_response_code(404);
            echo '{"code":"job_unavailable"}';
            return;
        }
        $job['busy'] = !empty($result['busy']);
        $job['server_processing_ms'] = (int) round((hrtime(true) - $started) / 1e6);
    }
    echo json_encode($job, JSON_THROW_ON_ERROR);
}

/**
 * Stream only a completed, owner-authorized and digest-verified job artifact.
 * @param string $jobId Validated runner-generated identifier.
 * @param int $part Verified ZIP part number, or zero for TXT and ZIP manifests.
 * @param bool $bundle Whether the owner requested the complete ZIP of retained parts.
 * @return void Sends the authenticated attachment or an unavailable response.
 */
function cms_admin_log_export_job_download(string $jobId, int $part = 0, bool $bundle = false): void
{
    $lock = null;
    $handle = null;
    try {
        $actorId = (int) (\Gallery\Core\current_user()['id'] ?? 0);
        $job = \Gallery\Services\admin_log_export_job_status($jobId, $actorId);
        if (empty($job['download_ready'])) {
            cms_not_found();
            return;
        }
        $lock = \Gallery\Services\admin_log_export_job_lock($jobId);
        if (!is_resource($lock)) {
            throw new RuntimeException('Export artifact is busy.');
        }
        if ($bundle) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            cms_admin_log_export_job_download_bundle($jobId, $actorId);
            return;
        }
        $descriptor = \Gallery\Services\admin_log_export_job_download_descriptor(
            $jobId,
            $actorId,
            $part,
        );
        if (!is_array($descriptor)) {
            throw new RuntimeException('Export artifact is unavailable.');
        }
        $handle = @fopen((string) $descriptor['path'], 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Export artifact is unavailable.');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . ($descriptor['content_type'] ?? 'text/plain; charset=utf-8'));
        $filename = isset($descriptor['content_type']) ? $descriptor['filename'] : 'php-gallery-logs-complete.txt';
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (int) $descriptor['size']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        if (\Gallery\Core\request_method() !== 'HEAD') {
            fpassthru($handle);
        }
    } catch (Throwable) {
        if ($bundle) {
            if (headers_sent()) {
                return;
            }
            http_response_code(503);
            header_remove('Content-Disposition');
            header_remove('Content-Length');
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            echo t(
                'admin.logs.export_job_bundle_unavailable',
                'Complete ZIP unavailable. Try again or download the individual ZIP parts.',
            );
            return;
        }
        flash_message('admin_notice', t(
            'admin.logs.export_failed_plain',
            'Unable to export admin logs.',
        ));
        redirect_to(cms_admin_log_export_return_url($jobId));
    } finally {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

/**
 * Stream the complete ZIP after its manifest and parts pass verification under the job lease.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param int $actorId Authenticated administrator identity.
 * @return void Sends the authorized ZIP or returns after a disconnected transfer.
 */
function cms_admin_log_export_job_download_bundle(string $jobId, int $actorId): void
{
    $bundle = \Gallery\Services\admin_log_export_job_bundle_descriptor($jobId, $actorId);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="php-gallery-logs-complete.zip"');
    header('Content-Length: ' . $bundle['size']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (\Gallery\Core\request_method() === 'HEAD') {
        return;
    }

    foreach ($bundle['files'] as $entry) {
        $handle = @fopen($entry['path'], 'rb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Export artifact became unavailable.');
        }
        try {
            echo $entry['header'];
            if (fpassthru($handle) === false || connection_aborted()) {
                return;
            }
        } finally {
            fclose($handle);
        }
    }
    echo $bundle['directory'];
}

/**
 * Stream the selected logs or all filtered raw records through the existing export route.
 * @return void Sends complete text, or a localized validation error before streaming.
 */
function cms_admin_log_export_selection(): void
{
    verify_csrf();
    $wantsJson = cms_admin_log_export_wants_json();
    $scope = (string) ($_POST['export_scope'] ?? 'selected');
    $tokens = [];
    $selection = [];
    try {
        if (!in_array($scope, ['selected', 'page', 'filtered'], true)) {
            throw new RuntimeException('Invalid export scope.');
        }
        if ($scope !== 'filtered') {
            $decodedMapping = json_decode(
                is_string($_POST['export_tokens_json'] ?? null)
                    ? $_POST['export_tokens_json']
                    : '{}',
                true,
            );
            $mapping = is_array($decodedMapping) ? $decodedMapping : [];
            $values = $scope === 'page' ? array_values($mapping) : [];
            if ($scope === 'selected') {
                foreach ((array) ($_POST['log_ids'] ?? []) as $selectedValue) {
                    if (!is_string($selectedValue)) {
                        throw new RuntimeException('Invalid export selection.');
                    }
                    $values[] = $mapping[$selectedValue] ?? $selectedValue;
                }
                array_push(
                    $values,
                    ...(array) ($_POST['export_members'] ?? []),
                );
            }
            foreach ($values as $value) {
                if (!is_string($value)) {
                    throw new RuntimeException('Invalid export selection.');
                }
                $tokens[] = $value;
            }
            if ($tokens === []) {
                throw new RuntimeException('Empty export selection.');
            }
            $selection = admin_log_export_selection($tokens);
        }
    } catch (RuntimeException) {
        header('Cache-Control: no-store');
        if ($wantsJson) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo '{"code":"invalid_selection"}';
            return;
        }
        flash_message('admin_notice', t(
            'admin.logs.actions.export_failed',
            'Unable to export logs. Please try again.',
        ));
        redirect_to(cms_admin_log_export_return_url());
    }
    $filters = admin_log_export_request_filters($_POST);
    // Existing browser bundles negotiate both receipt JSON and plain clipboard text.
    $copy = ($_POST['clipboard'] ?? null) === '1'
        || ($wantsJson && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/plain'));
    if ($copy) {
        cms_admin_log_send_clipboard_export($filters, $scope === 'filtered' ? null : $selection);
        return;
    }
    $selectedGroups = array_filter(
        $selection,
        static fn(array $item): bool => !empty($item['group']),
    );
    if ($wantsJson && $selectedGroups !== []) {
        $smallGroupText = admin_log_small_group_clipboard_text(
            $selection,
            $filters,
        );
        if (is_string($smallGroupText)) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            echo $smallGroupText;
            return;
        }
    }
    $matchingCount = $scope === 'filtered'
        ? admin_log_count(null, $filters)
        : 0;
    if ($matchingCount > 1000 || $selectedGroups !== []) {
        try {
            $jobSelection = $scope === 'filtered' ? null : $selection;
            $job = \Gallery\Services\admin_log_export_job_create(
                $filters,
                (int) (\Gallery\Core\current_user()['id'] ?? 0),
                $jobSelection,
                scope: $scope,
            );
            cms_admin_log_export_job_accepted($job, $wantsJson);
            return;
        } catch (Throwable $exception) {
            cms_admin_log_export_job_failure_response(
                $exception,
                $wantsJson,
            );
            return;
        }
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header(
        'Content-Disposition: attachment; filename="php-gallery-logs-'
            . $scope
            . '.txt"',
    );
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    $chunks = $scope === 'filtered'
        ? admin_log_filtered_text_chunks($filters)
        : admin_log_selection_text_chunks($selection, $filters);
    foreach ($chunks as $chunk) {
        echo $chunk;
        if (connection_aborted()) {
            break;
        }
    }
}

/**
 * Send a complete clipboard response or a safe error before any log bytes are sent.
 * @param array{category:string,severities:list<string>,q:string,time_sort:string} $filters Validated export filters.
 * @param list<array{entry:array<string,int|string|null>,group:bool}>|null $selection Exact selection, or null for all matches.
 * @return void Returns complete plain text or an authenticated error response.
 */
function cms_admin_log_send_clipboard_export(array $filters, ?array $selection): void
{
    try {
        $export = \Gallery\Services\admin_log_prepare_clipboard_export($filters, $selection);
    } catch (\LengthException) {
        http_response_code(413);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo '{"code":"clipboard_limit"}';
        return;
    } catch (Throwable) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo '{"code":"unavailable"}';
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . $export['bytes']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    try {
        fpassthru($export['stream']);
    } finally {
        fclose($export['stream']);
    }
}

/**
 * Export all admin logs as a ZIP containing matching CSV and JSON data files.
 * @return void Streams the authenticated attachment and releases its request-owned temporary archive.
 */
function cms_admin_logs_export_zip(): void
{
    require_admin();
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    if ($isPost) {
        verify_csrf();
    }
    $filePath = '';
    try {
        $snapshot = \Gallery\Services\admin_log_export_small_zip_snapshot();
        if ($snapshot === null) {
            cms_admin_log_queue_zip_export($isPost);
            return;
        }
        // $filePath stores only the finished ZIP; CSV and JSON rows are streamed through temporary files.
        $filePath = admin_log_export_temp_path();
        admin_log_create_export_zip_streamed(
            $filePath,
            \Gallery\Services\ADMIN_LOG_EXPORT_JOB_BATCH_ROWS,
            $snapshot,
        );
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $download = admin_log_export_zip_descriptor(
            $filePath,
            admin_log_export_zip_filename(),
        );
        header('Content-Type: application/zip');
        header(
            'Content-Disposition: attachment; filename="'
                . (string) $download['filename']
                . '"',
        );
        header('Content-Length: ' . (int) $download['size']);
        header('X-Content-Type-Options: nosniff');
        readfile((string) $download['path']);
        \Gallery\Services\admin_log_export_release((string) $download['path']);
        return;
    } catch (\LengthException) {
        \Gallery\Services\admin_log_export_release($filePath);
        cms_admin_log_queue_zip_export($isPost);
    } catch (Throwable $exception) {
        \Gallery\Services\admin_log_export_release($filePath);
        admin_log_event(
            'error',
            'admin_log.export_zip_failed',
            'Admin log ZIP export failed.',
            [
                'error' => $exception->getMessage(),
            ],
            [
                'severity' => 'error',
                'category' => 'admin',
            ],
        );
        if (ob_get_level() > 0) {
            ob_end_clean();
        }
        flash_message('admin_notice', t('admin.logs.export_failed_plain', 'Unable to export admin logs.'));
        redirect_to(cms_admin_log_export_return_url());
    }
}

/**
 * Start a verified multipart ZIP after authenticated route admission.
 *
 * @param bool $isPost Whether the caller has submitted the authenticated CSRF-checked form.
 * @return void Returns a safe job receipt or redirects to the Admin Logs form.
 */
function cms_admin_log_queue_zip_export(bool $isPost): void
{
    if (!$isPost) {
        flash_message('admin_notice', t(
            'admin.logs.export_jobs.start_zip',
            'Start the resumable ZIP export from Admin Logs.',
        ));
        redirect_to(cms_admin_log_export_return_url());
    }
    try {
        $job = \Gallery\Services\admin_log_export_job_create(
            [],
            (int) (\Gallery\Core\current_user()['id'] ?? 0),
            null,
            'zip',
        );
        cms_admin_log_export_job_accepted($job, cms_admin_log_export_wants_json());
    } catch (Throwable $exception) {
        cms_admin_log_export_job_failure_response($exception, cms_admin_log_export_wants_json());
    }
}
