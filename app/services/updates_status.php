<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_status.php
 * Module Type: Service
 *
 * Purpose:
 *   Handles update discovery status, GitHub policy state, and cached update checks.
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

/**
 * Default the wall-clock budget for one GitHub release discovery check.
 * Type: float. Units: seconds. Scope: one complete public release check.
 * Consumers: check_application_update default argument before environment
 *     clamping and deadline admission.
 * Rationale: Eight seconds leaves time for multiple bounded metadata requests
 *     while the existing PHP execution and per-request caps remain in force.
 */
const APPLICATION_UPDATE_GITHUB_CHECK_DEFAULT_BUDGET_SECONDS = 8.0;

/**
 * Keep cached update metadata reusable for one hour by default.
 * Type: int. Units: seconds. Scope: one installation's GitHub update status.
 * Consumers: Admin status cache lookup and installed-version reconciliation.
 * Rationale: Passive Admin reads reuse recent provider data without issuing
 *     another GitHub request; explicit Force checks retain their own path.
 */
const APPLICATION_UPDATE_STATUS_CACHE_TTL_SECONDS = 3600;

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
 * Return the configured upstream project URL.
 *
 * @return string Text result for the caller.
 */
function cms_github_project_url(): string
{
    return 'https://github.com/' . CMS_GITHUB_REPOSITORY;
}

/**
 * Cap individual metadata calls inside the overall discovery deadline.
 * Type: int. Units: seconds. Scope: one stable GitHub metadata call.
 * Consumers: public release and tag discovery. Rationale: five seconds keeps
 * any single provider call from using the entire ordinary discovery request.
 */
const APPLICATION_UPDATE_STABLE_METADATA_TIMEOUT_SECONDS = 5;

/**
 * Resolve the exact release tag, following only its bounded Git tag objects.
 *
 * The plural matching-ref endpoint and ambiguous commit ref shorthand are
 * unsuitable because a similarly named branch can refer to a different commit.
 *
 * @param string $tag Canonical stable version tag already validated by discovery.
 * @param float $deadline Absolute discovery deadline shared with release metadata.
 * @param array{endpoint:string,http_status:int} $evidence Safe last-request evidence, updated by reference.
 * @return string|null Full commit identity, or null when the exact ref is unavailable or invalid.
 */
function application_update_resolve_stable_tag(
    string $tag,
    float $deadline,
    array &$evidence,
): ?string {
    $api = 'https://api.github.com/repos/' . CMS_GITHUB_REPOSITORY;
    $ref = 'refs/tags/' . $tag;
    $url = $api . '/git/ref/tags/' . rawurlencode($tag);
    $endpoint = 'stable_tag_ref';
    $seen = [];
    // The ref itself is read before peeling any annotated tag objects.
    for ($depth = 0; $depth <= APPLICATION_UPDATE_TAG_PEEL_LIMIT; $depth++) {
        $evidence = ['endpoint' => $endpoint, 'http_status' => 0];
        $timeout = application_update_remote_timeout_seconds(
            $deadline, APPLICATION_UPDATE_STABLE_METADATA_TIMEOUT_SECONDS,
        );
        if ($timeout === 0) {
            return null;
        }
        $reply = cms_github_api_get(
            $url, $timeout, ['Accept: application/vnd.github+json'], true, true,
        );
        $evidence['http_status'] = (int) $reply['status'];
        if (!in_array($evidence['http_status'], [200, 304], true)) {
            return null;
        }
        $payload = json_decode((string) $reply['body'], true);
        $object = $payload['object'] ?? null;
        if (!is_array($object)
            || ($depth === 0 && ($payload['ref'] ?? '') !== $ref)
            || ($depth > 0 && ($payload['sha'] ?? '') !== $sha)) {
            return null;
        }
        $sha = $object['sha'] ?? '';
        if (!is_string($sha) || preg_match('/^[a-f0-9]{40}$/D', $sha) !== 1) {
            return null;
        }
        if (($object['type'] ?? '') === 'commit') {
            return $sha;
        }
        if (($object['type'] ?? '') !== 'tag' || isset($seen[$sha])) {
            return null;
        }
        $seen[$sha] = true;
        $url = $api . '/git/tags/' . $sha;
        $endpoint = 'stable_tag_object';
    }
    return null;
}

/**
 * Check the public release offer and optionally diagnose the configured branches.
 *
 * Branch marker checks remain available during an explicit Force check. Their
 * availability never determines whether an installable release is offered.
 *
 * @param bool $force Whether to include the legacy branch marker diagnostics.
 * @param float $requestedBudgetSeconds Preferred total wall-clock budget in
 *     seconds; defaults to the service policy and is clamped to 2..10 seconds
 *     and the current PHP execution allowance.
 * @return array{current_version:string,latest_version:?string,branch:string,repository:string,update_available:bool,version_sources:array<string,string>,version_source:string,error:?string,diagnostic:string,stable_release:?array{version:string,tag:string,commit:string,release_id:int,asset_id:int,url:string,bytes:int,sha256:string},discovery_state:string,discovery_reason:string,discovery_evidence?:array{endpoint:string,http_status:int},...<string,mixed>} Published offer or a non-installing discovery result.
 */
function check_application_update(
    bool $force = false,
    float $requestedBudgetSeconds =
        APPLICATION_UPDATE_GITHUB_CHECK_DEFAULT_BUDGET_SECONDS,
): array {
    $waitState = application_update_github_wait_state();
    if (!empty($waitState['active'])) {
        return application_update_rate_limited_status($waitState);
    }

    $requestedBudgetSeconds = max(2.0, min(10.0, $requestedBudgetSeconds));
    $phpMax = (int) ini_get('max_execution_time');
    if ($phpMax > 0) {
        $requestedBudgetSeconds = min($requestedBudgetSeconds, max(
            1.0,
            (float) $phpMax - 5.0,
        ));
    }
    $deadline = microtime(true) + $requestedBudgetSeconds;
    $branches = application_update_branch_candidates();
    $branch = $branches[0];
    $current = cms_current_version();
    $stableRelease = null;
    $error = null;
    $diagnostics = [];
    $reason = 'metadata_unavailable';
    $evidence = ['endpoint' => 'stable_latest_release', 'http_status' => 0];

    try {
        $timeout = application_update_remote_timeout_seconds(
            $deadline, APPLICATION_UPDATE_STABLE_METADATA_TIMEOUT_SECONDS,
        );
        if ($timeout > 0) {
            $response = cms_github_api_get(
                'https://api.github.com/repos/' . CMS_GITHUB_REPOSITORY . '/releases/latest',
                $timeout, ['Accept: application/vnd.github+json'], true, true,
            );
            $evidence['http_status'] = (int) $response['status'];
            if ($evidence['http_status'] === 404) {
                $reason = 'no_published_release';
            } elseif (in_array($evidence['http_status'], [200, 304], true)) {
                $release = json_decode((string) $response['body'], true);
                if (!is_array($release)) {
                    throw new RuntimeException('Invalid GitHub release metadata.');
                }
                $tag = (string) ($release['tag_name'] ?? '');
                $version = str_starts_with($tag, 'v_') ? substr($tag, 2) : '';
                $assets = is_array($release['assets'] ?? null)
                    ? array_values(array_filter(
                        $release['assets'],
                        static fn(mixed $asset): bool => is_array($asset)
                            && ($asset['name'] ?? '') === 'production.zip',
                    ))
                    : [];
                $asset = $assets[0] ?? [];
                $digest = (string) ($asset['digest'] ?? '');
                $expectedUrl = 'https://github.com/' . CMS_GITHUB_REPOSITORY
                    . '/releases/download/' . $tag . '/production.zip';
                if (($release['draft'] ?? null) !== false
                    || ($release['prerelease'] ?? null) !== false
                    || empty($release['published_at'])) {
                    $reason = 'no_published_release';
                } elseif ($version === '' || application_update_normalize_version($version) !== $version
                    || count($assets) !== 1
                    || !is_int($release['id'] ?? null) || $release['id'] <= 0
                    || !is_int($asset['id'] ?? null) || $asset['id'] <= 0
                    || ($asset['state'] ?? '') !== 'uploaded'
                    || !is_int($asset['size'] ?? null) || $asset['size'] <= 0
                    || ($asset['browser_download_url'] ?? '') !== $expectedUrl
                    || preg_match('/^sha256:([a-f0-9]{64})$/D', $digest, $match) !== 1) {
                    $reason = 'incomplete_release';
                } else {
                    $commit = application_update_resolve_stable_tag($tag, $deadline, $evidence);
                    $target = (string) ($release['target_commitish'] ?? '');
                    if ($commit === null) {
                        $reason = match ($evidence['http_status']) {
                            404 => 'tag_not_found',
                            200, 304 => 'tag_identity_mismatch',
                            default => 'metadata_unavailable',
                        };
                    } elseif (preg_match('/^[a-f0-9]{40}$/Di', $target) === 1
                        && !hash_equals($commit, strtolower($target))) {
                        // Canonical release automation publishes the exact SHA.
                        // GitHub also supports branch names for older release records.
                        $reason = 'tag_identity_mismatch';
                    } else {
                        $stableRelease = [
                            'version' => $version, 'tag' => $tag, 'commit' => $commit,
                            'release_id' => $release['id'], 'asset_id' => $asset['id'],
                            'url' => $expectedUrl, 'bytes' => $asset['size'], 'sha256' => $match[1],
                        ];
                        $reason = '';
                    }
                }
            }
        }
    } catch (Throwable $exception) {
        $code = $exception->getCode();
        if (is_int($code) && $code >= 400 && $code <= 599) {
            $evidence['http_status'] = $code;
        }
        $safe = application_update_safe_error($exception);
        $error = 'Stable release discovery failed. Reference: ' . $safe['reference'];
    }

    $versions = [];
    if ($force) {
        foreach ($branches as $index => $candidateBranch) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 0.75) {
                break;
            }
            // Give each remaining historical branch a share of the overall budget.
            $branchDeadline = min($deadline, microtime(true) + max(
                0.75, $remaining / max(1, count($branches) - $index),
            ));
            try {
                $markers = application_update_remote_version_result($candidateBranch, $branchDeadline);
            } catch (Throwable $exception) {
                $safe = application_update_safe_error($exception);
                $diagnostics[] = 'Branch diagnostics failed. Reference: ' . $safe['reference'];
                continue;
            }
            $versions = $markers['candidates'];
            if ($versions !== []) {
                $branch = $candidateBranch;
                break;
            }
            $diagnostics[] = (string) ($markers['diagnostic'] ?? '');
        }
    }

    $latest = $stableRelease['version'] ?? null;
    $available = $latest !== null && version_compare($latest, $current, '>');
    if ($available) {
        application_patch_notes_refresh_pending($branch, $latest, $deadline);
    }
    $discoveryState = match ($reason) {
        '' => 'published',
        'metadata_unavailable', 'tag_not_found' => 'unavailable',
        default => 'unknown',
    };
    return [
        'current_version' => $current,
        'latest_version' => $latest === null ? null : ($available ? $latest : $current),
        'branch' => $branch,
        'repository' => CMS_GITHUB_REPOSITORY,
        'update_available' => $available,
        'version_sources' => $latest === null ? $versions : ['published stable release' => $latest] + $versions,
        'version_source' => $latest === null ? '' : 'published stable release',
        'error' => $discoveryState === 'unavailable' ? ($error ?? 'Stable release metadata is unavailable.') : null,
        'diagnostic' => implode(' ', array_filter($diagnostics)),
        'remote_older_than_installed' => $latest !== null && version_compare($latest, $current, '<'),
        'stable_release' => $stableRelease,
        'discovery_state' => $discoveryState,
        'discovery_reason' => $reason,
        'discovery_evidence' => $evidence,
    ];
}

/**
 * Try to obtain the existing cross-process discovery lock without waiting.
 *
 * All automatic web/CLI and explicit Admin discovery calls share this lock so
 * their persisted due decisions cannot race across PHP workers.
 *
 * @return resource|null Open locked handle, or null when another process owns it.
 */
function application_update_discovery_try_lock(): mixed
{
    $lock = @fopen(
        application_update_project_root() . '/cache/update-discovery.lock',
        'c',
    );
    if ($lock === false) {
        return null;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return null;
    }
    return $lock;
}

/**
 * Release the non-blocking filesystem discovery lock.
 *
 * @param resource $lock Lock handle previously returned by the acquisition helper.
 * @return void Closes and unlocks the process-owned discovery handle.
 */
function application_update_discovery_unlock(mixed $lock): void
{
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * Return a cache-aware update status for the admin page.
 *
 * @param bool $force Force value.
 * @param int $ttlSeconds Cache lifetime in seconds; defaults to the shared
 *     update-status cache policy, with the cache helper's existing 60-second
 *     minimum.
 * @param bool $onlyIfDue Whether a scheduled check should skip a recent concurrent discovery.
 * @return array<string,mixed> Structured result data for the caller.
 */
function application_update_status_for_admin(
    bool $force = false,
    int $ttlSeconds = APPLICATION_UPDATE_STATUS_CACHE_TTL_SECONDS,
    bool $onlyIfDue = false,
): array {
    if (!$force) {
        // $cachedStatus stores GitHub metadata already fetched by automatic or manual checks.
        // The admin update page is intentionally passive on GET renders: it may show stale
        // local metadata, but it must not spend GitHub quota merely because the admin
        // refreshed the browser. Fresh checks are owned by the Force check button and
        // by the automatic updater timer.
        $cachedStatus = cached_application_update_check($ttlSeconds, false);
        if ($cachedStatus !== []) {
            return $cachedStatus;
        }

        return application_update_unknown_cached_status();
    }

    // Serialize explicit checks across browser tabs without waiting on another
    // network request. Page reloads keep their passive cached presentation.
    $lock = application_update_discovery_try_lock();
    if ($lock === null) {
        return application_update_status_for_admin(false, $ttlSeconds);
    }
    try {
        // Another PHP worker may have completed a due check before this lock was
        // acquired. Recheck the durable timestamps while holding it.
        if (
            $onlyIfDue
            && !application_autoupdate_discovery_due(
                time(),
                application_update_discovery_last_attempt_at(),
            )
        ) {
            return application_update_status_for_admin(false, $ttlSeconds);
        }
        $status = check_application_update($force);
        cache_application_update_check($status);
        return $status;
    } finally {
        application_update_discovery_unlock($lock);
    }
}

/**
 * Refresh metadata only if the explicit Admin check-due action is due.
 *
 * @return array<string,mixed> Cached or refreshed release metadata; never installs a package.
 */
function application_update_check_if_due(): array
{
    if (!application_autoupdate_discovery_due(
        time(),
        application_update_discovery_last_attempt_at(),
    )) {
        return application_update_status_for_admin(false);
    }
    return application_update_status_for_admin(
        true,
        application_autoupdate_interval_seconds(),
        true,
    );
}

/**
 * Reconcile cached discovery with a verified installed package without HTTP.
 *
 * Preserve a known newer release for rollback/beta operations while ensuring a
 * successful installation cannot leave its former Update button pending.
 *
 * @param string $installedVersion Version read from the activated bootstrap.
 * @param string $branch Installed branch when known.
 * @return array{current_version:string,latest_version:string,update_available:bool,repository:string,branch:string,error:null,diagnostic:string,...<string,mixed>} Locally reconciled release metadata.
 */
function application_update_installed_status(
    string $installedVersion,
    string $branch,
): array {
    $installedVersion = application_update_normalize_version(
        $installedVersion,
    ) ?? throw new RuntimeException(
        'Installed package version is unavailable.',
    );
    $status = cached_application_update_check(
        APPLICATION_UPDATE_STATUS_CACHE_TTL_SECONDS,
        false,
    );
    $release = $status['stable_release'] ?? null;
    $latest = is_array($release) && application_update_stable_release_identity_valid($release)
        ? $release['version'] : null;
    $status['current_version'] = $installedVersion;
    $status['latest_version'] = $latest !== null
    && version_compare($latest, $installedVersion, '>')
        ? $latest
        : $installedVersion;
    $status['update_available'] = version_compare(
        $status['latest_version'],
        $installedVersion,
        '>',
    );
    $status['repository'] = CMS_GITHUB_REPOSITORY;
    $status['branch'] = in_array(
        $branch,
        application_update_branch_candidates(),
        true,
    )
        ? $branch
        : $status['branch'] ?? application_update_branch_candidates()[0];
    $status['error'] = null;
    $status['diagnostic'] = '';
    unset(
        $status['local_cache_only'],
        $status['remote_marker_missing'],
        $status['remote_older_than_installed'],
        $status['github_policy_wait'],
    );
    return $status;
}

/**
 * Return the next safe GitHub request time according to saved rate-limit policy data.
 *
 * @return array{active:bool,now:int,next_allowed_at:int,retry_after_until:int,primary_reset_at:int,next_allowed_label:string} Current persisted GitHub backoff state and display label.
 */
function application_update_github_wait_state(): array
{
    return cms_github_api_wait_state();
}

/**
 * Build a non-network update status when GitHub asked this installation to wait.
 *
 * @param array{active?:bool,next_allowed_at?:int,next_allowed_label?:string,...<string,int|string|bool>} $waitState Latest provider backoff receipt.
 * @return array{current_version:string,latest_version:null,branch:string,repository:string,update_available:bool,version_sources:array<string,string>,version_source:string,error:string,diagnostic:string,github_policy_wait:array<string,int|string|bool>,stable_release:null,discovery_state:string,discovery_reason:string} Deferred discovery without an offer.
 */
function application_update_rate_limited_status(array $waitState): array
{
    return [
        'current_version' => cms_current_version(),
        'latest_version' => null,
        'branch' => implode(' or ', application_update_branch_candidates()),
        'repository' => CMS_GITHUB_REPOSITORY,
        'update_available' => false,
        'version_sources' => [],
        'version_source' => '',
        'error' =>
            'GitHub update checks are paused until '
                . (string) ($waitState['next_allowed_label'] ?? '')
                . ' because the previous response asked this installation to wait.',
        'diagnostic' => 'The updater is respecting GitHub rate-limit headers and did not make a new request.',
        'github_policy_wait' => $waitState,
        'stable_release' => null,
        'discovery_state' => 'unavailable',
        'discovery_reason' => 'github_policy_wait',
    ];
}

/**
 * Return persisted GitHub API diagnostics for the update page.
 *
 * @return array{last_checked_at:int,last_checked_label:string,last_status:string,last_url:string,last_from_cache:bool,limit:string,remaining:string,used:string,resource:string,reset_at:int,reset_label:string,retry_after:string,etag:string,last_modified:string,wait:array{active:bool,now:int,next_allowed_at:int,retry_after_until:int,primary_reset_at:int,next_allowed_label:string}} Persisted GitHub rate-limit, cache, and backoff diagnostics.
 */
function application_update_github_api_status(): array
{
    return cms_github_api_status();
}

/**
 * Persist GitHub API headers and calculate safe retry windows from official response headers.
 *
 * @param string $url URL used by this workflow.
 * @param int $status Status value.
 * @param array<string,string> $headers Normalized response headers.
 * @return void Records GitHub policy headers for future request admission.
 */
function application_update_record_github_response(
    string $url,
    int $status,
    array $headers,
): void {
    cms_github_api_record_response($url, $status, $headers);
}
