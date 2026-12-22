<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_export_jobs/storage.php
 * Module Type: Service Part
 * Purpose: Own job storage, admission, status, and scheduler receipts.
 * Responsibilities: Implement one part of the complete log export service.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
namespace Gallery\Services;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use const Gallery\Core\ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES;
use function Gallery\Models\admin_log_export_job_model_batch;
use function Gallery\Models\admin_log_export_job_model_snapshot;

/**
 * Resolve the installation's private export-job root.
 * @return string Absolute project data path or an explicit disposable fixture path.
 */
function admin_log_export_job_root(): string
{
    if (defined('ADMIN_LOG_EXPORT_JOB_TEST_ROOT')) {
        return rtrim(
            (string) constant('ADMIN_LOG_EXPORT_JOB_TEST_ROOT'),
            DIRECTORY_SEPARATOR,
        ) . DIRECTORY_SEPARATOR . 'jobs';
    }
    return dirname(__DIR__, 3)
        . DIRECTORY_SEPARATOR
        . 'data'
        . DIRECTORY_SEPARATOR
        . 'admin-log-exports';
}

/**
 * Create and protect the private export root before any job state is written.
 *
 * @return string Canonical absolute export-job root directory.
 * @throws RuntimeException When the root cannot be established safely.
 */
function admin_log_export_job_ensure_root(): string
{
    $root = admin_log_export_job_root();
    if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    if (is_link($root)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    $real = realpath($root);
    if (!is_string($real)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    $denyPath = $real . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_link($denyPath) || (file_exists($denyPath) && !is_file($denyPath))) {
        throw new RuntimeException('Export job storage requires recovery.');
    }
    if (!is_file($denyPath)) {
        $deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
        if (@file_put_contents($denyPath, $deny, LOCK_EX) === false) {
            throw new RuntimeException('Export job storage is unavailable.');
        }
    }
    return $real;
}

/**
 * Return the fixed cache marker shared with request-scheduler observations.
 *
 * @return string Absolute installation-local marker path.
 */
function admin_log_export_job_marker_path(): string
{
    $applicationRoot = defined('ADMIN_LOG_EXPORT_JOB_TEST_ROOT')
        ? (string) constant('ADMIN_LOG_EXPORT_JOB_TEST_ROOT')
        : dirname(__DIR__, 3);
    $cache = $applicationRoot . DIRECTORY_SEPARATOR . 'cache';
    if (is_link($cache)
        || (!is_dir($cache) && !@mkdir($cache, 0775, true) && !is_dir($cache))) {
        throw new RuntimeException('Export job marker is unavailable.');
    }
    return $cache
        . DIRECTORY_SEPARATOR
        . 'admin-log-export-job.json';
}

/**
 * Serialize marker changes after any queue and worker leases already held.
 *
 * @param string $path Canonical scheduler marker path.
 * @return resource Open marker lease.
 * @throws RuntimeException When the lease cannot be safely opened.
 */
function admin_log_export_job_marker_lock(string $path): mixed
{
    $lockPath = $path . '.lock';
    if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
        throw new RuntimeException('Export job marker is unavailable.');
    }
    $handle = @fopen($lockPath, 'c');
    if (!is_resource($handle)) {
        throw new RuntimeException('Export job marker is unavailable.');
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new RuntimeException('Export job marker is unavailable.');
    }
    return $handle;
}

/**
 * Atomically publish or clear the tiny scheduler marker for an active job.
 *
 * @param ?string $jobId Active job identifier, or null to clear a matching marker.
 * @param int $nextRunAt Scheduler due time in Unix seconds.
 * @param bool $admitting Whether the creator already holds the queue lease and will publish state next.
 * @return void Writes a bounded marker or removes only the named job's marker.
 * @throws RuntimeException When marker storage fails.
 */
function admin_log_export_job_marker_write(
    ?string $jobId,
    int $nextRunAt = 0,
    bool $admitting = false,
): void {
    $path = admin_log_export_job_marker_path();
    if ($jobId === null) {
        return;
    }
    if (preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1) {
        throw new RuntimeException('Export job marker is invalid.');
    }
    $lock = admin_log_export_job_marker_lock($path);
    try {
        if (!$admitting) {
            $state = admin_log_export_job_read_state($jobId);
            if (in_array(($state['status'] ?? ''), ['completed', 'failed', 'cancelled'], true)) {
                return;
            }
            $nextRunAt = (int) ($state['next_run_at'] ?? $nextRunAt);
        }
        admin_log_export_job_write_schedule($path, [
            'job_id' => $jobId,
            'next_run_at' => max(0, $nextRunAt),
        ]);
    } finally {
        fclose($lock);
    }
}

/**
 * Publish bounded export scheduling data atomically for passive request observations.
 * @param string $path Private destination in the application cache.
 * @param array<string,int|string> $schedule Due time and optional active job identity.
 * @return void Replaces the marker only after the new data is complete.
 * @throws RuntimeException When marker storage fails.
 */
function admin_log_export_job_write_schedule(string $path, array $schedule): void
{
    $json = json_encode($schedule, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $temporary = tempnam(dirname($path), '.admin-log-export-marker-');
    if ($temporary === false) {
        throw new RuntimeException('Export job marker is unavailable.');
    }
    try {
        if (@file_put_contents($temporary, $json, LOCK_EX) === false
            || !@rename($temporary, $path)) {
            throw new RuntimeException('Export job marker is unavailable.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/**
 * Clear a marker only when it still identifies the completed or failed job.
 *
 * @param string $jobId Terminal runner-generated job identifier.
 * @return void Leaves a newer concurrent job marker untouched.
 */
function admin_log_export_job_marker_clear(string $jobId): void
{
    $path = admin_log_export_job_marker_path();
    $lock = admin_log_export_job_marker_lock($path);
    try {
        if (is_link($path) || !is_file($path)) {
            return;
        }
        $existing = json_decode((string) @file_get_contents($path, false, null, 0, 512), true);
        if (is_array($existing) && hash_equals($jobId, (string) ($existing['job_id'] ?? ''))) {
            @unlink($path);
        }
    } finally {
        fclose($lock);
    }
}

/**
 * Acquire a nonblocking installation-wide job-creation lease.
 *
 * @return resource|false Open queue lock or false when another creator owns it.
 */
function admin_log_export_job_queue_lock(): mixed
{
    $path = admin_log_export_job_ensure_root()
        . DIRECTORY_SEPARATOR
        . 'queue.lock';
    if (is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('Export job storage requires recovery.');
    }
    $handle = @fopen($path, 'c');
    if (!is_resource($handle) || !@flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }
    return $handle;
}

/**
 * Count bytes already owned by retained export job directories.
 *
 * @param bool $clamp Whether admission can stop counting at its hard ceiling.
 * @return int Total owned regular-file bytes under validated export directories.
 */
function admin_log_export_job_storage_usage(bool $clamp = true): int
{
    $root = admin_log_export_job_ensure_root();
    $bytes = 0;
    foreach (scandir($root) ?: [] as $child) {
        if ($child === '.' || $child === '..') {
            continue;
        }
        $directory = $root . DIRECTORY_SEPARATOR . $child;
        if (is_link($directory)) {
            return ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES;
        }
        if (!is_dir($directory)) {
            continue;
        }
        $resolved = realpath($directory);
        if (!is_string($resolved) || dirname($resolved) !== $root) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $resolved,
                RecursiveDirectoryIterator::SKIP_DOTS,
            ),
        );
        foreach ($iterator as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $size = $item->getSize();
                $bytes += max(0, $size);
                if ($clamp && $bytes >= ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES) {
                    return ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES;
                }
            }
        }
    }
    return $bytes;
}

/**
 * Remove empty canonical job directories left before checkpoint publication.
 *
 * This function is called only while the installation-wide creation lease is
 * held. It removes no regular file, symlink, nonempty workspace, or unknown
 * root entry.
 *
 * @return int Number of empty pre-checkpoint job directories removed.
 */
function admin_log_export_job_recover_empty_allocations(): int
{
    $root = admin_log_export_job_ensure_root();
    $children = scandir($root) ?: [];
    if (count($children) > 40) {
        return 0;
    }
    $removed = 0;
    foreach ($children as $child) {
        if (preg_match('/^[a-f0-9]{32}$/D', $child) !== 1) {
            continue;
        }
        $directory = $root . DIRECTORY_SEPARATOR . $child;
        if (!is_dir($directory) || is_link($directory)) {
            continue;
        }
        $resolved = realpath($directory);
        if (!is_string($resolved) || dirname($resolved) !== $root) {
            continue;
        }
        $entries = array_values(array_diff(
            scandir($resolved) ?: [],
            ['.', '..'],
        ));
        if ($entries === []) {
            if (@rmdir($resolved)) {
                $removed++;
            }
            continue;
        }
        if ($entries !== ['segments']) {
            continue;
        }
        $segments = $resolved . DIRECTORY_SEPARATOR . 'segments';
        if (!is_dir($segments) || is_link($segments)) {
            continue;
        }
        $resolvedSegments = realpath($segments);
        if (!is_string($resolvedSegments)
            || dirname($resolvedSegments) !== $resolved
            || array_values(array_diff(
                scandir($resolvedSegments) ?: [],
                ['.', '..'],
            )) !== []) {
            continue;
        }
        if (@rmdir($resolvedSegments) && @rmdir($resolved)) {
            $removed++;
        }
    }
    return $removed;
}

/**
 * Count entries that cannot be reconciled to valid job checkpoints.
 *
 * @return int Number of invalid, interrupted or unsafe direct child entries.
 */
function admin_log_export_job_orphan_count(): int
{
    $root = admin_log_export_job_ensure_root();
    $entries = scandir($root) ?: [];
    if (count($entries) > 40) {
        return count($entries);
    }
    $orphans = 0;
    foreach ($entries as $child) {
        if (in_array($child, ['.', '..'], true)) {
            continue;
        }
        if (in_array($child, ['.htaccess', 'queue.lock'], true)) {
            $guard = $root . DIRECTORY_SEPARATOR . $child;
            if (is_link($guard) || !is_file($guard)) {
                $orphans++;
            }
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . $child;
        if (preg_match('/^[a-f0-9]{32}$/D', $child) !== 1
            || is_link($path)
            || !is_dir($path)) {
            $orphans++;
            continue;
        }
        try {
            admin_log_export_job_read_state($child);
        } catch (Throwable) {
            $orphans++;
        }
    }
    return $orphans;
}

/**
 * Validate and resolve one runner-generated job directory.
 *
 * @param string $jobId Lowercase hexadecimal job identifier.
 * @return string Absolute path below the canonical private export root.
 * @throws RuntimeException When the identifier or path is invalid.
 */
function admin_log_export_job_directory(string $jobId): string
{
    if (preg_match('/^[a-f0-9]{32}$/D', $jobId) !== 1) {
        throw new RuntimeException('Export job was not found.');
    }
    return admin_log_export_job_ensure_root()
        . DIRECTORY_SEPARATOR
        . $jobId;
}

/**
 * Read a bounded, valid job checkpoint.
 *
 * @param string $jobId Runner-generated export job identifier.
 * @return array<string,mixed> Valid checkpoint fields.
 * @throws RuntimeException When state is missing, oversized or malformed.
 */
function admin_log_export_job_read_state(string $jobId): array
{
    $directory = admin_log_export_job_directory($jobId);
    $path = $directory . DIRECTORY_SEPARATOR . 'state.json';
    if (is_link($directory) || is_link($path) || !is_file($path)) {
        throw new RuntimeException('Export job state is unavailable.');
    }
    clearstatcache(true, $path);
    $size = @filesize($path);
    if (!is_int($size) || $size < 2 || $size > ADMIN_LOG_EXPORT_JOB_STATE_BYTES) {
        throw new RuntimeException('Export job state is unavailable.');
    }
    $json = @file_get_contents($path);
    if (!is_string($json)) {
        throw new RuntimeException('Export job state is unavailable.');
    }
    $state = json_decode($json, true);
    if (!is_array($state) || ($state['id'] ?? '') !== $jobId) {
        throw new RuntimeException('Export job state is invalid.');
    }
    return $state;
}

/**
 * Atomically persist one bounded checkpoint inside its owned job directory.
 *
 * @param string $jobId Runner-generated export job identifier.
 * @param array<string,mixed> $state Bounded serializable job state.
 * @return void Replaces the checkpoint atomically after the full write.
 * @throws RuntimeException When encoding or persistence fails.
 */
function admin_log_export_job_write_state(string $jobId, array $state): void
{
    $directory = admin_log_export_job_directory($jobId);
    $state['updated_at'] = gmdate('Y-m-d H:i:s');
    $json = json_encode(
        $state,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );
    if (strlen($json) > ADMIN_LOG_EXPORT_JOB_STATE_BYTES) {
        throw new RuntimeException('Export job state exceeds its bound.');
    }
    $temporary = tempnam($directory, '.state-');
    if ($temporary === false) {
        throw new RuntimeException('Export job state is unavailable.');
    }
    try {
        $handle = @fopen($temporary, 'wb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Export job state is unavailable.');
        }
        try {
            $offset = 0;
            $length = strlen($json);
            while ($offset < $length) {
                $count = fwrite($handle, substr($json, $offset));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Export job state is unavailable.');
                }
                $offset += $count;
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Export job state is unavailable.');
            }
            if (function_exists('fsync') && !fsync($handle)) {
                throw new RuntimeException('Export job state is unavailable.');
            }
        } finally {
            fclose($handle);
        }
        if (!@rename(
            $temporary,
            $directory . DIRECTORY_SEPARATOR . 'state.json',
        )) {
            throw new RuntimeException('Export job state is unavailable.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/**
 * Remove one strictly owned job tree without following symbolic links.
 *
 * @param string $jobId Runner-generated child directory identifier.
 * @return void Deletes only the direct child and descendants owned by this app.
 */
function admin_log_export_job_remove_tree(string $jobId): void
{
    $directory = admin_log_export_job_directory($jobId);
    if (!is_dir($directory) || is_link($directory)) {
        return;
    }
    $entries = scandir($directory);
    if (!is_array($entries)) {
        return;
    }
    foreach (array_diff($entries, ['.', '..', 'segments']) as $name) {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (preg_match('/^(?:state\.json|worker\.lock|result\.txt(?:\.part)?|result\.json|part-[0-9]{8}\.zip|\.zip-[a-zA-Z0-9]+|\.segment-[a-zA-Z0-9]+|\.state-[a-zA-Z0-9]+)$/D', $name) !== 1
            || is_link($path) || !is_file($path)) {
            return;
        }
    }
    if (!admin_log_export_job_remove_segments($directory)) {
        return;
    }
    // Keep ownership and the lease path intact until output files are gone.
    foreach (array_diff($entries, ['.', '..', 'segments', 'state.json', 'worker.lock']) as $name) {
        if (!@unlink($directory . DIRECTORY_SEPARATOR . $name)) {
            return;
        }
    }
    foreach (['state.json', 'worker.lock'] as $name) {
        if (in_array($name, $entries, true) && !@unlink($directory . DIRECTORY_SEPARATOR . $name)) {
            return;
        }
    }
    @rmdir($directory);
}

/**
 * Remove only known TXT segment files from an owned workspace under its lease.
 *
 * @param string $directory Validated job directory.
 * @return bool Whether the working directory is absent after cleanup.
 */
function admin_log_export_job_remove_segments(string $directory): bool
{
    $segments = $directory . DIRECTORY_SEPARATOR . 'segments';
    if (is_link($segments)) {
        return false;
    }
    if (!file_exists($segments)) {
        return true;
    }
    $entries = is_dir($segments) ? scandir($segments) : false;
    if (!is_array($entries)) {
        return false;
    }
    $files = array_diff($entries, ['.', '..']);
    foreach ($files as $name) {
        $path = $segments . DIRECTORY_SEPARATOR . $name;
        if (preg_match('/^(?:segment-[0-9]{8}\.(?:txt|json)|\.segment-[a-zA-Z0-9]+)$/D', $name) !== 1
            || is_link($path) || !is_file($path)) {
            return false;
        }
    }
    foreach ($files as $name) {
        if (!@unlink($segments . DIRECTORY_SEPARATOR . $name)) {
            return false;
        }
    }
    return @rmdir($segments);
}

/**
 * Remove only interrupted atomic-write scratch files while holding a job lease.
 *
 * @param string $jobId Runner-generated job identifier.
 * @return void Preserves published segments, checkpoint, and partial final artifact.
 */
function admin_log_export_job_clean_scratch(string $jobId): void
{
    $directory = admin_log_export_job_directory($jobId);
    foreach (scandir($directory) ?: [] as $name) {
        if (preg_match('/^\.(?:state|zip|segment)-[a-zA-Z0-9]+$/D', $name) === 1) {
            @unlink($directory . DIRECTORY_SEPARATOR . $name);
        }
    }
    $segments = $directory . DIRECTORY_SEPARATOR . 'segments';
    if (!is_dir($segments) || is_link($segments)) {
        return;
    }
    foreach (scandir($segments) ?: [] as $name) {
        if (str_starts_with($name, '.segment-')) {
            @unlink($segments . DIRECTORY_SEPARATOR . $name);
        }
    }
}

/**
 * Return the expiry of a terminal export checkpoint, using the original completion time.
 * @param array<string,mixed> $state Durable export checkpoint.
 * @return ?int First instant at which retention permits removal, or null for resumable work.
 */
function admin_log_export_job_expires_at(array $state): ?int
{
    $status = (string) ($state['status'] ?? '');
    if (!in_array($status, ['completed', 'failed', 'cancelled'], true)) {
        return null;
    }
    $updatedAt = (string) ($state['completed_at'] ?? $state['updated_at'] ?? '');
    $timestamp = $updatedAt !== '' ? strtotime($updatedAt . ' UTC') : false;
    return $timestamp === false ? null : $timestamp + ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS;
}

/**
 * Remove an expired checkpoint only after obtaining the worker lease and rechecking it.
 * @param string $jobId Validated child of the export root.
 * @param int $now UTC epoch of the prune pass.
 * @param bool $unreadable Whether the observed directory had no readable checkpoint.
 * @return bool Whether the directory was removed.
 */
function admin_log_export_job_remove_expired(string $jobId, int $now, bool $unreadable = false): bool
{
    $directory = admin_log_export_job_directory($jobId);
    $lastModified = @filemtime($directory);
    $lock = admin_log_export_job_lock($jobId);
    if (!is_resource($lock)) {
        return false;
    }
    try {
        try {
            $expiresAt = admin_log_export_job_expires_at(admin_log_export_job_read_state($jobId));
        } catch (Throwable) {
            $expiresAt = $unreadable && is_int($lastModified)
                ? $lastModified + ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS
                : null;
        }
        if ($expiresAt === null || $expiresAt > $now) {
            return false;
        }
        admin_log_export_job_remove_tree($jobId);
        clearstatcache(true, $directory);
        return !is_dir($directory);
    } finally {
        fclose($lock);
    }
}

/**
 * Reclaim expired job directories and report the remaining bounded inventory.
 *
 * @return list<array<string,mixed>> Recent valid job checkpoints in newest-first order.
 */
function admin_log_export_job_prune(): array
{
    $root = admin_log_export_job_ensure_root();
    $jobs = [];
    $now = time();
    foreach (scandir($root) ?: [] as $child) {
        if (preg_match('/^[a-f0-9]{32}$/D', $child) !== 1) {
            continue;
        }
        $directory = $root . DIRECTORY_SEPARATOR . $child;
        if (!is_dir($directory) || is_link($directory)) {
            continue;
        }
        try {
            $state = admin_log_export_job_read_state($child);
        } catch (Throwable) {
            $updated = @filemtime($directory);
            if (is_int($updated)
                && $now - $updated >= ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS) {
                admin_log_export_job_remove_expired($child, $now, true);
            }
            continue;
        }
        $updatedAt = strtotime((string) ($state['updated_at'] ?? '') . ' UTC');
        if (in_array(($state['status'] ?? ''), [
            'queued', 'building', 'verifying', 'assembling', 'hashing', 'publishing', 'retrying',
        ], true) && $updatedAt !== false && $now - $updatedAt >= ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS) {
            $lock = admin_log_export_job_lock($child);
            if (is_resource($lock)) {
                try {
                    $current = admin_log_export_job_read_state($child);
                    if ($current === $state) {
                        admin_log_export_job_fail($child, $current, 'inactive_timeout');
                        $state = admin_log_export_job_read_state($child);
                    }
                } catch (Throwable) {
                    // A concurrent storage failure remains visible on the next inventory pass.
                } finally {
                    fclose($lock);
                }
            }
        }
        $expiresAt = admin_log_export_job_expires_at($state);
        if ($expiresAt !== null && $expiresAt <= $now
            && admin_log_export_job_remove_expired($child, $now)) {
            continue;
        }
        if (($state['status'] ?? '') === 'completed' && is_dir($directory . DIRECTORY_SEPARATOR . 'segments')) {
            $lock = admin_log_export_job_lock($child);
            if (is_resource($lock)) {
                try {
                    admin_log_export_job_remove_segments($directory);
                } finally {
                    fclose($lock);
                }
            }
        }
        $jobs[] = $state;
    }
    usort(
        $jobs,
        static fn(array $left, array $right): int =>
            strcmp(
                (string) ($right['created_at'] ?? ''),
                (string) ($left['created_at'] ?? ''),
            ),
    );
    return $jobs;
}

/**
 * Create a resumable complete TXT export for one Admin-selected filter set.
 *
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Validated semantic filters from the authenticated controller.
 * @param int $actorId Authenticated administrator who owns the job and result.
 * @param list<array{entry:array<string,int|string|null>,group:bool}>|null $selection Optional server-validated individual row and complete group selection; null means all matching filters.
 * @param string $format Supported artifact format: txt or zip.
 * @param bool $replaceOldest Explicit permission to replace this owner's oldest completed result at capacity.
 * @param ?string $scope Owner-facing scope when supplied by the authorized selector.
 * @return array<string,mixed> Safe status summary without storage paths or raw filters.
 * @throws RuntimeException When selection, storage, snapshot or capacity is unavailable.
 */
function admin_log_export_job_create(
    array $filters,
    int $actorId,
    ?array $selection = null,
    string $format = 'txt',
    bool $replaceOldest = false,
    ?string $scope = null,
): array
{
    $queueLock = admin_log_export_job_queue_lock();
    if (!is_resource($queueLock)) {
        throw new RuntimeException('Another export job is being created.');
    }
    try {
        return admin_log_export_job_create_locked(
            $filters,
            $actorId,
            $selection,
            $format,
            $replaceOldest,
            $scope,
        );
    } finally {
        @flock($queueLock, LOCK_UN);
        fclose($queueLock);
    }
}

/**
 * Normalize the semantic filters shared by clipboard and complete TXT exports.
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Requested export filters.
 * @return array{category:string,severities:list<string>,q:string} Canonical filter scope.
 * @throws RuntimeException When the search text exceeds the existing export bound.
 */
function admin_log_export_normalize_filters(array $filters): array
{
    if (!empty($filters['invalid_time_range'])) {
        throw new RuntimeException('Invalid export time range.');
    }
    $query = is_string($filters['q'] ?? null) ? trim($filters['q']) : '';
    if (strlen($query) > 200) {
        throw new RuntimeException('The export filter is too long.');
    }
    $validSeverities = array_keys(admin_log_severity_options());
    $severities = array_values(array_intersect(
        $validSeverities,
        is_array($filters['severities'] ?? null)
            ? $filters['severities']
            : [],
    ));
    return [
        'category' => is_string($filters['category'] ?? null)
            ? $filters['category']
            : '',
        'severities' => $severities,
        'q' => $query,
    ] + array_intersect_key($filters, array_flip(['created_from', 'created_before', 'created_intervals']));
}

/**
 * Reduce validated log selections to the same exact SQL coordinates for copy and TXT.
 * @param list<array{entry:array<string,int|string|null>,group:bool}>|null $selection Validated row and group selection, or null for all matches.
 * @return array{row_ids:list<int>,groups:list<array<string,string>>}|null Raw identities and stable group dimensions.
 * @throws RuntimeException When a non-null selection is incomplete.
 */
function admin_log_export_selection_coordinates(?array $selection): ?array
{
    if ($selection === null) {
        return null;
    }
    if ($selection === [] || count($selection) > 500) {
        throw new RuntimeException('The export selection is invalid.');
    }
    $rowIds = [];
    $groups = [];
    foreach ($selection as $item) {
        $entry = $item['entry'] ?? null;
        if (!is_array($entry)) {
            throw new RuntimeException('The export selection is invalid.');
        }
        if (!empty($item['group'])) {
            $dimensions = [];
            foreach (admin_log_group_columns() as $column) {
                $dimensions[$column] = isset($entry[$column])
                    ? (string) $entry[$column]
                    : '';
            }
            $dimensions['group_hash'] =
                admin_log_group_hash_for_entry($dimensions);
            $groups[] = $dimensions;
        } else {
            $id = max(0, (int) ($entry['id'] ?? 0));
            if ($id <= 0) {
                throw new RuntimeException('The export selection is invalid.');
            }
            $rowIds[] = $id;
        }
    }
    return [
        'row_ids' => array_values(array_unique($rowIds)),
        'groups' => $groups,
    ];
}

/**
 * Validate and persist a new export job while holding the creation lease.
 *
 * @param array{category?:string,severities?:list<string>,q?:string} $filters Validated semantic filters from the authenticated controller.
 * @param int $actorId Authenticated administrator who owns the job and result.
 * @param list<array{entry:array<string,int|string|null>,group:bool}>|null $selection Optional server-validated individual row and complete group selection; null means all matching filters.
 * @param string $format Supported artifact format: txt or zip.
 * @param bool $replaceOldest Explicit permission to replace this owner's oldest completed result at capacity.
 * @param ?string $scope Owner-facing scope when supplied by the authorized selector.
 * @return array<string,mixed> Safe status summary without storage paths or raw filters.
 * @throws RuntimeException When selection, storage, snapshot or capacity is unavailable.
 */
function admin_log_export_job_create_locked(
    array $filters,
    int $actorId,
    ?array $selection,
    string $format,
    bool $replaceOldest,
    ?string $scope,
): array
{
    if (!in_array($format, ['txt', 'zip'], true)
        || ($format === 'zip' && !class_exists(\ZipArchive::class))) {
        throw new RuntimeException('Export format is unavailable.');
    }
    if ($actorId <= 0) {
        throw new RuntimeException('An administrator is required.');
    }
    admin_log_export_job_recover_empty_allocations();
    $normalizedFilters = admin_log_export_normalize_filters($filters);
    $validSeverities = array_keys(admin_log_severity_options());
    $normalizedSelection = admin_log_export_selection_coordinates($selection);
    $jobs = admin_log_export_job_prune();
    if (admin_log_export_job_orphan_count() > 0) {
        throw new RuntimeException('Export job storage requires recovery.');
    }
    foreach ($jobs as $job) {
        if (in_array(
            (string) ($job['status'] ?? ''),
            ['queued', 'building', 'verifying', 'assembling', 'hashing', 'publishing', 'retrying'],
            true,
        )) {
            if ((int) ($job['owner_id'] ?? 0) === $actorId
                && ($job['format'] ?? 'txt') === $format
                && ($job['filters'] ?? null) === $normalizedFilters
                && ($job['selection'] ?? null) === $normalizedSelection) {
                return admin_log_export_job_public_status($job);
            }
            throw new RuntimeException('Another complete log export is active.');
        }
    }
    $existingStorageBytes = admin_log_export_job_storage_usage();
    $capacity = count($jobs) >= ADMIN_LOG_EXPORT_JOB_MAX_RETAINED_JOBS
        ? 'Export job count limit reached.'
        : ($existingStorageBytes >= ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES
            ? 'Export job byte limit reached.' : '');
    if ($capacity !== '' && !$replaceOldest) {
        throw new RuntimeException($capacity);
    }

    $snapshot = admin_log_export_job_model_snapshot(
        $normalizedFilters,
        array_keys(admin_log_category_options()),
        $validSeverities,
        $normalizedSelection,
    );
    if ((int) ($snapshot['max_row_bytes'] ?? 0)
        > ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES) {
        throw new RuntimeException('An export row exceeds the complete job limit.');
    }
    if ($capacity !== '') {
        $oldest = null;
        foreach (array_reverse($jobs) as $job) {
            if (($job['status'] ?? '') === 'completed' && (int) ($job['owner_id'] ?? 0) === $actorId) {
                $oldest = (string) $job['id'];
                break;
            }
        }
        if ($oldest === null) {
            throw new RuntimeException($capacity);
        }
        $oldestLock = admin_log_export_job_lock($oldest);
        if (!is_resource($oldestLock)) {
            throw new RuntimeException('An export result is in use.');
        }
        try {
            $result = admin_log_export_job_read_state($oldest);
            if (($result['status'] ?? '') !== 'completed' || (int) ($result['owner_id'] ?? 0) !== $actorId) {
                throw new RuntimeException($capacity);
            }
            $oldestDirectory = admin_log_export_job_directory($oldest);
            admin_log_export_job_remove_tree($oldest);
            clearstatcache(true, $oldestDirectory);
            if (is_dir($oldestDirectory)) {
                throw new RuntimeException('Export job storage requires recovery.');
            }
        } finally {
            fclose($oldestLock);
        }
        $existingStorageBytes = admin_log_export_job_storage_usage();
        if ($existingStorageBytes >= ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES) {
            throw new RuntimeException('Export job byte limit reached.');
        }
    }
    $jobId = bin2hex(random_bytes(16));
    $directory = admin_log_export_job_directory($jobId);
    if (!@mkdir($directory, 0700) || is_link($directory)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    if (!@mkdir($directory . DIRECTORY_SEPARATOR . 'segments', 0700)) {
        admin_log_export_job_remove_tree($jobId);
        throw new RuntimeException('Export job storage is unavailable.');
    }
    $now = gmdate('Y-m-d H:i:s');
    $state = [
        'version' => 1,
        'format' => $format,
        'scope' => $scope ?? ($format === 'zip' ? 'all' : ($selection === null ? 'filtered' : 'selected')),
        'id' => $jobId,
        'owner_id' => $actorId,
        'status' => 'queued',
        'created_at' => $now,
        'updated_at' => $now,
        'started_at' => $now,
        'next_run_at' => time(),
        'filters' => $normalizedFilters,
        'selection' => $normalizedSelection,
        'other_storage_bytes' => $existingStorageBytes,
        'snapshot' => $snapshot,
        'cursor_id' => 0,
        'written_rows' => 0,
        'output_bytes' => 0,
        'manifest_bytes' => 0,
        'segments' => [],
        'verification_cursor_id' => 0,
        'verification_segment' => 0,
        'verified_rows' => 0,
        'assembled_segment' => 0,
        'assembled_bytes' => 0,
        'hash_offset' => 0,
        'hash_chain' => str_repeat('0', 64),
    ];
    // The marker is durable before state admission: after a crash, the worker
    // either advances the state or clears a stale marker without losing work.
    admin_log_export_job_marker_write($jobId, time(), admitting: true);
    admin_log_export_job_write_state($jobId, $state);
    return admin_log_export_job_public_status($state);
}

/**
 * Remove implementation-only fields before presenting job state in Admin.
 *
 * @param array<string,mixed> $state Full private job checkpoint.
 * @return array<string,mixed> Bounded public status fields for its owner.
 */
function admin_log_export_job_public_status(array $state): array
{
    $status = (string) ($state['status'] ?? '');
    $phase = $status === 'retrying' ? (string) ($state['resume_status'] ?? 'queued') : $status;
    $expectedRows = max(0, (int) ($state['snapshot']['row_count'] ?? 0));
    $writtenRows = max(0, (int) ($state['written_rows'] ?? 0));
    $verifiedRows = max(0, (int) ($state['verified_rows'] ?? 0));
    $outputBytes = max(0, (int) ($state['output_bytes'] ?? 0));
    // Reserve progress for both dataset passes and verified publication.
    $progress = match ($phase) {
        'building' => 70 * $writtenRows / max(1, $expectedRows),
        'verifying' => 70 + 10 * (max(0, (int) ($state['verification_round'] ?? 1) - 1)
            + $verifiedRows / max(1, $expectedRows)),
        'assembling' => 90 + 5 * (int) ($state['assembled_bytes'] ?? 0) / max(1, $outputBytes),
        'hashing' => 95 + 4 * (int) ($state['hash_offset'] ?? 0) / max(1, $outputBytes),
        'publishing' => 99,
        default => 0,
    };
    return [
        'id' => (string) ($state['id'] ?? ''),
        'status' => $status,
        'phase' => $phase,
        'progress_percent' => $status === 'completed' ? 100 : max(0, min(99, (int) floor($progress))),
        'created_at' => (string) ($state['created_at'] ?? ''),
        'updated_at' => (string) ($state['updated_at'] ?? ''),
        'expected_rows' => $expectedRows,
        'scope' => (string) ($state['scope'] ?? (is_array($state['selection'] ?? null) ? 'selected' : 'filtered')),
        'selected_items' => is_array($state['selection'] ?? null)
            ? count((array) ($state['selection']['row_ids'] ?? []))
                + count((array) ($state['selection']['groups'] ?? []))
            : 0,
        'format' => ($state['format'] ?? 'txt') === 'zip' ? 'zip' : 'txt',
        'parts' => ($state['format'] ?? 'txt') === 'zip' && ($state['status'] ?? '') === 'completed'
            ? count((array) ($state['segments'] ?? [])) : 0,
        'output_bytes' => $outputBytes,
        'next_batch_rows' => (int) ($state['next_batch_rows'] ?? ADMIN_LOG_EXPORT_JOB_INITIAL_ROWS),
        'rows_per_second' => (float) ($state['rows_per_second'] ?? 0),
        'last_batch_seconds' => (float) ($state['last_batch_seconds'] ?? 0),
        'completed_at' => $state['completed_at'] ?? null,
        'expires_at' => admin_log_export_job_expires_at($state),
        'retry_after' => ($state['status'] ?? '') === 'retrying'
            ? max(0, (int) ($state['next_run_at'] ?? 0) - time())
            : 0,
        'written_rows' => $writtenRows,
        'verified_rows' => $verifiedRows,
        'error_code' => (string) ($state['error_code'] ?? ''),
        'download_ready' => ($state['status'] ?? '') === 'completed',
    ];
}

/**
 * List recent export jobs that belong to one authenticated administrator.
 *
 * @param int $actorId Authenticated administrator identity.
 * @return list<array<string,mixed>> Public owner-scoped job status records.
 */
function admin_log_export_job_list(int $actorId): array
{
    $result = [];
    $states = admin_log_export_job_prune();
    foreach ($states as $state) {
        if ((int) ($state['owner_id'] ?? 0) === $actorId) {
            $result[] = admin_log_export_job_public_status($state);
        }
    }
    foreach ($states as $state) {
        if (in_array(
            (string) ($state['status'] ?? ''),
            ['queued', 'building', 'verifying', 'assembling', 'hashing', 'publishing', 'retrying'],
            true,
        )) {
            try {
                admin_log_export_job_marker_write(
                    (string) $state['id'],
                    (int) ($state['next_run_at'] ?? time()),
                );
            } catch (Throwable) {
                // Storage may have changed since inventory; the list remains owner-scoped.
            }
            break;
        }
    }
    return $result;
}

/**
 * Report installation-wide capacity without exposing another owner's details.
 *
 * @return ?array{active:int,retained:int,max_retained:int,bytes:int,max_bytes:int} Aggregate export storage.
 */
function admin_log_export_job_storage_status(): ?array
{
    try {
        $retained = 0;
        $active = 0;
        foreach (admin_log_export_job_prune() as $state) {
            if (admin_log_export_job_expires_at($state) === null) {
                $active++;
            } else {
                $retained++;
            }
        }
        return [
            'active' => $active,
            'retained' => $retained,
            'max_retained' => ADMIN_LOG_EXPORT_JOB_MAX_RETAINED_JOBS,
            'bytes' => admin_log_export_job_storage_usage(false),
            'max_bytes' => ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES,
        ];
    } catch (Throwable) {
        return null;
    }
}

/**
 * Cancel active work or delete a terminal result owned by this administrator.
 *
 * @param string $jobId Requested export identifier.
 * @param int $actorId Authenticated administrator.
 * @param string $action Either cancel or delete.
 * @return string Stable outcome code for the controller.
 */
function admin_log_export_job_mutate(string $jobId, int $actorId, string $action): string
{
    if (admin_log_export_job_status($jobId, $actorId) === null) {
        return 'job_unavailable';
    }
    try {
        $queue = admin_log_export_job_queue_lock();
    } catch (Throwable) {
        return 'recovery';
    }
    if (!is_resource($queue)) {
        return 'busy';
    }
    try {
        $lock = admin_log_export_job_lock($jobId);
        if (!is_resource($lock)) {
            return 'busy';
        }
        try {
            $state = admin_log_export_job_read_state($jobId);
            if ((int) ($state['owner_id'] ?? 0) !== $actorId) {
                return 'job_unavailable';
            }
            $terminal = admin_log_export_job_expires_at($state) !== null;
            if ($action === 'cancel' && !$terminal) {
                $state['status'] = 'cancelled';
                $state['completed_at'] = gmdate('Y-m-d H:i:s');
                $state['next_run_at'] = 0;
                $state['error_code'] = '';
                admin_log_export_job_write_state($jobId, $state);
                admin_log_export_job_marker_clear($jobId);
                admin_log_export_job_remove_segments(admin_log_export_job_directory($jobId));
                return 'ok';
            }
            if ($action === 'delete' && $terminal) {
                $directory = admin_log_export_job_directory($jobId);
                admin_log_export_job_remove_tree($jobId);
                clearstatcache(true, $directory);
                return is_dir($directory) ? 'recovery' : 'ok';
            }
            return 'invalid_state';
        } finally {
            fclose($lock);
        }
    } catch (Throwable) {
        return 'unavailable';
    } finally {
        fclose($queue);
    }
}

/**
 * Clear the caller's completed and failed exports under the ordinary per-job guards.
 *
 * @param int $actorId Authenticated administrator.
 * @return string Stable outcome code, including busy for a result still being streamed.
 */
function admin_log_export_job_clear_results(int $actorId): string
{
    $outcome = 'ok';
    foreach (admin_log_export_job_list($actorId) as $job) {
        if (in_array($job['status'], ['completed', 'failed'], true)) {
            $code = admin_log_export_job_mutate((string) $job['id'], $actorId, 'delete');
            if ($code !== 'ok' && $code !== 'job_unavailable') {
                $outcome = $code;
            }
        }
    }
    return $outcome;
}

/**
 * Read one job status only when the authenticated administrator owns it.
 *
 * @param string $jobId Job identifier from the route.
 * @param int $actorId Authenticated administrator identity.
 * @return ?array<string,mixed> Safe status record, or null for unknown/foreign jobs.
 */
function admin_log_export_job_status(string $jobId, int $actorId): ?array
{
    if ($actorId <= 0) {
        return null;
    }
    try {
        $state = admin_log_export_job_read_state($jobId);
    } catch (Throwable) {
        return null;
    }
    return (int) ($state['owner_id'] ?? 0) === $actorId
        ? admin_log_export_job_public_status($state)
        : null;
}

/**
 * Verify the published file against its checkpointed chained SHA-256 digest.
 *
 * @param string $path Private completed artifact path.
 * @param int $expectedBytes Checkpointed artifact byte count.
 * @param string $expectedDigest Published chain digest.
 * @return bool True only when the complete file matches its verified digest.
 */
function admin_log_export_job_artifact_valid(
    string $path,
    int $expectedBytes,
    string $expectedDigest,
): bool {
    $actualBytes = @filesize($path);
    if ($expectedBytes < 0
        || $expectedBytes > ADMIN_LOG_EXPORT_JOB_MAX_ARTIFACT_BYTES
        || !is_int($actualBytes)
        || $actualBytes !== $expectedBytes) {
        return false;
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        return false;
    }
    $chain = str_repeat('0', 64);
    $read = 0;
    try {
        while ($read < $expectedBytes) {
            $length = min(1048576, $expectedBytes - $read);
            $chunk = fread($handle, $length);
            if (!is_string($chunk) || strlen($chunk) !== $length) {
                return false;
            }
            $previous = hex2bin($chain);
            $chain = hash(
                'sha256',
                (is_string($previous) ? $previous : str_repeat("\0", 32))
                    . $chunk,
            );
            $read += strlen($chunk);
        }
    } finally {
        fclose($handle);
    }
    return hash_equals($expectedDigest, $chain);
}

/**
 * Return the private download descriptor only to the job's authenticated owner.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param int $actorId Authenticated administrator identity.
 * @param int $part ZIP part number, or zero for TXT and ZIP manifests.
 * @return ?array{path:string,filename:string,size:int,digest:string,content_type?:string} Verified complete artifact metadata, or null when unavailable/unauthorized.
 */
function admin_log_export_job_download_descriptor(
    string $jobId,
    int $actorId,
    int $part = 0,
): ?array {
    if ($actorId <= 0) {
        return null;
    }
    try {
        $state = admin_log_export_job_read_state($jobId);
        if ((int) ($state['owner_id'] ?? 0) !== $actorId
            || ($state['status'] ?? '') !== 'completed') {
            return null;
        }
        $directory = admin_log_export_job_directory($jobId);
        if (($state['format'] ?? 'txt') === 'zip') {
            $entry = $state['segments'][$part - 1] ?? null;
            if ($part !== 0 && !is_array($entry)) {
                return null;
            }
            $name = $part === 0 ? 'result.json' : sprintf('part-%08d.zip', $part);
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            $size = (int) ($part === 0 ? ($state['zip_index_bytes'] ?? -1) : ($entry['bytes'] ?? -1));
            $digest = (string) ($part === 0 ? ($state['artifact_digest'] ?? '') : ($entry['text_sha256'] ?? ''));
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path) || filesize($path) !== $size
                || !hash_equals($digest, (string) hash_file('sha256', $path))) {
                return null;
            }
            return [
                'path' => $path,
                'filename' => $part === 0 ? 'php-gallery-export-manifest.json' : $name,
                'size' => $size,
                'digest' => $digest,
                'content_type' => $part === 0 ? 'application/json' : 'application/zip',
            ];
        }
        if ($part !== 0) {
            return null;
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'result.txt';
        $realDirectory = realpath($directory);
        $realPath = realpath($path);
        $size = max(0, (int) ($state['output_bytes'] ?? 0));
        if (!is_string($realDirectory)
            || !is_string($realPath)
            || dirname($realPath) !== $realDirectory
            || is_link($path)
            || !admin_log_export_job_artifact_valid(
                $realPath,
                $size,
                (string) ($state['artifact_digest'] ?? ''),
            )) {
            $state['status'] = 'failed';
            $state['error_code'] = 'integrity_failed';
            $state['next_run_at'] = 0;
            admin_log_export_job_write_state($jobId, $state);
            return null;
        }
        return [
            'path' => $realPath,
            'filename' => 'php-gallery-logs-' . $jobId . '.txt',
            'size' => $size,
            'digest' => (string) $state['artifact_digest'],
        ];
    } catch (Throwable) {
        return null;
    }
}

/**
 * Prepare a deterministic ZIP of the verified manifest and already compressed parts.
 *
 * The controller retains the existing job lease during verification and output.
 * Two sequential passes avoid scratch files and allow integrity checking before
 * sending any response bytes. The existing job limits fit all ZIP32 fields.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param int $actorId Authenticated administrator identity.
 * @return array{size:int,files:list<array{path:string,header:string}>,directory:string} Verified streaming descriptor.
 * @throws RuntimeException When the bundle is unavailable or cannot be verified in budget.
 */
function admin_log_export_job_bundle_descriptor(string $jobId, int $actorId): array
{
    $state = admin_log_export_job_read_state($jobId);
    if ($actorId <= 0
        || (int) ($state['owner_id'] ?? 0) !== $actorId
        || ($state['status'] ?? '') !== 'completed'
        || ($state['format'] ?? '') !== 'zip'
        || !is_array($state['segments'] ?? null)
        || count($state['segments']) > ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS
        || admin_log_export_job_expires_at($state) <= time()) {
        throw new RuntimeException('Complete ZIP export is unavailable.');
    }

    $pathPrefix = admin_log_export_job_directory($jobId) . DIRECTORY_SEPARATOR;
    $entries = [[
        'name' => 'php-gallery-export-manifest.json',
        'path' => $pathPrefix . 'result.json',
        'size' => (int) ($state['zip_index_bytes'] ?? -1),
        'digest' => (string) ($state['artifact_digest'] ?? ''),
    ]];
    foreach (array_values($state['segments']) as $index => $segment) {
        $name = sprintf('part-%08d.zip', $index + 1);
        $entries[] = [
            'name' => $name,
            'path' => $pathPrefix . $name,
            'size' => (int) ($segment['bytes'] ?? -1),
            'digest' => (string) ($segment['text_sha256'] ?? ''),
        ];
    }
    if (array_sum(array_column($entries, 'size')) > ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES) {
        throw new RuntimeException('Complete ZIP export exceeds its byte budget.');
    }

    $deadline = microtime(true) + ADMIN_LOG_EXPORT_JOB_BUNDLE_VERIFY_SECONDS;
    $offset = 0;
    $files = [];
    $directory = '';
    foreach ($entries as $entry) {
        $name = $entry['name'];
        $size = $entry['size'];
        $crc = admin_log_export_job_bundle_crc($entry['path'], $size, $entry['digest'], $deadline);
        // ZIP32 framing uses STORE, with fixed DOS date 1980-01-01 and no extra data.
        $header = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0)
            . $name;
        $directory .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset,
        ) . $name;
        $files[] = ['path' => $entry['path'], 'header' => $header];
        $offset += strlen($header) + $size;
    }
    // Close the single-disk archive with a ZIP32 end-of-central-directory record.
    $count = count($files);
    $directory .= pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($directory), $offset, 0);
    return ['size' => $offset + strlen($directory), 'files' => $files, 'directory' => $directory];
}

/**
 * Verify a retained artifact and compute its stored ZIP checksum in the same pass.
 *
 * @param string $path Deterministic path inside the leased job directory.
 * @param int $size Expected byte length recorded at publication.
 * @param string $digest Expected SHA-256 from the job checkpoint.
 * @param float $deadline Absolute preflight deadline in wall seconds.
 * @return int Unsigned ZIP CRC-32 bit pattern.
 * @throws RuntimeException If the artifact is invalid or verification exceeds its budget.
 */
function admin_log_export_job_bundle_crc(string $path, int $size, string $digest, float $deadline): int
{
    clearstatcache(true, $path);
    if ($size < 0 || is_link($path) || !is_file($path) || filesize($path) !== $size) {
        throw new RuntimeException('Complete ZIP export contains an unavailable artifact.');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Complete ZIP export contains an unreadable artifact.');
    }
    $sha = hash_init('sha256');
    $crc = hash_init('crc32b');
    try {
        $remaining = $size;
        while ($remaining > 0) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Complete ZIP verification exceeded its time budget.');
            }
            // Read at most one standard 64 KiB stream buffer at a time.
            $chunk = fread($handle, min(65536, $remaining));
            if (!is_string($chunk) || $chunk === '') {
                throw new RuntimeException('Complete ZIP export contains an incomplete artifact.');
            }
            $remaining -= strlen($chunk);
            hash_update($sha, $chunk);
            hash_update($crc, $chunk);
        }
    } finally {
        fclose($handle);
    }
    if (!hash_equals($digest, hash_final($sha))) {
        throw new RuntimeException('Complete ZIP export artifact verification failed.');
    }
    return unpack('Ncrc', hash_final($crc, true))['crc'];
}

/**
 * Hash one complete row in its canonical Admin TXT-export representation.
 *
 * @param array<string,int|string|null> $row Raw Admin log row joined with username.
 * @return string Stable SHA-256 fingerprint for dataset revalidation.
 * @throws RuntimeException When the row cannot be encoded deterministically.
 */
function admin_log_export_job_row_fingerprint(array $row): string
{
    $normalized = admin_log_export_normalize_entry($row);
    $json = json_encode(
        $normalized,
        JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR,
    );
    return hash('sha256', $json);
}

/**
 * Atomically write one immutable segment or manifest inside an owned directory.
 *
 * @param string $directory Owned job or segment directory.
 * @param string $fileName Fixed internal filename with no path separators.
 * @param string $content Complete segment bytes.
 * @return void Publishes only after a complete flush and atomic rename.
 * @throws RuntimeException When the write or publication fails.
 */
function admin_log_export_job_write_atomic(
    string $directory,
    string $fileName,
    string $content,
): void {
    if (str_contains($fileName, '/') || str_contains($fileName, '\\')) {
        throw new RuntimeException('Invalid export segment name.');
    }
    $temporary = tempnam($directory, '.segment-');
    if ($temporary === false) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    try {
        $handle = @fopen($temporary, 'wb');
        if (!is_resource($handle)) {
            throw new RuntimeException('Export job storage is unavailable.');
        }
        try {
            $offset = 0;
            $length = strlen($content);
            while ($offset < $length) {
                $count = fwrite($handle, substr($content, $offset));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Export job storage is unavailable.');
                }
                $offset += $count;
            }
            if (!fflush($handle)) {
                throw new RuntimeException('Export job storage is unavailable.');
            }
            if (function_exists('fsync') && !fsync($handle)) {
                throw new RuntimeException('Export job storage is unavailable.');
            }
        } finally {
            fclose($handle);
        }
        if (!@rename($temporary, $directory . DIRECTORY_SEPARATOR . $fileName)) {
            throw new RuntimeException('Export job storage is unavailable.');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/**
 * Acquire a nonblocking, per-job worker lease.
 *
 * @param string $jobId Runner-generated job identifier.
 * @return resource|false Open exclusive lease handle or false when busy/unavailable.
 */
function admin_log_export_job_lock(string $jobId): mixed
{
    $directory = admin_log_export_job_directory($jobId);
    $path = $directory . DIRECTORY_SEPARATOR . 'worker.lock';
    if (is_link($directory) || is_link($path) || (file_exists($path) && !is_file($path))) {
        return false;
    }
    foreach (['segments', 'state.json', 'result.txt.part', 'result.txt', 'result.json'] as $name) {
        if (is_link($directory . DIRECTORY_SEPARATOR . $name)) {
            return false;
        }
    }
    $handle = @fopen($path, 'c');
    if (!is_resource($handle) || !@flock($handle, LOCK_EX | LOCK_NB)) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        return false;
    }
    return $handle;
}

/**
 * Return the scheduler observation for the one active export job, if any.
 *
 * @return array{enabled:bool,next_at:?int,state:string} Safe bounded owner state.
 */
function admin_log_export_jobs_scheduler_status(): array
{
    $path = admin_log_export_job_marker_path();
    $size = @filesize($path);
    if (!is_int($size) || $size < 2 || $size > 512) {
        return ['enabled' => false, 'next_at' => null, 'state' => 'idle'];
    }
    $marker = json_decode((string) @file_get_contents($path), true);
    if (!is_array($marker)
        || preg_match('/^[a-f0-9]{32}$/D', (string) ($marker['job_id'] ?? ''))
            !== 1) {
        return ['enabled' => false, 'next_at' => null, 'state' => 'idle'];
    }
    return [
        'enabled' => true,
        'next_at' => max(0, (int) ($marker['next_run_at'] ?? time())),
        'state' => 'running',
    ];
}

/**
 * Return the first active job through the shared request-scheduler seam.
 *
 * @param float|null $deadline Optional monotonic processing deadline.
 * @return array{ok:bool,busy?:bool,done?:bool,has_more?:bool,job_id?:string,rows_written?:int,reason?:string} Bounded owner progress receipt.
 */
function admin_log_export_jobs_maintenance_run(
    ?float $deadline = null,
): array {
    $states = admin_log_export_job_prune();
    $now = time();
    $nextCleanup = $now + ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS;
    foreach ($states as $state) {
        $expiresAt = admin_log_export_job_expires_at($state);
        if ($expiresAt !== null && $expiresAt > $now) {
            $nextCleanup = min($nextCleanup, $expiresAt);
        }
    }
    admin_log_export_job_write_schedule(
        dirname(admin_log_export_job_marker_path()) . DIRECTORY_SEPARATOR . 'admin-log-export-cleanup.json',
        ['next_run_at' => $nextCleanup],
    );
    foreach ($states as $state) {
        if (!in_array(
            (string) ($state['status'] ?? ''),
            ['queued', 'building', 'verifying', 'assembling', 'hashing', 'publishing', 'retrying'],
            true,
        )) {
            continue;
        }
        return admin_log_export_job_process_one(
            (string) $state['id'],
            $deadline,
        );
    }
    $queue = admin_log_export_job_queue_lock();
    if (is_resource($queue)) {
        try {
            $markerPath = admin_log_export_job_marker_path();
            $markerData = !is_link($markerPath) && is_file($markerPath)
                ? json_decode((string) @file_get_contents($markerPath, false, null, 0, 512), true)
                : null;
            $markerId = is_array($markerData) ? (string) ($markerData['job_id'] ?? '') : '';
            if (preg_match('/^[a-f0-9]{32}$/D', $markerId) === 1) {
                try {
                    $state = admin_log_export_job_read_state($markerId);
                } catch (Throwable) {
                    $state = [];
                }
                if ($state === [] || admin_log_export_job_expires_at($state) !== null) {
                    admin_log_export_job_marker_clear($markerId);
                }
            }
        } finally {
            fclose($queue);
        }
    }
    return ['ok' => true, 'done' => true, 'has_more' => false];
}
