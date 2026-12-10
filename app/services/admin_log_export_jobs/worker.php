<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/services/admin_log_export_jobs/worker.php
 * Module Type: Service Part
 * Purpose: Advance bounded resumable export phases and verify output.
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
 * Process one bounded, recoverable slice of a specific export job.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param float|null $deadline Optional monotonic deadline from the scheduler.
 * @return array{ok:bool,busy?:bool,done?:bool,has_more?:bool,job_id:string,rows_written:int,reason?:string} Progress receipt with no raw exception detail.
 */
function admin_log_export_job_process_one(
    string $jobId,
    ?float $deadline = null,
): array {
    $lock = admin_log_export_job_lock($jobId);
    if (!is_resource($lock)) {
        return ['ok' => true, 'busy' => true, 'job_id' => $jobId, 'rows_written' => 0];
    }
    try {
        admin_log_export_job_clean_scratch($jobId);
        $effectiveDeadline = min(
            $deadline ?? (microtime(true) + ADMIN_LOG_EXPORT_JOB_SLICE_SECONDS),
            microtime(true) + ADMIN_LOG_EXPORT_JOB_SLICE_SECONDS,
        );
        $result = ['ok' => true];
        $latest = [];
        for (
            $phase = 0;
            $phase < ADMIN_LOG_EXPORT_JOB_MAX_PHASES_PER_SLICE
                && microtime(true) < $effectiveDeadline;
            $phase++
        ) {
            $state = admin_log_export_job_read_state($jobId);
            $status = (string) ($state['status'] ?? '');
            if (in_array($status, ['completed', 'failed', 'cancelled'], true)) {
                $latest = $state;
                break;
            }
            if ($status === 'retrying') {
                if ((int) ($state['next_run_at'] ?? 0) > time()) {
                    $latest = $state;
                    $result = ['ok' => true, 'waiting' => true];
                    break;
                }
                $status = (string) ($state['resume_status'] ?? 'building');
                $state['status'] = $status;
                unset($state['resume_status']);
                admin_log_export_job_write_state($jobId, $state);
            }
            $result = match ($status) {
                'queued', 'building' => admin_log_export_job_build_slice(
                    $jobId,
                    $state,
                    $effectiveDeadline,
                ),
                'verifying' => admin_log_export_job_verify_slice(
                    $jobId,
                    $state,
                    $effectiveDeadline,
                ),
                'assembling' => admin_log_export_job_assemble_slice(
                    $jobId,
                    $state,
                    $effectiveDeadline,
                ),
                'hashing' => admin_log_export_job_hash_slice(
                    $jobId,
                    $state,
                    $effectiveDeadline,
                ),
                'publishing' => admin_log_export_job_publish($jobId, $state),
                default => admin_log_export_job_fail(
                    $jobId,
                    $state,
                    'invalid_state',
                ),
            };
            $latest = admin_log_export_job_read_state($jobId);
            if (in_array(
                (string) ($latest['status'] ?? ''),
                ['completed', 'failed', 'cancelled'],
                true,
            )) {
                break;
            }
            if (($result['ok'] ?? true) === false
                || microtime(true) >= $effectiveDeadline) {
                break;
            }
        }
        if ($latest === []) {
            $latest = admin_log_export_job_read_state($jobId);
        }
        $done = in_array(
            (string) ($latest['status'] ?? ''),
            ['completed', 'failed', 'cancelled'],
            true,
        );
        return [
            'ok' => ($latest['status'] ?? '') !== 'failed',
            'done' => $done,
            'has_more' => !$done,
            'job_id' => $jobId,
            'rows_written' => max(0, (int) ($latest['written_rows'] ?? 0)),
            'reason' => (string) ($latest['error_code'] ?? ''),
        ] + $result;
    } catch (Throwable $exception) {
        try {
            $state = admin_log_export_job_read_state($jobId);
            $code = $exception->getMessage() === 'Export job storage is unavailable.'
                ? 'storage_unavailable'
                : 'worker_error';
            admin_log_export_job_retry($jobId, $state, $code);
        } catch (Throwable) {
            // A damaged checkpoint remains unavailable; the next owner visit
            // never treats it as a completed artifact.
        }
        return [
            'ok' => false,
            'done' => false,
            'has_more' => true,
            'job_id' => $jobId,
            'rows_written' => 0,
            'reason' => 'worker_error',
        ];
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Persist a resumable retry without discarding the last durable checkpoint.
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Last readable durable state.
 * @param string $code Bounded operational failure category.
 * @return void Preserves the phase and schedules capped exponential backoff.
 */
function admin_log_export_job_retry(
    string $jobId,
    array $state,
    string $code,
): void {
    $attempts = max(0, (int) ($state['retry_attempts'] ?? 0)) + 1;
    $delay = min(900, 15 * (2 ** min(6, $attempts - 1)));
    $resume = (string) ($state['status'] ?? 'building');
    if ($resume === 'retrying') {
        $resume = (string) ($state['resume_status'] ?? 'building');
    }
    $state['status'] = 'retrying';
    $state['resume_status'] = $resume;
    $state['retry_attempts'] = $attempts;
    $state['error_code'] = in_array(
        $code,
        ['storage_unavailable', 'worker_error'],
        true,
    ) ? $code : 'worker_error';
    $state['next_run_at'] = time() + $delay;
    admin_log_export_job_write_state($jobId, $state);
    admin_log_export_job_marker_write($jobId, (int) $state['next_run_at']);
}

/**
 * Mark one job terminally failed with a stable bounded code.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Current private checkpoint.
 * @param string $code Approved machine-readable error code.
 * @return array{ok:false,done:true,reason:string} Terminal failure receipt.
 */
function admin_log_export_job_fail(
    string $jobId,
    array $state,
    string $code,
): array {
    $allowed = [
        'dataset_changed',
        'dataset_mutated',
        'artifact_limit',
        'storage_limit',
        'integrity_failed',
        'storage_unavailable',
        'invalid_state',
        'worker_error',
    ];
    $state['status'] = 'failed';
    $state['error_code'] = in_array($code, $allowed, true)
        ? $code
        : 'worker_error';
    $state['next_run_at'] = 0;
    admin_log_export_job_write_state($jobId, $state);
    admin_log_export_job_marker_clear($jobId);
    return [
        'ok' => false,
        'done' => true,
        'reason' => (string) $state['error_code'],
    ];
}

/**
 * Build and checkpoint one immutable TXT segment from the snapshot keyset.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Current private checkpoint.
 * @param float $deadline Monotonic end of this bounded slice.
 * @return array{ok:bool,done?:bool,reason?:string} One source-batch result.
 */
function admin_log_export_job_build_slice(
    string $jobId,
    array $state,
    float $deadline,
): array {
    $filters = (array) ($state['filters'] ?? []);
    $snapshot = (array) ($state['snapshot'] ?? []);
    $highWater = max(0, (int) ($snapshot['high_water_id'] ?? 0));
    $cursor = max(0, (int) ($state['cursor_id'] ?? 0));
    $rows = admin_log_export_job_model_batch(
        $filters,
        $highWater,
        $cursor,
        ADMIN_LOG_EXPORT_JOB_BATCH_ROWS,
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
        is_array($state['selection'] ?? null)
            ? $state['selection']
            : null,
        ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
    );
    if ($rows === []) {
        if ((int) ($state['written_rows'] ?? 0)
            !== (int) ($snapshot['row_count'] ?? 0)) {
            return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
        }
        $state['status'] = 'verifying';
        $state['verification_cursor_id'] = 0;
        $state['verification_segment'] = 0;
        $state['verification_round'] = 1;
        $state['verified_rows'] = 0;
        $state['next_run_at'] = time();
        admin_log_export_job_write_state($jobId, $state);
        return ['ok' => true];
    }

    $segmentText = '';
    $manifestRows = [];
    $lastId = $cursor;
    $writtenRows = max(0, (int) ($state['written_rows'] ?? 0));
    $outputBytes = max(0, (int) ($state['output_bytes'] ?? 0));
    foreach ($rows as $row) {
        $updatedAt = trim((string) ($row['status_updated_at'] ?? ''));
        if ($updatedAt !== ''
            && strcmp($updatedAt, (string) ($state['started_at'] ?? '')) >= 0) {
            return admin_log_export_job_fail(
                $jobId,
                $state,
                'dataset_mutated',
            );
        }
        if ($writtenRows + count($manifestRows) >= (int) ($snapshot['row_count'] ?? 0)) {
            return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
        }
        $entryText = admin_log_export_text($row) . "\n";
        $nextLength = strlen($entryText);
        if ($outputBytes + strlen($segmentText) + $nextLength
            > ADMIN_LOG_EXPORT_JOB_MAX_ARTIFACT_BYTES) {
            return admin_log_export_job_fail($jobId, $state, 'artifact_limit');
        }
        $segmentText .= $entryText;
        $manifestRows[] = [
            'id' => max(0, (int) ($row['id'] ?? 0)),
            'fingerprint' => admin_log_export_job_row_fingerprint($row),
        ];
        $lastId = max($lastId, (int) ($row['id'] ?? 0));
        if (microtime(true) >= $deadline && $manifestRows !== []) {
            break;
        }
    }
    if ($lastId <= $cursor || $manifestRows === []) {
        return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
    }

    $segmentsDirectory = admin_log_export_job_directory($jobId)
        . DIRECTORY_SEPARATOR
        . 'segments';
    $segmentNumber = count((array) ($state['segments'] ?? [])) + 1;
    if ($segmentNumber > ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS) {
        return admin_log_export_job_fail($jobId, $state, 'storage_budget');
    }
    $baseName = sprintf('segment-%08d', $segmentNumber);
    $manifest = [
        'first_id' => (int) $manifestRows[0]['id'],
        'last_id' => $lastId,
        'row_count' => count($manifestRows),
        'rows' => $manifestRows,
    ];
    $manifestJson = json_encode(
        $manifest,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );
    $estimatedStorage = max(
        0,
        (int) ($state['other_storage_bytes'] ?? 0),
    ) + max(0, (int) ($state['output_bytes'] ?? 0))
        + max(0, (int) ($state['manifest_bytes'] ?? 0))
        + max(0, (int) ($state['assembled_bytes'] ?? 0))
        + (2 * strlen($segmentText))
        + (2 * strlen($manifestJson))
        + ADMIN_LOG_EXPORT_JOB_STATE_BYTES;
    if ($estimatedStorage > ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES) {
        return admin_log_export_job_fail($jobId, $state, 'storage_limit');
    }
    admin_log_export_job_write_atomic(
        $segmentsDirectory,
        $baseName . '.txt',
        $segmentText,
    );
    admin_log_export_job_write_atomic(
        $segmentsDirectory,
        $baseName . '.json',
        $manifestJson,
    );
    $state['segments'][] = [
        'text_file' => $baseName . '.txt',
        'manifest_file' => $baseName . '.json',
        'first_id' => (int) $manifestRows[0]['id'],
        'last_id' => $lastId,
        'row_count' => count($manifestRows),
        'bytes' => strlen($segmentText),
        'text_sha256' => hash('sha256', $segmentText),
        'manifest_sha256' => hash('sha256', $manifestJson),
    ];
    $state['cursor_id'] = $lastId;
    $state['written_rows'] = $writtenRows + count($manifestRows);
    $state['output_bytes'] = $outputBytes + strlen($segmentText);
    $state['manifest_bytes'] = max(
        0,
        (int) ($state['manifest_bytes'] ?? 0),
    ) + strlen($manifestJson);
    $state['status'] = 'building';
    $state['next_run_at'] = time();
    admin_log_export_job_write_state($jobId, $state);
    return ['ok' => true];
}

/**
 * Validate one keyset segment against current IDs and content fingerprints.
 *
 * A second complete verification round catches lower-ID inserts that commit
 * while the first verification cursor is advancing. New IDs above high-water
 * remain outside this immutable selection by definition.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Current private checkpoint.
 * @param float $deadline Monotonic end of this bounded slice.
 * @return array{ok:bool,done?:bool,reason?:string} One verification result.
 */
function admin_log_export_job_verify_slice(
    string $jobId,
    array $state,
    float $deadline,
): array {
    $segments = array_values((array) ($state['segments'] ?? []));
    $segmentIndex = max(0, (int) ($state['verification_segment'] ?? 0));
    $cursor = max(0, (int) ($state['verification_cursor_id'] ?? 0));
    $round = max(1, (int) ($state['verification_round'] ?? 1));
    if ($segmentIndex >= count($segments)) {
        $extra = admin_log_export_job_model_batch(
            (array) ($state['filters'] ?? []),
            max(0, (int) ($state['snapshot']['high_water_id'] ?? 0)),
            $cursor,
            1,
            array_keys(admin_log_category_options()),
            array_keys(admin_log_severity_options()),
            is_array($state['selection'] ?? null)
                ? $state['selection']
                : null,
            ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
        );
        if ($extra !== []
            || (int) ($state['verified_rows'] ?? 0)
                !== (int) ($state['snapshot']['row_count'] ?? 0)) {
            return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
        }
        if ($round < 2) {
            $state['verification_round'] = $round + 1;
            $state['verification_cursor_id'] = 0;
            $state['verification_segment'] = 0;
            $state['verified_rows'] = 0;
            $state['next_run_at'] = time();
            admin_log_export_job_write_state($jobId, $state);
            return ['ok' => true];
        }
        $state['status'] = 'assembling';
        $state['assembled_segment'] = 0;
        $state['assembled_bytes'] = 0;
        $state['next_run_at'] = time();
        admin_log_export_job_write_state($jobId, $state);
        return ['ok' => true];
    }

    $segment = $segments[$segmentIndex];
    $directory = admin_log_export_job_directory($jobId)
        . DIRECTORY_SEPARATOR
        . 'segments';
    $manifestPath = $directory
        . DIRECTORY_SEPARATOR
        . (string) ($segment['manifest_file'] ?? '');
    $manifestJson = @file_get_contents($manifestPath);
    if (!is_string($manifestJson)
        || !hash_equals(
            (string) ($segment['manifest_sha256'] ?? ''),
            hash('sha256', $manifestJson),
        )) {
        return admin_log_export_job_fail($jobId, $state, 'integrity_failed');
    }
    $manifest = json_decode($manifestJson, true);
    $expectedRows = is_array($manifest['rows'] ?? null)
        ? $manifest['rows']
        : [];
    $expectedCount = max(0, (int) ($segment['row_count'] ?? 0));
    if (count($expectedRows) !== $expectedCount || $expectedCount === 0) {
        return admin_log_export_job_fail($jobId, $state, 'integrity_failed');
    }
    $actualRows = admin_log_export_job_model_batch(
        (array) ($state['filters'] ?? []),
        max(0, (int) ($state['snapshot']['high_water_id'] ?? 0)),
        $cursor,
        $expectedCount,
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
        is_array($state['selection'] ?? null)
            ? $state['selection']
            : null,
        ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
    );
    if (count($actualRows) !== $expectedCount) {
        return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
    }
    foreach ($actualRows as $index => $actual) {
        $expected = $expectedRows[$index] ?? null;
        if (!is_array($expected)
            || (int) ($expected['id'] ?? 0) !== (int) ($actual['id'] ?? 0)
            || !hash_equals(
                (string) ($expected['fingerprint'] ?? ''),
                admin_log_export_job_row_fingerprint($actual),
            )) {
            return admin_log_export_job_fail($jobId, $state, 'dataset_changed');
        }
    }
    $last = end($actualRows);
    $state['verification_cursor_id'] = is_array($last)
        ? max(0, (int) ($last['id'] ?? 0))
        : $cursor;
    $state['verification_segment'] = $segmentIndex + 1;
    $state['verified_rows'] = max(
        0,
        (int) ($state['verified_rows'] ?? 0),
    ) + count($actualRows);
    $state['next_run_at'] = time();
    admin_log_export_job_write_state($jobId, $state);
    unset($deadline);
    return ['ok' => true];
}

/**
 * Append verified segments to a staged artifact using a recoverable byte cursor.
 *
 * Before every continuation, the partial file is truncated to the last durable
 * byte checkpoint. A process crash after append but before state publication
 * therefore replays the same segment without duplication.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Current private checkpoint.
 * @param float $deadline Monotonic end of this bounded slice.
 * @return array{ok:bool,done?:bool,reason?:string} One assembly result.
 */
function admin_log_export_job_assemble_slice(
    string $jobId,
    array $state,
    float $deadline,
): array {
    $segments = array_values((array) ($state['segments'] ?? []));
    $index = max(0, (int) ($state['assembled_segment'] ?? 0));
    $expectedBytes = max(0, (int) ($state['assembled_bytes'] ?? 0));
    $directory = admin_log_export_job_directory($jobId);
    $partialPath = $directory . DIRECTORY_SEPARATOR . 'result.txt.part';
    $handle = @fopen($partialPath, 'c+b');
    if (!is_resource($handle)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    try {
        $actualBytes = @filesize($partialPath);
        if (!is_int($actualBytes) || $actualBytes < $expectedBytes) {
            return admin_log_export_job_fail(
                $jobId,
                $state,
                'integrity_failed',
            );
        }
        if (!ftruncate($handle, $expectedBytes)
            || fseek($handle, $expectedBytes) !== 0) {
            throw new RuntimeException('Export job storage is unavailable.');
        }
        $processed = 0;
        $segmentsDirectory = $directory . DIRECTORY_SEPARATOR . 'segments';
        while ($index < count($segments) && $processed < 2) {
            $segment = $segments[$index];
            $textPath = $segmentsDirectory
                . DIRECTORY_SEPARATOR
                . (string) ($segment['text_file'] ?? '');
            $text = @file_get_contents($textPath);
            if (!is_string($text)
                || strlen($text) !== (int) ($segment['bytes'] ?? -1)
                || !hash_equals(
                    (string) ($segment['text_sha256'] ?? ''),
                    hash('sha256', $text),
                )) {
                return admin_log_export_job_fail(
                    $jobId,
                    $state,
                    'integrity_failed',
                );
            }
            if ($expectedBytes + strlen($text)
                > ADMIN_LOG_EXPORT_JOB_MAX_ARTIFACT_BYTES) {
                return admin_log_export_job_fail(
                    $jobId,
                    $state,
                    'artifact_limit',
                );
            }
            $estimatedStorage = max(
                0,
                (int) ($state['other_storage_bytes'] ?? 0),
            ) + max(0, (int) ($state['output_bytes'] ?? 0))
                + max(0, (int) ($state['manifest_bytes'] ?? 0))
                + $expectedBytes
                + strlen($text)
                + ADMIN_LOG_EXPORT_JOB_STATE_BYTES;
            if ($estimatedStorage
                > ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES) {
                return admin_log_export_job_fail(
                    $jobId,
                    $state,
                    'storage_limit',
                );
            }
            $offset = 0;
            $length = strlen($text);
            while ($offset < $length) {
                $count = fwrite($handle, substr($text, $offset));
                if ($count === false || $count === 0) {
                    throw new RuntimeException('Export job storage is unavailable.');
                }
                $offset += $count;
            }
            $expectedBytes += $length;
            $index++;
            $processed++;
            if (microtime(true) >= $deadline) {
                break;
            }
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
    $state['assembled_segment'] = $index;
    $state['assembled_bytes'] = $expectedBytes;
    if ($index >= count($segments)) {
        if ($expectedBytes !== (int) ($state['output_bytes'] ?? 0)) {
            return admin_log_export_job_fail(
                $jobId,
                $state,
                'integrity_failed',
            );
        }
        $state['status'] = 'hashing';
        $state['hash_offset'] = 0;
        $state['hash_chain'] = str_repeat('0', 64);
    }
    $state['next_run_at'] = time();
    admin_log_export_job_write_state($jobId, $state);
    return ['ok' => true];
}

/**
 * Verify the assembled artifact through a bounded chained SHA-256 pass.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Current private checkpoint.
 * @param float $deadline Monotonic end of this bounded slice.
 * @return array{ok:bool,done?:bool,reason?:string} One digest result.
 */
function admin_log_export_job_hash_slice(
    string $jobId,
    array $state,
    float $deadline,
): array {
    $path = admin_log_export_job_directory($jobId)
        . DIRECTORY_SEPARATOR
        . 'result.txt.part';
    $expectedBytes = max(0, (int) ($state['assembled_bytes'] ?? 0));
    $actualBytes = @filesize($path);
    if (!is_int($actualBytes) || $actualBytes !== $expectedBytes) {
        return admin_log_export_job_fail($jobId, $state, 'integrity_failed');
    }
    $handle = @fopen($path, 'rb');
    if (!is_resource($handle)) {
        throw new RuntimeException('Export job storage is unavailable.');
    }
    $offset = max(0, (int) ($state['hash_offset'] ?? 0));
    $chain = (string) ($state['hash_chain'] ?? str_repeat('0', 64));
    try {
        if (fseek($handle, $offset) !== 0) {
            return admin_log_export_job_fail(
                $jobId,
                $state,
                'integrity_failed',
            );
        }
        $sliceBytes = 0;
        while ($offset < $expectedBytes
            && $sliceBytes < ADMIN_LOG_EXPORT_JOB_HASH_SLICE_BYTES) {
            $remaining = min(
                1048576,
                $expectedBytes - $offset,
                ADMIN_LOG_EXPORT_JOB_HASH_SLICE_BYTES - $sliceBytes,
            );
            $chunk = fread($handle, $remaining);
            if (!is_string($chunk) || strlen($chunk) !== $remaining) {
                return admin_log_export_job_fail(
                    $jobId,
                    $state,
                    'integrity_failed',
                );
            }
            $previous = hex2bin($chain);
            $chain = hash(
                'sha256',
                (is_string($previous) ? $previous : str_repeat("\0", 32))
                    . $chunk,
            );
            $offset += strlen($chunk);
            $sliceBytes += strlen($chunk);
            if (microtime(true) >= $deadline) {
                break;
            }
        }
    } finally {
        fclose($handle);
    }
    $state['hash_offset'] = $offset;
    $state['hash_chain'] = $chain;
    if ($offset >= $expectedBytes) {
        $state['artifact_digest'] = $chain;
        $state['status'] = 'publishing';
    }
    $state['next_run_at'] = time();
    admin_log_export_job_write_state($jobId, $state);
    return ['ok' => true];
}

/**
 * Atomically publish the fully assembled and hashed TXT artifact.
 *
 * @param string $jobId Runner-generated job identifier.
 * @param array<string,mixed> $state Verified private checkpoint.
 * @return array{ok:bool,done?:bool,reason?:string} Publication receipt.
 */
function admin_log_export_job_publish(
    string $jobId,
    array $state,
): array {
    $directory = admin_log_export_job_directory($jobId);
    $partial = $directory . DIRECTORY_SEPARATOR . 'result.txt.part';
    $final = $directory . DIRECTORY_SEPARATOR . 'result.txt';
    if (!is_file($final)) {
        $partialBytes = @filesize($partial);
        if (!is_file($partial)
            || !is_int($partialBytes)
            || $partialBytes !== (int) ($state['output_bytes'] ?? -2)
            || !@rename($partial, $final)) {
            return admin_log_export_job_fail(
                $jobId,
                $state,
                'integrity_failed',
            );
        }
    }
    $finalBytes = @filesize($final);
    if (!is_int($finalBytes)
        || $finalBytes !== (int) ($state['output_bytes'] ?? -2)) {
        return admin_log_export_job_fail(
            $jobId,
            $state,
            'integrity_failed',
        );
    }
    $state['status'] = 'completed';
    $state['completed_at'] = gmdate('Y-m-d H:i:s');
    $state['next_run_at'] = 0;
    admin_log_export_job_write_state($jobId, $state);
    admin_log_export_job_marker_clear($jobId);
    return ['ok' => true, 'done' => true];
}
