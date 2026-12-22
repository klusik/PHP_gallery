<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_log_scaling_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies Admin log large-table safeguards, lazy group loading, streaming exports,
 *   and archive-first retention compatibility.
 *
 * Responsibilities:
 *   - Confirm grouped page queries never attach every raw instance automatically
 *   - Confirm grouped instances are loaded through bounded browser requests
 *   - Confirm complete and grouped exports use bounded streaming batches
 *   - Confirm legacy direct retention cannot delete unarchived Admin logs
 *   - Confirm the scaling migration adds both supporting indexes in one ALTER TABLE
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

use function Gallery\Services\admin_log_normalize_retention_days;

require_once __DIR__ . '/../app/services/logs.php';

/** Throw when an Admin log scaling expectation fails.
 *
 * @param bool $condition Whether the source or retention contract holds.
 * @param string $label Failure context shown when the condition is false.
 * @return void Returns normally when the expectation holds.
 */
function assert_admin_log_scaling(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$serviceSource = (string) file_get_contents(__DIR__
    . '/../app/services/logs.php');
$modelSource = (string) file_get_contents(__DIR__
    . '/../app/models/admin_logs.php');
$controllerSource = (string) file_get_contents(__DIR__
    . '/../app/controllers/admin_logs.php');
$bootstrapSource =
    (string) file_get_contents(__DIR__ . '/../app/bootstrap.php')
    . (string) file_get_contents(__DIR__ . '/../app/bootstrap/dispatch.php');
$maintenanceSource = (string) file_get_contents(__DIR__
    . '/../app/services/site_maintenance.php');
$maintenanceViewSource = (string) file_get_contents(__DIR__
    . '/../app/views/admin_dashboard_sections.php');
$browserSource = (string) file_get_contents(__DIR__
    . '/../public/assets/gallery-modules/admin-logs.js');
$migrationSource = (string) file_get_contents(__DIR__
    . '/../database/migrations/202608100001_admin_log_scaling.php');

assert_admin_log_scaling(
    !php_source_contains(
        $serviceSource,
        'return admin_log_attach_group_members($stmt->fetchAll());',
    ),
    'Grouped Admin log listing must not attach every raw group member to the initial page result.',
);
assert_admin_log_scaling(
    php_source_contains($serviceSource, 'function admin_log_group_member_page(')
        && php_source_contains(
            $serviceSource,
            'admin_log_model_group_member_page($entry, $limit, $offset, $filters, array_keys(admin_log_category_options()), array_keys(admin_log_severity_options()),)',
        )
        && php_source_contains(
            $modelSource,
            'function admin_log_model_group_member_page(',
        )
        && php_source_contains(
            $modelSource,
            "' LIMIT ' . max(1, min(500, \$limit)) . ' OFFSET ' . max(0, \$offset)",
        )
        && php_source_contains(
            $modelSource,
            'admin_log_model_group_export_filter($entry, $filters, $categories, $severities)',
        ),
    'Grouped raw-instance browsing must use a bounded SQL page in the model layer.',
);
assert_admin_log_scaling(
    php_source_contains(
        $controllerSource,
        'function cms_admin_log_group_members(): void',
    )
        && php_source_contains(
            $controllerSource,
            'ADMIN_LOG_GROUP_MEMBER_PAGE_SIZE + 1',
        )
        && php_source_contains($controllerSource, 'admin_log_export_request_filters($_GET)')
        && php_source_contains($bootstrapSource, "'admin_log_group_members' =>"),
    'Lazy grouped-instance loading must have a routed, bounded controller endpoint.',
);
assert_admin_log_scaling(
    str_contains($browserSource, 'data-admin-log-group-members')
        && str_contains(
            $browserSource,
            "url.searchParams.set('offset', String(nextOffset))",
        ),
    'Admin log browser code must request grouped members lazily by bounded offset.',
);
assert_admin_log_scaling(
    php_source_contains(
        $controllerSource,
        'admin_log_create_export_zip_streamed($filePath, \Gallery\Services\ADMIN_LOG_EXPORT_JOB_BATCH_ROWS, $snapshot,)',
    )
        && php_source_contains($serviceSource, 'function admin_log_export_row_batch(')
        && php_source_contains(
            $serviceSource,
            'function admin_log_create_export_zip_streamed(',
        ),
    'The small ZIP path must stream a bounded server snapshot.',
);
assert_admin_log_scaling(
    php_source_contains(
        $controllerSource,
        'admin_log_group_member_export_batch($entry, $beforeCreatedAt, $beforeId, $batchSize, $groupFilters)',
    )
        && php_source_contains(
            $serviceSource,
            'admin_log_model_group_member_export_batch($entry, $beforeCreatedAt, $beforeId, $limit, $filters, array_keys(admin_log_category_options()), array_keys(admin_log_severity_options()), $maxRowBytes)',
        )
        && php_source_contains(
            $modelSource,
            'l.created_at < ? OR (l.created_at = ? AND l.id < ?)',
        )
        && php_source_contains(
            $modelSource,
            'ORDER BY l.created_at DESC, l.id DESC LIMIT',
        )
        && php_source_contains(
            $modelSource,
            'max(50, min(2000, $limit))',
        ),
    'Grouped TXT export must use descending keyset batches rather than one unbounded fetch.',
);
assert_admin_log_scaling(
    admin_log_normalize_retention_days(0) === 0,
    'Zero must remain a supported legacy retention value.',
);
assert_admin_log_scaling(
    admin_log_normalize_retention_days(1) === 1,
    'Legacy retention normalization must remain backward compatible.',
);
assert_admin_log_scaling(
    admin_log_normalize_retention_days(30) === 30,
    'The live-log default window is now 30 days.',
);
assert_admin_log_scaling(
    admin_log_normalize_retention_days(9999) === 3650,
    'Legacy retention normalization must keep its upper bound.',
);
assert_admin_log_scaling(
    php_source_contains($serviceSource, "'reason' => 'archive_service_required'")
        && !php_source_contains(
            $serviceSource,
            'DELETE FROM admin_logs WHERE created_at < ? ORDER BY created_at ASC, id ASC LIMIT ',
        ),
    'Legacy direct retention must no longer delete unarchived Admin log rows.',
);
assert_admin_log_scaling(
    !php_source_contains(
        $maintenanceSource,
        'admin_log_cleanup_retention(null, $deadline)',
    )
        && !php_source_contains(
            $maintenanceViewSource,
            'site_maintenance_admin_log_retention_days',
        ),
    'General site maintenance must no longer own Admin log retention or direct deletion.',
);
assert_admin_log_scaling(
    substr_count($migrationSource, 'ALTER TABLE admin_logs') === 1
        && php_source_contains($migrationSource, 'admin_logs_created_id_index')
        && php_source_contains($migrationSource, 'admin_logs_grouping_created_index'),
    'The scaling migration must add both Admin log indexes in a single ALTER TABLE operation.',
);

fwrite(STDOUT, "Admin log scaling tests passed.\n");
