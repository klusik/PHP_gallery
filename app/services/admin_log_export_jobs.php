<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/admin_log_export_jobs.php
 * Module Type: Service Module
 *
 * Purpose:
 *   Manages crash-safe, resumable complete Admin log TXT export jobs.
 *
 * Responsibilities:
 *   - Snapshot filtered selections behind a high-water ID and bounded count
 *   - Persist idempotent TXT segments and keyset checkpoints
 *   - Re-read and fingerprint the selected dataset before publication
 *   - Advance jobs through the existing bounded maintenance opportunities
 *   - Authorize downloads only for the owner of a verified completed job
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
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

/** Cap the number of source rows read in one maintenance slice.
 * Type: int. Units: rows. Scope: one complete log export worker slice.
 * Consumers: admin_log_export_job_build_slice and dataset verification.
 * Rationale: two hundred rows fit ordinary shared-hosting requests while
 *     allowing a 200000-row export to progress over resumable opportunities.
 * Value: 200 source rows per worker slice.
 */
const ADMIN_LOG_EXPORT_JOB_BATCH_ROWS = 200;

/**
 * Initialize the first adaptive TXT batch before a throughput sample exists.
 * Type: int. Units: rows. Scope: one TXT construction segment.
 * Consumers: build slice and persisted batch recommendation.
 * Rationale: start below the SQL page ceiling to admit measured growth.
 * Value: 100 rows.
 */
const ADMIN_LOG_EXPORT_JOB_INITIAL_ROWS = 100;

/**
 * Bound how far adaptive TXT batches can shrink.
 * Type: int. Units: rows. Scope: one TXT construction segment.
 * Consumers: build slice and retry checkpoints.
 * Rationale: bound the cost of a small request while preserving steady progress.
 * Value: 10 rows.
 */
const ADMIN_LOG_EXPORT_JOB_MIN_ROWS = 10;

/**
 * Target a construction time that leaves headroom for checkpoint persistence.
 * Type: float. Units: seconds. Scope: one TXT construction segment.
 * Consumers: measured batch recommendation.
 * Rationale: reserve time in the worker opportunity for the durable write.
 * Value: 1.5 seconds.
 */
const ADMIN_LOG_EXPORT_JOB_TARGET_SECONDS = 1.5;

/** Bound one request's export processing time between completed row operations.
 * Type: int. Units: seconds. Scope: one request-scheduler or maintenance tick.
 * Consumers: admin_log_export_job_process_one.
 * Rationale: two seconds leaves headroom under common shared-hosting limits.
 * Value: 2 seconds per worker slice.
 */
const ADMIN_LOG_EXPORT_JOB_SLICE_SECONDS = 2;

/**
 * Limit the number of records eligible for a synchronous ZIP.
 * Type: int. Units: rows. Scope: one synchronous CSV/JSON ZIP.
 * Consumers: Admin ZIP route admission.
 * Rationale: preserve the historical quick path with a separate encoded byte budget.
 * Value: 1000 rows.
 */
const ADMIN_LOG_EXPORT_JOB_SYNC_ZIP_MAX_ROWS = 1000;

/**
 * Limit the encoded input finalized in a single ZIP operation.
 * Type: int. Units: bytes. Scope: one resumable ZIP part.
 * Consumers: ZIP construction and verification.
 * Rationale: cap the work in any single ZipArchive close or verification.
 * Value: 2097152 bytes of encoded row content before ZIP framing.
 */
const ADMIN_LOG_EXPORT_JOB_ZIP_PART_TARGET_BYTES = 2097152;

/** Bound the final uncompressed TXT artifact size for one export.
 * Type: int. Units: bytes. Scope: one Admin log export job.
 * Consumers: segment admission, assembly and download verification.
 * Rationale: 128 MiB covers the observed 169275-event export while protecting
 *     installations from unbounded temporary storage. Value: 134217728 bytes.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_ARTIFACT_BYTES = 134217728;

/**
 * Bound the workset file count for one complete TXT job.
 * Type: int. Units: retained segments. Scope: one complete diagnostic export.
 * Consumers: segment admission and the large-export fixture.
 * Rationale: bound directory entries independently of compressibility and byte size.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS = 2048;

/**
 * Allow bounded read-only verification of the full retained ZIP download.
 * Type: int. Units: seconds. Scope: one complete ZIP download preflight.
 * Consumers: admin_log_export_job_bundle_descriptor.
 * Rationale: verify the existing parts before publishing response headers.
 * Value: 10 seconds, after which the individually verified parts remain available.
 */
const ADMIN_LOG_EXPORT_JOB_BUNDLE_VERIFY_SECONDS = 10;

/** Cap the combined old results, resumable segments, manifests and final TXT.
 * Type: int. Units: bytes. Scope: all retained Admin log export jobs.
 * Consumers: job admission and each segment/assembly reservation.
 * Rationale: two retained jobs with one active duplicated artifact fit while
 *     leaving a hard installation-local disk ceiling. Value: 469762048 bytes.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES = 469762048;

/**
 * Bound retained results, reserving a terminal slot when admitting active work.
 * Type: int. Units: jobs. Scope: one application installation.
 * Consumers: job admission and the export storage summary.
 * Rationale: two results remain available for support, with no silent eviction
 *     on completion. Value: 2 terminal slots.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_RETAINED_JOBS = 2;

/** Retain completed and abandoned job artifacts for one support interval.
 * Type: int. Units: seconds. Scope: one Admin log export job.
 * Consumers: job cleanup and capacity recovery.
 * Rationale: 24 hours permits an administrator to download a result after a
 *     delayed maintenance opportunity. Value: 86400 seconds.
 */
const ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS = 86400;

/** Bound serialized job state before decoding or rewriting it.
 * Type: int. Units: bytes. Scope: one Admin log export job state file.
 * Consumers: state reader and atomic writer.
 * Rationale: 8 MiB supports many segment checkpoints without accepting
 *     unbounded filesystem state. Value: 8388608 bytes.
 */
const ADMIN_LOG_EXPORT_JOB_STATE_BYTES = 8388608;

/** Bound bytes read during one final artifact digest slice.
 * Type: int. Units: bytes. Scope: one complete export worker invocation.
 * Consumers: admin_log_export_job_hash_slice.
 * Rationale: four one-MiB reads leave time for checkpoint persistence.
 * Value: 4194304 bytes per verification slice.
 */
const ADMIN_LOG_EXPORT_JOB_HASH_SLICE_BYTES = 4194304;

/** Bound durable 200-row phases within one worker lease.
 * Type: int. Units: phase transitions. Scope: one export opportunity.
 * Consumers: admin_log_export_job_process_one.
 * Rationale: ten checkpointed phases allow progress without exceeding the
 *     shared-hosting time slice. Value: 10 worker phases per opportunity.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_PHASES_PER_SLICE = 10;

/**
 * Cap the rows prepared for one interactive clipboard response.
 * Type: int. Units: rows. Scope: one synchronous clipboard request.
 * Consumers: admin_log_prepare_clipboard_export().
 * Rationale: fit routine filtered/group copies in one request, with complete TXT for larger sets.
 * Value: 10000 rows.
 */
const ADMIN_LOG_CLIPBOARD_MAX_ROWS = 10000;

/**
 * Cap complete clipboard data before the browser materializes and selects it.
 * Type: int. Units: bytes. Scope: one synchronous clipboard request.
 * Consumers: admin_log_prepare_clipboard_export().
 * Rationale: bound the transient stream and browser allocation independently of row count.
 * Value: 16777216 bytes.
 */
const ADMIN_LOG_CLIPBOARD_MAX_BYTES = 16777216;

/**
 * Bound interactive copy work between keyset reads on shared hosting.
 * Type: int. Units: seconds. Scope: one synchronous clipboard request.
 * Consumers: admin_log_prepare_clipboard_export().
 * Rationale: leave time for the response within ordinary PHP request budgets.
 * Value: 10 seconds.
 */
const ADMIN_LOG_CLIPBOARD_MAX_SECONDS = 10;

/**
 * Conservative expansion of a normalized log row across two serialized formats.
 * Type: int. Units: ratio. Scope: synchronous ZIP admission.
 * Consumers: admin_log_export_small_zip_snapshot().
 * Rationale: account for repeated CSV/JSON fields and escaping.
 */
const ADMIN_LOG_EXPORT_JOB_ZIP_ROW_EXPANSION = 4;

/**
 * Fixed normalized columns in a synchronous ZIP row estimate.
 * Type: int. Units: bytes. Scope: synchronous ZIP admission.
 * Consumers: admin_log_export_small_zip_snapshot().
 * Rationale: budget for columns outside the stored variable-width fields.
 */
const ADMIN_LOG_EXPORT_JOB_ZIP_ROW_OVERHEAD_BYTES = 512;

/**
 * Capture a ZIP snapshot only when its quick path can remain within both budgets.
 *
 * @return ?array{row_count:int,byte_limit:int,read_batch:\Closure(int,int):array} Small snapshot or null for a resumable ZIP.
 */
function admin_log_export_small_zip_snapshot(): ?array
{
    if (admin_log_count() > ADMIN_LOG_EXPORT_JOB_SYNC_ZIP_MAX_ROWS) {
        return null;
    }
    $snapshot = admin_log_export_job_model_snapshot(
        [],
        array_keys(admin_log_category_options()),
        array_keys(admin_log_severity_options()),
    );
    // Normalization adds columns and escapes repeated JSON/CSV values. This
    // estimate admits the fast path; the writer also caps actual encoded bytes.
    $rowBudget = ADMIN_LOG_EXPORT_JOB_ZIP_ROW_EXPANSION
        * (max(0, (int) ($snapshot['max_row_bytes'] ?? 0)) + ADMIN_LOG_EXPORT_JOB_ZIP_ROW_OVERHEAD_BYTES);
    if ((int) $snapshot['row_count'] > ADMIN_LOG_EXPORT_JOB_SYNC_ZIP_MAX_ROWS
        || (int) $snapshot['row_count'] * $rowBudget > ADMIN_LOG_EXPORT_JOB_ZIP_PART_TARGET_BYTES) {
        return null;
    }
    return [
        'row_count' => $snapshot['row_count'],
        'byte_limit' => ADMIN_LOG_EXPORT_JOB_ZIP_PART_TARGET_BYTES,
        'read_batch' => static fn(int $afterId, int $limit): array => admin_log_export_job_model_batch(
            [],
            $snapshot['high_water_id'],
            $afterId,
            $limit,
            array_keys(admin_log_category_options()),
            array_keys(admin_log_severity_options()),
            null,
            ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
        ),
    ];
}

/**
 * Prepare complete TXT in a request-owned stream without admitting a persistent job.
 * @param array{category:string,severities:list<string>,q:string,time_sort:string} $filters Validated semantic filters.
 * @param list<array{entry:array<string,int|string|null>,group:bool}>|null $selection Exact selection, or null for all matches.
 * @return array{stream:resource,bytes:int} Rewound stream that the controller must close.
 * @throws \LengthException When the selection exceeds an interactive copy budget.
 * @throws RuntimeException When complete data cannot be prepared.
 */
function admin_log_prepare_clipboard_export(array $filters, ?array $selection): array
{
    $deadline = microtime(true) + ADMIN_LOG_CLIPBOARD_MAX_SECONDS;
    $filters = admin_log_export_normalize_filters($filters);
    $coordinates = admin_log_export_selection_coordinates($selection);
    $categories = array_keys(admin_log_category_options());
    $severities = array_keys(admin_log_severity_options());
    $snapshot = admin_log_export_job_model_snapshot($filters, $categories, $severities, $coordinates);
    $rowCount = (int) $snapshot['row_count'];
    if ($rowCount > ADMIN_LOG_CLIPBOARD_MAX_ROWS
        || (int) ($snapshot['max_row_bytes'] ?? 0) > ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES) {
        throw new \LengthException('Clipboard export exceeds its interactive limit.');
    }

    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Clipboard export stream is unavailable.');
    }
    $bytes = 0;
    $cursor = 0;
    $writtenRows = 0;
    try {
        while ($writtenRows < $rowCount) {
            if (microtime(true) >= $deadline) {
                throw new \LengthException('Clipboard export exceeds its interactive limit.');
            }
            $rows = admin_log_export_job_model_batch(
                $filters,
                (int) $snapshot['high_water_id'],
                $cursor,
                ADMIN_LOG_EXPORT_JOB_BATCH_ROWS,
                $categories,
                $severities,
                $coordinates,
                ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES,
            );
            if ($rows === [] || $writtenRows + count($rows) > $rowCount) {
                throw new RuntimeException('Clipboard export selection changed.');
            }
            foreach ($rows as $row) {
                $text = admin_log_export_text($row) . "\n";
                $length = strlen($text);
                if ($bytes + $length > ADMIN_LOG_CLIPBOARD_MAX_BYTES) {
                    throw new \LengthException('Clipboard export exceeds its interactive limit.');
                }
                if (@fwrite($stream, $text) !== $length) {
                    throw new RuntimeException('Clipboard export stream is unavailable.');
                }
                $bytes += $length;
                $cursor = (int) $row['id'];
                $writtenRows++;
            }
        }
        if (!rewind($stream)) {
            throw new RuntimeException('Clipboard export stream is unavailable.');
        }
    } catch (Throwable $exception) {
        fclose($stream);
        throw $exception;
    }
    return ['stream' => $stream, 'bytes' => $bytes];
}

require_once __DIR__ . '/admin_log_export_jobs/storage.php';
require_once __DIR__ . '/admin_log_export_jobs/worker.php';
