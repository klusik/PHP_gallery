<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/admin_configuration_audit.php
 * Module Type: View Module
 * Purpose: Render the compact, accessible Configuration Audit summary and detail rows.
 * Responsibilities: Present prepared audit values and native controls without discovering policy.
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Core\url_for;
use function Gallery\Services\t;

/**
 * Render the passive dashboard summary with an initially closed lazy disclosure.
 * @param array<string,mixed> $audit Prepared audit snapshot.
 * @return void Emits the overview summary and explicit export destination.
 */
function view_render_admin_configuration_audit_summary(array $audit): void
{
    $counts = (array) ($audit['counts'] ?? []);
    $freshness = (string) ($audit['freshness'] ?? 'unavailable');
    $issues = (int) ($counts['issues'] ?? 0);
    $recommendations = (int) ($counts['recommendations'] ?? 0);
    $summaryValues = [
        'total' => (int) ($counts['total'] ?? 0),
        'non_default' => (int) ($counts['non_default'] ?? 0),
        'active' => (int) ($counts['active'] ?? 0),
        'acknowledged' => (int) ($counts['acknowledged'] ?? 0),
        'issues' => $issues,
        'recommendations' => $recommendations,
        'critical' => (int) ($counts['critical'] ?? 0),
    ];
    $lastSuccessAt = isset($audit['last_success_at'])
        ? (int) $audit['last_success_at'] : null;
    $lastSuccessText = $lastSuccessAt !== null
        ? t('admin.configuration_audit.last_success', 'Last evaluation: {value}', [
            'value' => gmdate('Y-m-d H:i \U\T\C', $lastSuccessAt),
        ])
        : t('admin.configuration_audit.last_success.' . ($freshness === 'never' ? 'never' : 'unavailable'), 'Last evaluation unavailable.');
    $readOnly = !empty($audit['read_only']);
    echo '<section class="admin-configuration-audit" data-configuration-audit data-read-only="' . ($readOnly ? '1' : '0') . '" data-detail-url="'
        . e(url_for('admin_configuration_audit')) . '" data-export-url="'
        . e(url_for('admin_configuration_audit_export')) . '" data-csrf="'
        . e((string) ($audit['csrf'] ?? '')) . '" data-confirm-restore="' . e(t('admin.configuration_audit.confirm_restore', 'Restore this setting to its default?')) . '" data-confirm-restore-thumbnail="' . e(t('admin.configuration_audit.confirm_restore_thumbnail', 'Restore the default public thumbnail layout and refresh its content revision?')) . '" data-confirm-ignore="' . e(t('admin.configuration_audit.confirm_ignore', 'Ignore this finding permanently?')) . '" data-confirm-recall-all="' . e(t('admin.configuration_audit.confirm_recall_all', 'Recall all acknowledged findings?')) . '" data-request-failed="' . e(t('admin.configuration_audit.request_failed', 'The request could not be completed. Try again.')) . '" data-working="' . e(t('admin.configuration_audit.working', 'Updating configuration audit…')) . '" data-saved="' . e(t('admin.configuration_audit.saved', 'Configuration audit updated.')) . '" data-retry-label="' . e(t('admin.dashboard.retry', 'Try again')) . '" data-stale="' . e(t('admin.configuration_audit.stale', 'Configuration changed. Reload the audit details and try again.')) . '" data-count-template="' . e(t('admin.configuration_audit.summary', '{total} total · {non_default} changed · {active} active · {acknowledged} acknowledged · {issues} issues · {recommendations} recommendations · {critical} critical')) . '" data-outcome-invalid="' . e(t('admin.configuration_audit.outcome.invalid', 'The requested change is not available.')) . '" data-outcome-unavailable="' . e(t('admin.configuration_audit.outcome.unavailable', 'The audit is temporarily unavailable.')) . '" data-freshness-fresh="' . e(t('admin.configuration_audit.freshness.fresh', 'Current')) . '" data-freshness-stale="' . e(t('admin.configuration_audit.freshness.stale', 'Out of date')) . '" data-freshness-failed="' . e(t('admin.configuration_audit.freshness.failed', 'Evaluation failed')) . '" data-freshness-never="' . e(t('admin.configuration_audit.freshness.never', 'Not evaluated yet')) . '" data-freshness-unavailable="' . e(t('admin.configuration_audit.freshness.unavailable', 'Unavailable')) . '" data-last-success-template="' . e(t('admin.configuration_audit.last_success', 'Last evaluation: {value}')) . '" data-last-success-never="' . e(t('admin.configuration_audit.last_success.never', 'Not evaluated yet')) . '" data-last-success-unavailable="' . e(t('admin.configuration_audit.last_success.unavailable', 'Evaluation time unavailable')) . '"><details class="admin-configuration-audit-disclosure" data-configuration-audit-disclosure><summary class="admin-configuration-audit-summary">'
        . '<strong>' . e(t('admin.configuration_audit.title', 'Configuration audit')) . '</strong> '
        . '<span class="admin-configuration-audit-counts" data-audit-counts aria-live="polite">'
        . e(t('admin.configuration_audit.summary', '{total} total · {non_default} changed · {active} active · {acknowledged} acknowledged · {issues} issues · {recommendations} recommendations · {critical} critical', $summaryValues))
        . '</span> <span class="admin-configuration-audit-freshness" data-audit-freshness>'
        . e(t('admin.configuration_audit.freshness.' . $freshness, ucfirst($freshness)))
        . '</span> <time class="admin-configuration-audit-last-success" data-audit-last-success data-last-success-at="' . ($lastSuccessAt !== null ? $lastSuccessAt : '') . '"' . ($lastSuccessAt !== null ? ' datetime="' . e(gmdate(DATE_ATOM, $lastSuccessAt)) . '"' : ' hidden') . '>'
        . e($lastSuccessText) . '</time></summary><div class="admin-configuration-audit-body"><span class="ui-feedback admin-configuration-audit-feedback" data-ui-state="info" data-audit-status role="status"></span><div data-audit-detail><p class="muted" role="status">'
        . e(t('admin.configuration_audit.loading', 'Loading audit details…'))
        . '</p></div></div></details></section>';
}

/**
 * Render the lazy-loaded findings table from a complete service response.
 * @param array<string,mixed> $audit Detail audit response.
 * @param bool $readOnly Whether actions are withheld for delegated support access.
 * @return void Emits safe escaped table rows and scoped actions.
 */
function view_render_admin_configuration_audit_detail(array $audit, bool $readOnly = false): void
{
    $findings = is_array($audit['findings'] ?? null) ? $audit['findings'] : [];
    if ($findings === []) {
        $freshness = (string) ($audit['freshness'] ?? 'unavailable');
        $emptyKey = in_array($freshness, ['fresh', 'stale'], true)
            ? 'empty.fresh' : 'empty.' . (in_array($freshness, ['never', 'failed'], true) ? $freshness : 'unavailable');
        echo '<p class="muted" role="status">'
            . e(t('admin.configuration_audit.' . $emptyKey, 'Audit snapshot is unavailable; this does not confirm that settings are problem-free.'))
            . '</p>';
        return;
    }
    $groups = [];
    foreach ($findings as $finding) {
        if (is_array($finding)) {
            $group = (string) ($finding['group'] ?? 'unknown');
            $groups[$group] = $group;
        }
    }
    ksort($groups);
    $acknowledgedCount = (int) (($audit['counts']['acknowledged'] ?? 0));
    echo '<div class="admin-configuration-audit-controls"><label class="ui-field"><span class="ui-field__label">' . e(t('admin.configuration_audit.search', 'Search findings')) . '</span><input class="ui-field__control" type="search" data-audit-search placeholder="' . e(t('admin.configuration_audit.search_placeholder', 'Search')) . '"></label><label class="ui-field"><span class="ui-field__label">' . e(t('admin.configuration_audit.filter', 'Filter')) . '</span><select class="ui-field__control" data-audit-filter>';
    foreach ([
        'active' => 'Active', 'customized' => 'Customized', 'recommendations' => 'Recommendations',
        'missing' => 'Missing', 'invalid' => 'Invalid / conflicting', 'legacy' => 'Legacy',
        'acknowledged' => 'Acknowledged', 'all' => 'All findings',
    ] as $filter => $fallback) {
        echo '<option value="' . e($filter) . '">' . e(t('admin.configuration_audit.filter_' . $filter, $fallback)) . '</option>';
    }
    foreach ($groups as $group) {
        echo '<option value="category:' . e($group) . '">'
            . e(t('admin.configuration_audit.group.' . $group, ucfirst($group))) . '</option>';
    }
    echo '</select></label>' . ($readOnly ? '' : '<button type="button" class="ui-button ui-button--quiet admin-configuration-audit-action" data-audit-action="recall_all" data-confirm="1" aria-label="' . e(t('admin.configuration_audit.rcl_title', 'Recall acknowledged findings (RCL)')) . '"' . ($acknowledgedCount === 0 ? ' disabled' : '') . '>RCL</button><a class="ui-button ui-button--quiet admin-configuration-audit-export" data-audit-export href="' . e(url_for('admin_configuration_audit_export')) . '">' . e(t('admin.configuration_audit.export', 'Export JSON')) . '</a>') . '</div><p class="muted" data-audit-no-matches role="status" hidden>' . e(t('admin.configuration_audit.no_matches', 'No findings match the selected filters.')) . '</p><div class="admin-configuration-audit-table-wrap" data-audit-table tabindex="0" role="region" aria-label="' . e(t('admin.configuration_audit.title', 'Configuration audit')) . '"><table class="ui-table admin-configuration-audit-table"><thead><tr><th class="ui-table__heading" scope="col">' . e(t('admin.configuration_audit.setting', 'Setting')) . '</th><th class="ui-table__heading" scope="col">' . e(t('admin.configuration_audit.state', 'Finding')) . '</th><th class="ui-table__heading" scope="col">' . e(t('admin.configuration_audit.values', 'Effective / default')) . '</th><th class="ui-table__heading" scope="col">' . e(t('admin.configuration_audit.actions', 'Actions')) . '</th></tr></thead><tbody>';
    foreach ($findings as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $id = (string) ($finding['id'] ?? '');
        $fingerprint = (string) ($finding['fingerprint'] ?? '');
        $status = (string) ($finding['status'] ?? 'unknown');
        $severity = (string) ($finding['severity'] ?? 'info');
        $valueFormat = (string) ($finding['value_format'] ?? 'value');
        $effectiveText = view_configuration_audit_value_text($finding['effective'] ?? null, $valueFormat) ?? '—';
        $defaultText = view_configuration_audit_value_text($finding['default'] ?? null, $valueFormat) ?? '—';
        $recommendedText = view_configuration_audit_value_text($finding['recommended'] ?? null, $valueFormat);
        $labelKey = (string) ($finding['label_key'] ?? ('admin.configuration_audit.setting.' . (string) ($finding['setting'] ?? 'unknown')));
        $fallbackLabel = (string) ($finding['label'] ?? $finding['setting'] ?? 'Unknown setting');
        $label = t($labelKey, $fallbackLabel);
        $severityState = $severity === 'critical' ? 'danger'
            : ($severity === 'warning' ? 'caution' : 'neutral');
        $ack = (string) ($finding['ack'] ?? 'none');
        $ackText = $ack === 'forever'
            ? t('admin.configuration_audit.ignore_forever', 'Ignore forever')
            : ($ack === 'snoozed' && isset($finding['expires_at'])
                ? t('admin.configuration_audit.ignore_7_days', 'Ignore for 7 days')
                    . ' · ' . gmdate('Y-m-d H:i \U\T\C', (int) $finding['expires_at'])
                : '');
        $actions = [];
        if (!$readOnly && !empty($finding['reset'])) {
            $setting = (string) ($finding['setting'] ?? '');
            $consequenceKey = [
                'gallery_pdf_render_dpi' => 'restore.consequence.gallery_pdf_render_dpi',
                'admin_legacy_upload_navigation_enabled' => 'restore.consequence.admin_legacy_upload_navigation_enabled',
                'admin_upload_auto_rename_enabled' => 'restore.consequence.admin_upload_auto_rename_enabled',
                'public_thumbnail_rendering_mode' => 'restore.consequence.public_thumbnail_rendering_mode',
            ][$setting] ?? 'restore_warning';
            $consequence = t(
                'admin.configuration_audit.' . $consequenceKey,
                'Restoring the default affects future behavior.',
            );
            $restoreMessage = t(
                'admin.configuration_audit.confirm_restore_detail',
                'Restore {label} from {current} to default {default}? {consequence}',
                [
                    'label' => $label,
                    'current' => $effectiveText,
                    'default' => $defaultText,
                    'consequence' => $consequence,
                ],
            );
            $actions[] = ['restore', t('admin.configuration_audit.restore', 'Restore default'), true, $restoreMessage];
        }
        if (!$readOnly && ($finding['ack'] ?? 'none') === 'none') {
            $actions[] = ['snooze', t('admin.configuration_audit.ignore_7_days', 'Ignore for 7 days'), false];
            if ($severity !== 'critical') {
                $actions[] = ['ignore', t('admin.configuration_audit.ignore_forever', 'Ignore forever'), true];
            }
        } elseif (!$readOnly) {
            $actions[] = ['recall', t('admin.configuration_audit.recall', 'Recall'), false];
        }
        $reasonCode = (string) ($finding['reason'] ?? 'unavailable');
        $reasonText = t('admin.configuration_audit.reason.' . $reasonCode, ucfirst(str_replace('_', ' ', $reasonCode)));
        $source = (string) ($finding['source'] ?? 'unavailable');
        $editor = is_array($finding['editor'] ?? null) ? $finding['editor'] : [];
        $editorRoute = (string) ($editor['route'] ?? '');
        $editorParams = is_array($editor['params'] ?? null) ? $editor['params'] : [];
        $validEditor = $editorRoute !== '' && preg_match('/^[a-z0-9_]+$/D', $editorRoute) === 1;
        foreach ($editorParams as $paramKey => $paramValue) {
            if (!is_string($paramKey) || preg_match('/^[a-z0-9_]+$/D', $paramKey) !== 1 || !is_string($paramValue)) {
                $validEditor = false;
                break;
            }
        }
        $editorHref = $validEditor ? url_for($editorRoute, $editorParams) : '';
        $fragment = (string) ($editor['fragment'] ?? '');
        if ($editorHref !== '' && $fragment !== '' && preg_match('/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $fragment) === 1) {
            $editorHref .= '#' . $fragment;
        }
        echo '<tr class="ui-table__row" data-audit-finding="' . e($id) . '"' . ($readOnly ? '' : ' data-fingerprint="' . e($fingerprint) . '"') . ' data-audit-setting="' . e((string) ($finding['setting'] ?? '')) . '" data-audit-group="' . e((string) ($finding['group'] ?? 'unknown')) . '" data-audit-severity="' . e($severity) . '" data-audit-status="' . e($status) . '" data-audit-ack="' . e((string) ($finding['ack'] ?? 'none')) . '"><th class="ui-table__row-heading admin-configuration-audit-setting" scope="row"><strong>' . e($label) . '</strong></th><td class="ui-table__cell"><div class="admin-configuration-audit-state-line"><span class="ui-chip-badge admin-configuration-audit-status" data-ui-state="' . e($severityState) . '">' . e(t('admin.configuration_audit.status.' . $status, ucfirst(str_replace('_', ' ', $status)))) . '</span>' . ($severity === 'critical' ? '<span class="admin-configuration-audit-critical">' . e(t('admin.configuration_audit.severity.critical', 'Critical')) . '</span>' : '') . '</div></td><td class="ui-table__cell admin-configuration-audit-values"><span>' . e($effectiveText) . '</span><small>' . e(t('admin.configuration_audit.default_value', 'Default: {value}', ['value' => $defaultText])) . '</small></td><td class="ui-table__cell"><div class="ui-table__actions admin-configuration-audit-actions" role="group" aria-label="' . e(t('admin.configuration_audit.actions', 'Actions')) . '">';
        if (!$readOnly && $editorHref !== '') {
            echo '<a class="ui-button ui-button--quiet admin-configuration-audit-configure" href="' . e($editorHref) . '">' . e(t('admin.configuration_audit.configure', 'Configure')) . '</a>';
        } elseif ($actions !== []) {
            $primary = array_shift($actions);
            echo view_configuration_audit_action($primary, (string) ($finding['setting'] ?? ''));
        }
        echo '<details class="ui-disclosure ui-disclosure--popover admin-configuration-audit-more"><summary class="ui-disclosure__summary">' . e(t('admin.configuration_audit.more_actions', 'More')) . '</summary><div class="ui-disclosure__body admin-configuration-audit-more-content"><span>' . e($reasonText) . '</span><span>' . e(t('admin.configuration_audit.source.' . $source, ucfirst($source))) . '</span>' . ($ackText !== '' ? '<span>' . e($ackText) . '</span>' : '');
        if ($recommendedText !== null) {
            echo '<span>' . e(t('admin.configuration_audit.recommended_value', 'Recommended: {value}', ['value' => $recommendedText])) . '</span>';
        }
        foreach ($actions as $actionEntry) {
            echo view_configuration_audit_action($actionEntry, (string) ($finding['setting'] ?? ''));
        }
        echo '</div></details></div></td></tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * Localize a prepared audit value for Dashboard, confirmations and export.
 * @param string|null $value Safe value or redacted state from the snapshot.
 * @param string $format Domain-declared representation.
 * @return string|null Safe localized value, or null when unavailable.
 */
function view_configuration_audit_value_text(?string $value, string $format): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return match ($format) {
        'status' => t('admin.configuration_audit.value_status.' . $value, ucfirst($value)),
        'toggle' => match ($value) {
            '1' => t('admin.common.on', 'On'),
            '0' => t('admin.common.off', 'Off'),
            default => null,
        },
        default => $value,
    };
}

/**
 * Render one finding action with the confirmation text supplied by the view model.
 * @param array{0:string,1:string,2:bool,3?:string} $actionEntry Action, label, consent and optional consequence text.
 * @param string $setting Safe setting identifier for the confirmation policy.
 * @return string Escaped button markup for the finding's action group.
 */
function view_configuration_audit_action(array $actionEntry, string $setting): string
{
    [$action, $actionLabel, $requiresConfirmation] = $actionEntry;
    $confirmMessage = (string) ($actionEntry[3] ?? '');
    return '<button type="button" class="ui-button ui-button--quiet admin-configuration-audit-action" data-audit-action="' . e($action) . '" data-confirm="' . ($requiresConfirmation ? '1' : '0') . '"'
        . ($confirmMessage !== '' ? ' data-confirm-message="' . e($confirmMessage) . '"' : '')
        . ' data-confirm-setting="' . e($setting) . '">' . e($actionLabel) . '</button>';
}
