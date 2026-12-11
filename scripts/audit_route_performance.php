<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_route_performance.php
 * Module Type: Audit Measurement Validation
 * Purpose: Validate route-lifecycle measurements and deterministic regression limits.
 * Responsibilities: Enforce route identity, outcome, include and memory contracts while observing wall time.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace PhpGallery\Audit;

require_once __DIR__ . '/cli_guard.php';
\gallery_guard_cli_entrypoint(__FILE__);

/**
 * Check that a route emitted its expected product content rather than a generic error page.
 *
 * @param string $body Captured response bytes from the actual application lifecycle.
 * @param array<string,mixed> $definition Registered response kind and stable page markers.
 * @return bool Whether the body satisfies the route's content contract; denial status is validated separately.
 */
function route_response_body_matches(string $body, array $definition): bool
{
    $kind = $definition['response_kind'] ?? null;
    if ($kind === 'denial') {
        return ($definition['expected_outcome'] ?? null) === 'denied';
    }
    if ($kind === 'robots') {
        return (
            preg_match(
                '~\AUser-agent: \*\r?\nAllow: /\r?\n(?:Disallow: [^\r\n]+\r?\n)+Sitemap: https?://[^\r\n]+/sitemap\.xml\r?\n?\z~D',
                $body,
            ) === 1
        );
    }
    if ($kind === 'image') {
        $image = @getimagesizefromstring($body);
        return (
            is_array($image)
                && ($image[0] ?? 0) > 0
                && ($image[1] ?? 0) > 0
                && in_array(
                    $image['mime'] ?? '',
                    [
                        'image/jpeg',
                        'image/png',
                        'image/webp',
                        'image/avif',
                        'image/gif',
                    ],
                    true,
                )
        );
    }
    $markers = $definition['response_markers'] ?? null;
    if (
        $kind !== 'html'
        || !is_array($markers)
        || !array_is_list($markers)
        || $markers === []
    ) {
        return false;
    }
    foreach ($markers as $marker) {
        if (
            !is_string($marker)
            || $marker === ''
            || !str_contains($body, $marker)
        ) {
            return false;
        }
    }
    return true;
}

/**
 * Validate one real request metric against its stable probe identity and deterministic limits.
 *
 * @param array<string,mixed> $metrics Decoded route-lifecycle measurement from an isolated child.
 * @param string $probeId Registered route probe identifier.
 * @param array<string,mixed> $limits Registered hard memory ceiling.
 * @return array<int,string> Schema or hard-ceiling problems; an empty array means valid.
 */
function route_metric_problems(
    array $metrics,
    string $probeId,
    array $limits,
): array {
    $definitions = require __DIR__ . '/audit_route_probe_registry.php';
    $definition = $definitions[$probeId] ?? null;
    if (!is_array($definition)) {
        return ['Unknown route performance probe identity.'];
    }

    $expectedUri = preg_quote((string) $definition['request_uri'], '~');
    $expectedUri = str_replace(
        ['\{gallery_path\}', '\{image_slug\}'],
        ['[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*', '[A-Za-z0-9_-]+'],
        $expectedUri,
    );
    $validUri =
        is_string($metrics['request_uri'] ?? null)
        && preg_match(
            '~^' . $expectedUri . '$~D',
            (string) $metrics['request_uri'],
        ) === 1;
    $paths = $metrics['included_paths'] ?? null;
    $pathProblems = [];
    if (!is_array($paths) || !array_is_list($paths)) {
        $pathProblems[] = 'included_paths must be a list.';
    } else {
        $allPathsAreStrings = count(array_filter(
            $paths,
            'is_string',
        )) === count($paths);
        if (
            $allPathsAreStrings
            && count(array_unique($paths, SORT_STRING)) !== count($paths)
        ) {
            $pathProblems[] = 'included_paths must not contain duplicates.';
        }
        foreach ($paths as $path) {
            if (
                !is_string($path)
                || str_contains($path, '..')
                || str_contains($path, '\\')
                || !(
                    str_starts_with($path, 'app/')
                    || in_array($path, ['public/index.php', 'index.php'], true)
                )
                || !str_ends_with(strtolower($path), '.php')
            ) {
                $pathProblems[] = 'included_paths contains a non-application PHP path.';
                break;
            }
        }
    }
    $loadedModules = $metrics['loaded_modules'] ?? null;
    if (
        !is_array($loadedModules)
        || !array_is_list($loadedModules)
        || count(array_filter($loadedModules, 'is_string')) !== count(
            $loadedModules,
        )
        || count(array_unique($loadedModules, SORT_STRING)) !== count(
            $loadedModules,
        )
        || !is_int($metrics['loaded_module_count'] ?? null)
        || $metrics['loaded_module_count'] < 1
        || $metrics['loaded_module_count'] !== count($loadedModules)
    ) {
        $pathProblems[] = 'loaded_modules must be a unique list matching loaded_module_count.';
    }

    $requiredSchema =
        ($metrics['schema_version'] ?? null) === 1
        && ($metrics['scope'] ?? null) === 'cms-run-route-lifecycle'
        && ($metrics['probe'] ?? null) === $probeId
        && ($metrics['route'] ?? null) === $definition['route']
        && ($metrics['expected_outcome'] ?? null)
            === $definition['expected_outcome']
        && ($metrics['actual_outcome'] ?? null)
            === $definition['expected_outcome']
        && ($metrics['auth_mode'] ?? null) === $definition['auth_mode']
        && $validUri
        && is_int($metrics['http_status'] ?? null)
        && $metrics['http_status'] >= 100
        && $metrics['http_status'] <= 599
        && is_int($metrics['included_php_files'] ?? null)
        && $metrics['included_php_files'] >= 1
        && is_array($paths)
        && count($paths) === $metrics['included_php_files']
        && is_array($loadedModules)
        && is_int($metrics['loaded_module_count'] ?? null)
        && $metrics['loaded_module_count'] >= 1
        && is_int($metrics['peak_memory_bytes'] ?? null)
        && $metrics['peak_memory_bytes'] > 0
        && (
            is_int($metrics['wall_ms'] ?? null)
            || is_float($metrics['wall_ms'] ?? null)
        )
        && is_finite((float) ($metrics['wall_ms'] ?? NAN))
        && (float) $metrics['wall_ms'] >= 0
        && is_string($metrics['php_version'] ?? null)
        && in_array($metrics['php_int_size'] ?? null, [4, 8], true)
        && is_int($metrics['response_body_bytes'] ?? null)
        && $metrics['response_body_bytes'] >= 0
        && (
            $definition['expected_outcome'] !== 'success'
            || $metrics['response_body_bytes'] > 0
        )
        && is_string($metrics['response_body_sha256'] ?? null)
        && preg_match(
            '/^[a-f0-9]{64}$/D',
            (string) $metrics['response_body_sha256'],
        ) === 1
        && ($metrics['response_contract_matches'] ?? null) === true
        && ($metrics['fatal_error'] ?? null) === false;
    if (!$requiredSchema || $pathProblems !== []) {
        return array_merge(
            ['Invalid route performance measurement schema or route outcome.'],
            $pathProblems,
        );
    }

    $statusMatchesOutcome = $definition['expected_outcome'] === 'success'
        ? $metrics['http_status'] >= 200 && $metrics['http_status'] < 300
        : in_array($metrics['http_status'], [302, 401, 403, 404], true);
    if (!$statusMatchesOutcome) {
        return ['HTTP status does not match the registered route outcome.'];
    }
    if (
        !is_int($limits['max_peak_memory_bytes'] ?? null)
        || $limits['max_peak_memory_bytes'] < 1
    ) {
        return ['Invalid route performance limits.'];
    }

    return $metrics['peak_memory_bytes'] > $limits['max_peak_memory_bytes']
        ? ['peak_memory_bytes=' . $metrics['peak_memory_bytes']
            . ' exceeds ' . $limits['max_peak_memory_bytes'] . '.']
        : [];
}

/**
 * Build same-run structural and resource deltas from immutable baseline samples.
 * @param array<string,array<string,mixed>> $candidateRoutes Candidate HTTP route evidence.
 * @param ?array<string,array<string,mixed>> $baselineRoutes Trusted P HTTP route evidence.
 * @param array<int,array<string,mixed>> $candidateCli Candidate isolated-process measurements.
 * @param ?array<int,array<string,mixed>> $baselineCli Trusted P isolated-process measurements.
 * @return array<string,array<string,mixed>> Per-route before/after comparison records.
 */
function route_performance_comparisons(
    array $candidateRoutes,
    ?array $baselineRoutes,
    array $candidateCli,
    ?array $baselineCli,
): array {
    if ($baselineRoutes === null || $baselineCli === null) {
        return [];
    }
    $candidateCliById = [];
    foreach ($candidateCli as $metric) {
        $candidateCliById[(string) ($metric['probe'] ?? '')] = $metric;
    }
    $baselineCliById = [];
    foreach ($baselineCli as $metric) {
        $baselineCliById[(string) ($metric['probe'] ?? '')] = $metric;
    }
    $comparisons = [];
    foreach ($candidateRoutes as $id => $candidate) {
        $baseline = $baselineRoutes[$id] ?? [];
        $candidateSample = $candidate['samples'][0] ?? [];
        $baselineSample = $baseline['samples'][0] ?? [];
        $candidatePaths = is_array($candidateSample['included_paths'] ?? null)
            ? $candidateSample['included_paths']
            : [];
        $baselinePaths = is_array($baselineSample['included_paths'] ?? null)
            ? $baselineSample['included_paths']
            : [];
        sort($candidatePaths, SORT_STRING);
        sort($baselinePaths, SORT_STRING);
        $candidateQueries = array_column(
            array_slice($candidate['samples'] ?? [], 1),
            'query_count',
        );
        $baselineQueries = array_column(
            array_slice($baseline['samples'] ?? [], 1),
            'query_count',
        );
        sort($candidateQueries, SORT_NUMERIC);
        sort($baselineQueries, SORT_NUMERIC);
        $comparisons[$id] = [
            'baseline_included_php_files' => count($baselinePaths),
            'candidate_included_php_files' => count($candidatePaths),
            'included_paths_added' => array_values(array_diff(
                $candidatePaths,
                $baselinePaths,
            )),
            'included_paths_removed' => array_values(array_diff(
                $baselinePaths,
                $candidatePaths,
            )),
            'baseline_peak_memory_bytes' => $baselineCliById[$id]['peak_memory_bytes'] ?? null,
            'candidate_peak_memory_bytes' => $candidateCliById[$id]['peak_memory_bytes'] ?? null,
            'baseline_query_count_median' => $baselineQueries[
                (int) floor(count($baselineQueries) / 2)
            ] ?? null,
            'candidate_query_count_median' => $candidateQueries[
                (int) floor(count($candidateQueries) / 2)
            ] ?? null,
            'baseline_wall_ms_median' => $baseline['wall_ms']['median'] ?? null,
            'candidate_wall_ms_median' => $candidate['wall_ms']['median'] ?? null,
            'baseline_bootstrap_ms' => $baselineSample['bootstrap_ms'] ?? null,
            'candidate_bootstrap_ms' => $candidateSample['bootstrap_ms'] ?? null,
            'wall_time_is_observational' => true,
        ];
    }
    return $comparisons;
}

/**
 * Capture one fresh source tree on the active database service.
 * @param string $sourceRoot Exact application source root copied into the fixture.
 * @param string $routerSource Candidate test-only router providing measurement hooks.
 * @param array<string,array<string,mixed>> $definitions Registered route workload.
 * @return array{capture:array{cli:list<array<string,mixed>>,http:array<string,array<string,mixed>>},database_version:string,database_counts:array<string,mixed>,setup_seconds:float,capture_seconds:float,total_seconds:float} Owned source-tree measurements and fixture identity.
 */
function route_performance_capture_owned_tree(
    string $sourceRoot,
    string $routerSource,
    array $definitions,
): array {
    require_once dirname(__DIR__)
        . '/tests/support/gallery_workflow_fixture.php';
    $fixture = new \GalleryWorkflow\Fixture($sourceRoot, getenv());
    $totalStarted = hrtime(true);
    try {
        $setupStarted = hrtime(true);
        $fixture->start([], $routerSource);
        $setupSeconds = (hrtime(true) - $setupStarted) / 1e9;
        $database = \GalleryWorkflow\fixtureDatabase(
            $fixture->directory,
            $fixture->token,
        );
        $databaseVersion = (string) $database->query('SELECT VERSION()')->fetchColumn();
        $databaseCounts = $database->query(
            'SELECT (SELECT COUNT(*) FROM galleries) AS galleries, '
                . '(SELECT COUNT(*) FROM images) AS images',
        )->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($databaseCounts)) {
            throw new \RuntimeException('Owned source-tree fixture counts are unavailable.');
        }
        $captureStarted = hrtime(true);
        $capture = \GalleryWorkflow\audit_route_probe_fixture_run(
            $definitions,
            __DIR__ . '/audit_route_probe.php',
            $fixture->environment(),
        );
        $captureSeconds = (hrtime(true) - $captureStarted) / 1e9;
    } finally {
        $fixture->close();
    }
    return [
        'capture' => $capture,
        'database_version' => $databaseVersion,
        'database_counts' => $databaseCounts,
        'setup_seconds' => $setupSeconds,
        'capture_seconds' => $captureSeconds,
        'total_seconds' => (hrtime(true) - $totalStarted) / 1e9,
    ];
}

/**
 * Capture the current disposable fixture's route matrix when called as a standalone CLI command.
 *
 * @return int Process exit status for machine-readable CLI capture.
 */
function route_performance_cli(): int
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        return 2;
    }
    $label = trim(
        (string) (
            $GLOBALS['argv'][1] ?? getenv('PHP_GALLERY_ROUTE_PROBE_EVIDENCE')
            ?: ''
        ),
    );
    if (
        $label !== ''
        && !in_array(
            $label,
            ['before', 'phase3', 'phase4', 'phase5', 'after'],
            true,
        )
    ) {
        fwrite(
            STDERR,
            "Usage: php scripts/audit_route_performance.php [before|phase3|phase4|phase5|after]\n",
        );
        return 2;
    }

    require_once
        dirname(__DIR__) . '/tests/support/audit_route_probe_fixture.php';
    $definitions = require __DIR__ . '/audit_route_probe_registry.php';
    $stage = 'candidate route capture';
    try {
        $baseRoot = trim((string) getenv('PHP_GALLERY_ROUTE_BASE_ROOT'));
        $baseSha = trim((string) getenv('PHP_GALLERY_ROUTE_BASE_SHA'));
        if (($baseRoot === '') !== ($baseSha === '')) {
            throw new \RuntimeException('Trusted route base root and SHA must be supplied together.');
        }
        $candidateSetupSeconds = null;
        $candidateCaptureSeconds = null;
        $candidateTotalSeconds = null;
        $baselineSetupSeconds = null;
        $baselineCaptureSeconds = null;
        $baselineTotalSeconds = null;
        $baselineHttpRoutes = null;
        $baselineCliMetrics = null;
        $baselineDatabaseVersion = null;
        $baselineCounts = null;
        if ($baseRoot !== '') {
            $resolvedBaseRoot = realpath($baseRoot);
            if (
                !is_string($resolvedBaseRoot)
                || !is_dir($resolvedBaseRoot)
                || is_link($baseRoot)
                || !is_file($resolvedBaseRoot . '/scripts/audit_route_probe.php')
                || !is_file($resolvedBaseRoot . '/app/core-manifest.json')
            ) {
                throw new \RuntimeException('Trusted immutable route base tree is unavailable.');
            }
            require_once dirname(__DIR__)
                . '/tests/support/gallery_workflow_fixture.php';
            $routerSource = __DIR__
                . '/../tests/support/gallery_workflow_router.php';
            $candidateCaptureTree = route_performance_capture_owned_tree(
                dirname(__DIR__),
                $routerSource,
                $definitions,
            );
            $metrics = $candidateCaptureTree['capture']['cli'] ?? null;
            $httpRoutes = $candidateCaptureTree['capture']['http'] ?? null;
            $databaseVersion = $candidateCaptureTree['database_version'];
            $counts = $candidateCaptureTree['database_counts'];
            $candidateSetupSeconds = $candidateCaptureTree['setup_seconds'];
            $candidateCaptureSeconds = $candidateCaptureTree['capture_seconds'];
            $candidateTotalSeconds = $candidateCaptureTree['total_seconds'];
            $stage = 'trusted baseline fixture and route capture';
            $baselineCaptureTree = route_performance_capture_owned_tree(
                $resolvedBaseRoot,
                $routerSource,
                $definitions,
            );
            $baselineHttpRoutes = $baselineCaptureTree['capture']['http'] ?? null;
            $baselineCliMetrics = $baselineCaptureTree['capture']['cli'] ?? null;
            $baselineDatabaseVersion = $baselineCaptureTree['database_version'];
            $baselineCounts = $baselineCaptureTree['database_counts'];
            $baselineSetupSeconds = $baselineCaptureTree['setup_seconds'];
            $baselineCaptureSeconds = $baselineCaptureTree['capture_seconds'];
            $baselineTotalSeconds = $baselineCaptureTree['total_seconds'];
            if (
                !is_array($metrics)
                || !is_array($httpRoutes)
                || !is_array($baselineHttpRoutes)
                || !is_array($baselineCliMetrics)
            ) {
                throw new \RuntimeException('Paired route evidence is incomplete.');
            }
            if (
                $baselineDatabaseVersion !== $databaseVersion
                || ($baselineCounts['galleries'] ?? null) !== ($counts['galleries'] ?? null)
                || ($baselineCounts['images'] ?? null) !== ($counts['images'] ?? null)
            ) {
                throw new \RuntimeException('Candidate and baseline fixture inputs differ.');
            }
            $databaseDriver = 'mysql';
        } else {
            $candidateCaptureStarted = hrtime(true);
            $capture = \GalleryWorkflow\audit_route_probe_fixture_run(
                $definitions,
                __DIR__ . '/audit_route_probe.php',
            );
            $metrics = $capture['cli'] ?? null;
            $httpRoutes = $capture['http'] ?? null;
            if (!is_array($metrics) || !is_array($httpRoutes)) {
                throw new \RuntimeException('Route capture shape is invalid.');
            }
            $candidateCaptureSeconds = (hrtime(true) - $candidateCaptureStarted) / 1e9;
            $fixtureDirectory = (string) getenv('GALLERY_WORKFLOW_FIXTURE');
            $fixtureToken = (string) getenv('GALLERY_WORKFLOW_TOKEN');
            $database = \GalleryWorkflow\fixtureDatabase(
                $fixtureDirectory,
                $fixtureToken,
            );
            $databaseVersion = (string) $database->query('SELECT VERSION()')->fetchColumn();
            $counts = $database->query(
                'SELECT (SELECT COUNT(*) FROM galleries) AS galleries, '
                    . '(SELECT COUNT(*) FROM images) AS images',
            )->fetch(\PDO::FETCH_ASSOC);
            $databaseDriver = (string) $database->getAttribute(\PDO::ATTR_DRIVER_NAME);
        }
        $problems = [];
        foreach ($metrics as $metric) {
            $id = (string) ($metric['probe'] ?? '');
            foreach (route_metric_problems(
                $metric,
                $id,
                $definitions[$id] ?? [],
            ) as $problem) {
                $problems[] = $id . ': ' . $problem;
            }
        }
        $stage = 'fixture metadata and evidence validation';
        $revision = run_process(['git', 'rev-parse', 'HEAD'], dirname(__DIR__), 10);
        $observedSha = trim((string) $revision['stdout']);
        $candidateSha = trim((string) getenv('PHP_GALLERY_ROUTE_CANDIDATE_SHA'));
        if ($candidateSha === '') {
            $candidateSha = $observedSha;
        }
        if (
            preg_match('/^[a-f0-9]{40,64}$/D', $observedSha) !== 1
            || preg_match('/^[a-f0-9]{40,64}$/D', $candidateSha) !== 1
            || ($baseSha !== '' && preg_match('/^[a-f0-9]{40,64}$/D', $baseSha) !== 1)
            || !is_array($counts)
        ) {
            throw new \RuntimeException('Exact route evidence revisions or fixture counts are unavailable.');
        }
        foreach ($httpRoutes as $id => $route) {
            if (
                !is_array($route)
                || count($route['samples'] ?? [])
                    !== \GalleryWorkflow\ROUTE_PROBE_HTTP_SAMPLE_COUNT
            ) {
                $problems[] = (string) $id . ': HTTP sample set is incomplete.';
                continue;
            }
            foreach ($route['samples'] as $sample) {
                if (
                    !is_array($sample)
                    || !is_int($sample['http_status'] ?? null)
                    || !is_int($sample['peak_memory_bytes'] ?? null)
                    || !is_array($sample['included_paths'] ?? null)
                    || !is_int($sample['query_count'] ?? null)
                    || !is_int($sample['failed_query_count'] ?? null)
                    || !is_finite((float) ($sample['wall_ms'] ?? NAN))
                    || (
                        ($sample['peak_memory_scope'] ?? null) === 'request'
                        && $sample['peak_memory_bytes'] > $definitions[$id]['max_peak_memory_bytes']
                    )
                ) {
                    $problems[] = (string) $id . ': invalid HTTP resource sample.';
                    break;
                }
            }
        }
        if ($baselineHttpRoutes !== null) {
            foreach (array_keys($definitions) as $id) {
                $baselineRoute = $baselineHttpRoutes[$id] ?? null;
                if (
                    !is_array($baselineRoute)
                    || count($baselineRoute['samples'] ?? [])
                        !== \GalleryWorkflow\ROUTE_PROBE_HTTP_SAMPLE_COUNT
                    || ($baselineRoute['expected_outcome'] ?? null)
                        !== $definitions[$id]['expected_outcome']
                ) {
                    $problems[] = $id . ': baseline HTTP sample set is incomplete.';
                }
            }
            foreach ($baselineCliMetrics ?? [] as $metric) {
                $id = (string) ($metric['probe'] ?? '');
                foreach (route_metric_problems(
                    $metric,
                    $id,
                    $definitions[$id] ?? [],
                ) as $problem) {
                    $problems[] = 'baseline ' . $id . ': ' . $problem;
                }
            }
        }
        $report = [
            'schema_version' => 2,
            'scope' => 'disposable-mysql-cms-run-route-lifecycle',
            'status' => $problems === [] ? 'PASS' : 'FAIL',
            'captured_at' => gmdate(DATE_ATOM),
            'base_sha' => $baseSha === '' ? null : $baseSha,
            'observed_sha' => $observedSha,
            'candidate_sha' => $candidateSha,
            'baseline_observed_sha' => $baselineHttpRoutes === null
                ? null
                : $baseSha,
            'php_version' => PHP_VERSION,
            'platform' => [
                'os_family' => PHP_OS_FAMILY,
                'php_int_size' => PHP_INT_SIZE,
                'server_sapi' => 'cli-server',
            ],
            'database' => [
                'driver' => $databaseDriver,
                'version' => $databaseVersion,
            ],
            'baseline_database' => $baselineDatabaseVersion === null
                ? null
                : [
                    'driver' => 'mysql',
                    'version' => $baselineDatabaseVersion,
                ],
            'fixture' => [
                'kind' => 'generated-migrated-disposable-mysql-application',
                'gallery_count' => (int) ($counts['galleries'] ?? 0),
                'image_count' => (int) ($counts['images'] ?? 0),
                'cache_state' => 'loopback built-in server; OS and DB buffers warm naturally',
            ],
            'baseline_fixture' => $baselineCounts === null
                ? null
                : [
                    'gallery_count' => (int) ($baselineCounts['galleries'] ?? 0),
                    'image_count' => (int) ($baselineCounts['images'] ?? 0),
                    'cache_state' => 'loopback built-in server; OS and DB buffers warm naturally',
                ],
            'measurement_limits' => [
                'wall_time' => 'observational; no pass/fail timing threshold',
                'http_memory' => PHP_VERSION_ID >= 80200
                    ? 'per-request peak reset available; absolute ceiling enforced'
                    : 'server-worker high-watermark only; isolated CLI probe enforces absolute ceiling',
            ],
            'filesystem_activity' => [
                'method' => 'getrusage',
                'observable' => function_exists('getrusage'),
                'scope' => 'block I/O operation counters; not filesystem syscalls or cached I/O',
            ],
            'run_timing_seconds' => [
                'candidate_fixture_setup' => $candidateSetupSeconds,
                'candidate_route_capture' => $candidateCaptureSeconds,
                'candidate_total' => $candidateTotalSeconds,
                'baseline_fixture_setup' => $baselineSetupSeconds,
                'baseline_route_capture' => $baselineCaptureSeconds,
                'additional_baseline_total' => $baselineTotalSeconds,
            ],
            'problems' => $problems,
            'routes' => $httpRoutes,
            'baseline_routes' => $baselineHttpRoutes,
            'baseline_cli_reference' => $baselineCliMetrics,
            'comparisons' => route_performance_comparisons(
                $httpRoutes,
                $baselineHttpRoutes,
                $metrics,
                $baselineCliMetrics,
            ),
            'cli_reference' => $metrics,
        ];
        $json =
            json_encode(
                $report,
                JSON_PRETTY_PRINT
                    | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR,
            ) . "\n";
        if ($label !== '') {
            $root = dirname(__DIR__);
            $path =
                $root . '/cache/test-audit/issue-69-routes-' . $label . '.json';
            $directory = dirname($path);
            if (
                !is_dir($directory)
                && !mkdir($directory, 0775, true)
                && !is_dir($directory)
            ) {
                throw new \RuntimeException(
                    'Route evidence directory is unavailable.',
                );
            }
            if (file_put_contents($path, $json, LOCK_EX) === false) {
                throw new \RuntimeException(
                    'Route evidence could not be saved.',
                );
            }
        }
        fwrite(STDOUT, $json);
        return $problems === [] ? 0 : 1;
    } catch (\Throwable $exception) {
        fwrite(
            STDERR,
            'Route performance capture failed during '
                . $stage
                . ' ('
                . get_class($exception)
                . ' at '
                . basename($exception->getFile())
                . ':'
                . $exception->getLine()
                . (basename($exception->getFile()) === 'gallery_workflow_safety.php'
                    ? ' ' . $exception->getMessage()
                    : '')
                . "); details suppressed.\n",
        );
        return 1;
    }
}

if (
    isset($_SERVER['SCRIPT_FILENAME'])
    && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__
) {
    exit(route_performance_cli());
}
