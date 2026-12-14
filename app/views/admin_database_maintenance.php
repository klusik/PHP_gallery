<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_database_maintenance.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders the explicit administrator database maintenance workflow.
 *
 * Responsibilities:
 *   - Keep full inspection off ordinary dashboard rendering
 *   - Display schema inventory, migration/code audit, and cleanup candidates
 *   - Separate logical cleanup, schema repair, ANALYZE TABLE, and OPTIMIZE TABLE
 *   - Show table-specific ownership, retention, duplicate, and protection rules
 *   - Require visible confirmations for destructive operations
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
 *   2026-10-04
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\csrf_field;
use function Gallery\Core\e;
use function Gallery\Core\url_for;
use function Gallery\Core\format_bytes;
use function Gallery\Services\t;

/**
 * Render the database maintenance area.
 *
 * @param ?array $report Latest explicit inspection report.
 * @param array<string, mixed> $cleanupState Latest resumable cleanup state.
 * @param array<string, mixed> $repairReadiness Dedicated repair migration state.
 * @param bool $mutationsEnabled Whether advanced database mutations are enabled.
 * @return void Outputs the database maintenance and audit panels.
 */
function view_render_admin_database_maintenance_panel(
    ?array $report,
    array $cleanupState,
    array $repairReadiness,
    bool $mutationsEnabled = false,
): void {
    if ($report === null || empty($report['ok'])) {
        echo
            '<section class="ui-surface ui-surface--translucent admin-database-maintenance-summary"><div class="admin-database-report-header"><p class="muted">'
                . e(t(
                    'admin.database_maintenance.no_report',
                    'No database audit report is cached yet. Use Update all to refresh it; inspection is read-only.',
                ))
                . '</p><a class="ui-button ui-button--secondary" href="'
                . e(url_for('admin_maintenance_center'))
                . '">'
                . e(t(
                    'admin.storage.open_maintenance_center',
                    'Open Maintenance Center',
                ))
                . '</a></div></section>';
        return;
    }

    $inventory = (array) ($report['inventory'] ?? []);
    $tables = (array) ($inventory['tables'] ?? []);
    $candidates = (array) ($report['cleanup_candidates'] ?? []);
    $legacyFindings = (array) ($report['legacy_schema_findings'] ?? []);
    $tableSpecificAudit = (array) ($report['table_specific_audit'] ?? []);
    $candidateCount = array_sum(array_map(
        static fn(array $candidate): int => (int) (
            $candidate['candidate_count'] ?? 0
        ),
        $candidates,
    ));
    $inspectionErrorCount = count(array_filter(
        $candidates,
        static fn(array $candidate): bool => (
            (string) ($candidate['inspection_error'] ?? '') !== ''
        ),
    ));
    $totalBytes = array_sum(array_map(
        static fn(array $table): int => (int) ($table['total_bytes'] ?? 0),
        $tables,
    ));
    $generatedTimestamp = strtotime(
        (string) ($report['generated_at_utc'] ?? ''),
    );
    $generatedLabel = $generatedTimestamp === false
        ? ''
        : gmdate('Y-m-d H:i', $generatedTimestamp) . ' UTC';

    echo '<section class="ui-surface ui-surface--translucent admin-database-maintenance-summary">';
    $reportTitle = t(
        'admin.database_maintenance.report_title',
        'Database audit summary',
    );
    $reportHelp =
        t(
            'admin.database_maintenance.description',
            'The full schema, migration, code-reference, cleanup, and storage audit runs only after this explicit request. Ordinary dashboard rendering remains fast.',
        )
        . ' '
        . t(
            'admin.database_maintenance.report_duration',
            'Inspection duration: {seconds} s.',
            ['seconds' => number_format(
                (float) ($report['duration_seconds'] ?? 0.0),
                3,
            )],
        )
        . ' '
        . t(
            'admin.database_maintenance.thumbnail_hint',
            'This table stores metadata only, never image bytes. Unsupported variants are reported for review and are not deleted automatically.',
        );
    echo
        '<div class="admin-database-report-header"><div class="admin-database-report-heading"><div class="admin-database-report-title"><h2>'
            . e($reportTitle)
            . '</h2><details class="admin-database-help ui-help"><summary class="ui-help__trigger" aria-label="'
            . e($reportTitle)
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel">'
            . e($reportHelp)
            . '</div></details></div><span class="muted">'
            . e(t(
                'admin.database_maintenance.report_timestamp',
                'Updated {time}',
                ['time' => $generatedLabel],
            ))
            . '</span></div><a class="ui-button ui-button--secondary" href="'
            . e(url_for('admin_maintenance_center'))
            . '">'
            . e(t(
                'admin.storage.open_maintenance_center',
                'Open Maintenance Center',
            ))
            . '</a></div>';
    echo '<div class="admin-database-audit-facts">';
    echo
        '<span class="admin-database-audit-fact"><strong>'
            . e(number_format(count($tables)))
            . '</strong><small>'
            . e(t('admin.database_maintenance.tables', 'Audited tables'))
            . '</small></span>';
    echo
        '<span class="admin-database-audit-fact"><strong>'
            . e(format_bytes($totalBytes))
            . '</strong><small>'
            . e(t(
                'admin.database_maintenance.total_size',
                'Allocated database',
            ))
            . '</small></span>';
    echo '</div>';
    echo '</section>';

    view_render_admin_database_findings_panel(
        $candidates,
        $legacyFindings,
        $candidateCount,
        $inspectionErrorCount,
    );
    if (
        !empty($cleanupState['failed'])
        || (string) ($cleanupState['error'] ?? '') !== ''
    ) {
        $cleanupError = (string) ($cleanupState['error'] ?? '');
        echo
            '<p class="ui-feedback ui-feedback--notice" data-ui-state="error">'
                . e(
                    $cleanupError !== ''
                        ? $cleanupError
                        : t(
                            'admin.database_maintenance.state_failed',
                            'The latest cleanup operation failed.',
                        ),
                )
                . '</p>';
    }
    echo
        '<details class="admin-database-section-disclosure admin-database-finding-details admin-database-thumbnail-disclosure ui-disclosure"><summary id="database-thumbnail-metadata" class="ui-disclosure__summary">'
            . e(t(
                'admin.database_maintenance.thumbnail_kicker',
                'Thumbnail metadata',
            ))
            . '</summary><div class="ui-disclosure__body">';
    view_render_admin_database_thumbnail_distribution_panel(
        (array) ($tableSpecificAudit['image_thumbnail_variants'] ?? []),
    );
    echo '</div></details>';
    echo
        '<details class="admin-database-section-disclosure admin-database-advanced-tools ui-disclosure"><summary class="ui-disclosure__summary">'
            . e(t(
                'admin.database_maintenance.advanced_tools',
                'Advanced database tools',
            ))
            . '</summary>';
    $advancedHelp = implode(' ', [
        t(
            'admin.database_maintenance.advanced_tools_hint',
            'Logical cleanup, schema repair, selected-table ANALYZE, and OPTIMIZE are separate advanced operations. Each has its own safeguards; none runs automatically.',
        ),
        t(
            'admin.database_maintenance.cleanup_hint',
            'Only high-confidence orphan, deterministic duplicate, and explicitly expired temporary rows are eligible. Content, accounts, logs, telemetry, unknown tables, and filesystem files are protected.',
        ),
        t(
            'admin.database_maintenance.dry_run_hint',
            'Recounts every supported rule and records what would be removed. No DELETE statement runs.',
        ),
        t(
            'admin.database_maintenance.live_cleanup_hint',
            'Each request processes one bounded rule batch. Retry or continue safely until the persisted state reports completion.',
        ),
        t(
            'admin.database_maintenance.schema_hint',
            'The dedicated migration inspects every object before alteration, preserves source geometry first, and tolerates legacy, partial, and already repaired schemas. DDL may auto-commit.',
        ),
        t(
            'admin.database_maintenance.physical_hint',
            'ANALYZE refreshes optimizer metadata. OPTIMIZE may lock or rebuild tables and may be expensive on shared hosting. Neither action runs automatically.',
        ),
        t(
            'admin.database_maintenance.inventory_hint',
            'Open a table to inspect columns, keys, ownership, retention, duplicate handling, and physical-maintenance policy. Unknown tables remain protected.',
        ),
    ]);
    echo
        '<div class="admin-database-advanced-content ui-disclosure__body"><details class="admin-database-help ui-help"><summary class="ui-help__trigger" aria-label="'
            . e(t(
                'admin.database_maintenance.advanced_tools_help_label',
                'Advanced database tools help',
            ))
            . '"><span aria-hidden="true">?</span></summary><div class="ui-help__panel">'
            . e($advancedHelp)
            . '</div></details>';
    echo '<div class="admin-database-advanced-grid">';
    view_render_admin_database_cleanup_panel($cleanupState, $mutationsEnabled);
    view_render_admin_database_schema_repair_panel(
        $repairReadiness,
        $mutationsEnabled,
    );
    view_render_admin_database_physical_operations_panel(
        $tables,
        $mutationsEnabled,
    );
    view_render_admin_database_inventory_panel($tables);
    echo '</div></div></details>';
}

/**
 * Render concise diagnostic findings and keep detailed evidence available on demand.
 *
 * @param array<int, array<string, mixed>> $candidates Cleanup candidate findings.
 * @param array<int, array<string, mixed>> $legacyFindings Legacy schema findings.
 * @param int $candidateCount Total eligible cleanup rows.
 * @param int $inspectionErrorCount Number of cleanup-rule inspection errors.
 * @return void Outputs visible readiness counts and collapsed finding tables.
 */
function view_render_admin_database_findings_panel(
    array $candidates,
    array $legacyFindings,
    int $candidateCount,
    int $inspectionErrorCount,
): void {
    echo
        '<section class="ui-surface ui-surface--translucent admin-database-findings"><div class="admin-panel-heading"><h2>'
            . e(t(
                'admin.database_maintenance.findings_title',
                'Database findings',
            ))
            . '</h2>';
    if ($inspectionErrorCount > 0) {
        echo
            '<p class="ui-feedback ui-feedback--notice" data-ui-state="error">'
                . e(t(
                    'admin.database_maintenance.inspection_errors',
                    'Inspection errors: {count}',
                    ['count' => number_format($inspectionErrorCount)],
                ))
                . '</p>';
    }
    echo '</div><div class="admin-database-findings-list">';

    if ($candidateCount > 0 || $inspectionErrorCount > 0) {
        $visibleCandidates = array_values(array_filter(
            $candidates,
            static fn(array $candidate): bool => (
                (int) ($candidate['candidate_count'] ?? 0) > 0
                || (string) ($candidate['inspection_error'] ?? '') !== ''
            ),
        ));
        $candidateSummary = $candidateCount > 0
            ? t('admin.database_maintenance.candidates', 'Safe candidates')
            . ' ('
            . number_format($candidateCount)
            . ')'
            : t(
                'admin.database_maintenance.inspection_errors',
                'Inspection errors: {count}',
                ['count' => number_format($inspectionErrorCount)],
            );
        echo
            '<details class="admin-database-finding-details ui-disclosure"><summary id="database-cleanup-candidates" class="ui-disclosure__summary">'
                . e($candidateSummary)
                . '</summary>';
        if ($visibleCandidates !== []) {
            echo
                '<div class="table-wrap ui-disclosure__body" tabindex="0" role="region" aria-labelledby="database-cleanup-candidates"><table class="ui-table"><thead><tr class="ui-table__row"><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.table', 'Table'))
                    . '</th><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.category', 'Category'))
                    . '</th><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.reason', 'Reason'))
                    . '</th><th class="ui-table__heading" scope="col">'
                    . e(t(
                        'admin.database_maintenance.confidence',
                        'Confidence',
                    ))
                    . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                    . e(t('admin.database_maintenance.rows', 'Rows'))
                    . '</th></tr></thead><tbody>';
            foreach ($visibleCandidates as $candidate) {
                echo
                    '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row"><code>'
                        . e((string) ($candidate['table_name'] ?? ''))
                        . '</code></th><td class="ui-table__cell">'
                        . e((string) ($candidate['category'] ?? ''))
                        . '</td><td class="ui-table__cell">'
                        . e(
                            (string) (
                                ($candidate['inspection_error'] ?? '') !== ''
                                    ? $candidate['inspection_error']
                                    : $candidate['reason'] ?? ''
                            ),
                        )
                        . '</td><td class="ui-table__cell">'
                        . e((string) ($candidate['confidence'] ?? ''))
                        . '</td><td class="ui-table__cell ui-table__numeric">'
                        . e(number_format(
                            (int) ($candidate['candidate_count'] ?? 0),
                        ))
                        . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</details>';
    }

    if ($legacyFindings !== []) {
        $legacySummary =
            t(
                'admin.database_maintenance.legacy_findings',
                'Legacy schema findings',
            )
            . ' ('
            . number_format(count($legacyFindings))
            . ')';
        echo
            '<details class="admin-database-finding-details ui-disclosure"><summary id="database-legacy-findings" class="ui-disclosure__summary">'
                . e($legacySummary)
                . '</summary><div class="table-wrap ui-disclosure__body" tabindex="0" role="region" aria-labelledby="database-legacy-findings"><table class="ui-table"><thead><tr class="ui-table__row"><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.object', 'Object'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.status', 'Status'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.confidence', 'Confidence'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.reason', 'Reason'))
                . '</th></tr></thead><tbody>';
        foreach ($legacyFindings as $finding) {
            echo
                '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row"><code>'
                    . e((string) ($finding['table_name'] ?? ''))
                    . '.'
                    . e((string) ($finding['object_name'] ?? ''))
                    . '</code><br><small>'
                    . e((string) ($finding['object_type'] ?? ''))
                    . '</small></th><td class="ui-table__cell">'
                    . e((string) ($finding['status'] ?? ''))
                    . '</td><td class="ui-table__cell">'
                    . e((string) ($finding['confidence'] ?? ''))
                    . '</td><td class="ui-table__cell">'
                    . e((string) ($finding['reason'] ?? ''))
                    . '</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
    if (
        $candidateCount === 0
        && $legacyFindings === []
        && $inspectionErrorCount === 0
    ) {
        echo
            '<p class="admin-database-findings-empty ui-feedback" data-ui-state="info">'
                . e(t(
                    'admin.database_maintenance.no_findings',
                    'No safe cleanup candidates or known legacy schema findings were found.',
                ))
                . '</p>';
    } else {
        if ($candidateCount === 0 && $inspectionErrorCount === 0) {
            echo
                '<span class="admin-database-findings-zero ui-chip-badge" data-ui-state="positive">'
                    . e(t(
                        'admin.database_maintenance.candidates',
                        'Safe candidates',
                    ))
                    . ' · 0</span>';
        }
        if ($legacyFindings === []) {
            echo
                '<span class="admin-database-findings-zero ui-chip-badge" data-ui-state="positive">'
                    . e(t(
                        'admin.database_maintenance.legacy_findings',
                        'Legacy schema findings',
                    ))
                    . ' · 0</span>';
        }
    }
    echo '</div></section>';
}

/**
 * Render the thumbnail metadata size, format, and status distribution.
 *
 * @param array<string, mixed> $audit Thumbnail-specific audit.
 * @return void Outputs metadata facts and any available distribution rows.
 */
function view_render_admin_database_thumbnail_distribution_panel(array $audit): void
{
    echo '<section class="ui-surface ui-surface--translucent admin-database-thumbnail-distribution">';
    if (empty($audit['available'])) {
        echo
            '<p class="muted">'
                . e(
                    (string) (
                        $audit['reason'] ?? t(
                            'admin.database_maintenance.thumbnail_unavailable',
                            'Thumbnail distribution is unavailable.',
                        )
                    ),
                )
                . '</p></section>';
        return;
    }

    echo '<div class="admin-storage-facts">';
    echo
        '<span><strong>'
            . e(t(
                'admin.database_maintenance.configured_sizes',
                'Configured sizes',
            ))
            . '</strong> '
            . e(implode(', ', array_map(
                'strval',
                (array) ($audit['configured_sizes'] ?? []),
            )))
            . '</span>';
    echo
        '<span><strong>'
            . e(t(
                'admin.database_maintenance.supported_formats',
                'Supported formats',
            ))
            . '</strong> '
            . e(implode(', ', (array) ($audit['supported_formats'] ?? [])))
            . '</span>';
    echo
        '<span><strong>'
            . e(t('admin.database_maintenance.variant_rows', 'Metadata rows'))
            . '</strong> '
            . e(number_format((int) ($audit['total_rows'] ?? 0)))
            . '</span>';
    echo
        '<span><strong>'
            . e(t(
                'admin.database_maintenance.unsupported_rows',
                'Unsupported rows',
            ))
            . '</strong> '
            . e(number_format((int) ($audit['unsupported_row_count'] ?? 0)))
            . '</span>';
    echo '</div>';

    $distribution = (array) ($audit['distribution'] ?? []);
    if ($distribution !== []) {
        echo
            '<div class="table-wrap" tabindex="0" role="region" aria-labelledby="database-thumbnail-metadata"><table class="ui-table"><thead><tr class="ui-table__row"><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.size', 'Size'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.format', 'Format'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.status', 'Status'))
                . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                . e(t('admin.database_maintenance.rows', 'Rows'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t(
                    'admin.database_maintenance.current_policy',
                    'Current policy',
                ))
                . '</th></tr></thead><tbody>';
        foreach ($distribution as $row) {
            echo
                '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row">'
                    . e(number_format((int) ($row['size_px'] ?? 0)))
                    . ' px</th><td class="ui-table__cell">'
                    . e(strtoupper((string) ($row['format'] ?? '')))
                    . '</td><td class="ui-table__cell">'
                    . e((string) ($row['status'] ?? ''))
                    . '</td><td class="ui-table__cell ui-table__numeric">'
                    . e(number_format((int) ($row['row_count'] ?? 0)))
                    . '</td><td class="ui-table__cell">'
                    . e(
                        !empty($row['supported_by_current_policy'])
                            ? t(
                                'admin.database_maintenance.supported',
                                'supported',
                            )
                            : t(
                                'admin.database_maintenance.report_only',
                                'unsupported, report only',
                            ),
                    )
                    . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
}

/**
 * Render cleanup candidates and bounded cleanup controls.
 *
 * @param array<string, mixed> $cleanupState Cleanup state.
 * @param bool $mutationsEnabled Whether advanced database mutations are enabled.
 * @return void Outputs logical-cleanup controls and prior operation state.
 */
function view_render_admin_database_cleanup_panel(
    array $cleanupState,
    bool $mutationsEnabled,
): void {
    echo '<section class="ui-surface ui-surface--translucent admin-database-cleanup-panel">';
    echo
        '<div class="admin-panel-heading"><h2>'
            . e(t(
                'admin.database_maintenance.cleanup_title',
                'Clean safe database data',
            ))
            . '</h2></div>';
    echo
        '<p class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
            . e(t(
                'admin.database_maintenance.cleanup_warning',
                'Only high-confidence cleanup candidates are eligible; content, accounts, logs, telemetry, unknown tables and files stay protected.',
            ))
            . '</p>';
    if ($cleanupState !== []) {
        $status = !empty($cleanupState['failed'])
            ? t('admin.database_maintenance.state_failed', 'failed')
            : (
                !empty($cleanupState['completed'])
                    ? t(
                        'admin.database_maintenance.state_completed',
                        'completed',
                    )
                    : t(
                        'admin.database_maintenance.state_resumable',
                        'resumable',
                    )
            );
        echo '<div class="admin-storage-facts">';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.operation', 'Operation'))
                . '</strong> '
                . e((string) ($cleanupState['operation_id'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.status', 'Status'))
                . '</strong> '
                . e($status)
                . '</span>';
        echo
            '<span><strong>'
                . e(t(
                    'admin.database_maintenance.deleted_rows',
                    'Deleted rows',
                ))
                . '</strong> '
                . e(number_format((int) ($cleanupState['deleted_rows'] ?? 0)))
                . '</span>';
        echo
            '<span><strong>'
                . e(t(
                    'admin.database_maintenance.filesystem_deletions',
                    'Filesystem deletions',
                ))
                . '</strong> '
                . e(number_format(
                    (int) ($cleanupState['filesystem_deletions'] ?? 0),
                ))
                . '</span>';
        echo '</div>';
        if ((string) ($cleanupState['error'] ?? '') !== '') {
            echo
                '<p class="ui-feedback ui-feedback--notice" data-ui-state="error">'
                    . e((string) $cleanupState['error'])
                    . '</p>';
        }
        $processedRules = (array) ($cleanupState['processed_rules'] ?? []);
        if ($processedRules !== []) {
            echo
                '<details class="admin-database-cleanup-history ui-disclosure"><summary id="database-cleanup-history" class="ui-disclosure__summary">'
                    . e(t(
                        'admin.database_maintenance.processed_rules',
                        'Processed rules ({count})',
                        ['count' => count($processedRules)],
                    ))
                    . '</summary><div class="table-wrap ui-disclosure__body" tabindex="0" role="region" aria-labelledby="database-cleanup-history"><table class="ui-table"><thead><tr class="ui-table__row"><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.rule', 'Rule'))
                    . '</th><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.table', 'Table'))
                    . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                    . e(t('admin.database_maintenance.before', 'Before'))
                    . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                    . e(t('admin.database_maintenance.deleted', 'Deleted'))
                    . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                    . e(t('admin.database_maintenance.remaining', 'Remaining'))
                    . '</th><th class="ui-table__heading" scope="col">'
                    . e(t('admin.database_maintenance.result', 'Result'))
                    . '</th></tr></thead><tbody>';
            foreach ($processedRules as $processedRule) {
                $resultText = (string) ($processedRule['error'] ?? '');
                if ($resultText === '') {
                    $resultText = !empty($processedRule['dry_run'])
                        ? t(
                            'admin.database_maintenance.dry_run_only',
                            'dry-run only',
                        )
                        : t(
                            'admin.database_maintenance.committed',
                            'committed and audited',
                        );
                }
                echo
                    '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row"><code>'
                        . e((string) ($processedRule['key'] ?? ''))
                        . '</code></th><td class="ui-table__cell"><code>'
                        . e((string) ($processedRule['table_name'] ?? ''))
                        . '</code></td><td class="ui-table__cell ui-table__numeric">'
                        . e(number_format(
                            (int) ($processedRule['candidate_count'] ?? 0),
                        ))
                        . '</td><td class="ui-table__cell ui-table__numeric">'
                        . e(number_format(
                            (int) ($processedRule['deleted_count'] ?? 0),
                        ))
                        . '</td><td class="ui-table__cell ui-table__numeric">'
                        . e(
                            array_key_exists('remaining_count', $processedRule)
                                ? number_format(
                                    (int) $processedRule['remaining_count'],
                                )
                                : 'n/a',
                        )
                        . '</td><td class="ui-table__cell">'
                        . e($resultText)
                        . '</td></tr>';
            }
            echo '</tbody></table></div></details>';
        }
    }

    echo '<div class="admin-storage-chart-grid">';
    echo
        '<article class="admin-storage-chart-card ui-surface ui-surface--subtle"><h3>'
            . e(t('admin.database_maintenance.dry_run_title', 'Dry-run'))
            . '</h3><p class="muted">'
            . e(t(
                'admin.database_maintenance.dry_run_hint',
                'Recounts every supported rule and records what would be removed. No DELETE statement runs.',
            ))
            . '</p>';
    echo
        '<form method="post" action="'
            . e(url_for('admin_database_maintenance_cleanup'))
            . '">';
    echo csrf_field();
    echo
        '<input type="hidden" name="dry_run" value="1"><input type="hidden" name="restart" value="1">';
    echo
        '<label class="ui-field"><span class="ui-field__label">'
            . e(t('admin.database_maintenance.batch_size', 'Batch size'))
            . '</span><input class="ui-field__control" type="number" name="batch_size" min="1" max="1000" value="250"></label>';
    echo
        '<button type="submit" class="ui-button ui-button--secondary">'
            . e(t(
                'admin.database_maintenance.run_dry_run',
                'Run cleanup dry-run',
            ))
            . '</button></form></article>';

    if ($mutationsEnabled) {
        echo
            '<article class="admin-storage-chart-card ui-surface ui-surface--subtle"><h3>'
                . e(t(
                    'admin.database_maintenance.live_cleanup_title',
                    'Confirmed cleanup batch',
                ))
                . '</h3><p class="muted">'
                . e(t(
                    'admin.database_maintenance.live_cleanup_hint',
                    'Each request processes one bounded rule batch. Retry or continue safely until the persisted state reports completion.',
                ))
                . '</p>';
        echo
            '<form method="post" action="'
                . e(url_for('admin_database_maintenance_cleanup'))
                . '">';
        echo csrf_field();
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(t('admin.database_maintenance.batch_size', 'Batch size'))
                . '</span><input class="ui-field__control" type="number" name="batch_size" min="1" max="1000" value="250"></label>';
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(t(
                    'admin.database_maintenance.type_clean',
                    'Type CLEAN to confirm',
                ))
                . '</span><input class="ui-field__control" type="text" name="confirmation_text" autocomplete="off"></label>';
        echo
            '<label class="admin-database-checkbox-label"><input type="checkbox" name="restart" value="1"> '
                . e(t(
                    'admin.database_maintenance.restart_operation',
                    'Start a new operation instead of continuing the current state',
                ))
                . '</label>';
        echo
            '<button type="submit" class="ui-button ui-button--danger">'
                . e(t(
                    'admin.database_maintenance.clean_button',
                    'Clean safe database data',
                ))
                . '</button></form></article>';
    }
    echo '</div></section>';
}

/**
 * Render schema repair findings and confirmation control.
 *
 * @param array<string, mixed> $readiness Migration readiness.
 * @param bool $mutationsEnabled Whether advanced database mutations are enabled.
 * @return void Outputs schema repair controls and safety state.
 */
function view_render_admin_database_schema_repair_panel(
    array $readiness,
    bool $mutationsEnabled,
): void {
    echo '<section class="ui-surface ui-surface--translucent admin-database-schema-repair-panel">';
    echo
        '<div class="admin-panel-heading"><h2>'
            . e(t(
                'admin.database_maintenance.schema_title',
                'Repair legacy schema',
            ))
            . '</h2></div>';
    echo
        '<p class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
            . e(t(
                'admin.database_maintenance.repair_ddl_warning',
                'DDL may auto-commit. Run the dry-run before confirming repair.',
            ))
            . '</p>';

    echo
        '<form method="post" action="'
            . e(url_for('admin_database_maintenance_repair'))
            . '" class="inline-action-form">';
    echo csrf_field();
    echo '<input type="hidden" name="dry_run" value="1">';
    echo
        '<button type="submit" class="ui-button ui-button--secondary">'
            . e(t(
                'admin.database_maintenance.repair_dry_run_button',
                'Run repair dry-run',
            ))
            . '</button></form>';

    $blocked = (array) ($readiness['blocked_by_other_migrations'] ?? []);
    if ($blocked !== []) {
        echo
            '<p class="ui-feedback ui-feedback--notice" data-ui-state="warning">'
                . e(t(
                    'admin.database_maintenance.repair_blocked',
                    'Repair is blocked until normal pending migrations are applied: {versions}',
                    ['versions' => implode(', ', $blocked)],
                ))
                . '</p>';
    } elseif (!empty($readiness['already_applied'])) {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.database_maintenance.repair_applied',
                    'The dedicated repair migration is already recorded. Reinspect after any database restore or manual schema change.',
                ))
                . '</p>';
    } elseif ($mutationsEnabled) {
        echo
            '<form method="post" action="'
                . e(url_for('admin_database_maintenance_repair'))
                . '" class="inline-action-form">';
        echo csrf_field();
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(t(
                    'admin.database_maintenance.type_repair',
                    'Type REPAIR to confirm',
                ))
                . '</span><input class="ui-field__control" type="text" name="confirmation_text" autocomplete="off"></label>';
        echo
            '<button type="submit" class="ui-button ui-button--danger">'
                . e(t(
                    'admin.database_maintenance.repair_button',
                    'Repair legacy schema',
                ))
                . '</button></form>';
    }
    echo '</section>';
}

/**
 * Render selected-table ANALYZE and OPTIMIZE controls.
 *
 * @param array<string, array<string, mixed>> $tables Inventory tables.
 * @param bool $mutationsEnabled Whether advanced database mutations are enabled.
 * @return void Outputs bounded ANALYZE and OPTIMIZE forms.
 */
function view_render_admin_database_physical_operations_panel(
    array $tables,
    bool $mutationsEnabled,
): void {
    echo '<section class="ui-surface ui-surface--translucent admin-database-physical-panel">';
    echo
        '<div class="admin-panel-heading"><h2>'
            . e(t(
                'admin.database_maintenance.physical_title',
                'Statistics and table space',
            ))
            . '</h2></div>';

    echo '<div class="admin-storage-chart-grid">';
    echo
        '<article class="admin-storage-chart-card ui-surface ui-surface--subtle"><h3>'
            . e(t(
                'admin.database_maintenance.analyze_title',
                'Refresh database statistics',
            ))
            . '</h3>';
    if ($mutationsEnabled) {
        view_render_admin_database_table_selection_form(
            'admin_database_maintenance_analyze',
            $tables,
            false,
            $mutationsEnabled,
        );
    } else {
        echo
            '<p class="muted">'
                . e(t(
                    'admin.features.advanced_database_maintenance.disabled_action',
                    'Advanced database mutations are disabled in Admin > Features. Inspection and dry-run planning remain available.',
                ))
                . '</p>';
    }
    echo '</article>';
    echo
        '<article class="admin-storage-chart-card ui-surface ui-surface--subtle"><h3>'
            . e(t(
                'admin.database_maintenance.optimize_title',
                'Reclaim table space',
            ))
            . '</h3><p class="muted">'
            . e(t(
                'admin.database_maintenance.optimize_warning',
                'The database engine may rebuild and lock selected tables. The displayed data_free value is an estimate, not a guaranteed reduction.',
            ))
            . '</p>';
    view_render_admin_database_table_selection_form(
        'admin_database_maintenance_optimize',
        $tables,
        true,
        $mutationsEnabled,
    );
    echo '</article></div></section>';
}

/**
 * Render a selected-table maintenance form.
 *
 * @param string $route Route name.
 * @param array<string, array<string, mixed>> $tables Inventory tables.
 * @param bool $requiresConfirmation Whether OPTIMIZE confirmation is required.
 * @param bool $mutationsEnabled Whether advanced database mutations are enabled.
 * @return void Outputs the selected-table mutation form.
 */
function view_render_admin_database_table_selection_form(
    string $route,
    array $tables,
    bool $requiresConfirmation,
    bool $mutationsEnabled,
): void {
    echo '<form method="post" action="' . e(url_for($route)) . '">';
    echo csrf_field();
    echo
        '<details class="admin-database-table-selection-disclosure ui-disclosure"><summary class="ui-disclosure__summary">'
            . e(t(
                'admin.database_maintenance.select_tables',
                'Select tables ({count})',
                ['count' => count($tables)],
            ))
            . '</summary><div class="admin-database-table-selection ui-disclosure__body">';
    foreach ($tables as $tableName => $table) {
        echo
            '<label><input type="checkbox" name="tables[]" value="'
                . e((string) $tableName)
                . '"> <code>'
                . e((string) $tableName)
                . '</code> <small>'
                . e(format_bytes((int) ($table['total_bytes'] ?? 0)))
                . ' · data_free '
                . e(format_bytes(
                    (int) ($table['reclaimable_bytes_estimate'] ?? 0),
                ))
                . '</small></label>';
    }
    echo '</div></details>';
    if ($requiresConfirmation) {
        echo
            '<label class="ui-field"><span class="ui-field__label">'
                . e(t(
                    'admin.database_maintenance.type_optimize',
                    'Type OPTIMIZE to confirm',
                ))
                . '</span><input class="ui-field__control" type="text" name="confirmation_text" autocomplete="off"></label>';
        echo '<div class="admin-database-operation-actions">';
        echo
            '<button type="submit" name="dry_run" value="1" class="ui-button ui-button--secondary">'
                . e(t(
                    'admin.database_maintenance.optimize_dry_run_button',
                    'Preview selected optimization',
                ))
                . '</button>';
        if ($mutationsEnabled) {
            echo
                '<button type="submit" class="ui-button ui-button--danger">'
                    . e(t(
                        'admin.database_maintenance.optimize_button',
                        'Optimize selected tables',
                    ))
                    . '</button>';
        }
        echo '</div>';
    } else {
        echo
            '<button type="submit" class="ui-button">'
                . e(t(
                    'admin.database_maintenance.analyze_button',
                    'Analyze selected tables',
                ))
                . '</button>';
    }
    echo '</form>';
}

/**
 * Render the complete table-centered schema and policy inventory.
 *
 * @param array<string, array<string, mixed>> $tables Inventory tables.
 * @return void Outputs the collapsed inventory and its per-table details.
 */
function view_render_admin_database_inventory_panel(array $tables): void
{
    echo '<section class="ui-surface ui-surface--translucent admin-database-inventory-panel">';
    $inventorySummary = t(
        'admin.database_maintenance.discovered_tables',
        'Discovered tables ({count})',
        ['count' => count($tables)],
    );
    echo
        '<details class="admin-database-inventory-list ui-disclosure"><summary class="ui-disclosure__summary">'
            . e($inventorySummary)
            . '</summary><div class="admin-database-inventory-items ui-disclosure__body" role="region" tabindex="0" aria-label="'
            . e($inventorySummary)
            . '">';

    foreach ($tables as $tableName => $table) {
        echo
            '<details class="admin-database-table-detail ui-disclosure"><summary class="ui-disclosure__summary"><code>'
                . e((string) $tableName)
                . '</code> <span>'
                . e((string) ($table['category'] ?? ''))
                . '</span><small>'
                . e(number_format((int) ($table['estimated_rows'] ?? 0)))
                . ' rows · '
                . e(format_bytes((int) ($table['total_bytes'] ?? 0)))
                . '</small></summary><div class="ui-disclosure__body admin-database-table-body">';
        echo '<div class="admin-storage-facts">';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.engine', 'Engine'))
                . '</strong> '
                . e((string) ($table['engine'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.charset', 'Charset'))
                . '</strong> '
                . e((string) ($table['charset'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.collation', 'Collation'))
                . '</strong> '
                . e((string) ($table['collation'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t(
                    'admin.database_maintenance.auto_increment',
                    'Auto increment',
                ))
                . '</strong> '
                . e((string) ($table['auto_increment'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.data_size', 'Data'))
                . '</strong> '
                . e(format_bytes((int) ($table['data_bytes'] ?? 0)))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.index_size', 'Indexes'))
                . '</strong> '
                . e(format_bytes((int) ($table['index_bytes'] ?? 0)))
                . '</span>';
        echo
            '<span><strong>'
                . e(t(
                    'admin.database_maintenance.data_free',
                    'Engine data_free',
                ))
                . '</strong> '
                . e(format_bytes(
                    (int) ($table['reclaimable_bytes_estimate'] ?? 0),
                ))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.created_at', 'Created'))
                . '</strong> '
                . e((string) ($table['created_at'] ?? ''))
                . '</span>';
        echo
            '<span><strong>'
                . e(t('admin.database_maintenance.updated_at', 'Updated'))
                . '</strong> '
                . e((string) ($table['updated_at'] ?? ''))
                . '</span>';
        echo '</div>';

        $policy = (array) ($table['policy'] ?? []);
        echo '<dl class="admin-database-policy-list">';
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.owner', 'Owner/parent'),
            (string) ($policy['owner'] ?? ''),
        );
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.orphan_rule', 'Safe orphan rule'),
            (string) ($policy['orphan_rule'] ?? ''),
        );
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.retention_rule', 'Retention rule'),
            (string) ($policy['retention_rule'] ?? ''),
        );
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.duplicate_rule', 'Duplicate rule'),
            (string) ($policy['duplicate_rule'] ?? ''),
        );
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.protected_rule', 'Protected data'),
            (string) ($policy['protected_rule'] ?? ''),
        );
        view_render_admin_database_policy_item(
            t('admin.database_maintenance.cleanup_mode', 'Cleanup mode'),
            (string) ($policy['cleanup_mode'] ?? 'disabled'),
        );
        view_render_admin_database_policy_item(
            t(
                'admin.database_maintenance.physical_optimization',
                'Physical optimization',
            ),
            (string) ($policy['physical_optimization'] ?? 'manual'),
        );
        echo '</dl>';

        echo
            '<div class="table-wrap" tabindex="0" role="region" aria-label="' . e((string) $tableName) . '"><table class="ui-table"><thead><tr class="ui-table__row"><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.column', 'Column'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.type', 'Type'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t(
                    'admin.database_maintenance.null_default',
                    'NULL/default',
                ))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t('admin.database_maintenance.extra', 'Extra'))
                . '</th><th class="ui-table__heading" scope="col">'
                . e(t(
                    'admin.database_maintenance.migration_history',
                    'Migration history',
                ))
                . '</th><th class="ui-table__heading ui-table__numeric" scope="col">'
                . e(t(
                    'admin.database_maintenance.code_references',
                    'Code / SQL refs',
                ))
                . '</th></tr></thead><tbody>';
        foreach ((array) ($table['columns'] ?? []) as $column) {
            $default = array_key_exists('default', $column)
            && $column['default'] !== null
                ? (string) $column['default']
                : 'NULL';
            $columnMigration = (array) ($column['migration_audit'] ?? []);
            $migrationText = 'added: '
            . implode(
                ', ',
                (array) ($columnMigration['added_versions'] ?? []),
            );
            if ((array) ($columnMigration['dropped_versions'] ?? []) !== []) {
                $migrationText .= '; dropped: '
                . implode(
                    ', ',
                    (array) $columnMigration['dropped_versions'],
                );
            }
            echo
                '<tr class="ui-table__row"><th class="ui-table__row-heading" scope="row"><code>'
                    . e((string) ($column['name'] ?? ''))
                    . '</code></th><td class="ui-table__cell">'
                    . e(
                        (string) (
                            $column['column_type']
                            ?? $column['data_type']
                            ?? ''
                        ),
                    )
                    . '</td><td class="ui-table__cell">'
                    . (!empty($column['nullable']) ? 'NULL' : 'NOT NULL')
                    . ' / '
                    . e($default)
                    . '</td><td class="ui-table__cell">'
                    . e((string) ($column['extra'] ?? ''))
                    . '</td><td class="ui-table__cell">'
                    . e($migrationText)
                    . '</td><td class="ui-table__cell ui-table__numeric">'
                    . e(number_format(count(
                        (array) ($column['code_reference_files'] ?? []),
                    )))
                    . ' / '
                    . e(number_format(count(
                        (array) (
                            $column['production_sql_reference_files'] ?? []
                        ),
                    )))
                    . ' prod SQL</td></tr>';
        }
        echo '</tbody></table></div>';

        $historicalAbsent = (array) (
            $table['historical_columns_absent_from_current_schema'] ?? []
        );
        if ($historicalAbsent !== []) {
            echo
                '<details class="ui-disclosure"><summary class="ui-disclosure__summary">'
                    . e(t(
                        'admin.database_maintenance.historical_absent_columns',
                        'Historical columns absent from the current schema',
                    ))
                    . '</summary><ul class="ui-disclosure__body">';
            foreach ($historicalAbsent as $columnName => $history) {
                echo
                    '<li><code>'
                        . e((string) $columnName)
                        . '</code>: '
                        . e(
                            'added '
                                . implode(
                                    ', ',
                                    (array) ($history['added_versions'] ?? []),
                                )
                                . '; dropped '
                                . implode(
                                    ', ',
                                    (array) (
                                        $history['dropped_versions'] ?? []
                                    ),
                                )
                                . '; current code references '
                                . count(
                                    (array) (
                                        $history['current_code_reference_files']
                                        ?? []
                                    ),
                                )
                                . '; production SQL references '
                                . count(
                                    (array) (
                                        $history['production_sql_reference_files']
                                        ?? []
                                    ),
                                ),
                        )
                        . '</li>';
            }
            echo '</ul></details>';
        }

        echo
            '<p class="muted"><strong>'
                . e(t('admin.database_maintenance.primary_key', 'Primary key'))
                . ':</strong> '
                . e(view_admin_database_index_columns(
                    (array) ($table['primary_key'] ?? []),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t('admin.database_maintenance.unique_keys', 'Unique keys'))
                . ':</strong> '
                . e(implode(
                    ', ',
                    array_keys((array) ($table['unique_keys'] ?? [])),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.secondary_indexes',
                    'Secondary indexes',
                ))
                . ':</strong> '
                . e(implode(
                    ', ',
                    array_keys((array) ($table['secondary_indexes'] ?? [])),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.foreign_keys',
                    'Foreign keys',
                ))
                . ':</strong> '
                . e(view_admin_database_foreign_key_summary(
                    (array) ($table['foreign_keys'] ?? []),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.text_blob_json',
                    'Text/BLOB/JSON columns',
                ))
                . ':</strong> '
                . e(implode(
                    ', ',
                    (array) ($table['text_blob_json_columns'] ?? []),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.enum_set',
                    'ENUM/SET definitions',
                ))
                . ':</strong> '
                . e(view_admin_database_enum_set_summary(
                    (array) ($table['enum_set_columns'] ?? []),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.migrations',
                    'Migration versions',
                ))
                . ':</strong> '
                . e(implode(
                    ', ',
                    (array) ($table['migration_audit']['versions'] ?? []),
                ))
                . '<br>';
        echo
            '<strong>'
                . e(t(
                    'admin.database_maintenance.code_references',
                    'Code reference files',
                ))
                . ':</strong> '
                . e((string) count(
                    (array) ($table['code_reference_files'] ?? []),
                ))
                . '; production SQL '
                . e((string) count(
                    (array) ($table['production_sql_reference_files'] ?? []),
                ))
                . '; test SQL '
                . e((string) count(
                    (array) ($table['test_sql_reference_files'] ?? []),
                ))
                . '</p>';
        echo '</div></details>';
    }
    echo '</div></details></section>';
}

/**
 * Render one table policy definition item.
 *
 * @param string $term Policy term shown in the definition list.
 * @param string $description Explanation of the policy term.
 * @return void Emits one escaped definition-list item.
 */
function view_render_admin_database_policy_item(
    string $term,
    string $description,
): void {
    echo '<div><dt>' . e($term) . '</dt><dd>' . e($description) . '</dd></div>';
}

/**
 * Format foreign-key ownership and delete rules.
 *
 * @param array<string, array<string, mixed>> $foreignKeys Foreign keys.
 * @return string Comma-separated foreign-key names, source-to-target columns and delete rules.
 */
function view_admin_database_foreign_key_summary(array $foreignKeys): string
{
    $summaries = [];
    foreach ($foreignKeys as $name => $foreignKey) {
        $columns = [];
        foreach ((array) ($foreignKey['columns'] ?? []) as $column) {
            $columns[] =
                (string) ($column['column'] ?? '')
                . ' -> '
                . (string) ($foreignKey['referenced_table'] ?? '')
                . '.'
                . (string) ($column['referenced_column'] ?? '');
        }
        $summaries[] =
            (string) $name
            . ' ['
            . implode(', ', $columns)
            . '; delete '
            . (string) ($foreignKey['delete_rule'] ?? '')
            . ']';
    }
    return implode(', ', $summaries);
}

/**
 * Format ENUM and SET definitions.
 *
 * @param array<string, string> $definitions Definitions keyed by column.
 * @return string Comma-separated column names and database definitions.
 */
function view_admin_database_enum_set_summary(array $definitions): string
{
    $summaries = [];
    foreach ($definitions as $columnName => $definition) {
        $summaries[] = (string) $columnName . ': ' . (string) $definition;
    }
    return implode(', ', $summaries);
}

/**
 * Format primary-key/index column rows.
 *
 * @param array<int, array<string, mixed>> $columns Columns.
 * @return string Comma-separated nonempty column names in their supplied order.
 */
function view_admin_database_index_columns(array $columns): string
{
    $names = [];
    foreach ($columns as $column) {
        $name = trim((string) ($column['name'] ?? $column['column'] ?? ''));
        if ($name !== '') {
            $names[] = $name;
        }
    }
    return implode(', ', $names);
}
