<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_catalog_test.php
 * Module Type: Regression Test
 * Purpose: Verify resumable archive discovery, stale-state recovery, and day listings.
 * Responsibilities: Run the production archive service in a disposable isolated root.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

/**
 * Create a small valid legacy ZIP with a date-bound manifest.
 * @param string $path Destination archive path.
 * @param string $date Archive day encoded in the manifest.
 * @return int Written ZIP byte length.
 */
function archive_catalog_test_write_zip(string $path, string $date): int
{
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
        throw new \RuntimeException('Unable to create disposable catalog ZIP.');
    }
    $zip->addFromString('manifest.json', json_encode([
        'schema' => \Gallery\Services\ADMIN_LOG_ARCHIVE_SCHEMA,
        'date' => $date,
        'json_file' => 'logs.json',
        'html_file' => 'report.html',
        'row_count' => 1,
        'created_at' => $date . ' 12:00:00',
    ], JSON_UNESCAPED_SLASHES));
    $zip->addFromString('logs.json', '[]');
    $zip->addFromString('report.html', '<p>catalog fixture</p>');
    $zip->close();
    return (int) filesize($path);
}

/**
 * Remove a disposable fixture tree without following symbolic links.
 * @param string $path Root path to remove.
 * @return void Removes regular children and then their directories.
 */
function archive_catalog_test_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS) as $entry) {
        archive_catalog_test_remove_tree($entry->getPathname());
    }
    rmdir($path);
}

$sourceRoot = dirname(__DIR__);
$fixtureRoot = sys_get_temp_dir() . '/php-gallery-archive-catalog-' . bin2hex(random_bytes(6));
$services = $fixtureRoot . '/app/services';
if (!mkdir($services, 0700, true)) {
    throw new \RuntimeException('Unable to create disposable catalog application root.');
}
foreach ([
    'admin_log_archives.php',
    'admin_log_archive_admission.php',
    'admin_log_archive_orphans.php',
    'admin_log_archive_jobs.php',
] as $sourceName) {
    if (!copy($sourceRoot . '/app/services/' . $sourceName, $services . '/' . $sourceName)) {
        throw new \RuntimeException('Unable to copy production archive service for fixture.');
    }
}
require_once $services . '/admin_log_archives.php';
require_once $services . '/admin_log_archive_orphans.php';
require_once $services . '/admin_log_archive_jobs.php';

use function Gallery\Services\admin_log_archive_catalog_refresh;
use function Gallery\Services\admin_log_archive_list;
use function Gallery\Services\admin_log_archive_root_dir;
use function Gallery\Services\admin_log_archive_state;
use function Gallery\Services\admin_log_archive_write_state;
use const Gallery\Services\ADMIN_LOG_ARCHIVE_INDEX_DAYS;
use const Gallery\Services\ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES;

/**
 * Cross the former recent index limit with real, tiny legacy archives.
 * Type: int. Units: archive days. Scope: disposable discovery regression.
 * Consumers: legacy ZIP seed and observed totals.
 * Rationale: two days beyond the old index cap expose lossy pagination.
 */
const ARCHIVE_CATALOG_FIXTURE_LEGACY_DAYS = ADMIN_LOG_ARCHIVE_INDEX_DAYS + 2;

/**
 * Bound progress opportunities for the short synthetic tree.
 * Type: int. Units: catalog steps. Scope: discovery and revalidation checks.
 * Consumers: fixture continuation loops.
 * Rationale: allow multiple slices and fail a stalled catalog without waiting indefinitely.
 */
const ARCHIVE_CATALOG_FIXTURE_MAX_STEPS = 20;

/**
 * Select a page small enough to exercise navigation to historical days.
 * Type: int. Units: days per page. Scope: disposable archive browser.
 * Consumers: fixture list and exact date calls.
 * Rationale: ten is the minimum catalog page size.
 */
const ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE = 10;


$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new \RuntimeException($message);
    }
};

try {
    mkdir($fixtureRoot . '/data', 0700, true);
    $empty = admin_log_archive_catalog_refresh();
    $assert($empty['state'] === 'complete' && $empty['unique_days'] === 0, 'Readable missing archive leaf was not confirmed empty.');

    $root = admin_log_archive_root_dir();
    $dates = [];
    for ($index = 0; $index < ARCHIVE_CATALOG_FIXTURE_LEGACY_DAYS; $index++) {
        $date = (new \DateTimeImmutable('2018-01-01'))->modify('+' . $index . ' days')->format('Y-m-d');
        $dates[] = $date;
        $month = $root . '/' . substr($date, 0, 4) . '/' . substr($date, 5, 2);
        if (!is_dir($month)) {
            mkdir($month, 0700, true);
        }
        archive_catalog_test_write_zip($month . '/admin-logs-' . $date . '.zip', $date);
    }
    // A few one-byte unknown entries cross the bounded traversal's entry limit.
    $unknownEntries = ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES - ADMIN_LOG_ARCHIVE_INDEX_DAYS;
    for ($index = 0; $index < $unknownEntries; $index++) {
        file_put_contents($month . '/unverified-' . $index, 'x');
    }
    $mixedDate = '2026-10-31';
    $mixedMonth = $root . '/2026/10';
    mkdir($mixedMonth, 0700, true);
    $legacyBytes = archive_catalog_test_write_zip(
        $mixedMonth . '/admin-logs-' . $mixedDate . '.zip',
        $mixedDate,
    );
    $segmentDirectory = $mixedMonth . '/.admin-logs-' . $mixedDate . '.segments';
    mkdir($segmentDirectory, 0700, true);
    $segmentPath = $segmentDirectory . '/segment-000001.zip';
    $segmentBytes = archive_catalog_test_write_zip($segmentPath, $mixedDate);
    $segmentIndex = [
        'format' => 'php-gallery-admin-log-segments-v1',
        'date' => $mixedDate,
        'published_at' => $mixedDate . ' 13:00:00',
        'row_count' => 1,
        'segments' => [[
            'file' => 'segment-000001.zip',
            'segment_number' => 1,
            'bytes' => $segmentBytes,
            'row_count' => 1,
            'first_log_id' => 1,
            'last_log_id' => 1,
            'sha256' => hash_file('sha256', $segmentPath),
        ]],
    ];
    file_put_contents($segmentDirectory . '/day-index.json', json_encode($segmentIndex));
    $state = admin_log_archive_state();
    $state['catalog']['last_refresh_at'] = 0;
    admin_log_archive_write_state($state);
    $first = admin_log_archive_catalog_refresh();
    $assert(in_array($first['state'], ['scanning', 'partial'], true), 'Initial discovery did not yield before traversing the entire tree.');
    $early = admin_log_archive_list(1, ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE, $dates[0]);
    $assert($early['total'] === 1 && $early['items'][0]['date'] === $dates[0], 'Direct exact-date lookup missed a legacy archive outside the recent index.');

    $ticks = 1;
    $catalog = $first;
    while (empty($catalog['complete']) && $ticks < ARCHIVE_CATALOG_FIXTURE_MAX_STEPS) {
        $catalog = admin_log_archive_catalog_refresh();
        $ticks++;
    }
    $assert(!empty($catalog['complete']) && $catalog['unique_days'] === count($dates) + 1, 'Resumable discovery did not enumerate all archive days.');
    $assert($catalog['archive_count'] === count($dates) + 1 && $catalog['segment_count'] === 1, 'Catalog format totals did not distinguish ZIP archives from segments.');
    $listing = admin_log_archive_list(1, ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE);
    $mixed = array_values(array_filter($listing['items'], static fn(array $item): bool => $item['date'] === $mixedDate));
    $assert(count($mixed) === 1 && $mixed[0]['formats'] === ['zip' => true, 'segmented' => true], 'Same-day legacy and segmented artifacts were not co-listed.');
    $assert($mixed[0]['segment_count'] === 1 && $mixed[0]['bytes'] === $legacyBytes + $segmentBytes, 'Mixed archive metadata totals were not combined.');
    $expectedPages = (int) ceil((count($dates) + 1) / ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE);
    $assert($listing['total'] === count($dates) + 1 && $listing['pages'] === $expectedPages, 'Full catalog pagination omitted older archive days.');
    $oldestPage = admin_log_archive_list($expectedPages, ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE);
    $lastItem = end($oldestPage['items']);
    $assert(($lastItem['date'] ?? null) === $dates[0], 'Oldest archive pagination omitted the date beyond the recent index.');

    unlink($root . '/' . substr($dates[0], 0, 4) . '/' . substr($dates[0], 5, 2) . '/admin-logs-' . $dates[0] . '.zip');
    $state = admin_log_archive_state();
    $state['catalog']['last_refresh_at'] = 0;
    admin_log_archive_write_state($state);
    $catalog = admin_log_archive_catalog_refresh();
    $ticks = 1;
    while (empty($catalog['complete']) && $ticks < ARCHIVE_CATALOG_FIXTURE_MAX_STEPS) {
        $catalog = admin_log_archive_catalog_refresh();
        $ticks++;
    }
    $assert($catalog['unique_days'] === count($dates), 'Periodic rescan retained a removed archive day.');

    $state = admin_log_archive_state();
    $state['catalog'] = ['format' => 'obsolete', 'complete' => true, 'unique_days' => 0];
    admin_log_archive_write_state($state);
    $corrupt = admin_log_archive_list(1, ARCHIVE_CATALOG_FIXTURE_PAGE_SIZE, $mixedDate);
    $assert($corrupt['catalog']['state'] === 'unknown' && $corrupt['items'][0]['date'] === $mixedDate, 'Corrupt catalog state was trusted or blocked an exact verified lookup.');

    // Isolate a month larger than one slice, then remove work entries already consumed by the scanner.
    $assert(rename($root, $fixtureRoot . '/catalog-history'), 'Could not isolate the cursor-race tree.');
    $month = $root . '/2020/01';
    mkdir($month, 0700, true);
    $workEntries = ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES + intdiv(ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES, 2);
    for ($index = 0; $index < $workEntries; $index++) {
        file_put_contents($month . '/.admin-log-html-' . str_pad((string) $index, 6, '0', STR_PAD_LEFT), '');
    }
    $date = new DateTimeImmutable('2020-01-01');
    $archiveDays = (int) $date->format('t');
    for ($index = 0; $index < $archiveDays; $index++) {
        $day = $date->modify('+' . $index . ' days')->format('Y-m-d');
        archive_catalog_test_write_zip($month . '/admin-logs-' . $day . '.zip', $day);
    }
    $partial = admin_log_archive_catalog_refresh();
    $cursor = admin_log_archive_state()['catalog']['cursor'];
    $assert(!$partial['complete'] && $cursor['entry_index'] > 0, 'Cursor fixture did not yield inside the changing month.');
    $workPaths = [];
    foreach (new DirectoryIterator($month) as $entry) {
        if ($entry->key() >= $cursor['entry_index']) {
            break;
        }
        if (str_starts_with($entry->getFilename(), '.admin-log-html-')) {
            $workPaths[] = $entry->getPathname();
        }
    }
    $assert($workPaths !== [], 'No earlier work files were available to shift the cursor.');
    foreach ($workPaths as $path) {
        unlink($path);
    }
    $afterCleanup = admin_log_archive_catalog_refresh();
    $assert(!$afterCleanup['complete'] && $afterCleanup['zip_bytes'] === null, 'A changed directory incorrectly confirmed its old checkpoint.');
    $ticks = 1;
    while (!$afterCleanup['complete'] && $ticks < ARCHIVE_CATALOG_FIXTURE_MAX_STEPS) {
        $afterCleanup = admin_log_archive_catalog_refresh();
        $ticks++;
    }
    $assert($afterCleanup['complete'] && $afterCleanup['unique_days'] === $archiveDays,
        'Bounded discovery skipped an archive after cleanup shifted the directory cursor.');
} finally {
    archive_catalog_test_remove_tree($fixtureRoot);
}

echo 'Admin archive catalog fixture: PASS (' . $checks . " checks)\n";
