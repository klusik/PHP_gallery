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
 * Render retention controls and bounded archive-maintenance status.
 *
 * @param array<string,mixed> $viewModel Prepared policy, status, labels and URLs.
 * @return void Emits the policy/status section.
 */
function view_render_admin_log_archive_policy(array $viewModel): void
{
    $settings = is_array($viewModel['settings'] ?? null)
        ? $viewModel['settings']
        : [];
    $status = is_array($viewModel['status'] ?? null)
        ? $viewModel['status']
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
    $parts = is_array($viewModel['plan_parts'] ?? null)
        ? $viewModel['plan_parts']
        : [];
    $actionUrl = (string) ($viewModel['action_url'] ?? '');
    $csrfHtml = (string) ($viewModel['csrf_html'] ?? '');
    $mode = (string) ($settings['processing_mode'] ?? 'archive');
    $cleanupEnabled = !empty($settings['archive_cleanup_enabled']);

    echo '<section class="panel admin-log-archive-policy" aria-labelledby="admin-log-archive-policy-title">';
    echo '<h2 id="admin-log-archive-policy-title">'
        . e((string) ($labels['title'] ?? 'Maintenance & archives'))
        . '</h2>';
    if (!empty($viewModel['notice'])) {
        echo '<p class="muted">' . e((string) $viewModel['notice']) . '</p>';
    }
    echo '<details class="admin-log-archive-policy-help"><summary aria-label="'
        . e((string) ($labels['policy_help'] ?? 'Policy help'))
        . '">?</summary><p class="muted">'
        . e((string) ($labels['policy_help_text'] ?? 'Live log retention, old-log processing, and completed archive retention are separate policies. Direct deletion is irreversible and only applies after explicit selection and confirmation.'))
        . '</p></details>';

    echo '<form method="post" action="' . e($actionUrl) . '" class="admin-log-archive-policy-form">'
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
    echo '<label class="admin-log-archive-delete-confirm"><input type="checkbox" name="confirm_direct_delete" value="1"><span>'
        . e((string) ($labels['delete_confirmation'] ?? 'I understand that this confirmation is required only when selecting Delete without archiving.'))
        . '</span></label>';
    echo '<button type="submit" class="secondary">'
        . e((string) ($labels['save_policy'] ?? 'Save retention policy'))
        . '</button></form>';
    echo '<form method="post" action="' . e($actionUrl) . '" class="admin-log-archive-policy-run-form">'
        . $csrfHtml
        . '<input type="hidden" name="archive_action" value="run_now">'
        . '<button type="submit" class="secondary">'
        . e((string) ($labels['run_cleanup'] ?? 'Run safe cleanup now'))
        . '</button></form>';

    echo '<dl class="admin-log-archive-policy-status">';
    view_render_admin_log_archive_policy_metric($labels, 'completed_zip_count', $status['completed_zip_count'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'completed_zip_bytes', $status['completed_zip_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'inventory_state', $status['inventory_state'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'active_work_bytes', $status['active_work_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'orphan_work_bytes', $status['orphan_work_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'unknown_bytes', $status['unknown_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'eligible_bytes', $status['eligible_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'confirmed_removed_files', $status['confirmed_removed_files'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'confirmed_removed_bytes', $status['confirmed_removed_bytes'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'last_cleanup_at', $status['last_cleanup_at'] ?? null);
    view_render_admin_log_archive_policy_metric($labels, 'next_check_at', $status['next_check_at'] ?? null);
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
        if (array_key_exists('confirmed_rows', $progress) || array_key_exists('total_rows', $progress)) {
            echo ' <span>'
                . e((string) ($progress['confirmed_rows'] ?? '0'))
                . ' / '
                . e((string) ($progress['total_rows'] ?? '?'))
                . ' '
                . e((string) ($labels['rows'] ?? 'rows'))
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
    echo '</section>';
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
