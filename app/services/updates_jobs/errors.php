<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_jobs/errors.php
 * Module Type: Service
 *
 * Purpose:
 *   Reduces update failures to safe, referencable messages.
 *
 * Responsibilities:
 *   - Produce a stable error reference instead of leaking internals
 *   - Reduce an exception or error to a bounded safe payload
 *   - Classify whether a failed job may be retried
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Loaded by app/services/updates_jobs.php; do not require this file directly.
 *   - Shared constants for this module live in app/services/updates_jobs.php.
 *   - Keep comments and docstrings intact when modifying this file.
 *
 * Last Updated:
 *   2026-09-06
 */

declare(strict_types=1);

namespace Gallery\Services;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;
use function Gallery\Core\run_migrations_bounded;

/** Classify a failure without exposing the underlying transport request. */
final class ApplicationUpdateFailure extends RuntimeException
{
    /**
     * Attach safe, bounded transport evidence to a stable failure reference.
     * @param string $message Fixed diagnostic text used for the reference.
     * @param string $classification Updater recovery policy identifier.
     * @param array{endpoint?:string,http_status?:int,transport_code?:int,expected_bytes?:int,transferred_bytes?:int,range_result?:string,validator_result?:string,restart_reason?:string,retry_after_at?:int} $details Safe request metadata and byte counts.
     * @return void Initializes the classified failure.
     */
    public function __construct(
        string $message,
        public readonly string $classification,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}

/**
 * Reduce transport evidence to bounded scalar fields for the job and Admin log.
 * @param array<string,int|string|null> $details Transport evidence from the owner.
 * @return array<string,int|string> Allowed counts, times and opaque identifiers.
 */
function application_update_transport_evidence(array $details): array
{
    $safe = [];
    foreach (['http_status', 'transport_code', 'expected_bytes', 'transferred_bytes',
        'retry_after_at', 'resume_restarts'] as $name) {
        if (is_int($details[$name] ?? null) && $details[$name] >= 0) {
            $safe[$name] = $details[$name];
        }
    }
    foreach (['endpoint', 'range_result', 'validator_result', 'restart_reason'] as $name) {
        if (is_string($details[$name] ?? null)
            // These are identifiers supplied by the owning code, never HTTP values.
            && preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $details[$name]) === 1) {
            $safe[$name] = $details[$name];
        }
    }
    return $safe;
}

/**
 * Identify operational failures that can improve on a later worker opportunity.
 * @param array{error?:array{classification?:string}|null,...<string,mixed>} $job Durable error classification and installation state.
 * @return bool Whether delay can help without selecting another artifact.
 */
function application_update_transient_failure(array $job): bool
{
    return in_array($job['error']['classification'] ?? '', [
        'metadata_unavailable', 'rate_limited', 'transport', 'local_storage',
        'worker_interrupted',
    ], true);
}

/**
 * Determine whether a failed preparation is waiting for unattended recovery.
 * @param array{error?:array{classification?:string}|null,...<string,mixed>} $job Durable state after a failed worker.
 * @return bool Whether Admin can show a scheduled wait before any live write.
 */
function application_update_preparation_waiting(array $job): bool
{
    return ($job['status'] ?? '') === 'failed'
        && ($job['operation'] ?? '') !== 'manual_deploy'
        && empty($job['recovery_override'])
        && empty($job['recovery_blocked'])
        && empty($job['result']['recovery_released'])
        && application_update_transient_failure($job)
        && application_update_recovery_boundary($job) === 'pre_activation';
}

/**
 * Obtain the safe recovery category for a caught updater exception.
 * @param Throwable $exception Exception caught by the exclusive worker.
 * @param bool $retryable Whether the old reducer found a useful retry path.
 * @param string|null $legacyCategory Category derived within the redaction boundary.
 * @return string Recovery classification used for backoff and diagnostics.
 */
function application_update_failure_classification(
    Throwable $exception,
    bool $retryable,
    ?string $legacyCategory = null,
): string {
    if ($exception instanceof ApplicationUpdateFailure) {
        return match ($exception->classification) {
            'metadata_unavailable', 'rate_limited', 'transport', 'local_storage',
            'range_incompatible', 'invalid_package', 'identity_invalid',
            'worker_interrupted' => $exception->classification,
            default => 'installation',
        };
    }
    if ($exception instanceof ApplicationUpdateFileIntegrityException) {
        return 'invalid_package';
    }
    return $legacyCategory ?? ($retryable ? 'installation' : 'installation_blocked');
}

/** Carry bounded migration identity to private diagnostics without raw paths. */
final class ApplicationUpdateMigrationEvidenceException extends RuntimeException
{
    /**
     * Identify one refused migration observation for the worker log.
     * @param string $reason missing_file or changed_file evidence category.
     * @param string $migrationVersion Validated applied ledger identity.
     * @return void Initializes safe diagnostic fields and a generic error.
     */
    public function __construct(
        public readonly string $reason,
        public readonly string $migrationVersion,
    ) {
        parent::__construct('Recovery applied migration evidence is invalid.');
    }
}

/**
 * Retain a non-blocking difference for an explicitly requested recovery.
 * @param array{id:string,checkpoints:array<string,mixed>,...<string,mixed>} $job Admin recovery state with private per-file evidence.
 * @param ApplicationUpdateFileIntegrityException $difference Validated file identity and publisher/observed digests.
 * @return void Stores deduplicated evidence and attempts a correlated warning log.
 */
function application_update_record_integrity_warning(
    array &$job,
    ApplicationUpdateFileIntegrityException $difference,
): void {
    $path = $difference->relativeFile;
    $diagnostic = [
        'job_id' => $job['id'], 'stage' => (string) $job['stage'],
        'integrity_file' => $path,
        'expected_hash' => $difference->expectedHash,
        'actual_hash' => $difference->actualHash,
        'policy' => 'explicit_admin_recovery',
    ];
    $job['integrity_warnings'][$path] = $diagnostic;
    if (function_exists(__NAMESPACE__ . '\\admin_log_event')) {
        try {
            admin_log_event('warning', 'update.file_integrity_warning',
                'Admin recovery continues with a recorded file difference.',
                $diagnostic, ['category' => 'update', 'severity' => 'warning']);
        } catch (Throwable) {
            // The private durable warning is authoritative when logging fails.
        }
    }
}

/**
 * Retain an actionable private failure receipt and attempt normal Admin logging.
 * @param array{id:string,stage:string,checkpoints:array<string,mixed>,...<string,mixed>} $job Failed worker state, updated with a private diagnostic receipt.
 * @param Throwable $exception Failure providing owner and allowlisted evidence.
 * @param string $reference Public-safe correlation reference from the reducer.
 * @return void Persists no secrets; log failure falls back to the PHP error log.
 */
function application_update_record_failure_diagnostic(
    array &$job, Throwable $exception, string $reference,
): void {
    $diagnostic = [
        'job_id' => (string) $job['id'],
        'stage' => (string) $job['stage'],
        'reference' => $reference,
        'target_version' => (string) ($job['parameters']['target_version'] ?? ''),
        'target_commit' => (string) ($job['checkpoints']['archive_commit'] ?? ''),
        'classification' => (string) ($job['error']['classification'] ?? 'installation'),
        'exception_class' => get_class($exception),
        'owner_file' => basename($exception->getFile()),
        'owner_line' => $exception->getLine(),
        'processing_runs' => (int) ($job['attempts'] ?? 0),
        'automatic_retries' => (int) ($job['auto_retries'] ?? 0),
        'automatic_retries_remaining' => max(
            0, APPLICATION_UPDATE_AUTO_RETRY_LIMIT - (int) ($job['auto_retries'] ?? 0),
        ),
        'next_recovery_at' => (int) ($job['recovery_not_before'] ?? 0),
        'backup_complete' => !empty($job['checkpoints']['backup_complete']),
        'activation_started' => $job['checkpoints']['activation_started'] ?? null,
        'activation_complete' => !empty($job['checkpoints']['activation_complete']),
        'migrations_started' => $job['checkpoints']['migrations_started'] ?? null,
        'runtime_lease_busy' => !empty($job['checkpoints']['runtime_lease_busy']),
    ];
    if ($exception instanceof ApplicationUpdateFailure) {
        $diagnostic += application_update_transport_evidence($exception->details);
    }
    if ($exception instanceof ApplicationUpdateMigrationEvidenceException
        && in_array($exception->reason, ['missing_file', 'changed_file'], true)
        && preg_match('/^[0-9]{12}_[a-z0-9_]+$/D', $exception->migrationVersion) === 1) {
        $diagnostic['migration_evidence'] = $exception->reason;
        $diagnostic['migration_version'] = $exception->migrationVersion;
    }
    if ($exception instanceof ApplicationUpdateFileIntegrityException) {
        $diagnostic['integrity_file'] = $exception->relativeFile;
        $diagnostic['expected_hash'] = $exception->expectedHash;
        $diagnostic['actual_hash'] = $exception->actualHash;
    }
    $job['last_failure_diagnostic'] = $diagnostic;
    $recovering = application_update_preparation_waiting($job);
    $message = $recovering
        ? 'Application update preparation paused; recovery is scheduled.'
        : 'Application update worker stopped; inspect correlated stage and evidence.';
    try {
        if (function_exists(__NAMESPACE__ . '\\admin_log_event_result')) {
            $level = $recovering ? 'warning' : 'error';
            $receipt = admin_log_event_result($level, 'update.worker_failed',
                $message, $diagnostic, ['category' => 'update', 'severity' => $level]);
            if (!empty($receipt['ok'])) {
                return;
            }
        }
    } catch (Throwable) {
        // Diagnostic storage must never replace the original failure/checkpoint.
    }
    try {
        error_log('[PHP Gallery] update.worker_failed ' . json_encode($diagnostic));
    } catch (Throwable) {
        // Disabled host logging must not prevent saving the private job receipt.
    }
}

/**
 * Return whether a failed update job may benefit from retrying the same source.
 *
 * Older persisted jobs predate the explicit retryable field. Their bounded
 * reference can still identify the three deterministic package-publisher
 * failures without retaining or exposing the original exception text.
 *
 * @param array{error?:array{reference?:string,retryable?:bool},...<string,mixed>} $job Durable job with optional stored safe error details.
 * @return bool Whether retrying the same update source is considered useful.
 */
function application_update_job_error_retryable(array $job): bool
{
    if (($job['operation'] ?? '') === 'rollback') {
        return false;
    }
    if (($job['operation'] ?? '') === 'manual_deploy'
        && ($job['stage'] ?? '') === 'package_validate') {
        // An incomplete FTP overlay can be completed by its operator.
        // Explicit retry always restarts complete byte verification.
        return true;
    }
    if (!empty($job['result']['superseded_by'])
        || !empty($job['result']['recovery_released'])
        || !empty($job['automatic_rollback_reservation'])) {
        return false;
    }
    $error = isset($job['error']) && is_array($job['error'])
        ? $job['error']
        : [];
    // This known legacy undefined-function failure was stored as retryable by
    // the old reducer. It cannot repair the package by repeating its callback.
    if (strtoupper((string) ($error['reference'] ?? '')) === 'F05D71A153A2') {
        return false;
    }
    if (in_array((string) ($job['stage'] ?? ''),
        ['download', 'archive_validate', 'extract', 'package_validate'], true)
        && !empty($job['checkpoints']['archive_url'])
        && empty($job['checkpoints']['archive_commit'])) {
        return false;
    }
    if (array_key_exists('retryable', $error)) {
        return $error['retryable'] !== false;
    }

    $reference = strtoupper((string) ($error['reference'] ?? ''));
    $nonRetryableReferences = [
        application_update_error_reference(
            'Downloaded update archive failed core-manifest integrity validation.',
        ),
        application_update_error_reference(
            'Downloaded update archive contains an installable file that is missing from the core manifest.',
        ),
        application_update_error_reference(
            'Downloaded update package version markers do not agree.',
        ),
    ];
    return !in_array($reference, $nonRetryableReferences, true);
}


// Recovery responsibilities stay with their existing updater domain owner.

/**
 * Decide whether an unattended retry is still useful and due.
 * @param array<string,mixed> $job Private durable job and failure counters.
 * @param int $now Unix time used for backoff admission.
 * @return bool True for an eligible failed update after its backoff.
 */
function application_update_auto_retry_due(array $job, int $now): bool
{
    $retries = max(0, (int) ($job['auto_retries'] ?? 0));
    return ($job['status'] ?? '') === 'failed'
        && empty($job['result']['recovery_released'])
        && empty($job['recovery_blocked'])
        && application_update_job_error_retryable($job)
        && $retries < APPLICATION_UPDATE_AUTO_RETRY_LIMIT
        && $now >= max(
            (int) ($job['error']['retry_after_at'] ?? 0),
            (int) ($job['error']['at'] ?? $job['updated_at'] ?? 0)
                + APPLICATION_UPDATE_AUTO_RETRY_DELAY_SECONDS * (2 ** $retries),
        );
}

/**
 * Set the next safety-check deadline after retries stop.
 * @param array{error?:array{at?:int}|null,updated_at?:int,failure_first_at?:int,...<string,mixed>} $job Stopped worker receipt.
 * @param int $now Timestamp used when an old job has no usable receipt time.
 * @return int Epoch for checking whether the stopped job can release ownership.
 */
function application_update_stopped_recovery_at(array $job, int $now): int
{
    $boundary = application_update_recovery_boundary($job);
    if ($boundary === 'pre_activation' || $boundary === 'activation_not_started_candidate') {
        $stoppedAt = (int) ($job['error']['at'] ?? $job['updated_at'] ?? 0);
        return ($stoppedAt > 0 ? $stoppedAt : $now)
            + APPLICATION_UPDATE_STOPPED_RESET_SECONDS;
    }

    // Live-write and unknown boundaries still use the existing deadline for
    // publishing the forward-repair diagnosis. They cannot release this way.
    $first = (int) ($job['failure_first_at'] ?? $job['result']['first_failure']['at']
        ?? $job['error']['at'] ?? $job['updated_at'] ?? 0);
    return ($first > 0 ? $first : $now) + APPLICATION_UPDATE_RECOVERY_TIMEOUT_SECONDS;
}

/**
 * Return whether a failed job has an automatic action due now.
 * @param array<string,mixed> $job Durable failed job and recovery receipts.
 * @param int $now Current Unix timestamp.
 * @return bool True for an eligible retry or a mature original failure.
 */
function application_update_failed_recovery_due(array $job, int $now): bool
{
    if (($job['status'] ?? '') !== 'failed'
        || !empty($job['result']['recovery_released'])
        || !empty($job['recovery_blocked'])) {
        return false;
    }
    if (application_update_auto_retry_due($job, $now)) {
        return true;
    }
    if (($job['operation'] ?? '') === 'rollback'
        || (application_update_job_error_retryable($job)
            && (int) ($job['auto_retries'] ?? 0) < APPLICATION_UPDATE_AUTO_RETRY_LIMIT)) {
        return false;
    }
    return $now >= application_update_stopped_recovery_at($job, $now);
}

/**
 * Explain a stopped job with a concrete safe administrator action.
 * @param array<string,mixed> $job Failed durable job and recovery classification.
 * @return string Localized safe guidance without private paths or SQL.
 */
function application_update_recovery_guidance(array $job): string
{
    $parameters = [];
    if (($job['operation'] ?? '') === 'manual_deploy' || !empty($job['recovery_override'])) {
        $key = 'admin.updates.recovery_manual_action';
        $message = 'Use Reset updater / finish FTP update to recheck uploaded files, or Install stable to replace application files with the latest stable package. Old jobs and backups are kept; database migrations are not reversed.';
    } elseif (!empty($job['result']['recovery_released'])) {
        $key = 'admin.updates.recovery_restored';
        $message = 'The failed attempt has been released and the previous application files are in place. Its failed version or commit is excluded from automatic installation; enabled automatic checks can install a newer stable release.';
    } elseif (($job['operation'] ?? '') === 'rollback') {
        $key = 'admin.updates.recovery_manual_action';
        $message = 'Install a compatible stable release or finish an FTP upload. Preserve the existing jobs and backups.';
    } elseif (!empty($job['result']['superseded_by'])) {
        $key = 'admin.updates.recovery_started';
        $message = 'Automatic rollback has a separate job: {job}. Reopen Updates to follow that job. The original failure and its evidence remain preserved.';
        $parameters = ['job' => (string) $job['result']['superseded_by']];
    } elseif (!empty($job['recovery_blocked'])
        || application_update_recovery_boundary($job) === 'forward_repair_required') {
        $key = 'admin.updates.recovery_database_blocked';
        $message = 'Preserve the job and backups. Resume the same update when Retry is available, or deploy a verified compatible release and finish forward migrations.';
    } else {
        $key = 'admin.updates.recovery_waiting';
        $message = 'Update stopped. The hosting worker can retry the same package up to three times. If the attempts stop before activation, it releases the job after 30 minutes and checks again for updates. Keep the job and backups.';
    }
    // Direct CLI entry consumers permanently retain safe English fallback text.
    return function_exists(__NAMESPACE__ . '\\t') ? t($key, $message, $parameters)
        : strtr($message, ['{job}' => (string) ($parameters['job'] ?? '')]);
}
