<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_install.php
 * Module Type: Service
 *
 * Purpose:
 *   Handles automatic-update state, beta/stable install orchestration, backup/restore entrypoints, and update installation.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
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
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Services;

use DateTimeImmutable;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;
use const Gallery\Core\CMS_GITHUB_REPOSITORY;
use const Gallery\Core\CMS_UPDATE_BRANCHES;
use function Gallery\Core\cms_current_version;
use function Gallery\Core\e;
use function Gallery\Core\run_migrations;

require_once __DIR__ . '/updates_request.php';

/**
 * Set how long the update badge can reuse a previous remote check.
 * Type: int
 * Units: seconds
 * Scope: cached remote update check reuse for navigation badges
 * Consumers: cached_application_update_check and its manual badge caller
 * Rationale: avoid repeated GitHub checks during normal navigation while allowing explicit refresh.
 * Value: 3,600 seconds
 */
const APPLICATION_UPDATE_CHECK_DEFAULT_CACHE_TTL_SECONDS = 3600;

/**
 * Application update service model.
 *
 * This module owns GitHub version checks, cached update status, release ZIP download,
 * beta install/restore helpers, protected-path rules, filesystem copy logic, and
 * OPcache invalidation for application updates.
 *
 * The functions remain deliberately procedural because the rest of PHP Gallery uses
 * function-based services. Keeping the original public function names avoids route,
 * controller, installer, and admin template changes while allowing the legacy
 * app/services.php file to shrink safely.
 */

/**
 * Refuse active application-file replacement when migration schema metadata cannot be inspected.
 *
 * Confirmed absence of schema_migrations is allowed because the migration runner can
 * bootstrap it after activation. Unknown state is not allowed because replacing code
 * while migration state is indeterminate can leave the installation unrecoverable.
 *
 * @param string $operation Stable updater operation identifier.
 * @return void Allows activation only when migration schema state is known; otherwise throws.
 */
function application_update_assert_activation_schema_known(string $operation): void
{
    mutation_schema_assert_known(
        application_update_activation_schema_status(),
        $operation,
        'Application update activation is temporarily unavailable because migration schema state could not be verified. Downloaded update files were left outside the active installation.',
    );
}

/**
 * Require installed revision storage before activating code that needs it.
 *
 * The ordinary column migration is applied through the existing Gallery migration
 * page. It does not create triggers, alter server variables, or require elevated
 * database privileges. This observation never executes DDL itself.
 * Old rollback snapshots without this feature remain eligible for recovery.
 *
 * @param string $sourceRoot Validated extracted release or rollback source directory.
 * @return void
 * @throws RuntimeException When required enforcement is missing or unobservable.
 */
function application_update_assert_gallery_edit_enforcement(string $sourceRoot): void
{
    if (!is_file($sourceRoot . '/app/services/gallery_edit_concurrency.php')) {
        return;
    }
    require_once __DIR__ . '/gallery_edit_concurrency.php';
    if (gallery_edit_schema_state() !== 'available') {
        throw new RuntimeException(
            'Update activation requires the gallery edit revision migration. '
                . 'Run database migrations from the Gallery administration page, then retry. '
                . 'Prepared files remain outside the active installation.',
        );
    }
}

/**
 * Return a cached update check for small UI badges.
 *
 * @param int $ttlSeconds Cache age limit in seconds.
 * @param bool $refreshWhenStale Refresh when stale value.
 * @return array{current_version:string,latest_version:?string,branch:string,repository:string,update_available:bool,version_sources:array<string,string>,version_source:string,error:?string,diagnostic?:string,remote_older_than_installed?:bool,remote_marker_missing?:bool,github_policy_wait?:array<string,int|bool|string>,local_cache_only?:bool} Cached remote update status, or an empty array when no result is available.
 */
function cached_application_update_check(
    int $ttlSeconds = APPLICATION_UPDATE_CHECK_DEFAULT_CACHE_TTL_SECONDS,
    bool $refreshWhenStale = false,
): array {
    static $requestCache = null;

    // $ttlSeconds stores the shortest acceptable cache lifetime for admin badges.
    $ttlSeconds = max(60, $ttlSeconds);
    if (
        is_array($requestCache)
        && (time() - (int) ($requestCache['cached_at'] ?? 0)) <= $ttlSeconds
    ) {
        return (array) ($requestCache['status'] ?? []);
    }

    // $cachedAt stores the Unix timestamp for the DB-backed update-check cache.
    $cachedAt = (int) app_setting('application_update_check_cached_at', '0');
    // $cachedJson stores the last update-check payload used by admin navigation badges.
    $cachedJson = (string) app_setting(
        'application_update_check_status_json',
        '',
    );
    if ($cachedAt > 0 && $cachedJson !== '') {
        // $cachedStatus stores the decoded update-check payload when it matches the expected shape.
        $cachedStatus = json_decode($cachedJson, true);
        if (is_array($cachedStatus)) {
            $requestCache = [
                'cached_at' => $cachedAt,
                'status' => $cachedStatus,
            ];
            if ((time() - $cachedAt) <= $ttlSeconds || !$refreshWhenStale) {
                return $cachedStatus;
            }
        }
    }

    if (!$refreshWhenStale) {
        return [];
    }

    // $status stores the fresh remote status only for callers that explicitly allow a refresh.
    $status = check_application_update();
    cache_application_update_check($status);
    $requestCache = ['cached_at' => time(), 'status' => $status];
    return $status;
}

/**
 * Store an update check result for badge rendering.
 */

/**
 * Return a safe placeholder when no local update metadata has been cached yet.
 *
 * @return array{current_version:string,latest_version:?string,branch:string,repository:string,update_available:bool,version_sources:array<string,string>,version_source:string,error:?string,diagnostic?:string,remote_older_than_installed?:bool,remote_marker_missing?:bool,github_policy_wait?:array<string,int|bool|string>,local_cache_only?:bool} Safe local placeholder when no remote update status is cached.
 */
function application_update_unknown_cached_status(): array
{
    return [
        'current_version' => cms_current_version(),
        'latest_version' => null,
        'branch' => implode(' or ', application_update_branch_candidates()),
        'repository' => CMS_GITHUB_REPOSITORY,
        'update_available' => false,
        'version_sources' => [],
        'version_source' => 'local cache',
        'error' => null,
        'diagnostic' => 'No local GitHub update metadata has been cached yet. Use Force check to query GitHub now.',
        'local_cache_only' => true,
    ];
}

/**
 * Handle cache application update check.
 *
 * Part of the related application service.
 *
 * @param array<string,mixed> $status Cached remote update status to encode for badge reads.
 * @return void Stores the JSON status and its cache timestamp when encoding succeeds.
 */
function cache_application_update_check(array $status): void
{
    // $json stores the compact update status used by navigation badges.
    $json = json_encode($status, JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }

    set_app_setting('application_update_check_status_json', $json);
    set_app_setting('application_update_check_cached_at', (string) time());
}

/**
 * Return true when the cached update check says a newer version is available.
 *
 * @return bool True when the condition matches.
 */
function application_update_pending(): bool
{
    // $status stores an intermediate value used by the surrounding gallery workflow.
    $status = cached_application_update_check(
        APPLICATION_UPDATE_CHECK_DEFAULT_CACHE_TTL_SECONDS,
    );
    return application_update_status_is_pending($status);
}

/**
 * Return the currently installed beta code, if any.
 *
 * @return string Text result for the caller.
 */
function application_update_beta_commit(): string
{
    return (string) app_setting('application_update_beta_commit', '');
}

/**
 * Return diagnostic state for the automatic updater card.
 *
 * @return array<string,mixed> Saved enablement, effective interval, attempt times, and status labels.
 */
function application_autoupdate_status(): array
{
    $installerEnabled =
        !function_exists(__NAMESPACE__
            . '\feature_capability_effective_enabled')
        || feature_capability_effective_enabled('built_in_update_installer');
    // $lastCheckedAt stores the last request-time automatic update check timestamp.
    $lastCheckedAt = (int) app_setting(
        'application_autoupdate_last_checked_at',
        '0',
    );
    // $lastResult stores the latest readable automatic update result.
    $lastResult = (string) app_setting(
        'application_autoupdate_last_result',
        '',
    );
    // $enabled stores the raw admin checkbox state, even when beta code makes it ineffective.
    $enabled = application_autoupdate_enabled();
    // $betaActive stores whether autoupdate must stay passive because a manual beta commit is installed.
    $betaActive = application_update_beta_active();
    // $lastCheckedLabel stores the UI-ready timestamp label, including a never-checked fallback.
    $lastCheckedLabel =
        application_autoupdate_last_checked_label($lastCheckedAt);
    // $lastCheckedRelative stores a concise freshness label such as "2 minutes ago".
    $lastCheckedRelative =
        application_autoupdate_relative_time_label($lastCheckedAt);
    $intervalSeconds = application_autoupdate_interval_seconds();
    $lastDiscoveryAt = application_update_discovery_last_attempt_at();

    return [
        'enabled' => $enabled,
        'effective' => $enabled && !$betaActive && $installerEnabled,
        'installer_enabled' => $installerEnabled,
        'beta_active' => $betaActive,
        'last_checked_at' => $lastCheckedAt,
        'last_checked_label' => $lastCheckedLabel,
        'last_checked_relative' => $lastCheckedRelative,
        'last_result' => $lastResult,
        'interval_seconds' => $intervalSeconds,
        'interval_minutes' => intdiv($intervalSeconds, 60),
        'interval_options' => APPLICATION_AUTOUPDATE_INTERVAL_OPTIONS,
        'next_eligible_at' => $lastDiscoveryAt > 0
            ? $lastDiscoveryAt + $intervalSeconds
            : 0,
    ];
}

/**
 * Return a readable automatic update check timestamp for admin diagnostics.
 *
 * @param int $lastCheckedAt Last checked at value.
 * @return string Text result for the caller.
 */
function application_autoupdate_last_checked_label(int $lastCheckedAt): string
{
    if ($lastCheckedAt <= 0) {
        return t('admin.updates.autoupdate_last_check_never', 'never');
    }

    return date('Y-m-d H:i:s', $lastCheckedAt);
}

/**
 * Return a concise relative automatic update check age for admin diagnostics.
 *
 * @param int $lastCheckedAt Last checked at value.
 * @return string Text result for the caller.
 */
function application_autoupdate_relative_time_label(int $lastCheckedAt): string
{
    if ($lastCheckedAt <= 0) {
        return '';
    }

    // $ageSeconds stores elapsed wall-clock seconds since the last automatic check.
    $ageSeconds = max(0, time() - $lastCheckedAt);
    if ($ageSeconds < 60) {
        return t('admin.updates.autoupdate_relative_seconds', 'just now');
    }

    // $minutes stores rounded-down elapsed minutes for compact labels.
    $minutes = intdiv($ageSeconds, 60);
    if ($minutes < 60) {
        return t(
            'admin.updates.autoupdate_relative_minutes',
            '{count} minute(s) ago',
            ['count' => (string) $minutes],
        );
    }

    // $hours stores rounded-down elapsed hours for same-day and recent checks.
    $hours = intdiv($minutes, 60);
    if ($hours < 48) {
        return t(
            'admin.updates.autoupdate_relative_hours',
            '{count} hour(s) ago',
            ['count' => (string) $hours],
        );
    }

    // $days stores rounded-down elapsed days for stale checks.
    $days = intdiv($hours, 24);
    return t('admin.updates.autoupdate_relative_days', '{count} day(s) ago', [
        'count' => (string) $days,
    ]);
}

/**
 * Run the automatic update check without installing anything.
 *
 * Beta installs use this path so the admin can validate GitHub connectivity,
 * update detection, throttling, and the Last automatic check diagnostics without
 * replacing the pinned beta commit. Manual admin dry runs can force the same
 * safe check immediately from the update page.
 *
 * @param bool $force Force value.
 * @param ?int $checkedAt Checked at value.
 * @return array<string,mixed> Automatic updater status following a metadata-only attempt or lock skip.
 */
function application_autoupdate_dry_run(
    bool $force = false,
    ?int $checkedAt = null,
): array {
    $lock = application_update_discovery_try_lock();
    if ($lock === null) {
        return application_autoupdate_status();
    }
    try {
        return application_autoupdate_dry_run_locked($force, $checkedAt);
    } finally {
        application_update_discovery_unlock($lock);
    }
}

/**
 * Execute metadata-only discovery while the cross-process lock is held.
 *
 * @param bool $force Bypass only the local due check, not GitHub backoff.
 * @param int|null $checkedAt Optional timestamp of this attempt.
 * @return array<string,mixed> Updated automatic check status.
 */
function application_autoupdate_dry_run_locked(
    bool $force = false,
    ?int $checkedAt = null,
): array {
    // $now stores the timestamp written to the shared automatic update diagnostics.
    $now = $checkedAt ?? time();
    if (
        !$force
        && !application_autoupdate_discovery_due(
            $now,
            application_update_discovery_last_attempt_at(),
        )
    ) {
        return application_autoupdate_status();
    }
    // $lockUntil stores a soft process lock so concurrent dry-run checks do not fan out.
    $lockUntil = (int) app_setting('application_autoupdate_lock_until', '0');
    if (!$force && $lockUntil > $now) {
        return application_autoupdate_status();
    }

    set_app_setting('application_autoupdate_last_checked_at', (string) $now);
    set_app_setting('application_autoupdate_lock_until', (string) ($now + 600));
    delete_app_settings(['application_autoupdate_check_due_after_reset']);

    try {
        // $status stores the same update payload used by the manual update page.
        $status = check_application_update();
        cache_application_update_check($status);
        // $result stores a compact diagnostic value shown in the automatic update card.
        $result = application_autoupdate_dry_run_result_label($status);
        set_app_setting('application_autoupdate_last_result', $result);
        admin_log_event(
            'info',
            'update.autoupdate_dry_run_checked',
            t(
                'admin.updates.log_autoupdate_dry_run_checked',
                'Automatic update dry run checked for a newer stable release without installing it.',
            ),
            [
                'result' => $result,
                'current_version' => cms_current_version(),
                'latest_version' => (string) ($status['latest_version'] ?? ''),
                'update_available' => !empty($status['update_available']),
                'beta_active' => application_update_beta_active(),
                'forced' => $force,
                'version_source' => (string) ($status['version_source'] ?? ''),
                'diagnostic' => (string) ($status['diagnostic'] ?? ''),
            ],
            ['category' => 'update', 'severity' => 'notice'],
        );
        return application_autoupdate_status();
    } catch (Throwable $exception) {
        $safe = application_update_safe_error($exception);
        set_app_setting(
            'application_autoupdate_last_result',
            'dry_run_failed:' . $safe['reference'],
        );
        admin_log_event(
            'warning',
            'update.autoupdate_dry_run_failed',
            t(
                'admin.updates.log_autoupdate_dry_run_failed',
                'Automatic update dry run failed.',
            ),
            [
                'error_reference' => $safe['reference'],
                'current_version' => cms_current_version(),
                'beta_active' => application_update_beta_active(),
                'php_version' => PHP_VERSION,
                'forced' => $force,
            ],
            ['category' => 'update', 'severity' => 'error'],
        );
        return application_autoupdate_status();
    } finally {
        delete_app_settings(['application_autoupdate_lock_until']);
    }
}

/**
 * Return a compact persisted result label for a dry automatic update check.
 *
 * @param array{error?:string|null,latest_version?:string|null,update_available?:bool} $status Update status fields used to classify the dry-run outcome.
 * @return string Stable result label for failure, available update, or no update.
 */
function application_autoupdate_dry_run_result_label(array $status): string
{
    if (!empty($status['error'])) {
        return 'dry_run_check_failed';
    }

    if (application_update_status_is_pending($status)) {
        return (
            'dry_run_update_available:'
                . (string) ($status['latest_version'] ?? 'unknown')
        );
    }

    return 'dry_run_no_update';
}

/**
 * Run the automatic update check and install a stable release when pending.
 *
 * @param bool $force Force value.
 * @param ?int $checkedAt Checked at value.
 * @return array<string,mixed> Automatic updater status following a stable discovery or lock skip.
 */
function application_autoupdate_run_installing_check(
    bool $force = false,
    ?int $checkedAt = null,
): array {
    if (
        function_exists(__NAMESPACE__ . '\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')
    ) {
        return application_autoupdate_status();
    }
    $lock = application_update_discovery_try_lock();
    if ($lock === null) {
        return application_autoupdate_status();
    }
    try {
        return application_autoupdate_run_installing_check_locked(
            $force,
            $checkedAt,
        );
    } finally {
        application_update_discovery_unlock($lock);
    }
}

/**
 * Reserve a due stable discovery attempt while owning the common lock.
 *
 * @param bool $force Bypass only the local interval, never GitHub policy.
 * @param int|null $checkedAt Optional timestamp of this attempt.
 * @return array<string,mixed> Updated automatic check status.
 */
function application_autoupdate_run_installing_check_locked(
    bool $force = false,
    ?int $checkedAt = null,
): array {
    if (
        function_exists(__NAMESPACE__ . '\feature_capability_effective_enabled')
        && !feature_capability_effective_enabled('built_in_update_installer')
    ) {
        return application_autoupdate_status();
    }
    $now = $checkedAt ?? time();
    if (
        !$force
        && !application_autoupdate_discovery_due(
            $now,
            application_update_discovery_last_attempt_at(),
        )
    ) {
        return application_autoupdate_status();
    }
    // A manual or concurrent automatic installer can claim the job slot between
    // the lightweight request/CLI precheck and the serialized discovery.
    $active = application_update_active_job();
    if ($active !== null && ($active['status'] ?? '') !== 'failed') {
        return application_autoupdate_status();
    }
    $lockUntil = (int) app_setting('application_autoupdate_lock_until', '0');
    if (!$force && $lockUntil > $now) {
        return application_autoupdate_status();
    }

    set_app_setting('application_autoupdate_last_checked_at', (string) $now);
    set_app_setting('application_autoupdate_lock_until', (string) ($now + 120));
    delete_app_settings(['application_autoupdate_check_due_after_reset']);
    try {
        $status = check_application_update();
        cache_application_update_check($status);
        if (!application_update_status_is_pending($status)) {
            set_app_setting(
                'application_autoupdate_last_result',
                match ($status['discovery_state'] ?? '') {
                    'unknown' => 'awaiting_publication',
                    'unavailable' => 'metadata_deferred',
                    default => empty($status['error']) ? 'no_update' : 'metadata_deferred',
                },
            );
            return application_autoupdate_status();
        }

        if (!application_autoupdate_enabled() || application_update_beta_active()) {
            return application_autoupdate_status();
        }
        if ($active !== null) {
            set_app_setting('application_autoupdate_last_result',
                'recovery_waiting:' . (string) $active['id']);
            return application_autoupdate_status();
        }
        $excluded = application_update_normalize_version(app_setting(
            'application_update_failed_stable_version', '',
        ));
        if ($excluded !== null && version_compare((string) $status['latest_version'], $excluded, '<=')) {
            set_app_setting('application_autoupdate_last_result', 'failed_version_excluded:' . $excluded);
            return application_autoupdate_status();
        }
        // Published jobs already know the commit. The historical branch lookup
        // checked quarantine later, before any archive bytes were received.
        $identity = $status['stable_release'];
        $excludedCommits = json_decode(app_setting('application_update_failed_commits', '[]'), true);
        if (is_array($excludedCommits) && in_array($identity['commit'], $excludedCommits, true)) {
            set_app_setting(
                'application_autoupdate_last_result',
                'failed_commit_excluded:' . $identity['version'],
            );
            return application_autoupdate_status();
        }
        $job = application_update_start_job('stable_update', [
            'branch' => (string) ($status['branch'] ?? ''),
        ], 'background', $identity);
        if (($job['status'] ?? '') !== 'running') {
            set_app_setting('application_autoupdate_last_result',
                !empty($job['result']['recovery_deferred_at'])
                    ? 'release_deferred'
                    : 'recovery_waiting:' . (string) $job['id']);
            return application_autoupdate_status();
        }
        // Do not combine remote discovery and package processing in one request.
        // A successful visitor response hands the persisted job to independent
        // authenticated worker slices. Later visits remain the recovery path.
        set_app_setting(
            'application_autoupdate_last_result',
            'job:' . (string) $job['id'] . ':' . (string) $job['stage'],
        );
        if (!empty($job['started_new_job'])) {
            $selected = application_update_load_job($job['id']);
            $installed = (string) ($selected['installed_version_at_start'] ?? '');
            $target = (string) $selected['parameters']['target_version'];
            $branch = (string) $selected['parameters']['branch'];
            try {
                admin_log_event(
                    'info',
                    'update.autoupdate_started',
                    t(
                        'admin.updates.log_autoupdate_started',
                        'Automatic update from {installed} to {version} on {branch} started.',
                        [
                            'installed' => $installed !== '' ? $installed : t('admin.common.unknown', 'Unknown'),
                            'version' => $target,
                            'branch' => $branch,
                        ],
                    ),
                    [
                        'job_id' => $selected['id'],
                        'stage' => $selected['stage'],
                        'status' => $selected['status'],
                        'installed_version' => $installed !== '' ? $installed : null,
                        'target_version' => $target,
                        'target_commit' => $selected['checkpoints']['archive_commit'],
                        'branch' => $branch,
                        'channel' => 'stable',
                    ],
                    ['category' => 'update', 'severity' => 'notice'],
                );
            } catch (Throwable) {
                // Logging cannot change the result of durable job admission.
            }
        }
        return application_autoupdate_status();
    } catch (Throwable $exception) {
        $safe = application_update_safe_error($exception);
        set_app_setting(
            'application_autoupdate_last_result',
            'failed:' . $safe['reference'],
        );
        admin_log_event(
            'warning',
            'update.autoupdate_failed',
            t(
                'admin.updates.log_autoupdate_failed',
                'Automatic application update failed.',
            ),
            [
                'error_reference' => $safe['reference'],
                'current_version' => cms_current_version(),
                'beta_active' => application_update_beta_active(),
                'forced' => $force,
            ],
            ['category' => 'update', 'severity' => 'error'],
        );
        return application_autoupdate_status();
    } finally {
        delete_app_settings(['application_autoupdate_lock_until']);
    }
}

/**
 * Return the stored beta backup archive path.
 *
 * @return string Text result for the caller.
 */
function application_update_beta_backup_path(): string
{
    return (string) app_setting('application_update_beta_backup_path', '');
}

/**
 * Install a beta/manual code archive over the current application files.
 *
 * @param string $commitId Commit id identifier.
 * @return array{id:string,operation:string,trigger:string,status:string,stage:string,stage_percent:int,progress:array<string,int|string|float|bool|null>,created_at:int,updated_at:int,started_at:int,finished_at:int,attempts:int,error:?array{message?:string,reference?:string,retryable?:bool},result:array<string,int|string|float|bool|null|list<string>|array<string,int|string|float|bool|null|list<string>>>,can_resume:bool,can_cancel:bool,can_rollback:bool,background:bool,runtime_limits:array<string,int|string|bool>} Public-safe durable update job state.
 */
function install_application_beta(string $commitId): array
{
    return application_update_start_job(
        'beta_install',
        ['commit' => $commitId],
        'api',
    );
}

/**
 * Restore the published stable release using the shared updater.
 *
 * @return array{id:string,status:string,stage:string,stage_percent:int,attempts:int,progress:array<string,int|string|float|bool|null>,retry_at:int,error:?array{message?:string,reference?:string,retryable?:bool},transfer:array<string,int|string>,failure_history:list<array<string,mixed>>,can_resume:bool,can_cancel:bool,can_rollback:bool,can_reset:bool,...<string,mixed>} Public-safe durable update job returned by the shared updater.
 */
function restore_application_stable_release(): array
{
    return application_update_start_job('stable_restore', [], 'api');
}

/**
 * Backward-compatible wrapper for the stable release restore.
 *
 * @return array{id:string,status:string,stage:string,stage_percent:int,attempts:int,progress:array<string,int|string|float|bool|null>,retry_at:int,error:?array{message?:string,reference?:string,retryable?:bool},transfer:array<string,int|string>,failure_history:list<array<string,mixed>>,can_resume:bool,can_cancel:bool,can_rollback:bool,can_reset:bool,...<string,mixed>} Public-safe durable update job returned by the shared updater.
 */
function restore_application_stable_backup(): array
{
    return restore_application_stable_release();
}

/**
 * Reinstall a compatible published stable release and remove unmanaged application files.
 *
 * @return array{id:string,status:string,stage:string,stage_percent:int,attempts:int,progress:array<string,int|string|float|bool|null>,retry_at:int,error:?array{message?:string,reference?:string,retryable?:bool},transfer:array<string,int|string>,failure_history:list<array<string,mixed>>,can_resume:bool,can_cancel:bool,can_rollback:bool,can_reset:bool,...<string,mixed>} Public-safe durable update job returned by the shared updater.
 */
function clean_reinstall_current_application_version(): array
{
    return application_update_start_job('clean_reinstall', [], 'api');
}

/**
 * Return the admin label for links that point to the update screen.
 *
 * @param bool $pending Pending value.
 * @return string Text result for the caller.
 */
function application_update_nav_label(bool $pending): string
{
    return $pending
        ? t('admin.menu.update_pending', 'Update(1)')
        : t('admin.menu.updates', 'Updates');
}

/**
 * Install a newer published stable release over application-managed files.
 *
 * @return array{id:string,status:string,stage:string,stage_percent:int,attempts:int,progress:array<string,int|string|float|bool|null>,retry_at:int,error:?array{message?:string,reference?:string,retryable?:bool},transfer:array<string,int|string>,failure_history:list<array<string,mixed>>,can_resume:bool,can_cancel:bool,can_rollback:bool,can_reset:bool,...<string,mixed>} Public-safe durable update job returned by the shared updater.
 */
function install_application_update(): array
{
    return application_update_start_job('stable_update', [], 'api');
}
