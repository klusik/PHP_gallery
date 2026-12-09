<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_retention_test.php
 * Module Type: Test fixture
 * Purpose: Guard Admin log retention defaults, fail-safe policy, and bounded cleanup contracts.
 * Responsibilities: Inspect the source owners for live expiry and completed ZIP safety invariants.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

$service = file_get_contents(__DIR__ . '/../app/services/admin_log_archive_retention.php');
$segmentService = file_get_contents(__DIR__ . '/../app/services/admin_log_archive_segment_retention.php');
$dbFixture = file_get_contents(__DIR__ . '/admin_log_archive_retention_db_test.php');
$model = file_get_contents(__DIR__ . '/../app/models/admin_log_archives.php');
if (!is_string($service) || !is_string($segmentService) || !is_string($dbFixture) || !is_string($model)) {
    fwrite(STDERR, "Retention source owners are unavailable.\n");
    exit(1);
}

$checks = [
    'Live retention preserves the existing 30-day default and finite choices.' =>
        str_contains($service, "app_setting('admin_log_retention_days', '30')")
        && str_contains($service, "['2', '7', '30', '90']"),
    'Direct deletion requires explicit delete mode and rechecks policy before SQL.' =>
        substr_count($service, "admin_log_archive_retention_mode() !== 'delete'") >= 2
        && str_contains($service, 'admin_log_archive_model_delete_expired_live_batch($cutoff, $limit)'),
    'Direct deletion uses an indexed cutoff and bounded ordered statement.' =>
        str_contains($model, 'WHERE created_at < ?')
        && str_contains($model, 'ORDER BY created_at ASC, id ASC LIMIT ')
        && str_contains($model, 'max(1, min(2000, $limit))'),
    'Completed ZIP cleanup requires explicit enablement and offers reviewed retention periods.' =>
        str_contains($service, "app_setting('admin_log_archive_cleanup_enabled', '0')")
        && str_contains($service, '[7, 14, 30, 60, 90, 180, 0]'),
    'Archive expiry requires canonical daily identity, no live rows, and verified completion.' =>
        str_contains($service, 'admin_log_archive_model_day_has_live_rows($date)')
        && str_contains($service, "'php-gallery-admin-log-verified-receipt-v1'")
        && str_contains($service, 'ADMIN_LOG_ARCHIVE_SCHEMA'),
    'Cleanup is bounded, cursor-backed, and receipt-safe.' =>
        str_contains($service, 'ADMIN_LOG_RETENTION_ENTRY_SLICE')
        && str_contains($service, 'admin_log_archive_retention_cursor_write($next)')
        && str_contains($service, '@unlink($absolute)'),
    'Completed ZIP cleanup probes canonical day paths without recursive filesystem order.' =>
        !str_contains($service, 'RecursiveDirectoryIterator')
        && str_contains($service, '\'admin-logs-\' . $date . \'.zip\'')
        && str_contains($service, "modify('+1 day')")
        && str_contains($service, 'ADMIN_LOG_RETENTION_CURSOR_START'),
    'ZIP removal restats the same regular file identity immediately before unlink.' =>
        str_contains($service, '($current[\'dev\'] ?? null) !== ($before[\'dev\'] ?? null)')
        && str_contains($service, '($current[\'ino\'] ?? null) !== ($before[\'ino\'] ?? null)')
        && str_contains($service, 'is_link($absolute)')
        && str_contains($service, '@unlink($absolute)'),
    'Segment expiry requires published index, exact reconciliation, and no live rows.' =>
        str_contains($segmentService, 'admin_log_archive_job_published_index($date)')
        && str_contains($segmentService, "'php-gallery-admin-log-segment-cleanup-v1'")
        && str_contains($segmentService, 'admin_log_archive_model_day_has_live_rows($date) !== false')
        && str_contains($segmentService, '$publishedTimestamp >= $cutoff'),
    'Segment hashes are size-bounded and do not require ZipArchive.' =>
        str_contains($segmentService, 'ADMIN_LOG_SEGMENT_RETENTION_MAX_BYTES')
        && str_contains($segmentService, 'hash_update($context, $chunk)')
        && !str_contains($segmentService, 'ZipArchive'),
    'Segment retirement marker blocks partial sets before part deletion.' =>
        str_contains($segmentService, "'php-gallery-admin-log-segment-retirement-v1'")
        && str_contains($segmentService, "['state'] = 'retiring'")
        && str_contains($segmentService, 'admin_log_archive_segment_retention_write_marker($markerPath, $marker)')
        && str_contains($service, 'admin_log_archive_segment_retention_slice($date, $cutoff, $deadline)'),
    'Segment deletion verifies index digest and restats identity.' =>
        str_contains($segmentService, 'hash_equals($expectedHash, (string) $candidate[\'sha256\'])')
        && str_contains($segmentService, 'admin_log_archive_segment_retention_same_file($stat, $current)')
        && str_contains($segmentService, '@unlink($path)'),
    'Stale marker scratch is reconciled only as a regular single-link canonical file.' =>
        str_contains($segmentService, 'file_exists($temporary)')
        && str_contains($segmentService, '($stat[\'nlink\'] ?? 0) !== 1')
        && str_contains($segmentService, 'admin_log_archive_segment_retention_same_file($stat, $current)')
        && str_contains($segmentService, '@unlink($temporary)'),
    'Retired metadata is removed by schema and digest while unknown files remain.' =>
        str_contains($segmentService, "'.cleanup-state.json'")
        && str_contains($segmentService, "'day-index.json'")
        && str_contains($segmentService, 'index_sha256')
        && str_contains($segmentService, 'cleanup_sha256')
        && str_contains($segmentService, 'retired_unknown_content_preserved'),
    'Disposable no-Zip fixture self-launches and covers scratch/link recovery.' =>
        str_contains($dbFixture, 'retention_db_run_without_zip')
        && str_contains($dbFixture, 'stale-and-truncated')
        && str_contains($dbFixture, 'hard-linked retirement scratch file')
        && str_contains($dbFixture, 'symlink retirement scratch file'),
    'Live expiry stays independent of workflow status fields.' =>
        !str_contains($model, "status NOT IN ('todo','doing','waiting')"),
];

$failed = false;
foreach ($checks as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        $failed = true;
    }
}
if ($failed) {
    exit(1);
}
fwrite(STDOUT, "PASS: Admin log retention policy contracts.\n");
