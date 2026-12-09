<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/updater_download_transport_test.php
 * Module Type: Regression Test
 * Purpose: Exercise the actual downloader through confined HTTP boundaries.
 * Responsibilities:
 *   - Check fresh sizes, Range continuation, restarts and partial writes.
 *   - Bind production ZIP fallback to the original commit and asset digest.
 *   - Preserve committed stable prefixes across bad responses and worker crashes.
 *   - Keep all payloads and durable jobs in one disposable installation.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Identify the synthetic upstream used by the download transport fixture.
     * Type: string. Units: GitHub owner/repository slug.
     * Scope: this fixture's updater metadata and transport stubs.
     * Consumers: release metadata and asset URL construction.
     * Rationale: `fixture/gallery` keeps endpoint identities synthetic and
     * prevents requests from targeting a live repository.
     */
    const CMS_GITHUB_REPOSITORY = 'fixture/gallery';
    /**
     * Restrict transport scenarios to the fixture's single stable branch.
     * Type: list<string>. Units: branch names. Scope: this downloader fixture.
     * Consumers: updater branch admission and release lookup stubs.
     * Rationale: `['main']` covers stable asset selection without admitting
     * unmodeled branch policies.
     */
    const CMS_UPDATE_BRANCHES = ['main'];

    /** Return the installed fixture version. @return string Installed version. */
    function cms_current_version(): string
    {
        return '1.0.0';
    }
}

namespace Gallery\Services {
    /**
     * Select the stream fallback without disabling any native PHP functions.
     * @param string $name Native function queried by the updater.
     * @return bool Native availability, with cURL hidden in stream scenarios.
     */
    function function_exists(string $name): bool
    {
        return $name === 'curl_init' && $GLOBALS['download_transport'] === 'stream'
            ? false : \function_exists($name);
    }

    /**
     * Create a genuine cURL handle without opening a network connection.
     * @param string $url Trusted archive URL selected by the real downloader.
     * @return \CurlHandle Native handle used only to type-check header callbacks.
     */
    function curl_init(string $url): \CurlHandle
    {
        $GLOBALS['download_url'] = $url;
        $GLOBALS['download_options'] = [];
        return \curl_init();
    }

    /**
     * Capture the actual downloader's transport configuration.
     * @param \CurlHandle $handle Confined native handle, unused by this recorder.
     * @param array<int,bool|int|string|resource|\Closure> $options Native cURL options.
     * @return bool True after recording the complete option map.
     */
    function curl_setopt_array(\CurlHandle $handle, array $options): bool
    {
        $GLOBALS['download_options'] = $options;
        return true;
    }

    /**
     * Capture continuation-specific native options.
     * @param \CurlHandle $handle Confined native handle, unused by this recorder.
     * @param int $option Native Range or request-header option.
     * @param string|list<string> $value Range identity or conditional headers.
     * @return bool True after preserving the option.
     */
    function curl_setopt(\CurlHandle $handle, int $option, string|array $value): bool
    {
        $GLOBALS['download_options'][$option] = $value;
        return true;
    }

    /**
     * Deliver synthetic response headers and bytes to the actual output stream.
     * @param \CurlHandle $handle Native callback identity; no network is used.
     * @return bool Whether the synthetic HTTP response completed.
     */
    function curl_exec(\CurlHandle $handle): bool
    {
        $options = $GLOBALS['download_options'];
        foreach ($GLOBALS['download_headers'] as $line) {
            $options[CURLOPT_HEADERFUNCTION]($handle, $line . "\r\n");
        }
        \fwrite($options[CURLOPT_FILE], $GLOBALS['download_body']);
        return $GLOBALS['download_complete'];
    }

    /**
     * Supply the configured transport interruption.
     * @param \CurlHandle $handle Confined native handle, unused by this fixture.
     * @return int Zero for completion, or the native timeout error identity.
     */
    function curl_errno(\CurlHandle $handle): int
    {
        return $GLOBALS['download_complete'] ? 0 : CURLE_OPERATION_TIMEDOUT;
    }

    /**
     * Supply the response status observed by the transport.
     * @param \CurlHandle $handle Confined native handle, unused by this fixture.
     * @param int $option Requested native response-code field.
     * @return int|string Synthetic final status or effective URL.
     */
    function curl_getinfo(\CurlHandle $handle, int $option): int|string
    {
        if ($option === CURLINFO_EFFECTIVE_URL) {
            return (string) (
                $GLOBALS['download_effective_url']
                ?? $GLOBALS['download_url']
            );
        }
        \download_assert($option === CURLINFO_RESPONSE_CODE, 'Unexpected cURL field.');
        return $GLOBALS['download_status'];
    }

    /**
     * Leave disposal to the native handle's lifetime.
     * @param \CurlHandle $handle Confined native handle, unused by this fixture.
     * @return void No network or installation action occurs.
     */
    function curl_close(\CurlHandle $handle): void
    {
    }

    /**
     * Replace only remote opens with a private in-memory response stream.
     * @param string $path Remote trusted URL or actual disposable file path.
     * @param string $mode Native stream mode.
     * @param bool $useIncludePath Native include-path choice.
     * @param resource|null $context Native optional stream context.
     * @return resource|false Synthetic remote stream or native local result.
     */
    function fopen(
        string $path,
        string $mode,
        bool $useIncludePath = false,
        mixed $context = null,
    ): mixed {
        if (str_starts_with($path, 'https://')) {
            $GLOBALS['download_url'] = $path;
            $GLOBALS['download_context'] = \stream_context_get_options($context);
            $fixture = $GLOBALS['download_stream_responses'][$path] ?? null;
            if (is_array($fixture)) {
                $GLOBALS['download_stream_requests'][] = $path;
                $GLOBALS['download_headers'] = $fixture['headers'];
                $GLOBALS['download_body'] = $fixture['body'];
            }
            $remote = \fopen('php://temp', 'w+b');
            \fwrite($remote, $GLOBALS['download_body']);
            \rewind($remote);
            return $remote;
        }
        return \fopen($path, $mode, $useIncludePath, $context);
    }

    /**
     * Supply only the synthetic HTTP response headers.
     * @param resource $stream Synthetic remote response, unused by this fixture.
     * @return array{wrapper_data:list<string>} HTTP status and header lines.
     */
    function stream_get_meta_data(mixed $stream): array
    {
        return ['wrapper_data' => $GLOBALS['download_headers']];
    }

    /**
     * Distinguish an interrupted response from a completed remote EOF.
     * @param resource $stream Remote response whose native cursor reached EOF.
     * @return bool True only for a complete synthetic response at EOF.
     */
    function feof(mixed $stream): bool
    {
        return $GLOBALS['download_complete'] && \feof($stream);
    }

    /**
     * Inject a positive short local write in the stream fallback.
     * @param resource $stream Actual disposable archive destination.
     * @param string $bytes Requested response chunk.
     * @return int|false Native written byte count, optionally one byte short.
     */
    function fwrite(mixed $stream, string $bytes): int|false
    {
        if ($GLOBALS['download_short_write']) {
            return \fwrite($stream, substr($bytes, 0, -1));
        }
        return \fwrite($stream, $bytes);
    }

    /**
     * Serve one expected metadata endpoint without external HTTP.
     * @param string $url Actual immutable bootstrap, release or tag-commit URL.
     * @param int $timeoutSeconds Requested bounded network budget.
     * @param list<string> $headers Native provider media-type headers.
     * @param bool $strict Whether provider errors should throw.
     * @return array{body:string} Exact synthetic endpoint payload.
     */
    function cms_github_api_get(
        string $url,
        int $timeoutSeconds,
        array $headers,
        bool $strict,
    ): array {
        \download_assert($timeoutSeconds > 0 && $strict, 'Unbounded metadata request.');
        \download_assert(isset($GLOBALS['download_api'][$url]), 'Unexpected metadata URL.');
        $GLOBALS['download_api_calls'][] = $url;
        return ['body' => $GLOBALS['download_api'][$url]];
    }
}

namespace {
    require_once __DIR__ . '/../app/services/updates.php';

    use function Gallery\Services\application_update_create_job;
    use function Gallery\Services\application_update_archive_metadata_failure;
    use function Gallery\Services\application_update_download_select_release;
    use function Gallery\Services\application_update_extracted_root;
    use function Gallery\Services\application_update_job_dir;
    use function Gallery\Services\application_update_job_download_slice;
    use function Gallery\Services\application_update_job_validate_archive;
    use function Gallery\Services\application_update_load_job;
    use function Gallery\Services\application_update_remove_path;
    use function Gallery\Services\application_update_retry_job;
    use function Gallery\Services\application_update_save_job;
    use function Gallery\Services\application_update_time_budget;
    use const Gallery\Services\APPLICATION_UPDATE_CHAIN_SLICE_SECONDS;
    use const Gallery\Services\APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT;
    use const Gallery\Services\APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT;

    /**
     * Require one observable downloader postcondition.
     * @param bool $condition Expected transport or durable-state outcome.
     * @param string $message Fixture-authored failure description.
     * @return void Throws on a violated condition.
     */
    function download_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Configure one confined HTTP response.
     * @param int $status Protocol status: successful 200/206 or an adverse response.
     * @param list<string> $headers Response headers after the status line.
     * @param string $body Exact response bytes.
     * @param bool $complete Whether EOF/completion or timeout is observed.
     * @return void Replaces the transport response without changing job state.
     */
    function download_response(
        int $status,
        array $headers,
        string $body,
        bool $complete = true,
    ): void {
        $GLOBALS['download_status'] = $status;
        $GLOBALS['download_headers'] = array_merge(['HTTP/1.1 ' . $status], $headers);
        $GLOBALS['download_body'] = $body;
        $GLOBALS['download_complete'] = $complete;
    }

    if (!extension_loaded('curl')) {
        throw new RuntimeException('Downloader regression requires the hosted cURL extension.');
    }
    $root = sys_get_temp_dir() . '/gallery-download-' . bin2hex(random_bytes(6));
    /**
     * Confine downloader cache and job state to this invocation's temp tree.
     * Type: string. Units: absolute filesystem path.
     * Scope: this transport regression process.
     * Consumers: updater cache, job and lock path resolution.
     * Rationale: the unique `gallery-download-*` directory isolates payloads
     * and durable job state from the real installation and other test runs.
     */
    define('CACHE_LIFECYCLE_TEST_ROOT', $root);
    $GLOBALS['download_short_write'] = false;
    $GLOBALS['download_transport'] = 'curl';
    $GLOBALS['download_api_calls'] = [];
    $transportFailure = application_update_archive_metadata_failure(
        new RuntimeException('cURL timeout detail must remain private.', 28),
        'legacy_commit_version',
    );
    download_assert(
        $transportFailure->classification === 'transport'
            && $transportFailure->details === [
                'endpoint' => 'legacy_commit_version',
                'transport_code' => 28,
            ]
            && !str_contains($transportFailure->getMessage(), 'timeout detail'),
        'A numeric GitHub transport failure lost its safe retry evidence.',
    );
    foreach ([403, 429] as $status) {
        $rateFailure = application_update_archive_metadata_failure(
            new RuntimeException('Provider response detail.', $status),
            'legacy_release_tag',
        );
        download_assert(
            $rateFailure->classification === 'rate_limited'
                && $rateFailure->details === [
                    'endpoint' => 'legacy_release_tag',
                    'http_status' => $status,
                ],
            'A GitHub rate-limit status lost its retry category or safe status.',
        );
    }
    // Forty hexadecimal characters are the provider's full commit wire identity.
    $commit = str_repeat('a', 40);
    try {
        foreach (['curl', 'stream'] as $transport) {
            $GLOBALS['download_transport'] = $transport;
            $job = application_update_create_job('stable_update', ['branch' => 'main'], 'background');
            $job['checkpoints']['archive_commit'] = $commit;
            $path = application_update_job_dir($job['id']) . '/package.zip';
            $budget = application_update_time_budget(APPLICATION_UPDATE_CHAIN_SLICE_SECONDS);

            // A previously statted empty archive must expose new bytes immediately.
            file_put_contents($path, '');
            download_response(200, ['Content-Length: 6', 'ETag: "fixture"'], 'abc', false);
            download_assert(
                !application_update_job_download_slice($job, $budget),
                'Partial response completed.',
            );
            download_assert($job['progress']['current'] === 3, 'Stale first-slice file size.');

            // Three retained bytes plus bytes 3..5 form the six-byte payload.
            download_response(206, ['Content-Length: 3', 'Content-Range: bytes 3-5/6'], 'def');
            download_assert(
                application_update_job_download_slice($job, $budget),
                'Range completion failed.',
            );
            download_assert(
                file_get_contents($path) === 'abcdef',
                'Range payload was combined incorrectly.',
            );
            download_assert(
                $job['progress']['current'] === 6,
                'Resumed completion retained old size.',
            );
            $request = $transport === 'curl'
                ? implode(' ', $GLOBALS['download_options'][CURLOPT_HTTPHEADER])
                : $GLOBALS['download_context']['http']['header'];
            download_assert(
                str_contains($request, 'If-Range: "fixture"'),
                'Validator was omitted.',
            );

            // HTTP 200 replaces the old prefix; it must never append a full ZIP.
            download_response(200, ['Content-Length: 6'], 'UVWXYZ');
            download_assert(
                application_update_job_download_slice($job, $budget),
                'Full restart did not complete.',
            );
            download_assert(
                file_get_contents($path) === 'UVWXYZ',
                'Ignored Range appended duplicate bytes.',
            );

            // Repeated incomplete full responses must leave the normal chain.
            $job = application_update_create_job(
                'stable_update',
                ['branch' => 'main'],
                'background',
            );
            $job['checkpoints']['archive_commit'] = $commit;
            $path = application_update_job_dir($job['id']) . '/package.zip';
            download_response(200, ['Content-Length: 6'], 'abc', false);
            // Admit one initial full request before the named restart cap.
            for (
                $restart = 0;
                $restart < APPLICATION_UPDATE_DOWNLOAD_RESTART_LIMIT + 1;
                $restart++
            ) {
                application_update_job_download_slice($job, $budget);
                if (!empty($job['checkpoints']['archive_fallback_pending'])) {
                    break;
                }
            }
            download_assert(
                !empty($job['checkpoints']['archive_fallback_pending']),
                'Ignored Range loops forever.',
            );
            download_assert(
                !empty(application_update_load_job($job['id'])['checkpoints']['archive_fallback_pending']),
                'Fallback selection was not durable.',
            );
            $GLOBALS['download_fallback_job'] = $job;
        }

        $GLOBALS['download_short_write'] = true;
        $job = application_update_create_job('stable_update', ['branch' => 'main'], 'admin');
        $job['checkpoints']['archive_commit'] = $commit;
        download_response(200, ['Content-Length: 6'], 'abcdef');
        try {
            application_update_job_download_slice($job, $budget);
            throw new RuntimeException('Positive short write was accepted.');
        } catch (RuntimeException $error) {
            download_assert(
                $error->getMessage() === 'Could not write update archive chunk.',
                'Short write failed at the wrong boundary.',
            );
        }
        $GLOBALS['download_short_write'] = false;

        download_response(302, [], 'redirect body');
        try {
            application_update_job_download_slice($job, $budget);
            throw new RuntimeException('Unresolved redirect was accepted.');
        } catch (RuntimeException $error) {
            download_assert(
                $error->getMessage() === 'Update archive HTTP request failed.',
                'Redirect failed at the wrong boundary.',
            );
        }

        $job = $GLOBALS['download_fallback_job'];
        $path = application_update_job_dir($job['id']) . '/package.zip';
        $archive = new ZipArchive();
        $assetPath = $root . '/published.zip';
        download_assert(
            $archive->open($assetPath, ZipArchive::CREATE) === true,
            'Could not create private ZIP.',
        );
        $archive->addFromString('app/bootstrap.php', "<?php const CMS_VERSION = '1.1.0';");
        $archive->close();
        $asset = [
            'name' => 'production.zip',
            'browser_download_url' => 'https://github.com/fixture/gallery/releases/download/v_1.1.0/production.zip',
            'size' => filesize($assetPath),
            'digest' => 'sha256:' . hash_file('sha256', $assetPath),
        ];
        $release = ['tag_name' => 'v_1.1.0', 'draft' => false, 'prerelease' => false, 'assets' => [$asset]];
        $api = 'https://api.github.com/repos/fixture/gallery';
        $GLOBALS['download_api'] = [
            $api . '/contents/app/bootstrap.php?ref=' . $commit => "<?php const CMS_VERSION = '1.1.0';",
            $api . '/releases/tags/v_1.1.0' => json_encode($release, JSON_THROW_ON_ERROR),
            $api . '/commits/v_1.1.0' => json_encode(['sha' => $commit], JSON_THROW_ON_ERROR),
        ];
        $probe = $job;
        $probe['checkpoints']['archive_fallback_version'] = '1.1.0';
        $invalidReleases = [];
        $withoutDigest = $release;
        unset($withoutDigest['assets'][0]['digest']);
        $invalidReleases[] = $withoutDigest;
        $wrongUrl = $release;
        $wrongUrl['assets'][0]['browser_download_url'] = 'https://example.invalid/production.zip';
        $invalidReleases[] = $wrongUrl;
        $draft = $release;
        $draft['draft'] = true;
        $invalidReleases[] = $draft;
        $duplicates = $release;
        $duplicates['assets'][] = $asset;
        $invalidReleases[] = $duplicates;
        $prefix = file_get_contents($path);
        foreach ($invalidReleases as $invalidRelease) {
            $GLOBALS['download_api'][$api . '/releases/tags/v_1.1.0'] =
                json_encode($invalidRelease, JSON_THROW_ON_ERROR);
            try {
                application_update_download_select_release($probe, $budget);
                throw new RuntimeException('Unbound release metadata was accepted.');
            } catch (RuntimeException $error) {
                download_assert(
                    $error->getMessage() === 'Matching published update archive is unavailable.',
                    'Invalid release failed at the wrong boundary.',
                );
            }
            download_assert(
                file_get_contents($path) === $prefix,
                'Rejected release discarded source bytes.',
            );
        }
        $GLOBALS['download_api'][$api . '/releases/tags/v_1.1.0'] =
            json_encode($release, JSON_THROW_ON_ERROR);
        foreach (array_keys($GLOBALS['download_api']) as $expectedUrl) {
            $before = count($GLOBALS['download_api_calls']);
            application_update_job_download_slice($job, $budget);
            download_assert(
                count($GLOBALS['download_api_calls']) === $before + 1,
                'Metadata selection exceeded one request per slice.',
            );
            download_assert(
                end($GLOBALS['download_api_calls']) === $expectedUrl,
                'Fallback metadata order changed.',
            );
        }
        clearstatcache(true, $path);
        download_assert(!is_file($path), 'Source prefix survived asset selection.');
        download_assert(
            $job['checkpoints']['archive_commit'] === $commit,
            'Fallback changed the target commit.',
        );
        $payload = file_get_contents($assetPath);
        $identity = [
            'version' => '1.1.0',
            'tag' => 'v_1.1.0',
            'commit' => $commit,
            'release_id' => 741,
            'asset_id' => 742,
            'url' => $asset['browser_download_url'],
            'bytes' => strlen($payload),
            'sha256' => hash('sha256', $payload),
        ];
        // The midpoint is a structural split of this synthetic ZIP's bytes.
        $midpoint = intdiv(strlen($payload), 2);
        foreach (['curl', 'stream'] as $transport) {
            $GLOBALS['download_transport'] = $transport;
            $stableJob = application_update_create_job(
                'stable_update',
                ['branch' => 'main', 'distribution' => 'published_release'],
                'background',
            );
            $stableJob['checkpoints']['archive_commit'] = $commit;
            $stableJob['checkpoints']['archive_release_asset'] = $identity;
            $GLOBALS['download_api_calls'] = [];
            download_response(
                200,
                ['Content-Length: ' . strlen($payload), 'ETag: "stable-asset"'],
                substr($payload, 0, $midpoint),
                false,
            );
            download_assert(
                !application_update_job_download_slice($stableJob, $budget),
                'A partial pinned published release completed too early.',
            );
            download_response(206, [
                'Content-Length: ' . (strlen($payload) - $midpoint),
                'Content-Range: bytes ' . $midpoint . '-' . (strlen($payload) - 1)
                    . '/' . strlen($payload),
                'ETag: "stable-asset"',
            ], substr($payload, $midpoint));
            download_assert(
                application_update_job_download_slice($stableJob, $budget),
                'A pinned published release did not resume on its immutable byte range.',
            );
            download_assert(
                $GLOBALS['download_url'] === $identity['url']
                    && $stableJob['checkpoints']['archive_expected_bytes'] === strlen($payload)
                    && $GLOBALS['download_api_calls'] === [],
                'The ordinary stable transfer did not use only its pinned production asset.',
            );
            $request = $transport === 'curl'
                ? implode(' ', $GLOBALS['download_options'][CURLOPT_HTTPHEADER])
                : $GLOBALS['download_context']['http']['header'];
            download_assert(
                str_contains($request, 'If-Range: "stable-asset"'),
                'The published asset continuation omitted its immutable validator.',
            );
            download_assert(
                application_update_job_validate_archive($stableJob),
                'A valid resumed production asset failed archive validation.',
            );

            $rangeJob = application_update_create_job(
                'stable_update',
                ['branch' => 'main', 'distribution' => 'published_release'],
                'background',
            );
            $rangeJob['checkpoints']['archive_commit'] = $commit;
            $rangeJob['checkpoints']['archive_release_asset'] = $identity;
            download_response(
                200,
                ['Content-Length: ' . strlen($payload), 'ETag: "stable-asset"'],
                substr($payload, 0, $midpoint),
                false,
            );
            download_assert(
                !application_update_job_download_slice($rangeJob, $budget),
                'Malformed-range fixture did not create an interrupted prefix.',
            );
            download_response(206, [
                'Content-Length: ' . (strlen($payload) - $midpoint),
                'Content-Range: bytes ' . ($midpoint + 1) . '-'
                    . (strlen($payload) - 1) . '/' . strlen($payload),
                'ETag: "stable-asset"',
            ], substr($payload, $midpoint));
            $rangePath = application_update_job_dir($rangeJob['id'])
                . '/package.zip';
            $trustedPrefix = file_get_contents($rangePath);
            download_assert(
                !application_update_job_download_slice($rangeJob, $budget),
                'One invalid Content-Range should remain bounded and retryable.',
            );
            download_assert(
                file_get_contents($rangePath) === $trustedPrefix
                    && $rangeJob['checkpoints']['archive_range_mismatches'] === 1,
                'An invalid Content-Range changed the trusted prefix or lost its counter.',
            );
            for ($attempt = 1;
                $attempt < APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT;
                $attempt++) {
                download_response(206, [
                    'Content-Length: ' . (strlen($payload) - $midpoint),
                    'Content-Range: bytes ' . ($midpoint + 1) . '-'
                        . (strlen($payload) - 1) . '/' . strlen($payload),
                    'ETag: "stable-asset"',
                ], substr($payload, $midpoint));
                if ($attempt + 1 < APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT) {
                    download_assert(
                        !application_update_job_download_slice($rangeJob, $budget),
                        'A bounded repeated range mismatch failed too early.',
                    );
                    continue;
                }
                try {
                    application_update_job_download_slice($rangeJob, $budget);
                    throw new RuntimeException(
                        'Repeated invalid byte ranges were accepted.',
                    );
                } catch (RuntimeException $error) {
                    download_assert(
                        $error->getMessage()
                            === 'Update archive repeatedly returned an invalid resume response.',
                        'Repeated Content-Range mismatch failed at the wrong boundary.',
                    );
                }
            }
            clearstatcache(true, $rangePath);
            download_assert(
                file_get_contents($rangePath) === $trustedPrefix,
                'Repeated range rejection discarded or modified the trusted prefix.',
            );

            $validatorJob = application_update_create_job(
                'stable_update',
                ['branch' => 'main', 'distribution' => 'published_release'],
                'background',
            );
            $validatorJob['checkpoints']['archive_commit'] = $commit;
            $validatorJob['checkpoints']['archive_release_asset'] = $identity;
            download_response(
                200,
                ['Content-Length: ' . strlen($payload), 'ETag: "stable-asset"'],
                substr($payload, 0, $midpoint),
                false,
            );
            application_update_job_download_slice($validatorJob, $budget);
            download_response(206, [
                'Content-Length: ' . (strlen($payload) - $midpoint),
                'Content-Range: bytes ' . $midpoint . '-' . (strlen($payload) - 1)
                    . '/' . strlen($payload),
                'ETag: "changed-asset"',
            ], substr($payload, $midpoint));
            $validatorPath = application_update_job_dir($validatorJob['id'])
                . '/package.zip';
            $trustedValidatorPrefix = file_get_contents($validatorPath);
            download_assert(
                !application_update_job_download_slice($validatorJob, $budget),
                'One changed validator should remain bounded and retryable.',
            );
            download_assert(
                file_get_contents($validatorPath) === $trustedValidatorPrefix,
                'A changed validator altered the trusted prefix.',
            );
            for ($attempt = 1;
                $attempt < APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT;
                $attempt++) {
                download_response(206, [
                    'Content-Length: ' . (strlen($payload) - $midpoint),
                    'Content-Range: bytes ' . $midpoint . '-' . (strlen($payload) - 1)
                        . '/' . strlen($payload),
                    'ETag: "changed-asset"',
                ], substr($payload, $midpoint));
                if ($attempt + 1 < APPLICATION_UPDATE_DOWNLOAD_RANGE_MISMATCH_LIMIT) {
                    download_assert(
                        !application_update_job_download_slice($validatorJob, $budget),
                        'A bounded repeated validator mismatch failed too early.',
                    );
                    continue;
                }
                try {
                    application_update_job_download_slice($validatorJob, $budget);
                    throw new RuntimeException(
                        'A repeatedly changed validator was accepted.',
                    );
                } catch (RuntimeException $error) {
                    download_assert(
                        $error->getMessage()
                            === 'Update archive repeatedly returned an invalid resume response.',
                        'Repeated validator mismatch failed at the wrong boundary.',
                    );
                }
            }

            $durableJob = application_update_create_job(
                'stable_update',
                ['branch' => 'main', 'distribution' => 'published_release'],
                'background',
            );
            $durableJob['checkpoints']['archive_commit'] = $commit;
            $durableJob['checkpoints']['archive_release_asset'] = $identity;
            download_response(
                200,
                ['Content-Length: ' . strlen($payload), 'ETag: "stable-asset"'],
                substr($payload, 0, $midpoint),
                false,
            );
            application_update_job_download_slice($durableJob, $budget);
            $durablePath = application_update_job_dir($durableJob['id'])
                . '/package.zip';
            $durablePrefix = file_get_contents($durablePath);
            $durableValidator = $durableJob['checkpoints']['archive_etag'];
            $durableExpected = $durableJob['checkpoints']['archive_expected_bytes'];
            $durableProgress = $durableJob['progress'];
            file_put_contents($durablePath . '.slice', 'speculative-body');
            $durableJob['checkpoints']['archive_commit_pending'] = [
                'base_bytes' => $midpoint,
                'mode' => 'append',
                'restart_increment' => 0,
                'range_result' => 'validated_206',
            ];
            file_put_contents($durablePath, $durablePrefix . 'partial-append');
            application_update_save_job($durableJob);
            download_response(404, ['Content-Length: 15'], 'missing asset body');
            try {
                application_update_job_download_slice($durableJob, $budget);
                throw new RuntimeException('An HTTP 404 response was accepted.');
            } catch (RuntimeException $error) {
                download_assert(
                    $error->getMessage() === 'Update archive HTTP request failed.',
                    'A 404 failed at the wrong transport boundary.',
                );
                download_assert(
                    $error instanceof \Gallery\Services\ApplicationUpdateFailure
                        && $error->classification === 'metadata_unavailable',
                    'Pinned asset 404 lost its publication-aware failure class.',
                );
            }
            download_assert(
                file_get_contents($durablePath) === $durablePrefix
                    && !is_file($durablePath . '.slice')
                    && empty($durableJob['checkpoints']['archive_commit_pending'])
                    && $durableJob['checkpoints']['archive_etag'] === $durableValidator
                    && $durableJob['checkpoints']['archive_expected_bytes'] === $durableExpected
                    && $durableJob['progress'] === $durableProgress,
                'An interrupted append or HTTP error body changed committed bytes or accepted-response metadata.',
            );

            if ($transport === 'stream') {
                $streamRedirect = application_update_create_job(
                    'stable_update',
                    ['branch' => 'main', 'distribution' => 'published_release'],
                    'background',
                    '',
                    $identity,
                );
                $storedAsset = 'https://release-assets.githubusercontent.com/owned/asset?signature=fixture-secret';
                $GLOBALS['download_stream_requests'] = [];
                $GLOBALS['download_stream_responses'] = [
                    $identity['url'] => ['headers' => [
                        'HTTP/1.1 302 Found', 'Location: ' . $storedAsset,
                    ], 'body' => 'redirect body'],
                    $storedAsset => ['headers' => [
                        'HTTP/1.1 200 OK', 'Content-Length: ' . strlen($payload),
                        'ETag: "stable-asset"',
                    ], 'body' => $payload],
                ];
                download_response(302, [], '');
                download_assert(
                    application_update_job_download_slice($streamRedirect, $budget)
                        && $GLOBALS['download_stream_requests'] === [$identity['url'], $storedAsset]
                        && $GLOBALS['download_context']['http']['follow_location'] === 0
                        && !str_contains(json_encode($streamRedirect), 'fixture-secret'),
                    'Stream transport must follow a checked storage hop without retaining its signed URL.',
                );
                $streamDenied = application_update_create_job(
                    'stable_update',
                    ['branch' => 'main', 'distribution' => 'published_release'],
                    'background',
                    '',
                    $identity,
                );
                $GLOBALS['download_stream_requests'] = [];
                $GLOBALS['download_stream_responses'][$identity['url']]['headers'] = [
                    'HTTP/1.1 302 Found', 'Location: https://untrusted.invalid/asset?signature=fixture-secret',
                ];
                try {
                    application_update_job_download_slice($streamDenied, $budget);
                    throw new RuntimeException('An untrusted storage redirect was accepted.');
                } catch (\Gallery\Services\ApplicationUpdateFailure $error) {
                    download_assert(
                        $error->classification === 'identity_invalid'
                            && $GLOBALS['download_stream_requests'] === [$identity['url']]
                            && !str_contains(json_encode($error->details), 'fixture-secret'),
                        'An untrusted stream redirect must fail before another request.',
                    );
                } finally {
                    unset($GLOBALS['download_stream_responses'], $GLOBALS['download_stream_requests']);
                }
                $shortStableJob = application_update_create_job(
                    'stable_update',
                    ['branch' => 'main', 'distribution' => 'published_release'],
                    'background',
                );
                $shortStableJob['checkpoints']['archive_commit'] = $commit;
                $shortStableJob['checkpoints']['archive_release_asset'] = $identity;
                download_response(
                    200,
                    ['Content-Length: ' . strlen($payload), 'ETag: "stable-asset"'],
                    substr($payload, 0, $midpoint),
                    false,
                );
                application_update_job_download_slice($shortStableJob, $budget);
                $shortStablePath = application_update_job_dir($shortStableJob['id'])
                    . '/package.zip';
                $shortStablePrefix = file_get_contents($shortStablePath);
                $GLOBALS['download_short_write'] = true;
                download_response(206, [
                    'Content-Length: ' . (strlen($payload) - $midpoint),
                    'Content-Range: bytes ' . $midpoint . '-' . (strlen($payload) - 1)
                        . '/' . strlen($payload),
                    'ETag: "stable-asset"',
                ], substr($payload, $midpoint));
                try {
                    application_update_job_download_slice($shortStableJob, $budget);
                    throw new RuntimeException(
                        'A short stable sidecar write was accepted.',
                    );
                } catch (RuntimeException $error) {
                    download_assert(
                        $error instanceof \Gallery\Services\ApplicationUpdateFailure
                            && $error->classification === 'local_storage',
                        'Short stable sidecar write was not classified as local storage.',
                    );
                } finally {
                    $GLOBALS['download_short_write'] = false;
                }
                download_assert(
                    file_get_contents($shortStablePath) === $shortStablePrefix
                        && !is_file($shortStablePath . '.slice'),
                    'Short stable sidecar write changed or discarded the committed prefix.',
                );
            }
        }
        $GLOBALS['download_transport'] = 'curl';
        download_response(200, ['Content-Length: ' . $asset['size']], substr($payload, 0, $midpoint), false);
        download_assert(
            !application_update_job_download_slice($job, $budget),
            'Partial asset completed early.',
        );
        download_response(206, [
            'Content-Length: ' . ($asset['size'] - $midpoint),
            'Content-Range: bytes ' . $midpoint . '-' . ($asset['size'] - 1) . '/' . $asset['size'],
        ], substr($payload, $midpoint));
        download_assert(
            application_update_job_download_slice($job, $budget),
            'Published ZIP failed to resume.',
        );
        download_assert(
            $GLOBALS['download_url'] === $asset['browser_download_url'],
            'Unbound release URL was used.',
        );
        download_assert(
            application_update_job_validate_archive($job),
            'Valid published ZIP was refused.',
        );
        download_assert(
            !empty($job['checkpoints']['archive_release_digest_verified']),
            'Asset digest was not verified.',
        );

        unset($job['checkpoints']['archive_release_digest_verified']);
        file_put_contents($path, str_repeat('X', $asset['size']));
        try {
            application_update_job_validate_archive($job);
            throw new RuntimeException('Corrupt published ZIP was accepted.');
        } catch (RuntimeException $error) {
            download_assert(
                $error->getMessage() === 'Published update archive failed SHA-256 verification.',
                'Digest was not the refusal boundary.',
            );
        }

        $foreign = $GLOBALS['download_fallback_job'];
        $foreign['checkpoints']['archive_fallback_version'] = '1.1.0';
        $foreign['checkpoints']['archive_fallback_release'] = $job['checkpoints']['archive_release_asset'];
        $GLOBALS['download_api'][$api . '/commits/v_1.1.0'] = json_encode(['sha' => str_repeat('b', 40)], JSON_THROW_ON_ERROR);
        $originalPrefix = file_get_contents($path);
        try {
            application_update_download_select_release($foreign, $budget);
            throw new RuntimeException('Different release commit was accepted.');
        } catch (RuntimeException $error) {
            download_assert(
                $error->getMessage() === 'Published update archive belongs to a different commit.',
                'Wrong-commit refusal changed.',
            );
        }
        download_assert(
            file_get_contents($path) === $originalPrefix,
            'Unverified fallback deleted original evidence.',
        );

        $job['status'] = 'failed';
        $job['error'] = ['message' => 'Fixture transport failure', 'reference' => 'fixture', 'retryable' => true];
        application_update_save_job($job);
        application_update_retry_job($job['id']);
        $retried = application_update_load_job($job['id']);
        download_assert(
            $retried['checkpoints']['archive_commit'] === $commit,
            'Retry changed pinned commit.',
        );
        download_assert(
            $retried['checkpoints']['archive_release_asset']['version'] === '1.1.0'
                && $retried['checkpoints']['archive_release_asset']['sha256']
                    === hash_file('sha256', $assetPath)
                && $retried['checkpoints']['archive_release_asset']['bytes']
                    === filesize($assetPath)
                && !empty($retried['checkpoints']['archive_url'])
                && !array_key_exists(
                    'archive_release_digest_verified',
                    $retried['checkpoints'],
                ),
            'Retry discarded the immutable asset identity or trusted the corrupt local digest.',
        );

        \Gallery\Services\application_update_ensure_dir($root . '/flat/app');
        file_put_contents($root . '/flat/app/bootstrap.php', '<?php');
        download_assert(
            application_update_extracted_root($root . '/flat') === $root . '/flat',
            'Flat production ZIP root was lost.',
        );
        \Gallery\Services\application_update_ensure_dir($root . '/wrapped/repository/app');
        download_assert(
            application_update_extracted_root($root . '/wrapped') === $root . '/wrapped/repository',
            'Historical source ZIP root was lost.',
        );
        echo "Updater download transport tests passed.\n";
    } finally {
        application_update_remove_path($root);
    }
}
