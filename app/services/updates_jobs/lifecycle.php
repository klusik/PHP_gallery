<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_jobs/lifecycle.php
 * Module Type: Service
 *
 * Purpose:
 *   Starts, advances, cancels, and retries update jobs.
 *
 * Responsibilities:
 *   - Validate operation parameters before a job is created
 *   - Advance one job by a single bounded slice per request
 *   - Preserve backups and support cancel, retry, and forward recovery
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

/**
 * Bound unattended update continuation and recovery to a short slice.
 * Type: float
 * Units: seconds
 * Scope: default background continuation and recovery slice
 * Consumers: application_update_continue_background_job
 * Rationale: keep unattended maintenance in a shorter cooperative request slice.
 * Value: 3.0 seconds
 */
const APPLICATION_UPDATE_CONTINUE_BACKGROUND_DEFAULT_BUDGET_SECONDS = 3.0;

/**
 * Normalize and validate job-operation parameters before persistence.
 *
 * @param string $operation Update operation.
 * @param array<string,scalar|null> $parameters Caller parameters accepted for the selected update operation.
 * @return array{commit?:string,branch?:string,clean_unexpected_files?:bool,target_version?:string,distribution?:string} Safe normalized operation parameters.
 */
function application_update_job_parameters(
    string $operation,
    array $parameters,
): array {
    if (!in_array(
        $operation,
        [
            'stable_update',
            'beta_install',
            'stable_restore',
            'clean_reinstall',
        ],
        true,
    )) {
        throw new RuntimeException('Unsupported update operation.');
    }

    if ($operation === 'beta_install') {
        $commit = strtolower(trim((string) ($parameters['commit'] ?? '')));
        if (!preg_match('/^[0-9a-f]{7,40}$/', $commit)) {
            throw new RuntimeException('Enter a valid beta code.');
        }
        return ['commit' => $commit, 'distribution' => 'commit_snapshot'];
    }

    $branch = trim((string) ($parameters['branch'] ?? ''));
    if ($branch === '') {
        $branch = application_update_branch_candidates()[0] ?? '';
    }
    application_update_assert_allowed_branch($branch);

    $normalized = ['branch' => $branch];
    if ($operation === 'clean_reinstall') {
        $normalized['clean_unexpected_files'] = true;
    }
    if (isset($parameters['target_version'])) {
        $normalized['target_version'] = trim(
            (string) $parameters['target_version'],
        );
    }
    return $normalized;
}

/**
 * Select the published artifact for an explicit stable action.
 * @return array{version:string,tag:string,commit:string,release_id:int,asset_id:int,url:string,bytes:int,sha256:string} Complete identity confirmed by stable discovery.
 * @throws RuntimeException When no published artifact is ready.
 */
function application_update_requested_stable_release(): array
{
    // The Admin page can display old information passively. An explicit
    // installation may reuse only a release seen in the normal check interval.
    $cachedAt = (int) app_setting('application_update_check_cached_at', '0');
    $status = $cachedAt > 0 && $cachedAt + application_autoupdate_interval_seconds() >= time()
        ? application_update_status_for_admin(false) : [];
    $identity = $status['stable_release'] ?? null;
    if (!is_array($identity) || !application_update_stable_release_identity_valid($identity)) {
        $status = application_update_status_for_admin(true);
        $identity = $status['stable_release'] ?? null;
    }
    if (!is_array($identity) || !application_update_stable_release_identity_valid($identity)) {
        throw new RuntimeException('No published stable update package is ready.');
    }
    return $identity;
}

/**
 * Start a durable update job or return the already-active job.
 *
 * @param string $operation Update operation.
 * @param array<string,scalar|null> $parameters Operation parameters accepted for the selected update operation.
 * @param string $trigger api, admin, or background.
 * @param array{version:string,tag:string,commit:string,release_id:int,asset_id:int,url:string,bytes:int,sha256:string}|null $stableRelease Previously discovered release, required from automatic stable discovery.
 * @return array{id:string,operation:string,trigger:string,status:string,stage:string,attempts:int,created_at:int,started_new_job?:bool,...<string,mixed>} Public-safe new, active, or deferred job.
 */
function application_update_start_job(
    string $operation,
    array $parameters = [],
    string $trigger = 'api',
    ?array $stableRelease = null,
): array {
    if (
        function_exists(__NAMESPACE__ . '\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')
    ) {
        throw new RuntimeException('Built-in Update Installer is disabled.');
    }
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(
            'The PHP ZipArchive extension is required for application updates.',
        );
    }

    $parameters = application_update_job_parameters($operation, $parameters);
    if ($operation !== 'beta_install') {
        if ($trigger !== 'background') {
            $stableRelease ??= application_update_requested_stable_release();
        }
        if ($stableRelease === null
            || !application_update_stable_release_identity_valid($stableRelease)
            || (isset($parameters['target_version'])
                && $parameters['target_version'] !== $stableRelease['version'])) {
            throw new RuntimeException('No published stable update package is ready.');
        }
        $parameters['target_version'] = $stableRelease['version'];
        $parameters['distribution'] = 'published_release';
    } else {
        $stableRelease = null;
    }

    $startLock = application_update_acquire_lock(
        application_update_jobs_root() . '/start.lock',
        15,
    );
    if ($startLock === null) {
        $active = application_update_active_job();
        if ($active !== null) {
            return application_update_job_public_state($active);
        }
        throw new RuntimeException('Another update request is being prepared.');
    }

    try {
        $active = application_update_active_job();
        if ($active !== null) {
            return application_update_job_public_state($active);
        }

        if ($stableRelease !== null && $operation !== 'stable_restore') {
            // Read the active files while holding the start lock. A request
            // loaded before another update completed can have an older constant.
            $installed = application_update_version_from_local_bootstrap(
                application_update_project_root() . '/app/bootstrap.php',
            ) ?? \Gallery\Core\cms_current_version();
            $minimumComparison = $operation === 'stable_update' ? '<=' : '<';
            if (version_compare($stableRelease['version'], $installed, $minimumComparison)) {
                throw new RuntimeException('The published stable release would not upgrade this installation.');
            }
        }
        if ($operation === 'stable_update' && $stableRelease !== null) {
            $deferred = application_update_admit_deferred_stable_job($stableRelease);
            if ($deferred !== null) {
                return $deferred;
            }
        }
        $job = application_update_create_job(
            $operation, $parameters, $trigger, '', $stableRelease,
        );
        application_update_set_active_job((string) $job['id']);
        return application_update_job_public_state($job) + ['started_new_job' => true];
    } finally {
        application_update_release_lock($startLock);
    }
}

/**
 * Re-admit the same released preparation after its cooldown, under start.lock.
 *
 * A later discovery opportunity grants one further try and keeps the original
 * retry budget, bytes, stage and history. The held worker lock excludes manual
 * retry or any remaining request associated with the previous admission.
 *
 * @param array{version:string,tag:string,commit:string,release_id:int,asset_id:int,url:string,bytes:int,sha256:string} $stableRelease The currently published and verified identity.
 * @return array{id:string,status:string,...<string,mixed>}|null Deferred or readmitted job, or null when no previous attempt matches.
 */
function application_update_admit_deferred_stable_job(array $stableRelease): ?array
{
    $deferred = application_update_read_json(
        application_update_jobs_root() . '/deferred-stable-job.json',
    );
    $jobId = (string) ($deferred['job_id'] ?? '');
    if (preg_match('/^[0-9]{14}-[a-f0-9]{12}$/D', $jobId) !== 1
        || !is_file(application_update_job_state_path($jobId))) {
        return null;
    }
    $job = application_update_load_job($jobId);
    if (empty($job['result']['recovery_deferred_at'])
        || empty($job['result']['recovery_released'])
        || ($job['checkpoints']['archive_release_asset'] ?? null) != $stableRelease) {
        return null;
    }
    if ((int) $job['result']['recovery_deferred_at'] > time()) {
        return application_update_job_public_state($job);
    }
    $worker = application_update_acquire_lock(
        application_update_job_dir($jobId) . '/worker.lock',
    );
    if ($worker === null) {
        return application_update_job_public_state($job);
    }
    try {
        $job = application_update_load_job($jobId);
        // A terminal pointer cannot be acted on while we own the start and
        // worker locks. Publishing it first makes a crash before save retryable.
        application_update_set_active_job($jobId);
        $job['status'] = 'running';
        $job['error'] = null;
        $job['finished_at'] = 0;
        $job['automatic_repair_continuation'] = true;
        unset(
            $job['recovery_not_before'],
            $job['result']['recovery_released'],
            $job['result']['recovery_deferred_at'],
            $job['result']['recovery_outcome'],
        );
        application_update_save_job($job);
        return application_update_job_public_state($job);
    } finally {
        application_update_release_lock($worker);
    }
}

/**
 * Reject the legacy application-file rollback action on a live installation.
 *
 * @param string $sourceJobId Source job identity from the previous client.
 * @param string $trigger Origin of the previous Admin/API request.
 * @return never The running application may already have used the updated code.
 * @throws RuntimeException With the supported forward-repair action.
 */
function application_update_start_rollback_job(
    string $sourceJobId,
    string $trigger = 'api',
): never {
    throw new RuntimeException(
        'File rollback is unavailable during online updates. '
            . 'Resume the original update or install a compatible stable release.',
    );
}

/**
 * Advance one update job through forward completion and bounded cleanup.
 *
 * Activation is the only intentionally non-yielding stage. It consists only of
 * local prepared file replacements and deletions, with rollback data already
 * durable. A host termination during activation is recovered by replaying that
 * same stage on the next worker invocation.
 *
 * @param string $jobId Job identifier.
 * @param float $budgetSeconds Preferred normal-work budget.
 * @return array{id:string,operation:string,trigger:string,status:string,stage:string,stage_percent:int,progress:array<string,int|string|float|bool|null>,created_at:int,updated_at:int,started_at:int,finished_at:int,attempts:int,runtime_waiting:bool,integrity_warnings:list<string>,can_reset:bool,error:?array{message?:string,reference?:string,retryable?:bool},result:array<string,int|string|float|bool|null|list<string>|array<string,int|string|float|bool|null|list<string>>>,can_resume:bool,can_cancel:bool,can_rollback:bool,background:bool,runtime_limits:array<string,int|string|bool>} Public-safe job state, including completed update metadata; mail failure cannot change update success.
 */
function application_update_process_job(
    string $jobId,
    float $budgetSeconds = APPLICATION_UPDATE_TIME_BUDGET_DEFAULT_SECONDS,
): array {
    if (
        function_exists(__NAMESPACE__ . '\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')
    ) {
        throw new RuntimeException('Built-in Update Installer is disabled.');
    }
    $jobDir = application_update_job_dir($jobId);
    $lock = application_update_acquire_lock($jobDir . '/worker.lock', 30);
    if ($lock === null) {
        return application_update_job_public_state(application_update_load_job(
            $jobId,
        ));
    }

    try {
        $job = application_update_load_job($jobId);
        if (application_update_job_terminal($job)) {
            return application_update_job_public_state($job);
        }
        $active = application_update_active_job();
        if (
            $active === null
            || !hash_equals((string) ($active['id'] ?? ''), $jobId)
        ) {
            // A non-active job must never mutate application files concurrently
            // with the globally active update, even if its id is addressed directly.
            return application_update_job_public_state($job);
        }
        if (application_update_manual_deployment_detected($job)) {
            // A complete newer overlay takes precedence over its old job.
            // Keep the artifacts and release only this active pointer.
            $job['status'] = 'cancelled';
            $job['finished_at'] = time();
            $job['slice_open'] = false;
            $job['result']['recovery_outcome'] = 'newer_manual_deployment';
            application_update_save_job($job);
            application_update_clear_active_job_if($jobId);
            return application_update_job_public_state($job);
        }
        if (($job['operation'] ?? '') === 'rollback') {
            throw new RuntimeException('File rollback is unavailable during online updates.');
        }
        unset($job['checkpoints']['runtime_lease_busy']);
        if ((string) ($job['status'] ?? '') === 'failed') {
            // Caught failures resume only through the durable backoff owner.
            return application_update_job_public_state($job);
        }
        if (($job['status'] ?? '') === 'paused') {
            return application_update_job_public_state($job);
        }
        if (!empty($job['slice_open'])) {
            // Holding worker.lock proves the prior process no longer owns it.
            // A killed slice must enter the same bounded failure policy, rather
            // than silently replaying one checkpoint forever.
            throw new ApplicationUpdateFailure(
                'Previous update worker was interrupted before its slice closed.',
                'worker_interrupted',
            );
        }
        $job['slice_open'] = true;
        $job['slice_started_at'] = time();
        $job['slice_recovery_at'] = time() + APPLICATION_UPDATE_RECOVERY_TIMEOUT_SECONDS;
        $job['attempts'] = (int) ($job['attempts'] ?? 0) + 1;
        application_update_save_job($job);
        $budget = application_update_time_budget($budgetSeconds);

        while (application_update_budget_allows($budget, 0.75)) {
            if (is_file($jobDir . '/pause-requested.json')) {
                $job['status'] = 'paused';
                break;
            }
            $stage = (string) ($job['stage'] ?? 'download');
            $next = null;

            if ($stage === 'download') {
                if (!application_update_job_download_slice($job, $budget)) {
                    break;
                }
                $next = 'archive_validate';
            } elseif ($stage === 'archive_validate') {
                if (!application_update_job_validate_archive($job, $budget)) {
                    break;
                }
                $next = 'extract';
            } elseif ($stage === 'extract') {
                if (!application_update_job_extract_slice($job, $budget)) {
                    break;
                }
                $next = 'package_validate';
            } elseif ($stage === 'package_validate') {
                if (!application_update_job_validate_package_slice(
                    $job,
                    $budget,
                )) {
                    break;
                }
                if (($job['operation'] ?? '') === 'manual_deploy') {
                    $job['checkpoints']['manual_deployment_accepted'] = true;
                    $next = 'migrate';
                } else {
                    $next = 'plan';
                }
            } elseif ($stage === 'plan') {
                application_update_job_build_plan($job);
                $next = 'stage_files';
            } elseif ($stage === 'stage_files') {
                if (!application_update_job_stage_files_slice($job, $budget)) {
                    break;
                }
                $next = 'backup';
            } elseif ($stage === 'backup') {
                if (!application_update_job_backup_slice($job, $budget)) {
                    break;
                }
                $next = 'ready';
            } elseif ($stage === 'ready') {
                if (!application_update_recovery_ready_slice($job, $budget)) {
                    break;
                }
                application_update_job_assert_ready($job);
                $next = 'activate';
            } elseif ($stage === 'activate') {
                if (!application_update_job_activate($job)) {
                    break;
                }
                $next = 'migrate';
            } elseif ($stage === 'migrate') {
                if (!application_update_job_migrate_slice($job)) {
                    break;
                }
                $next = 'finalize';
            } elseif ($stage === 'finalize') {
                application_update_job_finalize($job);
                application_update_runtime_commit($job);
                $next = 'cleanup';
            } elseif ($stage === 'cleanup') {
                if (($job['operation'] ?? '') !== 'manual_deploy'
                    && empty($job['recovery_override'])
                    && !application_update_job_cleanup($job, $budget)) {
                    break;
                }
                $next = 'completed';
            } elseif ($stage === 'completed') {
                $job['status'] = 'completed';
                $job['finished_at'] = time();
                $job['progress'] = [
                    'current' => 1,
                    'total' => 1,
                    'percent' => 100,
                    'message' => 'Update completed.',
                    'unit' => 'job',
                ];
                application_update_save_job($job);
                application_update_set_last_job((string) $job['id']);
                application_update_clear_active_job_if((string) $job['id']);
                // The completed receipt is already durable: a status read or
                // worker replay must never resend this best-effort notification.
                // Reinstalls, beta commits and rollback are not new releases.
                if (in_array($job['operation'] ?? '',
                    ['stable_update', 'stable_restore', 'manual_deploy'], true)) {
                    try {
                        admin_release_email_notify_update(
                            (string) ($job['installed_version_at_start'] ?? ''),
                            (string) ($job['result']['version'] ?? ''),
                        );
                    } catch (Throwable) {
                        // Mail/schema outages cannot fail a completed upgrade.
                        // No automatic mail retry or queue is created.
                    }
                }
                if (($job['trigger'] ?? '') === 'background'
                    && ($job['operation'] ?? '') === 'stable_update'
                    && function_exists(__NAMESPACE__ . '\\admin_log_event')) {
                    try {
                        $failure = $job['last_failure_diagnostic'] ?? [];
                        $recovery = ($failure['job_id'] ?? null) === $job['id']
                            && !empty($failure['reference'])
                            ? ['recovered_failure_reference' => (string) $failure['reference']]
                            : [];
                        admin_log_event(
                            'info',
                            'update.autoupdate_completed',
                            'Automatic update completed: '
                                . (string) ($job['result']['version'] ?? '') . '.',
                            [
                                'job_id' => $job['id'],
                                'operation' => $job['operation'],
                                'installed_version' => (string) ($job['result']['version'] ?? ''),
                                'previous_version' => (string) ($job['installed_version_at_start'] ?? ''),
                                'target_version' => (string) ($job['parameters']['target_version'] ?? ''),
                                'files_copied' => (int) ($job['result']['files_copied'] ?? 0),
                            ] + $recovery,
                            ['category' => 'update', 'severity' => 'notice'],
                        );
                    } catch (Throwable) {
                        // A logging outage must not turn completed work into a
                        // failed update. The durable result remains available.
                    }
                }
                break;
            } else {
                throw new RuntimeException(
                    'Update job contains an unknown stage.',
                );
            }

            if ($next !== null) {
                $manualForward = ($job['operation'] ?? '') === 'manual_deploy'
                    && $stage === 'package_validate' && $next === 'migrate'
                    && !empty($job['checkpoints']['manual_deployment_accepted']);
                if (!$manualForward && !application_update_job_transition_allowed($stage, $next)) {
                    throw new RuntimeException(
                        'Update job attempted an invalid stage transition.',
                    );
                }
                $job['stage'] = $next;
                // The new stage must never inherit the prior stage's 100%.
                $job['progress'] = [
                    'current' => 0,
                    'total' => 0,
                    'percent' => 0,
                    'message' => 'Starting checkpoint: ' . $next . '.',
                ];
                application_update_save_job($job);
            }
        }

        $job['slice_open'] = false;
        if (($job['status'] ?? '') === 'running'
            && is_file($jobDir . '/pause-requested.json')) {
            $job['status'] = 'paused';
        }
        application_update_save_job($job);
        return application_update_job_public_state($job);
    } catch (Throwable $exception) {
        $job = isset($job) && is_array($job)
            ? $job
            : application_update_load_job($jobId);
        $legacyCategory = null;
        $safe = application_update_safe_error($exception, $legacyCategory);
        $classification = application_update_failure_classification(
            $exception, $safe['retryable'], $legacyCategory,
        );
        $job['status'] = 'failed';
        $job['slice_open'] = false;
        $job['error'] = [
            'message' => $safe['message'],
            'reference' => $safe['reference'],
            'retryable' => match ($classification) {
                'metadata_unavailable', 'rate_limited', 'transport', 'local_storage',
                'worker_interrupted' => true,
                'range_incompatible', 'invalid_package', 'identity_invalid' => false,
                default => $safe['retryable'],
            },
            'stage' => (string) ($job['stage'] ?? ''),
            'at' => time(),
            'classification' => $classification,
        ];
        if ($exception instanceof ApplicationUpdateFailure) {
            $details = application_update_transport_evidence($exception->details);
            $job['error'] += array_intersect_key($details, ['retry_after_at' => true]);
            $job['error']['transport'] = $details;
        }
        // Persist bounded evidence independently of successful slice counts.
        // Retry cannot erase or reset a recurring failure's automatic budget.
        $job['failures'][] = $job['error'];
        $job['result']['first_failure'] ??= $job['error'];
        $job['failure_first_at'] ??= $job['error']['at'];
        $retries = max(0, (int) ($job['auto_retries'] ?? 0));
        $job['recovery_not_before'] = $job['error']['retryable']
            && $retries < APPLICATION_UPDATE_AUTO_RETRY_LIMIT
                ? max(
                    (int) ($job['error']['retry_after_at'] ?? 0),
                    $job['error']['at'] + APPLICATION_UPDATE_AUTO_RETRY_DELAY_SECONDS * (2 ** $retries),
                )
                : application_update_stopped_recovery_at($job, $job['error']['at']);
        $job['preparation_retry_scheduled'] = application_update_preparation_waiting($job);
        if (($job['operation'] ?? '') === 'rollback'
            && (!$safe['retryable'] || $retries >= APPLICATION_UPDATE_AUTO_RETRY_LIMIT)) {
            $job['recovery_blocked'] = 'rollback_failed';
        }
        $job['failures'] = array_slice(
            $job['failures'],
            -(APPLICATION_UPDATE_AUTO_RETRY_LIMIT + 1),
        );
        application_update_record_failure_diagnostic($job, $exception, $safe['reference']);
        application_update_save_job($job);
        return application_update_job_public_state($job);
    } finally {
        application_update_release_lock($lock);
    }
}

/**
 * Cancel a prepared update before activation has touched application files.
 *
 * Cancellation is intentionally forbidden for unknown stages or once the job reaches activation. At
 * that point the safe choices are resume the same activation or repair forward
 * from the already-complete snapshot. Pre-activation cancellation removes bulky
 * transient artifacts but preserves the redacted job record for diagnostics.
 *
 * @param string $jobId Job identifier.
 * @return array<string,mixed> Public job state with id/operation/trigger/status/stage strings, stage_percent/attempts/timestamps integers, progress current/total/percent/message/unit fields when available, boolean can_resume/can_cancel/can_rollback/background, safe error metadata or null, result JSON fields and runtime_limits; busy locks return the unchanged public job, while unsafe cancellation throws.
 */
function application_update_cancel_job(string $jobId): array
{
    $startLock = application_update_acquire_lock(
        application_update_jobs_root() . '/start.lock',
        15,
    );
    if ($startLock === null) {
        return application_update_job_public_state(application_update_load_job(
            $jobId,
        ));
    }
    $jobDir = application_update_job_dir($jobId);
    $workerLock = null;
    try {
        $active = application_update_active_job();
        if (
            $active !== null
            && !hash_equals((string) ($active['id'] ?? ''), $jobId)
        ) {
            throw new RuntimeException(
                'Another application update job is active.',
            );
        }
        $workerLock = application_update_acquire_lock(
            $jobDir . '/worker.lock',
            30,
        );
        if ($workerLock === null) {
            return application_update_job_public_state(application_update_load_job(
                $jobId,
            ));
        }
        $job = application_update_load_job($jobId);
        if (application_update_job_terminal($job)) {
            return application_update_job_public_state($job);
        }
        if (!empty($job['result']['superseded_by'])) {
            return application_update_job_public_state($job);
        }
        if (!empty($job['automatic_rollback']) || !empty($job['recovery_override'])
            || ($job['operation'] ?? '') === 'manual_deploy') {
            throw new RuntimeException('Use updater replacement to preserve the old recovery job.');
        }
        $stages = application_update_job_stages();
        $stageIndex = array_search(
            (string) ($job['stage'] ?? ''),
            $stages,
            true,
        );
        $activateIndex = array_search('activate', $stages, true);
        if (
            !empty($job['checkpoints']['activation_complete'])
            || !is_int($stageIndex)
            || !is_int($activateIndex)
            || $stageIndex >= $activateIndex
        ) {
            throw new RuntimeException(
                'Update cannot be cancelled after activation has begun. Resume or repair forward.',
            );
        }

        foreach ([
            $jobDir . '/package.zip',
            $jobDir . '/extract',
            $jobDir . '/ready',
            $jobDir . '/rollback',
        ] as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                application_update_remove_path($path);
            }
        }
        $job['status'] = 'cancelled';
        $job['finished_at'] = time();
        $job['result']['cancelled_before_activation'] = true;
        $job['progress'] = [
            'current' => 1,
            'total' => 1,
            'percent' => 100,
            'message' => 'Prepared update cancelled before activation.',
            'unit' => 'job',
        ];
        $job['checkpoints']['backup_complete'] = false;
        application_update_save_job($job);
        if (
            $active !== null
            && hash_equals((string) ($active['id'] ?? ''), $jobId)
        ) {
            application_update_set_active_job(null);
        }
        return application_update_job_public_state($job);
    } finally {
        if ($workerLock !== null) {
            application_update_release_lock($workerLock);
        }
        application_update_release_lock($startLock);
    }
}

/**
 * Retry a failed job from its last durable checkpoint.
 *
 * Package preparation failures restart package artifacts from download so an
 * incomplete or corrupt archive cannot be trusted on retry. Later failures keep
 * the fully validated/staged/backup state and replay only the failed stage.
 *
 * @param string $jobId Job identifier.
 * @param bool $automatic Whether bounded unattended retry admission is required.
 * @return array{id:string,operation:string,trigger:string,status:string,stage:string,stage_percent:int,progress:array<string,int|string|float|bool|null>,created_at:int,updated_at:int,started_at:int,finished_at:int,attempts:int,runtime_waiting:bool,integrity_warnings:list<string>,can_reset:bool,error:?array{message?:string,reference?:string,retryable?:bool},result:array<string,int|string|float|bool|null|list<string>|array<string,int|string|float|bool|null|list<string>>>,can_resume:bool,can_cancel:bool,can_rollback:bool,background:bool,runtime_limits:array<string,int|string|bool>} Public state; result.last_failure retains the preceding safe error when a retry clears it.
 */
function application_update_retry_job(string $jobId, bool $automatic = false): array
{
    if (
        function_exists(__NAMESPACE__
            . '\\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')
    ) {
        throw new RuntimeException('Built-in Update Installer is disabled.');
    }
    $startLock = application_update_acquire_lock(
        application_update_jobs_root() . '/start.lock',
        15,
    );
    if ($startLock === null) {
        return application_update_job_public_state(application_update_load_job(
            $jobId,
        ));
    }
    $jobDir = application_update_job_dir($jobId);
    $lock = null;
    try {
        $active = application_update_active_job();
        if (
            $active !== null
            && !hash_equals((string) ($active['id'] ?? ''), $jobId)
        ) {
            return application_update_job_public_state($active);
        }
        $lock = application_update_acquire_lock($jobDir . '/worker.lock', 30);
        if ($lock === null) {
            return application_update_job_public_state(application_update_load_job(
                $jobId,
            ));
        }
        $job = application_update_load_job($jobId);
        if ((string) ($job['status'] ?? '') !== 'failed') {
            return application_update_job_public_state($job);
        }
        if (!application_update_job_error_retryable($job)) {
            return application_update_job_public_state($job);
        }
        if ($automatic && !application_update_auto_retry_due($job, time())) {
            return application_update_job_public_state($job);
        }
        if ((int) ($job['error']['retry_after_at'] ?? 0) > time()) {
            return application_update_job_public_state($job);
        }
        if ($automatic) {
            $job['auto_retries'] = max(0, (int) ($job['auto_retries'] ?? 0)) + 1;
            // Retain the original trigger while letting safety repair finish
            // more than one slice of an already failed manual operation.
            $job['automatic_repair_continuation'] = true;
        }
        $stage = (string) ($job['stage'] ?? '');
        // Retain owner-redacted failure evidence when retry clears the live error.
        $job['result']['last_failure'] = (array) (
            application_update_job_public_state($job)['error'] ?? []
        );
        if ($stage === 'package_validate' && ($job['operation'] ?? '') === 'manual_deploy') {
            // FTP can replace the source in place between retries, so its
            // previous verification cannot attest to the newly uploaded tree.
            foreach ([
                $jobDir . '/package.zip',
                $jobDir . '/extract',
                $jobDir . '/ready',
            ] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                } elseif (is_dir($path)) {
                    application_update_remove_path($path);
                }
            }
            application_update_ensure_dir($jobDir . '/extract');
            application_update_ensure_dir($jobDir . '/ready');
            foreach ([
                'archive_url',
                'archive_etag',
                'archive_last_modified',
                'archive_expected_bytes',
                'archive_resume_restarts',
                'archive_fallback_pending',
                'archive_fallback_version',
                'archive_fallback_release',
                'archive_release_asset',
                'archive_release_digest_verified',
                'archive_validate_index',
                'archive_entries',
                'archive_uncompressed_bytes',
                'extract_index',
                'source_root',
                'verify_index',
                'manifest_files',
                'validated_version',
                'recovery_manifest_identity',
                'recovery_hashes',
                'recovery_verify_index',
                'recovery_ready_index',
                'recovery_ready_verified',
                'recovery_backup_identity',
                'publisher_integrity_disabled',
            ] as $key) {
                unset($job['checkpoints'][$key]);
            }
            unset($job['checkpoints']['manual_deployment_verified'],
                $job['checkpoints']['manual_deployment_accepted'],
                $job['checkpoints']['core_manifest_not_required'],
                $job['integrity_warnings']);
            $job['progress'] = ['current' => 0, 'total' => 0];
        }
        $job['status'] = 'running';
        $job['error'] = null;
        unset($job['recovery_not_before']);
        $job['progress']['message'] = function_exists(__NAMESPACE__ . '\\t')
            ? t('admin.updates.job_retry_scheduled')
            : 'Continuing from the last saved step.';
        application_update_save_job($job);
        application_update_set_active_job($jobId);
        return application_update_job_public_state($job);
    } finally {
        if ($lock !== null) {
            application_update_release_lock($lock);
        }
        application_update_release_lock($startLock);
    }
}

/**
 * Advance background work or safety recovery for any failed/interrupted origin.
 *
 * Caught failures use bounded retry and timeout admission. Discovery is
 * independent of the stopped job. Retry continues the same pinned package.
 *
 * @param float $budgetSeconds Background slice budget.
 * @return array<string,mixed>|null Safe retry, released or stopped job; null for idle or an ordinary paused manual job.
 */
function application_update_continue_background_job(
    float $budgetSeconds = APPLICATION_UPDATE_CONTINUE_BACKGROUND_DEFAULT_BUDGET_SECONDS,
): ?array
{
    $job = application_update_active_job();
    if ($job === null) {
        return null;
    }

    if (application_update_manual_deployment_detected($job)) {
        return application_update_process_job((string) $job['id'], $budgetSeconds);
    }
    if ((string) ($job['status'] ?? '') === 'failed') {
        return application_update_recover_failed_job((string) $job['id'], $budgetSeconds);
    }
    if (($job['trigger'] ?? '') !== 'background'
        && empty($job['automatic_repair_continuation'])) {
        if (($job['status'] ?? '') === 'running' && !empty($job['slice_open'])
            && (int) ($job['slice_recovery_at'] ?? PHP_INT_MAX) <= time()) {
            return application_update_process_job((string) $job['id'], $budgetSeconds);
        }
        return null;
    }
    $job = application_update_job_public_state($job);

    if ((string) ($job['status'] ?? '') === 'running') {
        return application_update_process_job(
            (string) $job['id'],
            $budgetSeconds,
        );
    }
    return $job;
}


// Recovery responsibilities stay with their existing updater domain owner.

/**
 * Request checkpoint-safe pausing or explicitly resume the same preserved job.
 * @param string $jobId Existing active job identity.
 * @param bool $resume Whether to resume rather than request a pause.
 * @return array<string,mixed> Public current job; busy resume preserves ownership.
 */
function application_update_control_pause(string $jobId, bool $resume = false): array
{
    $start = application_update_acquire_lock(application_update_jobs_root() . '/start.lock');
    if ($start === null) {
        return application_update_job_public_state(application_update_load_job($jobId));
    }
    $worker = null;
    try {
        $job = application_update_load_job($jobId);
        if ((application_update_active_job()['id'] ?? '') !== $jobId
            || application_update_job_terminal($job)) {
            return application_update_job_public_state($job);
        }
        $path = application_update_job_dir($jobId) . '/pause-requested.json';
        if (!$resume) {
            application_update_write_json_atomic($path, ['job_id' => $jobId, 'at' => time()]);
        } else {
            $worker = application_update_acquire_lock(application_update_job_dir($jobId) . '/worker.lock');
            if ($worker === null || ($job['status'] ?? '') !== 'paused') {
                return application_update_job_public_state($job);
            }
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Could not resume the paused update checkpoint.');
            }
            $job['status'] = 'running';
            application_update_save_job($job);
        }
        return application_update_job_public_state($job);
    } finally {
        application_update_release_lock($worker);
        application_update_release_lock($start);
    }
}

/**
 * Remember failed source identities without changing their job or package.
 * @param array<string,mixed> $source Failed original update job.
 * @return void Stores bounded commit exclusions and a stable-version floor.
 */
function application_update_quarantine_failed_source(array $source): void
{
    $commit = (string) ($source['checkpoints']['archive_commit'] ?? '');
    if (preg_match('/^[a-f0-9]{40}$/D', $commit) === 1) {
        $stored = json_decode(app_setting('application_update_failed_commits', '[]'), true);
        $commits = is_array($stored) ? $stored : [];
        $commits = array_values(array_filter($commits, static fn(mixed $value): bool =>
            is_string($value) && preg_match('/^[a-f0-9]{40}$/D', $value) === 1));
        $commits = array_values(array_unique(array_merge([$commit], $commits)));
        set_app_setting('application_update_failed_commits', (string) json_encode(
            array_slice($commits, 0, APPLICATION_UPDATE_FAILED_COMMIT_LIMIT),
            JSON_THROW_ON_ERROR,
        ));
    }
    if (($source['operation'] ?? '') === 'stable_update') {
        $version = application_update_normalize_version((string) (
            $source['parameters']['target_version']
                ?? $source['checkpoints']['validated_version'] ?? ''
        ));
        $previous = application_update_normalize_version(app_setting(
            'application_update_failed_stable_version', '',
        ));
        if ($version !== null && ($previous === null || version_compare($version, $previous, '>'))) {
            set_app_setting('application_update_failed_stable_version', $version);
        }
    }
    application_update_write_json_atomic(application_update_jobs_root() . '/last-failed-job.json', [
        'job_id' => (string) $source['id'], 'updated_at' => time(),
    ]);
}

/**
 * Retry the selected source or release a verified untouched installation.
 * @param string $jobId Original failed job, regardless of its launch mode.
 * @param float $budgetSeconds Maximum retry worker slice.
 * @return array<string,mixed> Public retry, released or stopped job requiring forward repair.
 */
function application_update_recover_failed_job(
    string $jobId,
    float $budgetSeconds = APPLICATION_UPDATE_CHAIN_SLICE_SECONDS,
): array
{
    $source = application_update_load_job($jobId);
    if (function_exists(__NAMESPACE__ . '\\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')) {
        return application_update_job_public_state($source);
    }
    if (application_update_manual_deployment_detected($source)) {
        return application_update_process_job($jobId, $budgetSeconds);
    }
    if (($source['operation'] ?? '') === 'manual_deploy'
        || !empty($source['recovery_override'])) {
        return application_update_job_public_state($source);
    }
    if (application_update_auto_retry_due($source, time())) {
        $retried = application_update_retry_job($jobId, true);
        return ($retried['status'] ?? '') === 'running'
            ? application_update_process_job($jobId, $budgetSeconds) : $retried;
    }
    if (!application_update_failed_recovery_due($source, time())) {
        return application_update_job_public_state($source);
    }
    $start = application_update_acquire_lock(application_update_jobs_root() . '/start.lock');
    if ($start === null) {
        return application_update_job_public_state($source);
    }
    $worker = null;
    try {
        $active = application_update_active_job();
        if (($active['id'] ?? '') !== $jobId) {
            return application_update_job_public_state($active ?? $source);
        }
        $worker = application_update_acquire_lock(application_update_job_dir($jobId) . '/worker.lock');
        if ($worker === null) {
            return application_update_job_public_state($source);
        }
        $source = application_update_load_job($jobId);
        if (!application_update_failed_recovery_due($source, time())) {
            return application_update_job_public_state($source);
        }
        $boundary = application_update_recovery_boundary($source);
        if ($boundary === 'activation_not_started_candidate') {
            try {
                application_update_assert_activation_unchanged($source);
                $source['result']['activation_unchanged_verified'] = true;
                $boundary = 'pre_activation';
            } catch (Throwable $exception) {
                $source['recovery_blocked'] = 'activation_unchanged_unverified';
                $source['result']['recovery_failure'] = application_update_safe_error($exception);
                application_update_save_job($source);
                return application_update_job_public_state($source);
            }
        }
        if ($boundary === 'pre_activation') {
            if (($source['operation'] ?? '') === 'stable_update'
                && application_update_transient_failure($source)) {
                $source['result']['recovery_outcome'] = 'unchanged_before_activation';
                if (($source['parameters']['distribution'] ?? '') === 'published_release') {
                    $source['result']['recovery_deferred_at'] = max(
                        time(),
                        (int) ($source['error']['retry_after_at'] ?? 0),
                    );
                    $source['result']['recovery_outcome'] = 'deferred_before_activation';
                    application_update_write_json_atomic(
                        application_update_jobs_root() . '/deferred-stable-job.json',
                        ['job_id' => $jobId],
                    );
                }
                application_update_write_json_atomic(
                    application_update_jobs_root() . '/last-failed-job.json',
                    ['job_id' => $jobId, 'updated_at' => time()],
                );
            } else {
                application_update_quarantine_failed_source($source);
                $source['result']['recovery_outcome'] = 'unchanged_before_activation';
            }
            $source['result']['recovery_released'] = true;
            $source['finished_at'] = time();
            application_update_save_job($source);
            application_update_set_active_job(null);
            if (($source['operation'] ?? '') === 'stable_update') {
                // Give discovery one opportunity after this safely released
                // job even if a check just ran while the old job was active.
                set_app_setting('application_autoupdate_check_due_after_reset', '1');
            }
            return application_update_job_public_state($source);
        }
        $source['recovery_blocked'] = $boundary;
        application_update_save_job($source);
        return application_update_job_public_state($source);
    } finally {
        application_update_release_lock($worker);
        application_update_release_lock($start);
    }
}
