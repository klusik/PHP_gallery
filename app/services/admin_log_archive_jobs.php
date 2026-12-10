<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_log_archive_jobs.php
 * Module Type: Service
 *
 * Purpose:
 *   Builds large Admin log day archives in durable, bounded, independently
 *   verifiable ZIP segments and atomically publishes a day index.
 *
 * Responsibilities:
 *   - Persist one deterministic archive job and recover its checkpoints
 *   - Bound row, segment, workspace, metadata and verification costs
 *   - Publish only after every segment and exact row identity are verified
 *   - Reconcile interrupted scratch files before the next worker attempt
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in this repository)
 *
 * Notes:
 *   PHP 8.1 ZipArchive exposes file-backed addFile() but no bounded write-entry
 *   stream. This service therefore compresses independently verified files
 *   capped to one segment; close() cannot process an entire unbounded day.
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use ZipArchive;
use function Gallery\Core\now_sql;
use function Gallery\Models\admin_log_archive_job_row_fingerprint;
use function Gallery\Models\admin_log_archive_job_delete_exact_rows;
use function Gallery\Models\admin_log_archive_job_model_row_batch;

/**
 * Name the single deterministic workspace for resumable Admin log archival.
 * Type: string. Units: canonical child directory name.
 * Scope: the Admin log archive root.
 * Consumers: admission, slice execution and crash reconciliation.
 * Rationale: prevent retries from allocating a second full work area.
 */
const ADMIN_LOG_ARCHIVE_JOB_WORKSPACE = '.admin-log-archive-job-v1';
/**
 * Cap total staged and published bytes for one segmented archive job.
 * Type: integer. Units: bytes.
 * Scope: one Admin log day plus bounded metadata and reserved scratch.
 * Consumers: segment admission, publication and workspace reconciliation.
 * Rationale: stop safely before archive work can consume unbounded disk.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES = 134217728;
/**
 * Cap an individual file-backed serialization or ZIP scratch member.
 * Type: integer. Units: bytes per scratch file.
 * Scope: one archive worker slice.
 * Consumers: source staging, ZIP close and crash recovery cleanup.
 * Rationale: bound disk use while ZipArchive finalizes one segment.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES = 8388608;
/**
 * Cap combined uncompressed JSONL and HTML source bytes in one segment.
 * Type: integer. Units: bytes per segment source pair.
 * Scope: one independently compressed segment.
 * Consumers: row writer and segment verifier.
 * Rationale: ensure ZIP close and source hashing remain bounded.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_SOURCE_BYTES = 7340032;
/**
 * Cap archived rows in one independently verified segment.
 * Type: integer. Units: rows per segment.
 * Scope: one archive day.
 * Consumers: keyset query, segment writer and exact-row cleanup.
 * Rationale: keep database and ZIP operations bounded even for tiny rows.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_ROWS = 500;
/**
 * Reject a single source row whose serialized payload is too large to bound safely.
 * Type: integer. Units: bytes per message-plus-context payload.
 * Scope: one Admin log record.
 * Consumers: SQL preflight, JSON serialization and segment verification.
 * Rationale: avoid loading an unbounded row into PHP memory.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES = 1048576;
/**
 * Bound CPU time assigned to one resumable serialization or verification slice.
 * Type: float. Units: seconds per request opportunity.
 * Scope: one archive worker invocation.
 * Consumers: keyset serialization and one-segment verification.
 * Rationale: leave time for ordinary shared-hosting request shutdown.
 */
const ADMIN_LOG_ARCHIVE_JOB_SLICE_SECONDS = 5.0;
/**
 * Cap the number of immutable segments in one day independently of total bytes.
 * Type: integer. Units: segment files.
 * Scope: one archive day.
 * Consumers: job checkpoints, day index, cleanup receipts and bounded directory scans.
 * Rationale: limit metadata and filesystem enumeration when segments compress very small.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS = 4096;
/**
 * Cap durable job checkpoint JSON size.
 * Type: integer. Units: bytes per checkpoint file.
 * Scope: the single active workspace.
 * Consumers: atomic checkpoint writes and recovery reads.
 * Rationale: prevent malformed or unexpectedly expanded state from consuming memory.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES = 1048576;
/**
 * Cap published day index JSON size.
 * Type: integer. Units: bytes per day-index file.
 * Scope: one immutable segmented archive.
 * Consumers: atomic publication and archive discovery.
 * Rationale: bound metadata reads independently of archive payload size.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES = 2097152;
/**
 * Cap cleanup and retirement receipt JSON size.
 * Type: integer. Units: bytes per receipt file.
 * Scope: one published segmented archive.
 * Consumers: cleanup reconciliation, retirement and archive readers.
 * Rationale: keep mutable progress metadata bounded under maximum segment count.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES = 65536;
/**
 * Cap the embedded manifest carrying one segment's exact row identities.
 * Type: integer. Units: bytes per segment manifest.
 * Scope: one segment ZIP member.
 * Consumers: ZIP verification and exact-row cleanup.
 * Rationale: keep manifest decoding bounded even at the segment row limit.
 */
const ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_MANIFEST_BYTES = 262144;
/** Bound durable progress writes during the final staged-segment digest sweep.
 * Type: integer. Units: verified segments per checkpoint write.
 * Scope: publication integrity preflight for one archive day.
 * Consumers: resumable pre-publication file hash validation.
 * Rationale: checkpoint every small group so a hard exit does not restart the
 *     full bounded day hash sweep.
 */
const ADMIN_LOG_ARCHIVE_JOB_PUBLISH_HASH_CHECKPOINT_SEGMENTS = 16;

/**
 * Read a bounded JSON object without following a symlink or trusting a prior size check.
 * @param string $path Canonical expected file path.
 * @param int $maxBytes Maximum accepted bytes.
 * @return array<string,mixed> Decoded object, or an empty array when absent or invalid.
 */
function admin_log_archive_job_read_json_file(string $path, int $maxBytes): array
{
    if ($maxBytes < 2 || is_link($path) || !is_file($path)) {
        return [];
    }
    $realPath = realpath($path);
    if ($realPath === false || $realPath !== $path) {
        return [];
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return [];
    }
    $contents = '';
    try {
        while (!feof($handle) && strlen($contents) <= $maxBytes) {
            $chunk = fread($handle, min(8192, $maxBytes + 1 - strlen($contents)));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $contents .= $chunk;
        }
    } finally {
        fclose($handle);
    }
    if ($contents === '' || strlen($contents) > $maxBytes) {
        return [];
    }
    $decoded = json_decode($contents, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Return the canonical real archive root, rejecting a symlink at the configured root.
 * @param bool $create Whether a missing root may be created.
 * @return string|null Canonical root path, or null when absent in read-only mode.
 */
function admin_log_archive_job_canonical_root(bool $create = false): ?string
{
    $configured = admin_log_archive_root_dir();
    $parent = dirname($configured);
    if (is_link($configured) || is_link($parent)) {
        throw new RuntimeException('Admin log archive root or its configured parent is a symlink.');
    }
    $canonicalParent = realpath($parent);
    if ($canonicalParent === false) {
        if (!$create || (!@mkdir($parent, 0775, true) && !is_dir($parent))) {
            return null;
        }
        $canonicalParent = realpath($parent);
    }
    if ($canonicalParent === false || is_link($parent)) {
        throw new RuntimeException('Admin log archive parent is not canonical.');
    }
    $expectedRoot = $canonicalParent . DIRECTORY_SEPARATOR . basename($configured);
    if (!is_dir($configured)) {
        if (!$create) {
            return null;
        }
        if (!@mkdir($configured, 0775, true) && !is_dir($configured)) {
            throw new RuntimeException('Unable to create the Admin log archive root.');
        }
    }
    if (is_link($configured)) {
        throw new RuntimeException('Admin log archive root is a symlink.');
    }
    $canonical = realpath($configured);
    if ($canonical === false || !is_dir($canonical) || $canonical !== $expectedRoot) {
        throw new RuntimeException('Admin log archive root is unavailable or not canonical.');
    }
    return $canonical;
}

/**
 * Read at most a fixed number of entries from the owned workspace directory.
 * @param string $workspace Canonical workspace path.
 * @param int $maxEntries Maximum number of non-dot entries accepted.
 * @return list<string>|null Entry names, or null when unreadable/over the cap.
 */
function admin_log_archive_job_workspace_entries(string $workspace, int $maxEntries): ?array
{
    $directory = @opendir($workspace);
    if (!is_resource($directory)) {
        return null;
    }
    $entries = [];
    try {
        while (($name = readdir($directory)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $entries[] = $name;
            if (count($entries) > $maxEntries) {
                return null;
            }
        }
    } finally {
        closedir($directory);
    }
    return $entries;
}

/**
 * Prove one path is the expected canonical regular file with exactly one link.
 * @param string $path Candidate file path.
 * @param string $directory Canonical containing directory.
 * @return bool True only when lstat/fstat/restat identity and link count agree.
 */
function admin_log_archive_job_file_is_single_link(string $path, string $directory): bool
{
    if (dirname($path) !== $directory || is_link($path) || realpath($path) !== $path) {
        return false;
    }
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || (($before['mode'] ?? 0) & 0170000) !== 0100000
        || (int) ($before['nlink'] ?? 0) !== 1) {
        return false;
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return false;
    }
    $opened = fstat($handle);
    fclose($handle);
    clearstatcache(true, $path);
    $after = @lstat($path);
    return is_array($opened) && is_array($after)
        && (int) ($opened['dev'] ?? -1) === (int) ($before['dev'] ?? -2)
        && (int) ($opened['ino'] ?? -1) === (int) ($before['ino'] ?? -2)
        && (int) ($after['dev'] ?? -1) === (int) ($before['dev'] ?? -2)
        && (int) ($after['ino'] ?? -1) === (int) ($before['ino'] ?? -2)
        && (int) ($opened['nlink'] ?? 0) === 1
        && (int) ($after['nlink'] ?? 0) === 1
        && ((int) ($after['mode'] ?? 0) & 0170000) === 0100000
        && realpath($path) === $path;
}

/**
 * Unlink one known workspace artifact after proving its canonical single-link identity.
 * @param string $workspace Canonical workspace directory.
 * @param string $path Candidate file path.
 * @param string $expectedName Exact expected basename.
 * @return bool True when absent already or safely removed; false on ambiguity or failure.
 */
function admin_log_archive_job_safe_unlink(string $workspace, string $path, string $expectedName): bool
{
    if (dirname($path) !== $workspace || basename($path) !== $expectedName
        || is_link($workspace) || realpath($workspace) !== $workspace) {
        return false;
    }
    clearstatcache(true, $path);
    if (!file_exists($path) && !is_link($path)) {
        return true;
    }
    if (!admin_log_archive_job_file_is_single_link($path, $workspace)) {
        return false;
    }
    $before = @lstat($path);
    $handle = @fopen($path, 'rb');
    if (!is_array($before) || !is_resource($handle)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }
    $opened = fstat($handle);
    fclose($handle);
    clearstatcache(true, $path);
    $immediate = @lstat($path);
    $sameIdentity = is_array($opened) && is_array($immediate)
        && (int) ($before['dev'] ?? -1) === (int) ($opened['dev'] ?? -2)
        && (int) ($before['ino'] ?? -1) === (int) ($opened['ino'] ?? -2)
        && (int) ($before['nlink'] ?? 0) === 1
        && ((int) ($before['mode'] ?? 0) & 0170000) === 0100000
        && (int) ($opened['nlink'] ?? 0) === 1
        && (int) ($immediate['dev'] ?? -1) === (int) ($opened['dev'] ?? -2)
        && (int) ($immediate['ino'] ?? -1) === (int) ($opened['ino'] ?? -2)
        && (int) ($immediate['nlink'] ?? 0) === 1
        && ((int) ($immediate['mode'] ?? 0) & 0170000) === 0100000
        && realpath($path) === $path;
    if (!$sameIdentity || is_link($path) || !@unlink($path)) {
        return false;
    }
    clearstatcache(true, $path);
    return !file_exists($path) && !is_link($path);
}

/**
 * Return the canonical durable workspace used for all segmented archive work.
 * @param bool $create Whether missing root and workspace directories may be created.
 * @return string Absolute canonical workspace path.
 */
function admin_log_archive_job_workspace(bool $create = false): string
{
    $root = admin_log_archive_job_canonical_root($create);
    if ($root === null) {
        return admin_log_archive_root_dir() . DIRECTORY_SEPARATOR . ADMIN_LOG_ARCHIVE_JOB_WORKSPACE;
    }
    $path = $root . DIRECTORY_SEPARATOR . ADMIN_LOG_ARCHIVE_JOB_WORKSPACE;
    if ($create && !is_dir($path) && !@mkdir($path, 0775) && !is_dir($path)) {
        throw new RuntimeException('Unable to create the Admin log archive job workspace.');
    }
    if (is_dir($path) && (is_link($path) || realpath($path) !== $path)) {
        throw new RuntimeException('Admin log archive job workspace is not canonical.');
    }
    return $path;
}

/**
 * Persist a bounded job checkpoint using a fixed atomic replacement path.
 * @param string $workspace Canonical workspace path.
 * @param array<string,mixed> $state Versioned job state.
 * @return void Writes the checkpoint atomically or throws.
 */
function admin_log_archive_job_write_state(string $workspace, array $state): void
{
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        throw new RuntimeException('Unable to encode the Admin log archive job checkpoint.');
    }
    if (strlen($json) + 1 > ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES
        || count((array) ($state['segments'] ?? [])) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        throw new RuntimeException('Admin log archive checkpoint exceeds its fixed metadata budget.');
    }
    $tmp = $workspace . DIRECTORY_SEPARATOR . '.checkpoint.tmp';
    if (is_link($tmp)
        || (file_exists($tmp) && !admin_log_archive_job_file_is_single_link($tmp, $workspace))) {
        throw new RuntimeException('Admin log archive checkpoint temp path is unsafe.');
    }
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) !== strlen($json) + 1
        || !@rename($tmp, $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json')) {
        throw new RuntimeException('Unable to persist the Admin log archive job checkpoint.');
    }
}

/**
 * Read a bounded versioned checkpoint without trusting paths stored in it.
 * @param string $workspace Canonical workspace path.
 * @return array<string,mixed> Valid checkpoint state, or an empty array.
 */
function admin_log_archive_job_read_state(string $workspace): array
{
    $path = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
    $decoded = admin_log_archive_job_read_json_file($path, ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES);
    if (!isset($decoded['format']) || $decoded['format'] !== 'php-gallery-admin-log-segments-v1'
        || !is_array($decoded['segments'] ?? null)
        || count($decoded['segments']) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        return [];
    }
    return $decoded;
}

/**
 * Acquire the nonblocking workspace worker lock.
 * @param string $workspace Canonical workspace path.
 * @return resource|false Exclusive lock handle, or false if unavailable.
 */
function admin_log_archive_job_lock(string $workspace): mixed
{
    $path = $workspace . DIRECTORY_SEPARATOR . '.worker.lock';
    if (is_link($path)) {
        return false;
    }
    $handle = @fopen($path, 'c+');
    if (!is_resource($handle) || !@flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }
    return $handle;
}

/**
 * Recover only a lone producer-owned first-checkpoint temp with no archive payload.
 * @param string $workspace Canonical empty workspace path.
 * @param array<string,mixed> $snapshot Normalized day snapshot expected by the caller.
 * @return array{ok:bool,recovered:bool,reason:string} Whether promotion/cleanup was safe.
 */
function admin_log_archive_job_recover_first_checkpoint(string $workspace, array $snapshot): array
{
    $entries = admin_log_archive_job_workspace_entries($workspace, 16);
    if ($entries === null) {
        return ['ok' => false, 'recovered' => false, 'reason' => 'workspace_entry_cap_or_unreadable'];
    }
    if (in_array('.worker.lock', $entries, true)) {
        $lockPath = $workspace . DIRECTORY_SEPARATOR . '.worker.lock';
        if (!admin_log_archive_job_file_is_single_link($lockPath, $workspace)) {
            return ['ok' => false, 'recovered' => false, 'reason' => 'worker_lock_ownership_unproven'];
        }
        $entries = array_values(array_diff($entries, ['.worker.lock']));
    }
    if ($entries === []) {
        return ['ok' => true, 'recovered' => false, 'reason' => ''];
    }
    $tmp = $workspace . DIRECTORY_SEPARATOR . '.checkpoint.tmp';
    if ($entries !== ['.checkpoint.tmp']
        || !admin_log_archive_job_file_is_single_link($tmp, $workspace)
        || (int) filesize($tmp) > ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES) {
        return ['ok' => false, 'recovered' => false, 'reason' => 'checkpoint_temp_ownership_unproven'];
    }
    $pending = admin_log_archive_job_read_json_file($tmp, ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES);
    $expectedCursor = max(0, (int) ($snapshot['first_log_id'] ?? 1) - 1);
    $pendingIsComplete = ($pending['format'] ?? '') === 'php-gallery-admin-log-segments-v1'
        && ($pending['date'] ?? '') === ($snapshot['date'] ?? null)
        && ($pending['snapshot'] ?? null) === $snapshot
        && ($pending['phase'] ?? '') === 'writing'
        && ($pending['segments'] ?? null) === []
        && (int) ($pending['cursor_id'] ?? -1) === $expectedCursor
        && (int) ($pending['confirmed_rows'] ?? -1) === 0;
    $checkpoint = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
    if ($pendingIsComplete) {
        if (file_exists($checkpoint) || is_link($checkpoint)
            || !admin_log_archive_job_file_is_single_link($tmp, $workspace)
            || !@rename($tmp, $checkpoint)) {
            return ['ok' => false, 'recovered' => false, 'reason' => 'first_checkpoint_promotion_failed'];
        }
        return ['ok' => true, 'recovered' => true, 'reason' => 'first_checkpoint_promoted'];
    }
    if (!admin_log_archive_job_safe_unlink($workspace, $tmp, '.checkpoint.tmp')) {
        return ['ok' => false, 'recovered' => false, 'reason' => 'first_checkpoint_temp_cleanup_failed'];
    }
    return ['ok' => true, 'recovered' => false, 'reason' => 'partial_first_checkpoint_discarded'];
}

/**
 * Normalize and persist the fixed eligible day snapshot before serialization.
 * @param array<string,mixed> $snapshot Captured date, bounds, counts, and ID endpoints.
 * @return array{ok:bool,state:string,resumed?:bool,reason?:string} Admission or resume status.
 */
function admin_log_archive_job_begin_or_resume(array $snapshot): array
{
    $date = (string) ($snapshot['date'] ?? '');
    if (!admin_log_archive_valid_date($date)) {
        throw new RuntimeException('Invalid Admin log archive job date.');
    }
    $workspace = admin_log_archive_job_workspace(true);
    if (is_link($workspace)) {
        throw new RuntimeException('Admin log archive job workspace is a symlink.');
    }
    $state = admin_log_archive_job_read_state($workspace);
    if ($state !== []) {
        if ((string) ($state['date'] ?? '') !== $date) {
            return ['ok' => false, 'state' => 'busy_other_job', 'reason' => 'single_active_job'];
        }
        return ['ok' => true, 'state' => (string) ($state['phase'] ?? 'writing'), 'resumed' => true];
    }
    if (count($snapshot) < 7) {
        throw new RuntimeException('The Admin log archive job snapshot is incomplete.');
    }
    $normalized = [
        'date' => $date,
        'period_start' => (string) $snapshot['period_start'],
        'period_end' => (string) $snapshot['period_end'],
        'row_count' => max(0, (int) $snapshot['row_count']),
        'first_log_id' => max(0, (int) $snapshot['first_log_id']),
        'last_log_id' => max(0, (int) $snapshot['last_log_id']),
        'first_created_at' => (string) ($snapshot['first_created_at'] ?? ''),
        'last_created_at' => (string) ($snapshot['last_created_at'] ?? ''),
    ];
    $firstCheckpointRecovery = admin_log_archive_job_recover_first_checkpoint($workspace, $normalized);
    if (empty($firstCheckpointRecovery['ok'])) {
        return ['ok' => false, 'state' => 'blocked_unknown_workspace', 'reason' => $firstCheckpointRecovery['reason']];
    }
    if (!empty($firstCheckpointRecovery['recovered'])) {
        return ['ok' => true, 'state' => 'writing', 'resumed' => true, 'recovered_first_checkpoint' => true];
    }
    $state = [
        'format' => 'php-gallery-admin-log-segments-v1',
        'date' => $date,
        'phase' => 'writing',
        'snapshot' => $normalized,
        'cursor_id' => max(0, $normalized['first_log_id'] - 1),
        'confirmed_rows' => 0,
        'segments' => [],
        'verify_cursor' => 0,
        'verified_rows' => 0,
        'verified_first_id' => 0,
        'verified_last_id' => 0,
        'started_at' => now_sql(),
        'updated_at' => now_sql(),
    ];
    admin_log_archive_job_write_state($workspace, $state);
    return ['ok' => true, 'state' => 'writing', 'resumed' => false];
}

/**
 * Return bytes occupied by checkpointed staged segments.
 * @param string $workspace Canonical workspace path.
 * @param array<string,mixed> $state Job checkpoint.
 * @return int Total retained segment bytes.
 */
function admin_log_archive_job_retained_bytes(string $workspace, array $state): int
{
    $bytes = 0;
    $segments = (array) ($state['segments'] ?? []);
    if (count($segments) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        throw new RuntimeException('Admin log archive segment count exceeds its fixed cap.');
    }
    foreach ($segments as $index => $segment) {
        $name = (string) ($segment['file'] ?? '');
        if (preg_match('/^segment-[0-9]{6}\.zip$/D', $name) !== 1
            || $name !== sprintf('segment-%06d.zip', $index + 1)) {
            throw new RuntimeException('Invalid segment filename in checkpoint.');
        }
        $path = $workspace . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path) || realpath($path) !== $path) {
            throw new RuntimeException('A checkpointed Admin log archive segment is missing.');
        }
        $size = max(0, (int) filesize($path));
        if ($size > ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES
            || $size !== (int) ($segment['bytes'] ?? -1)) {
            throw new RuntimeException('A checkpointed Admin log archive segment has an unexpected size.');
        }
        $bytes += $size;
    }
    return $bytes;
}

/**
 * Reconcile deterministic scratch and uncommitted segments before a worker attempt.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Valid checkpoint whose committed segments must be preserved.
 * @return array{ok:bool,reason:string,removed_files:int,removed_bytes:int,active_bytes:int} Cleanup proof or safe block.
 */
function admin_log_archive_job_reconcile_workspace(string $workspace, array $state): array
{
    if (is_link($workspace) || !is_dir($workspace) || realpath($workspace) !== $workspace) {
        return ['ok' => false, 'reason' => 'workspace_not_canonical', 'removed_files' => 0, 'removed_bytes' => 0, 'active_bytes' => 0];
    }
    $segments = (array) ($state['segments'] ?? []);
    if (count($segments) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        return ['ok' => false, 'reason' => 'segment_count_cap', 'removed_files' => 0, 'removed_bytes' => 0, 'active_bytes' => 0];
    }
    $committed = [];
    foreach ($segments as $index => $segment) {
        $name = sprintf('segment-%06d.zip', $index + 1);
        if (($segment['file'] ?? null) !== $name) {
            return ['ok' => false, 'reason' => 'checkpoint_segment_order_invalid', 'removed_files' => 0, 'removed_bytes' => 0, 'active_bytes' => 0];
        }
        $committed[$name] = max(0, (int) ($segment['bytes'] ?? 0));
    }
    $directory = @opendir($workspace);
    if (!is_resource($directory)) {
        return ['ok' => false, 'reason' => 'workspace_unreadable', 'removed_files' => 0, 'removed_bytes' => 0, 'active_bytes' => 0];
    }
    $removedFiles = 0;
    $removedBytes = 0;
    $activeBytes = 0;
    $entryCount = 0;
    $seenCommitted = [];
    try {
        while (($name = readdir($directory)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $entryCount++;
            if ($entryCount > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS + 16) {
                return ['ok' => false, 'reason' => 'workspace_entry_cap', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
            }
            $path = $workspace . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_file($path) || realpath($path) !== $path
                || !admin_log_archive_job_file_is_single_link($path, $workspace)) {
                return ['ok' => false, 'reason' => 'workspace_unknown_or_symlink_entry', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
            }
            $size = max(0, (int) filesize($path));
            $scratch = in_array($name, ['.checkpoint.tmp', '.day-index.tmp'], true)
                || preg_match('/^\.segment-[0-9]{6}\.(json|html|zip)\.tmp$/D', $name) === 1
                || preg_match('/^\.segment-[0-9]{6}\.zip\.tmp\.[A-Za-z0-9]{6}(?:\.part)?$/D', $name) === 1;
            if ($scratch) {
                if (!admin_log_archive_job_safe_unlink($workspace, $path, $name)) {
                    return ['ok' => false, 'reason' => 'scratch_cleanup_failed', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
                }
                $removedFiles++;
                $removedBytes += $size;
                continue;
            }
            if (preg_match('/^segment-([0-9]{6})\.zip$/D', $name, $match) === 1) {
                $number = (int) $match[1];
                if ($number > count($segments)) {
                    if (!admin_log_archive_job_safe_unlink($workspace, $path, $name)) {
                        return ['ok' => false, 'reason' => 'uncommitted_segment_cleanup_failed', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
                    }
                    $removedFiles++;
                    $removedBytes += $size;
                    continue;
                }
                if (!array_key_exists($name, $committed) || $size !== $committed[$name]
                    || $size > ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES) {
                    return ['ok' => false, 'reason' => 'committed_segment_missing_or_changed', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
                }
                $activeBytes += $size;
                $seenCommitted[$name] = true;
                continue;
            }
            if (in_array($name, ['.worker.lock', 'checkpoint.json', 'day-index.json'], true)) {
                if ($name === 'day-index.json' && ($state['phase'] ?? '') !== 'verified') {
                    return ['ok' => false, 'reason' => 'unexpected_workspace_index', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
                }
                $limit = match ($name) {
                    'checkpoint.json' => ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES,
                    'day-index.json' => ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES,
                    default => 1024,
                };
                if ($size > $limit) {
                    return ['ok' => false, 'reason' => 'workspace_state_file_oversized', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
                }
                $activeBytes += $size;
                continue;
            }
            return ['ok' => false, 'reason' => 'workspace_unknown_entry', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
        }
    } finally {
        closedir($directory);
    }
    if (count($seenCommitted) !== count($committed)) {
        return ['ok' => false, 'reason' => 'committed_segment_missing', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
    }
    if ($activeBytes > ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES) {
        return ['ok' => false, 'reason' => 'workspace_budget_exceeded', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
    }
    return ['ok' => true, 'reason' => '', 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'active_bytes' => $activeBytes];
}

/**
 * Discard only the unverified suffix after a segment verification failure and resume from the last confirmed cursor.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Mutable versioned checkpoint.
 * @return array{ok:bool,removed_files:int,removed_bytes:int,confirmed_rows:int,cursor_id:int} Recovery result.
 */
function admin_log_archive_job_repair_unverified_suffix(string $workspace, array &$state): array
{
    $segments = (array) ($state['segments'] ?? []);
    $preserveCount = max(0, min(count($segments), (int) ($state['verify_cursor'] ?? 0)));
    $preserved = array_slice($segments, 0, $preserveCount);
    $discarded = array_slice($segments, $preserveCount);
    $pathsToRemove = [];
    $expectedRemoveBytes = 0;
    foreach ($discarded as $offset => $segment) {
        $number = $preserveCount + $offset + 1;
        $expectedName = sprintf('segment-%06d.zip', $number);
        $name = (string) ($segment['file'] ?? '');
        if ($name !== $expectedName) {
            return ['ok' => false, 'removed_files' => 0, 'removed_bytes' => 0, 'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0), 'cursor_id' => (int) ($state['cursor_id'] ?? 0)];
        }
        $path = $workspace . DIRECTORY_SEPARATOR . $name;
        if (!file_exists($path)) {
            continue;
        }
        if (is_link($path) || !is_file($path) || realpath($path) !== $path) {
            return ['ok' => false, 'removed_files' => 0, 'removed_bytes' => 0, 'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0), 'cursor_id' => (int) ($state['cursor_id'] ?? 0)];
        }
        $pathsToRemove[] = ['path' => $path, 'name' => $name];
        $expectedRemoveBytes += max(0, (int) filesize($path));
    }
    $confirmedRows = 0;
    $cursorId = max(0, (int) ($state['snapshot']['first_log_id'] ?? 1) - 1);
    foreach ($preserved as $segment) {
        $confirmedRows += max(0, (int) ($segment['row_count'] ?? 0));
        $cursorId = max($cursorId, (int) ($segment['last_log_id'] ?? 0));
    }
    $state['segments'] = $preserved;
    $state['confirmed_rows'] = $confirmedRows;
    $state['cursor_id'] = $cursorId;
    $state['phase'] = 'writing';
    $state['verify_cursor'] = 0;
    $state['verified_rows'] = 0;
    $state['verified_first_id'] = 0;
    $state['verified_last_id'] = 0;
    unset($state['publication_hash_cursor']);
    $state['last_safe_reason'] = 'unverified_segment_discarded_resume_confirmed_checkpoint';
    $state['updated_at'] = now_sql();
    admin_log_archive_job_write_state($workspace, $state);
    $removedFiles = 0;
    $removedBytes = 0;
    foreach ($pathsToRemove as $candidate) {
        $path = (string) $candidate['path'];
        $name = (string) $candidate['name'];
        $size = max(0, (int) filesize($path));
        if (!admin_log_archive_job_safe_unlink($workspace, $path, $name)) {
            return ['ok' => false, 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'confirmed_rows' => $confirmedRows, 'cursor_id' => $cursorId];
        }
        $removedFiles++;
        $removedBytes += $size;
    }
    return ['ok' => true, 'removed_files' => $removedFiles, 'removed_bytes' => $removedBytes, 'confirmed_rows' => $confirmedRows, 'cursor_id' => $cursorId, 'expected_removed_bytes' => $expectedRemoveBytes];
}

/**
 * Stream one ZIP member hash without materializing it in memory.
 * @param ZipArchive $zip Open ZIP archive.
 * @param string $name Canonical member name.
 * @return string SHA-256 digest, or an empty string on failure.
 */
function admin_log_archive_job_zip_hash(ZipArchive $zip, string $name): string
{
    $stream = $zip->getStream($name);
    if (!is_resource($stream)) {
        return '';
    }
    $context = hash_init('sha256');
    hash_update_stream($context, $stream);
    fclose($stream);
    return hash_final($context);
}

/**
 * Write every byte or fail so a short disk write cannot become a valid segment.
 * @param resource $handle Writable stream.
 * @param string $bytes Complete byte sequence to write.
 * @return bool True only when the entire sequence was written.
 */
function admin_log_archive_job_write_all(mixed $handle, string $bytes): bool
{
    $offset = 0;
    $length = strlen($bytes);
    while ($offset < $length) {
        $written = @fwrite($handle, substr($bytes, $offset));
        if (!is_int($written) || $written < 1) {
            return false;
        }
        $offset += $written;
    }
    return true;
}

/**
 * Hash and validate one bounded JSONL member against the segment's ordered IDs.
 * @param ZipArchive $zip Open ZIP archive.
 * @param list<array{id:int|string,fingerprint:string}> $rows Expected segment row identities.
 * @return string SHA-256 digest, or an empty string for invalid JSONL.
 */
function admin_log_archive_job_zip_jsonl_digest(ZipArchive $zip, array $rows): string
{
    $stream = $zip->getStream('logs.jsonl');
    if (!is_resource($stream)) {
        return '';
    }
    $context = hash_init('sha256');
    $index = 0;
    $valid = true;
    while (!feof($stream)) {
        $line = fgets($stream, ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES + 2);
        if (!is_string($line) || $line === '') {
            break;
        }
        hash_update($context, $line);
        if (strlen($line) > ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES + 1
            || (!str_ends_with($line, "\n") && !feof($stream))) {
            $valid = false;
            break;
        }
        $decoded = json_decode(rtrim($line, "\r\n"), true);
        if (!is_array($decoded) || (int) ($decoded['id'] ?? 0) !== (int) ($rows[$index]['id'] ?? -1)) {
            $valid = false;
            break;
        }
        $index++;
    }
    fclose($stream);
    $digest = hash_final($context);
    return $valid && $index === count($rows) ? $digest : '';
}

/**
 * Verify a staged segment ZIP and its size-bounded embedded segment manifest.
 * @param string $path Local segment ZIP path.
 * @return array{ok:bool,reason?:string,manifest?:array<string,mixed>} Verification result.
 */
function admin_log_archive_job_verify_segment(string $path): array
{
    if (!class_exists(ZipArchive::class) || !is_file($path) || is_link($path)) {
        return ['ok' => false, 'reason' => 'zip_unavailable_or_missing'];
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        return ['ok' => false, 'reason' => 'zip_open_failed'];
    }
    try {
        $manifestStat = $zip->statName('segment.json');
        $jsonStat = $zip->statName('logs.jsonl');
        $htmlStat = $zip->statName('report.html');
        if (!is_array($manifestStat) || !is_array($jsonStat) || !is_array($htmlStat)
            || (int) ($manifestStat['size'] ?? PHP_INT_MAX) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_MANIFEST_BYTES
            || (int) ($jsonStat['size'] ?? PHP_INT_MAX) < 0
            || (int) ($htmlStat['size'] ?? PHP_INT_MAX) < 0
            || (int) $jsonStat['size'] + (int) $htmlStat['size'] > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_SOURCE_BYTES) {
            return ['ok' => false, 'reason' => 'segment_member_size_invalid'];
        }
        $manifestJson = $zip->getFromName('segment.json');
        $manifest = is_string($manifestJson) ? json_decode($manifestJson, true) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'php-gallery-admin-log-segment-v1') {
            return ['ok' => false, 'reason' => 'segment_manifest_invalid'];
        }
        foreach (['logs.jsonl', 'report.html'] as $member) {
            $expected = strtolower((string) ($manifest['sha256'][$member] ?? ''));
            $actual = $member === 'logs.jsonl'
                ? admin_log_archive_job_zip_jsonl_digest($zip, (array) ($manifest['rows'] ?? []))
                : admin_log_archive_job_zip_hash($zip, $member);
            if (preg_match('/^[a-f0-9]{64}$/D', $expected) !== 1
                || !hash_equals($expected, $actual)) {
                return ['ok' => false, 'reason' => 'segment_hash_mismatch'];
            }
        }
        if (count((array) ($manifest['rows'] ?? [])) !== (int) ($manifest['row_count'] ?? -1)) {
            return ['ok' => false, 'reason' => 'segment_row_count_mismatch'];
        }
        $rows = (array) ($manifest['rows'] ?? []);
        $priorId = 0;
        foreach ($rows as $row) {
            $id = max(0, (int) ($row['id'] ?? 0));
            if ($id <= $priorId
                || preg_match('/^[a-f0-9]{64}$/D', strtolower((string) ($row['fingerprint'] ?? ''))) !== 1) {
                return ['ok' => false, 'reason' => 'segment_row_identity_invalid'];
            }
            $priorId = $id;
        }
        if ($rows !== []
            && ((int) ($manifest['first_log_id'] ?? 0) !== (int) ($rows[0]['id'] ?? 0)
                || (int) ($manifest['last_log_id'] ?? 0) !== (int) ($rows[count($rows) - 1]['id'] ?? 0))) {
            return ['ok' => false, 'reason' => 'segment_id_bounds_invalid'];
        }
        return ['ok' => true, 'manifest' => $manifest];
    } finally {
        $zip->close();
    }
}

/**
 * Build one bounded segment in deterministic scratch files and retain it on success.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Mutable durable job checkpoint.
 * @param float $deadline Absolute microtime deadline.
 * @return array{ok:bool,complete?:bool,reason?:string,confirmed_rows?:int,bytes?:int} Bounded segment progress.
 */
function admin_log_archive_job_write_segment(string $workspace, array &$state, float $deadline): array
{
    if (!class_exists(ZipArchive::class)) {
        return ['ok' => false, 'reason' => 'zip_extension_unavailable'];
    }
    if (count((array) ($state['segments'] ?? [])) >= ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        return ['ok' => false, 'reason' => 'segment_count_cap'];
    }
    $retainedBytes = admin_log_archive_job_retained_bytes($workspace, $state);
    $checkpointPath = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
    $checkpointBytes = is_file($checkpointPath) && !is_link($checkpointPath)
        ? max(0, (int) filesize($checkpointPath))
        : ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES;
    $reservedBytes = (2 * ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES)
        + ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES
        + ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES
        + ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES;
    if ($checkpointBytes > ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES
        || $retainedBytes + $checkpointBytes + $reservedBytes > ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES) {
        return ['ok' => false, 'reason' => 'paused_storage_budget'];
    }
    $next = count((array) $state['segments']) + 1;
    $base = sprintf('segment-%06d', $next);
    $jsonPath = $workspace . DIRECTORY_SEPARATOR . '.' . $base . '.json.tmp';
    $htmlPath = $workspace . DIRECTORY_SEPARATOR . '.' . $base . '.html.tmp';
    $zipTmp = $workspace . DIRECTORY_SEPARATOR . '.' . $base . '.zip.tmp';
    $zipFinal = $workspace . DIRECTORY_SEPARATOR . $base . '.zip';
    foreach ([$jsonPath, $htmlPath, $zipTmp, $zipFinal] as $path) {
        if (is_link($path)) {
            return ['ok' => false, 'reason' => 'unsafe_scratch_path'];
        }
    }
    foreach ([
        [$jsonPath, '.' . $base . '.json.tmp'],
        [$htmlPath, '.' . $base . '.html.tmp'],
        [$zipTmp, '.' . $base . '.zip.tmp'],
        [$zipFinal, $base . '.zip'],
    ] as [$scratchPath, $scratchName]) {
        if (!admin_log_archive_job_safe_unlink($workspace, $scratchPath, $scratchName)) {
            return ['ok' => false, 'reason' => 'unsafe_scratch_path'];
        }
    }
    $rows = [];
    $sourceBytes = 0;
    $cursor = (int) $state['cursor_id'];
    $snapshot = (array) $state['snapshot'];
    $batch = admin_log_archive_job_model_row_batch(
        $snapshot,
        $cursor,
        ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_ROWS,
    );
    if ($batch === []) {
        return ['ok' => true, 'complete' => true];
    }
    $json = @fopen($jsonPath, 'xb');
    $html = @fopen($htmlPath, 'xb');
    if (!is_resource($json) || !is_resource($html)) {
        if (is_resource($json)) fclose($json);
        if (is_resource($html)) fclose($html);
        return ['ok' => false, 'reason' => 'scratch_unavailable'];
    }
    try {
        if (!admin_log_archive_job_write_all($html, '<!doctype html><meta charset="utf-8"><title>Admin log archive segment</title><main>')) {
            return ['ok' => false, 'reason' => 'scratch_write_failed'];
        }
        foreach ($batch as $row) {
            if (microtime(true) >= $deadline || count($rows) >= ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_ROWS) {
                break;
            }
            $id = max(0, (int) ($row['id'] ?? 0));
            $fingerprint = admin_log_archive_job_row_fingerprint($row);
            $normalized = admin_log_export_normalize_entry($row);
            $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($encoded) || strlen($encoded) > ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES) {
                return ['ok' => false, 'reason' => 'row_exceeds_1_mib_limit'];
            }
            $htmlRow = '<article><h2>#' . $id . ' ' . htmlspecialchars((string) ($normalized['event_key'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</h2><pre>' . htmlspecialchars($encoded, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre></article>';
            $addition = strlen($encoded) + strlen($htmlRow) + 2;
            if ($sourceBytes + $addition > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_SOURCE_BYTES) {
                break;
            }
            if (!admin_log_archive_job_write_all($json, $encoded . "\n")
                || !admin_log_archive_job_write_all($html, $htmlRow)) {
                return ['ok' => false, 'reason' => 'scratch_write_failed'];
            }
            $sourceBytes += $addition;
            $rows[] = ['id' => $id, 'fingerprint' => $fingerprint];
            $cursor = $id;
        }
        if (!admin_log_archive_job_write_all($html, '</main>')
            || !fflush($json)
            || !fflush($html)) {
            return ['ok' => false, 'reason' => 'scratch_flush_failed'];
        }
    } finally {
        fclose($json);
        fclose($html);
    }
    if ($rows === []) {
        admin_log_archive_job_safe_unlink($workspace, $jsonPath, '.' . $base . '.json.tmp');
        admin_log_archive_job_safe_unlink($workspace, $htmlPath, '.' . $base . '.html.tmp');
        if ($batch !== [] && microtime(true) >= $deadline) {
            return ['ok' => false, 'reason' => 'slice_time_budget'];
        }
        return ['ok' => true, 'complete' => true];
    }
    $jsonHash = hash_file('sha256', $jsonPath);
    $htmlHash = hash_file('sha256', $htmlPath);
    $segmentManifest = [
        'format' => 'php-gallery-admin-log-segment-v1',
        'date' => (string) $snapshot['date'],
        'segment' => $base,
        'row_count' => count($rows),
        'first_log_id' => (int) $rows[0]['id'],
        'last_log_id' => (int) $rows[count($rows) - 1]['id'],
        'sha256' => ['logs.jsonl' => $jsonHash, 'report.html' => $htmlHash],
        'rows' => $rows,
    ];
    $manifestJson = json_encode($segmentManifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $zip = new ZipArchive();
    if (!is_string($manifestJson) || $zip->open($zipTmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'reason' => 'segment_zip_open_failed'];
    }
    $added = $zip->addFile($jsonPath, 'logs.jsonl')
        && $zip->addFile($htmlPath, 'report.html')
        && $zip->addFromString('segment.json', $manifestJson);
    $closed = $zip->close();
    if (!$added || !$closed || !is_file($zipTmp) || filesize($zipTmp) > ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES) {
        $cleaned = admin_log_archive_job_safe_unlink($workspace, $zipTmp, '.' . $base . '.zip.tmp');
        return ['ok' => false, 'reason' => $cleaned ? 'segment_zip_size_or_close_failed' : 'segment_zip_cleanup_blocked'];
    }
    $verified = admin_log_archive_job_verify_segment($zipTmp);
    if (empty($verified['ok'])) {
        $cleaned = admin_log_archive_job_safe_unlink($workspace, $zipTmp, '.' . $base . '.zip.tmp');
        return ['ok' => false, 'reason' => $cleaned ? (string) ($verified['reason'] ?? 'segment_verify_failed') : 'segment_zip_cleanup_blocked'];
    }
    $zipBytes = max(0, (int) filesize($zipTmp));
    if ($retainedBytes + $zipBytes + $checkpointBytes
        + ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES
        + ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES > ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES) {
        $cleaned = admin_log_archive_job_safe_unlink($workspace, $zipTmp, '.' . $base . '.zip.tmp')
            && admin_log_archive_job_safe_unlink($workspace, $jsonPath, '.' . $base . '.json.tmp')
            && admin_log_archive_job_safe_unlink($workspace, $htmlPath, '.' . $base . '.html.tmp');
        return ['ok' => false, 'reason' => $cleaned ? 'paused_storage_budget' : 'storage_budget_cleanup_blocked'];
    }
    if (!@rename($zipTmp, $zipFinal)) {
        return ['ok' => false, 'reason' => 'segment_publish_failed'];
    }
    if (!admin_log_archive_job_safe_unlink($workspace, $jsonPath, '.' . $base . '.json.tmp')
        || !admin_log_archive_job_safe_unlink($workspace, $htmlPath, '.' . $base . '.html.tmp')) {
        return ['ok' => false, 'reason' => 'source_scratch_cleanup_blocked'];
    }
    $state['segments'][] = [
        'file' => $base . '.zip',
        'segment_number' => $next,
        'row_count' => count($rows),
        'first_log_id' => (int) $rows[0]['id'],
        'last_log_id' => (int) $rows[count($rows) - 1]['id'],
        'bytes' => $zipBytes,
        'sha256' => hash_file('sha256', $zipFinal),
    ];
    $state['cursor_id'] = $cursor;
    $state['confirmed_rows'] = (int) $state['confirmed_rows'] + count($rows);
    $state['updated_at'] = now_sql();
    admin_log_archive_job_write_state($workspace, $state);
    return ['ok' => true, 'complete' => false, 'confirmed_rows' => count($rows), 'bytes' => $zipBytes];
}

/**
 * Validate the verified day identity, then atomically publish its compact index.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Verified job checkpoint.
 * @return array{ok:bool,published:bool,path:string,index:array<string,mixed>} Publication receipt.
 */
function admin_log_archive_job_publish(string $workspace, array $state): array
{
    $snapshot = (array) ($state['snapshot'] ?? []);
    $stateDate = $state['date'] ?? null;
    $snapshotDate = $snapshot['date'] ?? null;
    if (!is_string($stateDate)
        || !is_string($snapshotDate)
        || !admin_log_archive_valid_date($stateDate)
        || $stateDate !== $snapshotDate
    ) {
        throw new RuntimeException('Verified archive checkpoint date is inconsistent.');
    }
    $expectedBounds = admin_log_archive_day_bounds($stateDate);
    if (($snapshot['period_start'] ?? null) !== $expectedBounds['start']
        || ($snapshot['period_end'] ?? null) !== $expectedBounds['end']
    ) {
        throw new RuntimeException('Verified archive checkpoint period is inconsistent.');
    }
    $segments = (array) ($state['segments'] ?? []);
    if (!array_is_list($segments)
        || count($segments) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS
    ) {
        throw new RuntimeException('Verified archive checkpoint segment list is invalid.');
    }
    $segmentRows = 0;
    $firstId = 0;
    $lastId = 0;
    foreach ($segments as $offset => $segment) {
        if (!is_array($segment)) {
            throw new RuntimeException('Verified archive checkpoint segment is invalid.');
        }
        $number = $offset + 1;
        $segmentFirst = (int) ($segment['first_log_id'] ?? 0);
        $segmentLast = (int) ($segment['last_log_id'] ?? 0);
        $segmentCount = (int) ($segment['row_count'] ?? 0);
        if (($segment['file'] ?? null) !== sprintf('segment-%06d.zip', $number)
            || (int) ($segment['segment_number'] ?? 0) !== $number
            || $segmentCount < 1
            || $segmentFirst < 1
            || $segmentLast < $segmentFirst
            || ($lastId > 0 && $segmentFirst <= $lastId)
            || (int) ($segment['bytes'] ?? 0) < 1
            || (int) ($segment['bytes'] ?? 0) > ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES
            || preg_match('/^[a-f0-9]{64}$/D', strtolower((string) ($segment['sha256'] ?? ''))) !== 1
        ) {
            throw new RuntimeException('Verified archive checkpoint segment is inconsistent.');
        }
        $segmentRows += $segmentCount;
        $firstId = $firstId === 0 ? $segmentFirst : $firstId;
        $lastId = $segmentLast;
    }
    if (($state['phase'] ?? '') !== 'verified'
        || count($segments) < 1
        || (int) ($state['verify_cursor'] ?? -1) !== count($segments)
        || (int) ($state['confirmed_rows'] ?? -1) !== (int) ($snapshot['row_count'] ?? -2)
        || $segmentRows !== (int) ($snapshot['row_count'] ?? -2)
        || (int) ($state['verified_rows'] ?? -1)
            !== (int) ($snapshot['row_count'] ?? -2)
        || $firstId !== (int) ($snapshot['first_log_id'] ?? -1)
        || $lastId !== (int) ($snapshot['last_log_id'] ?? -1)
        || ((int) ($state['verified_rows'] ?? 0) > 0
            && ((int) ($state['verified_first_id'] ?? 0) !== $firstId
                || (int) ($state['verified_last_id'] ?? 0) !== $lastId))) {
        throw new RuntimeException('Segment row identities do not match the captured day snapshot.');
    }
    $index = [
        'format' => 'php-gallery-admin-log-segments-v1',
        'date' => (string) $snapshot['date'],
        'published_at' => now_sql(),
        'snapshot' => $snapshot,
        'row_count' => (int) $state['confirmed_rows'],
        'segments' => $segments,
    ];
    $indexJson = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($indexJson) || strlen($indexJson) + 1 > ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES
        || count((array) ($state['segments'] ?? [])) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        throw new RuntimeException('Segmented archive day index exceeds its metadata budget.');
    }
    $segmentBytes = array_sum(array_map(
        static fn (array $segment): int => max(0, (int) ($segment['bytes'] ?? 0)),
        (array) ($state['segments'] ?? []),
    ));
    $workspaceStateBytes = max(0, (int) @filesize($workspace . DIRECTORY_SEPARATOR . 'checkpoint.json'))
        + max(0, (int) @filesize($workspace . DIRECTORY_SEPARATOR . '.worker.lock'));
    if ($segmentBytes + strlen($indexJson) + 1 + $workspaceStateBytes
        + ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES > ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES) {
        throw new RuntimeException('Segmented archive exceeds its total workspace byte budget.');
    }
    $tmp = $workspace . DIRECTORY_SEPARATOR . '.day-index.tmp';
    if (file_exists($tmp) && !admin_log_archive_job_file_is_single_link($tmp, $workspace)) {
        throw new RuntimeException('Segmented archive index temp path is unsafe.');
    }
    if (@file_put_contents($tmp, $indexJson . "\n", LOCK_EX) !== strlen($indexJson) + 1
        || !@rename($tmp, $workspace . DIRECTORY_SEPARATOR . 'day-index.json')) {
        throw new RuntimeException('Unable to write the segmented archive index.');
    }
    $root = admin_log_archive_job_canonical_root(false);
    if ($root === null || realpath($workspace) !== $workspace
        || dirname($workspace) !== $root) {
        throw new RuntimeException('Segmented archive workspace is outside the canonical root.');
    }
    $yearPath = $root . DIRECTORY_SEPARATOR . substr((string) $snapshot['date'], 0, 4);
    $monthPath = $yearPath . DIRECTORY_SEPARATOR . substr((string) $snapshot['date'], 5, 2);
    $final = $monthPath . DIRECTORY_SEPARATOR
        . '.admin-logs-' . (string) $snapshot['date'] . '.segments';
    if (is_link($yearPath) || is_link($monthPath)) {
        throw new RuntimeException('Segmented archive publication path is a symlink.');
    }
    if (!is_dir($yearPath) && !@mkdir($yearPath, 0775) && !is_dir($yearPath)) {
        throw new RuntimeException('Unable to create the segmented archive year directory.');
    }
    if (is_link($yearPath) || realpath($yearPath) !== $yearPath) {
        throw new RuntimeException('Segmented archive year directory is not canonical.');
    }
    if (!is_dir($monthPath) && !@mkdir($monthPath, 0775) && !is_dir($monthPath)) {
        throw new RuntimeException('Unable to create the segmented archive month directory.');
    }
    if (is_link($monthPath) || realpath($monthPath) !== $monthPath) {
        throw new RuntimeException('Segmented archive month directory is not canonical.');
    }
    if (file_exists($final) || is_link($final) || !@rename($workspace, $final)) {
        throw new RuntimeException('Unable to atomically publish the segmented archive directory.');
    }
    return ['ok' => true, 'published' => true, 'path' => $final, 'index' => $index];
}

/**
 * Verify one segment and advance the durable verification cursor.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Mutable durable job checkpoint.
 * @param bool $repairInvalidSuffix Whether ordinary archive work may discard
 *     an invalid unverified suffix and return to writing.
 * @return array{complete:bool,rows:int,restarted?:bool,blocked?:bool} Verification progress.
 */
function admin_log_archive_job_verify_next_segment(
    string $workspace,
    array &$state,
    bool $repairInvalidSuffix = true,
): array
{
    $segments = (array) ($state['segments'] ?? []);
    $cursor = max(0, (int) ($state['verify_cursor'] ?? 0));
    if (!isset($segments[$cursor])) {
        $snapshot = (array) ($state['snapshot'] ?? []);
        if ((int) ($state['verified_rows'] ?? 0) !== (int) ($snapshot['row_count'] ?? -1)
            || ((int) ($state['verified_rows'] ?? 0) > 0
                && ((int) ($state['verified_first_id'] ?? 0) !== (int) ($snapshot['first_log_id'] ?? -1)
                    || (int) ($state['verified_last_id'] ?? 0) !== (int) ($snapshot['last_log_id'] ?? -1)))) {
            if (!$repairInvalidSuffix) {
                return ['complete' => false, 'rows' => 0, 'blocked' => true];
            }
            $state['verify_cursor'] = max(0, count($segments) - 1);
            $repair = admin_log_archive_job_repair_unverified_suffix($workspace, $state);
            if (empty($repair['ok'])) {
                throw new RuntimeException('unverified_segment_repair_blocked');
            }
            return ['complete' => false, 'rows' => 0, 'restarted' => true];
        }
        $state['phase'] = 'verified';
        admin_log_archive_job_write_state($workspace, $state);
        return ['complete' => true, 'rows' => 0];
    }
    $segment = (array) $segments[$cursor];
    $path = $workspace . DIRECTORY_SEPARATOR . (string) ($segment['file'] ?? '');
    $verification = admin_log_archive_job_verify_segment($path);
    $expectedArchiveHash = strtolower((string) ($segment['sha256'] ?? ''));
    $actualArchiveHash = is_file($path) && !is_link($path)
        && (int) filesize($path) === (int) ($segment['bytes'] ?? -1)
        ? hash_file('sha256', $path)
        : false;
    if (!is_string($actualArchiveHash)
        || preg_match('/^[a-f0-9]{64}$/D', $expectedArchiveHash) !== 1
        || !hash_equals($expectedArchiveHash, $actualArchiveHash)
    ) {
        $verification = ['ok' => false, 'reason' => 'segment_archive_hash_mismatch'];
    }
    if (empty($verification['ok'])) {
        if (!$repairInvalidSuffix) {
            return ['complete' => false, 'rows' => 0, 'blocked' => true];
        }
        $repair = admin_log_archive_job_repair_unverified_suffix($workspace, $state);
        if (empty($repair['ok'])) {
            throw new RuntimeException('unverified_segment_repair_blocked');
        }
        return ['complete' => false, 'rows' => 0, 'restarted' => true];
    }
    $manifest = (array) ($verification['manifest'] ?? []);
    $rows = (array) ($manifest['rows'] ?? []);
    $first = (int) ($rows[0]['id'] ?? 0);
    $last = (int) ($rows[count($rows) - 1]['id'] ?? 0);
    if ((string) ($manifest['date'] ?? '') !== (string) ($state['date'] ?? '')
        || (string) ($manifest['segment'] ?? '') !== basename((string) ($segment['file'] ?? ''), '.zip')
        || count($rows) !== (int) ($segment['row_count'] ?? -1)
        || $first !== (int) ($segment['first_log_id'] ?? -2)
        || $last !== (int) ($segment['last_log_id'] ?? -2)
        || ($cursor > 0 && $first <= (int) ($state['verified_last_id'] ?? 0))) {
        if (!$repairInvalidSuffix) {
            return ['complete' => false, 'rows' => 0, 'blocked' => true];
        }
        $repair = admin_log_archive_job_repair_unverified_suffix($workspace, $state);
        if (empty($repair['ok'])) {
            throw new RuntimeException('unverified_segment_repair_blocked');
        }
        return ['complete' => false, 'rows' => 0, 'restarted' => true];
    }
    foreach ($rows as $row) {
        if (preg_match('/^[a-f0-9]{64}$/D', strtolower((string) ($row['fingerprint'] ?? ''))) !== 1) {
            if (!$repairInvalidSuffix) {
                return ['complete' => false, 'rows' => 0, 'blocked' => true];
            }
            $repair = admin_log_archive_job_repair_unverified_suffix($workspace, $state);
            if (empty($repair['ok'])) {
                throw new RuntimeException('unverified_segment_repair_blocked');
            }
            return ['complete' => false, 'rows' => 0, 'restarted' => true];
        }
    }
    $state['verified_rows'] = (int) ($state['verified_rows'] ?? 0) + count($rows);
    if ((int) ($state['verified_first_id'] ?? 0) === 0) {
        $state['verified_first_id'] = $first;
    }
    $state['verified_last_id'] = $last;
    $state['verify_cursor'] = $cursor + 1;
    $state['phase'] = $state['verify_cursor'] >= count($segments) ? 'verified' : 'verifying';
    $state['updated_at'] = now_sql();
    admin_log_archive_job_write_state($workspace, $state);
    return ['complete' => $state['phase'] === 'verified', 'rows' => count($rows)];
}

/** Recheck staged segment file hashes before publishing their day index.
 * @param string $workspace Canonical active workspace path.
 * @param array<string,mixed> $state Mutable durable verified checkpoint.
 * @param float $deadline Absolute microtime deadline for this opportunity.
 * @return array{ok:bool,complete:bool,reason:string,segment_index?:int} Hash-sweep
 *     progress or a fail-closed integrity reason. Progress is durably
 *     checkpointed in small groups and the total read is bounded by job caps.
 */
function admin_log_archive_job_verify_publish_hashes(
    string $workspace,
    array &$state,
    float $deadline,
): array {
    $segments = (array) ($state['segments'] ?? []);
    if (!array_is_list($segments)
        || count($segments) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS
    ) {
        return ['ok' => false, 'complete' => false, 'reason' => 'segment_list_invalid'];
    }
    $segmentBytes = 0;
    foreach ($segments as $offset => $segment) {
        $number = $offset + 1;
        if (!is_array($segment)
            || ($segment['file'] ?? null) !== sprintf('segment-%06d.zip', $number)
            || (int) ($segment['bytes'] ?? 0) < 1
            || (int) ($segment['bytes'] ?? 0) > ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES
            || preg_match('/^[a-f0-9]{64}$/D', strtolower((string) ($segment['sha256'] ?? ''))) !== 1
        ) {
            return ['ok' => false, 'complete' => false, 'reason' => 'segment_metadata_invalid'];
        }
        $segmentBytes += (int) $segment['bytes'];
        if ($segmentBytes > ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES) {
            return ['ok' => false, 'complete' => false, 'reason' => 'workspace_budget_exceeded'];
        }
    }
    $cursor = max(0, (int) ($state['publication_hash_cursor'] ?? 0));
    if ($cursor > count($segments)) {
        return ['ok' => false, 'complete' => false, 'reason' => 'publication_hash_cursor_invalid'];
    }
    $persistedCursor = $cursor;
    while ($cursor < count($segments)) {
        if (microtime(true) >= $deadline) {
            break;
        }
        $segment = (array) $segments[$cursor];
        $path = $workspace . DIRECTORY_SEPARATOR . (string) $segment['file'];
        if (!is_file($path)
            || is_link($path)
            || realpath($path) !== $path
            || !admin_log_archive_job_file_is_single_link($path, $workspace)
            || (int) filesize($path) !== (int) $segment['bytes']
        ) {
            return [
                'ok' => false,
                'complete' => false,
                'reason' => 'publication_segment_identity_invalid',
            ];
        }
        $actualHash = hash_file('sha256', $path);
        if (!is_string($actualHash)
            || !hash_equals((string) $segment['sha256'], $actualHash)
        ) {
            return [
                'ok' => false,
                'complete' => false,
                'reason' => 'publication_segment_hash_mismatch',
                'segment_index' => $cursor,
            ];
        }
        $cursor++;
        $state['publication_hash_cursor'] = $cursor;
        if ($cursor % ADMIN_LOG_ARCHIVE_JOB_PUBLISH_HASH_CHECKPOINT_SEGMENTS === 0) {
            admin_log_archive_job_write_state($workspace, $state);
            $persistedCursor = $cursor;
        }
    }
    if ($cursor !== $persistedCursor) {
        $state['publication_hash_cursor'] = $cursor;
        admin_log_archive_job_write_state($workspace, $state);
    }
    return [
        'ok' => true,
        'complete' => $cursor === count($segments),
        'reason' => '',
    ];
}

/**
 * Execute one bounded write or verification slice, or atomically publish its index.
 * @param array{snapshot?:array<string,mixed>,deadline?:float|int,continuation_mode?:string} $options Optional initial snapshot, absolute deadline, or restricted `verify_publish_only` mode. The restricted mode advances only an existing verifying or verified checkpoint.
 * @return array<string,mixed> Worker phase, confirmed progress, byte cap, and safe reason.
 */
function admin_log_archive_job_run_slice(array $options = []): array
{
    $continuationModeProvided = array_key_exists(
        'continuation_mode',
        $options,
    );
    $rawContinuationMode = $continuationModeProvided
        ? $options['continuation_mode']
        : '';
    $continuationModeIsString = !$continuationModeProvided
        || is_string($rawContinuationMode);
    $continuationMode = $continuationModeIsString
        ? $rawContinuationMode
        : '';
    if (!$continuationModeIsString
        || !in_array($continuationMode, ['', 'verify_publish_only'], true)
        || ($continuationMode !== '' && isset($options['snapshot']))
    ) {
        return [
            'ok' => false,
            'worker_state' => 'blocked',
            'confirmed_rows' => 0,
            'capped_bytes' => 0,
            'safe_reason' => 'continuation_options_invalid',
        ];
    }
    $deadline = min(
        (float) ($options['deadline'] ?? INF),
        microtime(true) + ADMIN_LOG_ARCHIVE_JOB_SLICE_SECONDS,
    );
    if (isset($options['snapshot']) && is_array($options['snapshot'])) {
        $admission = admin_log_archive_job_begin_or_resume($options['snapshot']);
        if (empty($admission['ok'])) {
            return [
                'ok' => false,
                'worker_state' => (string) ($admission['state'] ?? 'blocked'),
                'confirmed_rows' => 0,
                'capped_bytes' => 0,
                'safe_reason' => (string) ($admission['reason'] ?? 'job_admission_blocked'),
            ];
        }
    }
    $workspace = admin_log_archive_job_workspace(false);
    if (!is_dir($workspace) || is_link($workspace) || realpath($workspace) !== $workspace) {
        return ['ok' => false, 'worker_state' => 'idle', 'confirmed_rows' => 0, 'capped_bytes' => 0, 'safe_reason' => 'no_active_job'];
    }
    $lock = admin_log_archive_job_lock($workspace);
    if (!is_resource($lock)) {
        return ['ok' => true, 'worker_state' => 'busy', 'confirmed_rows' => 0, 'capped_bytes' => 0, 'safe_reason' => 'workspace_locked'];
    }
    $cleanupNextSegmentScratch = $continuationMode !== 'verify_publish_only';
    try {
        $state = admin_log_archive_job_read_state($workspace);
        if ($state === []) {
            return ['ok' => false, 'worker_state' => 'blocked', 'confirmed_rows' => 0, 'capped_bytes' => 0, 'safe_reason' => 'checkpoint_invalid'];
        }
        if ($continuationMode === 'verify_publish_only'
            && !in_array((string) ($state['phase'] ?? ''), ['verifying', 'verified'], true)
        ) {
            return [
                'ok' => false,
                'worker_state' => (string) ($state['phase'] ?? 'blocked'),
                'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                'capped_bytes' => 0,
                'safe_reason' => 'continuation_phase_not_allowed',
            ];
        }
        $cleanupNextSegmentScratch = true;
        $recovery = admin_log_archive_job_reconcile_workspace($workspace, $state);
        if (empty($recovery['ok'])) {
            return [
                'ok' => false,
                'worker_state' => 'paused',
                'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, (int) ($recovery['active_bytes'] ?? 0)),
                'safe_reason' => (string) ($recovery['reason'] ?? 'workspace_reconciliation_failed'),
                'reclaimed_files' => (int) ($recovery['removed_files'] ?? 0),
                'reclaimed_bytes' => (int) ($recovery['removed_bytes'] ?? 0),
            ];
        }
        if (($state['phase'] ?? '') === 'writing'
            && count((array) ($state['segments'] ?? [])) >= ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
            return [
                'ok' => false,
                'worker_state' => 'paused',
                'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, (int) $recovery['active_bytes']),
                'safe_reason' => 'segment_count_cap',
                'reclaimed_files' => (int) $recovery['removed_files'],
                'reclaimed_bytes' => (int) $recovery['removed_bytes'],
            ];
        }
        if (microtime(true) >= $deadline) {
            return [
                'ok' => true, 'worker_state' => (string) $state['phase'],
                'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                'publication_hash_cursor' => (int) (
                    $state['publication_hash_cursor'] ?? 0
                ),
                'capped_bytes' => (int) $recovery['active_bytes'],
                'safe_reason' => 'slice_deadline',
            ];
        }
        if (($state['phase'] ?? 'writing') === 'verifying') {
            $step = admin_log_archive_job_verify_next_segment(
                $workspace,
                $state,
                $continuationMode !== 'verify_publish_only',
            );
            if (!empty($step['restarted'])) {
                return ['ok' => true, 'worker_state' => 'writing', 'published' => false, 'confirmed_rows' => (int) $state['confirmed_rows'], 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => 'unverified_segment_discarded_resume_confirmed_checkpoint'];
            }
            if (!empty($step['blocked'])) {
                return [
                    'ok' => false,
                    'worker_state' => 'paused',
                    'published' => false,
                    'confirmed_rows' => (int) $state['confirmed_rows'],
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => 'verification_repair_deferred',
                ];
            }
            if (!empty($step['complete'])) {
                return [
                    'ok' => true,
                    'worker_state' => 'verified',
                    'published' => false,
                    'confirmed_rows' => (int) $state['confirmed_rows'],
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => 'archive_verified_publication_pending',
                ];
            }
            return ['ok' => true, 'worker_state' => 'verifying', 'published' => false, 'confirmed_rows' => (int) $state['confirmed_rows'], 'verified_rows' => (int) ($state['verified_rows'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => 'segment_verification_checkpointed'];
        }
        if (($state['phase'] ?? 'writing') === 'verified') {
            $snapshot = (array) ($state['snapshot'] ?? []);
            $stateDate = $state['date'] ?? null;
            $snapshotDate = $snapshot['date'] ?? null;
            $identityValid = is_string($stateDate)
                && is_string($snapshotDate)
                && admin_log_archive_valid_date($stateDate)
                && $stateDate === $snapshotDate;
            if ($identityValid) {
                $expectedBounds = admin_log_archive_day_bounds($stateDate);
                $identityValid = ($snapshot['period_start'] ?? null)
                        === $expectedBounds['start']
                    && ($snapshot['period_end'] ?? null)
                        === $expectedBounds['end'];
            }
            if (!$identityValid) {
                return [
                    'ok' => false,
                    'worker_state' => 'paused',
                    'published' => false,
                    'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'publication_hash_cursor' => (int) (
                        $state['publication_hash_cursor'] ?? 0
                    ),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => 'verified_checkpoint_identity_invalid',
                ];
            }
            $integrity = admin_log_archive_job_verify_publish_hashes(
                $workspace,
                $state,
                $deadline,
            );
            if (empty($integrity['ok'])) {
                $snapshot = (array) ($state['snapshot'] ?? []);
                $stateDate = $state['date'] ?? null;
                $snapshotDate = $snapshot['date'] ?? null;
                $segmentIndex = (int) ($integrity['segment_index'] ?? -1);
                $segments = (array) ($state['segments'] ?? []);
                $repairable = $continuationMode === ''
                    && ($integrity['reason'] ?? '')
                        === 'publication_segment_hash_mismatch'
                    && is_string($stateDate)
                    && is_string($snapshotDate)
                    && admin_log_archive_valid_date($stateDate)
                    && $stateDate === $snapshotDate
                    && ($snapshot['period_start'] ?? null)
                        === admin_log_archive_day_bounds($stateDate)['start']
                    && ($snapshot['period_end'] ?? null)
                        === admin_log_archive_day_bounds($stateDate)['end']
                    && $segmentIndex >= 0
                    && $segmentIndex < count($segments)
                    && (int) ($state['verify_cursor'] ?? -1)
                        === count($segments)
                    && (int) ($state['verified_rows'] ?? -1)
                        === (int) ($snapshot['row_count'] ?? -2)
                    && (int) ($state['confirmed_rows'] ?? -1)
                        === (int) ($snapshot['row_count'] ?? -2)
                    && !file_exists(
                        $workspace . DIRECTORY_SEPARATOR . 'day-index.json',
                    );
                if ($repairable) {
                    $state['verify_cursor'] = $segmentIndex;
                    $repair = admin_log_archive_job_repair_unverified_suffix(
                        $workspace,
                        $state,
                    );
                    if (!empty($repair['ok'])) {
                        return [
                            'ok' => true,
                            'worker_state' => 'writing',
                            'published' => false,
                            'confirmed_rows' => (int) $repair['confirmed_rows'],
                            'verified_rows' => 0,
                            'publication_hash_cursor' => 0,
                            'capped_bytes' => min(
                                ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                                admin_log_archive_job_retained_bytes(
                                    $workspace,
                                    $state,
                                ),
                            ),
                            'safe_reason' => 'publication_hash_mismatch_suffix_repaired',
                        ];
                    }
                    return [
                        'ok' => false,
                        'worker_state' => 'paused',
                        'published' => false,
                        'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                        'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                        'publication_hash_cursor' => (int) (
                            $state['publication_hash_cursor'] ?? 0
                        ),
                        'capped_bytes' => min(
                            ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                            admin_log_archive_job_retained_bytes(
                                $workspace,
                                $state,
                            ),
                        ),
                        'safe_reason' => 'publication_integrity_repair_blocked',
                    ];
                }
                return [
                    'ok' => false,
                    'worker_state' => 'paused',
                    'published' => false,
                    'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'publication_hash_cursor' => (int) (
                        $state['publication_hash_cursor'] ?? 0
                    ),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => (string) (
                        $integrity['reason'] ?? 'publication_integrity_failed'
                    ),
                ];
            }
            if (empty($integrity['complete']) || microtime(true) >= $deadline) {
                return [
                    'ok' => true,
                    'worker_state' => 'verified',
                    'published' => false,
                    'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'publication_hash_cursor' => (int) (
                        $state['publication_hash_cursor'] ?? 0
                    ),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => empty($integrity['complete'])
                        ? 'publication_integrity_checkpointed'
                        : 'publication_integrity_budget_exhausted',
                ];
            }
            $publish = admin_log_archive_job_publish($workspace, $state);
            return ['ok' => true, 'worker_state' => 'published', 'published' => true, 'confirmed_rows' => (int) $state['confirmed_rows'], 'verified_rows' => (int) ($state['verified_rows'] ?? 0), 'publication_hash_cursor' => (int) ($state['publication_hash_cursor'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, (int) array_sum(array_column((array) $state['segments'], 'bytes'))), 'safe_reason' => '', 'archive' => $publish];
        }
        $step = admin_log_archive_job_write_segment($workspace, $state, $deadline);
        if (empty($step['ok'])) {
            $state['last_safe_reason'] = (string) ($step['reason'] ?? 'unknown');
            $state['updated_at'] = now_sql();
            admin_log_archive_job_write_state($workspace, $state);
            return ['ok' => false, 'worker_state' => 'paused', 'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => $state['last_safe_reason']];
        }
        if (!empty($step['complete'])) {
            $state['phase'] = 'verifying';
            $state['verify_cursor'] = 0;
            $state['verified_rows'] = 0;
            $state['verified_first_id'] = 0;
            $state['verified_last_id'] = 0;
            admin_log_archive_job_write_state($workspace, $state);
            $step = admin_log_archive_job_verify_next_segment($workspace, $state);
            if (!empty($step['restarted'])) {
                return ['ok' => true, 'worker_state' => 'writing', 'published' => false, 'confirmed_rows' => (int) $state['confirmed_rows'], 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => 'unverified_segment_discarded_resume_confirmed_checkpoint'];
            }
            if (!empty($step['complete'])) {
                return [
                    'ok' => true,
                    'worker_state' => 'verified',
                    'published' => false,
                    'confirmed_rows' => (int) $state['confirmed_rows'],
                    'verified_rows' => (int) ($state['verified_rows'] ?? 0),
                    'capped_bytes' => min(
                        ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
                        admin_log_archive_job_retained_bytes($workspace, $state),
                    ),
                    'safe_reason' => 'archive_verified_publication_pending',
                ];
            }
            return ['ok' => true, 'worker_state' => 'verifying', 'published' => false, 'confirmed_rows' => (int) $state['confirmed_rows'], 'verified_rows' => (int) ($state['verified_rows'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => 'segment_verification_checkpointed'];
        }
        return ['ok' => true, 'worker_state' => 'writing', 'published' => false, 'confirmed_rows' => (int) $state['confirmed_rows'], 'slice_rows' => (int) ($step['confirmed_rows'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, admin_log_archive_job_retained_bytes($workspace, $state)), 'safe_reason' => 'slice_complete'];
    } catch (Throwable $exception) {
        $reason = in_array($exception->getMessage(), ['row_exceeds_1_mib_limit'], true)
            ? $exception->getMessage()
            : 'worker_exception:' . $exception::class;
        $fresh = admin_log_archive_job_read_state($workspace);
        $bytes = 0;
        try {
            $bytes = admin_log_archive_job_retained_bytes($workspace, $fresh);
        } catch (Throwable) {
            $reason = 'checkpoint_or_segment_invalid';
        }
        return ['ok' => false, 'worker_state' => 'paused', 'confirmed_rows' => (int) ($fresh['confirmed_rows'] ?? 0), 'capped_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, $bytes), 'safe_reason' => $reason];
    } finally {
        if ($cleanupNextSegmentScratch) {
            $nextSegment = sprintf(
                'segment-%06d',
                count((array) ($state['segments'] ?? [])) + 1,
            );
            foreach (['.json.tmp', '.html.tmp', '.zip.tmp'] as $suffix) {
                $scratch = $workspace
                    . DIRECTORY_SEPARATOR . '.' . $nextSegment . $suffix;
                admin_log_archive_job_safe_unlink(
                    $workspace,
                    $scratch,
                    '.' . $nextSegment . $suffix,
                );
            }
        }
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Prepare the owned workspace before a live-retention policy change without touching database rows.
 * @param string $mode Either preserve the verified resumable prefix or reset unpublished staging before direct deletion.
 * @return array<string,mixed> Workspace path, phase/progress, reclaimed counters, and a safe reason.
 */
function admin_log_archive_job_prepare_policy_change(string $mode): array
{
    if (!in_array($mode, ['preserve', 'reset'], true)) {
        return ['ok' => false, 'mode' => $mode, 'worker_state' => 'blocked', 'workspace_path' => '', 'confirmed_rows' => 0, 'verified_rows' => 0, 'preserved_segments' => 0, 'reclaimed_files' => 0, 'reclaimed_bytes' => 0, 'safe_reason' => 'unsupported_policy_mode'];
    }
    try {
        $workspace = admin_log_archive_job_workspace(false);
    } catch (Throwable) {
        return ['ok' => false, 'mode' => $mode, 'worker_state' => 'blocked', 'workspace_path' => '', 'confirmed_rows' => 0, 'verified_rows' => 0, 'preserved_segments' => 0, 'reclaimed_files' => 0, 'reclaimed_bytes' => 0, 'safe_reason' => 'archive_root_not_canonical'];
    }
    if (!is_dir($workspace)) {
        return ['ok' => true, 'mode' => $mode, 'worker_state' => 'idle', 'workspace_path' => $workspace, 'confirmed_rows' => 0, 'verified_rows' => 0, 'preserved_segments' => 0, 'reclaimed_files' => 0, 'reclaimed_bytes' => 0, 'safe_reason' => 'no_active_workspace'];
    }
    if (is_link($workspace) || realpath($workspace) !== $workspace) {
        return ['ok' => false, 'mode' => $mode, 'worker_state' => 'blocked', 'workspace_path' => $workspace, 'confirmed_rows' => 0, 'verified_rows' => 0, 'preserved_segments' => 0, 'reclaimed_files' => 0, 'reclaimed_bytes' => 0, 'safe_reason' => 'workspace_not_canonical'];
    }
    $lock = admin_log_archive_job_lock($workspace);
    if (!is_resource($lock)) {
        return ['ok' => false, 'mode' => $mode, 'worker_state' => 'busy', 'workspace_path' => $workspace, 'confirmed_rows' => 0, 'verified_rows' => 0, 'preserved_segments' => 0, 'reclaimed_files' => 0, 'reclaimed_bytes' => 0, 'safe_reason' => 'workspace_locked'];
    }
    $removeLockAfterRelease = false;
    $result = [];
    try {
        $state = admin_log_archive_job_read_state($workspace);
        if ($state === []) {
            $entries = admin_log_archive_job_workspace_entries($workspace, 16);
            if ($entries === null) {
                $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => 'workspace_entry_cap_or_unreadable'];
            } elseif ($entries === [] || $entries === ['.worker.lock']) {
                if ($entries === ['.worker.lock']
                    && !admin_log_archive_job_file_is_single_link($workspace . DIRECTORY_SEPARATOR . '.worker.lock', $workspace)) {
                    $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => 'worker_lock_ownership_unproven'];
                } else {
                    $removeLockAfterRelease = true;
                    $result = ['ok' => true, 'worker_state' => 'idle', 'safe_reason' => 'no_active_job_state'];
                }
            } elseif (count($entries) === 2
                && in_array('.checkpoint.tmp', $entries, true)
                && in_array('.worker.lock', $entries, true)) {
                $tmp = $workspace . DIRECTORY_SEPARATOR . '.checkpoint.tmp';
                if (!admin_log_archive_job_file_is_single_link($tmp, $workspace)
                    || (int) filesize($tmp) > ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES) {
                    $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => 'first_checkpoint_scratch_ownership_unproven'];
                } else {
                    $pending = admin_log_archive_job_read_json_file($tmp, ADMIN_LOG_ARCHIVE_JOB_MAX_CHECKPOINT_BYTES);
                    $pendingSnapshot = is_array($pending['snapshot'] ?? null) ? $pending['snapshot'] : [];
                    if ($pendingSnapshot !== []
                        && ($pending['format'] ?? '') === 'php-gallery-admin-log-segments-v1') {
                        $first = admin_log_archive_job_recover_first_checkpoint($workspace, $pendingSnapshot);
                        if (!empty($first['ok']) && !empty($first['recovered'])) {
                            $state = admin_log_archive_job_read_state($workspace);
                        } elseif (empty($first['ok'])) {
                            $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => $first['reason']];
                        } else {
                            $removeLockAfterRelease = true;
                            $result = ['ok' => true, 'worker_state' => 'idle', 'safe_reason' => $first['reason']];
                        }
                    } else {
                        if (admin_log_archive_job_safe_unlink($workspace, $tmp, '.checkpoint.tmp')) {
                            $removeLockAfterRelease = true;
                            $result = ['ok' => true, 'worker_state' => 'idle', 'safe_reason' => 'invalid_or_truncated_first_checkpoint_discarded'];
                        } else {
                            $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => 'first_checkpoint_scratch_cleanup_failed'];
                        }
                    }
                }
            } else {
                $result = ['ok' => false, 'worker_state' => 'blocked', 'safe_reason' => 'checkpoint_invalid_or_unknown_artifacts'];
            }
        }
        if ($result === [] && $state !== []) {
            if (($state['phase'] ?? '') === 'resetting') {
                $mode = 'reset';
            }
            $reconciliation = admin_log_archive_job_reconcile_workspace($workspace, $state);
            if (empty($reconciliation['ok'])) {
                $result = [
                    'ok' => false,
                    'worker_state' => 'paused',
                    'safe_reason' => (string) ($reconciliation['reason'] ?? 'workspace_reconciliation_failed'),
                    'reclaimed_files' => (int) ($reconciliation['removed_files'] ?? 0),
                    'reclaimed_bytes' => (int) ($reconciliation['removed_bytes'] ?? 0),
                ];
            } elseif ($mode === 'preserve') {
                if (($state['phase'] ?? '') === 'resetting') {
                    $result = ['ok' => false, 'worker_state' => 'paused', 'safe_reason' => 'explicit_reset_in_progress'];
                } else {
                    $result = [
                        'ok' => true,
                        'worker_state' => (string) ($state['phase'] ?? 'writing'),
                        'safe_reason' => 'verified_prefix_preserved',
                        'reclaimed_files' => (int) $reconciliation['removed_files'],
                        'reclaimed_bytes' => (int) $reconciliation['removed_bytes'],
                    ];
                }
            } else {
                $dayIndex = $workspace . DIRECTORY_SEPARATOR . 'day-index.json';
                if (file_exists($dayIndex)
                    && !admin_log_archive_job_safe_unlink($workspace, $dayIndex, 'day-index.json')) {
                    $result = ['ok' => false, 'worker_state' => 'paused', 'safe_reason' => 'unpublished_day_index_cleanup_failed'];
                } else {
                    $reset = $state;
                    $reset['phase'] = 'resetting';
                    $reset['segments'] = [];
                    $reset['confirmed_rows'] = 0;
                    $reset['cursor_id'] = max(0, (int) ($reset['snapshot']['first_log_id'] ?? 1) - 1);
                    $reset['verify_cursor'] = 0;
                    $reset['verified_rows'] = 0;
                    $reset['verified_first_id'] = 0;
                    $reset['verified_last_id'] = 0;
                    $reset['updated_at'] = now_sql();
                    admin_log_archive_job_write_state($workspace, $reset);
                    $cleanup = admin_log_archive_job_reconcile_workspace($workspace, $reset);
                    if (empty($cleanup['ok'])) {
                        $result = ['ok' => false, 'worker_state' => 'paused', 'safe_reason' => (string) ($cleanup['reason'] ?? 'reset_cleanup_failed'), 'reclaimed_files' => (int) ($cleanup['removed_files'] ?? 0), 'reclaimed_bytes' => (int) ($cleanup['removed_bytes'] ?? 0)];
                    } else {
                        $checkpoint = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
                        if (!admin_log_archive_job_safe_unlink($workspace, $checkpoint, 'checkpoint.json')) {
                            $result = ['ok' => false, 'worker_state' => 'paused', 'safe_reason' => 'reset_checkpoint_cleanup_failed', 'reclaimed_files' => (int) $cleanup['removed_files'], 'reclaimed_bytes' => (int) $cleanup['removed_bytes']];
                        } else {
                            $removeLockAfterRelease = true;
                            $result = ['ok' => true, 'worker_state' => 'idle', 'safe_reason' => 'unpublished_job_reset_before_direct_delete', 'reclaimed_files' => (int) $cleanup['removed_files'] + count((array) ($state['segments'] ?? [])) + 1, 'reclaimed_bytes' => (int) $cleanup['removed_bytes'] + (int) ($reconciliation['active_bytes'] ?? 0)];
                        }
                    }
                }
            }
        }
        $result += [
            'confirmed_rows' => (int) ($state['confirmed_rows'] ?? 0),
            'verified_rows' => (int) ($state['verified_rows'] ?? 0),
            'preserved_segments' => count((array) ($state['segments'] ?? [])),
            'active_bytes' => (int) ($reconciliation['active_bytes'] ?? 0),
        ];
    } catch (Throwable $exception) {
        $result = ['ok' => false, 'worker_state' => 'paused', 'safe_reason' => 'policy_change_prepare_failed:' . $exception::class];
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($removeLockAfterRelease) {
        $lockPath = $workspace . DIRECTORY_SEPARATOR . '.worker.lock';
        if (!admin_log_archive_job_safe_unlink($workspace, $lockPath, '.worker.lock')
            || !@rmdir($workspace)) {
            $result = ['ok' => false] + $result;
            $result['worker_state'] = 'paused';
            $result['safe_reason'] = 'worker_lock_cleanup_failed';
        }
    }
    return [
        'ok' => !empty($result['ok']),
        'mode' => $mode,
        'worker_state' => (string) ($result['worker_state'] ?? 'paused'),
        'workspace_path' => $workspace,
        'confirmed_rows' => max(0, (int) ($result['confirmed_rows'] ?? 0)),
        'verified_rows' => max(0, (int) ($result['verified_rows'] ?? 0)),
        'preserved_segments' => max(0, (int) ($result['preserved_segments'] ?? 0)),
        'reclaimed_files' => max(0, (int) ($result['reclaimed_files'] ?? 0)),
        'reclaimed_bytes' => max(0, (int) ($result['reclaimed_bytes'] ?? 0)),
        'active_bytes' => min(ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES, max(0, (int) ($result['active_bytes'] ?? 0))),
        'safe_reason' => (string) ($result['safe_reason'] ?? ''),
    ];
}

/**
 * Locate and structurally verify the size-bounded published day index.
 * @param string $date Canonical YYYY-MM-DD archive date.
 * @return array{ok:bool,reason?:string,path?:string,index?:array<string,mixed>,cleanup?:array<string,mixed>,retirement?:array<string,mixed>} Index, cleanup, and retirement state.
 */
function admin_log_archive_job_published_index(string $date): array
{
    if (!admin_log_archive_valid_date($date)) {
        return ['ok' => false, 'reason' => 'invalid_date'];
    }
    try {
        $root = admin_log_archive_job_canonical_root(false);
    } catch (Throwable) {
        return ['ok' => false, 'reason' => 'archive_root_symlink'];
    }
    if ($root === null) {
        return ['ok' => false, 'reason' => 'index_missing'];
    }
    $yearPath = $root . DIRECTORY_SEPARATOR . substr($date, 0, 4);
    $monthPath = $yearPath . DIRECTORY_SEPARATOR . substr($date, 5, 2);
    if (is_link($yearPath) || is_link($monthPath)) {
        return ['ok' => false, 'reason' => 'archive_date_path_symlink'];
    }
    if (!is_dir($yearPath) || !is_dir($monthPath)) {
        return ['ok' => false, 'reason' => 'index_missing'];
    }
    if (realpath($yearPath) !== $yearPath || realpath($monthPath) !== $monthPath) {
        return ['ok' => false, 'reason' => 'archive_date_path_not_canonical'];
    }
    $dir = $monthPath . DIRECTORY_SEPARATOR . '.admin-logs-' . $date . '.segments';
    $path = $dir . DIRECTORY_SEPARATOR . 'day-index.json';
    if (!is_dir($dir) || is_link($dir) || realpath($dir) !== $dir) {
        return ['ok' => false, 'reason' => 'index_missing'];
    }
    $index = admin_log_archive_job_read_json_file($path, ADMIN_LOG_ARCHIVE_JOB_MAX_INDEX_BYTES);
    if (!is_array($index) || ($index['format'] ?? '') !== 'php-gallery-admin-log-segments-v1'
        || ($index['date'] ?? '') !== $date
        || !is_array($index['segments'] ?? null)
        || count($index['segments']) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
        return ['ok' => false, 'reason' => 'index_invalid'];
    }
    $count = 0;
    $priorSegment = 0;
    foreach ((array) ($index['segments'] ?? []) as $segment) {
        $name = (string) ($segment['file'] ?? '');
        $number = (int) ($segment['segment_number'] ?? 0);
        if (preg_match('/^segment-[0-9]{6}\.zip$/D', $name) !== 1
            || $number !== $priorSegment + 1
            || $name !== sprintf('segment-%06d.zip', $number)) {
            return ['ok' => false, 'reason' => 'segment_name_invalid'];
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', strtolower((string) ($segment['sha256'] ?? '')))
            || (int) ($segment['row_count'] ?? 0) < 1
            || (int) ($segment['first_log_id'] ?? 0) < 1
            || (int) ($segment['last_log_id'] ?? 0) < (int) ($segment['first_log_id'] ?? 0)) {
            return ['ok' => false, 'reason' => 'segment_index_mismatch'];
        }
        $priorSegment = $number;
        $count += (int) $segment['row_count'];
    }
    if ($count !== (int) ($index['row_count'] ?? -1)) {
        return ['ok' => false, 'reason' => 'index_count_mismatch'];
    }
    $cleanupPath = $dir . DIRECTORY_SEPARATOR . '.cleanup-state.json';
    $cleanup = [];
    if (file_exists($cleanupPath)) {
        $cleanup = admin_log_archive_job_read_json_file($cleanupPath, ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES);
        if (($cleanup['format'] ?? '') !== 'php-gallery-admin-log-segment-cleanup-v1'
            || !is_array($cleanup['completed_segments'] ?? null)
            || count($cleanup['completed_segments']) > ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS) {
            return ['ok' => false, 'reason' => 'cleanup_receipt_invalid'];
        }
    }
    $retirementPath = $dir . DIRECTORY_SEPARATOR . '.retirement-state.json';
    $retirement = [];
    if (file_exists($retirementPath)) {
        $retirement = admin_log_archive_job_read_json_file($retirementPath, ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES);
        if (($retirement['format'] ?? '') !== 'php-gallery-admin-log-segment-retirement-v1'
            || !in_array(($retirement['state'] ?? ''), ['retiring', 'retired'], true)
            || (int) ($retirement['segment_count'] ?? -1) !== count($index['segments'])) {
            return ['ok' => false, 'reason' => 'retirement_marker_invalid'];
        }
    }
    return ['ok' => true, 'path' => $dir, 'index' => $index, 'cleanup' => $cleanup, 'retirement' => $retirement];
}

/**
 * Verify one indexed immutable segment without rescanning the entire day.
 * @param string $date Canonical YYYY-MM-DD archive date.
 * @param int $segmentNumber One-based segment index.
 * @return array<string,mixed> Segment manifest and index, or a safe failure reason.
 */
function admin_log_archive_job_verify_published_segment(string $date, int $segmentNumber): array
{
    $published = admin_log_archive_job_published_index($date);
    if (empty($published['ok'])) {
        return $published;
    }
    if (in_array(($published['retirement']['state'] ?? ''), ['retiring', 'retired'], true)) {
        return ['ok' => false, 'reason' => 'archive_retiring'];
    }
    $segment = ((array) ($published['index']['segments'] ?? []))[$segmentNumber - 1] ?? null;
    if (!is_array($segment) || (int) ($segment['segment_number'] ?? 0) !== $segmentNumber) {
        return ['ok' => false, 'reason' => 'segment_not_indexed'];
    }
    $path = (string) $published['path'] . DIRECTORY_SEPARATOR . (string) $segment['file'];
    if (!is_file($path) || is_link($path) || realpath($path) !== $path
        || !hash_equals((string) $segment['sha256'], (string) hash_file('sha256', $path))) {
        return ['ok' => false, 'reason' => 'segment_file_invalid'];
    }
    $verification = admin_log_archive_job_verify_segment($path);
    if (empty($verification['ok'])) {
        return $verification;
    }
    $manifest = (array) ($verification['manifest'] ?? []);
    if ((int) ($manifest['row_count'] ?? -1) !== (int) ($segment['row_count'] ?? -2)
        || (int) ($manifest['first_log_id'] ?? -1) !== (int) ($segment['first_log_id'] ?? -2)
        || (int) ($manifest['last_log_id'] ?? -1) !== (int) ($segment['last_log_id'] ?? -2)
        || (string) ($manifest['segment'] ?? '') !== basename((string) $segment['file'], '.zip')
        || (string) ($manifest['date'] ?? '') !== $date) {
        return ['ok' => false, 'reason' => 'segment_index_mismatch'];
    }
    return [
        'ok' => true,
        'segment' => $segment,
        'manifest' => $manifest,
        'index' => $published['index'],
        'path' => $path,
        'cleanup' => (array) ($published['cleanup'] ?? []),
        'retirement' => (array) ($published['retirement'] ?? []),
    ];
}

/**
 * Delete one verified segment's exact rows and persist idempotent cleanup progress.
 * @param string $date Canonical YYYY-MM-DD archive date.
 * @param int $segmentNumber One-based segment index.
 * @return array<string,mixed> Confirmed deletes, missing rows, and cleanup receipt state.
 */
function admin_log_archive_job_delete_published_segment(string $date, int $segmentNumber): array
{
    $verified = admin_log_archive_job_verify_published_segment($date, $segmentNumber);
    if (empty($verified['ok'])) {
        throw new RuntimeException('Segmented archive index failed verification.');
    }
    if (($verified['retirement']['state'] ?? '') === 'retiring'
        || ($verified['retirement']['state'] ?? '') === 'retired') {
        throw new RuntimeException('Segmented archive is being retired; row cleanup was stopped.');
    }
    $cleanup = admin_log_archive_job_delete_exact_rows((array) ($verified['manifest']['rows'] ?? []));
    $dir = dirname((string) $verified['path']);
    $cleanupPath = $dir . DIRECTORY_SEPARATOR . '.cleanup-state.json';
    if (is_link($cleanupPath)) {
        throw new RuntimeException('Segment cleanup receipt path is unsafe.');
    }
    $prior = (array) ($verified['cleanup'] ?? []);
    $completed = array_values(array_unique(array_map('intval', (array) ($prior['completed_segments'] ?? []))));
    if (!in_array($segmentNumber, $completed, true)) {
        $completed[] = $segmentNumber;
        sort($completed);
    }
    $receipt = [
        'format' => 'php-gallery-admin-log-segment-cleanup-v1',
        'updated_at' => now_sql(),
        'completed_segments' => $completed,
        'confirmed_deleted_rows' => max(0, (int) ($prior['confirmed_deleted_rows'] ?? 0)) + (int) ($cleanup['deleted'] ?? 0),
        'segment_count' => count((array) ($verified['index']['segments'] ?? [])),
    ];
    $tmp = $dir . DIRECTORY_SEPARATOR . '.cleanup-state.tmp';
    if (file_exists($tmp) && !admin_log_archive_job_file_is_single_link($tmp, $dir)) {
        throw new RuntimeException('Segment cleanup receipt temp path is unsafe.');
    }
    $encoded = json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || strlen($encoded) + 1 > ADMIN_LOG_ARCHIVE_JOB_MAX_RECEIPT_BYTES
        || @file_put_contents($tmp, $encoded . "\n", LOCK_EX) !== strlen($encoded) + 1
        || !@rename($tmp, $cleanupPath)) {
        throw new RuntimeException('Unable to persist segment cleanup progress.');
    }
    return $cleanup + [
        'ok' => true,
        'cleanup_completed_segments' => $completed,
        'cleanup_complete' => count($completed) >= $receipt['segment_count'],
        'confirmed_deleted_rows' => $receipt['confirmed_deleted_rows'],
    ];
}
