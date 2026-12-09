<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_archive_segment_retention.php
 * Module Type: Service
 * Purpose: Retire reconciled segmented Admin log archive days in bounded slices.
 * Responsibilities: Validate index, reconciliation receipt, segment identity and age before publishing reader-blocking retirement state and deleting parts.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services;

use DateTimeImmutable;
use function Gallery\Models\admin_log_archive_model_day_has_live_rows;

/**
 * Cap payload bytes hashed for one segment-retirement decision.
 * Type: int. Units: bytes per segment.
 * Scope: verified published segment retirement.
 * Consumers: bounded segment SHA-256 verification before deletion.
 * Rationale: refuse unexpected oversized segments rather than hash them without a finite work bound.
 */
const ADMIN_LOG_SEGMENT_RETENTION_MAX_BYTES = 8388608;

/**
 * Limit segment validation and deletion progress per maintenance request.
 * Type: int. Units: segments per slice.
 * Scope: one maintenance request.
 * Consumers: validation and deletion cursor advancement.
 * Rationale: cap repeated filesystem and hash work between scheduler ticks.
 */
const ADMIN_LOG_SEGMENT_RETENTION_SEGMENTS_PER_SLICE = 4;

/**
 * Fix the memory footprint of each streaming segment hash.
 * Type: int. Units: bytes per read.
 * Scope: one segment SHA-256 operation.
 * Consumers: bounded streaming hash verification.
 * Rationale: keep hashing memory use constant.
 */
const ADMIN_LOG_SEGMENT_RETENTION_HASH_CHUNK_BYTES = 65536;

/**
 * Bound index segment metadata and cursor range.
 * Type: int. Units: indexed segment records.
 * Scope: one published segmented archive day.
 * Consumers: index retention bounds.
 * Rationale: match the producer's fixed 4096-segment day-index ceiling.
 */
const ADMIN_LOG_SEGMENT_RETENTION_MAX_SEGMENTS = 4096;

/**
 * Bound day-index parsing before its structural validator runs.
 * Type: int. Units: bytes for one day-index JSON file.
 * Scope: published segmented archive metadata reads.
 * Consumers: preflight before the archive-job index parser opens the file.
 * Rationale: bound metadata allocation for the producer's maximum segment count.
 */
const ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES = 2097152;

/** Return the adjacent retirement marker path for one canonical day.
 * @param string $directory Canonical published segmented day directory.
 * @return string Absolute marker path.
 */
function admin_log_archive_segment_retention_marker_path(string $directory): string
{
    return $directory . DIRECTORY_SEPARATOR . '.retirement-state.json';
}

/** Read a bounded retirement marker; malformed state blocks automatic deletion.
 * @param string $path Marker path under the published archive directory.
 * @return array<string,mixed>|null Valid marker, empty array when malformed, or null when absent.
 */
function admin_log_archive_segment_retention_read_marker(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    if (is_link($path)) {
        return [];
    }
    $raw = @file_get_contents($path, false, null, 0, 4097);
    if (!is_string($raw) || strlen($raw) > 4096) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/** Atomically publish bounded segment retirement progress.
 * @param string $path Marker path under the canonical published day directory.
 * @param array{format:string,date:string,state:string,published_at:string,next_segment:int,segment_count:int,updated_at:string,max_segment_mtime?:int} $state Versioned retirement state.
 * @return bool True when state is durably renamed into place.
 */
function admin_log_archive_segment_retention_write_marker(string $path, array $state): bool
{
    $temporary = $path . '.tmp';
    $date = (string) ($state['date'] ?? '');
    $configuredRoot = admin_log_archive_root_dir();
    $root = realpath($configuredRoot);
    $directory = dirname($path);
    $expectedDirectory = $root === false ? '' : $root . DIRECTORY_SEPARATOR
        . substr($date, 0, 4) . DIRECTORY_SEPARATOR . substr($date, 5, 2)
        . DIRECTORY_SEPARATOR . '.admin-logs-' . $date . '.segments';
    if (!admin_log_archive_retention_valid_date($date)
        || $root === false || $configuredRoot !== $root
        || is_link($configuredRoot) || is_link(dirname($configuredRoot))
        || realpath(dirname($configuredRoot)) !== dirname($configuredRoot)
        || is_link($directory) || $directory !== $expectedDirectory
        || realpath($directory) !== $expectedDirectory
        || $path !== admin_log_archive_segment_retention_marker_path($directory)
        || is_link($path) || is_link($temporary)
    ) {
        return false;
    }
    try {
        $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    } catch (\Throwable) {
        return false;
    }
    $encoded = $json . "\n";
    if (strlen($encoded) > 4096) {
        return false;
    }
    $markerStat = file_exists($path) ? @lstat($path) : null;
    if (is_array($markerStat)
        && ((($markerStat['mode'] ?? 0) & 0170000) !== 0100000
            || ($markerStat['nlink'] ?? 0) !== 1)
    ) {
        return false;
    }
    if (file_exists($temporary)) {
        $stat = @lstat($temporary);
        $prior = @file_get_contents($temporary, false, null, 0, 4097);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || ($stat['nlink'] ?? 0) !== 1 || !is_string($prior)
            || strlen($prior) > 4096
        ) {
            return false;
        }
        if ($prior !== $encoded) {
            clearstatcache(true, $temporary);
            $current = @lstat($temporary);
            if (!is_array($current)
                || !admin_log_archive_segment_retention_same_file($stat, $current)
                || !@unlink($temporary)
            ) {
                return false;
            }
        } else {
            clearstatcache(true, $temporary);
            $current = @lstat($temporary);
            if (!is_array($current)
                || !admin_log_archive_segment_retention_same_file($stat, $current)
            ) {
                return false;
            }
            $temporaryIdentity = $current;
        }
    }
    if (!file_exists($temporary)) {
        $handle = @fopen($temporary, 'xb');
        if (!is_resource($handle)) {
            return false;
        }
        $written = @fwrite($handle, $encoded);
        $flushed = @fflush($handle);
        $openStat = @fstat($handle);
        fclose($handle);
        clearstatcache(true, $temporary);
        $writtenStat = @lstat($temporary);
        if ($written !== strlen($encoded) || !$flushed || !is_array($openStat)
            || !is_array($writtenStat)
            || !admin_log_archive_segment_retention_same_file($openStat, $writtenStat)
        ) {
            return false;
        }
        $temporaryIdentity = $writtenStat;
    }
    clearstatcache(true, $temporary);
    $temporaryCurrent = @lstat($temporary);
    $temporaryContents = @file_get_contents($temporary, false, null, 0, 4097);
    clearstatcache(true, $path);
    $markerCurrent = @lstat($path);
    if (!is_array($temporaryIdentity ?? null) || !is_array($temporaryCurrent)
        || !admin_log_archive_segment_retention_same_file($temporaryIdentity, $temporaryCurrent)
        || $temporaryContents !== $encoded
        || (is_array($markerStat)
            ? (!is_array($markerCurrent)
                || !admin_log_archive_segment_retention_same_file($markerStat, $markerCurrent))
            : ($markerCurrent !== false || is_link($path)))
    ) {
        return false;
    }
    return @rename($temporary, $path);
}

/** Parse a strict application SQL timestamp without accepting normalized dates.
 * @param string $timestamp Candidate YYYY-MM-DD HH:MM:SS value.
 * @return int|null Unix timestamp for an exact valid value.
 */
function admin_log_archive_segment_retention_parse_timestamp(string $timestamp): ?int
{
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $timestamp) !== 1) {
        return null;
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp);
    $errors = DateTimeImmutable::getLastErrors();
    if ($parsed === false || (is_array($errors)
        && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
        || $parsed->format('Y-m-d H:i:s') !== $timestamp
    ) {
        return null;
    }
    return $parsed->getTimestamp();
}

/** Compare a path's current stat identity with a prior regular-file stat.
 * @param array<string|int,int> $expected Prior lstat identity.
 * @param array<string|int,int> $actual New lstat identity.
 * @return bool True when regular-file identity and indexed size remain unchanged.
 */
function admin_log_archive_segment_retention_same_file(array $expected, array $actual): bool
{
    return (($actual['mode'] ?? 0) & 0170000) === 0100000
        && ($actual['nlink'] ?? 0) === 1
        && ($actual['dev'] ?? null) === ($expected['dev'] ?? null)
        && ($actual['ino'] ?? null) === ($expected['ino'] ?? null)
        && ($actual['size'] ?? null) === ($expected['size'] ?? null)
        && ($actual['mtime'] ?? null) === ($expected['mtime'] ?? null);
}

/** Stream a bounded segment hash and return its final stat identity.
 * @param string $path Segment path inside a canonical published day directory.
 * @param int $indexedBytes Expected byte size from the immutable day index.
 * @param float $deadline Absolute microtime deadline.
 * @return array{sha256:string,stat:array<string|int,int>} Valid digest and stable post-read stat, or empty when unavailable.
 */
function admin_log_archive_segment_retention_hash(
    string $path,
    int $indexedBytes,
    float $deadline,
): array {
    if ($indexedBytes < 1 || $indexedBytes > ADMIN_LOG_SEGMENT_RETENTION_MAX_BYTES
        || is_link($path)
    ) {
        return ['sha256' => '', 'stat' => []];
    }
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] ?? 0) & 0170000) !== 0100000
        || ($before['nlink'] ?? 0) !== 1 || (int) ($before['size'] ?? -1) !== $indexedBytes
    ) {
        return ['sha256' => '', 'stat' => []];
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return ['sha256' => '', 'stat' => []];
    }
    $opened = @fstat($handle);
    if (!is_array($opened) || !admin_log_archive_segment_retention_same_file($before, $opened)) {
        fclose($handle);
        return ['sha256' => '', 'stat' => []];
    }
    $context = hash_init('sha256');
    $bytes = 0;
    $valid = true;
    while (!feof($handle)) {
        if (microtime(true) >= $deadline) {
            $valid = false;
            break;
        }
        $chunk = @fread($handle, ADMIN_LOG_SEGMENT_RETENTION_HASH_CHUNK_BYTES);
        if (!is_string($chunk) || ($chunk === '' && !feof($handle))) {
            $valid = false;
            break;
        }
        $bytes += strlen($chunk);
        if ($bytes > $indexedBytes) {
            $valid = false;
            break;
        }
        hash_update($context, $chunk);
    }
    fclose($handle);
    clearstatcache(true, $path);
    $after = @lstat($path);
    if (!$valid || $bytes !== $indexedBytes || !is_array($after)
        || !admin_log_archive_segment_retention_same_file($before, $after)
    ) {
        return ['sha256' => '', 'stat' => []];
    }
    return ['sha256' => hash_final($context), 'stat' => $after];
}

/** Validate completed reconciliation metadata for every indexed segment.
 * @param array<string,mixed> $cleanup Published day cleanup receipt.
 * @param int $segmentCount Number of segments in the day index.
 * @return bool True only when the exact current receipt schema confirms all segments.
 */
function admin_log_archive_segment_retention_reconciled(
    array $cleanup,
    int $segmentCount,
): bool {
    if (($cleanup['format'] ?? null) !== 'php-gallery-admin-log-segment-cleanup-v1'
        || (int) ($cleanup['segment_count'] ?? -1) !== $segmentCount
        || !is_string($cleanup['updated_at'] ?? null)
        || (int) ($cleanup['confirmed_deleted_rows'] ?? -1) < 0
    ) {
        return false;
    }
    if (admin_log_archive_segment_retention_parse_timestamp($cleanup['updated_at']) === null) {
        return false;
    }
    $expected = $segmentCount === 0 ? [] : range(1, $segmentCount);
    $rawCompleted = $cleanup['completed_segments'] ?? null;
    if (!is_array($rawCompleted) || !array_is_list($rawCompleted)) {
        return false;
    }
    foreach ($rawCompleted as $part) {
        if (!is_int($part)) {
            return false;
        }
    }
    $completed = array_values($rawCompleted);
    sort($completed);
    return $segmentCount > 0 && $completed === $expected;
}

/** Remove only recognized segmented archive metadata after all payload parts retire.
 * @param string $directory Canonical published or retired segmented day directory.
 * @param string $date Canonical YYYY-MM-DD day identity.
 * @param array<string,mixed> $marker Durable retired state containing published receipt digests and metadata cursor.
 * @param float $deadline Absolute microtime deadline.
 * @return array{done:bool,reason:string,metadata_next:int} Metadata cleanup progress; unknown files are retained.
 */
function admin_log_archive_segment_retention_finalize_metadata(
    string $directory,
    string $date,
    array $marker,
    float $deadline,
): array {
    $files = ['checkpoint.json', '.cleanup-state.json', '.worker.lock', 'day-index.json'];
    if (($marker['format'] ?? null) !== 'php-gallery-admin-log-segment-retirement-v1'
        || ($marker['date'] ?? null) !== $date
        || ($marker['state'] ?? null) !== 'retired'
        || !preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['index_sha256'] ?? ''))
        || !preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['cleanup_sha256'] ?? ''))
    ) {
        return ['done' => true, 'reason' => 'retirement_marker_unrecognized', 'metadata_next' => 0];
    }
    $cursor = $marker['metadata_next'] ?? 0;
    if (!is_int($cursor) || $cursor < 0 || $cursor > count($files)) {
        return ['done' => true, 'reason' => 'retirement_metadata_cursor_invalid', 'metadata_next' => 0];
    }
    while ($cursor < count($files) && microtime(true) < $deadline) {
        $name = $files[$cursor];
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $marker['metadata_next'] = $cursor;
        $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        if (!admin_log_archive_segment_retention_write_marker(
            admin_log_archive_segment_retention_marker_path($directory),
            $marker,
        )) {
            return ['done' => true, 'reason' => 'retirement_marker_write_failed', 'metadata_next' => $cursor];
        }
        if (file_exists($path) || is_link($path)) {
            clearstatcache(true, $path);
            $before = @lstat($path);
            if (is_link($path) || !is_array($before)
                || (($before['mode'] ?? 0) & 0170000) !== 0100000
                || ($before['nlink'] ?? 0) !== 1
            ) {
                return ['done' => true, 'reason' => 'retired_metadata_unrecognized', 'metadata_next' => $cursor];
            }
            $valid = false;
            if ($name === '.worker.lock') {
                $handle = @fopen($path, 'r+');
                if (!is_resource($handle) || !@flock($handle, LOCK_EX | LOCK_NB)) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                    return ['done' => true, 'reason' => 'retired_worker_lock_busy', 'metadata_next' => $cursor];
                }
                $opened = @fstat($handle);
                clearstatcache(true, $path);
                $current = @lstat($path);
                $valid = is_array($opened) && is_array($current)
                    && admin_log_archive_segment_retention_same_file($before, $opened)
                    && admin_log_archive_segment_retention_same_file($before, $current);
                if ($valid && @unlink($path)) {
                    $cursor++;
                    $marker['metadata_next'] = $cursor;
                    $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
                    $written = admin_log_archive_segment_retention_write_marker(
                        admin_log_archive_segment_retention_marker_path($directory),
                        $marker,
                    );
                    @flock($handle, LOCK_UN);
                    fclose($handle);
                    if (!$written) {
                        return ['done' => true, 'reason' => 'retirement_marker_write_failed', 'metadata_next' => $cursor - 1];
                    }
                    continue;
                }
                @flock($handle, LOCK_UN);
                fclose($handle);
                return ['done' => true, 'reason' => 'retired_worker_lock_changed', 'metadata_next' => $cursor];
            }
            if ($name === '.cleanup-state.json') {
                $raw = @file_get_contents($path, false, null, 0, 65537);
                $cleanup = is_string($raw) && strlen($raw) <= 65536
                    ? json_decode($raw, true)
                    : null;
                $valid = is_string($raw)
                    && hash_equals((string) ($marker['cleanup_sha256'] ?? ''), hash('sha256', $raw))
                    && is_array($cleanup)
                    && admin_log_archive_segment_retention_reconciled(
                        $cleanup,
                        (int) ($marker['segment_count'] ?? -1),
                    );
            } elseif ($name === 'day-index.json') {
                $raw = @file_get_contents(
                    $path,
                    false,
                    null,
                    0,
                    ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES + 1,
                );
                $index = is_string($raw) && strlen($raw) <= ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES
                    ? json_decode($raw, true)
                    : null;
                $valid = is_string($raw)
                    && hash_equals((string) ($marker['index_sha256'] ?? ''), hash('sha256', $raw))
                    && is_array($index)
                    && ($index['format'] ?? null) === 'php-gallery-admin-log-segments-v1'
                    && ($index['date'] ?? null) === $date
                    && ($index['published_at'] ?? null) === ($marker['published_at'] ?? null)
                    && count((array) ($index['segments'] ?? [])) === (int) ($marker['segment_count'] ?? -1);
            } elseif ($name === 'checkpoint.json') {
                $raw = @file_get_contents($path, false, null, 0, ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES + 1);
                $checkpoint = is_string($raw) && strlen($raw) <= ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES
                    ? json_decode($raw, true)
                    : null;
                $valid = is_array($checkpoint)
                    && ($checkpoint['format'] ?? null) === 'php-gallery-admin-log-segments-v1'
                    && ($checkpoint['date'] ?? null) === $date
                    && ($checkpoint['phase'] ?? null) === 'verified'
                    && count((array) ($checkpoint['segments'] ?? [])) === (int) ($marker['segment_count'] ?? -1);
            }
            clearstatcache(true, $path);
            $current = @lstat($path);
            if (!$valid || !is_array($current)
                || !admin_log_archive_segment_retention_same_file($before, $current)
            ) {
                return ['done' => true, 'reason' => 'retired_metadata_unrecognized', 'metadata_next' => $cursor];
            }
            if (!@unlink($path)) {
                return ['done' => true, 'reason' => 'retired_metadata_unlink_failed', 'metadata_next' => $cursor];
            }
        }
        $cursor++;
        $marker['metadata_next'] = $cursor;
        $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        if (!admin_log_archive_segment_retention_write_marker(
            admin_log_archive_segment_retention_marker_path($directory),
            $marker,
        )) {
            return ['done' => true, 'reason' => 'retirement_marker_write_failed', 'metadata_next' => $cursor - 1];
        }
    }
    if ($cursor < count($files)) {
        return ['done' => false, 'reason' => 'metadata_cleanup_progress', 'metadata_next' => $cursor];
    }
    $handle = @opendir($directory);
    if (!is_resource($handle)) {
        return ['done' => true, 'reason' => 'retired_directory_unavailable', 'metadata_next' => $cursor];
    }
    $onlyMarker = true;
    while (($entry = readdir($handle)) !== false) {
        if ($entry !== '.' && $entry !== '..'
            && $entry !== '.retirement-state.json'
        ) {
            $onlyMarker = false;
            break;
        }
    }
    closedir($handle);
    if (!$onlyMarker || microtime(true) >= $deadline) {
        return ['done' => true, 'reason' => 'retired_unknown_content_preserved', 'metadata_next' => $cursor];
    }
    $markerPath = admin_log_archive_segment_retention_marker_path($directory);
    clearstatcache(true, $markerPath);
    $markerStat = @lstat($markerPath);
    $markerRaw = @file_get_contents($markerPath, false, null, 0, 4097);
    $decodedMarker = is_string($markerRaw) && strlen($markerRaw) <= 4096
        ? json_decode($markerRaw, true)
        : null;
    $root = realpath(admin_log_archive_root_dir());
    $parent = dirname($directory);
    if (!is_array($markerStat) || is_link($markerPath)
        || (($markerStat['mode'] ?? 0) & 0170000) !== 0100000
        || ($markerStat['nlink'] ?? 0) !== 1
        || !is_array($decodedMarker)
        || ($decodedMarker['state'] ?? null) !== 'retired'
        || ($decodedMarker['date'] ?? null) !== $date
        || ($decodedMarker['metadata_next'] ?? null) !== count($files)
        || $root === false || is_link(admin_log_archive_root_dir())
        || is_link($parent) || realpath($parent) !== $parent
        || realpath($directory) !== $directory
    ) {
        return ['done' => true, 'reason' => 'retirement_marker_unrecognized', 'metadata_next' => $cursor];
    }
    clearstatcache(true, $markerPath);
    $markerCurrent = @lstat($markerPath);
    if (!is_array($markerCurrent)
        || !admin_log_archive_segment_retention_same_file($markerStat, $markerCurrent)
        || !@unlink($markerPath)
    ) {
        return ['done' => true, 'reason' => 'retirement_marker_unlink_failed', 'metadata_next' => $cursor];
    }
    if (@rmdir($directory)) {
        return ['done' => true, 'reason' => 'retired_directory_removed', 'metadata_next' => $cursor];
    }
    if (!file_exists($markerPath) && !is_link($markerPath)) {
        $restore = @fopen($markerPath, 'xb');
        if (is_resource($restore)) {
            @fwrite($restore, $markerRaw);
            @fflush($restore);
            fclose($restore);
        }
    }
    return ['done' => true, 'reason' => 'retired_directory_not_empty', 'metadata_next' => $cursor];
}

/** Advance safe expiration of one immutable, fully reconciled segmented day.
 * Must be called under the shared Admin log archive maintenance worker lock.
 * @param string $date Canonical YYYY-MM-DD archive day identity.
 * @param int $cutoff Unix completion cutoff; published_at must be older.
 * @param float $deadline Absolute microtime deadline for bounded hash and delete work.
 * @return array{ok:bool,done:bool,reason:string,deleted_files:int,deleted_bytes:int,next_segment:int} Bounded retirement progress and confirmed logical removals.
 */
function admin_log_archive_segment_retention_slice(
    string $date,
    int $cutoff,
    float $deadline,
): array {
    if (!admin_log_archive_retention_valid_date($date)) {
        return ['ok' => false, 'done' => true, 'reason' => 'invalid_or_unavailable', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $configuredRoot = admin_log_archive_root_dir();
    $protectedParent = dirname($configuredRoot);
    $root = realpath($configuredRoot);
    if ($root === false || $configuredRoot !== $root
        || is_link($configuredRoot) || is_link($protectedParent)
        || realpath($protectedParent) !== $protectedParent
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'archive_root_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $yearDirectory = $root . DIRECTORY_SEPARATOR . substr($date, 0, 4);
    $monthDirectory = $yearDirectory . DIRECTORY_SEPARATOR . substr($date, 5, 2);
    $directory = $monthDirectory . DIRECTORY_SEPARATOR . '.admin-logs-' . $date . '.segments';
    if (!is_dir($directory)) {
        return ['ok' => true, 'done' => true, 'reason' => 'not_segmented', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (is_link($yearDirectory) || is_link($monthDirectory) || is_link($directory)
        || realpath($yearDirectory) !== $yearDirectory
        || realpath($monthDirectory) !== $monthDirectory
        || realpath($directory) !== $directory
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'canonical_path_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $markerPath = admin_log_archive_segment_retention_marker_path($directory);
    $marker = admin_log_archive_segment_retention_read_marker($markerPath);
    if (is_array($marker) && $marker === []) {
        return ['ok' => false, 'done' => true, 'reason' => 'retirement_marker_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (is_array($marker)
        && (($marker['format'] ?? null) !== 'php-gallery-admin-log-segment-retirement-v1'
            || ($marker['date'] ?? null) !== $date
            || !is_string($marker['published_at'] ?? null)
            || (int) ($marker['segment_count'] ?? -1) < 1
            || !in_array($marker['state'] ?? null, ['validating', 'retiring', 'retired'], true))
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'retirement_marker_mismatch', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (is_array($marker) && ($marker['state'] ?? null) === 'retired') {
        if (admin_log_archive_segment_retention_parse_timestamp($marker['published_at']) === null
            || (int) (admin_log_archive_segment_retention_parse_timestamp($marker['published_at']) ?? PHP_INT_MAX) >= $cutoff
            || !preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['index_sha256'] ?? ''))
            || !preg_match('/^[a-f0-9]{64}$/D', (string) ($marker['cleanup_sha256'] ?? ''))
        ) {
            return ['ok' => false, 'done' => true, 'reason' => 'retirement_marker_mismatch', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
        }
        $finalized = admin_log_archive_segment_retention_finalize_metadata(
            $directory,
            $date,
            $marker,
            $deadline,
        );
        return ['ok' => true, 'done' => (bool) ($finalized['done'] ?? true), 'reason' => (string) ($finalized['reason'] ?? 'retired'), 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => (int) ($marker['next_segment'] ?? 0)];
    }
    if (!function_exists(__NAMESPACE__ . '\\admin_log_archive_job_published_index')) {
        return ['ok' => false, 'done' => true, 'reason' => 'index_service_unavailable', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $indexPath = $directory . DIRECTORY_SEPARATOR . 'day-index.json';
    if (!file_exists($indexPath) && !is_link($indexPath) && $marker === null) {
        $entries = @opendir($directory);
        if (is_resource($entries)) {
            $empty = true;
            while (($entry = readdir($entries)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    $empty = false;
                    break;
                }
            }
            closedir($entries);
            if ($empty && @rmdir($directory)) {
                return ['ok' => true, 'done' => true, 'reason' => 'empty_published_dir_removed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
            }
        }
        return ['ok' => true, 'done' => true, 'reason' => 'index_missing_unknown_content_preserved', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    clearstatcache(true, $indexPath);
    $indexStat = @lstat($indexPath);
    if (!is_array($indexStat) || is_link($indexPath)
        || (($indexStat['mode'] ?? 0) & 0170000) !== 0100000
        || ($indexStat['nlink'] ?? 0) !== 1
        || ($indexStat['size'] ?? 0) < 1
        || ($indexStat['size'] ?? PHP_INT_MAX) > ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'day_index_unavailable', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $published = admin_log_archive_job_published_index($date);
    if (empty($published['ok'])) {
        return ['ok' => true, 'done' => true, 'reason' => 'not_segmented', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    clearstatcache(true, $indexPath);
    $indexAfter = @lstat($indexPath);
    if (!is_array($indexAfter)
        || !admin_log_archive_segment_retention_same_file($indexStat, $indexAfter)
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'day_index_changed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $index = (array) ($published['index'] ?? []);
    $indexRaw = @file_get_contents(
        $indexPath,
        false,
        null,
        0,
        ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES + 1,
    );
    $parsedIndex = is_string($indexRaw)
        && strlen($indexRaw) <= ADMIN_LOG_SEGMENT_RETENTION_MAX_INDEX_BYTES
        ? json_decode($indexRaw, true)
        : null;
    $cleanupPath = $directory . DIRECTORY_SEPARATOR . '.cleanup-state.json';
    clearstatcache(true, $cleanupPath);
    $cleanupStat = @lstat($cleanupPath);
    $cleanupRaw = is_array($cleanupStat)
        && (($cleanupStat['mode'] ?? 0) & 0170000) === 0100000
        && ($cleanupStat['nlink'] ?? 0) === 1
        && ($cleanupStat['size'] ?? PHP_INT_MAX) <= 65536
        ? @file_get_contents($cleanupPath, false, null, 0, 65537)
        : false;
    $parsedCleanup = is_string($cleanupRaw) && strlen($cleanupRaw) <= 65536
        ? json_decode($cleanupRaw, true)
        : null;
    clearstatcache(true, $indexPath);
    $indexCurrent = @lstat($indexPath);
    clearstatcache(true, $cleanupPath);
    $cleanupCurrent = @lstat($cleanupPath);
    if (!is_string($indexRaw) || !is_array($parsedIndex) || $parsedIndex !== $index
        || !is_array($indexCurrent)
        || !admin_log_archive_segment_retention_same_file($indexStat, $indexCurrent)
        || !is_string($cleanupRaw) || !is_array($parsedCleanup)
        || $parsedCleanup !== ($published['cleanup'] ?? null)
        || !is_array($cleanupStat) || !is_array($cleanupCurrent)
        || !admin_log_archive_segment_retention_same_file($cleanupStat, $cleanupCurrent)
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'published_metadata_changed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $indexSha256 = hash('sha256', $indexRaw);
    $cleanupSha256 = hash('sha256', $cleanupRaw);
    $rawSegments = $index['segments'] ?? null;
    if (!is_array($rawSegments) || !array_is_list($rawSegments)) {
        return ['ok' => false, 'done' => true, 'reason' => 'segment_index_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $segments = $rawSegments;
    $segmentCount = count($segments);
    $publishedAt = $index['published_at'] ?? null;
    if (($index['format'] ?? null) !== 'php-gallery-admin-log-segments-v1'
        || ($index['date'] ?? null) !== $date
        || $segmentCount < 1 || $segmentCount > ADMIN_LOG_SEGMENT_RETENTION_MAX_SEGMENTS
        || !is_string($publishedAt)
        || !admin_log_archive_segment_retention_reconciled((array) ($published['cleanup'] ?? []), $segmentCount)
        || admin_log_archive_model_day_has_live_rows($date) !== false
    ) {
        return ['ok' => true, 'done' => true, 'reason' => 'reconciliation_or_live_rows', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $publishedTimestamp = admin_log_archive_segment_retention_parse_timestamp($publishedAt);
    if ($publishedTimestamp === null) {
        return ['ok' => false, 'done' => true, 'reason' => 'published_at_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if ($publishedTimestamp >= $cutoff) {
        return ['ok' => true, 'done' => true, 'reason' => 'retention_not_due', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if ((string) ($published['path'] ?? '') !== $directory
        || is_link($directory) || realpath($directory) !== $directory
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'canonical_path_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    $markerPath = admin_log_archive_segment_retention_marker_path($directory);
    if (is_array($marker)
        && (($marker['format'] ?? null) !== 'php-gallery-admin-log-segment-retirement-v1'
            || ($marker['date'] ?? null) !== $date
            || ($marker['published_at'] ?? null) !== $publishedAt
            || (int) ($marker['segment_count'] ?? -1) !== $segmentCount
            || ($marker['index_sha256'] ?? null) !== $indexSha256
            || ($marker['cleanup_sha256'] ?? null) !== $cleanupSha256
            || !in_array($marker['state'] ?? null, ['validating', 'retiring', 'retired'], true))
    ) {
        return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_mismatch', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (is_array($marker) && ($marker['state'] ?? null) === 'retiring'
        && (!is_int($marker['next_segment'] ?? null)
            || $marker['next_segment'] < 1 || $marker['next_segment'] > $segmentCount + 1)
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'retirement_marker_mismatch', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (($marker['state'] ?? null) === 'retired') {
        return ['ok' => true, 'done' => true, 'reason' => 'retired', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $segmentCount + 1];
    }
    $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
    if ($marker === null) {
        $marker = [
            'format' => 'php-gallery-admin-log-segment-retirement-v1',
            'date' => $date,
            'state' => 'validating',
            'published_at' => $publishedAt,
            'next_segment' => 1,
            'segment_count' => $segmentCount,
            'updated_at' => $now,
            'max_segment_mtime' => 0,
            'index_sha256' => $indexSha256,
            'cleanup_sha256' => $cleanupSha256,
            'metadata_next' => 0,
        ];
        if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
            return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 1];
        }
    }
    $deletedFiles = 0;
    $deletedBytes = 0;
    $handled = 0;
    $maxSegmentMtime = max(0, (int) ($marker['max_segment_mtime'] ?? 0));
    if (($marker['state'] ?? '') === 'validating'
        && (!is_int($marker['next_segment'] ?? null)
            || $marker['next_segment'] < 1 || $marker['next_segment'] > $segmentCount + 1
            || !is_int($marker['max_segment_mtime'] ?? null)
            || ($marker['max_segment_mtime'] ?? 0) < 0)
    ) {
        return ['ok' => false, 'done' => true, 'reason' => 'retirement_marker_mismatch', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 0];
    }
    if (($marker['state'] ?? '') === 'validating') {
        $part = max(1, (int) ($marker['next_segment'] ?? 1));
        while ($part <= $segmentCount && $handled < ADMIN_LOG_SEGMENT_RETENTION_SEGMENTS_PER_SLICE
            && microtime(true) < $deadline
        ) {
            $segment = (array) ($segments[$part - 1] ?? []);
            $number = (int) ($segment['segment_number'] ?? 0);
            $name = (string) ($segment['file'] ?? '');
            $bytes = $segment['bytes'] ?? null;
            $expectedHash = strtolower((string) ($segment['sha256'] ?? ''));
            if ($number !== $part || $name !== sprintf('segment-%06d.zip', $part)
                || !is_int($bytes)
                || !preg_match('/^[a-f0-9]{64}$/D', $expectedHash)
            ) {
                return ['ok' => false, 'done' => false, 'reason' => 'segment_index_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $part];
            }
            $candidate = admin_log_archive_segment_retention_hash(
                $directory . DIRECTORY_SEPARATOR . $name,
                $bytes,
                $deadline,
            );
            if (($candidate['sha256'] ?? '') === ''
                || !hash_equals($expectedHash, (string) $candidate['sha256'])
            ) {
                $deferred = microtime(true) >= $deadline;
                return ['ok' => !$deferred, 'done' => !$deferred, 'reason' => $deferred ? 'segment_validation_progress' : 'segment_integrity_invalid', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $part];
            }
            $maxSegmentMtime = max($maxSegmentMtime, (int) ($candidate['stat']['mtime'] ?? 0));
            $part++;
            $handled++;
            $marker['next_segment'] = $part;
            $marker['max_segment_mtime'] = $maxSegmentMtime;
            $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
                return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $part - 1];
            }
        }
        if ($part <= $segmentCount) {
            return ['ok' => true, 'done' => false, 'reason' => 'segment_validation_progress', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $part];
        }
        if (max($publishedTimestamp, $maxSegmentMtime) >= $cutoff) {
            return ['ok' => true, 'done' => true, 'reason' => 'retention_not_due', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => $part];
        }
        $marker['state'] = 'retiring';
        $marker['next_segment'] = 1;
        $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
            return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => 0, 'deleted_bytes' => 0, 'next_segment' => 1];
        }
    }
    $part = max(1, (int) ($marker['next_segment'] ?? 1));
    while ($part <= $segmentCount && $handled < ADMIN_LOG_SEGMENT_RETENTION_SEGMENTS_PER_SLICE
        && microtime(true) < $deadline
    ) {
        $segment = (array) ($segments[$part - 1] ?? []);
        $name = (string) ($segment['file'] ?? '');
        $bytes = $segment['bytes'] ?? null;
        $expectedHash = strtolower((string) ($segment['sha256'] ?? ''));
        if ($name !== sprintf('segment-%06d.zip', $part)
            || !is_int($bytes)
            || !preg_match('/^[a-f0-9]{64}$/D', $expectedHash)
        ) {
            return ['ok' => false, 'done' => false, 'reason' => 'segment_index_invalid', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
        }
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (file_exists($path) || is_link($path)) {
            $candidate = admin_log_archive_segment_retention_hash($path, $bytes, $deadline);
            if (($candidate['sha256'] ?? '') === ''
                || !hash_equals($expectedHash, (string) $candidate['sha256'])
            ) {
                $deferred = microtime(true) >= $deadline;
                return ['ok' => !$deferred, 'done' => !$deferred, 'reason' => $deferred ? 'segment_retirement_progress' : 'segment_integrity_invalid', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
            }
            $stat = (array) ($candidate['stat'] ?? []);
            $marker['next_segment'] = $part;
            $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
                return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
            }
            clearstatcache(true, $path);
            $current = @lstat($path);
            if (!is_array($current) || is_link($path)
                || !admin_log_archive_segment_retention_same_file($stat, $current)
                || is_link($directory) || realpath($directory) !== $directory
            ) {
                return ['ok' => false, 'done' => false, 'reason' => 'segment_identity_changed', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
            }
            if (!@unlink($path)) {
                return ['ok' => false, 'done' => false, 'reason' => 'segment_unlink_failed', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
            }
            $deletedFiles++;
            $deletedBytes += max(0, $bytes);
        }
        $part++;
        $marker['next_segment'] = $part;
        $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
            return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part - 1];
        }
        $handled++;
    }
    if ($part > $segmentCount) {
        $marker['state'] = 'retired';
        $marker['next_segment'] = $segmentCount + 1;
        $marker['metadata_next'] = 0;
        $marker['updated_at'] = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        if (!admin_log_archive_segment_retention_write_marker($markerPath, $marker)) {
            return ['ok' => false, 'done' => false, 'reason' => 'retirement_marker_write_failed', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
        }
        $finalized = admin_log_archive_segment_retention_finalize_metadata(
            $directory,
            $date,
            $marker,
            $deadline,
        );
        return ['ok' => true, 'done' => (bool) ($finalized['done'] ?? true), 'reason' => (string) ($finalized['reason'] ?? 'retired'), 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $segmentCount + 1];
    }
    return ['ok' => true, 'done' => false, 'reason' => 'segment_retirement_progress', 'deleted_files' => $deletedFiles, 'deleted_bytes' => $deletedBytes, 'next_segment' => $part];
}
