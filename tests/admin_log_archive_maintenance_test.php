<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_log_archive_maintenance_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies the Admin log daily filesystem archive model and its maintenance safety contract.
 *
 * Responsibilities:
 *   - Validate supported live-retention choices and complete-day boundaries
 *   - Confirm daily ZIP naming and immutable filesystem layout
 *   - Confirm archive creation is streamed, verified, and published before DB cleanup
 *   - Confirm authenticated Admin page loads use a lightweight 24-hour request counter and lock
 *   - Confirm the Admin Logs page exposes retention, manual maintenance, and archive-file actions
 *   - Render and verify collapsed maintenance diagnostics, evidence and authorized controls
 *   - Confirm archive browsing has a passive refresh path and manual deletion requires consent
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

require_once __DIR__ . '/support/php_source.php';

use function Gallery\Controllers\admin_log_archive_activity_view_model;
use function Gallery\Views\view_render_admin_log_archive_policy;
use function Gallery\Views\view_render_admin_log_archive_policy_diagnostics;
use function Gallery\Views\view_render_admin_log_archive_segment_picker;
use function Gallery\Services\admin_log_archive_day_bounds;
use function Gallery\Services\admin_log_archive_catalog_current;
use function Gallery\Services\admin_log_archive_catalog_empty;
use function Gallery\Services\admin_log_archive_catalog_summary;
use function Gallery\Services\admin_log_archive_file_name;
use function Gallery\Services\admin_log_archive_normalize_retention_days;
use function Gallery\Services\admin_log_archive_retention_options;
use function Gallery\Services\admin_log_archive_valid_date;
use function Gallery\Services\admin_log_archive_write_bounded_fragment;
use const Gallery\Services\ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES;

require_once __DIR__ . '/../app/services/logs.php';
require_once __DIR__ . '/../app/services/admin_log_archives.php';
require_once __DIR__ . '/../app/controllers/admin_logs.php';
require_once __DIR__ . '/../app/helpers_request.php';
require_once __DIR__ . '/../app/views/admin_ui.php';
require_once __DIR__ . '/../app/views/admin_log_archive_policy.php';

/**
 * Throw when an Admin log archive maintenance expectation fails.
 *
 * @param bool $condition Condition value.
 * @param string $label Assertion label.
 * @return void Throws when the archive-maintenance expectation is false.
 */
function assert_admin_log_archive_maintenance(
    bool $condition,
    string $label,
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$archiveServiceSource = (string) file_get_contents(__DIR__
    . '/../app/services/admin_log_archives.php');
$archiveModelSource = (string) file_get_contents(__DIR__
    . '/../app/models/admin_log_archives.php');
$archiveSchedulerSource = (string) file_get_contents(__DIR__
    . '/../app/services/admin_log_archive_scheduler.php');
$archiveJobSource = (string) file_get_contents(__DIR__
    . '/../app/services/admin_log_archive_jobs.php');
$controllerSource = (string) file_get_contents(__DIR__
    . '/../app/controllers/admin_logs.php');
$viewSource = (string) file_get_contents(__DIR__
    . '/../app/views/admin_logs.php');
$policyViewSource = (string) file_get_contents(__DIR__ . '/../app/views/admin_log_archive_policy.php');
$presentationSource = $controllerSource . "\n" . $viewSource . "\n" . $policyViewSource;
$bootstrapSource =
    (string) file_get_contents(__DIR__ . '/../app/bootstrap.php')
    . (string) file_get_contents(__DIR__ . '/../app/bootstrap/maintenance.php')
    . (string) file_get_contents(__DIR__ . '/../app/bootstrap/dispatch.php');
$servicesSource = (string) file_get_contents(__DIR__ . '/../app/services.php');
$siteMaintenanceSource = (string) file_get_contents(__DIR__
    . '/../app/services/site_maintenance.php');
$schedulerTriggerSource = (string) file_get_contents(__DIR__
    . '/../app/services/request_scheduler_trigger.php');
$schedulerExecutionSource = (string) file_get_contents(__DIR__
    . '/../app/services/request_scheduler/execution.php');
$siteMaintenanceViewSource = (string) file_get_contents(__DIR__
    . '/../app/views/admin_dashboard_sections.php');
$archiveHtaccess = (string) file_get_contents(__DIR__
    . '/../data/admin-log-archives/.htaccess');
$databaseMaintenanceSource = (string) file_get_contents(__DIR__
    . '/../app/services/database_maintenance.php');

assert_admin_log_archive_maintenance(
    admin_log_archive_retention_options() === [2, 7, 30, 90, 0],
    'Admin log retention choices must be 2, 7, 30, 90 days, and Forever.',
);
$workStream = tmpfile();
assert_admin_log_archive_maintenance(is_resource($workStream), 'Could not open private archive budget fixture.');
try {
    fseek($workStream, ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES - 1);
    admin_log_archive_write_bounded_fragment($workStream, 'a');
    $budgetRefused = false;
    try {
        admin_log_archive_write_bounded_fragment($workStream, 'b');
    } catch (RuntimeException) {
        $budgetRefused = true;
    }
    assert_admin_log_archive_maintenance(
        $budgetRefused && ftell($workStream) === ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES,
        'Archive payload writes must stop at the storage budget.',
    );
} finally {
    fclose($workStream);
}
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(2) === 2,
    'Two-day retention must be supported.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(7) === 7,
    'Seven-day retention must be supported.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(30) === 30,
    'Thirty-day retention must be supported and remain the default.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(90) === 90,
    'Ninety-day retention must be supported.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(0) === 0,
    'Forever must disable automatic archiving.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_normalize_retention_days(14) === 30,
    'Unsupported retention values must fall back to 30 days.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_valid_date('2026-08-10'),
    'Canonical archive dates must validate.',
);
assert_admin_log_archive_maintenance(
    !admin_log_archive_valid_date('2026-02-30'),
    'Impossible calendar dates must be rejected.',
);
assert_admin_log_archive_maintenance(
    admin_log_archive_file_name('2026-08-10') === 'admin-logs-2026-08-10.zip',
    'Daily archive ZIP filenames must expose their calendar date.',
);
$bounds = admin_log_archive_day_bounds('2026-08-10');
assert_admin_log_archive_maintenance(
    $bounds === [
        'start' => '2026-08-10 00:00:00',
        'end' => '2026-08-11 00:00:00',
    ],
    'One archive must cover exactly one completed local calendar day.',
);

$emptyCatalog = admin_log_archive_catalog_empty();
$confirmedEmpty = admin_log_archive_catalog_summary(admin_log_archive_catalog_current([
    'catalog' => $emptyCatalog,
]));
assert_admin_log_archive_maintenance(
    $confirmedEmpty['state'] === 'complete'
        && $confirmedEmpty['unique_days'] === 0
        && $confirmedEmpty['zip_bytes'] === 0,
    'A verified empty catalog must report confirmed zero days and ZIP bytes.',
);
$damagedCatalog = array_replace($emptyCatalog, ['observed_zip_bytes' => 'unknown']);
foreach ([
    [],
    ['catalog' => $damagedCatalog],
    ['catalog' => $emptyCatalog, 'completed_archive_cleanup' => ['removed_files' => 1]],
] as $unconfirmedState) {
    $summary = admin_log_archive_catalog_summary(admin_log_archive_catalog_current($unconfirmedState));
    assert_admin_log_archive_maintenance(
        $summary['state'] === 'unknown'
            && $summary['unique_days'] === null
            && $summary['zip_bytes'] === null,
        'Absent, invalid or superseded catalog evidence must remain unknown.',
    );
}

$policy = ['settings' => ['live_retention_days' => 7, 'processing_mode' => 'archive']];
$firstCheck = admin_log_archive_activity_view_model(['zip_available' => true], $policy);
$caughtUp = admin_log_archive_activity_view_model([
    'zip_available' => true,
    'last_result' => ['ok' => true, 'reason' => 'caught_up'],
], $policy);
$unavailable = admin_log_archive_activity_view_model([
    'zip_available' => true,
    'last_result' => ['ok' => false, 'reason' => 'schema_unavailable'],
], $policy);
$nextCheck = strtotime('tomorrow noon');
$scheduled = admin_log_archive_activity_view_model([
    'zip_available' => true,
    'next_run_at' => $nextCheck,
    'last_result' => ['ok' => true, 'reason' => 'previous_attempt_cooldown', 'has_more' => true],
], $policy);
assert_admin_log_archive_maintenance(
    $firstCheck['label'] === 'First automatic check pending'
        && $scheduled['label'] === 'Next automatic check ' . date('Y-m-d H:i', $nextCheck)
        && $caughtUp['label'] === 'Up to date'
        && $unavailable['label'] === 'Needs attention'
        && str_contains($unavailable['note'], 'Check database health'),
    'The archive overview must distinguish an unobserved schedule, a finished cycle and an actionable problem.',
);

$diagnosticViewModel = [
    'action_url' => 'index.php?page=admin_log_archive_maintenance',
    'csrf_html' => '<input type="hidden" name="csrf_token" value="test-token">',
    'run_effect' => 'Uses the saved policy and performs one bounded step.',
    'status' => [
        'archive_state' => 'running',
        'backlog_rows' => 0,
        'archive_phase_summary' => 'verifying <checkpoint>',
        'archive_phase_raw' => 'archive_verify <raw-reason>',
        'archive_last_progress_at' => null,
        'archive_last_published_at' => '2026-12-09 12:34:56 UTC',
        'archive_published_date' => '',
        'archive_next_run_at' => 0,
        'archive_retry_message' => 'The saved checkpoint remains available.',
        'cleanup_phase' => 'complete',
        'last_cleanup_at' => null,
        'confirmed_removed_files' => 0,
        'confirmed_removed_bytes' => 0,
        'cleanup_next_scan_at' => 0,
        'phase' => 'verifying <raw-job>',
        'job_progress' => [
            'confirmed_rows' => 0,
            'total_rows' => 23,
            'verified_rows' => 17,
            'reconciled_rows' => 0,
        ],
        'temporary_inventory_state' => 'partial',
        'inventory_state' => 'complete',
        'active_work_bytes' => 0,
        'orphan_work_bytes' => 0,
        'unknown_bytes' => null,
        'eligible_bytes' => 0,
        'cleanup_last_attempt_at' => '2026-12-09 12:30:00 UTC',
        'cleanup_last_progress_at' => null,
        'cleanup_retry_reason' => 'permission_denied',
        'completed_zip_count' => 2,
        'expired_archives_removed' => 0,
        'expired_archive_bytes_removed' => 0,
        'next_check_at' => 0,
    ],
    'plan_parts' => [[
        'label' => '2026-12-09, part 2',
        'view_url' => '/admin_logs?archive_part=2&kind=html',
        'download_url' => '/admin_logs?archive_part=2&download=1',
        'browse_url' => '/admin_logs?archive_date=2026-12-09',
        'part_count' => 3,
    ]],
    'labels' => [
        'diagnostics' => 'Advanced maintenance diagnostics',
        'evidence_troubleshooting' => 'Evidence and troubleshooting',
        'run_cleanup' => 'Run maintenance step',
        'unknown' => 'Unknown',
        'archive_state' => 'Archive state',
        'backlog_rows' => 'Eligible live-log backlog',
        'archive_phase' => 'Archive progress',
        'raw_archive_phase' => 'Stored archive phase',
        'archive_last_progress_at' => 'Last archive progress',
        'archive_last_published_at' => 'Last archive publication',
        'archive_published_date' => 'Last published date',
        'archive_next_run_at' => 'Next archive run',
        'cleanup_phase' => 'Temporary inventory phase',
        'last_cleanup_at' => 'Last successful cleanup',
        'confirmed_removed_files' => 'Temporary files removed',
        'confirmed_removed_bytes' => 'Temporary bytes removed',
        'cleanup_next_scan_at' => 'Next inventory scan',
        'stored_job_phase' => 'Persisted job phase',
        'prepared_prefix' => 'Prepared rows',
        'total_rows' => 'Total rows',
        'verified_prefix' => 'Verified rows',
        'reconciled_prefix' => 'Reconciled rows',
        'rows' => 'rows',
        'temporary_inventory_state' => 'Temporary inventory status',
        'archive_catalog_status' => 'Archive catalog status',
        'active_work_bytes' => 'Active work bytes',
        'orphan_work_bytes' => 'Orphan work bytes',
        'unknown_bytes' => 'Unknown bytes',
        'eligible_bytes' => 'Eligible bytes',
        'cleanup_last_attempt_at' => 'Last inventory attempt',
        'cleanup_last_progress_at' => 'Last inventory progress',
        'cleanup_retry_reason' => 'Inventory retry reason',
        'completed_zip_count' => 'Completed ZIPs observed',
        'expired_archives_removed' => 'Archives removed by expiry',
        'expired_archive_bytes_removed' => 'Archive bytes removed by expiry',
        'next_check_at' => 'Next scheduled check',
        'view_part' => 'View',
        'download_part' => 'Download',
        'browse_segments' => 'Browse segments',
    ],
];
ob_start();
view_render_admin_log_archive_policy_diagnostics($diagnosticViewModel);
$diagnosticHtml = (string) ob_get_clean();
$diagnosticSummary = strpos(
    $diagnosticHtml,
    '<details class="admin-log-archive-diagnostics ui-disclosure"><summary class="ui-disclosure__summary">Advanced maintenance diagnostics</summary>',
);
$evidenceSummary = strpos(
    $diagnosticHtml,
    '<details class="admin-log-archive-evidence ui-disclosure ui-disclosure--flat"><summary class="ui-disclosure__summary">Evidence and troubleshooting</summary>',
);
$evidenceClose = $evidenceSummary === false
    ? false
    : strpos($diagnosticHtml, '</details>', $evidenceSummary);
$outerClose = strrpos($diagnosticHtml, '</details>');
$escapedActionUrl = htmlspecialchars(
    $diagnosticViewModel['action_url'],
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8',
);
$runAction = '<form method="post" action="' . $escapedActionUrl
    . '" class="admin-log-archive-policy-run-form">';
assert_admin_log_archive_maintenance(
    $diagnosticSummary !== false
        && $evidenceSummary !== false
        && $evidenceClose !== false
        && $outerClose !== false
        && $evidenceClose < $outerClose
        && strpos($diagnosticHtml, 'verifying &lt;checkpoint&gt;') > $diagnosticSummary
        && strpos($diagnosticHtml, 'archive_verify &lt;raw-reason&gt;') > $evidenceSummary
        && strpos($diagnosticHtml, 'verifying &lt;raw-job&gt;') > $evidenceSummary
        && str_contains($diagnosticHtml, 'class="admin-log-archive-state-chip ui-chip-badge"'),
    'Technical archive status and raw job detail must remain escaped inside collapsed diagnostics disclosures.',
);
$diagnosticDataChecks = [
    'backlog' => str_contains($diagnosticHtml, '<dt>Eligible live-log backlog</dt><dd>0</dd>'),
    'prepared' => str_contains($diagnosticHtml, '<dt>Prepared rows</dt><dd>0 rows</dd>'),
    'total' => str_contains($diagnosticHtml, '<dt>Total rows</dt><dd>23 rows</dd>'),
    'verified' => str_contains($diagnosticHtml, '<dt>Verified rows</dt><dd>17 rows</dd>'),
    'reconciled' => str_contains($diagnosticHtml, '<dt>Reconciled rows</dt><dd>0 rows</dd>'),
    'unknown_bytes' => str_contains($diagnosticHtml, '<dt>Unknown bytes</dt><dd><span class="admin-log-archive-value-unavailable">Unknown</span></dd>'),
    'missing_progress' => str_contains($diagnosticHtml, '<dt>Last archive progress</dt><dd><span class="admin-log-archive-value-unavailable">Unknown</span></dd>'),
    'missing_date' => str_contains($diagnosticHtml, '<dt>Last published date</dt><dd><span class="admin-log-archive-value-unavailable">Unknown</span></dd>'),
    'raw_reason' => str_contains($diagnosticHtml, '<dt>Inventory retry reason</dt><dd>permission_denied</dd>'),
    'catalog' => str_contains($diagnosticHtml, '<dt>Archive catalog status</dt><dd>complete</dd>'),
];
assert_admin_log_archive_maintenance(
    !in_array(false, $diagnosticDataChecks, true),
    'Diagnostics must preserve numeric, zero and missing values: '
        . implode(', ', array_keys(array_filter(
            $diagnosticDataChecks,
            static fn (bool $passed): bool => !$passed,
        ))),
);
assert_admin_log_archive_maintenance(
    str_contains($diagnosticHtml, $runAction)
        && str_contains($diagnosticHtml, 'name="archive_action" value="run_now"')
        && str_contains($diagnosticHtml, 'name="csrf_token" value="test-token"')
        && str_contains($diagnosticHtml, 'Uses the saved policy and performs one bounded step.')
        && str_contains($diagnosticHtml, 'href="/admin_logs?archive_part=2&amp;kind=html"')
        && str_contains($diagnosticHtml, 'href="/admin_logs?archive_part=2&amp;download=1"')
        && str_contains($diagnosticHtml, 'href="/admin_logs?archive_date=2026-12-09"')
        && !str_contains($diagnosticHtml, 'aria-busy')
        && !str_contains($diagnosticHtml, 'data-archive-activity')
        && !str_contains($diagnosticHtml, ' disabled'),
    'Diagnostics must retain the exact authorized run form, policy effect and segment links without implying active work.',
);

$editorModel = $diagnosticViewModel + [
    'settings' => [
        'live_retention_days' => 7,
        'archive_cleanup_enabled' => true,
    ],
    'live_retention_options' => [
        ['value' => '7', 'label' => '7 days'],
        ['value' => '30', 'label' => '30 days'],
    ],
];
ob_start();
view_render_admin_log_archive_policy($editorModel, false);
$editorHtml = (string) ob_get_clean();
assert_admin_log_archive_maintenance(
    str_contains($editorHtml, '<details class="admin-log-archive-policy-editor ui-disclosure" data-admin-log-policy-editor>')
        && str_contains($editorHtml, 'method="post" action="' . $escapedActionUrl . '"')
        && str_contains($editorHtml, 'class="admin-log-archive-policy-form ui-disclosure__body"')
        && str_contains($editorHtml, 'name="archive_action" value="save_retention"')
        && str_contains($editorHtml, 'name="csrf_token" value="test-token"')
        && str_contains($editorHtml, 'for="admin-log-retention_days"')
        && str_contains($editorHtml, 'class="ui-field__control" id="admin-log-retention_days" name="retention_days"')
        && str_contains($editorHtml, '<option value="7" selected>7 days</option>')
        && str_contains($editorHtml, 'name="archive_cleanup_enabled" value="1" checked')
        && str_contains($editorHtml, 'type="checkbox" name="confirm_direct_delete" value="1"'),
    'The collapsed policy must retain labelled controls, the saved native state, authorized save and explicit deletion consent.',
);
ob_start();
view_render_admin_log_archive_policy($editorModel + ['editing' => true], false);
$reopenedEditorHtml = (string) ob_get_clean();
assert_admin_log_archive_maintenance(
    str_contains($reopenedEditorHtml, 'data-admin-log-policy-editor open>'),
    'A returned policy form must retain the requested open editor state.',
);

ob_start();
view_render_admin_log_archive_segment_picker([
    'date' => '2026-12-09',
    'kind' => 'json',
    'segment_count' => 3,
    'view_action' => '/index.php/admin_log_archive_view',
    'download_action' => '/index.php/admin_log_archive_download',
]);
$segmentPickerHtml = (string) ob_get_clean();
assert_admin_log_archive_maintenance(
    str_contains($segmentPickerHtml, 'class="ui-surface admin-log-archive-segment-picker"')
        && str_contains($segmentPickerHtml, '<form method="get" action="/index.php/admin_log_archive_view">')
        && str_contains($segmentPickerHtml, '<form method="get" action="/index.php/admin_log_archive_download">')
        && str_contains($segmentPickerHtml, '<option value="json" selected>JSON data</option>')
        && str_contains($segmentPickerHtml, 'for="admin-log-archive-view-part"')
        && str_contains($segmentPickerHtml, 'for="admin-log-archive-download-part"')
        && substr_count($segmentPickerHtml, 'type="number" name="part" min="1" max="3" value="1" required') === 2,
    'The native segment picker must label and bound the part independently for its view and download forms.',
);

assert_admin_log_archive_maintenance(
    php_source_contains(
        $servicesSource,
        "require_once __DIR__ . '/services/admin_log_archives.php';",
    ),
    'The Admin log archive service must load after the existing log service.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $archiveServiceSource,
        "'json_file' => 'admin-logs-' . (string) (\$snapshot['date'] ?? '') . '.json'",
    )
        && php_source_contains(
            $archiveServiceSource,
            "'html_file' => 'admin-logs-' . (string) (\$snapshot['date'] ?? '') . '.html'",
        )
        && php_source_contains($archiveServiceSource, "'json_sha256'")
        && php_source_contains($archiveServiceSource, "'html_sha256'"),
    'Each daily ZIP must carry canonical JSON, static HTML, and manifest checksums.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $archiveServiceSource,
        'admin_log_archive_row_batch($snapshot, $afterId, ADMIN_LOG_ARCHIVE_ROW_BATCH_SIZE)',
    )
        && php_source_contains($archiveServiceSource, "admin_log_archive_write_bounded_fragment(\$jsonHandle")
        && php_source_contains(
            $archiveServiceSource,
            'admin_log_archive_write_html_entry($htmlHandle, $normalized, $written)',
        ),
    'Daily archive generation must stream bounded DB batches directly to files.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $archiveServiceSource,
        'admin_log_archive_verify_file($zipPath, $date)',
    )
        && php_source_contains(
            $archiveServiceSource,
            "if (!@rename(\$zipPath, \$finalPath))",
        )
        && php_source_contains(
            $archiveServiceSource,
            'admin_log_archive_delete_verified_rows($manifest, $deadline)',
        ),
    'Legacy ZIP publication and reconciliation must still verify archive content.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($archiveSchedulerSource, 'admin_log_archive_job_published_index($date)')
        && php_source_contains($archiveSchedulerSource, 'admin_log_archive_job_delete_published_segment($date, $part)')
        && php_source_contains($archiveJobSource, 'admin_log_archive_job_verify_published_segment($date, $segmentNumber)'),
    'Segment reconciliation must work from a published, individually verified archive.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($archiveModelSource, 'DELETE FROM admin_logs WHERE id IN (')
        && php_source_contains(
            $archiveModelSource,
            'AND created_at >= ? AND created_at < ?',
        )
        && !php_source_contains(
            $archiveModelSource,
            'DELETE FROM admin_logs WHERE created_at >= ? AND created_at < ? AND id >= ? AND id <= ?',
        )
        && php_source_contains(
            $archiveServiceSource,
            'ADMIN_LOG_ARCHIVE_DELETE_BATCH_SIZE',
        )
        && php_source_contains(
            $archiveServiceSource,
            'admin_log_archive_model_delete_verified_ids_batch(',
        )
        && php_source_contains(
            $archiveServiceSource,
            'admin_log_archive_legacy_verified_ids($path, $currentManifest)',
        )
        && php_source_contains(
            $archiveServiceSource,
            "'remaining_live_rows' => !empty(\$cleanup['remaining_live_rows'])",
        ),
    'Legacy ZIP cleanup must verify and delete explicit archive IDs in bounded date-scoped batches.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $archiveServiceSource,
        'admin_log_archive_reconcile_existing($date, $deadline)',
    )
        && php_source_contains(
            $archiveServiceSource,
            "'safe_reason' => 'legacy_archive_verification_failed'",
        )
        && php_source_contains(
            $archiveServiceSource,
            "'archive_reused' => true",
        )
        && php_source_contains(
            $archiveServiceSource,
            "'cleanup_complete' => !empty(\$cleanup['complete'])",
        ),
    'An existing ZIP must be verified and reconciled after interrupted cleanup instead of overwritten.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($archiveServiceSource, 'LOCK_EX | LOCK_NB')
        && php_source_contains(
            $archiveServiceSource,
            'ADMIN_LOG_ARCHIVE_INTERVAL_SECONDS = 86400',
        )
        && php_source_contains(
            $archiveServiceSource,
            'ADMIN_LOG_ARCHIVE_BACKLOG_RETRY_SECONDS = 60',
        ),
    'Automatic archive maintenance must use a non-blocking cross-request lock and lightweight daily/backlog counter.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $bootstrapSource,
        '\\Gallery\\Services\\request_scheduler_register_visit($page, request_method(),',
    )
        && !php_source_contains(
            $bootstrapSource,
            'admin_log_archive_register_request_trigger($page, $kernel',
        )
        && php_source_contains($schedulerTriggerSource, 'register_shutdown_function')
        && php_source_contains(
            $schedulerExecutionSource,
            "admin_log_archive_maintenance_run(['source' => 'request_scheduler', 'force' => \$force,",
        )
        && php_source_contains($archiveServiceSource, "['admin', 'admin_logs']")
        && php_source_contains($archiveServiceSource, 'register_shutdown_function'),
    'One successful-response scheduler hook must replace the independent archive hook, delegate to the existing guarded owner, and retain the legacy Admin-only adapter.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($bootstrapSource, "'admin_log_archive_maintenance' =>")
        && php_source_contains($bootstrapSource, "'admin_log_archive_view' =>")
        && php_source_contains($bootstrapSource, "'admin_log_archive_download' =>"),
    'Admin archive maintenance, view, and ZIP download endpoints must be routed.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($presentationSource, 'Run maintenance step')
        && php_source_contains($presentationSource, 'Keep live logs')
        && php_source_contains($presentationSource, 'View HTML')
        && php_source_contains($presentationSource, 'View JSON')
        && php_source_contains($presentationSource, 'Download ZIP')
        && php_source_contains(
            $presentationSource,
            'name="action" value="delete_archive"',
        ),
    'Admin Logs must expose retention, force-run, view, download, and manual archive deletion controls.',
);
assert_admin_log_archive_maintenance(
    php_source_contains($controllerSource, "'ajax' => 'archive_status'")
        && php_source_contains($bootstrapSource, "isset(\$_GET['ajax'])")
        && php_source_contains($controllerSource, 'admin_log_archive_catalog_refresh()')
        && php_source_contains($controllerSource, "header('Cache-Control: private, no-store');")
        && php_source_contains($controllerSource, "(\$_POST['confirm_archive_delete'] ?? null) !== '1'")
        && strpos($controllerSource, 'confirm_archive_delete') < strpos(
            $controllerSource,
            'admin_log_archive_delete_file($date)',
        )
        && str_contains($viewSource, 'name="confirm_archive_delete"'),
    'Archive refresh must be a passive private read and permanent deletion must require explicit consent.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $controllerSource,
        'function render_admin_log_section_tabs(string $activeSection): void',
    )
        && php_source_contains(
            $controllerSource,
            "admin_log_english_t('admin.logs.section_logs', 'Logs')",
        )
        && php_source_contains(
            $controllerSource,
            "admin_log_english_t('admin.logs.section_maintenance', 'Maintenance & archives')",
        )
        && php_source_contains($controllerSource, 'if ($section === \'maintenance\')'),
    'Admin Logs must separate live browsing from maintenance and archive management with server-backed subtabs.',
);
assert_admin_log_archive_maintenance(
    strpos($controllerSource, 'if ($section === \'maintenance\')') < strpos(
        $controllerSource,
        'admin_log_grouped_count($status, $filters)',
    )
        && php_source_contains(
            $controllerSource,
            "redirect_to(url_for('admin_logs', ['section' => 'maintenance']));",
        ),
    'The Maintenance & archives subtab must bypass live-log queries and maintenance actions must return to that subtab.',
);
assert_admin_log_archive_maintenance(
    !php_source_contains(
        $siteMaintenanceSource,
        'admin_log_cleanup_retention(null, $deadline)',
    )
        && !php_source_contains(
            $siteMaintenanceViewSource,
            'site_maintenance_admin_log_retention_days',
        ),
    'General site maintenance must no longer purge Admin logs or own the retention setting.',
);
assert_admin_log_archive_maintenance(
    substr_count(
        php_source_contract_tokens($archiveServiceSource),
        php_source_contract_tokens(
            '<?php admin_log_archive_delete_file('
        ),
    ) === 1
        && php_source_contains(
            $controllerSource,
            'admin_log_archive_delete_file($date)',
        ),
    'Archive ZIP deletion must exist only as an explicit Admin action, never in automatic maintenance.',
);
assert_admin_log_archive_maintenance(
    str_contains($archiveHtaccess, 'Require all denied'),
    'The archive directory must deny direct Apache access as defense in depth.',
);
assert_admin_log_archive_maintenance(
    php_source_contains(
        $databaseMaintenanceSource,
        'only after a verified daily filesystem ZIP has been created',
    ),
    'Generic database-maintenance policy text must describe the archive-first Admin log contract.',
);

fwrite(STDOUT, "Admin log archive maintenance tests passed.\n");
