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
 *   2026-08-10
 */

declare(strict_types=1);

require_once __DIR__ . '/support/php_source.php';

use function Gallery\Controllers\admin_log_archive_activity_view_model;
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
