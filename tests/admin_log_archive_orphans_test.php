<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_orphans_test.php
 * Module Type: Regression Test
 * Purpose: Verify bounded recovery of historical Admin log workspace files.
 * Responsibilities: Model protected and abandoned paths in a disposable archive tree.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services {
    /**
     * Inject a refusal for one fixture path while preserving ordinary removal.
     * @param string $path Absolute path of the fixture candidate.
     * @return bool Whether native unlink succeeded or the fixture refused it.
     */
    function unlink(string $path): bool
    {
        if (($GLOBALS['archive_orphans_test_failed_unlink'] ?? null) === $path) {
            return false;
        }
        return \unlink($path);
    }
}

namespace {

require_once __DIR__ . '/../app/services/admin_log_archive_orphans.php';

use function Gallery\Services\admin_log_archive_orphans_run;

/**
 * Seed enough unknown files to cross multiple bounded directory slices.
 * Type: int. Units: one-byte files. Scope: the archive orphan fixture.
 * Consumers: unknown file creation and exact cached inventory assertion.
 * Rationale: 1,200 entries exceed two scan slices and expose starvation.
 */
const ARCHIVE_ORPHAN_FIXTURE_UNKNOWN_FILES = 1200;

$root = sys_get_temp_dir() . '/php-gallery-archive-orphans-' . bin2hex(random_bytes(6));
$month = $root . '/2026/11';
if (!mkdir($month, 0777, true)) {
    throw new RuntimeException('Unable to create isolated orphan fixture.');
}
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$files = [];
$directories = [];
try {
    $assert(is_array(admin_log_archive_orphans_run($root, microtime(true) + 2, false)), 'Missing mutex must fail closed.');
    $protected = [
        $month . '/.htaccess' => 'deny',
        $month . '/admin-logs-2026-11-01.zip' => 'valid archive',
        $month . '/.admin-log-json-unknown' => 'unknown name',
        $month . '/.admin-log-html-new001' => 'new',
    ];
    foreach ($protected as $path => $contents) {
        file_put_contents($path, $contents);
        $files[] = $path;
    }
    touch($month . '/.admin-log-html-new001');
    $symlink = $month . '/.admin-log-zip-link01';
    symlink($month . '/admin-logs-2026-11-01.zip', $symlink);
    $files[] = $symlink;

    for ($i = 0; $i < ARCHIVE_ORPHAN_FIXTURE_UNKNOWN_FILES; $i++) {
        $path = $month . '/unrelated-' . str_pad((string) $i, 5, '0', STR_PAD_LEFT);
        file_put_contents($path, 'u');
        $files[] = $path;
    }

    for ($i = 0; $i < 15000; $i++) {
        $suffix = str_pad(base_convert((string) $i, 10, 36), 6, '0', STR_PAD_LEFT);
        $path = $month . '/.admin-log-json-' . $suffix;
        file_put_contents($path, 'x');
        touch($path, time() - 172800);
        $files[] = $path;
    }
    $observeOnlyPath = $month . '/.admin-log-html-read01';
    file_put_contents($observeOnlyPath, 'keep');
    touch($observeOnlyPath, time() - 172800);
    $files[] = $observeOnlyPath;
    $observation = admin_log_archive_orphans_run(
        $root,
        microtime(true) + 2,
        true,
        null,
        true,
    );
    $assert(file_exists($observeOnlyPath) && $observation['removed'] === 0, 'Read-only discovery removed a cleanup candidate.');
    unlink($observeOnlyPath);
    $runtimeTemp = tempnam($month, '.admin-log-json-');
    if (!is_string($runtimeTemp)) {
        throw new RuntimeException('Runtime tempnam orphan fixture could not be allocated.');
    }
    $files[] = $runtimeTemp;
    touch($runtimeTemp, time() - 172800);
    $assert(preg_match('/\A\.admin-log-json-[A-Za-z0-9](?:[A-Za-z0-9]{5}|[A-Za-z0-9]{18}|[A-Za-z0-9]{19})\z/', basename($runtimeTemp)) === 1, 'Runtime tempnam suffix length was outside the evidenced identities.');
    $cursor = null;
    $removed = 0;
    $bytes = 0;
    $ticks = 0;
    do {
        $slice = admin_log_archive_orphans_run($root, microtime(true) + 5, true, $cursor);
        $assert($slice['removed'] <= 64, 'Slice exceeded its unlink bound.');
        $removed += $slice['removed'];
        $bytes += $slice['bytes_removed'];
        $cursor = $slice['cursor'];
        $ticks++;
    } while (!$slice['complete'] && $ticks < 300);
    $assert($slice['complete'], '15k sparse fixture did not finish through resumable slices.');
    $assert($removed === 15001 && $bytes === 15000, 'Confirmed unlink totals were incorrect.');
    $assert($slice['inventory']['complete'] === true, 'Inventory completeness was not exposed.');
    $assert($slice['inventory']['orphan_files'] === 1, 'Remaining orphan inventory omitted the recent protected file.');
    $assert($slice['inventory']['eligible_files'] === 0 && $slice['inventory']['eligible_bytes'] === 0, 'Eligible inventory did not account for confirmed cleanup.');
    $assert($slice['inventory']['ready_zip_count'] === 1, 'Completed archive inventory count was incorrect.');
    $assert($slice['inventory']['unknown_files'] >= ARCHIVE_ORPHAN_FIXTURE_UNKNOWN_FILES, 'Long protected prefix was not fully inventoried.');
    $assert($slice['inventory']['unknown_bytes'] >= strlen('deny'), 'Unknown protected bytes were omitted.');
    foreach (array_keys($protected) as $path) {
        $assert(file_exists($path), 'Protected file was removed: ' . basename($path));
    }
    $assert(is_link($symlink), 'Symlink candidate must remain untouched.');
    $assert($ticks > 1, 'Stress fixture did not exercise continuation.');

    // An unlink failure is consumed for this sweep and must not pin later candidates.
    $failedPath = $month . '/.admin-log-json-fail01';
    $nextPaths = [$month . '/.admin-log-html-next01', $month . '/.admin-log-zip-next02'];
    foreach ([$failedPath, ...$nextPaths] as $path) {
        file_put_contents($path, 'old');
        touch($path, time() - 172800);
        $files[] = $path;
    }
    $failureCursor = null;
    $failedRemoved = 0;
    $failedErrors = 0;
    $failedRemaining = 0;
    $failureTicks = 0;
    $GLOBALS['archive_orphans_test_failed_unlink'] = $failedPath;
    do {
        $failedSlice = admin_log_archive_orphans_run(
            $root,
            microtime(true) + 2,
            true,
            $failureCursor,
        );
        $failedRemoved += $failedSlice['removed'];
        $failedErrors += $failedSlice['errors'];
        $failedRemaining += $failedSlice['remaining_eligible'];
        $failureCursor = $failedSlice['cursor'];
        $failureTicks++;
    } while (!$failedSlice['complete'] && $failureTicks < 20);
    unset($GLOBALS['archive_orphans_test_failed_unlink']);
    $assert($failedSlice['complete'] && $failedErrors === 1, 'Failed unlink did not complete its sweep with an error status.');
    $assert($failedRemoved === 2 && $failedErrors === 1 && $failedRemaining === 1, 'Failed candidate starved later eligible files.');
    $assert(is_file($failedPath) && !file_exists($nextPaths[0]) && !file_exists($nextPaths[1]), 'Failure isolation changed the wrong files.');
    $retryCursor = null;
    $retryRemoved = 0;
    $retryTicks = 0;
    do {
        $retry = admin_log_archive_orphans_run($root, microtime(true) + 2, true, $retryCursor);
        $retryRemoved += $retry['removed'];
        $retryCursor = $retry['cursor'];
        $retryTicks++;
    } while (!$retry['complete'] && $retryTicks < 20);
    $assert($retry['complete'] && $retryRemoved === 1 && !file_exists($failedPath), 'A failed candidate was not retried on the next sweep.');

    $startDate = new DateTimeImmutable('2024-01-01');
    for ($i = 0; $i < 370; $i++) {
        $date = $startDate->modify('+' . $i . ' days')->format('Y-m-d');
        $archiveMonth = $root . '/' . substr($date, 0, 4) . '/' . substr($date, 5, 2);
        if (!is_dir($archiveMonth)) {
            mkdir($archiveMonth, 0777, true);
            $directories[] = $archiveMonth;
            $directories[] = dirname($archiveMonth);
        }
        $archivePath = $archiveMonth . '/admin-logs-' . $date . '.zip';
        file_put_contents($archivePath, 'z');
        $files[] = $archivePath;
    }
    $segmentDate = '2026-10-31';
    $segmentMonth = $root . '/2026/10';
    if (!is_dir($segmentMonth)) {
        mkdir($segmentMonth, 0777, true);
        $directories[] = $segmentMonth;
    }
    $segmentPath = $segmentMonth . '/.admin-logs-' . $segmentDate . '.segments';
    mkdir($segmentPath);
    $directories[] = $segmentPath;
    $coexistingZipPath = $segmentMonth . '/admin-logs-' . $segmentDate . '.zip';
    file_put_contents($coexistingZipPath, 'z');
    $files[] = $coexistingZipPath;
    $indexPath = $segmentPath . '/day-index.json';
    file_put_contents($indexPath, 'metadata only');
    $files[] = $indexPath;

    $indexCursor = null;
    $indexTicks = 0;
    do {
        $indexSlice = admin_log_archive_orphans_run(
            $root,
            microtime(true) + 2,
            true,
            $indexCursor,
            true,
        );
        $indexCursor = $indexSlice['cursor'];
        $indexTicks++;
    } while (!$indexSlice['complete'] && $indexTicks < 20);
    $index = $indexSlice['inventory'];
    $assert($indexSlice['complete'] && $index['recent_archive_dates_complete'], 'Archive date index completeness was not exposed.');
    $assert(count($index['recent_archive_dates']) === 366 && $index['recent_archive_dates_truncated'], 'Recent archive date index did not enforce its 366-date cap.');
    $assert(count($index['archive_dates']) === 372, 'Complete catalog did not retain every unique archive date beyond the recent display index.');
    $assert($index['recent_archive_dates'][0]['date'] === '2026-11-01', 'Recent date index is not ordered newest first.');
    $assert($index['recent_archive_dates'][0]['verification_status'] === 'unverified', 'Filename observation was misrepresented as ZIP verification.');
    $segmented = array_values(array_filter($index['recent_archive_dates'], static fn(array $item): bool => $item['date'] === $segmentDate));
    $assert(count($segmented) === 1 && $segmented[0]['type'] === 'zip+segmented', 'Coexisting legacy and segmented formats were not grouped by day.');
    $assert($index['observed_archive_count'] === 373, 'Observed archive count did not separate ZIP and segmented formats.');
    $assert($index['ready_zip_count'] === 372 && $index['ready_zip_bytes'] === 384, 'Observed ZIP bytes/count were incorrect.');
    $expectedUnknownBytes = ARCHIVE_ORPHAN_FIXTURE_UNKNOWN_FILES + strlen('deny') + strlen('unknown name');
    $assert($index['unknown_bytes'] === $expectedUnknownBytes && $index['archive_verification'] === 'not_performed', 'Archive observation contaminated unknown or verified status.');
} finally {
    foreach ($files as $path) {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        }
    }
    $directories = array_values(array_unique($directories));
    usort($directories, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
    foreach ($directories as $directory) {
        @rmdir($directory);
    }
    @rmdir($month);
    @rmdir(dirname($month));
    @rmdir($root);
}

echo 'Admin archive orphan cleanup fixture: PASS (' . $checks . " checks)\n";

}
