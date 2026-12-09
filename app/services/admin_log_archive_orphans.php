<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_archive_orphans.php
 * Module Type: Service
 * Purpose: Safely reclaim abandoned work and inventory canonical Admin log archive paths.
 * Responsibilities: Reconcile bounded orphan work and support read-only archive discovery.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

/**
 * Bound directory work per archive inventory opportunity.
 * Type: int. Units: entries. Scope: one legacy orphan scan slice.
 * Consumers: cursor traversal and early yield.
 * Rationale: 512 metadata observations keep scans light in large months.
 */
const ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES = 512;

/** Record one filename-level archive observation without asserting ZIP integrity.
 *
 * @param array<string,mixed> $inventory Inventory accumulator.
 * @param string $date Canonical YYYY-MM-DD date.
 * @param string $type Observed artifact type.
 * @param int|null $observedBytes ZIP file length, or null when unavailable.
 * @param bool $retainAllDates Whether read-only discovery needs this day in its full catalog.
 * @return void
 */
function admin_log_archive_orphans_record_archive(
    array &$inventory,
    string $date,
    string $type,
    ?int $observedBytes,
    bool $retainAllDates,
): void {
    $inventory['observed_archive_count']++;
    if ($retainAllDates) {
        $dates = (array) ($inventory['archive_dates'] ?? []);
        if (array_is_list($dates)) {
            $dates = array_fill_keys($dates, true);
        }
        $dates[$date] = true;
        $inventory['archive_dates'] = $dates;
    }
    if ($type === 'zip' && $observedBytes !== null) {
        $inventory['observed_zip_bytes'] += max(0, $observedBytes);
    }
    $records = [];
    foreach ((array) $inventory['recent_archive_dates'] as $record) {
        if (is_array($record) && isset($record['date'], $record['type'])) {
            $records[(string) $record['date']] = $record;
        }
    }
    if (isset($records[$date])) {
        $prior = (string) $records[$date]['type'];
        if ($prior !== $type) {
            $records[$date]['type'] = 'zip+segmented';
            $records[$date]['observed_zip_bytes'] = $type === 'zip'
                ? max(0, (int) $observedBytes)
                : ($records[$date]['observed_zip_bytes'] ?? null);
        }
    } else {
        $records[$date] = [
            'date' => $date,
            'type' => $type,
            'observed_zip_bytes' => $type === 'zip' && $observedBytes !== null
                ? max(0, $observedBytes) : null,
            'verification_status' => 'unverified',
        ];
    }
    krsort($records, SORT_STRING);
    if (count($records) > 366) {
        $inventory['recent_archive_dates_truncated'] = true;
        $records = array_slice($records, 0, 366, true);
    }
    $inventory['recent_archive_dates'] = array_values($records);
}

/**
 * Reclaim a bounded, restartable slice of legacy Admin log archive work files.
 * Caller must hold the archive maintenance flock shared with the historical writer.
 * Persist the returned cursor between ticks; clear it to start a fresh inventory sweep.
 *
 * @param string $canonicalRoot Existing canonical archive root.
 * @param float $deadline Absolute microtime deadline.
 * @param bool $maintenanceLockHeld Whether caller owns the archive maintenance flock.
 * @param array<string,mixed>|null $cursor Durable continuation cursor from a prior call.
 * @param bool $observeOnly Whether to inventory without unlinking cleanup candidates.
 * @return array<string,mixed> Bounded progress, cached inventory, and confirmed unlink totals.
 */
function admin_log_archive_orphans_run(
    string $canonicalRoot,
    float $deadline,
    bool $maintenanceLockHeld,
    ?array $cursor = null,
    bool $observeOnly = false,
): array {
    $inventoryDefaults = [
        'orphan_files' => 0,
        'orphan_bytes' => 0,
        'eligible_files' => 0,
        'eligible_bytes' => 0,
        'ready_zip_count' => 0,
        'ready_zip_bytes' => 0,
        'ready_segment_count' => 0,
        'ready_segment_bytes' => 0,
        'catalog_archive_count' => 0,
        'catalog_zip_bytes' => 0,
        'catalog_segment_count' => 0,
        'catalog_segment_bytes' => 0,
        'unknown_files' => 0,
        'unknown_bytes' => 0,
        'observed_archive_count' => 0,
        'observed_zip_bytes' => 0,
        'recent_archive_dates' => [],
        'archive_dates' => [],
        'recent_archive_dates_truncated' => false,
        'recent_archive_dates_complete' => false,
        'archive_verification' => 'not_performed',
        'complete' => false,
    ];
    $inventory = array_replace(
        $inventoryDefaults,
        is_array($cursor['inventory'] ?? null) ? $cursor['inventory'] : [],
    );
    $state = [
        'phase' => 'scan',
        'year_index' => max(0, (int) ($cursor['year_index'] ?? 0)),
        'month_index' => max(0, (int) ($cursor['month_index'] ?? 0)),
        'entry_index' => max(0, (int) ($cursor['entry_index'] ?? 0)),
        'inventory' => $inventory,
    ];
    if ($observeOnly && $state['entry_index'] > 0) {
        $state['catalog_anchor'] = (array) ($cursor['catalog_anchor'] ?? []);
    }
    $result = [
        'phase' => 'refused', 'cursor' => $state, 'examined' => 0,
        'eligible' => 0, 'removed' => 0, 'bytes_removed' => 0,
        'remaining_eligible' => 0, 'errors' => 0, 'complete' => false,
        'inventory' => $inventory,
    ];
    if (!$maintenanceLockHeld || $deadline <= microtime(true)) {
        $result['phase'] = $maintenanceLockHeld ? 'deadline' : 'mutex_required';
        return $result;
    }
    $root = realpath($canonicalRoot);
    if ($root === false || !is_dir($root) || rtrim($canonicalRoot, DIRECTORY_SEPARATOR) !== $root) {
        $result['phase'] = 'invalid_root';
        return $result;
    }
    $ageCutoff = time() - 86400;
    $entryLimit = ADMIN_LOG_ARCHIVE_ORPHAN_SCAN_ENTRIES;

    while (microtime(true) < $deadline && $result['examined'] < $entryLimit) {
        $years = new \DirectoryIterator($root);
        try {
            $years->seek($state['year_index']);
        } catch (\OutOfBoundsException) {
            if (isset($state['catalog_anchor'])) {
                $result['phase'] = 'catalog_restart';
                return $result;
            }
            $inventory['complete'] = true;
            $inventory['recent_archive_dates_complete'] = true;
            $state['phase'] = 'complete';
            $state['inventory'] = $inventory;
            $result['phase'] = 'complete';
            $result['complete'] = true;
            $result['cursor'] = $state;
            $result['inventory'] = $inventory;
            break;
        }
        $yearName = $years->getFilename();
        if (isset($state['catalog_anchor']) && ($state['catalog_anchor']['year'] ?? null) !== $yearName) {
            $result['phase'] = 'catalog_restart';
            return $result;
        }
        if ($years->isDot()) {
            $state['year_index']++;
            continue;
        }
        if (preg_match('/\A[0-9]{4}\z/', $yearName) !== 1) {
            $state['year_index']++;
            $state['month_index'] = 0;
            $state['entry_index'] = 0;
            continue;
        }
        $yearPath = $root . DIRECTORY_SEPARATOR . $yearName;
        $yearStat = @lstat($yearPath);
        if ($yearStat === false || (($yearStat['mode'] & 0170000) !== 0040000)
            || realpath($yearPath) !== $yearPath) {
            if ($observeOnly && $yearStat !== false) {
                $state['inventory'] = $inventory;
                $result['cursor'] = $state;
                $result['inventory'] = $inventory;
                $result['errors']++;
                $result['phase'] = 'catalog_blocked';
                $result['complete'] = false;
                return $result;
            }
            $state['year_index']++;
            $state['month_index'] = 0;
            $state['entry_index'] = 0;
            continue;
        }
        if ($observeOnly && (!is_readable($yearPath) || !is_executable($yearPath))) {
            $state['inventory'] = $inventory;
            $result['cursor'] = $state;
            $result['inventory'] = $inventory;
            $result['errors']++;
            $result['phase'] = 'catalog_blocked';
            return $result;
        }

        $months = new \DirectoryIterator($yearPath);
        try {
            $months->seek($state['month_index']);
        } catch (\OutOfBoundsException) {
            if (isset($state['catalog_anchor'])) {
                $result['phase'] = 'catalog_restart';
                return $result;
            }
            $state['year_index']++;
            $state['month_index'] = 0;
            $state['entry_index'] = 0;
            continue;
        }
        $monthName = $months->getFilename();
        if (isset($state['catalog_anchor']) && ($state['catalog_anchor']['month'] ?? null) !== $monthName) {
            $result['phase'] = 'catalog_restart';
            return $result;
        }
        if ($months->isDot() || preg_match('/\A(?:0[1-9]|1[0-2])\z/', $monthName) !== 1) {
            $state['month_index']++;
            $state['entry_index'] = 0;
            continue;
        }
        $directory = $yearPath . DIRECTORY_SEPARATOR . $monthName;
        $monthStat = @lstat($directory);
        if ($monthStat === false || (($monthStat['mode'] & 0170000) !== 0040000)
            || realpath($directory) !== $directory) {
            if ($observeOnly && $monthStat !== false) {
                $state['inventory'] = $inventory;
                $result['cursor'] = $state;
                $result['inventory'] = $inventory;
                $result['errors']++;
                $result['phase'] = 'catalog_blocked';
                $result['complete'] = false;
                return $result;
            }
            $state['month_index']++;
            $state['entry_index'] = 0;
            continue;
        }
        if ($observeOnly && (!is_readable($directory) || !is_executable($directory))) {
            $state['inventory'] = $inventory;
            $result['cursor'] = $state;
            $result['inventory'] = $inventory;
            $result['errors']++;
            $result['phase'] = 'catalog_blocked';
            return $result;
        }

        $entries = new \DirectoryIterator($directory);
        if (isset($state['catalog_anchor'])) {
            // An independent cleanup can remove earlier entries between read-only slices.
            // Confirm the preceding entry before trusting the saved numeric offset.
            try {
                $entries->seek($state['entry_index'] - 1);
            } catch (\OutOfBoundsException) {
                $result['phase'] = 'catalog_restart';
                return $result;
            }
            $anchor = $state['catalog_anchor'];
            if (!$entries->valid() || $entries->getFilename() !== ($anchor['name'] ?? null)
                || ($monthStat['dev'] ?? null) !== ($anchor['dev'] ?? null)
                || ($monthStat['ino'] ?? null) !== ($anchor['ino'] ?? null)
                || ($monthStat['mtime'] ?? null) !== ($anchor['mtime'] ?? null)
                || ($monthStat['ctime'] ?? null) !== ($anchor['ctime'] ?? null)
            ) {
                $result['phase'] = 'catalog_restart';
                return $result;
            }
            $entries->next();
        } else {
            try {
                $entries->seek($state['entry_index']);
            } catch (\OutOfBoundsException) {
                $state['month_index']++;
                $state['entry_index'] = 0;
                continue;
            }
        }
        $consumed = 0;
        $deleted = 0;
        $ended = false;
        $lastName = '';
        for ($position = $state['entry_index']; $position < $state['entry_index'] + $entryLimit; $position++) {
            if (microtime(true) >= $deadline || $result['examined'] >= $entryLimit || $result['removed'] >= 64) {
                break;
            }
            if ($position > $state['entry_index']) {
                if (!$entries->valid()) {
                    $ended = true;
                    break;
                }
                $entries->next();
            }
            if (!$entries->valid()) {
                $ended = true;
                break;
            }
            $name = $entries->getFilename();
            $lastName = $name;
            $consumed++;
            $result['examined']++;
            if ($entries->isDot()) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($path);
            if ($stat === false) {
                continue;
            }
            if ($observeOnly && is_link($path)
                && (preg_match('/\Aadmin-logs-[0-9]{4}-[0-9]{2}-[0-9]{2}\.zip\z/', $name) === 1
                    || preg_match('/\A\.admin-logs-[0-9]{4}-[0-9]{2}-[0-9]{2}\.segments\z/', $name) === 1)) {
                continue;
            }
            $segmentDate = [];
            if (preg_match('/\A\.admin-logs-([0-9]{4}-[0-9]{2}-[0-9]{2})\.segments\z/', $name, $segmentDate) === 1
                && (($stat['mode'] & 0170000) === 0040000)
                && substr($segmentDate[1], 0, 4) === $yearName
                && substr($segmentDate[1], 5, 2) === $monthName
                && checkdate((int) substr($segmentDate[1], 5, 2), (int) substr($segmentDate[1], 8, 2), (int) substr($segmentDate[1], 0, 4))
                && realpath($path) === $path) {
                $indexPath = $path . DIRECTORY_SEPARATOR . 'day-index.json';
                $indexStat = @lstat($indexPath);
                if ($indexStat !== false && (($indexStat['mode'] & 0170000) === 0100000)
                    && realpath(dirname($indexPath)) === $path && !is_link($indexPath)) {
                    $published = [];
                    $payloadAvailable = false;
                    if (function_exists(__NAMESPACE__ . '\\admin_log_archive_job_published_index')) {
                        $published = admin_log_archive_job_published_index($segmentDate[1]);
                        if (!empty($published['ok']) && !in_array(
                            $published['retirement']['state'] ?? '',
                            ['retiring', 'retired'],
                            true,
                        )) {
                            $parts = $published['index']['segments'];
                            $inventory['ready_segment_count'] += count($parts);
                            $inventory['ready_segment_bytes'] += (int) array_sum(array_column($parts, 'bytes'));
                            $payloadAvailable = true;
                            if ($observeOnly) {
                                $payloadAvailable = $parts !== [];
                                foreach ($parts as $part) {
                                    $partPath = $path . DIRECTORY_SEPARATOR . (string) ($part['file'] ?? '');
                                    $partStat = @lstat($partPath);
                                    if ($partStat === false || is_link($partPath)
                                        || (($partStat['mode'] ?? 0) & 0170000) !== 0100000
                                        || ($partStat['nlink'] ?? 0) !== 1
                                        || (int) ($partStat['size'] ?? 0) <= 0
                                        || (int) ($partStat['size'] ?? 0) !== (int) ($part['bytes'] ?? -1)
                                        || realpath(dirname($partPath)) !== $path) {
                                        $payloadAvailable = false;
                                        break;
                                    }
                                }
                            }
                            if ($observeOnly && $payloadAvailable) {
                                admin_log_archive_orphans_record_archive(
                                    $inventory,
                                    $segmentDate[1],
                                    'segmented',
                                    null,
                                    true,
                                );
                                $inventory['catalog_segment_count'] += count($parts);
                                $inventory['catalog_segment_bytes'] += (int) array_sum(array_column($parts, 'bytes'));
                            } elseif ($observeOnly) {
                                admin_log_archive_orphans_record_archive(
                                    $inventory,
                                    $segmentDate[1],
                                    'segmented',
                                    null,
                                    false,
                                );
                            }
                        }
                    }
                    if (!$observeOnly || !$payloadAvailable) {
                        admin_log_archive_orphans_record_archive($inventory, $segmentDate[1], 'segmented', null, false);
                    }
                }
                continue;
            }
            if (($stat['mode'] & 0170000) !== 0100000) {
                continue;
            }
            $orphan = preg_match('/\A\.admin-log-(?:json|html|zip)-[A-Za-z0-9](?:[A-Za-z0-9]{5}|[A-Za-z0-9]{18}|[A-Za-z0-9]{19})\z/', $name) === 1;
            $readyZip = preg_match('/\Aadmin-logs-([0-9]{4})-([0-9]{2})-([0-9]{2})\.zip\z/', $name, $date) === 1
                && $date[1] === $yearName && $date[2] === $monthName
                && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
            $size = max(0, (int) $stat['size']);
            $singleLink = (int) ($stat['nlink'] ?? 0) === 1;
            $eligible = $orphan && $singleLink && (int) $stat['mtime'] <= $ageCutoff;
            $catalogZipAvailable = $readyZip && $size > 0
                && (int) ($stat['nlink'] ?? 0) === 1
                && realpath(dirname($path)) === $directory;
            if ($catalogZipAvailable && $observeOnly
                && function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')) {
                $catalogZipAvailable = admin_log_archive_retention_completed_at(
                    $path,
                    (string) $date[1] . '-' . (string) $date[2] . '-' . (string) $date[3],
                ) !== null;
            } elseif ($catalogZipAvailable && $observeOnly && class_exists(\ZipArchive::class)
                && function_exists(__NAMESPACE__ . '\\admin_log_archive_read_manifest')) {
                $manifest = admin_log_archive_read_manifest($path);
                $catalogZipAvailable = ($manifest['date'] ?? null) === (string) $date[1] . '-' . (string) $date[2] . '-' . (string) $date[3]
                    && ($manifest['schema'] ?? null) === ADMIN_LOG_ARCHIVE_SCHEMA;
            } elseif ($catalogZipAvailable && $observeOnly && !class_exists(\ZipArchive::class)) {
                $catalogZipAvailable = function_exists(__NAMESPACE__ . '\\admin_log_archive_retention_completed_at')
                    && admin_log_archive_retention_completed_at($path, (string) $date[1] . '-' . (string) $date[2] . '-' . (string) $date[3]) !== null;
            }
            if ($catalogZipAvailable && ($observeOnly || !$observeOnly && $readyZip)) {
                admin_log_archive_orphans_record_archive(
                    $inventory,
                    (string) $date[1] . '-' . (string) $date[2] . '-' . (string) $date[3],
                    'zip',
                    $size,
                    $observeOnly,
                );
                if ($observeOnly) {
                    $inventory['catalog_archive_count']++;
                    $inventory['catalog_zip_bytes'] += $size;
                }
            }
            if ($orphan) {
                $inventory['orphan_files']++;
                $inventory['orphan_bytes'] += $size;
                if ($eligible) {
                    $inventory['eligible_files']++;
                    $inventory['eligible_bytes'] += $size;
                    $result['eligible']++;
                }
            } elseif ($readyZip) {
                $inventory['ready_zip_count']++;
                $inventory['ready_zip_bytes'] += $size;
            } else {
                $inventory['unknown_files']++;
                $inventory['unknown_bytes'] += $size;
            }
            if (!$eligible || realpath(dirname($path)) !== $directory || is_link($path)) {
                continue;
            }

            clearstatcache(true, $path);
            $beforeUnlink = @lstat($path);
            if ($beforeUnlink === false
                || (($beforeUnlink['mode'] & 0170000) !== 0100000)
                || (int) ($beforeUnlink['nlink'] ?? 0) !== 1
                || (int) $beforeUnlink['dev'] !== (int) $stat['dev']
                || (int) $beforeUnlink['ino'] !== (int) $stat['ino']
                || (int) $beforeUnlink['size'] !== (int) $stat['size']
                || (int) $beforeUnlink['mtime'] !== (int) $stat['mtime']
                || is_link($path)) {
                $result['errors']++;
                $result['remaining_eligible']++;
                continue;
            }
            if ($observeOnly) {
                continue;
            }
            if (@unlink($path)) {
                $deleted++;
                $result['removed']++;
                $result['bytes_removed'] += $size;
                $inventory['orphan_files']--;
                $inventory['orphan_bytes'] -= $size;
                $inventory['eligible_files']--;
                $inventory['eligible_bytes'] -= $size;
            } else {
                $result['errors']++;
                $result['remaining_eligible']++;
            }
        }

        if ($ended) {
            $state['month_index']++;
            $state['entry_index'] = 0;
            unset($state['catalog_anchor']);
        } else {
            $state['entry_index'] += max(0, $consumed - $deleted);
            if ($observeOnly && $consumed > 0) {
                $state['catalog_anchor'] = [
                    'year' => $yearName,
                    'month' => $monthName,
                    'name' => $lastName,
                    'dev' => $monthStat['dev'] ?? null,
                    'ino' => $monthStat['ino'] ?? null,
                    'mtime' => $monthStat['mtime'] ?? null,
                    'ctime' => $monthStat['ctime'] ?? null,
                ];
            }
        }
        $state['inventory'] = $inventory;
        $result['cursor'] = $state;
        $result['inventory'] = $inventory;
        if ($result['removed'] >= 64 || microtime(true) >= $deadline || $result['examined'] >= $entryLimit) {
            $result['phase'] = $result['errors'] > 0 ? 'scan_with_errors' : 'scan';
            return $result;
        }
    }

    if ($result['complete']) {
        return $result;
    }
    $state['inventory'] = $inventory;
    $result['cursor'] = $state;
    $result['inventory'] = $inventory;
    $result['phase'] = $result['errors'] > 0 ? 'scan_with_errors' : 'scan';
    return $result;
}
