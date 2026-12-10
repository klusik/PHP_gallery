<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_log_archive_policy.php
 * Module Type: View
 *
 * Purpose:
 *   Render Admin log retention choices and archive cleanup observability.
 *
 * Responsibilities:
 *   - Present controller-prepared retention settings and status
 *   - Show safe, authorized segment links for resumable archive days
 *   - Keep all policy and filesystem decisions outside the view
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
 *   - Do not read request globals or inspect the filesystem here.
 *   - The controller prepares labels, action URLs, CSRF fields and values.
 *
 * Last Updated:
 *   2026-12-09
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;

/**
 * Render a compact policy summary/editor and optional bounded diagnostics.
 *
 * @param array<string,mixed> $viewModel Prepared policy, status, labels and URLs.
 * @param bool $includeDiagnostics Whether to include technical diagnostics in this section.
 * @return void Emits the policy controls and, when requested, diagnostics.
 */
function view_render_admin_log_archive_policy(
    array $viewModel,
    bool $includeDiagnostics = true,
): void
{
    $settings = is_array($viewModel['settings'] ?? null)
        ? $viewModel['settings']
        : [];
    $labels = is_array($viewModel['labels'] ?? null)
        ? $viewModel['labels']
        : [];
    $liveOptions = is_array($viewModel['live_retention_options'] ?? null)
        ? $viewModel['live_retention_options']
        : [];
    $archiveOptions = is_array($viewModel['archive_retention_options'] ?? null)
        ? $viewModel['archive_retention_options']
        : [];
    $actionUrl = (string) ($viewModel['action_url'] ?? '');
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    $mode = (string) ($settings['processing_mode'] ?? 'archive');
    $cleanupEnabled = !empty($settings['archive_cleanup_enabled']);

    echo '<section class="admin-log-archive-policy" aria-label="'
        . e((string) ($labels['retention_title'] ?? 'Retention policy')) . '">';
    if (!empty($viewModel['notice'])) {
        echo '<p class="muted">' . e((string) $viewModel['notice']) . '</p>';
    }
    $liveLabel = view_admin_log_policy_option_label(
        $liveOptions,
        (string) ($settings['live_retention_days'] ?? '30'),
    );
    $archiveLabel = view_admin_log_policy_option_label(
        $archiveOptions,
        (string) ($settings['archive_retention_days'] ?? '30'),
    );
    $summary = is_array($viewModel['summary'] ?? null)
        ? $viewModel['summary']
        : [];
    $liveLabel = (string) ($summary['live_retention'] ?? $liveLabel);
    $archiveLabel = (string) ($summary['archive_retention'] ?? $archiveLabel);
    $processingLabel = (string) ($summary['processing_mode']
        ?? $labels[$mode === 'delete' ? 'mode_delete' : 'mode_archive']
        ?? 'Archive to ZIP');
    $cleanupLabel = (string) ($summary['cleanup_enabled']
        ?? $labels[$cleanupEnabled ? 'enabled' : 'disabled']
        ?? ($cleanupEnabled ? 'Enabled' : 'Disabled'));
    $editLabel = (string) ($labels['edit_policy'] ?? 'Retention policy');
    echo '<details class="admin-log-archive-policy-editor" data-admin-log-policy-editor'
        . (!empty($viewModel['editing']) ? ' open' : '') . '><summary title="' . e($editLabel) . '">'
        . '<span class="admin-log-archive-edit-policy">'
        . '<span class="admin-log-archive-mobile">' . view_admin_menu_icon('settings') . '</span>'
        . '<span class="admin-log-archive-control-label">' . e($editLabel) . '</span>'
        . '</span><span class="admin-log-policy-current">'
        . e((string) ($labels['live_retention'] ?? 'Keep live logs')) . ': ' . e($liveLabel)
        . ' · ' . e((string) ($labels['processing_mode'] ?? 'Process expired logs'))
        . ': ' . e($processingLabel)
        . ' · ' . e((string) ($labels['archive_retention'] ?? 'Keep completed archives')) . ': ' . e($archiveLabel)
        . ' · ' . e((string) ($labels['cleanup_enabled'] ?? 'Automatic archive cleanup'))
        . ': ' . e($cleanupLabel)
        . '</span></summary>';
    echo '<form method="post" action="' . e($actionUrl) . '" class="admin-log-archive-policy-form" data-saved-mode="'
        . e($mode) . '">'
        . $csrfHtml
        . '<input type="hidden" name="archive_action" value="save_retention">';
    echo '<div class="admin-log-archive-policy-settings">';
    view_render_admin_log_archive_policy_select(
        'retention_days',
        (string) ($labels['live_retention'] ?? 'Keep live logs'),
        $liveOptions,
        (string) ($settings['live_retention_days'] ?? '30'),
    );
    echo '<label><span>'
        . e((string) ($labels['processing_mode'] ?? 'Older live logs'))
        . '</span><select name="processing_mode" data-admin-log-processing-mode>';
    foreach ([
        'archive' => (string) ($labels['mode_archive'] ?? 'Archive to ZIP'),
        'delete' => (string) ($labels['mode_delete'] ?? 'Delete without archiving'),
    ] as $value => $label) {
        echo '<option value="' . e($value) . '"'
            . ($mode === $value ? ' selected' : '') . '>'
            . e($label) . '</option>';
    }
    echo '</select></label>';
    echo '<label class="admin-log-archive-policy-switch"><input class="ui-switch" type="checkbox" role="switch" name="archive_cleanup_enabled" value="1"'
        . ($cleanupEnabled ? ' checked' : '') . '><span>'
        . e((string) ($labels['cleanup_enabled'] ?? 'Automatic archive cleanup'))
        . '</span></label>';
    view_render_admin_log_archive_policy_select(
        'archive_retention_days',
        (string) ($labels['archive_retention'] ?? 'Keep completed archives'),
        $archiveOptions,
        (string) ($settings['archive_retention_days'] ?? '30'),
    );
    echo '</div>';
    if ($mode !== 'delete') {
        echo '<label class="admin-log-archive-delete-confirm"><input type="checkbox" name="confirm_direct_delete" value="1"><span>'
            . e((string) ($labels['delete_confirmation'] ?? 'I understand this irreversible choice deletes expired live logs without an archive.'))
            . '</span></label>';
    }
    echo '<button type="submit" class="secondary">'
        . e((string) ($labels['save_policy'] ?? 'Save retention policy'))
        . '</button></form></details>';
    if ($includeDiagnostics) {
        view_render_admin_log_archive_policy_diagnostics($viewModel);
    }
    echo '</section>';
}

/**
 * Render technical maintenance state below the archive workspace.
 *
 * @param array<string,mixed> $viewModel Prepared maintenance diagnostics and labels.
 * @return void Emits a collapsed diagnostics disclosure.
 */
function view_render_admin_log_archive_policy_diagnostics(array $viewModel): void
{
    $status = is_array($viewModel['status'] ?? null) ? $viewModel['status'] : [];
    $labels = is_array($viewModel['labels'] ?? null) ? $viewModel['labels'] : [];
    $parts = is_array($viewModel['plan_parts'] ?? null) ? $viewModel['plan_parts'] : [];
    $actionUrl = (string) ($viewModel['action_url'] ?? '');
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    echo '<section class="panel admin-log-archive-diagnostics-panel">'
        . '<details class="admin-log-archive-diagnostics"><summary>'
        . e((string) ($labels['diagnostics'] ?? 'Advanced maintenance diagnostics'))
        . '</summary><dl class="admin-log-archive-policy-status">';
    view_render_admin_log_archive_policy_metric($labels, 'inventory_state', $status['inventory_state'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'completed_zip_count', $status['completed_zip_count'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'active_work_bytes', $status['active_work_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'orphan_work_bytes', $status['orphan_work_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'unknown_bytes', $status['unknown_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'eligible_bytes', $status['eligible_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'confirmed_removed_files', $status['confirmed_removed_files'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'confirmed_removed_bytes', $status['confirmed_removed_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'expired_archives_removed', $status['expired_archives_removed'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'expired_archive_bytes_removed', $status['expired_archive_bytes_removed'] ?? null);
    echo '</dl><form method="post" action="' . e($actionUrl)
        . '" class="admin-log-archive-policy-run-form">' . $csrfHtml
        . '<input type="hidden" name="archive_action" value="run_now">'
        . '<button type="submit" class="secondary">'
        . e((string) ($labels['run_cleanup'] ?? 'Run safe cleanup now'))
        . '</button><span class="admin-log-archive-run-effect">'
        . e((string) ($viewModel['run_effect'] ?? ''))
        . '</span></form><dl class="admin-log-archive-policy-status">';
    view_render_admin_log_archive_policy_metric($labels, 'last_cleanup_at', $status['last_cleanup_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'next_check_at', $status['next_check_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'cleanup_phase', $status['cleanup_phase'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'cleanup_last_attempt_at', $status['cleanup_last_attempt_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'cleanup_last_progress_at', $status['cleanup_last_progress_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'cleanup_retry_reason', $status['cleanup_retry_reason'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'cleanup_next_scan_at', $status['cleanup_next_scan_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_state', $status['archive_state'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_last_attempt_at', $status['archive_last_attempt_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_last_success_at', $status['archive_last_success_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_last_progress_at', $status['archive_last_progress_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_last_published_at', $status['archive_last_published_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_published_date', $status['archive_published_date'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_published_rows', $status['archive_published_rows'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'catch_up_published_archives', $status['catch_up_published_archives'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'catch_up_published_rows', $status['catch_up_published_rows'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_next_run_at', $status['archive_next_run_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'archive_retry_reason', $status['archive_retry_reason'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'backlog_rows', $status['backlog_rows'] ?? null);
    echo '</dl>';

    $progress = is_array($status['job_progress'] ?? null)
        ? $status['job_progress']
        : [];
    $phase = (string) ($status['phase'] ?? $progress['phase'] ?? '');
    if ($phase !== '' || $progress !== []) {
        echo '<p class="admin-log-archive-policy-progress"><strong>'
            . e((string) ($labels['current_job'] ?? 'Current archive job'))
            . ':</strong> ' . e($phase !== '' ? $phase : (string) ($labels['idle'] ?? 'Idle'));
        if (array_key_exists('confirmed_rows', $progress)
            || array_key_exists('total_rows', $progress)) {
            echo ' <span>· '
                . e((string) ($labels['prepared_prefix'] ?? 'Prepared'))
                . ': ' . e((string) ($progress['confirmed_rows'] ?? '0'))
                . ' / ' . e((string) ($progress['total_rows'] ?? '?'))
                . ' ' . e((string) ($labels['rows'] ?? 'rows'))
                . '</span>';
        }
        if (array_key_exists('verified_rows', $progress)) {
            echo ' <span>· '
                . e((string) ($labels['verified_prefix'] ?? 'Verified'))
                . ': ' . e((string) max(0, (int) $progress['verified_rows']))
                . ' / ' . e((string) ($progress['total_rows'] ?? '?'))
                . ' ' . e((string) ($labels['rows'] ?? 'rows'))
                . '</span>';
        }
        $reconciledRows = $progress['reconciled_rows']
            ?? $status['reconciled_rows']
            ?? null;
        if ($reconciledRows !== null) {
            echo ' <span>· '
                . e((string) ($labels['reconciled_prefix'] ?? 'Confirmed processed prefix'))
                . ': ' . e((string) max(0, (int) $reconciledRows))
                . ' ' . e((string) ($labels['rows'] ?? 'rows'))
                . '</span>';
        }
        echo '</p>';
    }
    $blockedReason = (string) ($status['blocked_reason'] ?? '');
    if ($blockedReason !== '') {
        echo '<p class="notice admin-log-archive-policy-blocked">'
            . e((string) ($labels['blocked_reason'] ?? 'Safely deferred'))
            . ': ' . e($blockedReason) . '</p>';
    }

    if ($parts !== []) {
        echo '<div class="admin-log-archive-plan-parts"><h3>'
            . e((string) ($labels['plan_parts'] ?? 'Archive segments'))
            . '</h3><ul>';
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            echo '<li>' . e((string) ($part['label'] ?? '')) . ' ';
            if ((string) ($part['view_url'] ?? '') !== '') {
                echo '<a href="' . e((string) $part['view_url']) . '">'
                    . e((string) ($labels['view_part'] ?? 'View'))
                    . '</a>';
            }
            if ((string) ($part['download_url'] ?? '') !== '') {
                echo ' <a href="' . e((string) $part['download_url']) . '">'
                    . e((string) ($labels['download_part'] ?? 'Download'))
                    . '</a>';
            }
            if ((string) ($part['browse_url'] ?? '') !== '') {
                echo ' <a href="' . e((string) $part['browse_url']) . '">'
                    . e((string) ($labels['browse_segments'] ?? 'Browse segments'))
                    . ' (' . max(0, (int) ($part['part_count'] ?? 0)) . ')</a>';
            }
            echo '</li>';
        }
        echo '</ul></div>';
    }
    echo '</details></section>';
}

/**
 * Resolve a prepared option label for a compact policy summary.
 *
 * @param array<int,mixed> $options Prepared value and label records.
 * @param string $selectedValue Current stored value.
 * @return string The matching label, or the selected value when unavailable.
 */
function view_admin_log_policy_option_label(array $options, string $selectedValue): string
{
    foreach ($options as $option) {
        if (is_array($option) && (string) ($option['value'] ?? '') === $selectedValue) {
            return (string) ($option['label'] ?? $selectedValue);
        }
    }
    return $selectedValue;
}

/**
 * Render a bounded number-input page for one segmented archive date.
 *
 * @param array<string,mixed> $viewModel Prepared date, part count and same-origin action URLs.
 * @return void Emits a standalone authenticated segment selector page.
 */
function view_render_admin_log_archive_segment_picker(array $viewModel): void
{
    $labels = is_array($viewModel['labels'] ?? null)
        ? $viewModel['labels']
        : [];
    $date = (string) ($viewModel['date'] ?? '');
    $count = max(1, (int) ($viewModel['segment_count'] ?? 1));
    $kind = (string) ($viewModel['kind'] ?? 'html') === 'json' ? 'json' : 'html';
    foreach ([
        'title' => 'Segmented Admin log archive',
        'date_label' => 'Archive date',
        'kind_label' => 'Format',
        'part_label' => 'Part number',
        'view_part' => 'View part',
        'download_part' => 'Download part',
        'html' => 'HTML report',
        'json' => 'JSON data',
    ] as $key => $fallback) {
        $labels[$key] = (string) ($labels[$key] ?? $fallback);
    }

    echo '<section class="panel admin-log-archive-segment-picker"><h1>'
        . e($labels['title']) . '</h1><p>' . e($labels['date_label'])
        . ': <strong>' . e($date) . '</strong>; '
        . e((string) ($labels['part_count'] ?? 'Parts')) . ': ' . $count
        . '</p><div class="admin-log-archive-segment-forms">';
    foreach ([
        'view' => (string) ($viewModel['view_action'] ?? ''),
        'download' => (string) ($viewModel['download_action'] ?? ''),
    ] as $action => $url) {
        if ($url === '') {
            continue;
        }
        echo '<form method="get" action="' . e($url) . '">'
            . '<input type="hidden" name="date" value="' . e($date) . '">';
        if ($action === 'view') {
            echo '<label>' . e($labels['kind_label']) . '<select name="kind">'
                . '<option value="html"' . ($kind === 'html' ? ' selected' : '') . '>' . e($labels['html']) . '</option>'
                . '<option value="json"' . ($kind === 'json' ? ' selected' : '') . '>' . e($labels['json']) . '</option>'
                . '</select></label>';
        }
        echo '<label class="admin-log-archive-segment-number">' . e($labels['part_label'])
            . '<input type="number" name="part" min="1" max="' . $count
            . '" value="1" required></label>'
            . '<button type="submit" class="secondary">'
            . e($action === 'view' ? $labels['view_part'] : $labels['download_part'])
            . '</button></form>';
    }
    echo '</div></section>';
}

/**
 * Render a policy select using controller-prepared option records.
 *
 * @param string $name Input name.
 * @param string $label Localized field label.
 * @param array<int,mixed> $options Prepared records with value and label.
 * @param string $selectedValue Current value.
 * @return void Emits one labeled select.
 */
function view_render_admin_log_archive_policy_select(
    string $name,
    string $label,
    array $options,
    string $selectedValue,
): void {
    echo '<label><span>' . e($label) . '</span><select name="' . e($name) . '">';
    foreach ($options as $option) {
        if (!is_array($option)) {
            continue;
        }
        $value = (string) ($option['value'] ?? '');
        echo '<option value="' . e($value) . '"'
            . ($selectedValue === $value ? ' selected' : '') . '>'
            . e((string) ($option['label'] ?? $value)) . '</option>';
    }
    echo '</select></label>';
}

/**
 * Render a prepared archive status metric, preserving unknown as unknown.
 *
 * @param array<string,string> $labels Localized labels keyed by metric name.
 * @param string $key Metric key.
 * @param string|int|float|null $value Prepared scalar metric value or null when unavailable.
 * @return void Emits a definition-list item.
 */
function view_render_admin_log_archive_policy_metric(
    array $labels,
    string $key,
    string|int|float|null $value,
): void {
    $label = (string) ($labels[$key] ?? $key);
    $unknown = (string) ($labels['unknown'] ?? 'Unknown');
    $display = $value === null ? $unknown : (string) $value;
    echo '<div><dt>' . e($label) . '</dt><dd>' . e($display) . '</dd></div>';
}
