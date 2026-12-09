<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_jobs/download.php
 * Module Type: Service
 *
 * Purpose:
 *   Downloads, validates, and extracts the release archive.
 *
 * Responsibilities:
 *   - Download the archive in resumable slices within the budget
 *   - Reject unsafe archive entries, symlinks, and manifest mismatches
 *   - Extract validated entries in bounded slices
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
 *   2026-12-03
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
 * Return the remote archive URL for a persisted job without storing it in job state.
 *
 * @param array{operation:string,parameters:array{commit?:string,branch?:string,distribution?:string},checkpoints?:array{archive_commit?:string,archive_release_asset?:array{version:string,tag?:string,commit?:string,release_id?:int,asset_id?:int,url?:string,sha256:string,bytes:int}}} $job Operation, pinned commit and optional verified published archive identity.
 * @return string Trusted update URL.
 */
function application_update_job_archive_url(array $job): string
{
    $operation = (string) ($job['operation'] ?? '');
    $parameters = (array) ($job['parameters'] ?? []);
    $commit = (string) ($job['checkpoints']['archive_commit'] ?? '');
    $asset = $job['checkpoints']['archive_release_asset'] ?? null;
    if (is_array($asset)) {
        if (application_update_stable_release_identity_valid($asset)) {
            if (($job['parameters']['distribution'] ?? '')
                    !== 'published_release'
                || ($asset['commit'] ?? '') !== $commit) {
                throw new RuntimeException(
                    'Persisted stable release identity is invalid.',
                );
            }
            return (string) $asset['url'];
        }
        if (($job['parameters']['distribution'] ?? '')
            === 'published_release') {
            throw new RuntimeException(
                'Persisted stable release identity is incomplete.',
            );
        }
        $version = (string) ($asset['version'] ?? '');
        if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1
            || preg_match('/^[0-9]+(?:\.[0-9]+){1,2}$/D', $version) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', (string) ($asset['sha256'] ?? '')) !== 1
            || (int) ($asset['bytes'] ?? 0) <= 0) {
            throw new RuntimeException('Persisted update asset identity is invalid.');
        }
        return 'https://github.com/' . \Gallery\Core\CMS_GITHUB_REPOSITORY
            . '/releases/download/v_' . $version . '/production.zip';
    }
    if ($commit !== '') {
        if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1) {
            throw new RuntimeException('Persisted update commit identity is invalid.');
        }
        return application_update_commit_zip_url($commit);
    }
    if ($operation === 'beta_install') {
        return application_update_commit_zip_url(
            (string) ($parameters['commit'] ?? ''),
        );
    }
    return application_update_zip_url((string) ($parameters['branch'] ?? ''));
}

/**
 * Observe archive bytes after this request has changed the file.
 *
 * PHP caches successful stat results independently of writes through cURL or
 * an open stream. Refresh both the initial offset and the completed byte count
 * so a resumed transfer cannot report its previous size or reject completion.
 *
 * @param string $path Absolute path to this job's downloaded archive.
 * @return int Current byte count, or zero when the archive does not exist yet.
 * @throws RuntimeException When an existing archive cannot be measured.
 */
function application_update_download_size(string $path): int
{
    clearstatcache(true, $path);
    if (!is_file($path)) {
        return 0;
    }
    $size = filesize($path);
    if ($size === false) {
        throw new RuntimeException('Could not measure update archive bytes.');
    }
    return $size;
}

/**
 * Yield an incomplete download or stop repeated unsupported Range restarts.
 *
 * The original archive commit and every completed installation checkpoint stay
 * intact. Repeated restarts request the separately verified published archive;
 * a source without a matching published archive requires manual deployment.
 *
 * @param array{id:string,operation?:string,parameters?:array{distribution?:string},checkpoints:array{archive_resume_restarts?:int,archive_fallback_pending?:bool,archive_expected_bytes?:int,archive_last_transferred_bytes?:int,archive_no_progress?:int,archive_release_asset?:array{version:string,tag?:string,commit?:string,release_id?:int,asset_id?:int,url?:string,sha256:string,bytes:int}}} $job Durable restart and archive-selection checkpoints.
 * @param bool $restarted Whether this response replaced a nonempty prefix with a full HTTP 200 response.
 * @return bool False when a bounded transfer should continue in a later slice.
 * @throws ApplicationUpdateFailure When a pinned asset repeatedly rejects resume or makes no progress.
 * @throws RuntimeException When archive selection or local storage is invalid.
 */
function application_update_download_incomplete(
    array &$job,
    bool $restarted,
): bool {
    $archivePath = application_update_job_dir((string) $job['id'])
        . '/package.zip';
    $transferred = application_update_download_size($archivePath);
    $previous = isset($job['checkpoints']['archive_last_transferred_bytes'])
        ? (int) $job['checkpoints']['archive_last_transferred_bytes']
        : $transferred;
    if ($restarted || $transferred > $previous) {
        $job['checkpoints']['archive_no_progress'] = 0;
    } elseif (isset($job['checkpoints']['archive_last_transferred_bytes'])) {
        $job['checkpoints']['archive_no_progress'] =
            (int) ($job['checkpoints']['archive_no_progress'] ?? 0) + 1;
    }
    $job['checkpoints']['archive_last_transferred_bytes'] = $transferred;
    $job['checkpoints']['archive_last_range_result'] = $restarted
        ? 'restarted_200' : 'incomplete';
    $distribution = (string) (
        $job['parameters']['distribution'] ?? ''
    );
    if (in_array($distribution, ['published_release', 'commit_snapshot'], true)
        && ($job['checkpoints']['archive_no_progress'] ?? 0)
        >= APPLICATION_UPDATE_DOWNLOAD_NO_PROGRESS_LIMIT) {
        application_update_save_job($job);
        throw new ApplicationUpdateFailure(
            'Update archive made no progress within the retry limit.',
            'transport',
            [
                'endpoint' => isset($job['checkpoints']['archive_release_asset'])
                    ? 'archive_asset' : 'legacy_archive',
                'expected_bytes' => (int) (
                    $job['checkpoints']['archive_expected_bytes'] ?? 0
                ),
                'transferred_bytes' => $transferred,
                'range_result' => 'no_progress',
                'validator_result' => 'unchanged',
                'restart_reason' => 'no_progress_limit',
            ],
        );
    }
    if ($restarted) {
        $job['checkpoints']['archive_resume_restarts'] =
            (int) ($job['checkpoints']['archive_resume_restarts'] ?? 0) + 1;
        application_update_save_job($job);
        if ($job['checkpoints']['archive_resume_restarts']
            >= APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT) {
            if (isset($job['checkpoints']['archive_release_asset'])
                && application_update_stable_release_identity_valid(
                    $job['checkpoints']['archive_release_asset'],
                )) {
                throw new ApplicationUpdateFailure(
                    'Update archive source does not support resuming within the worker time limit.',
                    'range_incompatible',
                    [
                        'endpoint' => 'archive_asset',
                        'expected_bytes' => (int) (
                            $job['checkpoints']['archive_expected_bytes'] ?? 0
                        ),
                        'transferred_bytes' => $transferred,
                        'range_result' => 'repeated_restarted_200',
                        'validator_result' => 'not_honored',
                        'restart_reason' => 'restart_limit',
                    ],
                );
            }
            if (($job['operation'] ?? '') !== 'beta_install'
                && ($job['parameters']['distribution'] ?? '')
                    !== 'commit_snapshot') {
                $job['checkpoints']['archive_fallback_pending'] = true;
            }
            application_update_save_job($job);
        }
    }
    return false;
}

/**
 * Classify a failure in the legacy archive's metadata lookup.
 * @param Throwable $failure Gateway failure with its fixed HTTP or transport code.
 * @param string $endpoint Safe identifier for the metadata lookup that failed.
 * @return ApplicationUpdateFailure Redacted failure with the classified provider code.
 */
function application_update_archive_metadata_failure(
    Throwable $failure,
    string $endpoint,
): ApplicationUpdateFailure {
    $code = (int) $failure->getCode();
    $status = $code >= 400 && $code <= 599 ? $code : null;
    return new ApplicationUpdateFailure(
        'Pinned update release metadata is unavailable.',
        $status === 403 || $status === 429
            ? 'rate_limited'
            : ($status === null && $code > 0
                ? 'transport' : 'metadata_unavailable'),
        array_filter([
            'endpoint' => $endpoint,
            'http_status' => $status,
            'transport_code' => $status === null && $code > 0 ? $code : null,
        ], static fn(mixed $value): bool => $value !== null),
    );
}

/**
 * Select a published production archive for the same immutable source commit.
 *
 * Each invocation performs at most one GitHub metadata request. The release's
 * canonical tag must resolve to archive_commit, and its sole production.zip
 * asset must provide a SHA-256 digest and byte count. Only then may the old
 * partial source ZIP be discarded. A crash before publication repeats selection
 * against the same commit; it never combines two archives or changes the target.
 *
 * @param array{id:string,checkpoints:array{archive_commit?:string,archive_fallback_version?:string,archive_fallback_release?:array{version:string,sha256:string,bytes:int},archive_release_asset?:array{version:string,sha256:string,bytes:int},archive_fallback_pending?:bool,archive_url?:string,archive_etag?:string,archive_last_modified?:string,archive_expected_bytes?:int,archive_resume_restarts?:int}} $job Durable source and metadata checkpoints, updated by reference.
 * @param array{deadline:float,seconds:float} $budget Current worker deadline and duration.
 * @return bool Always false; a later slice downloads the selected archive.
 * @throws RuntimeException When metadata or exact-commit/digest binding is unavailable.
 */
function application_update_download_select_release(
    array &$job,
    array $budget,
): bool {
    $commit = (string) ($job['checkpoints']['archive_commit'] ?? '');
    if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1) {
        throw new RuntimeException('Update archive fallback requires a pinned commit.');
    }
    $timeout = application_update_remote_timeout_seconds(
        (float) $budget['deadline'], APPLICATION_UPDATE_COMMIT_LOOKUP_SECONDS,
    );
    if ($timeout <= 0) {
        return false;
    }
    $api = 'https://api.github.com/repos/'
        . \Gallery\Core\CMS_GITHUB_REPOSITORY;
    $version = (string) ($job['checkpoints']['archive_fallback_version'] ?? '');
    if ($version === '') {
        try {
            $response = cms_github_api_get(
                $api . '/contents/app/bootstrap.php?ref=' . $commit,
                $timeout,
                ['Accept: application/vnd.github.raw+json'],
                true,
            );
        } catch (Throwable $failure) {
            throw application_update_archive_metadata_failure(
                $failure,
                'legacy_commit_version',
            );
        }
        $version = application_update_version_from_bootstrap(
            (string) $response['body'],
        );
        if ($version === null) {
            throw new ApplicationUpdateFailure(
                'Pinned update archive version is unavailable.',
                'metadata_unavailable',
                ['endpoint' => 'legacy_commit_version'],
            );
        }
        $job['checkpoints']['archive_fallback_version'] = $version;
        application_update_save_job($job);
        return false;
    }
    if (application_update_normalize_version($version) !== $version) {
        throw new RuntimeException('Pinned update archive version is invalid.');
    }
    $tag = 'v_' . $version;
    $asset = $job['checkpoints']['archive_fallback_release'] ?? null;
    if (!is_array($asset)) {
        try {
            $response = cms_github_api_get(
                $api . '/releases/tags/' . $tag,
                $timeout,
                ['Accept: application/vnd.github+json'],
                true,
            );
        } catch (Throwable $failure) {
            throw application_update_archive_metadata_failure($failure, 'legacy_release_tag');
        }
        $release = json_decode((string) $response['body'], true);
        $assets = is_array($release['assets'] ?? null)
            ? array_values(array_filter(
                $release['assets'],
                static fn(mixed $entry): bool => is_array($entry)
                    && ($entry['name'] ?? '') === 'production.zip',
            )) : [];
        $candidate = $assets[0] ?? [];
        $digest = (string) ($candidate['digest'] ?? '');
        $expectedUrl = 'https://github.com/'
            . \Gallery\Core\CMS_GITHUB_REPOSITORY
            . '/releases/download/' . $tag . '/production.zip';
        if (($release['tag_name'] ?? '') !== $tag
            || ($release['draft'] ?? null) !== false
            || ($release['prerelease'] ?? null) !== false
            || count($assets) !== 1
            || ($candidate['browser_download_url'] ?? '') !== $expectedUrl
            || !is_int($candidate['size'] ?? null)
            || $candidate['size'] <= 0
            || preg_match('/^sha256:([a-f0-9]{64})$/D', $digest, $match) !== 1) {
            throw new ApplicationUpdateFailure(
                'Matching published update archive is unavailable.',
                'metadata_unavailable',
                ['endpoint' => 'legacy_release_tag'],
            );
        }
        $job['checkpoints']['archive_fallback_release'] = [
            'version' => $version,
            'sha256' => $match[1],
            'bytes' => $candidate['size'],
        ];
        application_update_save_job($job);
        return false;
    }
    try {
        $response = cms_github_api_get(
            $api . '/commits/' . $tag,
            $timeout,
            ['Accept: application/vnd.github+json'],
            true,
        );
    } catch (Throwable $failure) {
        throw application_update_archive_metadata_failure($failure, 'legacy_tag_commit');
    }
    $tagCommit = json_decode((string) $response['body'], true);
    if (($tagCommit['sha'] ?? '') !== $commit
        || ($asset['version'] ?? '') !== $version) {
        throw new RuntimeException('Published update archive belongs to a different commit.');
    }
    $archivePath = application_update_job_dir((string) $job['id'])
        . '/package.zip';
    if (is_file($archivePath) && !unlink($archivePath)) {
        throw new RuntimeException('Could not replace partial update archive.');
    }
    unset(
        $job['checkpoints']['archive_url'],
        $job['checkpoints']['archive_etag'],
        $job['checkpoints']['archive_last_modified'],
        $job['checkpoints']['archive_expected_bytes'],
    );
    $job['checkpoints']['archive_resume_restarts'] = 0;
    $job['checkpoints']['archive_release_asset'] = $asset;
    $job['checkpoints']['archive_fallback_pending'] = false;
    $job['progress'] = [
        'current' => 0, 'total' => $asset['bytes'],
        'message' => 'Downloading update package.',
        'unit' => 'bytes',
    ];
    application_update_save_job($job);
    return false;
}

/**
 * Recover the last committed prefix for a newly pinned stable package.
 *
 * @param array{id:string,checkpoints:array<string,mixed>} $job Durable stable job, updated by reference.
 * @param string $archivePath Absolute package archive path.
 * @return int Byte length of the trusted committed prefix.
 * @throws ApplicationUpdateFailure When an interrupted local commit cannot be recovered safely.
 * @throws RuntimeException When an existing archive cannot be measured.
 */
function application_update_download_recover_stable_partial(
    array &$job,
    string $archivePath,
): int {
    $slicePath = $archivePath . '.slice';
    $previousPath = $archivePath . '.previous';
    if (is_link($archivePath) || is_link($slicePath)
        || is_link($previousPath)) {
        throw new ApplicationUpdateFailure(
            'Update archive storage is redirected through a symbolic link.',
            'local_storage',
            ['endpoint' => 'archive_asset'],
        );
    }
    $pending = $job['checkpoints']['archive_commit_pending'] ?? null;
    if (is_array($pending)) {
        $baseBytes = max(0, (int) ($pending['base_bytes'] ?? 0));
        $mode = (string) ($pending['mode'] ?? '');
        if ($mode === 'append') {
            $size = application_update_download_size($archivePath);
            if ($size < $baseBytes) {
                if (is_file($archivePath) && !@unlink($archivePath)) {
                    throw new ApplicationUpdateFailure(
                        'Could not reset the damaged update archive prefix.',
                        'local_storage',
                        ['endpoint' => 'archive_asset'],
                    );
                }
                $baseBytes = 0;
                unset(
                    $job['checkpoints']['archive_etag'],
                    $job['checkpoints']['archive_last_modified'],
                );
                $job['checkpoints']['archive_last_range_result'] =
                    'local_prefix_reset';
            } elseif ($size > $baseBytes) {
                $handle = fopen($archivePath, 'c+b');
                if ($handle === false || !ftruncate($handle, $baseBytes)) {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                    throw new ApplicationUpdateFailure(
                        'Could not roll back an interrupted update append.',
                        'local_storage',
                        ['endpoint' => 'archive_asset'],
                    );
                }
                fflush($handle);
                if (function_exists('fsync')) {
                    fsync($handle);
                }
                fclose($handle);
            }
        } elseif ($mode === 'replace') {
            if (is_file($previousPath)) {
                if (is_file($archivePath) && !@unlink($archivePath)) {
                    throw new ApplicationUpdateFailure(
                        'Could not recover the previous update archive prefix.',
                        'local_storage',
                        ['endpoint' => 'archive_asset'],
                    );
                }
                if (!@rename($previousPath, $archivePath)) {
                    throw new ApplicationUpdateFailure(
                        'Could not restore the previous update archive prefix.',
                        'local_storage',
                        ['endpoint' => 'archive_asset'],
                    );
                }
            } elseif ($baseBytes === 0) {
                @unlink($archivePath);
            } elseif (application_update_download_size($archivePath) !== $baseBytes) {
                if (is_file($archivePath) && !@unlink($archivePath)) {
                    throw new ApplicationUpdateFailure(
                        'Could not reset the damaged update archive prefix.',
                        'local_storage',
                        ['endpoint' => 'archive_asset'],
                    );
                }
                $baseBytes = 0;
                unset(
                    $job['checkpoints']['archive_etag'],
                    $job['checkpoints']['archive_last_modified'],
                );
                $job['checkpoints']['archive_last_range_result'] =
                    'local_prefix_reset';
            }
        } elseif ($mode === 'reset') {
            @unlink($archivePath);
            @unlink($previousPath);
        } else {
            throw new ApplicationUpdateFailure(
                'Interrupted update archive journal is invalid.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        @unlink($previousPath);
        @unlink($slicePath);
        $restartIncrement = max(
            0,
            (int) ($pending['restart_increment'] ?? 0),
        );
        if ($restartIncrement > 0) {
            $job['checkpoints']['archive_resume_restarts'] =
                (int) ($job['checkpoints']['archive_resume_restarts'] ?? 0)
                + $restartIncrement;
            $job['checkpoints']['archive_last_range_result'] =
                (string) ($pending['range_result'] ?? 'interrupted_commit_rollback');
        }
        unset($job['checkpoints']['archive_commit_pending']);
        $job['checkpoints']['archive_prefix_bytes'] = $mode === 'reset'
            ? 0 : $baseBytes;
        if ($mode === 'reset') {
            unset(
                $job['checkpoints']['archive_etag'],
                $job['checkpoints']['archive_last_modified'],
            );
        }
        application_update_save_job($job);
    } else {
        @unlink($slicePath);
        @unlink($previousPath);
    }

    $size = application_update_download_size($archivePath);
    if (!array_key_exists('archive_prefix_bytes', $job['checkpoints'])) {
        if ($size > 0) {
            if (!@unlink($archivePath)) {
                throw new ApplicationUpdateFailure(
                    'Could not reset an uncheckpointed update archive prefix.',
                    'local_storage',
                    [
                        'endpoint' => 'archive_asset',
                        'transferred_bytes' => $size,
                        'restart_reason' => 'missing_prefix_receipt',
                    ],
                );
            }
            $size = 0;
            unset(
                $job['checkpoints']['archive_etag'],
                $job['checkpoints']['archive_last_modified'],
                $job['checkpoints']['archive_expected_bytes'],
            );
            $job['checkpoints']['archive_last_range_result'] =
                'uncheckpointed_prefix_discarded';
        }
        $job['checkpoints']['archive_prefix_bytes'] = $size;
        application_update_save_job($job);
    } elseif ($size !== (int) $job['checkpoints']['archive_prefix_bytes']) {
        $receiptBytes = (int) $job['checkpoints']['archive_prefix_bytes'];
        if ($size < $receiptBytes) {
            if (is_file($archivePath) && !@unlink($archivePath)) {
                throw new ApplicationUpdateFailure(
                    'Could not reset the damaged update archive prefix.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
            $size = 0;
            unset(
                $job['checkpoints']['archive_etag'],
                $job['checkpoints']['archive_last_modified'],
                $job['checkpoints']['archive_release_digest_verified'],
            );
            $job['checkpoints']['archive_last_range_result'] =
                'local_prefix_reset';
        } else {
            $handle = fopen($archivePath, 'c+b');
            if ($handle === false || !ftruncate($handle, $receiptBytes)) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                throw new ApplicationUpdateFailure(
                    'Could not discard uncommitted update archive bytes.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
            fflush($handle);
            if (function_exists('fsync')) {
                fsync($handle);
            }
            fclose($handle);
            $size = $receiptBytes;
            $job['checkpoints']['archive_last_range_result'] =
                'uncommitted_bytes_discarded';
        }
        $job['checkpoints']['archive_prefix_bytes'] = $size;
        $job['checkpoints']['archive_last_transferred_bytes'] = $size;
        unset($job['checkpoints']['archive_release_digest_verified']);
        application_update_save_job($job);
    }
    return $size;
}

/**
 * Atomically commit a validated stable response slice and its resume metadata.
 *
 * @param array{id:string,progress?:array<string,mixed>,checkpoints:array<string,mixed>} $job Durable stable job, updated by reference.
 * @param string $archivePath Final package path.
 * @param string $slicePath Isolated response-body sidecar.
 * @param int $baseBytes Committed prefix length before this response.
 * @param array{mode:string,expected_bytes:int,etag:string,last_modified:string,range_result:string,validator_result:string,restart_increment:int} $accepted Validated response metadata and commit mode.
 * @return int New committed prefix length.
 * @throws ApplicationUpdateFailure When local sidecar commit or state persistence fails.
 * @throws RuntimeException When a durable file size cannot be measured.
 */
function application_update_download_commit_stable_slice(
    array &$job,
    string $archivePath,
    string $slicePath,
    int $baseBytes,
    array $accepted,
): int {
    $previousPath = $archivePath . '.previous';
    if (is_link($archivePath) || is_link($slicePath)
        || is_link($previousPath)) {
        throw new ApplicationUpdateFailure(
            'Update archive storage contains an unsafe link.',
            'local_storage',
            ['endpoint' => 'archive_asset'],
        );
    }
    $mode = (string) $accepted['mode'];
    $sliceBytes = is_file($slicePath)
        ? application_update_download_size($slicePath) : 0;
    if (application_update_download_size($archivePath) !== $baseBytes) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive prefix changed before its response was committed.',
            'local_storage',
            [
                'endpoint' => 'archive_asset',
                'expected_bytes' => $baseBytes,
                'transferred_bytes' => application_update_download_size(
                    $archivePath,
                ),
            ],
        );
    }
    $newBytes = match ($mode) {
        'append' => $baseBytes + $sliceBytes,
        'replace' => $sliceBytes,
        'reset' => 0,
        default => -1,
    };
    if ($newBytes < 0 || $newBytes > (int) $accepted['expected_bytes']) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive commit length is outside its pinned bounds.',
            'local_storage',
            [
                'endpoint' => 'archive_asset',
                'expected_bytes' => (int) $accepted['expected_bytes'],
                'transferred_bytes' => $newBytes,
            ],
        );
    }

    $job['checkpoints']['archive_commit_pending'] = [
        'base_bytes' => $baseBytes,
        'mode' => $mode,
        'restart_increment' => (int) $accepted['restart_increment'],
        'range_result' => (string) $accepted['range_result'],
    ];
    application_update_save_job($job);
    if ($mode === 'append') {
        $slice = fopen($slicePath, 'rb');
        $archive = fopen($archivePath, 'ab');
        if ($slice === false || $archive === false) {
            if (is_resource($slice)) {
                fclose($slice);
            }
            if (is_resource($archive)) {
                fclose($archive);
            }
            throw new ApplicationUpdateFailure(
                'Could not append the validated update response.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        $copied = stream_copy_to_stream($slice, $archive);
        $durable = fflush($archive);
        if (function_exists('fsync')) {
            $durable = fsync($archive) && $durable;
        }
        fclose($slice);
        fclose($archive);
        if (!$durable || $copied === false || $copied !== $sliceBytes
            || application_update_download_size($archivePath) !== $newBytes) {
            throw new ApplicationUpdateFailure(
                'Could not durably append the validated update response.',
                'local_storage',
                [
                    'endpoint' => 'archive_asset',
                    'expected_bytes' => $newBytes,
                    'transferred_bytes' => application_update_download_size(
                        $archivePath,
                    ),
                ],
            );
        }
    } elseif ($mode === 'replace') {
        if (is_file($archivePath) && !@rename($archivePath, $previousPath)) {
            unset($job['checkpoints']['archive_commit_pending']);
            application_update_save_job($job);
            throw new ApplicationUpdateFailure(
                'Could not preserve the previous update archive prefix.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        if ($sliceBytes > 0 && !@rename($slicePath, $archivePath)) {
            if (is_file($previousPath)) {
                @rename($previousPath, $archivePath);
            }
            unset($job['checkpoints']['archive_commit_pending']);
            application_update_save_job($job);
            throw new ApplicationUpdateFailure(
                'Could not commit the replacement update response.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        if ($sliceBytes === 0) {
            if (is_file($archivePath) && !@unlink($archivePath)) {
                throw new ApplicationUpdateFailure(
                    'Could not reset the prior update archive prefix.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
            @unlink($slicePath);
        }
    } else {
        if (is_file($archivePath) && !@unlink($archivePath)) {
            throw new ApplicationUpdateFailure(
                'Could not reset the rejected update archive prefix.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        @unlink($slicePath);
    }

    $job['checkpoints']['archive_prefix_bytes'] = $newBytes;
    unset($job['checkpoints']['archive_release_digest_verified']);
    $job['checkpoints']['archive_expected_bytes'] =
        (int) $accepted['expected_bytes'];
    foreach ([
        'archive_etag' => (string) $accepted['etag'],
        'archive_last_modified' => (string) $accepted['last_modified'],
    ] as $key => $validator) {
        if ($validator !== '') {
            $job['checkpoints'][$key] = $validator;
        } elseif ($mode === 'replace' || $mode === 'reset') {
            unset($job['checkpoints'][$key]);
        }
    }
    $job['checkpoints']['archive_resume_restarts'] =
        (int) ($job['checkpoints']['archive_resume_restarts'] ?? 0)
        + (int) $accepted['restart_increment'];
    $job['checkpoints']['archive_no_progress'] = 0;
    $job['checkpoints']['archive_range_mismatches'] = 0;
    $job['checkpoints']['archive_last_range_result'] =
        (string) $accepted['range_result'];
    $job['checkpoints']['archive_last_validator_result'] =
        (string) $accepted['validator_result'];
    $job['checkpoints']['archive_last_transferred_bytes'] = $newBytes;
    $job['progress'] = [
        'current' => $newBytes,
        'total' => (int) $accepted['expected_bytes'],
        'message' => 'Downloading update package.',
        'unit' => 'bytes',
    ];
    unset($job['checkpoints']['archive_commit_pending']);
    application_update_save_job($job);
    @unlink($previousPath);
    @unlink($slicePath);
    return $newBytes;
}

/**
 * Record a bounded stable archive Range or validator mismatch.
 *
 * @param array{id:string,checkpoints:array<string,mixed>} $job Durable stable job, updated by reference.
 * @param int $status Observed HTTP response status.
 * @param int $offset Requested resume offset.
 * @param string $result Safe mismatch reason token.
 * @param string $validatorResult Safe validator result token.
 * @return bool False while another bounded attempt remains.
 * @throws ApplicationUpdateFailure After repeated invalid responses.
 */
function application_update_download_stable_range_mismatch(
    array &$job,
    int $status,
    int $offset,
    string $result,
    string $validatorResult,
): bool {
    $job['checkpoints']['archive_range_mismatches'] =
        (int) ($job['checkpoints']['archive_range_mismatches'] ?? 0) + 1;
    $job['checkpoints']['archive_last_range_result'] = $result;
    $job['checkpoints']['archive_last_validator_result'] = $validatorResult;
    application_update_save_job($job);
    if ($job['checkpoints']['archive_range_mismatches']
        >= APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT) {
        throw new ApplicationUpdateFailure(
            'Update archive repeatedly returned an invalid resume response.',
            'range_incompatible',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'expected_bytes' => (int) (
                    $job['checkpoints']['archive_expected_bytes'] ?? 0
                ),
                'transferred_bytes' => $offset,
                'range_result' => $result,
                'validator_result' => $validatorResult,
                'restart_reason' => 'range_mismatch_limit',
            ],
        );
    }
    return false;
}

/**
 * Validate and persist one stable release response without exposing its prefix to speculative writes.
 *
 * @param array{id:string,parameters:array<string,mixed>,checkpoints:array<string,mixed>,progress?:array<string,mixed>} $job Durable stable job, updated by reference.
 * @param string $archivePath Committed package path.
 * @param string $slicePath Isolated response body path.
 * @param int $offset Committed byte offset used for this request.
 * @param int $status Final HTTP status.
 * @param int|null $contentLength Response segment byte count, when declared.
 * @param int|null $rangeStart Content-Range start byte.
 * @param int|null $rangeEnd Content-Range end byte.
 * @param int|null $rangeTotal Content-Range representation length.
 * @param string $etag Response ETag validator.
 * @param string $lastModified Response Last-Modified validator.
 * @param string $requestedValidator Validator sent with If-Range.
 * @param bool $complete Whether the response body completed normally.
 * @param int $transportCode Native cURL error code or zero for stream transport.
 * @param string $retryAfter Raw Retry-After value, kept private to this function.
 * @param bool $redirectAllowed Whether every observed redirect target passed the HTTPS host policy.
 * @param string $effectiveHost Final response hostname, allowlisted before transfer acceptance.
 * @return bool True when the pinned package is complete; false when another slice may continue.
 * @throws ApplicationUpdateFailure On HTTP policy, package, integrity, local storage, or exhausted retry failures.
 * @throws RuntimeException When response-sidecar file size cannot be measured.
 */
function application_update_download_accept_stable_response(
    array &$job,
    string $archivePath,
    string $slicePath,
    int $offset,
    int $status,
    ?int $contentLength,
    ?int $rangeStart,
    ?int $rangeEnd,
    ?int $rangeTotal,
    string $etag,
    string $lastModified,
    string $requestedValidator,
    bool $complete,
    int $transportCode,
    string $retryAfter,
    bool $redirectAllowed,
    string $effectiveHost,
): bool {
    $asset = $job['checkpoints']['archive_release_asset'] ?? [];
    $expectedBytes = (int) ($asset['bytes'] ?? 0);
    $sliceBytes = application_update_download_size($slicePath);
    $allowedHosts = [
        'github.com',
        'codeload.github.com',
        'release-assets.githubusercontent.com',
        'objects.githubusercontent.com',
    ];
    $effectiveHost = strtolower($effectiveHost);
    if (!$redirectAllowed || !in_array($effectiveHost, $allowedHosts, true)) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive redirected to an untrusted host.',
            'identity_invalid',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'range_result' => 'redirect_rejected',
            ],
        );
    }
    if ($status === 416) {
        @unlink($slicePath);
        if ($offset === $expectedBytes
            && application_update_download_size($archivePath) === $expectedBytes) {
            $digest = hash_file('sha256', $archivePath);
            if ($digest !== false && hash_equals(
                (string) ($asset['sha256'] ?? ''), $digest,
            )) {
                $job['checkpoints']['archive_release_digest_verified'] = true;
                $job['checkpoints']['archive_last_range_result'] =
                    'range_416_complete';
                application_update_save_job($job);
                return true;
            }
            throw new ApplicationUpdateFailure(
                'Completed update archive failed SHA-256 verification.',
                'invalid_package',
                [
                    'endpoint' => 'archive_asset',
                    'http_status' => 416,
                    'expected_bytes' => $expectedBytes,
                    'transferred_bytes' => $offset,
                    'range_result' => 'complete_digest_mismatch',
                ],
            );
        }
        $newSize = application_update_download_commit_stable_slice(
            $job,
            $archivePath,
            $slicePath,
            $offset,
            [
                'mode' => 'reset',
                'expected_bytes' => $expectedBytes,
                'etag' => '',
                'last_modified' => '',
                'range_result' => 'range_416_restart',
                'validator_result' => 'not_applicable',
                'restart_increment' => 1,
            ],
        );
        if ($job['checkpoints']['archive_resume_restarts']
            >= APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT) {
            throw new ApplicationUpdateFailure(
                'Update archive repeatedly rejected its resume offset.',
                'range_incompatible',
                [
                    'endpoint' => 'archive_asset',
                    'http_status' => 416,
                    'expected_bytes' => $expectedBytes,
                    'transferred_bytes' => $newSize,
                    'range_result' => 'repeated_416',
                    'validator_result' => 'not_applicable',
                    'restart_reason' => 'range_not_satisfiable',
                ],
            );
        }
        return false;
    }
    if ($status >= 400) {
        @unlink($slicePath);
        $retryAfterAt = $retryAfter !== ''
            ? (ctype_digit($retryAfter)
                ? time() + (int) $retryAfter
                : (strtotime($retryAfter) ?: null))
            : null;
        throw new ApplicationUpdateFailure(
            'Update archive HTTP request failed.',
            $status === 403 || $status === 429
                ? 'rate_limited'
                : ($status === 404 ? 'metadata_unavailable' : 'transport'),
            array_filter([
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $offset,
                'range_result' => 'http_error',
                'validator_result' => $requestedValidator === ''
                    ? 'not_sent' : 'sent',
                'retry_after_at' => $retryAfterAt,
            ], static fn(mixed $value): bool => $value !== null),
        );
    }
    if ($status !== 200 && $status !== 206) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive returned an unsupported HTTP response.',
            'transport',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $offset,
                'range_result' => 'unsupported_status',
            ],
        );
    }

    if ($status === 206) {
        $rangeValid = $rangeStart === $offset
            && $rangeEnd !== null
            && $rangeTotal === $expectedBytes
            && $rangeEnd >= $offset
            && $rangeEnd < $expectedBytes
            && $contentLength !== null
            && $rangeEnd - $rangeStart + 1 === $contentLength
            && $sliceBytes <= $contentLength;
        $responseMatchesValidator = $requestedValidator !== ''
            && ($etag === $requestedValidator
                || $lastModified === $requestedValidator);
        if (!$rangeValid) {
            @unlink($slicePath);
            return application_update_download_stable_range_mismatch(
                $job,
                $status,
                $offset,
                'invalid_content_range',
                'not_checked',
            );
        }
        if ($offset > 0 && !$responseMatchesValidator) {
            @unlink($slicePath);
            return application_update_download_stable_range_mismatch(
                $job,
                $status,
                $offset,
                'validator_mismatch',
                $requestedValidator === '' ? 'missing' : 'changed',
            );
        }
    } elseif ($contentLength !== null
        && $contentLength !== $expectedBytes) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive length does not match its release identity.',
            'invalid_package',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $sliceBytes,
                'range_result' => 'full_response_length_mismatch',
            ],
        );
    }

    if (!$complete && !in_array($transportCode, [0, 18, 28, 56], true)) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Update archive transfer stopped before a safe response boundary.',
            $transportCode === 23 ? 'local_storage' : 'transport',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'transport_code' => $transportCode,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $offset,
                'range_result' => 'body_incomplete',
                'validator_result' => $requestedValidator === ''
                    ? 'not_sent' : 'sent',
            ],
        );
    }

    $mode = $status === 206 ? 'append' : 'replace';
    $restartIncrement = $status === 200 && $offset > 0 ? 1 : 0;
    if ($complete && ($status === 200
        ? $sliceBytes !== $expectedBytes
        : $sliceBytes !== $contentLength)) {
        @unlink($slicePath);
        throw new ApplicationUpdateFailure(
            'Completed update archive has an unexpected byte count.',
            'invalid_package',
            [
                'endpoint' => 'archive_asset',
                'http_status' => $status,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $status === 200
                    ? $sliceBytes : $offset + $sliceBytes,
                'range_result' => 'complete_size_mismatch',
            ],
        );
    }
    if ($sliceBytes === 0 && !$complete) {
        @unlink($slicePath);
        if ($status === 200 && $offset > 0) {
            $nextSize = application_update_download_commit_stable_slice(
                $job,
                $archivePath,
                $slicePath,
                $offset,
                [
                    'mode' => 'replace',
                    'expected_bytes' => $expectedBytes,
                    'etag' => $etag,
                    'last_modified' => $lastModified,
                    'range_result' => 'restarted_200',
                    'validator_result' => 'changed_or_ignored',
                    'restart_increment' => 1,
                ],
            );
            if ($job['checkpoints']['archive_resume_restarts']
                >= APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT) {
                throw new ApplicationUpdateFailure(
                    'Update archive repeatedly ignored its resume request.',
                    'range_incompatible',
                    [
                        'endpoint' => 'archive_asset',
                        'http_status' => 200,
                        'expected_bytes' => $expectedBytes,
                        'transferred_bytes' => $nextSize,
                        'range_result' => 'repeated_restarted_200',
                        'restart_reason' => 'restart_limit',
                    ],
                );
            }
            return false;
        }
        $job['checkpoints']['archive_no_progress'] =
            (int) ($job['checkpoints']['archive_no_progress'] ?? 0) + 1;
        $job['checkpoints']['archive_expected_bytes'] = $expectedBytes;
        if ($etag !== '') {
            $job['checkpoints']['archive_etag'] = $etag;
        }
        if ($lastModified !== '') {
            $job['checkpoints']['archive_last_modified'] = $lastModified;
        }
        $job['checkpoints']['archive_last_range_result'] = 'no_progress';
        $job['checkpoints']['archive_last_transferred_bytes'] = $offset;
        $job['checkpoints']['archive_last_validator_result'] =
            $offset > 0 ? 'matched' : 'not_applicable';
        $job['progress'] = [
            'current' => $offset,
            'total' => $expectedBytes,
            'message' => 'Downloading update package.',
            'unit' => 'bytes',
        ];
        application_update_save_job($job);
        if ($job['checkpoints']['archive_no_progress']
            >= APPLICATION_UPDATE_DOWNLOAD_NO_PROGRESS_LIMIT) {
            throw new ApplicationUpdateFailure(
                'Update archive made no progress within the retry limit.',
                'transport',
                [
                    'endpoint' => 'archive_asset',
                    'http_status' => $status,
                    'expected_bytes' => $expectedBytes,
                    'transferred_bytes' => $offset,
                    'range_result' => 'no_progress',
                    'restart_reason' => 'no_progress_limit',
                ],
            );
        }
        return false;
    }

    $newSize = application_update_download_commit_stable_slice(
        $job,
        $archivePath,
        $slicePath,
        $offset,
        [
            'mode' => $mode,
            'expected_bytes' => $expectedBytes,
            'etag' => $etag,
            'last_modified' => $lastModified,
            'range_result' => $status === 206
                ? 'validated_206' : ($restartIncrement > 0
                    ? 'restarted_200' : 'full_200'),
            'validator_result' => $offset > 0
                ? ($status === 206 ? 'matched' : 'replaced')
                : 'not_applicable',
            'restart_increment' => $restartIncrement,
        ],
    );
    if ($newSize === $expectedBytes) {
        $digest = hash_file('sha256', $archivePath);
        if ($digest === false || !hash_equals(
            (string) ($asset['sha256'] ?? ''), $digest,
        )) {
            throw new ApplicationUpdateFailure(
                'Downloaded update archive failed SHA-256 verification.',
                'invalid_package',
                [
                    'endpoint' => 'archive_asset',
                    'http_status' => $status,
                    'expected_bytes' => $expectedBytes,
                    'transferred_bytes' => $newSize,
                    'range_result' => 'complete_digest_mismatch',
                ],
            );
        }
        $job['checkpoints']['archive_release_digest_verified'] = true;
        application_update_save_job($job);
        return true;
    }
    if ($restartIncrement > 0
        && $job['checkpoints']['archive_resume_restarts']
            >= APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT) {
        throw new ApplicationUpdateFailure(
            'Update archive repeatedly ignored its resume request.',
            'range_incompatible',
            [
                'endpoint' => 'archive_asset',
                'http_status' => 200,
                'expected_bytes' => $expectedBytes,
                'transferred_bytes' => $newSize,
                'range_result' => 'repeated_restarted_200',
                'restart_reason' => 'restart_limit',
            ],
        );
    }
    return false;
}

/**
 * Resolve a release storage redirect under the trusted HTTPS host policy.
 * @param string $location Provider Location header, kept in memory only.
 * @param string $origin Currently trusted request URL, for same-origin paths.
 * @return string|null Validated HTTPS URL or null for an untrusted target.
 */
function application_update_archive_redirect_url(string $location, string $origin): ?string
{
    if ($location === '' || str_contains($location, '\\')
        || preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
        return null;
    }
    if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
        $location = 'https://' . (string) parse_url($origin, PHP_URL_HOST) . $location;
    }
    $target = parse_url($location);
    if (!is_array($target) || strtolower((string) ($target['scheme'] ?? '')) !== 'https'
        || isset($target['user']) || isset($target['pass']) || isset($target['port'])
        || !in_array(strtolower((string) ($target['host'] ?? '')), [
            'github.com', 'codeload.github.com', 'release-assets.githubusercontent.com',
            'objects.githubusercontent.com',
        ], true)) {
        return null;
    }
    return $location;
}

/**
 * Open a stable response without delegating redirects to the PHP wrapper.
 * @param string $url Canonical release asset URL.
 * @param string $headers Range and validated representation headers.
 * @param float $deadline Absolute deadline shared by each hop and the body.
 * @return array{stream:resource,url:string} HTTP response and local-only final URL.
 * @throws ApplicationUpdateFailure When a redirect violates trust or the transport fails.
 */
function application_update_open_stable_archive_stream(
    string $url,
    string $headers,
    float $deadline,
): array {
    for ($hop = 0; $hop <= APPLICATION_UPDATE_DOWNLOAD_REDIRECT_LIMIT; $hop++) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            break;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET', 'timeout' => $remaining, 'header' => $headers,
                'follow_location' => 0, 'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new ApplicationUpdateFailure(
                'Stable update archive request could not be opened.',
                'transport', ['endpoint' => 'archive_asset'],
            );
        }
        $location = '';
        $status = 0;
        foreach ((array) (stream_get_meta_data($stream)['wrapper_data'] ?? []) as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/i', (string) $line, $match) === 1) {
                $status = (int) $match[1];
                $location = '';
            } elseif (stripos((string) $line, 'Location:') === 0) {
                $location = trim(substr((string) $line, strlen('Location:')));
            }
        }
        if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
            return ['stream' => $stream, 'url' => $url];
        }
        fclose($stream);
        $nextUrl = application_update_archive_redirect_url($location, $url);
        if ($nextUrl === null) {
            throw new ApplicationUpdateFailure(
                'Update archive redirected to an untrusted host.',
                'identity_invalid',
                ['endpoint' => 'archive_asset', 'http_status' => $status, 'range_result' => 'redirect_rejected'],
            );
        }
        $url = $nextUrl;
    }
    throw new ApplicationUpdateFailure(
        'Update archive redirects did not finish in the worker slice.',
        'transport', ['endpoint' => 'archive_asset', 'range_result' => 'redirect_limit'],
    );
}

/**
 * Stream a remote archive into the job workspace for a bounded amount of time.
 *
 * Stable release responses use a private sidecar until Range, validator, host,
 * and pinned length metadata pass. Accepted append slices are journaled before
 * writing to the durable prefix so a killed worker can roll back speculative bytes.
 *
 * @param array{id:string,operation:string,stage:string,trigger?:string,recovery_schema?:int,parameters:array{branch?:string,commit?:string,distribution?:string},checkpoints:array{archive_commit?:string,archive_url?:string,archive_etag?:string,archive_last_modified?:string,archive_expected_bytes?:int,archive_resume_restarts?:int,archive_fallback_pending?:bool,archive_fallback_version?:string,archive_fallback_release?:array{version:string,sha256:string,bytes:int},archive_release_asset?:array{version:string,tag?:string,commit?:string,release_id?:int,asset_id?:int,url?:string,sha256:string,bytes:int},archive_prefix_bytes?:int,archive_commit_pending?:array{base_bytes:int,mode:string,restart_increment?:int,range_result?:string},archive_release_digest_verified?:bool,archive_range_mismatches?:int,archive_last_range_result?:string,archive_last_validator_result?:string,archive_last_transferred_bytes?:int,archive_no_progress?:int}} $job Durable source identity and transfer checkpoints, updated by reference.
 * @param array{deadline:float,seconds:float} $budget Wall-clock worker deadline and duration.
 * @return bool True for a complete response; false for a pinned lookup or incomplete transfer.
 * @throws ApplicationUpdateFailure When a pinned stable transfer or local commit violates its safe retry policy.
 * @throws RuntimeException When a legacy source selection or transfer fails.
 */
function application_update_job_download_slice(array &$job, array $budget): bool
{
    if (!empty($job['checkpoints']['archive_fallback_pending'])) {
        if (in_array(
            (string) ($job['parameters']['distribution'] ?? ''),
            ['published_release', 'commit_snapshot'],
            true,
        )) {
            throw new RuntimeException(
                'This update distribution cannot use a source fallback.',
            );
        }
        return application_update_download_select_release($job, $budget);
    }
    $jobDir = application_update_job_dir((string) $job['id']);
    $archivePath = $jobDir . '/package.zip';
    $stableAsset = $job['checkpoints']['archive_release_asset'] ?? null;
    $newStableAsset = is_array($stableAsset)
        && application_update_stable_release_identity_valid($stableAsset);
    if (($job['parameters']['distribution'] ?? '') === 'published_release'
        && !$newStableAsset) {
        throw new ApplicationUpdateFailure(
            'Persisted stable release identity is incomplete.',
            'identity_invalid',
            ['endpoint' => 'archive_asset'],
        );
    }
    $offset = $newStableAsset
        ? application_update_download_recover_stable_partial($job, $archivePath)
        : application_update_download_size($archivePath);
    if (($job['recovery_schema'] ?? 0) === 1
        && ($job['operation'] ?? '') !== 'rollback'
        && empty($job['checkpoints']['archive_commit'])) {
        $branch = ($job['operation'] ?? '') === 'beta_install'
            ? (string) ($job['parameters']['commit'] ?? '')
            : (string) ($job['parameters']['branch'] ?? '');
        if (($job['operation'] ?? '') !== 'beta_install') {
            application_update_assert_allowed_branch($branch);
        }
        $timeout = application_update_remote_timeout_seconds(
            (float) $budget['deadline'], APPLICATION_UPDATE_COMMIT_LOOKUP_SECONDS,
        );
        if ($timeout <= 0) {
            return false;
        }
        $response = cms_github_api_get(
            'https://api.github.com/repos/' . \Gallery\Core\CMS_GITHUB_REPOSITORY
                . '/commits/' . rawurlencode($branch),
            $timeout,
            ['Accept: application/vnd.github+json'],
            true,
        );
        $payload = json_decode((string) $response['body'], true);
        $commit = (string) ($payload['sha'] ?? '');
        if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1) {
            throw new RuntimeException('Stable GitHub commit identity is unavailable.');
        }
        if (($job['operation'] ?? '') === 'beta_install') {
            $requestedCommit = strtolower(trim((string) (
                $job['parameters']['commit'] ?? ''
            )));
            if (preg_match('/^[a-f0-9]{7,40}$/D', $requestedCommit) !== 1
                || !str_starts_with($commit, $requestedCommit)) {
                throw new ApplicationUpdateFailure(
                    'Resolved beta commit does not match the requested commit prefix.',
                    'identity_invalid',
                    ['endpoint' => 'commit_snapshot'],
                );
            }
        }
        $job['checkpoints']['archive_commit'] = $commit;
        application_update_save_job($job);
        $excluded = json_decode(app_setting('application_update_failed_commits', '[]'), true);
        if (($job['trigger'] ?? '') === 'background' && ($job['operation'] ?? '') === 'stable_update'
            && is_array($excluded) && in_array($commit, $excluded, true)) {
            throw new RuntimeException('This previously failed update commit is quarantined.');
        }
        // Resolve and stream in different slices, preserving the I/O budget.
        return false;
    }
    $url = trim((string) ($job['checkpoints']['archive_url'] ?? ''));
    if ($url === '') {
        // Keep the same trusted archive URL across continuation requests. The
        // response validator below protects Range resume when a branch head moves.
        $url = application_update_job_archive_url($job);
        $job['checkpoints']['archive_url'] = $url;
        application_update_save_job($job);
    }
    if (
        !str_starts_with($url, 'https://codeload.github.com/')
        && !str_starts_with($url, 'https://github.com/')
    ) {
        if ($newStableAsset) {
            throw new ApplicationUpdateFailure(
                'Persisted stable archive URL is not trusted.',
                'identity_invalid',
                ['endpoint' => 'archive_asset'],
            );
        }
        throw new RuntimeException(
            'Persisted update archive source is not trusted.',
        );
    }
    if (!empty($job['checkpoints']['archive_commit'])
        && $url !== application_update_job_archive_url($job)) {
        if ($newStableAsset) {
            throw new ApplicationUpdateFailure(
                'Persisted stable archive URL changed from its pinned identity.',
                'identity_invalid',
                ['endpoint' => 'archive_asset'],
            );
        }
        throw new RuntimeException('Persisted update archive identity changed.');
    }

    if (($job['parameters']['distribution'] ?? '') === 'published_release'
        && !$newStableAsset) {
        throw new RuntimeException(
            'Persisted stable release identity is incomplete.',
        );
    }
    if ($newStableAsset) {
        $pinnedBytes = (int) $stableAsset['bytes'];
        if ($offset > $pinnedBytes) {
            throw new ApplicationUpdateFailure(
                'Update archive prefix exceeds its pinned release length.',
                'local_storage',
                [
                    'endpoint' => 'archive_asset',
                    'expected_bytes' => $pinnedBytes,
                    'transferred_bytes' => $offset,
                ],
            );
        }
    }

    // Keep each external I/O call below the normal worker slice.
    $remaining = max(
        2.0,
        (float) ($budget['deadline'] ?? (microtime(true) + 2.0))
            - microtime(true)
            - 0.75,
    );
    $ioTimeout = (int) max(2, min(7, floor($remaining)));

    if (function_exists('curl_init')) {
        $slicePath = $newStableAsset
            ? $archivePath . '.slice' : $archivePath;
        $handle = fopen(
            $slicePath,
            $newStableAsset ? 'xb' : ($offset > 0 ? 'ab' : 'wb'),
        );
        if ($handle === false) {
            if ($newStableAsset) {
                throw new ApplicationUpdateFailure(
                    'Could not open the stable update response sidecar.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
            throw new RuntimeException(
                'Could not open update archive destination.',
            );
        }
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($handle);
            if ($newStableAsset) {
                @unlink($slicePath);
                throw new ApplicationUpdateFailure(
                    'Could not initialize the stable update transport.',
                    'transport',
                    ['endpoint' => 'archive_asset'],
                );
            }
            throw new RuntimeException('Could not initialize update download.');
        }
        $responseStatus = 0;
        $contentLength = null;
        $contentRangeTotal = null;
        $contentRangeStart = null;
        $contentRangeEnd = null;
        $responseEtag = null;
        $responseLastModified = null;
        $responseRetryAfter = null;
        $redirectAllowed = true;
        $rangeHonored = $offset === 0;
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => APPLICATION_UPDATE_DOWNLOAD_REDIRECT_LIMIT,
            CURLOPT_CONNECTTIMEOUT => min(4, $ioTimeout),
            CURLOPT_TIMEOUT => $ioTimeout,
            CURLOPT_USERAGENT =>
                'PHP-Gallery-CMS/' . \Gallery\Core\cms_current_version(),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FILE => $handle,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FAILONERROR => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function (
                \CurlHandle $curlHandle,
                string $line,
            ) use (
                &$responseStatus,
                &$contentLength,
                &$contentRangeTotal,
                &$contentRangeStart,
                &$contentRangeEnd,
                &$responseEtag,
                &$responseLastModified,
                &$responseRetryAfter,
                &$redirectAllowed,
                &$rangeHonored,
                $newStableAsset,
                $offset,
                $url,
                $handle,
            ): int {
                $length = strlen($line);
                if (
                    preg_match('/^HTTP\/\S+\s+(\d+)/i', trim($line), $match)
                    === 1
                ) {
                    $responseStatus = (int) $match[1];
                    $contentLength = null;
                    $contentRangeTotal = null;
                    $contentRangeStart = null;
                    $contentRangeEnd = null;
                    $responseEtag = null;
                    $responseLastModified = null;
                    $responseRetryAfter = null;
                    if ($newStableAsset) {
                        ftruncate($handle, 0);
                        rewind($handle);
                    }
                    if ($offset > 0 && $responseStatus === 200) {
                        // If-Range or the origin rejected the partial snapshot. Restart
                        // safely instead of appending bytes from a changed branch head.
                        ftruncate($handle, 0);
                        rewind($handle);
                        $rangeHonored = false;
                    }
                } elseif (stripos($line, 'Content-Range:') === 0) {
                    if (
                        preg_match(
                            '#^bytes\s+([0-9]+)-([0-9]+)/([0-9]+)$#i',
                            trim(substr($line, strlen('Content-Range:'))),
                            $rangeMatch,
                        )
                        === 1
                    ) {
                        $contentRangeStart = (int) $rangeMatch[1];
                        $contentRangeEnd = (int) $rangeMatch[2];
                        $contentRangeTotal = (int) $rangeMatch[3];
                        $rangeHonored = $offset > 0
                            && $contentRangeStart === $offset;
                    }
                } elseif (stripos($line, 'Content-Length:') === 0) {
                    $contentLength = (int) trim(substr(
                        $line,
                        strlen('Content-Length:'),
                    ));
                } elseif (stripos($line, 'ETag:') === 0) {
                    $responseEtag = trim(substr($line, strlen('ETag:')));
                } elseif (stripos($line, 'Last-Modified:') === 0) {
                    $responseLastModified = trim(substr(
                        $line,
                        strlen('Last-Modified:'),
                    ));
                } elseif (stripos($line, 'Retry-After:') === 0) {
                    $responseRetryAfter = trim(substr(
                        $line,
                        strlen('Retry-After:'),
                    ));
                } elseif (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, strlen('Location:')));
                    if (application_update_archive_redirect_url($location, $url) === null) {
                        $redirectAllowed = false;
                        return 0;
                    }
                }
                return $length;
            },
        ]);
        if ($offset > 0) {
            $ifRange = trim(
                (string) ($job['checkpoints']['archive_etag'] ?? ''),
            );
            if ($ifRange === '') {
                $ifRange = trim(
                    (string) (
                        $job['checkpoints']['archive_last_modified'] ?? ''
                    ),
                );
            }
            if ($ifRange !== '') {
                $requestedIfRange = $ifRange;
                curl_setopt($curl, CURLOPT_RANGE, $offset . '-');
                curl_setopt(
                    $curl,
                    CURLOPT_HTTPHEADER,
                    ['If-Range: ' . $ifRange],
                );
            } elseif (!$newStableAsset) {
                $requestedIfRange = '';
                curl_setopt($curl, CURLOPT_RANGE, $offset . '-');
            } else {
                $requestedIfRange = '';
            }
        } else {
            $requestedIfRange = '';
        }

        $ok = curl_exec($curl);
        $errno = curl_errno($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $effectiveHost = strtolower((string) parse_url(
            (string) curl_getinfo($curl, CURLINFO_EFFECTIVE_URL),
            PHP_URL_HOST,
        ));
        curl_close($curl);
        $sidecarFlushed = fflush($handle);
        if ($newStableAsset && function_exists('fsync')) {
            $sidecarFlushed = fsync($handle) && $sidecarFlushed;
        }
        fclose($handle);

        if ($newStableAsset) {
            if (!$sidecarFlushed) {
                @unlink($slicePath);
                throw new ApplicationUpdateFailure(
                    'Could not flush the stable update response sidecar.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
            return application_update_download_accept_stable_response(
                $job,
                $archivePath,
                $slicePath,
                $offset,
                $status,
                $contentLength,
                $contentRangeStart,
                $contentRangeEnd,
                $contentRangeTotal,
                (string) $responseEtag,
                (string) $responseLastModified,
                $requestedIfRange,
                $ok === true,
                $errno,
                (string) $responseRetryAfter,
                $redirectAllowed,
                $effectiveHost,
            );
        }

        if (!in_array($effectiveHost, [
            'github.com',
            'codeload.github.com',
            'release-assets.githubusercontent.com',
            'objects.githubusercontent.com',
        ], true)) {
            if ($offset > 0 && ($repair = fopen($archivePath, 'c+b')) !== false) {
                ftruncate($repair, $offset);
                fclose($repair);
            } elseif (is_file($archivePath)) {
                @unlink($archivePath);
            }
            throw new ApplicationUpdateFailure(
                'Update archive redirected to an untrusted host.',
                'identity_invalid',
                [
                    'endpoint' => 'legacy_archive',
                    'http_status' => $status,
                    'range_result' => 'redirect_rejected',
                ],
            );
        }

        $size = application_update_download_size($archivePath);
        $expectedBytes = $contentRangeTotal;
        if ($expectedBytes === null && $contentLength !== null) {
            $expectedBytes = $rangeHonored && $offset > 0
                ? $offset + $contentLength
                : $contentLength;
        }
        if ($responseEtag !== null && $responseEtag !== '') {
            $job['checkpoints']['archive_etag'] = $responseEtag;
        }
        if ($responseLastModified !== null && $responseLastModified !== '') {
            $job['checkpoints']['archive_last_modified'] =
                $responseLastModified;
        }
        if ($expectedBytes !== null && $expectedBytes > 0) {
            $job['checkpoints']['archive_expected_bytes'] = $expectedBytes;
        }
        $job['progress'] = [
            'current' => $size,
            'total' => (int) (
                $job['checkpoints']['archive_expected_bytes'] ?? 0
            ),
            'message' => 'Downloading update package.',
            'unit' => 'bytes',
        ];
        application_update_save_job($job);

        if ($status >= 400) {
            if ($offset > 0 && ($repair = fopen($archivePath, 'c+b')) !== false) {
                ftruncate($repair, $offset);
                fclose($repair);
            } elseif ($offset === 0 && is_file($archivePath)) {
                @unlink($archivePath);
            }
            $retryAfterAt = $responseRetryAfter !== null
                ? (ctype_digit($responseRetryAfter)
                    ? time() + (int) $responseRetryAfter
                    : (strtotime($responseRetryAfter) ?: null))
                : null;
            throw new ApplicationUpdateFailure(
                'Update archive HTTP request failed.',
                $status === 403 || $status === 429
                    ? 'rate_limited' : 'transport',
                array_filter([
                    'endpoint' => 'legacy_archive',
                    'http_status' => $status,
                    'expected_bytes' => null,
                    'transferred_bytes' => $size,
                    'range_result' => 'http_error',
                    'validator_result' => $requestedIfRange === ''
                        ? 'not_sent' : 'sent',
                    'retry_after_at' => $retryAfterAt,
                ], static fn(mixed $value): bool => $value !== null),
            );
        }
        if ($ok === true && in_array($status, [200, 206], true)) {
            $expected = (int) (
                $job['checkpoints']['archive_expected_bytes'] ?? 0
            );
            if ($expected > 0 && $size !== $expected) {
                throw new ApplicationUpdateFailure(
                    'Update archive download completed with an unexpected size.',
                    'invalid_package',
                    [
                        'endpoint' => 'legacy_archive',
                        'expected_bytes' => $expected,
                        'transferred_bytes' => $size,
                        'range_result' => 'complete_size_mismatch',
                        'validator_result' => $offset > 0
                            ? 'if_range_sent' : 'not_applicable',
                    ],
                );
            }
            $job['checkpoints']['archive_last_range_result'] =
                $status === 206 ? 'validated_206' : 'full_200';
            $job['checkpoints']['archive_last_validator_result'] =
                $offset > 0 ? 'if_range_sent' : 'not_applicable';
            application_update_save_job($job);
            return true;
        }
        if (in_array($errno, [
            CURLE_OPERATION_TIMEDOUT,
            CURLE_PARTIAL_FILE,
            CURLE_RECV_ERROR,
        ], true) && in_array($status, [200, 206], true)
            && ($size >= $offset || $status === 200)) {
            return application_update_download_incomplete(
                $job,
                $offset > 0 && $status === 200,
            );
        }
        throw new RuntimeException(
            'Update archive download failed before completion.',
        );
    }

    $headers =
        'User-Agent: PHP-Gallery-CMS/'
        . \Gallery\Core\cms_current_version()
        . "\r\nCache-Control: no-cache\r\n";
    $requestedIfRange = '';
    if ($offset > 0) {
        $ifRange = trim((string) ($job['checkpoints']['archive_etag'] ?? ''));
        if ($ifRange === '') {
            $ifRange = trim(
                (string) ($job['checkpoints']['archive_last_modified'] ?? ''),
            );
        }
        if ($ifRange !== '' || !$newStableAsset) {
            $headers .= 'Range: bytes=' . $offset . "-\r\n";
        }
        if ($ifRange !== '') {
            $requestedIfRange = $ifRange;
            $headers .= 'If-Range: ' . $ifRange . "\r\n";
        }
    }
    $responseUrl = $url;
    $transferDeadline = min((float) $budget['deadline'], microtime(true) + $ioTimeout);
    if ($newStableAsset) {
        $response = application_update_open_stable_archive_stream($url, $headers, $transferDeadline);
        $remote = $response['stream'];
        $responseUrl = $response['url'];
    } else {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET', 'timeout' => $ioTimeout, 'header' => $headers,
                'follow_location' => 1,
                'max_redirects' => APPLICATION_UPDATE_DOWNLOAD_REDIRECT_LIMIT,
                'ignore_errors' => true,
            ],
        ]);
        $remote = @fopen($url, 'rb', false, $context);
        if ($remote === false) {
            throw new RuntimeException('Update archive download could not be opened.');
        }
    }
    $metadata = stream_get_meta_data($remote);
    $effectiveHost = strtolower((string) parse_url(
        (string) ($metadata['uri'] ?? $responseUrl),
        PHP_URL_HOST,
    ));
    $status = 0;
    $contentLength = 0;
    $contentRangeTotal = 0;
    $contentRangeStart = null;
    $contentRangeEnd = null;
    $responseEtag = '';
    $responseLastModified = '';
    $responseRetryAfter = '';
    $redirectAllowed = true;
    $rangeHonored = $offset === 0;
    foreach ((array) ($metadata['wrapper_data'] ?? []) as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/i', (string) $line, $match) === 1) {
            $status = (int) $match[1];
            $contentLength = 0;
            $contentRangeTotal = 0;
            $responseEtag = '';
            $responseLastModified = '';
        } elseif (stripos((string) $line, 'Location:') === 0) {
            $location = trim(substr((string) $line, strlen('Location:')));
            $redirectScheme = strtolower((string) parse_url(
                $location,
                PHP_URL_SCHEME,
            ));
            $redirectHost = strtolower((string) parse_url(
                $location,
                PHP_URL_HOST,
            ));
            if (($redirectScheme !== '' && $redirectScheme !== 'https')
                || ($redirectHost !== '' && !in_array($redirectHost, [
                'github.com',
                'codeload.github.com',
                'release-assets.githubusercontent.com',
                'objects.githubusercontent.com',
                ], true))) {
                    $redirectAllowed = false;
            }
        } elseif (stripos((string) $line, 'Content-Range:') === 0) {
            if (
                preg_match(
                    '#^bytes\s+([0-9]+)-([0-9]+)/([0-9]+)$#i',
                    trim(substr((string) $line, strlen('Content-Range:'))),
                    $rangeMatch,
                )
                === 1
            ) {
                $contentRangeStart = (int) $rangeMatch[1];
                $contentRangeEnd = (int) $rangeMatch[2];
                $contentRangeTotal = (int) $rangeMatch[3];
                $rangeHonored = $offset > 0
                    && $contentRangeStart === $offset;
            }
        } elseif (stripos((string) $line, 'Content-Length:') === 0) {
            $contentLength = (int) trim(substr(
                (string) $line,
                strlen('Content-Length:'),
            ));
        } elseif (stripos((string) $line, 'ETag:') === 0) {
            $responseEtag = trim(substr((string) $line, strlen('ETag:')));
        } elseif (stripos((string) $line, 'Last-Modified:') === 0) {
            $responseLastModified = trim(substr(
                (string) $line,
                strlen('Last-Modified:'),
            ));
        } elseif (stripos((string) $line, 'Retry-After:') === 0) {
            $responseRetryAfter = trim(substr(
                (string) $line,
                strlen('Retry-After:'),
            ));
        }
    }
    if ($newStableAsset) {
        $allowedHosts = [
            'github.com',
            'codeload.github.com',
            'release-assets.githubusercontent.com',
            'objects.githubusercontent.com',
        ];
        if (!$redirectAllowed || !in_array($effectiveHost, $allowedHosts, true)) {
            fclose($remote);
            return application_update_download_accept_stable_response(
                $job,
                $archivePath,
                $archivePath . '.slice',
                $offset,
                $status,
                $contentLength > 0 ? $contentLength : null,
                $contentRangeStart,
                $contentRangeEnd,
                $contentRangeTotal > 0 ? $contentRangeTotal : null,
                $responseEtag,
                $responseLastModified,
                $requestedIfRange,
                false,
                0,
                $responseRetryAfter,
                false,
                $effectiveHost,
            );
        }
        if (!in_array($status, [200, 206], true)) {
            fclose($remote);
            return application_update_download_accept_stable_response(
                $job,
                $archivePath,
                $archivePath . '.slice',
                $offset,
                $status,
                $contentLength > 0 ? $contentLength : null,
                $contentRangeStart,
                $contentRangeEnd,
                $contentRangeTotal > 0 ? $contentRangeTotal : null,
                $responseEtag,
                $responseLastModified,
                $requestedIfRange,
                false,
                0,
                $responseRetryAfter,
                true,
                $effectiveHost,
            );
        }
        $slicePath = $archivePath . '.slice';
        $local = fopen($slicePath, 'xb');
        if ($local === false) {
            fclose($remote);
            throw new ApplicationUpdateFailure(
                'Could not open the stable update response sidecar.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        $complete = false;
        $transportCode = 0;
        while (($remaining = $transferDeadline - microtime(true)) > 0
            && application_update_budget_allows($budget, 0.6)) {
            $seconds = (int) $remaining;
            // Convert the fractional seconds to the stream API's microseconds.
            @stream_set_timeout($remote, $seconds, (int) (($remaining - $seconds) * 1_000_000));
            $chunk = fread($remote, 1024 * 256);
            if ($chunk === false) {
                $transportCode = 56;
                break;
            }
            if ($chunk === '') {
                if (feof($remote)) {
                    $complete = true;
                }
                break;
            }
            if (fwrite($local, $chunk) !== strlen($chunk)) {
                fclose($local);
                fclose($remote);
                @unlink($slicePath);
                throw new ApplicationUpdateFailure(
                    'Could not write the stable update response sidecar.',
                    'local_storage',
                    ['endpoint' => 'archive_asset'],
                );
            }
        }
        $sidecarFlushed = fflush($local);
        if (function_exists('fsync')) {
            $sidecarFlushed = fsync($local) && $sidecarFlushed;
        }
        fclose($local);
        fclose($remote);
        if (!$sidecarFlushed) {
            @unlink($slicePath);
            throw new ApplicationUpdateFailure(
                'Could not flush the stable update response sidecar.',
                'local_storage',
                ['endpoint' => 'archive_asset'],
            );
        }
        return application_update_download_accept_stable_response(
            $job,
            $archivePath,
            $slicePath,
            $offset,
            $status,
            $contentLength > 0 ? $contentLength : null,
            $contentRangeStart,
            $contentRangeEnd,
            $contentRangeTotal > 0 ? $contentRangeTotal : null,
            $responseEtag,
            $responseLastModified,
            $requestedIfRange,
            $complete,
            $transportCode,
            $responseRetryAfter,
            true,
            $effectiveHost,
        );
    }
    if (!$redirectAllowed || !in_array($effectiveHost, [
        'github.com',
        'codeload.github.com',
        'release-assets.githubusercontent.com',
        'objects.githubusercontent.com',
    ], true)) {
        fclose($remote);
        throw new ApplicationUpdateFailure(
            'Update archive redirected to an untrusted host.',
            'identity_invalid',
            [
                'endpoint' => 'legacy_archive',
                'http_status' => $status,
                'range_result' => 'redirect_rejected',
            ],
        );
    }
    if (!in_array($status, [200, 206], true)) {
        fclose($remote);
        $retryAfterAt = $responseRetryAfter !== ''
            ? (ctype_digit($responseRetryAfter)
                ? time() + (int) $responseRetryAfter
                : (strtotime($responseRetryAfter) ?: null))
            : null;
        throw new ApplicationUpdateFailure(
            'Update archive HTTP request failed.',
            $status === 403 || $status === 429
                ? 'rate_limited' : 'transport',
            array_filter([
                'endpoint' => 'legacy_archive',
                'http_status' => $status,
                'expected_bytes' => null,
                'transferred_bytes' => $offset,
                'range_result' => $status === 416
                    ? 'range_not_satisfiable' : 'http_error',
                'validator_result' => 'not_checked',
                'retry_after_at' => $retryAfterAt,
            ], static fn(mixed $value): bool => $value !== null),
        );
    }

    $restarted = $offset > 0 && !$rangeHonored;
    $local = fopen($archivePath, $offset > 0 && $rangeHonored ? 'ab' : 'wb');
    if ($local === false) {
        fclose($remote);
        throw new RuntimeException(
            'Could not open update archive destination.',
        );
    }
    if ($offset > 0 && !$rangeHonored) {
        $offset = 0;
    }

    $complete = false;
    while (application_update_budget_allows($budget, 0.6)) {
        $chunk = fread($remote, 1024 * 256);
        if ($chunk === false) {
            break;
        }
        if ($chunk === '') {
            if (feof($remote)) {
                $complete = true;
            }
            break;
        }
        if (fwrite($local, $chunk) !== strlen($chunk)) {
            fclose($local);
            fclose($remote);
            throw new RuntimeException('Could not write update archive chunk.');
        }
    }
    fflush($local);
    fclose($local);
    fclose($remote);

    $size = application_update_download_size($archivePath);
    if ($responseEtag !== '') {
        $job['checkpoints']['archive_etag'] = $responseEtag;
    }
    if ($responseLastModified !== '') {
        $job['checkpoints']['archive_last_modified'] = $responseLastModified;
    }
    $expectedBytes = $contentRangeTotal > 0
        ? $contentRangeTotal
        : ($contentLength > 0 ? $offset + $contentLength : 0);
    if ($expectedBytes > 0) {
        $job['checkpoints']['archive_expected_bytes'] = $expectedBytes;
    }
    $job['progress'] = [
        'current' => $size,
        'total' => (int) ($job['checkpoints']['archive_expected_bytes'] ?? 0),
        'message' => 'Downloading update package.',
        'unit' => 'bytes',
    ];
    application_update_save_job($job);
    if ($complete) {
        $expected = (int) ($job['checkpoints']['archive_expected_bytes'] ?? 0);
        if ($expected > 0 && $size !== $expected) {
            throw new ApplicationUpdateFailure(
                'Update archive download completed with an unexpected size.',
                'invalid_package',
                [
                    'endpoint' => 'legacy_archive',
                    'expected_bytes' => $expected,
                    'transferred_bytes' => $size,
                    'range_result' => 'complete_size_mismatch',
                    'validator_result' => $offset > 0
                        ? 'if_range_sent' : 'not_applicable',
                ],
            );
        }
    }
    if ($complete) {
        return true;
    }
    return application_update_download_incomplete($job, $restarted);
}

/**
 * Normalize a ZIP entry path and reject traversal, absolute paths, and drive paths.
 *
 * @param string $entry ZIP entry name.
 * @return string Safe normalized relative path.
 */
function application_update_safe_zip_entry(string $entry): string
{
    $normalized = str_replace('\\', '/', $entry);
    $normalized = preg_replace('#/+#', '/', $normalized) ?? $normalized;
    if (
        $normalized === ''
        || str_starts_with($normalized, '/')
        || preg_match('/^[A-Za-z]:\//', $normalized)
    ) {
        throw new RuntimeException('Update archive contains an unsafe path.');
    }
    foreach (explode('/', trim($normalized, '/')) as $segment) {
        if ($segment === '..' || $segment === '.') {
            throw new RuntimeException(
                'Update archive contains an unsafe path.',
            );
        }
    }
    return $normalized;
}

/**
 * Return true when a ZIP entry is a Unix symbolic link.
 *
 * @param ZipArchive $zip Open archive.
 * @param int $index Entry index.
 * @return bool True when the archive metadata identifies a symlink.
 */
function application_update_zip_entry_is_symlink(
    ZipArchive $zip,
    int $index,
): bool {
    $opsys = 0;
    $attributes = 0;
    if (
        !method_exists($zip, 'getExternalAttributesIndex')
        || !$zip->getExternalAttributesIndex($index, $opsys, $attributes)
    ) {
        return false;
    }
    $mode = ($attributes >> 16) & 0xFFFF;
    return ($mode & 0170000) === 0120000;
}

/**
 * Validate archive structure in bounded batches before extraction starts.
 *
 * The ZIP directory itself can contain thousands of entries. Persisting the next
 * central-directory index prevents a deliberately large but still permitted
 * archive from turning validation into one long shared-hosting request.
 *
 * @param array{id:string,stage:string,checkpoints:array{archive_release_asset?:array{version:string,tag?:string,commit?:string,release_id?:int,asset_id?:int,url?:string,sha256:string,bytes:int},archive_release_digest_verified?:bool,archive_validate_index?:int,archive_uncompressed_bytes?:int,archive_entries?:int,extract_index?:int}} $job Archive identity and bounded validation cursor, updated by reference.
 * @param array{deadline:float,seconds:float}|null $budget Optional worker budget; null still caps one call by entry count.
 * @return bool True when every archive entry has been validated.
 */
function application_update_job_validate_archive(
    array &$job,
    ?array $budget = null,
): bool {
    $archivePath =
        application_update_job_dir((string) $job['id']) . '/package.zip';
    if (!is_file($archivePath) || filesize($archivePath) === 0) {
        throw new RuntimeException('Downloaded update archive is empty.');
    }
    $asset = $job['checkpoints']['archive_release_asset'] ?? null;
    if (is_array($asset)
        && empty($job['checkpoints']['archive_release_digest_verified'])) {
        if (application_update_download_size($archivePath) !== $asset['bytes']
            || !hash_equals($asset['sha256'],
                (string) hash_file('sha256', $archivePath))) {
            throw new RuntimeException('Published update archive failed SHA-256 verification.');
        }
        $job['checkpoints']['archive_release_digest_verified'] = true;
        application_update_save_job($job);
    }
    $zip = new ZipArchive();
    if ($zip->open($archivePath) !== true) {
        throw new RuntimeException(
            'Downloaded update archive could not be opened.',
        );
    }

    try {
        if ($zip->numFiles < 1 || $zip->numFiles > 20000) {
            throw new RuntimeException(
                'Downloaded update archive has an invalid entry count.',
            );
        }

        $index = (int) ($job['checkpoints']['archive_validate_index'] ?? 0);
        $uncompressed = (int) (
            $job['checkpoints']['archive_uncompressed_bytes'] ?? 0
        );
        if ($index < 0 || $index > $zip->numFiles) {
            throw new RuntimeException(
                'Update archive validation checkpoint is invalid.',
            );
        }
        $processed = 0;
        while (
            $index < $zip->numFiles
            && $processed < 500
            && (
                $budget === null
                || application_update_budget_allows($budget, 0.7)
            )
        ) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat) || !isset($stat['name'])) {
                throw new RuntimeException(
                    'Downloaded update archive contains an unreadable entry.',
                );
            }
            application_update_safe_zip_entry((string) $stat['name']);
            if (application_update_zip_entry_is_symlink($zip, $index)) {
                throw new RuntimeException(
                    'Downloaded update archive contains unsupported symbolic links.',
                );
            }
            $size = max(0, (int) ($stat['size'] ?? 0));
            // Application releases should contain code/assets, not giant opaque blobs.
            // This cap also bounds the one-entry extraction unit on slow hosting.
            if ($size > (32 * 1024 * 1024)) {
                throw new RuntimeException(
                    'Downloaded update archive contains an oversized file.',
                );
            }
            $uncompressed += $size;
            if ($uncompressed > (512 * 1024 * 1024)) {
                throw new RuntimeException(
                    'Downloaded update archive expands beyond the safe size limit.',
                );
            }

            $index++;
            $processed++;
            $job['checkpoints']['archive_validate_index'] = $index;
            $job['checkpoints']['archive_uncompressed_bytes'] = $uncompressed;
            $job['progress'] = [
                'current' => $index,
                'total' => $zip->numFiles,
                'message' => 'Validating update package structure.',
                'unit' => 'entries',
            ];
            application_update_save_job($job);
        }

        if ($index >= $zip->numFiles) {
            $job['checkpoints']['archive_entries'] = $zip->numFiles;
            $job['checkpoints']['archive_uncompressed_bytes'] = $uncompressed;
            $job['checkpoints']['extract_index'] = (int) (
                $job['checkpoints']['extract_index'] ?? 0
            );
            $job['progress'] = [
                'current' => $zip->numFiles,
                'total' => $zip->numFiles,
                'message' => 'Update package structure validated.',
                'unit' => 'entries',
            ];
            application_update_save_job($job);
            return true;
        }

        return false;
    } finally {
        $zip->close();
    }
}

/**
 * Extract a bounded number of ZIP entries and checkpoint the next entry index.
 *
 * @param array{id:string,stage:string,...<string,mixed>} $job Durable update job state, updated by reference.
 * @param array{deadline:float,seconds:float,...<string,int|float|string>} $budget Worker time budget.
 * @return bool True when extraction completed.
 */
function application_update_job_extract_slice(array &$job, array $budget): bool
{
    $jobDir = application_update_job_dir((string) $job['id']);
    $archivePath = $jobDir . '/package.zip';
    $extractDir = $jobDir . '/extract';
    application_update_ensure_dir($extractDir);

    $zip = new ZipArchive();
    if ($zip->open($archivePath) !== true) {
        throw new RuntimeException(
            'Downloaded update archive could not be reopened for extraction.',
        );
    }
    $index = (int) ($job['checkpoints']['extract_index'] ?? 0);
    $processed = 0;
    try {
        while (
            $index < $zip->numFiles
            && $processed < 80
            && application_update_budget_allows($budget, 0.7)
        ) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat) || !isset($stat['name'])) {
                throw new RuntimeException(
                    'Downloaded update archive contains an unreadable entry.',
                );
            }
            $entry = application_update_safe_zip_entry((string) $stat['name']);
            $target =
                $extractDir
                . '/'
                . str_replace('/', DIRECTORY_SEPARATOR, $entry);
            if (str_ends_with($entry, '/')) {
                application_update_ensure_dir($target);
            } else {
                application_update_ensure_dir(dirname($target));
                $input = $zip->getStream((string) $stat['name']);
                if ($input === false) {
                    throw new RuntimeException(
                        'Could not read an update archive entry.',
                    );
                }
                $temporary = $target . '.part';
                $output = fopen($temporary, 'wb');
                if ($output === false) {
                    fclose($input);
                    throw new RuntimeException(
                        'Could not create an extracted update file.',
                    );
                }
                $copied = stream_copy_to_stream($input, $output);
                fclose($output);
                fclose($input);
                if (
                    $copied === false
                    || $copied !== (int) ($stat['size'] ?? $copied)
                ) {
                    @unlink($temporary);
                    throw new RuntimeException(
                        'Extracted update file failed size verification.',
                    );
                }
                if (!@rename($temporary, $target)) {
                    @unlink($temporary);
                    throw new RuntimeException(
                        'Could not commit an extracted update file.',
                    );
                }
            }
            $index++;
            $processed++;
            $job['checkpoints']['extract_index'] = $index;
            $job['progress'] = [
                'current' => $index,
                'total' => $zip->numFiles,
                'message' => 'Extracting update package.',
                'unit' => 'entries',
            ];
            application_update_save_job($job);
        }
    } finally {
        $zip->close();
    }
    return $index >= (int) ($job['checkpoints']['archive_entries'] ?? $index);
}

/**
 * Calculate the normalized-text SHA-256 used by app/core-manifest.json.
 *
 * Hashing is streamed so package verification does not need one PHP string as
 * large as the release file. CRLF/CR normalization matches the manifest generator,
 * including a UTF-8 BOM at the beginning of a file.
 *
 * @param string $path File path.
 * @return string Manifest-format hash.
 */
function application_update_manifest_hash(string $path): string
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        throw new RuntimeException(
            'Could not read an update file for integrity validation.',
        );
    }
    $context = hash_init('sha256');
    $first = true;
    $carryCarriageReturn = false;
    try {
        while (!feof($handle)) {
            $chunk = fread($handle, 1024 * 1024);
            if ($chunk === false) {
                throw new RuntimeException(
                    'Could not read an update file for integrity validation.',
                );
            }
            if ($chunk === '') {
                continue;
            }
            if ($first) {
                $first = false;
                if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
                    $chunk = substr($chunk, 3);
                }
            }
            if ($carryCarriageReturn) {
                $chunk = "\r" . $chunk;
                $carryCarriageReturn = false;
            }
            if ($chunk !== '' && str_ends_with($chunk, "\r")) {
                $chunk = substr($chunk, 0, -1);
                $carryCarriageReturn = true;
            }
            if ($chunk !== '') {
                hash_update($context, str_replace(
                    ["\r\n", "\r"],
                    "\n",
                    $chunk,
                ));
            }
        }
        if ($carryCarriageReturn) {
            hash_update($context, "\n");
        }
    } finally {
        fclose($handle);
    }
    return 'sha256:' . hash_final($context);
}

/**
 * Validate the extracted package before activation.
 *
 * Core-manifest verification is temporarily disabled for legacy persisted jobs.
 * Explicit Admin FTP/stable recovery treats manifest checks as diagnostics:
 * their failures become warnings and never stop forward installation.
 * The optional publisher sweep is disabled until explicitly re-enabled.
 * Independent runtime files and safe paths remain required.
 * Archive entry validation, source-root validation, updater-managed path
 * filtering, schema preflight, and
 * backup controls remain enforced by their owning stages.
 *
 * @param array{id:string,stage:string,...<string,mixed>} $job Durable update job state, updated by reference.
 * @param array{deadline:float,seconds:float,...<string,int|float|string>} $budget Worker time budget.
 * @return bool True when the package is ready for activation.
 */
function application_update_job_validate_package_slice(
    array &$job,
    array $budget,
): bool {
    $jobDir = application_update_job_dir((string) $job['id']);
    $manual = ($job['operation'] ?? '') === 'manual_deploy';
    $sourceRoot = $manual ? application_update_project_root()
        : application_update_extracted_root($jobDir . '/extract');
    $recovery = $manual || !empty($job['recovery_override']);
    application_update_assert_source_root($sourceRoot, $recovery, !$recovery);
    application_update_assert_online_package($sourceRoot);
    $job['checkpoints']['source_root'] = $sourceRoot;
    $assetIdentity = $job['checkpoints']['archive_release_asset'] ?? null;
    $verifiedStableAsset = is_array($assetIdentity)
        && application_update_stable_release_identity_valid($assetIdentity);
    $verifyPublisher = APPLICATION_UPDATE_PACKAGE_INTEGRITY_ENABLED
        || $verifiedStableAsset;
    $job['checkpoints']['publisher_integrity_disabled'] = !$verifyPublisher;

    $bootstrapVersion = application_update_version_from_local_bootstrap($sourceRoot
        . '/app/bootstrap.php');
    $job['checkpoints']['validated_version'] = $bootstrapVersion ?? '';
    if ($recovery) {
        try {
            if ($verifyPublisher && !is_file($sourceRoot . '/app/core-manifest.json')) {
                throw new RuntimeException('Recovery diagnostic manifest is missing.');
            }
            if ($verifyPublisher && !application_update_recovery_verify_package(
                $job, $sourceRoot, $budget, true,
            )) {
                return false;
            }
        } catch (Throwable $warning) {
            $safe = application_update_safe_error($warning);
            // Use the existing redaction owner for exception references. Only
            // the observed file presence becomes a reason, never raw host text.
            $reason = is_file($sourceRoot . '/app/core-manifest.json')
                ? 'invalid_or_inconsistent_manifest' : 'missing_manifest';
            $context = [
                'job_id' => $job['id'],
                'stage' => 'package_validate',
                'integrity_file' => 'app/core-manifest.json',
                'reason' => $reason,
                'reference' => $safe['reference'],
                'exception_class' => get_class($warning),
                'owner_file' => basename($warning->getFile()),
                'owner_line' => $warning->getLine(),
                'outcome' => 'continuing',
            ];
            $job['integrity_warnings']['app/core-manifest.json'] = $context;
            try {
                if (function_exists(__NAMESPACE__ . '\\admin_log_event')) {
                    admin_log_event(
                        'warning', 'update.recovery_validation_warning',
                        'Recovery validation reported a warning; installation continues.',
                        $context, ['category' => 'update', 'severity' => 'warning'],
                    );
                }
            } catch (Throwable) {
                // The saved warning survives unavailable host logging.
            }
        }
        // These observations cannot veto the explicit Admin overwrite intent.
        // Staging pins the actual selected bytes independently of this metadata.
        $job['checkpoints']['core_manifest_not_required'] = true;
        $job['progress'] = [
            'current' => 1, 'total' => 1,
            'message' => 'Recovery source accepted; diagnostic warnings do not stop installation.',
            'unit' => 'step',
        ];
        application_update_save_job($job);
        return true;
    }
    if ($verifiedStableAsset
        && (string) ($job['checkpoints']['validated_version'] ?? '')
            !== (string) $assetIdentity['version']) {
        throw new ApplicationUpdateFailure(
            'Downloaded stable package version does not match its release identity.',
            'invalid_package',
            [
                'endpoint' => 'archive_asset',
                'expected_bytes' => (int) $assetIdentity['bytes'],
                'range_result' => 'version_mismatch',
            ],
        );
    }

    if ((string) ($job['operation'] ?? '') === 'stable_update') {
        $validatedVersion = (string) $job['checkpoints']['validated_version'];
        if (
            $validatedVersion === ''
            || version_compare(
                $validatedVersion,
                \Gallery\Core\cms_current_version(),
                '<=',
            )
        ) {
            throw new RuntimeException(
                'No newer version is available in the downloaded stable package.',
            );
        }
        $targetVersion = application_update_normalize_version(
            (string) ($job['parameters']['target_version'] ?? ''),
        );
        if (
            $targetVersion !== null
            && version_compare($validatedVersion, $targetVersion, '<')
        ) {
            throw new RuntimeException(
                'Downloaded stable package is older than the version selected for this job.',
            );
        }
    }

    if ($verifyPublisher && ($verifiedStableAsset
        || ($job['recovery_schema'] ?? 0) === 1)
        && !application_update_recovery_verify_package($job, $sourceRoot, $budget)) {
        return false;
    }

    unset(
        $job['checkpoints']['manifest_files'],
        $job['checkpoints']['verify_index'],
    );
    $job['progress'] = [
        'current' => 1,
        'total' => 1,
        'message' => 'Package structure validated.',
        'unit' => 'step',
    ];
    application_update_save_job($job);
    return true;
}


// Recovery responsibilities stay with their existing updater domain owner.

/**
 * Fingerprint exact bytes outside the publisher's normalized text manifest.
 * @param string $path Existing validated regular file path.
 * @return string Private sha256-raw digest preserving binary and snapshot bytes.
 * @throws RuntimeException When the complete file cannot be read.
 */
function application_update_recovery_raw_hash(string $path): string
{
    $hash = hash_file('sha256', $path);
    if ($hash === false) {
        throw new RuntimeException('Recovery file bytes could not be verified.');
    }
    return 'sha256-raw:' . $hash;
}

/**
 * Verify a stored typed digest without normalizing binary or snapshot bytes.
 * @param string $expected Publisher normalized digest or private exact-byte digest.
 * @param string $path Existing safe regular file path.
 * @return bool True only for a valid digest type and matching complete bytes.
 */
function application_update_recovery_hash_matches(string $expected, string $path): bool
{
    if (preg_match('/^sha256-raw:[a-f0-9]{64}$/D', $expected) === 1) {
        return hash_equals($expected, application_update_recovery_raw_hash($path));
    }
    return preg_match('/^sha256:[a-f0-9]{64}$/D', $expected) === 1
        && hash_equals($expected, application_update_manifest_hash($path));
}

/**
 * Verify publisher-owned core coverage and pin other trusted package bytes.
 * @param array<string,mixed> $job Recovery job with durable verification cursor.
 * @param string $root Validated extracted package root.
 * @param array{deadline:float,seconds:float,...<string,int|float|string>} $budget Bounded worker opportunity.
 * @param bool $installedOverlay Whether declared files belong to explicit recovery, preserving extras and recording manifest differences as warnings.
 * @return bool True after every managed file is observed/pinned; false yields the cursor. Ordinary jobs reject differences; explicit recovery records warnings.
 * @throws RuntimeException On missing coverage, changed manifest or bad bytes.
 */
function application_update_recovery_verify_package(
    array &$job,
    string $root,
    array $budget,
    bool $installedOverlay = false,
): bool {
    $path = $root . '/app/core-manifest.json';
    $size = filesize($path);
    if ($size === false || $size > APPLICATION_UPDATE_RECOVERY_MANIFEST_BYTES) {
        throw new RuntimeException('Recovery package manifest is oversized or missing.');
    }
    $manifest = application_update_read_json($path);
    $identity = application_update_manifest_hash($path);
    $previous = (string) ($job['checkpoints']['recovery_manifest_identity'] ?? $identity);
    if ($identity !== $previous) {
        throw new RuntimeException('Recovery package manifest changed during verification. Restart the recovery.');
    }
    if (($manifest['algorithm'] ?? '') !== 'sha256'
        || ($manifest['hash_mode'] ?? '') !== 'normalized-text-sha256'
        || ($manifest['version'] ?? '') !== ($job['checkpoints']['validated_version'] ?? '')
        || !is_array($manifest['files'] ?? null)) {
        throw new RuntimeException('Recovery package manifest identity is invalid.');
    }
    $job['checkpoints']['recovery_manifest_identity'] = $identity;
    $files = application_update_release_files($root, $installedOverlay);
    $index = (int) ($job['checkpoints']['recovery_verify_index'] ?? 0);
    $processed = 0;
    while ($index < count($files)
        && $processed < APPLICATION_UPDATE_RECOVERY_VERIFY_FILES
        && application_update_budget_allows($budget, 0.7)) {
        $relative = $files[$index];
        // The manifest cannot contain a hash of its own final bytes.
        if ($relative !== 'app/core-manifest.json') {
            application_update_assert_safe_target($root, $relative);
            $core = \Gallery\Core\release_file_policy_is_integrity_path($relative);
            $expected = $core ? (string) ($manifest['files'][$relative] ?? '')
                : application_update_recovery_raw_hash($root . '/' . $relative);
            $actual = $core ? application_update_manifest_hash($root . '/' . $relative)
                : $expected;
            if (($core && preg_match('/^sha256:[a-f0-9]{64}$/D', $expected) !== 1)
                || !hash_equals($expected, $actual)) {
                $difference = new ApplicationUpdateFileIntegrityException(
                    $relative,
                    preg_match('/^sha256:[a-f0-9]{64}$/D', $expected) === 1 ? $expected : '',
                    $actual,
                );
                if (!$installedOverlay) {
                    throw $difference;
                }
                application_update_record_integrity_warning($job, $difference);
                // Explicit recovery installs the selected bytes; later staging
                // still pins those exact bytes instead of accepting a new change.
                $expected = application_update_recovery_raw_hash($root . '/' . $relative);
            }
            $job['checkpoints']['recovery_hashes'][$relative] = $expected;
        }
        $index++;
        $processed++;
    }
    $job['checkpoints']['recovery_verify_index'] = $index;
    $job['progress'] = [
        'current' => $index,
        'total' => count($files),
        'message' => 'Verifying package file integrity.',
        'unit' => 'files',
    ];
    application_update_save_job($job);
    return $index === count($files);
}
