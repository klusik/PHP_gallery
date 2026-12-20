<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/gallery_workflow_run.php
 * Module Type: CLI Tool
 * Purpose: Run workflows against a disposable real-database application.
 * Responsibilities:
 *   - Own the isolated application lifecycle and pass checks to the central audit.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 * Run a disposable real-database application through development checks or the central audit.
 */
declare(strict_types=1);

require_once __DIR__ . '/cli_guard.php';
gallery_require_cli_sapi();
// Preserve the historical convenience flag without provisioning a database for
// an edit-cycle profile that intentionally excludes real workflow qualification.
if (($argv[1] ?? '') === '--quick') {
    $argv = [__DIR__ . '/audit.php', '--profile=quick'];
    require __DIR__ . '/audit.php';
    exit();
}
if (!is_file(__DIR__ . '/../tests/support/gallery_workflow_fixture.php')) {
    fwrite(
        STDERR,
        "BLOCKED gallery workflow source checkout with test support required\n",
    );
    exit(1);
}
require_once __DIR__ . '/../tests/support/gallery_workflow_fixture.php';
require_once __DIR__ . '/audit_lib.php';

if (($argv[1] ?? '') === '--prepare-local-python') {
    require_once __DIR__ . '/audit_local_integration.php';
    try {
        $interpreter = PhpGallery\Audit\audit_prepare_local_python(
            dirname(__DIR__),
            PhpGallery\Audit\resolve_python_command(),
        );
        echo $interpreter . "\n";
        exit(0);
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'BLOCKED ' . $exception->getMessage() . "\n");
        exit(2);
    }
}

use GalleryWorkflow\Fixture;
use function GalleryWorkflow\check;
use const GalleryWorkflow\WORKFLOW_CHILD_TIMEOUT_STATUS;
use function PhpGallery\Audit\missing_required_php_test_passes;
use function PhpGallery\Audit\audit_database_skip_gaps_match;

/**
 * Bound a central audit child using the existing disposable workflow budget.
 * Type: int. Units: seconds. Scope: one central audit subprocess.
 * Consumers: Fixture::run for profile and PHP-regression diagnostics.
 * Rationale: 1200 seconds retains the existing full-audit child deadline.
 */
const GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS = 1200;

/**
 * Include isolated native Linux Qt processes in the local fixture lifetime.
 * Type: int. Units: seconds. Scope: one complete Linux local-integration audit.
 * Consumers: Fixture::run for the local integration profile.
 * Rationale: the 2400-second Cloud deadline interrupted the final Chromium
 *     owner after the earlier suites completed. Allow 3000 seconds for the
 *     local matrix, including per-case native Qt isolation and fixture load.
 *     The audit's suite and child deadlines continue to bound their owners.
 */
const GALLERY_WORKFLOW_LOCAL_LINUX_TIMEOUT_SECONDS = 3000;

$fixture = null;
$localRunDirectory = null;
$exit = 0;
$stage = 'prerequisites';
try {
    $mode = (string) ($argv[1] ?? '');
    $capacitySuite = match ($mode) {
        '--log-capacity=archive' => 'log-archive-capacity',
        '--log-capacity=export' => 'log-export-capacity',
        default => null,
    };
    check(
        $capacitySuite !== null || in_array(
            $mode,
            [
                '--development',
                '--audit-quick',
                '--audit-php-regression',
                '--audit-gallery-request',
                '--audit',
                '--audit-local-integration',
                '--audit-diagnostics',
                '--preflight-local-integration',
                '--release',
                '--route-probes',
            ],
            true,
        ),
        'Choose development checks, route probes, a central audit profile, or an explicit log capacity suite.',
    );
    $routeProbeLabel = '';
    if ($mode === '--route-probes') {
        $routeProbeLabel = trim(
            (string) (
                $argv[2] ?? getenv('PHP_GALLERY_ROUTE_PROBE_EVIDENCE')
                ?: ''
            ),
        );
        check(
            in_array(
                $routeProbeLabel,
                ['phase3', 'phase4', 'phase5', 'after'],
                true,
            ),
            'Route probe evidence label must be phase3, phase4, phase5, or after.',
        );
    }
    if ($mode === '--audit-diagnostics') {
        check(isset($argv[2]) && is_file($argv[2]) && $argc <= 4,
            'Use --audit-diagnostics INVENTORY.json [comma-separated-extra-suites].');
    }
    $fixture = new Fixture(dirname(__DIR__), getenv());
    if (in_array($mode, ['--audit-local-integration', '--preflight-local-integration', '--audit-diagnostics'], true)) {
        $localRunId = 'local-' . $fixture->token;
        $localRunDirectory = dirname(__DIR__) . '/cache/test-audit/' . $localRunId;
        putenv('PHP_GALLERY_AUDIT_LOCAL_RUN_ID=' . $localRunId);
        echo 'Local audit progress: cache/test-audit/' . $localRunId . "/progress.json\n";
    }
    $stage = 'provisioning';
    $fixture->start();
    echo
        "PASS gallery workflow disposable migrated database and isolated HTTP server\n";
    if ($mode === '--preflight-local-integration') {
        $stage = 'local integration prerequisites';
        $fixture->run(
            [PHP_BINARY, __DIR__ . '/audit.php', '--profile=local-integration', '--local-preflight'],
            GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS,
            $stage,
        );
        echo "PASS gallery workflow local integration prerequisites\n";
    } elseif ($mode === '--audit-diagnostics') {
        $stage = 'local failure diagnostic batch';
        $arguments = [PHP_BINARY, __DIR__ . '/audit.php', '--profile=local-integration',
            '--diagnostic-inventory=' . $argv[2]];
        if (isset($argv[3])) {
            $arguments[] = '--diagnostic-extra=' . $argv[3];
        }
        $fixture->run(
            $arguments,
            PHP_OS_FAMILY === 'Linux'
                ? GALLERY_WORKFLOW_LOCAL_LINUX_TIMEOUT_SECONDS
                : GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS,
            $stage,
        );
        echo "PASS selected diagnostic batch completed\n";
    } elseif ($mode === '--development') {
        $stage = 'HTTP development checks';
        $fixture->run(
            [
                PHP_BINARY,
                dirname(__DIR__)
                    . '/tests/gallery_workflow_integration_test.php',
            ],
            180,
            $stage,
            true,
        );
        $stage = 'browser development checks';
        // Purpose: Bound the development-mode live Gallery browser regression.
        // Type: integer.
        // Units: seconds.
        // Scope: The child-process deadline around gallery_workflow_browser_test.php.
        // Consumers: Disposable workflow fixture used by the development check mode.
        // Rationale: The 240-second browser result window allows up to 30 seconds for startup and 30 seconds for shutdown and fixture cleanup.
        $fixture->run(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/tests/gallery_workflow_browser_test.php',
            ],
            300,
            $stage,
            true,
        );
    } elseif ($mode === '--route-probes') {
        $stage = 'route lifecycle probes';
        $fixture->run(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/scripts/audit_route_performance.php',
                $routeProbeLabel,
            ],
            600,
            $stage,
            true,
        );
        echo
            'PASS gallery workflow route lifecycle probes captured ('
                . $routeProbeLabel
                . ")\n";
    } elseif ($mode === '--audit-gallery-request') {
        // The existing fixture owns the database, HTTP server and teardown.
        // Missing capabilities and per-child SKIPs cannot qualify this suite.
        putenv('GALLERY_WORKFLOW_REQUIRED=1');
        $stage = 'central gallery request-path suite';
        $fixture->run(
            [PHP_BINARY, __DIR__ . '/audit.php', '--suite=gallery-request'],
            GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS,
            $stage,
        );
        $report = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/cache/test-audit/latest.json'),
            true,
            512, // JSON decoder structural depth, matching existing audit reports.
            JSON_THROW_ON_ERROR,
        );
        $tasks = array_values(array_filter(
            $report['tasks'] ?? [],
            static fn(array $task): bool => ($task['id'] ?? '') === 'gallery-request',
        ));
        check(count($tasks) === 1, 'One exact focused-suite result is required.');
        $registry = require __DIR__ . '/audit_registry.php';
        $required = $registry['gallery_request_tests'];
        $task = $tasks[0];
        check(
            ($task['status'] ?? '') === 'PASS'
                && ($task['counts']['passed'] ?? 0) === count($required)
                && missing_required_php_test_passes($task, $required) === [],
            'Every selected gallery request-path child must produce an unambiguous PASS.',
        );
        echo "PASS gallery workflow central gallery request-path suite completed\n";
    } elseif ($mode === '--audit-php-regression' || $capacitySuite !== null) {
        // A missing owned DB fixture must fail rather than silently skip its
        // required workflow children. The central audit remains the only
        // selector and reporter; this mode never selects the WinApp suite.
        putenv('GALLERY_WORKFLOW_REQUIRED=1');
        $suite = $capacitySuite ?? 'php-regression';
        $stage = 'central ' . $suite . ' suite';
        $fixture->run(
            [PHP_BINARY, __DIR__ . '/audit.php', '--suite=' . $suite],
            GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS,
            $stage,
        );
        echo $capacitySuite === null
            ? "PASS gallery workflow central PHP regression completed\n"
            : 'PASS gallery workflow central ' . $suite . " completed\n";
    } else {
        // The existing PHP regression suite discovers the PHP workflow tests and the real DB races.
        // No parallel test orchestrator and no direct invocation of the existing concurrency suite.
        $profile = match ($mode) {
            '--audit-quick' => 'quick',
            '--audit-local-integration' => 'local-integration',
            '--release' => 'release',
            default => match (getenv('PHP_GALLERY_AUDIT_OWNER')) {
                'hosted-full' => 'hosted-full',
                'hosted-full-db' => 'hosted-full-db',
                default => 'full',
            },
        };
        $workflowBrowserRequired = $profile === 'local-integration'
            || getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') === '1';
        check(
            !$workflowBrowserRequired
                || (string) getenv('GALLERY_WORKFLOW_BROWSER') !== ''
                && (string) getenv('GALLERY_WORKFLOW_BROWSER') !== 'disabled',
            'The required real-app Chromium workflow has no verified browser executable.',
        );
        $stage = 'central ' . $profile . ' audit';
        $fixture->run(
            [PHP_BINARY, __DIR__ . '/audit.php', '--profile=' . $profile],
            $profile === 'local-integration' && PHP_OS_FAMILY === 'Linux'
                ? GALLERY_WORKFLOW_LOCAL_LINUX_TIMEOUT_SECONDS
                : GALLERY_WORKFLOW_CENTRAL_AUDIT_TIMEOUT_SECONDS,
            $stage,
        );
        $report = json_decode(
            (string) file_get_contents(
                $localRunDirectory === null
                    ? dirname(__DIR__) . '/cache/test-audit/latest.json'
                    : $localRunDirectory . '/report.json',
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $runtime = array_values(array_filter(
            $report['tasks'] ?? [],
            static fn(array $task): bool => (
                $task['id'] === 'runtime-performance'
            ),
        ))[0] ?? [];
        $probeRegistry = require __DIR__ . '/audit_registry.php';
        $expectedProbes = array_merge(
            array_keys($probeRegistry['performance_probes']),
            array_keys($probeRegistry['route_performance_probes']),
        );
        $observedProbes = array_column($runtime['details']['metrics'] ?? [], 'probe');
        sort($expectedProbes, SORT_STRING);
        sort($observedProbes, SORT_STRING);
        check(
            ($runtime['status'] ?? '') === 'PASS'
                && $observedProbes === $expectedProbes
                && ($runtime['counts']['passed'] ?? 0) === count($expectedProbes)
                && ($runtime['counts']['skipped'] ?? 1) === 0,
            'The disposable central audit must qualify every registered include and route probe.',
        );
        $regressionId = $profile === 'quick' ? 'php-fast' : 'php-regression';
        $regression = array_values(array_filter(
            $report['tasks'] ?? [],
            static fn(array $task): bool => $task['id'] === $regressionId,
        ))[0] ?? [];

        $logPath = (string) ($regression['log'] ?? '');
        check(
            str_starts_with($logPath, 'cache/test-audit/')
                && !str_contains($logPath, '..')
                && is_file(dirname(__DIR__) . '/' . $logPath),
            'Central regression evidence missing.',
        );
        $requiredTests = ['database_engine_contract_test.php'];
        if ($profile !== 'quick') {
            // Retain the established real-database fixtures and the telemetry
            // populated-upgrade regression. A report-level PASS
            // can otherwise conceal a required per-file SKIP.
            $requiredTests = array_merge($requiredTests, [
                'gallery_attachment_storage_database_test.php',
                'telemetry_storage_compaction_database_test.php',
                'installer_first_install_test.php',
                'gallery_workflow_integration_test.php',
                'configuration_audit_database_test.php',
                'public_visual_preview_workflow_test.php',
                'theme_visual_background_workflow_test.php',
                'gallery_image_move_crash_test.php',
                'viewer_phase07_mysql_concurrency_test.php',
                'gallery_edit_concurrency_mysql_test.php',
                'admin_operation_keys_http_test.php',
                'public_content_widget_db_workflow_test.php',
                'public_content_widget_admin_http_workflow_test.php',
                'breadcrumb_workflow_integration_test.php',
                'content_language_workflow_integration_test.php',
                'session_route_contention_test.php',
            ]);
            if (getenv('GALLERY_WORKFLOW_BROWSER') !== 'disabled') {
                $requiredTests[] = 'gallery_workflow_browser_test.php';
                $requiredTests[] = 'public_widget_persistence_browser_test.php';
            }
        }
        if ($profile === 'hosted-full') {
            // The central selector owns the complete disjoint partition. Each
            // private database runner must prove every required child assigned
            // to it; the native aggregate requires all four successful shards.
            $registry = require __DIR__ . '/audit_registry.php';
            $names = array_map(
                static fn(string $path): string => basename($path),
                glob(dirname(__DIR__) . '/tests/*_test.php') ?: [],
            );
            $names = array_values(array_diff(
                $names,
                $registry['packaging_tests'],
            ));
            $owned = \PhpGallery\Audit\audit_partition_php_tests(
                $names,
                (int) getenv('PHP_GALLERY_AUDIT_SHARD_INDEX'),
                (int) getenv('PHP_GALLERY_AUDIT_SHARD_TOTAL'),
            );
            $requiredTests = array_values(array_intersect(
                $requiredTests,
                $owned,
            ));
        }
        $missingRequired = missing_required_php_test_passes(
            $regression,
            $requiredTests,
        );
        check(
            $missingRequired === [],
            'Mandatory integration regression did not produce an unambiguous PASS: '
                . implode(', ', $missingRequired),
        );
        if ($profile === 'hosted-full-db') {
            $registry = require __DIR__ . '/audit_registry.php';
            $database = (string) getenv('GALLERY_WORKFLOW_CI_DATABASE');
            $databaseSkipPolicy = $registry['hosted_full_database_allowed_skips'][$database]
                ?? null;
            $source = $report['source'] ?? [];
            $owner = $report['parallel_owner'] ?? [];
            $databasePolicy = $report['database_owner_policy'] ?? [];
            $taskIds = array_map(static fn(array $task): string =>
                (string) ($task['id'] ?? ''), $report['tasks'] ?? []);
            sort($taskIds, SORT_STRING);
            check($databaseSkipPolicy !== null
                && ($report['status'] ?? '') === 'PASS'
                && ($report['profile'] ?? '') === 'hosted-full-db'
                && $taskIds === [
                    'parallel-owner-checkout-integrity',
                    'php-regression',
                    'runtime-performance',
                ]
                && ($source['head_sha'] ?? '') === getenv('PHP_GALLERY_AUDIT_CANDIDATE')
                && ($source['worktree_dirty'] ?? null) === false
                && ($owner['profile'] ?? '') === 'hosted-full-db'
                && ($owner['owner'] ?? '') === 'hosted-full-db'
                && ($owner['database'] ?? '') === $database
                && ($owner['candidate'] ?? '') === ($source['head_sha'] ?? null)
                && ($owner['comparison_base'] ?? '') === ($source['comparison_base'] ?? null)
                && ($databasePolicy['database'] ?? '') === $database
                && ($databasePolicy['allowed_skips'] ?? null) === $databaseSkipPolicy
                && array_key_exists('shard_index', $owner)
                && $owner['shard_index'] === null
                && array_key_exists('shard_total', $owner)
                && $owner['shard_total'] === null,
                'Shared database audit report is not bound to the exact full-suite owner.');

            $registry = require __DIR__ . '/audit_registry.php';
            $logicalShardCount = (int) ($registry['hosted_full_php_shard_count'] ?? 0);
            check($logicalShardCount > 0,
                'Shared database logical assignment count is unavailable in the A registry.');
            $expectedNames = array_map('basename',
                glob(dirname(__DIR__) . '/tests/*_test.php') ?: []);
            $expectedNames = array_values(array_diff(
                $expectedNames,
                $registry['packaging_tests'] ?? [],
            ));
            sort($expectedNames, SORT_STRING);
            $children = $regression['details']['tests'] ?? [];
            $observedNames = array_map(static fn(array $test): string =>
                (string) ($test['name'] ?? ''), $children);
            $sortedNames = $observedNames;
            sort($sortedNames, SORT_STRING);
            check($observedNames === $sortedNames
                && $observedNames === $expectedNames
                && count($observedNames) === count(array_unique($observedNames))
                && array_reduce($children, static fn(bool $valid, array $test): bool =>
                    $valid && in_array($test['status'] ?? '', ['PASS', 'SKIP'], true)
                        && ($test['exit_code'] ?? null) === 0
                        && ($test['timed_out'] ?? null) === false, true),
                'Shared database regression report does not prove every unique A child outcome.');
            $childCounts = array_count_values(array_map(
                static fn(array $test): string => (string) ($test['status'] ?? ''),
                $children,
            ));
            $regressionCounts = $regression['counts'] ?? [];
            check(($regressionCounts['total'] ?? null) === count($children)
                && ($regressionCounts['passed'] ?? null) === ($childCounts['PASS'] ?? 0)
                && ($regressionCounts['skipped'] ?? null) === ($childCounts['SKIP'] ?? 0)
                && ($regressionCounts['failed'] ?? null) === 0
                && ($regressionCounts['blocked'] ?? null) === 0,
                'Shared database regression counts differ from the complete child outcomes.');
            $actualSkipNames = array_map(static fn(array $test): string =>
                (string) ($test['name'] ?? ''), array_values(array_filter(
                    $children,
                    static fn(array $test): bool => ($test['status'] ?? '') === 'SKIP',
                )));
            $expectedSkipNames = array_keys($databaseSkipPolicy);
            sort($actualSkipNames, SORT_STRING);
            sort($expectedSkipNames, SORT_STRING);
            $actualGaps = $regression['details']['gaps'] ?? [];
            check($actualSkipNames === $expectedSkipNames
                && is_array($actualGaps)
                && audit_database_skip_gaps_match(
                    $actualGaps,
                    $databaseSkipPolicy,
                ),
                'Shared database regression has missing, new or changed skip evidence.');

            $registry = require __DIR__ . '/audit_registry.php';
            $expectedProbeNames = array_merge(
                array_keys($registry['performance_probes'] ?? []),
                array_keys($registry['route_performance_probes'] ?? []),
            );
            $observedProbeNames = array_map(static fn(array $metric): string =>
                (string) ($metric['probe'] ?? ''), $runtime['details']['metrics'] ?? []);
            sort($expectedProbeNames, SORT_STRING);
            sort($observedProbeNames, SORT_STRING);
            check($observedProbeNames === $expectedProbeNames
                && count($observedProbeNames) === count(array_unique($observedProbeNames))
                && ($runtime['counts']['total'] ?? null) === count($expectedProbeNames)
                && ($runtime['counts']['passed'] ?? null) === count($expectedProbeNames)
                && ($runtime['counts']['skipped'] ?? null) === 0,
                'Shared database runtime probes differ from the complete A registry.');

            $testsByName = [];
            foreach ($children as $test) {
                $testsByName[$test['name']] = $test;
            }
            $logicalShards = [];
            for ($shard = 1; $shard <= $logicalShardCount; $shard++) {
                $assignedNames = \PhpGallery\Audit\audit_partition_php_tests(
                    $expectedNames,
                    $shard,
                    $logicalShardCount,
                );
                $assignedTests = array_map(static fn(string $name): array => [
                    'name' => $name,
                    'status' => $testsByName[$name]['status'],
                    'exit_code' => $testsByName[$name]['exit_code'],
                    'timed_out' => $testsByName[$name]['timed_out'],
                ], $assignedNames);
                $logicalShards[] = [
                    'owner' => 'PHP 8.5 workflows (' . $database
                        . ', Unicode, shard ' . $shard . '/'
                        . $logicalShardCount . ')',
                    'result' => 'success',
                    'shard_index' => $shard,
                    'shard_total' => $logicalShardCount,
                    'selected_tests' => count($assignedTests),
                    'tests' => $assignedTests,
                ];
            }
            $reportBytes = file_get_contents(
                dirname(__DIR__) . '/cache/test-audit/latest.json',
            );
            check(is_string($reportBytes), 'Shared database central report bytes are unavailable.');
            $proofPath = dirname(__DIR__)
                . '/cache/test-audit/hosted-full-db-logical-outcomes.json';
            $proof = [
                'schema' => 'hosted-full-database-logical-proof-v1',
                'A' => $source['head_sha'],
                'P' => $source['comparison_base'],
                'W' => (string) getenv('GITHUB_SHA'),
                'database' => $database,
                'physical_owner' => 'PHP 8.5 workflows (' . $database
                    . ', Unicode, shared fixture)',
                'allowed_skips' => $databaseSkipPolicy,
                'raw_report_sha256' => hash('sha256', $reportBytes),
                'php_test_names' => $expectedNames,
                'logical_shards' => $logicalShards,
                'runtime_probes' => [
                    'result' => 'success',
                    'names' => $observedProbeNames,
                ],
            ];
            $encodedProof = json_encode(
                $proof,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n";
            check(file_put_contents($proofPath, $encodedProof) === strlen($encodedProof),
                'Shared database logical owner proof could not be retained.');
        }
        if ($profile === 'quick') {
            echo
                "PASS gallery workflow central quick audit completed with all nine route lifecycles and database engine contracts\n";
        } else {
            echo
                'PASS gallery workflow central '
                    . $profile
                    . " audit completed\n";
        }
    }
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'FAIL gallery workflow '
            . $stage
            . ' at '
            . basename($exception->getFile())
            . ' line '
            . $exception->getLine()
            . "\n",
    );
    if ($localRunDirectory !== null && $exception instanceof PDOException) {
        fwrite(STDERR, 'Disposable database provisioning failed with SQLSTATE '
            . $exception->getCode() . ". Verify the dedicated loopback service and fixture grants.\n");
    }
    $exit = $localRunDirectory !== null && $exception->getCode() === WORKFLOW_CHILD_TIMEOUT_STATUS
        ? WORKFLOW_CHILD_TIMEOUT_STATUS
        : 1;
} finally {
    if ($fixture) {
        try {
            $fixture->close();
            echo
                "PASS gallery workflow disposable database and files cleaned\n";
        } catch (Throwable) {
            fwrite(
                STDERR,
                "FAIL gallery workflow cleanup requires operator attention\n",
            );
            $exit = 1;
        }
    }
}
if ($localRunDirectory !== null) {
    try {
        PhpGallery\Audit\write_text_file(
            $localRunDirectory . '/fixture-outcome.json',
            json_encode([
                'status' => match ($exit) {
                    0 => 'PASS',
                    WORKFLOW_CHILD_TIMEOUT_STATUS => 'TIMEOUT',
                    default => 'ERROR',
                },
                'exit_code' => $exit,
                'finished_at' => gmdate(DATE_ATOM),
            ], JSON_THROW_ON_ERROR) . "\n",
            true,
        );
    } catch (RuntimeException $exception) {
        fwrite(STDERR, "FAIL gallery workflow could not retain the local fixture outcome.\n");
        $exit = 1;
    }
}
exit($exit);
