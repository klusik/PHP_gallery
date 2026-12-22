<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_logs.php
 * Module Type: View
 *
 * Purpose:
 *   Renders Admin log pages, archive policy/status and live-log workspaces.
 *
 * Responsibilities:
 *   - Render the shared Admin log heading and subsection navigation
 *   - Render controller-prepared live-log filters and result table shell
 *   - Render bounded archive policy status and segment navigation
 *   - Render presentation-only empty state markup for AJAX responses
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
 *   - Do not read request globals from this view.
 *   - Do not call models or domain services from this view.
 *   - Log rows and pagination are trusted fragments prepared by controller-owned compatibility renderers until their dedicated Stage 3 extraction.
 *
 * Last Updated:
 *   2026-12-09
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;

/**
 * Render the shared Admin log heading and server-backed subsection navigation.
 *
 * @param array<string, mixed> $viewModel Controller-prepared heading state.
 * @return void Emits the shared heading and subsection navigation.
 */
function view_render_admin_log_page_heading(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $urls = (array) ($viewModel['urls'] ?? []);
    $activeSection = (string) ($viewModel['active_section'] ?? 'logs');
    $maintenance = $activeSection === 'maintenance';

    echo
        '<header class="admin-workspace-header' . ($maintenance ? ' admin-log-archive-page-heading' : '') . '"><div><h1>'
            . e((string) ($maintenance
                ? ($labels['section_maintenance'] ?? 'Maintenance & archives')
                : ($labels['title'] ?? 'Admin log')))
            . '</h1>';
    if (!$maintenance) {
        echo '<p>' . e((string) ($labels['intro'] ?? '')) . '</p>';
    }
    echo '</div><nav class="nav">';
    echo
        '<a class="ui-button ui-button--secondary" href="'
            . e((string) ($urls['admin'] ?? ''))
            . '">'
            . e((string) ($labels['back_to_dashboard'] ?? 'Back to dashboard'))
            . '</a>';
    if (!empty($viewModel['telemetry_enabled'])) {
        echo
            '<a class="ui-button ui-button--secondary" href="'
                . e((string) ($urls['telemetry'] ?? ''))
                . '">'
                . e(
                    (string) (
                        $labels['anonymous_telemetry'] ?? 'Anonymous telemetry'
                    ),
                )
                . '</a>';
    }
    echo '</nav></header>';
    view_render_admin_log_section_tabs($viewModel);
}

/**
 * Render server-backed Admin Logs subsection navigation.
 *
 * @param array<string, mixed> $viewModel Controller-prepared heading state.
 * @return void Emits the subsection navigation.
 */
function view_render_admin_log_section_tabs(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $urls = (array) ($viewModel['urls'] ?? []);
    $activeSection = (string) ($viewModel['active_section'] ?? 'logs');

    echo
        '<nav class="ui-tabs ui-tabs--nested admin-subtabs admin-log-section-tabs" aria-label="'
            . e((string) ($labels['sections_aria'] ?? 'Admin log sections'))
            . '">';
    echo '<div class="admin-subtab-list ui-tabs__list">';
    echo
        '<a class="admin-subtab ui-tabs__item'
            . ($activeSection === 'logs' ? ' is-active' : '')
            . '" href="'
            . e((string) ($urls['logs'] ?? ''))
            . '"'
            . ($activeSection === 'logs' ? ' aria-current="page"' : '')
            . '>'
            . e((string) ($labels['section_logs'] ?? 'Logs'))
            . '</a>';
    echo
        '<a class="admin-subtab ui-tabs__item'
            . ($activeSection === 'maintenance' ? ' is-active' : '')
            . '" href="'
            . e((string) ($urls['maintenance'] ?? ''))
            . '"'
            . ($activeSection === 'maintenance' ? ' aria-current="page"' : '')
            . '>'
            . e(
                (string) (
                    $labels['section_maintenance'] ?? 'Maintenance & archives'
                ),
            )
            . '</a>';
    echo '</div></nav>';
}

/**
 * Render the Admin log empty-result fragment shared by full-page and AJAX responses.
 *
 * @param string $message Empty-state message.
 * @return string Rendered empty state markup.
 */
function view_render_admin_log_empty(string $message): string
{
    return '<p class="ui-feedback" data-ui-state="info">' . e($message) . '</p>';
}

/**
 * Render the compact legacy Admin log row used by compatibility call sites.
 *
 * @param array<string,mixed> $entry Controller-prepared log entry.
 * @param string $contextJson Compact context JSON, or an empty string.
 * @return string Rendered table row.
 */
function view_render_admin_log_legacy_row(
    array $entry,
    string $contextJson = '',
): string {
    return (
        '<tr>'
            . '<td>'
            . e((string) ($entry['created_at'] ?? ''))
            . '</td>'
            . '<td>'
            . e((string) ($entry['event_key'] ?? ''))
            . '</td>'
            . '<td>'
            . e((string) ($entry['message'] ?? ''))
            . (
                $contextJson !== ''
                    ? '<div class="muted">' . e($contextJson) . '</div>'
                    : ''
            )
            . '</td>'
            . '<td>'
            . e((string) ($entry['username'] ?? ''))
            . '</td>'
            . '</tr>'
    );
}

/**
 * Render live Admin log pagination from controller-prepared links.
 *
 * @param array<string,mixed> $viewModel Pagination presentation model.
 * @return string Rendered pagination markup.
 */
function view_render_admin_log_pagination(array $viewModel): string
{
    $page = max(1, (int) ($viewModel['page'] ?? 1));
    $totalPages = max(1, (int) ($viewModel['total_pages'] ?? 1));
    $links = is_array($viewModel['links'] ?? null) ? $viewModel['links'] : [];
    ob_start();
    echo
        '<nav class="pagination admin-log-pagination" data-admin-log-pagination aria-label="'
            . e((string) ($viewModel['aria_label'] ?? 'Pagination'))
            . '">';
    echo
        '<span class="pagination-status">'
            . e((string) ($viewModel['range_label'] ?? ''))
            . '</span>';
    if ($totalPages > 1) {
        echo
            '<a class="pagination-link'
                . ($page <= 1 ? ' is-disabled' : '')
                . '" href="'
                . e((string) ($viewModel['previous_url'] ?? ''))
                . '" data-admin-log-page-link="'
                . max(1, $page - 1)
                . '">'
                . e((string) ($viewModel['previous_label'] ?? 'Previous'))
                . '</a>';
        foreach ($links as $link) {
            if (!is_array($link)) {
                continue;
            }
            if (!empty($link['gap_before'])) {
                echo '<span class="pagination-gap">...</span>';
            }
            $number = max(1, (int) ($link['page'] ?? 1));
            if (!empty($link['current'])) {
                echo
                    '<span class="pagination-link is-current" aria-current="page">'
                        . e((string) $number)
                        . '</span>';
            } else {
                echo
                    '<a class="pagination-link" href="'
                        . e((string) ($link['url'] ?? ''))
                        . '" data-admin-log-page-link="'
                        . $number
                        . '">'
                        . e((string) $number)
                        . '</a>';
            }
        }
        echo
            '<a class="pagination-link'
                . ($page >= $totalPages ? ' is-disabled' : '')
                . '" href="'
                . e((string) ($viewModel['next_url'] ?? ''))
                . '" data-admin-log-page-link="'
                . min($totalPages, $page + 1)
                . '">'
                . e((string) ($viewModel['next_label'] ?? 'Next'))
                . '</a>';
        echo
            '<span class="pagination-status">'
                . e((string) ($viewModel['status_label'] ?? ''))
                . '</span>';
    }
    echo '</nav>';
    return (string) ob_get_clean();
}

/**
 * Render the live Admin log filter and results workspace.
 *
 * @param array<string, mixed> $viewModel Controller-prepared presentation state.
 * @return void
 */
function view_render_admin_logs_live(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $urls = (array) ($viewModel['urls'] ?? []);
    $categoryOptions = (array) ($viewModel['category_options'] ?? []);
    $severityOptions = (array) ($viewModel['severity_options'] ?? []);
    $statusOptions = (array) ($viewModel['status_options'] ?? []);
    $pageSizeOptions = (array) ($viewModel['page_size_options'] ?? []);
    $selectedSeverities = array_values(
        (array) ($viewModel['selected_severities'] ?? []),
    );
    $category = (string) ($viewModel['category'] ?? '');
    $timeSort = (string) ($viewModel['time_sort'] ?? 'desc');
    $rangeInput = (array) ($viewModel['range_input'] ?? ['time_range' => 'all']);
    $rangeError = (string) ($viewModel['range_error'] ?? '');
    $customRange = ($rangeInput['time_range'] ?? '') === 'custom';
    $grouped = !empty($viewModel['grouped']);
    $pageSize = (int) ($viewModel['page_size'] ?? 150);
    $currentPage = (int) ($viewModel['current_page'] ?? 1);
    $query = (string) ($viewModel['query'] ?? '');
    $countText = (string) ($viewModel['count_text'] ?? '');
    $hasLogs = !empty($viewModel['has_logs']);
    $paginationHtml = (string) ($viewModel['pagination_html'] ?? '');
    $rowsHtml = (string) ($viewModel['rows_html'] ?? '');
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    $notice = (string) ($viewModel['notice'] ?? '');

    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info">' . e($notice) . '</div>';
    }

    $exportJobs = array_values((array) ($viewModel['export_jobs'] ?? []));
    $exportUrl = (string) ($viewModel['export_job_download_url'] ?? '');
    if ($exportJobs !== []) {
        $storage = (array) ($viewModel['export_storage'] ?? []);
        $storageLabel = $storage === [] ? '' : strtr(
            (string) ($labels['job_storage'] ?? '{retained}/{limit} retained · {active} active · {used}/{quota} MiB'),
            [
                '{retained}' => (string) $storage['retained'],
                '{limit}' => (string) $storage['max_retained'],
                '{active}' => (string) $storage['active'],
                '{used}' => number_format($storage['bytes'] / 1048576, 1),
                '{quota}' => number_format($storage['max_bytes'] / 1048576),
            ],
        );
        echo '<details class="ui-surface admin-log-export-jobs" open><summary>'
            . e((string) ($labels['job_title'] ?? 'Export jobs'))
            . ' <span class="muted" data-export-job-storage>' . e($storageLabel) . '</span></summary>';
        foreach ($exportJobs as $job) {
            $jobId = (string) ($job['id'] ?? '');
            $status = (string) ($job['status'] ?? '');
            $active = !in_array($status, ['completed', 'failed', 'cancelled'], true);
            $zip = ($job['format'] ?? 'txt') === 'zip';
            $scopeLabel = match ($job['scope'] ?? '') {
                'selected' => $labels['selected'] ?? 'Selected',
                'page' => $labels['this_page'] ?? 'This page',
                'all' => $labels['job_all'] ?? 'All logs',
                default => $labels['all_filtered'] ?? 'All filtered',
            };
            $downloadUrl = $exportUrl
                . (str_contains($exportUrl, '?') ? '&' : '?') . 'job_id=' . rawurlencode($jobId);
            echo '<form method="post" class="admin-log-export-job" data-export-job action="'
                . e($exportUrl) . '" data-active="' . ($active ? '1' : '0')
                . '" data-labels="' . e(json_encode($labels, JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}')
                . '">' . $csrfHtml
                . '<input type="hidden" name="process_export_job" value="' . e($jobId) . '">'
                . '<span>' . e((string) ($job['created_at'] ?? '')) . '</span>'
                . '<span>' . ($zip ? 'ZIP' : 'TXT') . '</span>'
                . '<span>' . e((string) $scopeLabel) . '</span>'
                . '<span data-export-job-size>' . e(number_format((int) ($job['output_bytes'] ?? 0) / 1048576, 1))
                . ' MiB</span><span data-export-job-expires>'
                . e(!empty($job['expires_at']) ? gmdate('Y-m-d H:i:s', (int) $job['expires_at']) : '')
                . '</span><span data-export-job-phase>'
                . e((string) ($labels['job_' . $status] ?? $status)) . '</span>'
                . '<span data-export-job-count>' . e((string) ($job['written_rows'] ?? 0))
                . ' / ' . e((string) ($job['expected_rows'] ?? 0)) . '</span>'
                . '<progress data-export-job-progress aria-label="' . e((string) ($labels['job_title'] ?? 'Export jobs'))
                . '" max="100" value="' . e((string) ($job['progress_percent'] ?? 0)) . '"></progress>'
                . '<span data-export-job-estimate></span>'
                . '<span data-export-job-error role="status">' . e((string) ($job['error_code'] ?? '')) . '</span>'
                . '<button type="button" class="ui-button ui-button--quiet" data-export-job-toggle hidden>'
                . e((string) ($labels['job_pause'] ?? 'Pause')) . '</button>'
                . '<a class="ui-button ui-button--secondary" data-export-job-download href="'
                . e($downloadUrl . ($zip ? '&bundle=1' : '')) . '"'
                . (empty($job['download_ready']) ? ' hidden' : '') . '>'
                . e((string) ($zip ? ($labels['job_bundle'] ?? 'Download complete ZIP') : ($labels['job_download'] ?? 'Download')))
                . '</a><details data-export-job-parts' . (!$zip || empty($job['download_ready']) ? ' hidden' : '') . '><summary>'
                . e((string) ($labels['job_parts'] ?? 'ZIP parts')) . '</summary>'
                . '<a href="' . e($downloadUrl) . '">'
                . e((string) ($labels['job_manifest'] ?? 'Download manifest')) . '</a><div>';
            for ($part = 1; $part <= (int) ($job['parts'] ?? 0); $part++) {
                echo '<a href="' . e($downloadUrl . '&part=' . $part) . '">' . e((string) $part) . '</a> ';
            }
            echo '</div></details>'
                . '<button type="submit" class="ui-button ui-button--quiet" name="export_job_action" value="cancel"'
                . ($active ? '' : ' hidden') . '>'
                . e((string) ($labels['job_cancel'] ?? 'Cancel')) . '</button>'
                . '<button type="submit" class="ui-button ui-button--quiet" name="export_job_action" value="delete"'
                . ($active ? ' hidden' : '') . '>'
                . e((string) ($labels['job_delete'] ?? 'Delete')) . '</button></form>';
        }
        if (array_intersect(['completed', 'failed'], array_column($exportJobs, 'status')) !== []) {
            echo '<form method="post" action="' . e($exportUrl) . '">' . $csrfHtml
                . '<button type="submit" class="ui-button ui-button--quiet" name="export_job_action" value="clear">'
                . e((string) ($labels['job_clear'] ?? 'Clear completed exports')) . '</button></form>';
        }
        echo '</details>';
    }

    echo
        '<section class="ui-surface admin-log-filters-panel"><div class="admin-log-filters-header"><h2>'
            . e((string) ($labels['filters'] ?? 'Filters'))
            . '</h2><div class="admin-log-filters-header-actions"><form method="post" action="'
            . e($exportUrl) . '">' . $csrfHtml
            . '<button type="submit" name="export_all_zip" value="1" class="ui-button ui-button--secondary">'
            . e((string) ($labels['export_all_zip'] ?? 'Export all logs ZIP'))
            . '</button></form><a class="ui-button ui-button--secondary" data-admin-log-diagnostic-export href="'
            . e((string) ($urls['export_diagnostic'] ?? ''))
            . '">'
            . e((string) ($labels['export_diagnostic'] ?? 'Download diagnostic summary'))
            . '</a><span class="ui-feedback admin-log-filter-state" data-ui-state="'
            . ($rangeError === '' ? 'info' : 'error')
            . '" data-admin-log-live-state aria-live="polite">' . e($rangeError) . '</span></div></div><form method="get" action="'
            . e((string) ($urls['index'] ?? ''))
            . '" class="admin-log-filter-grid" data-admin-log-filter-form data-admin-log-live-url="'
            . e((string) ($urls['live'] ?? ''))
            . '" data-admin-log-searching-text="'
            . e((string) ($labels['searching'] ?? 'Searching...'))
            . '" data-admin-log-updated-text="'
            . e((string) ($labels['updated'] ?? 'Updated.'))
            . '" data-admin-log-failed-text="'
            . e(
                (string) (
                    $labels['live_search_failed']
                    ?? 'Live search failed. Use Apply filters.'
                ),
            )
            . '" data-admin-log-shown-text="'
            . e((string) ($labels['shown_suffix'] ?? 'shown'))
            . '" data-admin-log-when-text="'
            . e((string) ($labels['when'] ?? 'When'))
            . '">';
    echo '<input type="hidden" name="page" value="admin_logs">';
    echo
        '<input type="hidden" name="log_page" value="'
            . $currentPage
            . '" data-admin-log-page-input>';
    echo
        '<fieldset class="admin-log-filter-group admin-log-filter-scope"><legend>'
            . e((string) ($labels['filter_scope'] ?? 'Log scope'))
            . '</legend><div class="admin-log-control-grid">';
    echo
        '<div class="ui-field admin-log-filter-control"><label class="ui-field__label" for="admin-log-category">'
            . e((string) ($labels['category'] ?? 'Category'))
            . '</label><select class="ui-field__control" id="admin-log-category" name="category" data-admin-log-live-filter><option value="">'
            . e((string) ($labels['all_categories'] ?? 'All categories'))
            . '</option>';
    foreach ($categoryOptions as $value => $label) {
        echo
            '<option value="'
                . e((string) $value)
                . '"'
                . ($category === (string) $value ? ' selected' : '')
                . '>'
                . e((string) $label)
                . '</option>';
    }
    echo '</select></div>';
    echo '<div class="ui-field admin-log-filter-control"><label class="ui-field__label" for="admin-log-time-range">'
        . e((string) ($labels['time_range'] ?? 'Time range'))
        . '</label><select class="ui-field__control" id="admin-log-time-range" name="time_range"'
        . ' aria-controls="admin-log-custom-range" data-admin-log-live-filter>';
    foreach ((array) ($viewModel['range_options'] ?? ['all' => 'All time']) as $value => $label) {
        echo '<option value="' . e((string) $value) . '"'
            . ($value === ($rangeInput['time_range'] ?? '') ? ' selected' : '')
            . '>' . e((string) $label) . '</option>';
    }
    echo '</select></div>';
    echo
        '<div class="ui-field admin-log-filter-control"><label class="ui-field__label" for="admin-log-time-order">'
            . e((string) ($labels['time_order'] ?? 'Time order'))
            . '</label><select class="ui-field__control" id="admin-log-time-order" name="time_sort" data-admin-log-live-filter><option value="desc"'
            . ($timeSort === 'desc' ? ' selected' : '')
            . '>'
            . e((string) ($labels['newest_first'] ?? 'Newest first'))
            . '</option><option value="asc"'
            . ($timeSort === 'asc' ? ' selected' : '')
            . '>'
            . e((string) ($labels['oldest_first'] ?? 'Oldest first'))
            . '</option></select></div>';
    echo
        '<div class="ui-field admin-log-filter-control"><label class="ui-field__label" for="admin-log-grouping">'
            . e((string) ($labels['grouping'] ?? 'Grouping'))
            . '</label><select class="ui-field__control" id="admin-log-grouping" name="grouped" data-admin-log-live-filter><option value="1"'
            . ($grouped ? ' selected' : '')
            . '>'
            . e((string) ($labels['group_similar'] ?? 'Group similar events'))
            . '</option><option value="0"'
            . (!$grouped ? ' selected' : '')
            . '>'
            . e((string) ($labels['show_individual'] ?? 'Show individual rows'))
            . '</option></select></div>';
    echo
        '<div class="ui-field admin-log-filter-control"><label class="ui-field__label" for="admin-log-page-size">'
            . e((string) ($labels['per_page'] ?? 'Rows per page'))
            . '</label><select class="ui-field__control" id="admin-log-page-size" name="per_page" data-admin-log-live-filter>';
    foreach ($pageSizeOptions as $option) {
        $optionValue = (int) $option;
        echo
            '<option value="'
                . $optionValue
                . '"'
                . ($pageSize === $optionValue ? ' selected' : '')
                . '>'
                . $optionValue
                . '</option>';
    }
    echo '</select></div>';
    echo '</div></fieldset>';
    echo
        '<details class="ui-disclosure admin-log-severity-disclosure"><summary class="ui-disclosure__summary"><span class="admin-log-severity-trigger-label">'
            . e((string) ($labels['severity'] ?? 'Severity'))
            . '<span class="ui-chip ui-chip--metadata admin-log-severity-count"'
            . ($selectedSeverities === [] ? ' hidden' : '')
            . '>'
            . e((string) count($selectedSeverities))
            . '</span></span></summary><div class="ui-disclosure__body ui-surface ui-surface--elevated"><p class="ui-feedback admin-log-severity-summary" data-ui-state="info" data-admin-log-severity-summary>'
            . e((string) ($viewModel['severity_summary'] ?? ''))
            . '</p><fieldset class="admin-log-severity-filter admin-log-filter-group" data-admin-log-severity-filter data-all-text="'
            . e(
                (string) (
                    $labels['severity_filter_all_summary']
                    ?? 'All severities are shown.'
                ),
            )
            . '" data-active-template="'
            . e(
                (string) (
                    $labels['severity_filter_active_summary']
                    ?? 'Active severities: {values}'
                ),
            )
            . '"><legend>'
            . e((string) ($labels['severity'] ?? 'Severity'))
            . '</legend>';
    echo '<input type="hidden" name="severity_filter_submitted" value="1">';
    echo
        '<p class="ui-feedback admin-log-filter-help" data-ui-state="info">'
            . e((string) ($labels['severity_filter_hint'] ?? ''))
            . '</p>';
    echo '<div class="admin-log-severity-options">';
    foreach ($severityOptions as $value => $label) {
        $valueString = (string) $value;
        echo
            '<label class="admin-log-severity-choice"><input type="checkbox" name="severities[]" value="'
                . e($valueString)
                . '"'
                . (
                    in_array($valueString, $selectedSeverities, true)
                        ? ' checked'
                        : ''
                )
                . ' data-admin-log-live-filter> <span>'
                . e((string) $label)
                . '</span></label>';
    }
    echo
        '</div><a class="ui-button ui-button--secondary" href="'
            . e((string) ($urls['reset_severity'] ?? ''))
            . '">'
            . e(
                (string) (
                    $labels['reset_severity_filter'] ?? 'Reset severity filter'
                ),
            )
            . '</a></fieldset></div></details>';
    echo
        '<div class="ui-field admin-log-filter-control admin-log-search-control"><label class="ui-field__label" for="admin-log-search">'
            . e((string) ($labels['search'] ?? 'Search'))
            . '</label><input class="ui-field__control" id="admin-log-search" name="q" value="'
            . e($query)
            . '" placeholder="'
            . e((string) ($labels['search_placeholder'] ?? ''))
            . '" autocomplete="off" data-admin-log-live-search></div>';
    echo
        '<div class="admin-log-filter-actions"><button type="submit" class="ui-button">'
            . e((string) ($labels['apply_filters'] ?? 'Apply filters'))
            . '</button></div>';
    echo '<a class="ui-button ui-button--quiet" href="'
        . e((string) ($urls['reset_severity'] ?? '')) . '">'
        . e((string) ($labels['reset_filters'] ?? 'Reset filters')) . '</a>';
    echo '<fieldset class="admin-log-custom-range" id="admin-log-custom-range"'
        . ($customRange ? '' : ' hidden disabled') . '><legend>'
        . e((string) ($viewModel['range_timezone'] ?? '')) . '</legend>';
    foreach ([
        'time_from_date' => 'date', 'time_from_clock' => 'time',
        'time_to_date' => 'date', 'time_to_clock' => 'time',
    ] as $name => $type) {
        echo '<div class="ui-field"><label class="ui-field__label" for="admin-log-' . e($name) . '">'
            . e((string) ($labels[$name] ?? $name))
            . '</label><input class="ui-field__control" id="admin-log-' . e($name)
            . '" type="' . $type . '" name="' . e($name)
            . '" value="' . e((string) ($rangeInput[$name] ?? '')) . '" data-admin-log-live-filter></div>';
    }
    echo '</fieldset></form></section>';

    echo
        '<section class="ui-surface" data-admin-log-results><div class="admin-log-results-header"><h2>'
            . e((string) ($labels['entries'] ?? 'Entries'))
            . ' <span class="muted" data-admin-log-count>('
            . e($countText)
            . ')</span></h2>';
    echo $paginationHtml;
    echo '</div>';
    echo
        '<div class="ui-surface ui-surface--subtle admin-log-export-toolbar" data-admin-log-export-toolbar data-export-url="'
            . e((string) ($urls['export_text'] ?? ''))
            . '" data-labels="'
            . e((string) json_encode($labels, JSON_UNESCAPED_UNICODE))
            . '">';
    echo
        '<div class="ui-field admin-log-export-scope"><label class="ui-field__label visually-hidden" for="admin-log-export-scope">'
            . e($labels['export_scope'])
            . '</label><select class="ui-field__control" id="admin-log-export-scope" name="export_scope" form="admin-log-bulk-form" data-admin-log-export-scope>';
    foreach ([
        ['selected', 'selected'],
        ['page', 'this_page'],
        ['filtered', 'all_filtered'],
    ] as [$value, $label]) {
        echo
            '<option value="'
                . $value
                . '">'
                . e($labels[$label])
                . '</option>';
    }
    echo
        '</select></div><span class="ui-feedback admin-log-selection-count" data-ui-state="info" data-admin-log-selection-count aria-live="polite"></span>';
    echo
        '<button type="button" class="ui-button ui-button--quiet ui-button--icon" data-admin-log-copy-selection hidden title="'
            . e($labels['copy_logs'])
            . '" aria-label="'
            . e($labels['copy_logs'])
            . '">'
            . view_render_admin_log_icon('copy')
            . '</button>';
    echo
        '<button type="submit" form="admin-log-bulk-form" formaction="'
            . e((string) ($urls['export_text'] ?? ''))
            . '" formtarget="_blank" class="ui-button ui-button--quiet ui-button--icon" data-admin-log-save-selection title="'
            . e($labels['save_logs'])
            . '" aria-label="'
            . e($labels['save_logs'])
            . '">'
            . view_render_admin_log_icon('save')
            . '</button>';
    echo
        '<button type="submit" name="complete_export" value="1" form="admin-log-bulk-form" formaction="'
            . e((string) ($urls['export_text'] ?? ''))
            . '" class="ui-button ui-button--secondary" data-admin-log-save-selection title="'
            . e((string) ($labels['complete_export'] ?? 'Queue complete TXT export'))
            . '">'
            . e((string) ($labels['complete_export'] ?? 'Queue complete TXT export'))
            . '</button>';
    echo '<button type="submit" name="complete_export" value="zip" form="admin-log-bulk-form" formaction="'
        . e((string) ($urls['export_text'] ?? ''))
        . '" class="ui-button ui-button--secondary" data-admin-log-save-selection>'
        . e((string) ($labels['filtered_zip'] ?? 'Queue ZIP for scope')) . '</button>';
    if (in_array('completed', array_column($exportJobs, 'status'), true)) {
        echo '<label class="admin-log-export-replacement"><input type="checkbox" '
            . 'name="replace_oldest_export" value="1" form="admin-log-bulk-form"> '
            . e((string) ($labels['job_replace'] ?? 'Replace my oldest completed export if full'))
            . '</label>';
    }
    echo
        '<button type="submit" name="diagnostic" value="selection" form="admin-log-bulk-form" formaction="'
            . e((string) ($urls['export_text'] ?? ''))
            . '" formtarget="_blank" class="ui-button ui-button--quiet ui-button--icon" data-admin-log-save-selection title="'
            . e((string) ($labels['save_diagnostic'] ?? 'Save diagnostic summary'))
            . '" aria-label="'
            . e((string) ($labels['save_diagnostic'] ?? 'Save diagnostic summary'))
            . '">'
            . view_render_admin_log_icon('save')
            . '</button>';
    echo
        '<span class="ui-feedback admin-log-export-state" data-ui-state="info" data-admin-log-export-state role="status"></span>';
    foreach ([
        'category' => $category,
        'q' => $query,
        'time_sort' => $timeSort,
        'grouped' => $grouped ? '1' : '0',
        'per_page' => (string) $pageSize,
        'log_page' => (string) ($viewModel['current_page'] ?? 1),
    ] + $rangeInput as $name => $value) {
        echo
            '<input type="hidden" name="'
                . $name
                . '" value="'
                . e($value)
                . '" form="admin-log-bulk-form" data-admin-log-export-filter>';
    }
    foreach ($selectedSeverities as $value) {
        echo
            '<input type="hidden" name="severities[]" value="'
                . e((string) $value)
                . '" form="admin-log-bulk-form" data-admin-log-export-filter>';
    }
    echo '</div>';
    if (!$hasLogs) {
        echo
            '<div data-admin-log-empty>'
                . view_render_admin_log_empty(
                    (string) (
                        $labels['no_entries_match']
                        ?? 'No log entries match the current filters.'
                    ),
                )
                . '</div>';
    }
    echo '<div class="admin-log-table-wrap">';
    echo
        '<table class="ui-table admin-log-table" role="table"><thead role="rowgroup"><tr role="row"><th class="ui-table__heading" scope="col" role="columnheader"><input type="checkbox" data-admin-log-select-page disabled aria-label="'
            . e($labels['select_page'])
            . '" title="'
            . e($labels['select_page'])
            . '"></th><th class="ui-table__heading" scope="col" role="columnheader"><a class="ui-button ui-button--quiet" href="'
            . e((string) ($urls['time_sort'] ?? ''))
            . '" data-admin-log-time-sort-link data-next-sort="'
            . e((string) ($viewModel['next_time_sort'] ?? 'asc'))
            . '">'
            . e((string) ($labels['when'] ?? 'When'))
            . ' '
            . e((string) ($viewModel['time_sort_symbol'] ?? '↓'))
            . '</a></th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['instances'] ?? 'Instances'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['severity'] ?? 'Severity'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['category'] ?? 'Category'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['event'] ?? 'Event'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['message'] ?? 'Message'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader">'
            . e((string) ($labels['by'] ?? 'By'))
            . '</th><th class="ui-table__heading" scope="col" role="columnheader"><span class="visually-hidden">'
            . e($labels['export_scope'])
            . '</span></th></tr></thead><tbody role="rowgroup" data-admin-log-tbody>';
    echo $rowsHtml;
    echo
        '</tbody></table></div><form id="admin-log-bulk-form" method="post" action="'
            . e((string) ($urls['update'] ?? ''))
            . '">'
            . $csrfHtml;
    echo
        '<input type="hidden" name="export_tokens_json" value="'
            . e((string) json_encode(
                $viewModel['export_tokens'] ?? new \stdClass(),
            ))
            . '">';
    echo
        '<div class="admin-log-bulk-row"><div class="ui-field"><label class="ui-field__label" for="admin-log-bulk-status">'
            . e((string) ($labels['bulk_set_selected'] ?? 'Bulk set selected'))
            . '</label><select class="ui-field__control" id="admin-log-bulk-status" name="status">';
    foreach ($statusOptions as $value => $label) {
        echo
            '<option value="'
                . e((string) $value)
                . '">'
                . e((string) $label)
                . '</option>';
    }
    echo
        '</select></div><button type="submit" class="ui-button" name="action" value="bulk" title="'
            . e((string) ($labels['bulk_grouping_hint'] ?? ''))
            . '">'
            . e((string) ($labels['apply_to_selected'] ?? 'Apply to selected'))
            . '</button></div></form></section>';
}

/**
 * Render a decorative local SVG icon for an accessible log control.
 * @param string $name Supported copy, save or details icon name.
 * @return string SVG markup hidden from assistive technology.
 */
function view_render_admin_log_icon(string $name): string
{
    $paths = [
        'copy' => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V4H4v12h4"/>',
        'save' => '<path d="M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5"/>',
        'details' => '<path d="m8 5-6 7 6 7m8-14 6 7-6 7M14 3l-4 18"/>',
    ];
    return (
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($paths[$name] ?? '')
            . '</svg>'
    );
}

/**
 * Render compact copy and native TXT-download controls for one row or group.
 * @param string $url Authenticated text export URL.
 * @param array<string,string> $labels Localized action labels.
 * @param bool $group Whether the URL exports an entire group instead of one event.
 * @return string Accessible icon controls; copy is enabled by the browser module.
 */
function view_render_admin_log_export_actions(
    string $url,
    array $labels,
    bool $group = false,
): string {
    $copy = $labels[$group ? 'copy_group' : 'copy'] ?? 'Copy log';
    $save = $labels[$group ? 'save_group' : 'save'] ?? 'Save log';
    return (
        '<div class="ui-table__actions admin-log-row-actions" role="group"><button type="button" class="ui-button ui-button--quiet ui-button--icon" data-admin-log-copy-url="'
            . e($url)
            . '"'
            . ($group ? ' data-admin-log-copy-group="1"' : '')
            . ' hidden title="'
            . e($copy)
            . '" aria-label="'
            . e($copy)
            . '">'
            . view_render_admin_log_icon('copy')
            . '</button>'
            . '<a class="ui-button ui-button--quiet ui-button--icon" href="'
            . e($url)
            . '" download target="_blank" rel="noopener" data-admin-log-save-url="'
            . e($url)
            . '" title="'
            . e($save)
            . '" aria-label="'
            . e($save)
            . '">'
            . view_render_admin_log_icon('save')
            . '</a></div>'
    );
}

/**
 * Render one bounded chunk of raw grouped Admin log instances.
 *
 * @param array<int, array<string, mixed>> $members Controller-prepared member presentation rows.
 * @param string $requestPrefix Localized request label.
 * @param array<string,string> $labels Localized selection and export labels.
 * @return string Rendered grouped member rows.
 */
function view_render_admin_log_group_member_rows(
    array $members,
    string $requestPrefix,
    array $labels = [],
): string {
    ob_start();
    foreach ($members as $member) {
        echo '<div class="admin-log-group-instance">';
        echo
            '<div class="admin-log-instance-heading"><input type="checkbox" name="log_ids[]" value="'
                . (int) ($member['id'] ?? 0)
                . '" form="admin-log-bulk-form" data-admin-log-export-choice aria-label="'
                . e(
                    ($labels['select_log'] ?? 'Select log')
                        . ' '
                        . (string) ($member['id'] ?? ''),
                )
                . '">';
        echo
            '<strong>#'
                . e((string) ($member['display_index'] ?? ''))
                . '</strong> ';
        echo e((string) ($member['created_at'] ?? ''));
        echo ' | ID ' . e((string) ($member['id'] ?? '0'));
        echo
            ' | ' . e((string) ($member['severity'] ?? $member['level'] ?? ''));
        if (!empty($member['username'])) {
            echo ' | ' . e((string) $member['username']);
        }
        if (!empty($member['request_id'])) {
            echo
                ' | '
                    . e($requestPrefix)
                    . ' '
                    . e((string) $member['request_id']);
        }
        if (!empty($member['route_name'])) {
            echo ' | ' . e((string) $member['route_name']);
        }
        echo
            view_render_admin_log_export_actions(
                (string) ($member['export_url'] ?? ''),
                $labels,
            ) . '</div>';
        $message = (string) ($member['message'] ?? '');
        $contextJson = (string) ($member['context_compact_json'] ?? '');
        if ($message !== '') {
            echo '<pre>' . e($message);
            if ($contextJson !== '') {
                echo "\n" . e($contextJson);
            }
            echo '</pre>';
        } elseif ($contextJson !== '') {
            echo '<pre>' . e($contextJson) . '</pre>';
        }
        echo '</div>';
    }
    return (string) ob_get_clean();
}

/**
 * Render Admin log table rows for full-page and live-search responses.
 *
 * @param list<array{id?:int|string,selection_value?:string,export_token?:string,group_count?:int|string,first_created_at?:string,latest_created_at?:string,created_at?:string,severity?:string,level?:string,category?:string,event_key?:string,single_export_url?:string,route_name?:string,request_id?:string,members_url?:string,subject_type?:string,subject_id?:int|string|null,message?:string,context_pretty_json?:string,username?:string|null,export_url?:string}> $logs Controller-prepared visible log row models and escaped-at-output text.
 * @param array<string, string> $labels Localized presentation labels.
 * @param string $query Active text query supplied by the controller; empty disables the context-match hint.
 * @return string Rendered table rows.
 */
function view_render_admin_log_table_rows(
    array $logs,
    array $labels,
    string $query = '',
): string {
    ob_start();
    foreach ($logs as $entry) {
        $groupCount = max(1, (int) ($entry['group_count'] ?? 1));
        $firstCreatedAt = (string) (
            $entry['first_created_at']
            ?? $entry['created_at']
            ?? ''
        );
        $latestCreatedAt = (string) (
            $entry['latest_created_at']
            ?? $entry['created_at']
            ?? ''
        );
        $createdAtLabel = (string) ($entry['created_at'] ?? '');
        $severity = (string) ($entry['severity'] ?? $entry['level'] ?? 'info');

        $severityState = match ($severity) {
            'warning' => 'caution',
            'error', 'critical' => 'danger',
            default => 'neutral',
        };
        echo '<tr class="ui-table__row" role="row" data-admin-log-row>';
        echo
            '<td class="ui-table__cell" role="cell"><input type="checkbox" name="log_ids[]" value="'
                . e((string) ($entry['selection_value'] ?? ''))
                . '" form="admin-log-bulk-form" data-export-token="'
                . e((string) ($entry['export_token'] ?? ''))
                . '" data-admin-log-export-choice aria-label="'
                . e(
                    ($labels['select_log'] ?? 'Select log')
                        . ' '
                        . (string) ($entry['id'] ?? ''),
                )
                . '"></td>';
        echo
            '<td class="ui-table__cell" role="cell" data-admin-log-created-at title="'
                . e($firstCreatedAt . ' – ' . $latestCreatedAt)
                . '">'
                . e($createdAtLabel)
                . '</td>';
        echo
            '<td class="ui-table__cell" role="cell"><span class="ui-chip ui-chip--metadata admin-log-instance-count" title="'
                . e((string) ($labels['group_count'] ?? 'Grouped entries'))
                . '">'
                . $groupCount
                . '</span></td>';
        echo
            '<td class="ui-table__cell" role="cell"><span class="ui-chip-badge" data-ui-state="'
                . $severityState
                . '">'
                . e($severity)
                . '</span></td>';
        echo '<td class="ui-table__cell" role="cell">' . e((string) ($entry['category'] ?? 'other')) . '</td>';
        echo
            '<td class="ui-table__cell" role="cell"><details class="ui-disclosure ui-disclosure--flat log-entry-details"><summary class="ui-disclosure__summary"><code>'
                . e((string) ($entry['event_key'] ?? ''))
                . '</code></summary>';
        echo
            '<div class="ui-disclosure__body admin-log-detail-body"><div class="log-detail-actions">'
                . view_render_admin_log_export_actions(
                    (string) ($entry['single_export_url'] ?? ''),
                    $labels,
                )
                . '</div>';
        echo '<dl class="log-detail-list">';
        echo
            '<dt>'
                . e((string) ($labels['log_id'] ?? 'Log ID'))
                . '</dt><dd>'
                . (int) ($entry['id'] ?? 0)
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['group_count'] ?? 'Grouped entries'))
                . '</dt><dd>'
                . e((string) $groupCount)
                . '</dd>';
        if ($groupCount > 1) {
            echo
                '<dt>'
                    . e((string) ($labels['first_seen'] ?? 'First seen'))
                    . '</dt><dd>'
                    . e($firstCreatedAt)
                    . '</dd>';
            echo
                '<dt>'
                    . e((string) ($labels['latest_seen'] ?? 'Latest seen'))
                    . '</dt><dd>'
                    . e($latestCreatedAt)
                    . '</dd>';
        }
        echo
            '<dt>'
                . e((string) ($labels['created_at'] ?? 'Created at'))
                . '</dt><dd>'
                . e($createdAtLabel)
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['level'] ?? 'Level'))
                . '</dt><dd>'
                . e((string) ($entry['level'] ?? ''))
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['severity'] ?? 'Severity'))
                . '</dt><dd>'
                . e($severity)
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['category'] ?? 'Category'))
                . '</dt><dd>'
                . e((string) ($entry['category'] ?? 'other'))
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['route'] ?? 'Route'))
                . '</dt><dd>'
                . e((string) ($entry['route_name'] ?? ''))
                . '</dd>';
        echo
            '<dt>'
                . e((string) ($labels['request_id'] ?? 'Request ID'))
                . '</dt><dd>'
                . e((string) ($entry['request_id'] ?? ''))
                . '</dd><dt>'
                . e((string) ($labels['message'] ?? 'Message'))
                . '</dt><dd class="admin-log-detail-message">'
                . e((string) ($entry['message'] ?? ''))
                . '</dd>';
        echo '</dl>';
        if ($groupCount > 1 && !empty($entry['members_url'])) {
            echo
                '<details class="ui-disclosure admin-log-group-members" data-admin-log-group-members data-admin-log-group-members-url="'
                    . e((string) $entry['members_url'])
                    . '" data-admin-log-group-total="'
                    . e((string) $groupCount)
                    . '">';
            echo
                '<summary class="ui-disclosure__summary">'
                    . e(
                        (string) (
                            $labels['all_instances'] ?? 'All grouped instances'
                        ),
                    )
                    . ' ('
                    . e((string) $groupCount)
                    . ')</summary>';
            echo
                '<div class="ui-disclosure__body"><div data-admin-log-group-members-list><p class="muted">'
                    . e((string) ($labels['instances_lazy_hint'] ?? ''))
                    . '</p></div>';
            echo
                '<div class="log-detail-actions"><button type="button" class="ui-button ui-button--secondary" data-admin-log-group-members-more hidden>'
                    . e(
                        (string) (
                            $labels['load_more_instances']
                            ?? 'Load more instances'
                        ),
                    )
                    . '</button><span class="ui-feedback" data-ui-state="info" data-admin-log-group-members-state aria-live="polite"></span></div>';
            echo '</div></details>';
        }
        echo '<code>' . e((string) ($entry['event_key'] ?? '')) . '</code>';
        if (!empty($entry['subject_type']) || !empty($entry['subject_id'])) {
            echo
                '<div class="muted">'
                    . e((string) ($entry['subject_type'] ?? ''))
                    . ' #'
                    . e((string) ($entry['subject_id'] ?? ''))
                    . '</div>';
        }
        echo '</div></details></td>';
        echo
            '<td class="ui-table__cell" role="cell"><div class="admin-log-message-line"><span class="admin-log-message">'
                . e((string) ($entry['message'] ?? ''))
                . '</span>';
        if (!empty($entry['context_pretty_json'])) {
            echo
                '<details class="ui-disclosure ui-disclosure--popover admin-log-context"><summary class="ui-disclosure__summary" title="'
                    . e((string) ($labels['details'] ?? 'Details'))
                    . '" aria-label="'
                    . e((string) ($labels['details'] ?? 'Details'))
                    . '">'
                    . view_render_admin_log_icon('details')
                    . '</summary><div class="ui-disclosure__body admin-log-detail-body"><pre>'
                    . e((string) $entry['context_pretty_json'])
                    . '</pre></div></details>';
        }
        echo '</div>';
        if (
            $query !== ''
            && stripos((string) ($entry['context_pretty_json'] ?? ''), $query)
                !== false
            && stripos((string) ($entry['event_key'] ?? ''), $query) === false
            && stripos((string) ($entry['message'] ?? ''), $query) === false
        ) {
            echo
                '<div class="muted" data-admin-log-context-match>'
                    . e($labels['context_match'] ?? 'Match in details')
                    . '</div>';
        }
        echo '</td>';
        echo '<td class="ui-table__cell" role="cell"><span class="admin-log-user" title="'
            . e((string) ($entry['username'] ?? ''))
            . '">' . e((string) ($entry['username'] ?? '')) . '</span></td>';
        echo
            '<td class="ui-table__cell" role="cell">'
                . view_render_admin_log_export_actions(
                    (string) ($entry['export_url'] ?? ''),
                    $labels,
                    $groupCount > 1,
                )
                . '</td>';
        echo '</tr>';
    }
    return (string) ob_get_clean();
}

/**
 * Render Admin log archive pagination from controller-prepared links.
 *
 * @param array<string, mixed> $viewModel Pagination labels and URLs.
 * @return string Rendered pagination markup.
 */
function view_render_admin_log_archive_pagination(array $viewModel): string
{
    if (empty($viewModel['visible'])) {
        return '';
    }

    ob_start();
    echo
        '<nav class="pagination admin-log-archive-pagination" aria-label="'
            . e((string) ($viewModel['aria_label'] ?? 'Archived log pages'))
            . '">';
    if (!empty($viewModel['previous_url'])) {
        echo
            '<a class="pagination-link" href="'
                . e((string) $viewModel['previous_url'])
                . '">'
                . e((string) ($viewModel['previous_label'] ?? 'Previous'))
                . '</a>';
    }
    echo
        '<span class="pagination-status">'
            . e((string) ($viewModel['status_label'] ?? ''))
            . '</span>';
    if (!empty($viewModel['next_url'])) {
        echo
            '<a class="pagination-link" href="'
                . e((string) $viewModel['next_url'])
                . '">'
                . e((string) ($viewModel['next_label'] ?? 'Next'))
                . '</a>';
    }
    echo '</nav>';
    return (string) ob_get_clean();
}

/**
 * Render filesystem-backed Admin log archive controls and archive files.
 *
 * @param array<string, mixed> $viewModel Controller-prepared archive presentation model.
 * @return void
 */
function view_render_admin_log_archive_panel(array $viewModel): void
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $metrics = (array) ($viewModel['metrics'] ?? []);
    $notice = (string) ($viewModel['notice'] ?? '');
    $inventoryLabel = (string) ($viewModel['inventory_label'] ?? '');
    $pollState = (string) ($viewModel['archive_poll'] ?? 'idle');

    if ($notice !== '') {
        echo '<div class="ui-feedback ui-feedback--notice" data-ui-state="info">' . e($notice) . '</div>';
    }

    echo '<div class="admin-log-archive-workspace" data-archive-workspace'
        . ' data-archive-refresh-url="' . e((string) ($viewModel['archive_refresh_url'] ?? '')) . '"'
        . ' data-archive-revision="' . e((string) ($viewModel['archive_revision'] ?? '')) . '"'
        . ' data-archive-poll="' . e($pollState) . '">';
    echo '<div class="admin-log-archive-controls"><dl class="admin-log-archive-overview">';
    foreach ([
        'storage' => ['storage', $labels['storage'] ?? 'Archive storage'],
        'days' => ['archive', $labels['days'] ?? 'Archived days'],
        'backlog' => ['logs', $labels['backlog'] ?? 'Logs to archive'],
        'maintenance' => ['clock', $labels['maintenance'] ?? 'Automatic maintenance'],
    ] as $key => [$icon, $label]) {
        $metricValue = array_key_exists($key, $metrics)
            ? $metrics[$key]
            : ($labels['unknown'] ?? 'Unknown');
        echo '<div class="admin-log-archive-metric-' . e($key) . '"><dt title="' . e((string) $label) . '">'
            . '<span class="admin-log-archive-mobile">' . view_admin_menu_icon($icon) . '</span>'
            . '<span class="admin-log-archive-control-label">' . e((string) $label) . '</span>'
            . '</dt><dd data-archive-metric="' . e($key) . '">'
            . e((string) ($metricValue ?? $labels['unknown'] ?? 'Unknown')) . '</dd></div>';
    }
    echo '</dl><p class="ui-feedback admin-log-maintenance-note" data-ui-state="info" data-archive-maintenance-note>'
        . e((string) ($viewModel['maintenance_note'] ?? '')) . '</p>';
    $policy = is_array($viewModel['policy'] ?? null) ? $viewModel['policy'] : [];
    view_render_admin_log_archive_policy($policy, false);
    echo '</div>';
    echo '<section class="ui-surface admin-log-archive-files">';
    echo
        '<div class="admin-log-archive-files-header"><div><h2 id="admin-log-archive-list-title">'
            . e((string) ($labels['files_title'] ?? 'Archived logs'))
            . '</h2><p class="ui-feedback admin-log-archive-inventory" data-ui-state="info" data-archive-inventory aria-busy="'
            . (!empty($viewModel['inventory_busy']) ? 'true' : 'false') . '">'
            . '<span data-archive-inventory-label aria-live="polite" aria-atomic="true">' . e($inventoryLabel) . '</span>'
            . '<span class="admin-log-archive-activity" data-archive-activity aria-hidden="true"></span>'
            . '</p></div>';
    $search = is_array($viewModel['search'] ?? null) ? $viewModel['search'] : [];
    echo '<div class="admin-log-archive-toolbar">';
    if ((string) ($search['action_url'] ?? '') !== '') {
        echo '<div class="admin-log-archive-desktop-search">';
        view_render_admin_log_archive_search($search, $labels, 'admin-log-archive-date');
        echo '</div>';
        $dateLabel = (string) ($labels['search_date'] ?? 'Archive date');
        echo '<details class="ui-disclosure admin-log-archive-search-disclosure admin-log-archive-mobile"'
            . ' data-admin-log-archive-details data-archive-date-filter><summary class="ui-disclosure__summary" title="' . e($dateLabel) . '">'
            . view_admin_menu_icon('calendar') . '<span class="visually-hidden">' . e($dateLabel) . '</span>';
        if ((string) ($search['value'] ?? '') !== '') {
            echo '<span>' . e((string) $search['value']) . '</span>';
        }
        echo '</summary>';
        view_render_admin_log_archive_search($search, $labels, 'admin-log-archive-date-mobile', true);
        echo '</details>';
    }
    echo '<div class="admin-log-archive-desktop-pagination" data-archive-pagination>'
        . (string) ($viewModel['pagination_html'] ?? '') . '</div>';
    echo '<div class="admin-log-archive-new-results-slot" data-archive-show-results-slot>'
        . '<button type="button" class="ui-button ui-button--secondary admin-log-archive-new-results" data-archive-show-results hidden>'
        . '<span class="admin-log-archive-mobile">' . view_admin_menu_icon('update') . '</span>'
        . e((string) ($labels['show_new_results'] ?? 'New archives are available'))
        . '</button></div></div>';
    echo '</div>';
    echo '<div data-archive-results>';
    echo view_render_admin_log_archive_results($viewModel);
    echo '</div>';
    echo '<div class="admin-log-archive-mobile admin-log-archive-mobile-pagination" data-archive-pagination>'
        . (string) ($viewModel['pagination_html'] ?? '') . '</div>';
    echo '</section>';
    view_render_admin_log_archive_policy_diagnostics($policy);

    echo '</div>';
}

/**
 * Render the same date filter in the desktop toolbar and mobile disclosure.
 *
 * @param array{action_url?:string,value?:string,clear_url?:string} $search Filter route, current date or prefix and reset URL.
 * @param array{search_date?:string,search_placeholder?:string,search?:string,clear_search?:string} $labels Localized form copy.
 * @param string $id Document-local field identity for this responsive form.
 * @param bool $mobile Whether the form is shown inside the mobile disclosure.
 * @return void Emits the server-backed GET form.
 */
function view_render_admin_log_archive_search(array $search, array $labels, string $id, bool $mobile = false): void
{
    $value = $search['value'] ?? '';
    $clearUrl = $search['clear_url'] ?? '';
    echo '<form method="get" action="' . e($search['action_url'] ?? '')
        . '" class="admin-log-archive-search'
        . ($mobile ? ' ui-surface ui-surface--elevated' : '')
        . '"><input type="hidden" name="page" value="admin_logs">'
        . '<input type="hidden" name="section" value="maintenance"><div class="ui-field"><label class="ui-field__label" for="'
        . e($id) . '">' . e($labels['search_date'] ?? 'Find date') . '</label><input class="ui-field__control" id="'
        . e($id) . '" type="text" name="archive_date" placeholder="'
        . e($labels['search_placeholder'] ?? 'YYYY, YYYY-MM or YYYY-MM-DD') . '" value="'
        . e($value) . '"></div><button type="submit" class="ui-button ui-button--secondary">'
        . e($labels['search'] ?? 'Find') . '</button>';
    if ($value !== '' && $clearUrl !== '') {
        echo '<a class="ui-button ui-button--quiet" href="' . e($clearUrl) . '">' . e($labels['clear_search'] ?? 'Clear') . '</a>';
    }
    echo '</form>';
}

/**
 * Render the replaceable archive list.
 *
 * @param array<string,mixed> $viewModel Controller-prepared archive presentation model.
 * @return string The archive result fragment without its owning wrapper.
 */
function view_render_admin_log_archive_results(array $viewModel): string
{
    $labels = (array) ($viewModel['labels'] ?? []);
    $items = (array) ($viewModel['items'] ?? []);
    $maintenanceUrl = (string) ($viewModel['maintenance_url'] ?? '');
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    ob_start();
    if ($items === []) {
        echo
            '<p class="ui-feedback" data-ui-state="info">'
                . e((string) ($viewModel['empty_message'] ?? 'Archive availability is being checked.'))
                . '</p>';
    } else {
        echo
            '<div class="admin-log-table-wrap"><table class="ui-table admin-log-archive-table" role="table" aria-labelledby="admin-log-archive-list-title"><thead role="rowgroup"><tr role="row">';
        echo '<th class="ui-table__heading" scope="col" role="columnheader">' . e((string) ($labels['date'] ?? 'Date')) . '</th>';
        echo '<th class="ui-table__heading" scope="col" role="columnheader">' . e((string) ($labels['records'] ?? 'Records')) . '</th>';
        echo '<th class="ui-table__heading" scope="col" role="columnheader">' . e((string) ($labels['zip_size'] ?? 'ZIP size')) . '</th>';
        echo '<th class="ui-table__heading" scope="col" role="columnheader">' . e((string) ($labels['created'] ?? 'Created')) . '</th>';
        echo '<th class="ui-table__heading" scope="col" role="columnheader">' . e((string) ($labels['actions'] ?? 'Actions')) . '</th>';
        echo '</tr></thead><tbody role="rowgroup">';
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $date = (string) ($item['date'] ?? '');
            $records = (string) ($item['manifest_value'] ?? '');
            $size = (string) ($item['size_label'] ?? '');
            $created = (string) ($item['created_at_label'] ?? '');
            $isSegmentOnly = !empty($item['segmented']) && empty($item['legacy']);
            $openLabel = (string) ($isSegmentOnly
                ? ($labels['open_first_part'] ?? 'Open first part')
                : ($labels['view_html'] ?? 'View HTML'));
            $downloadLabel = (string) ($isSegmentOnly
                ? ($labels['download_first_part'] ?? 'Download first part')
                : ($labels['download_zip'] ?? 'Download ZIP'));
            $moreLabel = (string) ($labels['more_actions'] ?? 'More actions');
            echo
                '<tr class="ui-table__row" role="row" id="archive-' . e($date) . '" data-archive-row data-archive-key="' . e($date) . '">'
                    . '<th class="ui-table__row-heading admin-log-archive-day" scope="row" role="rowheader">'
                    . '<strong class="admin-log-archive-desktop">' . e($date) . '</strong>'
                    . '<a class="admin-log-archive-mobile admin-log-archive-date-link" data-archive-focus-key="date-'
                    . e($date) . '" target="_blank" rel="noopener" href="' . e((string) ($item['html_url'] ?? ''))
                    . '" title="' . e($openLabel) . '" aria-label="' . e($openLabel . ': ' . $date)
                    . '" aria-describedby="archive-meta-' . e($date) . '"><strong>' . e($date) . '</strong>'
                    . '<span class="admin-log-archive-mobile-meta" id="archive-meta-' . e($date) . '"><span>'
                    . e((string) ($labels['records'] ?? 'Records')) . ' ' . e($records) . '</span>'
                    . '<span><span class="visually-hidden">' . e((string) ($labels['zip_size'] ?? 'ZIP size'))
                    . ' </span>' . e($size) . '</span>';
            if (!empty($item['segment_url'])) {
                echo '<span>' . e((string) ($item['segment_count_label'] ?? $labels['parts'] ?? 'Parts')) . '</span>';
            }
            echo '</span></a>';
            if (!empty($item['segmented'])) {
                echo view_render_admin_log_archive_day_segments($item, $labels);
            }
            echo '</th>';
            echo '<td class="ui-table__cell admin-log-archive-desktop" role="cell">' . e($records) . '</td>';
            echo '<td class="ui-table__cell admin-log-archive-desktop" role="cell">' . e($size) . '</td>';
            echo '<td class="ui-table__cell admin-log-archive-desktop" role="cell">' . e($created) . '</td>';
            echo '<td class="ui-table__cell" role="cell" data-label="' . e((string) ($labels['actions'] ?? 'Actions'))
                . '"><div class="ui-table__actions admin-log-archive-actions" role="group">';
            echo
                '<a class="ui-button ui-button--secondary admin-log-archive-desktop" data-archive-focus-key="open-'
                    . e($date) . '" target="_blank" rel="noopener" href="'
                    . e((string) ($item['html_url'] ?? ''))
                    . '">' . e($openLabel)
                    . '</a>';
            echo
                '<a class="ui-button ui-button--secondary admin-log-archive-download" data-archive-focus-key="download-'
                    . e($date) . '" href="'
                    . e((string) ($item['download_url'] ?? ''))
                    . '" title="' . e($downloadLabel) . '" aria-label="' . e($downloadLabel . ': ' . $date) . '">'
                    . '<span class="admin-log-archive-mobile">' . view_render_admin_log_icon('save') . '</span>'
                    . '<span class="admin-log-archive-control-label">' . e($downloadLabel) . '</span>'
                    . '</a>';
            echo '<details class="ui-disclosure admin-log-archive-more" data-admin-log-archive-details data-archive-key="'
                . e($date) . '"'
                . (!empty($item['details_open']) ? ' open' : '')
                . ' aria-label="' . e($moreLabel . ': ' . $date) . '"><summary class="ui-disclosure__summary" data-archive-focus-key="more-'
                . e($date) . '" title="' . e($moreLabel) . '">'
                . '<span class="admin-log-archive-mobile">' . view_admin_menu_icon('more') . '</span>'
                . '<span class="admin-log-archive-control-label">' . e($moreLabel) . '</span>'
                . '</summary><div class="ui-disclosure__body ui-surface ui-surface--elevated admin-log-archive-more-panel" data-archive-more-panel>';
            if (!empty($item['segment_url'])) {
                echo '<a class="admin-log-archive-mobile" href="' . e((string) $item['segment_url']) . '">'
                    . e((string) ($item['segment_count_label'] ?? $labels['parts'] ?? 'Parts')) . '</a>';
            }
            echo '<a target="_blank" rel="noopener" href="'
                . e((string) ($item['json_url'] ?? '')) . '">'
                . e((string) ($labels['view_json'] ?? 'View JSON')) . '</a>';
            echo '<span class="admin-log-archive-mobile muted">'
                . e((string) ($labels['created'] ?? 'Created')) . ' ' . e($created) . '</span>';
            if (!empty($item['legacy'])) {
                echo '<span class="admin-log-archive-filename">'
                    . e((string) ($item['file_name'] ?? '')) . '</span>';
                echo '<form method="post" action="' . e($maintenanceUrl)
                    . '" class="admin-log-archive-delete-form" data-admin-log-archive-delete-form>' . $csrfHtml
                    . '<input type="hidden" name="action" value="delete_archive">'
                    . '<input type="hidden" name="date" value="'
                    . e($date) . '">'
                    . '<label class="admin-log-archive-delete-confirm"><input type="checkbox" name="confirm_archive_delete" value="1" required><span>'
                    . e((string) ($item['delete_confirmation'] ?? $labels['confirm_delete'] ?? 'Permanently delete this archive'))
                    . '</span></label>'
                    . '<button type="submit" class="ui-button ui-button--danger">'
                    . e((string) ($labels['delete'] ?? 'Delete'))
                    . '</button></form>';
            }
            echo '</div></details>';
            echo '</div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    return (string) ob_get_clean();
}

/**
 * Render the bounded segments for one archived day.
 *
 * @param array<string,mixed> $item Prepared archive-day record and current part page.
 * @param array<string,mixed> $labels Localized archive actions and labels.
 * @return string Inline disclosure with authorized per-part links.
 */
function view_render_admin_log_archive_day_segments(array $item, array $labels): string
{
    $segments = is_array($item['segment_items'] ?? null)
        ? $item['segment_items']
        : [];
    if ($segments === []) {
        return '';
    }
    $date = (string) ($item['date'] ?? '');
    ob_start();
    echo '<details class="ui-disclosure admin-log-archive-segments" data-admin-log-archive-segments data-archive-key="'
        . e($date) . '"' . (!empty($item['segments_open']) ? ' open' : '')
        . '><summary class="ui-disclosure__summary">'
        . e((string) ($item['segment_count_label'] ?? $labels['parts'] ?? 'Parts'))
        . '</summary><div class="ui-disclosure__body"><ul>';
    foreach ($segments as $segment) {
        if (!is_array($segment)) {
            continue;
        }
        echo '<li><span>' . e((string) ($segment['label'] ?? '')) . '</span>';
        $metadata = array_values(array_filter([
            (string) ($segment['records_label'] ?? ''),
            (string) ($segment['size_label'] ?? ''),
        ], static fn(string $value): bool => $value !== ''));
        if ($metadata !== []) {
            echo '<span class="muted">' . e(implode(' · ', $metadata)) . '</span>';
        }
        echo '<span class="admin-log-archive-part-actions">';
        if ((string) ($segment['view_url'] ?? '') !== '') {
            echo '<a target="_blank" rel="noopener" href="'
                . e((string) $segment['view_url']) . '">'
                . e((string) ($labels['view_html'] ?? 'View HTML')) . '</a>';
        }
        if ((string) ($segment['json_url'] ?? '') !== '') {
            echo ' <a target="_blank" rel="noopener" href="'
                . e((string) $segment['json_url']) . '">'
                . e((string) ($labels['view_json'] ?? 'View JSON')) . '</a>';
        }
        if ((string) ($segment['download_url'] ?? '') !== '') {
            echo ' <a href="' . e((string) $segment['download_url']) . '">'
                . e((string) ($labels['download_zip'] ?? 'Download ZIP')) . '</a>';
        }
        echo '</span></li>';
    }
    $previousUrl = (string) ($item['segment_previous_url'] ?? '');
    $nextUrl = (string) ($item['segment_next_url'] ?? '');
    if ($previousUrl !== '' || $nextUrl !== '') {
        echo '</ul><nav aria-label="' . e((string) ($labels['parts'] ?? 'Parts')) . '">';
        if ($previousUrl !== '') {
            echo '<a href="' . e($previousUrl) . '">'
                . e((string) ($labels['previous'] ?? 'Previous')) . '</a> ';
        }
        if ($nextUrl !== '') {
            echo '<a href="' . e($nextUrl) . '">'
                . e((string) ($labels['next'] ?? 'Next')) . '</a>';
        }
        echo '</nav>';
    } else {
        echo '</ul>';
    }
    echo '</div></details>';
    return (string) ob_get_clean();
}
