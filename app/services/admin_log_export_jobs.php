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

/** Bound one request's export processing time between completed row operations.
 * Type: int. Units: seconds. Scope: one request-scheduler or maintenance tick.
 * Consumers: admin_log_export_job_process_one.
 * Rationale: two seconds leaves headroom under common shared-hosting limits.
 * Value: 2 seconds per worker slice.
 */
const ADMIN_LOG_EXPORT_JOB_SLICE_SECONDS = 2;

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

/** Bound one raw log row before a full worker batch can hydrate it.
 * Type: int. Units: UTF-8 bytes. Scope: one complete export source row.
 * Consumers: snapshot payload preflight and every export keyset batch.
 * Rationale: a row larger than 64 KiB is refused before PHP materializes it;
 *     complete fields are never silently truncated. Value: 65536 bytes.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_SOURCE_ROW_BYTES = 65536;

/** Cap the combined old results, resumable segments, manifests and final TXT.
 * Type: int. Units: bytes. Scope: all retained Admin log export jobs.
 * Consumers: job admission and each segment/assembly reservation.
 * Rationale: two retained jobs with one active duplicated artifact fit while
 *     leaving a hard installation-local disk ceiling. Value: 469762048 bytes.
 */
const ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES = 469762048;

/** Bound job directories retained on one installation.
 * Type: int. Units: jobs. Scope: one application installation.
 * Consumers: job admission and stale-job cleanup.
 * Rationale: one active job and two recent results are enough for recovery
 *     while bounding retained artifact storage. Value: 3 job directories.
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

require_once __DIR__ . '/admin_log_export_jobs/storage.php';
require_once __DIR__ . '/admin_log_export_jobs/worker.php';
