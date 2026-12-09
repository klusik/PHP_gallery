<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_archive_admission.php
 * Module Type: Service
 * Purpose: Bound temporary space and retry admission for single-file Admin log archives.
 * Responsibilities: Persist the attempt before opening payload files and reuse its private workspace.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;

/**
 * Purpose: Route high-volume days to resumable publication before single-file workspace allocation.
 * Type: int. Units: rows. Scope: one legacy, single-file ZIP build.
 * Consumers: single-file archive admission.
 * Rationale: route high-volume days to resumable publication before allocating workspace.
 */
const ADMIN_LOG_ARCHIVE_SINGLE_FILE_ROWS = 2000;

/**
 * Purpose: Cap each legacy single-file JSON or HTML source before ZIP creation.
 * Type: int. Units: bytes. Scope: one JSON or HTML file for a single-file ZIP.
 * Consumers: bounded archive writes.
 * Rationale: two bounded source files and their ZIP occupy a fixed workspace.
 */
const ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES = 8 * 1024 * 1024;

/**
 * Purpose: Delay admission after a forced process exit before another single-file attempt.
 * Type: int. Units: seconds. Scope: one persisted single-file attempt.
 * Consumers: archive attempt admission after forced process exit.
 * Rationale: allow several hosting request limits to pass before restarting.
 */
const ADMIN_LOG_ARCHIVE_CRASH_RETRY_SECONDS = 300;

/**
 * Purpose: Bound the number of entries inspected in one private workspace.
 * Type: int. Units: directory entries. Scope: one private work directory.
 * Consumers: workspace reconciliation.
 * Rationale: three payloads and a library scratch file fit within a fixed inventory.
 */
const ADMIN_LOG_ARCHIVE_WORK_FILES_LIMIT = 12;

/**
 * Purpose: Bound the persisted retry record and its marker reads.
 * Type: int. Units: bytes. Scope: a protected archive admission record.
 * Consumers: read and atomic state publication.
 * Rationale: store a fixed-size snapshot identity and retry lease.
 */
const ADMIN_LOG_ARCHIVE_ADMISSION_BYTES = 4096;

/**
 * Return the fixed retry record path under the archive control directory.
 * @return string Absolute installation-local path.
 */
function admin_log_archive_admission_path(): string
{
    return admin_log_archive_cache_dir() . '/admin-log-archive-attempt.json';
}

/**
 * Read the durable retry fence without opening any archive payload.
 * @return int Unix time of the next admitted attempt, zero if no fence is present.
 */
function admin_log_archive_admission_retry_at(): int
{
    $path = admin_log_archive_admission_path();
    if (!is_file($path)) {
        return 0;
    }
    $json = @file_get_contents($path, false, null, 0, ADMIN_LOG_ARCHIVE_ADMISSION_BYTES + 1);
    if (!is_string($json) || strlen($json) > ADMIN_LOG_ARCHIVE_ADMISSION_BYTES) {
        throw new RuntimeException('Archive attempt state unavailable.');
    }
    $state = json_decode($json, true);
    if (($state['schema'] ?? null) !== 'php-gallery-archive-attempt-v1'
        || !is_int($state['retry_not_before'] ?? null)
    ) {
        throw new RuntimeException('Archive attempt state invalid.');
    }
    return max(0, $state['retry_not_before']);
}

/**
 * Persist the snapshot and retry fence while holding the archive worker lease.
 * @param array<string,mixed> $snapshot Archive day, eligible bounds, IDs and row count.
 * @return void Returns after the attempt record has been published atomically.
 */
function admin_log_archive_admission_begin(array $snapshot): void
{
    $path = admin_log_archive_admission_path();
    $scratch = $path . '.tmp';
    $now = time();
    $json = json_encode([
        'schema' => 'php-gallery-archive-attempt-v1',
        'workspace' => '.single-file-work',
        'date' => (string) $snapshot['date'],
        'period_start' => (string) $snapshot['period_start'],
        'period_end' => (string) $snapshot['period_end'],
        'first_log_id' => (int) $snapshot['first_log_id'],
        'last_log_id' => (int) $snapshot['last_log_id'],
        'row_count' => (int) $snapshot['row_count'],
        'phase' => 'single_file_build',
        'started_at' => $now,
        'retry_not_before' => $now + ADMIN_LOG_ARCHIVE_CRASH_RETRY_SECONDS,
    ], JSON_THROW_ON_ERROR);
    if (is_link($path) || is_link($scratch) || strlen($json) > ADMIN_LOG_ARCHIVE_ADMISSION_BYTES
        || @file_put_contents($scratch, $json) !== strlen($json)
        || !@rename($scratch, $path)
    ) {
        throw new RuntimeException('Archive attempt state could not be committed.');
    }
}

/**
 * Clear a completed attempt fence during the same worker lease.
 * @return void Leaves the conservative retry time in place if removal fails.
 */
function admin_log_archive_admission_complete(): void
{
    @unlink(admin_log_archive_admission_path());
}

/** Create the fixed workspace ownership marker without following an existing path.
 * @param string $path Marker path in the canonical private workspace.
 * @param string $identity Fixed marker contents.
 * @return bool True only when the complete identity was written and flushed.
 */
function admin_log_archive_admission_write_owner_marker(string $path, string $identity): bool
{
    $handle = @fopen($path, 'xb');
    if (!is_resource($handle)) {
        return false;
    }
    $offset = 0;
    $length = strlen($identity);
    $valid = true;
    try {
        while ($offset < $length) {
            $written = @fwrite($handle, substr($identity, $offset));
            if (!is_int($written) || $written < 1) {
                $valid = false;
                break;
            }
            $offset += $written;
        }
        $valid = $valid && $offset === $length && @fflush($handle);
    } finally {
        fclose($handle);
    }
    if (!$valid) {
        @unlink($path);
    }
    return $valid;
}

/**
 * Reclaim a previous interrupted workset inside the owned private workspace.
 * @return string Canonical reusable directory on the archive filesystem.
 */
function admin_log_archive_prepare_single_file_workspace(): string
{
    $root = admin_log_archive_ensure_root_dir();
    $directory = $root . '/.single-file-work';
    if (is_link($root) || is_link($directory)
        || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
    ) {
        throw new RuntimeException('Archive workspace unavailable.');
    }
    $canonical = realpath($directory);
    if ($canonical === false || dirname($canonical) !== realpath($root)) {
        throw new RuntimeException('Archive workspace unavailable.');
    }
    $marker = $directory . '/.owner';
    $identity = 'php-gallery-single-file-archive-v1';
    $markerStat = @lstat($marker);
    if ($markerStat === false) {
        $entries = new \FilesystemIterator($directory);
        if ($entries->valid()) {
            throw new RuntimeException('Archive workspace ownership unavailable.');
        }
        if (!admin_log_archive_admission_write_owner_marker($marker, $identity)) {
            throw new RuntimeException('Archive workspace ownership unavailable.');
        }
        $markerStat = @lstat($marker);
    } else {
        if ((($markerStat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($markerStat['nlink'] ?? 0) !== 1
            || realpath($marker) !== $marker
        ) {
            throw new RuntimeException('Archive workspace ownership invalid.');
        }
        $markerValue = @file_get_contents(
            $marker,
            false,
            null,
            0,
            ADMIN_LOG_ARCHIVE_ADMISSION_BYTES + 1,
        );
        if ($markerValue !== $identity) {
            // A torn marker is recoverable only when it is the sole regular,
            // single-link entry. This covers a hard stop during its tiny write
            // without treating payload files as proof of workspace ownership.
            $entries = new \FilesystemIterator($directory);
            $entryCount = 0;
            foreach ($entries as $entry) {
                $entryPath = $entry->getPathname();
                $entryStat = @lstat($entryPath);
                if ($entry->getFilename() !== '.owner'
                    || ++$entryCount !== 1
                    || !is_array($entryStat)
                    || (($entryStat['mode'] ?? 0) & 0170000) !== 0100000
                    || (int) ($entryStat['nlink'] ?? 0) !== 1
                    || realpath($entryPath) !== $entryPath
                    || (int) ($entryStat['dev'] ?? -1) !== (int) ($markerStat['dev'] ?? -2)
                    || (int) ($entryStat['ino'] ?? -1) !== (int) ($markerStat['ino'] ?? -2)
                ) {
                    throw new RuntimeException('Archive workspace ownership invalid.');
                }
            }
            clearstatcache(true, $marker);
            $currentMarker = @lstat($marker);
            if ($entryCount !== 1 || !is_array($currentMarker)
                || (($currentMarker['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($currentMarker['nlink'] ?? 0) !== 1
                || (int) ($currentMarker['dev'] ?? -1) !== (int) ($markerStat['dev'] ?? -2)
                || (int) ($currentMarker['ino'] ?? -1) !== (int) ($markerStat['ino'] ?? -2)
                || is_link($marker) || !@unlink($marker)
                || !admin_log_archive_admission_write_owner_marker($marker, $identity)
            ) {
                throw new RuntimeException('Archive workspace ownership unavailable.');
            }
            clearstatcache(true, $marker);
            $markerStat = @lstat($marker);
        }
    }
    if (!is_array($markerStat)
        || (($markerStat['mode'] ?? 0) & 0170000) !== 0100000
        || (int) ($markerStat['nlink'] ?? 0) !== 1
        || realpath($marker) !== $marker
        || @file_get_contents($marker, false, null, 0, strlen($identity) + 1) !== $identity
    ) {
        throw new RuntimeException('Archive workspace ownership invalid.');
    }

    $entries = [];
    foreach (new \FilesystemIterator($directory) as $entry) {
        $name = $entry->getFilename();
        if ($name === '.owner') {
            continue;
        }
        // Libzip appends a six-character token and, on recent versions, .part.
        if (!in_array($name, ['records.json', 'report.html', 'archive.zip'], true)
            && preg_match('/\Aarchive\.zip\.[A-Za-z0-9]{6}(?:\.part)?\z/', $name) !== 1
        ) {
            throw new RuntimeException('Archive workspace contains unavailable data.');
        }
        $path = $entry->getPathname();
        $stat = @lstat($path);
        if (count($entries) >= ADMIN_LOG_ARCHIVE_WORK_FILES_LIMIT
            || !is_array($stat)
            || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($stat['nlink'] ?? 0) !== 1
            || realpath($path) !== $path
            || realpath(dirname($path)) !== $canonical
        ) {
            throw new RuntimeException('Archive workspace contains unavailable data.');
        }
        $entries[] = ['path' => $path, 'stat' => $stat];
    }
    foreach ($entries as $entry) {
        $path = $entry['path'];
        clearstatcache(true, $path);
        $current = @lstat($path);
        $prior = $entry['stat'];
        if (!is_array($current)
            || (($current['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($current['nlink'] ?? 0) !== 1
            || (int) ($current['dev'] ?? -1) !== (int) ($prior['dev'] ?? -2)
            || (int) ($current['ino'] ?? -1) !== (int) ($prior['ino'] ?? -2)
            || (int) ($current['size'] ?? -1) !== (int) ($prior['size'] ?? -2)
            || (int) ($current['mtime'] ?? -1) !== (int) ($prior['mtime'] ?? -2)
            || is_link($path)
            || realpath(dirname($path)) !== $canonical
            || !@unlink($path)
        ) {
            throw new RuntimeException('Archive workspace contains unavailable data.');
        }
    }
    return $directory;
}

/**
 * Write one complete fragment under the fixed single-file workspace ceiling.
 * @param resource $handle Stream positioned at the committed payload tail.
 * @param string $bytes Complete JSON or HTML fragment.
 * @return void Throws before publication when the bound or write cannot be honored.
 */
function admin_log_archive_write_bounded_fragment(mixed $handle, string $bytes): void
{
    $position = ftell($handle);
    $length = strlen($bytes);
    if ($position === false || $length > ADMIN_LOG_ARCHIVE_SINGLE_FILE_BYTES - $position
        || @fwrite($handle, $bytes) !== $length
    ) {
        throw new RuntimeException('Archive workspace budget or write failed.');
    }
}
