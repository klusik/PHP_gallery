<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: scripts/audit_lib.php
 * Module Type: Audit Support Library
 *
 * Purpose:
 *   Provides process, discovery, reporting, and environment helpers for the central audit runner.
 *
 * Responsibilities:
 *   - Execute subprocesses with bounded time and captured output
 *   - Discover lint targets deterministically
 *   - Detect optional development executables across supported host platforms
 *   - Bind split hosted audit owners to one candidate and partition PHP tests deterministically
 *   - Normalize audit status and report data
 *   - Write compact Markdown and machine-readable JSON reports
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
 *   - This library must remain compatible with PHP 8.1 and must not require Composer.
 *
 * Last Updated:
 *   2026-10-15
 */

declare(strict_types=1);

namespace PhpGallery\Audit;

/**
 * Bound routine PHP test watchdogs by the longest existing reviewed browser fixture.
 * Type: int. Units: seconds. Scope: a routine PHP test process.
 * Consumers: central test admission. Rationale: a larger watchdog changes routine
 * CI cost and requires a separately reviewed owner policy change.
 */
const ROUTINE_PHP_TEST_TIMEOUT_LIMIT = 300;

/**
 * Validate JavaScript module syntax in a fixed grammar.
 * @var list<string>
 * Units: Node command-line arguments. Scope: one module syntax check.
 * Consumers: run_javascript_file_checks(), audit_authoring_environment().
 * Rationale: explicit module syntax prevents format inference from accepting
 * malformed modules and lets the prerequisite probe verify the same flags.
 */
const JAVASCRIPT_MODULE_LINT_OPTIONS = [
    '--experimental-default-type=module',
    '--check',
];

/**
 * Validate ordinary scripts with automatic module detection disabled.
 * @var list<string>
 * Units: Node command-line arguments. Scope: one ordinary .js syntax check.
 * Consumers: run_javascript_file_checks(), audit_authoring_environment().
 * Rationale: ordinary scripts use the existing CommonJS parser fallback and
 * the prerequisite probe must verify those same switches.
 */
const JAVASCRIPT_SCRIPT_LINT_OPTIONS = [
    '--experimental-default-type=commonjs',
    '--no-experimental-detect-module',
    '--check',
];

/**
 * Admit large database work only through one explicitly selected capacity suite.
 * @param array<string,mixed> $registry Central audit profiles and capacity cases.
 * @param list<string> $suites Suite identifiers actually selected for execution.
 * @param ?string $explicitSuite Exact suite argument, or null for a profile.
 * @param string|false $parentClass Existing child context, or false at a new invocation.
 * @return ?array{test:string,owner:string,workload:int,routine_workload:int,timeout:int} Admitted case, or null for routine work.
 * @throws \RuntimeException When the case catalog is inconsistent or a wrapper attempts capacity work.
 */
function audit_log_capacity_admission(
    array $registry,
    array $suites,
    ?string $explicitSuite,
    string|false $parentClass,
): ?array {
    $catalog = $registry['log_capacity_tests'] ?? [];
    if (!is_array($catalog)) {
        throw new \RuntimeException('The log capacity case catalog is invalid.');
    }
    $seen = [];
    foreach ($catalog as $suite => $case) {
        $test = $case['test'] ?? null;
        $owner = $case['owner'] ?? null;
        if (!is_string($test) || preg_match('/^[a-z0-9_]+_test[.]php$/D', $test) !== 1
            || !in_array($owner, ['archive', 'export'], true)
            || $suite !== 'log-' . $owner . '-capacity'
            || !is_int($case['workload'] ?? null) || $case['workload'] < 1
            || !is_int($case['routine_workload'] ?? null) || $case['routine_workload'] < 1
            || $case['routine_workload'] >= $case['workload']
            || !is_int($case['timeout'] ?? null) || $case['timeout'] < 1
            || isset($seen[$test])) {
            throw new \RuntimeException('The log capacity case catalog contains an invalid or duplicate case.');
        }
        $seen[$test] = true;
    }
    foreach ($registry['php_test_requirements'] ?? [] as $test => $requirement) {
        $timeout = $requirement['timeout'] ?? null;
        if ($timeout === null) {
            continue;
        }
        if (!is_int($timeout) || $timeout < 1 || $timeout > ROUTINE_PHP_TEST_TIMEOUT_LIMIT
            || trim((string) ($requirement['reason'] ?? $requirement['serial_reason'] ?? '')) === '') {
            throw new \RuntimeException('Unreviewed routine PHP watchdog for ' . $test . '.');
        }
    }
    $reserved = array_keys($catalog);
    foreach ($registry['profiles'] ?? [] as $name => $profile) {
        if (array_intersect($profile, $reserved) !== []) {
            throw new \RuntimeException('Capacity suites cannot be included in the ' . $name . ' profile.');
        }
    }
    if (array_intersect($suites, $reserved) === []) {
        return null;
    }
    if ($explicitSuite === null || $suites !== [$explicitSuite]
        || !isset($catalog[$explicitSuite]) || $parentClass !== false) {
        throw new \RuntimeException('Log capacity requires a standalone explicit suite.');
    }
    return $catalog[$explicitSuite];
}

/**
 * Mark an audit task whose required operation completed successfully.
 * Type: string. Units: normalized audit status token.
 * Scope: central audit task and suite reports.
 * Consumers: process outcome classification, reporting and release checks.
 * Rationale: keep successful coverage distinct from skipped or failed work.
 */
const STATUS_PASS = 'PASS';

/**
 * Mark an audit task whose executed checks failed.
 * Type: string. Units: normalized audit status token.
 * Scope: central audit task and suite reports.
 * Consumers: process outcome classification, reporting and release checks.
 * Rationale: represent observed failures separately from unavailable coverage.
 */
const STATUS_FAIL = 'FAIL';

/**
 * Mark optional audit work that was intentionally not executed.
 * Type: string. Units: normalized audit status token.
 * Scope: central audit task and suite reports.
 * Consumers: process outcome classification, reporting and release checks.
 * Rationale: retain optional-coverage visibility without misreporting a failure.
 */
const STATUS_SKIP = 'SKIP';

/**
 * Mark required audit coverage that could not be established.
 * Type: string. Units: normalized audit status token.
 * Scope: central audit task and suite reports.
 * Consumers: process outcome classification, reporting and release checks.
 * Rationale: prevent unavailable required checks from appearing successful.
 */
const STATUS_BLOCKED = 'BLOCKED';

/**
 * Bound a one-off audit child when its caller supplies no specific timeout.
 * Type: integer. Units: seconds per child process.
 * Scope: run_process() convenience wrapper default.
 * Consumers: one-shot process helper callers without a task-specific deadline.
 * Rationale: preserve a finite 30-second ceiling while allowing explicit deadlines for known workloads.
 */
const AUDIT_RUN_PROCESS_DEFAULT_TIMEOUT_SECONDS = 30;

/**
 * Extract one optional, bounded numeric metric record from a PHP regression child's stdout.
 *
 * The AUDIT_METRICS convention accepts at most 32 simple ASCII keys and a
 * 4096-byte record. Values must be finite nonnegative integers or floats; no
 * strings, paths, nested values or duplicate fields enter retained metrics.
 *
 * @param string $stdout Complete captured child stdout, with ordinary diagnostic lines allowed around the optional record.
 * @return array{present:bool,valid:bool,metrics:array<string,int|float>,error:?string} Valid numeric measurements, an absent-record success, or an explicit fixed error code for malformed emitted evidence.
 */
function parse_php_audit_metrics(string $stdout): array
{
    $result = [
        'present' => false,
        'valid' => true,
        'metrics' => [],
        'error' => null,
    ];
    $records = [];
    foreach (preg_split('/\r\n|\n|\r/', $stdout) ?: [] as $line) {
        if (str_starts_with($line, 'AUDIT_METRICS'))
            $records[] = $line;
    }
    if ($records === [])
        return $result;
    $result['present'] = true;
    $error = null;
    if (count($records) !== 1)
        $error = 'multiple-records';
    elseif (strlen($records[0]) > 4096)
        $error = 'record-too-large';
    elseif (!str_starts_with($records[0], 'AUDIT_METRICS '))
        $error = 'invalid-prefix';
    if ($error !== null)
        return array_replace($result, ['valid' => false, 'error' => $error]);
    $payload = substr($records[0], strlen('AUDIT_METRICS '));
    try {
        $metrics = json_decode($payload, true, 3, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return array_replace($result, [
            'valid' => false,
            'error' => 'invalid-json',
        ]);
    }
    if (
        !is_array($metrics)
        || $metrics === []
        || array_is_list($metrics)
        || count($metrics) > 32
        || !str_starts_with(ltrim($payload), '{')
    ) {
        return array_replace($result, [
            'valid' => false,
            'error' => 'invalid-object',
        ]);
    }
    foreach ($metrics as $key => $value) {
        if (
            !is_string($key)
            || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $key) !== 1
            || !(
                is_int($value)
                || is_float($value)
            )
            || !is_finite((float) $value)
            || $value < 0
        ) {
            return array_replace($result, [
                'valid' => false,
                'error' => 'invalid-field',
            ]);
        }
    }
    // Only plain keys are allowed; comparing their raw count also rejects JSON
    // duplicate fields that json_decode would otherwise silently overwrite.
    preg_match_all('/"([a-z][a-z0-9_]{0,63})"\s*:/', $payload, $keys);
    if (
        count($keys[1]) !== count($metrics)
        || count(array_unique($keys[1])) !== count($keys[1])
    ) {
        return array_replace($result, [
            'valid' => false,
            'error' => 'duplicate-or-escaped-field',
        ]);
    }
    $result['metrics'] = $metrics;
    return $result;
}

/**
 * Extract a bounded, single-line failure reason from a PHP or Node fixture's output.
 *
 * @param string $output Captured stdout and stderr from the owned child.
 * @return string Assertion or runtime error text, empty when no recognized reason exists.
 */
function node_failure_detail(string $output): string
{
    $output =
        preg_replace('/\x1B\[[0-?]*[ -\/]*[@-~]/', '', $output) ?? $output;
    if (
        preg_match(
            '/^(?:(?:PHP )?Fatal error|BROWSER FAIL(?: #[0-9]+)?|FAIL|AssertionError(?: \[[^\r\n]+\])?|Error|TypeError|SyntaxError|RangeError):[^\r\n]*/m',
            $output,
            $matches,
        ) !== 1
    ) {
        return '';
    }
    $detail = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $matches[0]) ?? '';
    return strlen($detail) > 1000 ? substr($detail, 0, 997) . '...' : $detail;
}

/**
 * Render actionable failure details without flooding the audit console.
 *
 * @param array<string,mixed> $task Normalized suite result and its recorded problems.
 * @return string At most five bounded problem lines and a pointer to any remaining details.
 */
function render_console_problems(array $task): string
{
    if (!in_array($task['status'] ?? '', [STATUS_FAIL, STATUS_BLOCKED], true)) {
        return '';
    }
    $problems = $task['details']['problems'] ?? [];
    $lines = [];
    foreach (array_slice($problems, 0, 5) as $problem) {
        $line =
            preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $problem) ?? '';
        $lines[] =
            '  - '
            . (strlen($line) > 1200 ? substr($line, 0, 1197) . '...' : $line);
    }
    if (count($problems) > 5) {
        $lines[] =
            '  - '
            . (count($problems) - 5)
            . ' more problems; see the complete evidence linked in the report.';
    }
    if ($lines !== [] && !empty($task['log'])) {
        $lines[] = '  Log: ' . $task['log'];
    }
    return $lines === [] ? '' : implode("\n", $lines) . "\n";
}

require_once __DIR__ . '/audit_process.php';
require_once __DIR__ . '/audit_performance.php';

/**
 * Bind release consistency to the tree actually observed before and after tests.
 * Missing identity is blocked; content changing during a run is a release failure.
 *
 * @param list<array{id:string,label:string,status:string,duration_seconds:float,counts?:array<string,int>,summary:string,log:?string,details:array<string,mixed>}> $tasks Normalized audit task results.
 * @param ?array{fingerprint?:string} $before Source identity captured before the audit, or null when unavailable.
 * @param ?array{fingerprint?:string} $after Source identity captured after the audit, or null when unavailable.
 * @return list<array{id:string,label:string,status:string,duration_seconds:float,counts?:array<string,int>,summary:string,log:?string,details:array<string,mixed>}> Tasks with release-consistency status and evidence updated when source identity is missing or changed.
 */
function bind_release_source_identity(
    array $tasks,
    ?array $before,
    ?array $after,
): array {
    $missing = !isset($before['fingerprint'], $after['fingerprint']);
    if (
        !$missing
        && hash_equals($before['fingerprint'], $after['fingerprint'])
    ) {
        return $tasks;
    }
    foreach ($tasks as &$task) {
        if ($task['id'] !== 'release-consistency') {
            continue;
        }
        $message = $missing
            ? 'Release source identity could not be captured; qualification cannot bind this audit.'
            : 'Release inputs changed during the audit; regenerate integrity data and rerun release.';
        if ($task['status'] !== STATUS_FAIL) {
            $task['status'] = $missing ? STATUS_BLOCKED : STATUS_FAIL;
        }
        $counter = $missing ? 'blocked' : 'failed';
        $task['counts'][$counter] = ($task['counts'][$counter] ?? 0) + 1;
        $task['summary'] .= ' ' . $message;
        $task['details']['problems'][] = $message;
    }
    unset($task);
    return $tasks;
}

/**
 * Return the repository root for the audit tooling.
 *
 * @return string Absolute repository path.
 */
function project_root(): string
{
    return dirname(__DIR__);
}

/**
 * Normalize a repository-relative path to forward slashes.
 *
 * @param string $path Filesystem path.
 * @param ?string $rootPath Optional repository root.
 * @return string Normalized path.
 */
function relative_path(string $path, ?string $rootPath = null): string
{
    $root = str_replace('\\', '/', rtrim($rootPath ?? project_root(), '/\\'));
    $normalized = str_replace('\\', '/', $path);
    if (str_starts_with($normalized, $root . '/')) {
        return substr($normalized, strlen($root) + 1);
    }

    return ltrim($normalized, '/');
}

/**
 * Parse the supported audit command-line options.
 *
 * @param list<string> $arguments Full command-line argument vector, including the script name.
 * @return array{profile:string,suite:?string,report:?string,json:?string,no_report:bool,help:bool,changed:bool,local-preflight:bool,local-winapp:bool,local-status:?string,diagnostic-inventory:?string,diagnostic-extra:?string,reuse-local-focused:?string} Normalized audit options; strings are supplied values and flags are booleans.
 */
function parse_options(array $arguments): array
{
    $options = [
        'profile' => 'full',
        'suite' => null,
        'report' => null,
        'json' => null,
        'no_report' => false,
        'help' => false,
        'changed' => false,
        'local-preflight' => false,
        'local-winapp' => false,
        'local-status' => null,
        'diagnostic-inventory' => null,
        'diagnostic-extra' => null,
        'reuse-local-focused' => null,
    ];

    for ($index = 1, $count = count($arguments); $index < $count; $index++) {
        $argument = (string) $arguments[$index];
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
            continue;
        }
        if ($argument === '--no-report') {
            $options['no_report'] = true;
            continue;
        }
        if ($argument === '--changed') {
            $options['changed'] = true;
            continue;
        }
        if ($argument === '--local-preflight') {
            $options['local-preflight'] = true;
            continue;
        }
        if ($argument === '--local-winapp') {
            $options['local-winapp'] = true;
            continue;
        }
        foreach (['profile', 'suite', 'report', 'json', 'local-status', 'diagnostic-inventory', 'diagnostic-extra', 'reuse-local-focused'] as $name) {
            $prefix = '--' . $name . '=';
            if (str_starts_with($argument, $prefix)) {
                $options[$name] = substr($argument, strlen($prefix));
                continue 2;
            }
            if ($argument === '--' . $name && isset($arguments[$index + 1])) {
                $options[$name] = (string) $arguments[++$index];
                continue 2;
            }
        }
        throw new \InvalidArgumentException('Unknown audit option: '
            . $argument);
    }

    return $options;
}

/**
 * Return true when the audit output explicitly represents a skipped test.
 *
 * @param string $output Captured process output.
 * @return bool True when the process intentionally skipped coverage.
 */
function output_is_skip(string $output): bool
{
    return preg_match('/(^|\R)\s*SKIP(?:\s|:)/i', $output) === 1;
}

/**
 * Parse the standard Python unittest summary into normalized audit counts.
 *
 * Successful unittest output ends with `OK` and failed output uses a `FAILED (...)`
 * trailer containing counters such as failures, errors, or skipped tests. Keeping
 * this parsing in the audit support library lets the console report useful counts
 * without exposing the full Python test log.
 *
 * @param string $output Combined unittest stdout and stderr.
 * @return array{total:?int,passed:?int,failed:int,errors:int,skipped:int} Parsed unittest counters; total and passed remain null when the summary is absent.
 */
function parse_python_unittest_summary(string $output): array
{
    $counts = [
        'total' => null,
        'passed' => null,
        'failed' => 0,
        'errors' => 0,
        'skipped' => 0,
    ];

    if (preg_match('/Ran\s+(\d+)\s+tests?/i', $output, $ranMatch) === 1) {
        $counts['total'] = (int) $ranMatch[1];
    }

    if (
        preg_match('/(?:FAILED|OK)\s*\(([^)]*)\)/i', $output, $trailerMatch)
        === 1
    ) {
        foreach ([
            'failures' => 'failed',
            'errors' => 'errors',
            'skipped' => 'skipped',
        ] as $sourceName => $targetName) {
            if (
                preg_match(
                    '/(?:^|,\s*)' . preg_quote($sourceName, '/') . '=(\d+)/i',
                    $trailerMatch[1],
                    $countMatch,
                ) === 1
            ) {
                $counts[$targetName] = (int) $countMatch[1];
            }
        }
    }

    if ($counts['total'] !== null) {
        $counts['passed'] = max(
            0,
            $counts['total'] - $counts['failed'] - $counts['errors']
                - $counts['skipped'],
        );
    }

    return $counts;
}

/**
 * Convert seconds to a compact human-readable duration.
 *
 * @param float $seconds Duration in seconds.
 * @return string Formatted duration.
 */
function format_duration(float $seconds): string
{
    if ($seconds < 0.01) {
        return '<0.01 s';
    }
    return number_format($seconds, 2, '.', '') . ' s';
}

/**
 * Return an executable path found on PATH or null when unavailable.
 *
 * @param string $name Executable name or explicit path.
 * @return ?string Resolved executable path.
 */
function find_executable(string $name): ?string
{
    if ($name === '') {
        return null;
    }

    if (str_contains($name, '/') || str_contains($name, '\\')) {
        return is_file($name) ? $name : null;
    }

    $pathValue = (string) getenv('PATH');
    if ($pathValue === '') {
        return null;
    }

    $extensions = [''];
    if (DIRECTORY_SEPARATOR === '\\') {
        $pathExtensions = (string) getenv('PATHEXT');
        $extensions = $pathExtensions !== ''
            ? array_values(array_filter(array_map('trim', explode(
                ';',
                $pathExtensions,
            ))))
            : ['.EXE', '.BAT', '.CMD'];
        array_unshift($extensions, '');
    }

    foreach (explode(PATH_SEPARATOR, $pathValue) as $directory) {
        $directory = trim($directory, " \t\n\r\0\x0B\"");
        if ($directory === '') {
            continue;
        }
        foreach ($extensions as $extension) {
            $candidate =
                rtrim($directory, '/\\')
                . DIRECTORY_SEPARATOR
                . $name
                . $extension;
            if (
                is_file($candidate)
                && (
                    DIRECTORY_SEPARATOR === '\\'
                    || is_executable($candidate)
                )
            ) {
                return $candidate;
            }
        }
    }

    return null;
}

/**
 * Resolve an executable using an environment override and fallback names.
 *
 * @param string $environmentVariable Override environment variable.
 * @param list<string> $fallbackNames Executable names to try in order.
 * @return ?string Resolved executable path.
 */
function resolve_executable(
    string $environmentVariable,
    array $fallbackNames,
): ?string {
    $override = trim((string) getenv($environmentVariable));
    if ($override !== '') {
        return find_executable($override);
    }
    foreach ($fallbackNames as $name) {
        $resolved = find_executable((string) $name);
        if ($resolved !== null) {
            return $resolved;
        }
    }
    return null;
}

/**
 * Return the first line of a successful tool version probe.
 * @param list<string> $command Command prefix.
 * @param list<string> $versionArgs Version arguments.
 * @return string Version or unavailable marker.
 */
function audit_tool_version(array $command, array $versionArgs): string
{
    $result = run_process(
        array_merge($command, $versionArgs),
        project_root(),
        10,
    );
    $output = trim($result['stdout'] . "\n" . $result['stderr']);
    if ($result['exit_code'] !== 0 || $output === '') {
        return 'unavailable';
    }
    $line = preg_split('/\R/', $output)[0] ?? $output;
    return trim($line);
}

/**
 * Return true when a command prefix starts a usable Python 3 interpreter.
 *
 * The probe deliberately executes the command instead of relying only on filesystem inspection.
 * Windows App Execution Aliases and launchers can be runnable from PATH even when PHP's is_file()
 * does not treat the exposed alias as a normal executable file.
 *
 * @param list<string> $commandPrefix Executable plus any launcher arguments that precede --version.
 * @param ?callable $runner Optional process runner used by regression tests.
 * @return bool True when the command reports a Python 3 version successfully.
 */
function python_command_is_usable(
    array $commandPrefix,
    ?callable $runner = null,
): bool {
    if ($commandPrefix === []) {
        return false;
    }

    $processRunner = $runner
    ?? static fn(array $command): array => run_process(
        $command,
        project_root(),
        5,
    );
    $process = $processRunner(array_merge($commandPrefix, ['--version']));
    if (
        !is_array($process)
        || (int) ($process['exit_code'] ?? 127) !== 0
        || !empty($process['timed_out'])
    ) {
        return false;
    }

    $output = trim(
        (string) ($process['stdout'] ?? '')
            . "\n"
            . (string) ($process['stderr'] ?? ''),
    );
    return (
        preg_match('/(?:^|\s)Python\s+3(?:\.\d+){1,2}(?:\s|$)/i', $output) === 1
    );
}

/**
 * Resolve the first runnable Python 3 command from ordered candidates.
 *
 * A filesystem resolver is still used when possible so normal installations are reported with
 * their concrete executable path. If that lookup returns null, the original command name is still
 * probed because Windows can resolve App Execution Aliases that are not visible as ordinary files.
 *
 * @param list<list<string>> $candidates Ordered command prefixes such as ['python'] or ['py', '-3'].
 * @param ?callable $finder Optional executable resolver used by regression tests.
 * @param ?callable $probe Optional command probe used by regression tests.
 * @return ?list<string> Resolved runnable command prefix, or null when no Python 3 command works.
 */
function resolve_python_command_from_candidates(
    array $candidates,
    ?callable $finder = null,
    ?callable $probe = null,
): ?array {
    $executableFinder =
        $finder ?? static fn(string $name): ?string => find_executable($name);
    $commandProbe = $probe
    ?? static fn(array $commandPrefix): bool => python_command_is_usable(
        $commandPrefix,
    );

    foreach ($candidates as $candidate) {
        if (!is_array($candidate) || $candidate === []) {
            continue;
        }

        $command = array_values(array_map('strval', $candidate));
        $executableName = $command[0];
        if ($executableName === '') {
            continue;
        }

        $resolved = $executableFinder($executableName);
        if (is_string($resolved) && $resolved !== '') {
            $command[0] = $resolved;
        }

        if ($commandProbe($command)) {
            return $command;
        }
    }

    return null;
}

/**
 * Return the preferred Python command prefix for the current host.
 *
 * @return ?array Command prefix, or null when Python is unavailable.
 */
function resolve_python_command(): ?array
{
    $override = trim((string) getenv('PHP_GALLERY_PYTHON'));
    if ($override !== '') {
        return resolve_python_command_from_candidates([[$override]]);
    }

    return resolve_python_command_from_candidates([
        ['python3'],
        ['python'],
        ['py', '-3'],
    ]);
}

/**
 * Specify the actual X11 screen used for native Linux WinApp qualification.
 * Type: string. Units: pixels and color-depth bits. Scope: the disposable Xvfb screen.
 * Consumers: audit_linux_winapp_command() and its Qt screen probe.
 * Rationale: the passing native Linux CI used XCB at 1280 by 1024 pixels and 24 bits.
 */
const AUDIT_WINAPP_LINUX_SCREEN = '1280x1024x24';

/**
 * Select the canonical Linux partition plan from the local integration launcher.
 * Type: string. Units: CLI flag. Scope: full Linux WinApp audit.
 * Consumers: Linux Qt preflight and the partitioned WinApp launcher.
 * Rationale: local qualification uses the hosted partition plan without claiming a hosted run.
 */
const AUDIT_WINAPP_LINUX_LOCAL_MODE = '--linux-local-integration';

/**
 * Allow for repeated interpreter startup in a local Linux partition.
 * Type: int. Units: seconds. Scope: one complete local Linux WinApp partition.
 * Consumers: central partitioned WinApp launcher.
 * Rationale: all 101 cases in partition nine took 202 seconds with the pinned
 *     XCB setup and isolated native processes. The wrapper allows 240 seconds.
 */
const AUDIT_WINAPP_LOCAL_LINUX_PARTITION_SECONDS = 240;

/**
 * Read the single CPython patch version consumed by Actions and local setup.
 * @param string $root Repository root owning the Actions version file.
 * @return string Exact CPython version in major.minor.patch form.
 * @throws \RuntimeException When the shared pin is unavailable or malformed.
 */
function audit_ci_python_version(string $root): string
{
    $pinPath = $root . '/.github/ci-python-version';
    $version = is_readable($pinPath) ? trim((string) file_get_contents($pinPath)) : '';
    if (preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
        throw new \RuntimeException('Expected an exact CPython version in .github/ci-python-version.');
    }
    return $version;
}

/**
 * Prepare and probe the Linux CI display and process isolation before any suite runs.
 *
 * @param list<string>|null $python Resolved Python command prefix, or null when unavailable.
 * @param string $root Repository root owning the WinApp dependency constraints.
 * @param bool $localIntegration Admit an ordinary local audit and require its dedicated venv.
 * @return array{command:list<string>,observation:string} Validated Xvfb prefix and measured runtime identity.
 * @throws \RuntimeException When the Linux WinApp environment cannot match CI.
 */
function audit_linux_winapp_command(?array $python, string $root, bool $localIntegration): array
{
    $xvfb = find_executable('xvfb-run');
    $env = find_executable('env');
    if ($python === null || $xvfb === null || $env === null || find_executable('xauth') === null) {
        throw new \RuntimeException('Install Python, xvfb-run and xauth as described in TESTING.md.');
    }
    $temporary = realpath(sys_get_temp_dir());
    $temporaryStat = $temporary === false ? false : @lstat($temporary);
    if ($temporaryStat === false || $temporaryStat['ino'] <= 0 || !is_writable($temporary)) {
        throw new \RuntimeException('Set TMPDIR to a writable directory on a filesystem with positive inode numbers.');
    }

    $command = [
        $xvfb, '-a', '-s', '-screen 0 ' . AUDIT_WINAPP_LINUX_SCREEN, $env,
        '-u', 'PYTHONPYCACHEPREFIX',
        '-u', 'PYTHONPATH',
        '-u', 'PYTHONOPTIMIZE',
        '-u', 'QT_QPA_PLATFORMTHEME',
        '-u', 'QT_QUICK_BACKEND',
        '-u', 'QT_SCALE_FACTOR',
        '-u', 'QT_SCREEN_SCALE_FACTORS',
        'QT_QPA_PLATFORM=xcb',
        'PYTHONDONTWRITEBYTECODE=1',
        'PYTHONNOUSERSITE=1',
        'PHP_GALLERY_AUDIT_WINAPP_LINUX_QT_SPLIT=1',
        'PHP_GALLERY_WINAPP_SOURCE_PROFILE=pyside6',
        ...$python,
    ];
    $probe = <<<'PYTHON'
from compileall import compile_dir
from importlib.metadata import PackageNotFoundError, version
import os
from pathlib import Path
from platform import python_version
from py_compile import PycInvalidationMode
import sys
from time import perf_counter

expected_version, mode, geometry, partitions = sys.argv[1:]
if sys.implementation.name != "cpython" or python_version() != expected_version:
    raise SystemExit(f"Use CPython {expected_version} for Linux WinApp Qt "
                     f"(found {sys.implementation.name} {python_version()}).")
if mode and sys.prefix == sys.base_prefix:
    raise SystemExit("Select the dedicated Linux WinApp qualification virtual environment.")

pins = {}
for path in ("winapp/constraints.txt", "winapp/requirements-qt.txt", ".github/ci-linux-python-constraints.txt"):
    for line in Path(path).read_text(encoding="utf-8").splitlines():
        package, separator, pinned = line.partition("==")
        value, _, marker = pinned.partition(";")
        if separator and not package.startswith("#") and marker.strip() in ('', 'sys_platform == "linux"'):
            pins[package] = value.strip()
packages = ("Pillow", "pystray", "python-xlib", "reportlab", "pypdf", "polib", "charset-normalizer", "six",
            "PySide6-Essentials", "shiboken6")
for package in packages:
    if package not in pins:
        raise SystemExit(f"Missing qualification pin for {package}.")
    try:
        installed = version(package)
    except PackageNotFoundError:
        installed = "missing"
    if installed != pins[package]:
        raise SystemExit(f"{package}: expected {pins[package]}, found {installed}. "
                         "Install winapp/requirements.txt with the selected Python.")

from PySide6.QtGui import QFontDatabase, QFontInfo
from PySide6.QtWidgets import QApplication

app = QApplication([])
if app.platformName() != "xcb" or app.primaryScreen() is None:
    raise SystemExit("Expected the xcb Qt backend and a working Xvfb screen.")
screen = app.primaryScreen()
observed = f"{screen.size().width()}x{screen.size().height()}x{screen.depth()}"
if observed != geometry:
    raise SystemExit(f"Expected Xvfb screen {geometry}, found {observed}.")
font = QFontInfo(app.font())
if not QFontDatabase.hasFamily("DejaVu Sans") or font.fixedPitch():
    raise SystemExit(f"Install fonts-dejavu-core and enable a proportional Qt desktop font "
                     f"(found {font.family()}).")

# Refresh only repository Python bytecode. Installed packages keep their own cache.
# A checked source hash invalidates equal-length edits with preserved timestamps.
cache_start = perf_counter()
for source in ("winapp/tests", "winapp/uploader"):
    if not compile_dir(source, quiet=1, force=True, invalidation_mode=PycInvalidationMode.CHECKED_HASH):
        raise SystemExit(f"Could not prepare checked source bytecode for {source}.")
from scripts.audit_winapp_partitioned import (
    LINUX_QT_LOCAL_MODE, LINUX_QT_SPLIT_ENV, linux_qt_split_enabled,
)

if not linux_qt_split_enabled(
    os.environ.get(LINUX_QT_SPLIT_ENV), sys.platform, os.environ.get("GITHUB_ACTIONS"),
    os.environ.get("PHP_GALLERY_WINAPP_BASELINE_DIR"),
    os.environ.get("PHP_GALLERY_AUDIT_WINAPP_WINDOWS_MODE", ""),
    local_integration=mode == LINUX_QT_LOCAL_MODE, partition_count=int(partitions),
):
    raise SystemExit("The Linux WinApp partition mode is unavailable.")
print(f"Linux WinApp Qt preflight: Python {python_version()}, Qt {version('PySide6-Essentials')}, "
      f"xcb {observed}, {font.family()}, CI process split, "
      f"checked source bytecode {perf_counter() - cache_start:.2f}s.")
PYTHON;
    $result = run_process([
        ...$command, '-c', $probe, audit_ci_python_version($root),
        $localIntegration ? AUDIT_WINAPP_LINUX_LOCAL_MODE : '',
        AUDIT_WINAPP_LINUX_SCREEN, (string) AUDIT_WINAPP_PARTITION_COUNT,
    ], $root);
    if ($result['exit_code'] !== 0 || $result['timed_out']) {
        $details = trim(audit_process_output($result));
        throw new \RuntimeException(
            $details === '' ? 'The disposable Xvfb display did not start.' : $details,
        );
    }
    return ['command' => $command, 'observation' => trim($result['stdout'])];
}

/**
 * Return an installed Chromium-family browser path when one can be identified safely.
 *
 * PHP_GALLERY_BROWSER=disabled explicitly opts out without automatic discovery.
 * @return ?string Browser executable path, or null when explicitly disabled or unavailable.
 */
function resolve_browser_executable(): ?string
{
    $override = trim((string) getenv('PHP_GALLERY_BROWSER'));
    if ($override === 'disabled') {
        return null;
    }
    if ($override !== '') {
        return find_executable($override);
    }

    // Chromium's normal sandbox refuses root execution. Do not auto-select a browser in root-owned
    // CI/agent containers; release reporting records browser coverage as SKIP instead of weakening sandboxing.
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        return null;
    }

    foreach ([
        'google-chrome',
        'google-chrome-stable',
        'chromium',
        'chromium-browser',
        'microsoft-edge',
        'msedge',
    ] as $name) {
        $resolved = find_executable($name);
        if ($resolved !== null) {
            return $resolved;
        }
    }

    $candidates = DIRECTORY_SEPARATOR === '\\'
        ? [
            getenv('PROGRAMFILES')
                . '\\Google\\Chrome\\Application\\chrome.exe',
            getenv('PROGRAMFILES(X86)')
                . '\\Google\\Chrome\\Application\\chrome.exe',
            getenv('LOCALAPPDATA')
                . '\\Google\\Chrome\\Application\\chrome.exe',
            getenv('PROGRAMFILES')
                . '\\Microsoft\\Edge\\Application\\msedge.exe',
            getenv('PROGRAMFILES(X86)')
                . '\\Microsoft\\Edge\\Application\\msedge.exe',
        ]
        : [
            '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
            '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
            '/usr/bin/google-chrome',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
        ];

    foreach ($candidates as $candidate) {
        if (is_string($candidate) && $candidate !== '' && is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Execute a process with captured output and a hard timeout.
 *
 * @param array<int,string> $command Executable followed by arguments.
 * @param string $cwd Working directory.
 * @param int $timeoutSeconds Timeout in seconds; defaults to 30.
 * @return array{exit_code:int,stdout:string,stderr:string,timed_out:bool,blocked?:bool,duration:float} Process result.
 */
function run_process(
    array $command,
    string $cwd,
    int $timeoutSeconds = AUDIT_RUN_PROCESS_DEFAULT_TIMEOUT_SECONDS,
): array {
    return run_process_pool(
        [['command' => $command, 'timeout' => $timeoutSeconds]],
        $cwd,
        1,
    )[0];
}

/**
 * Check each source file in an isolated child within the shared worker limit.
 *
 * @param list<string> $files Ordered absolute source paths, passed as literal arguments.
 * @param list<string> $commandPrefix Syntax checker executable and flags.
 * @param string $cwd Child working directory.
 * @param int $workers Maximum concurrent children from one through eight.
 * @param int $timeoutSeconds Independent deadline in seconds for each started checker. Rationale: bound syntax-only children to the existing 15-second lint budget.
 * @return list<array<string,mixed>> Captured checker outcomes in source-path order.
 */
function run_file_checks(
    array $files,
    array $commandPrefix,
    string $cwd,
    int $workers,
    int $timeoutSeconds,
): array {
    $jobs = array_map(static fn(string $file): array => [
        'command' => array_merge($commandPrefix, [$file]),
        'timeout' => $timeoutSeconds,
    ], $files);
    return run_process_pool($jobs, $cwd, $workers);
}

/**
 * Check JavaScript sources with explicit Node parse modes.
 *
 * Node 22 can return success for malformed ES module syntax in a .js file
 * when it infers the module format. Try the module grammar explicitly, then
 * allow ordinary .js scripts to pass with module inference disabled.
 *
 * @param list<string> $files Ordered absolute .js, .mjs or .cjs source paths.
 * @param string $node Node executable selected by the audit.
 * @param string $cwd Child working directory.
 * @param int $workers Maximum concurrently running syntax checks.
 * @param int $timeoutSeconds Deadline in seconds for each parser invocation.
 * @return list<array{exit_code:int,stdout:string,stderr:string,timed_out:bool,blocked?:bool,duration:float}> One result per source in input order.
 */
function run_javascript_file_checks(
    array $files,
    string $node,
    string $cwd,
    int $workers,
    int $timeoutSeconds,
): array {
    $moduleResults = run_file_checks(
        $files,
        [$node, ...JAVASCRIPT_MODULE_LINT_OPTIONS],
        $cwd,
        $workers,
        $timeoutSeconds,
    );
    $scriptFiles = [];
    foreach ($moduleResults as $index => $result) {
        if (
            $result['exit_code'] !== 0
            && !$result['timed_out']
            && !($result['blocked'] ?? false)
            && strtolower(pathinfo($files[$index], PATHINFO_EXTENSION)) === 'js'
        ) {
            $scriptFiles[$index] = $files[$index];
        }
    }
    $scriptIndices = array_keys($scriptFiles);
    foreach (run_file_checks(
        array_values($scriptFiles),
        [$node, ...JAVASCRIPT_SCRIPT_LINT_OPTIONS],
        $cwd,
        $workers,
        $timeoutSeconds,
    ) as $index => $result) {
        if ($result['exit_code'] === 0 && !$result['timed_out']) {
            $moduleResults[$scriptIndices[$index]] = $result;
        }
    }
    return $moduleResults;
}

/**
 * Return deterministic files with one of the requested extensions.
 *
 * @param string $rootPath Repository root.
 * @param list<string> $extensions Lowercase extensions without a dot.
 * @param list<string> $excludedDirectories Directory basenames excluded anywhere.
 * @return list<string> Absolute file paths matching the requested extensions.
 */
function discover_files(
    string $rootPath,
    array $extensions,
    array $excludedDirectories = [],
): array {
    $extensionMap = array_fill_keys(array_map('strtolower', $extensions), true);
    $excludedMap = array_fill_keys($excludedDirectories, true);
    $files = [];
    $directory = new \RecursiveDirectoryIterator(
        $rootPath,
        \FilesystemIterator::SKIP_DOTS,
    );
    $filter = new \RecursiveCallbackFilterIterator(
        $directory,
        static function (\SplFileInfo $current) use ($excludedMap): bool {
            if (
                $current->isDir()
                && isset($excludedMap[$current->getBasename()])
            ) {
                return false;
            }
            return true;
        },
    );
    $iterator = new \RecursiveIteratorIterator($filter);

    foreach ($iterator as $fileInfo) {
        if (!$fileInfo instanceof \SplFileInfo || !$fileInfo->isFile()) {
            continue;
        }
        $extension = strtolower($fileInfo->getExtension());
        if (isset($extensionMap[$extension])) {
            $files[] = $fileInfo->getPathname();
        }
    }
    sort($files, SORT_STRING);
    return $files;
}

/**
 * Return changed paths reported by Git, optionally from an immutable base commit.
 *
 * @param string $rootPath Repository root.
 * @param ?string $baseSha Full commit SHA whose committed tree is the comparison base; null compares the worktree with HEAD.
 * @return list<string>|null Repository-relative paths, or null when Git evidence is unavailable or incomplete.
 */
function git_changed_paths(string $rootPath, ?string $baseSha = null): ?array
{
    $git = resolve_executable('PHP_GALLERY_GIT', ['git']);
    if ($git === null || !file_exists($rootPath . '/.git')) {
        return null;
    }
    // Worktree diff can refresh stat entries even with optional Git locks disabled.
    $read = [$git, '--no-optional-locks', '-c', 'diff.autoRefreshIndex=false'];

    if ($baseSha !== null) {
        if (preg_match('/^[a-f0-9]{40}(?:[a-f0-9]{24})?$/D', $baseSha) !== 1) {
            return null;
        }
        $resolvedBase = run_process(
            [...$read, 'rev-parse', '--verify', $baseSha . '^{commit}'],
            $rootPath,
            15,
        );
        if (
            $resolvedBase['exit_code'] !== 0
            || trim($resolvedBase['stdout']) !== $baseSha
        ) {
            return null;
        }
        $ancestry = run_process(
            [...$read, 'merge-base', '--is-ancestor', $baseSha, 'HEAD'],
            $rootPath,
            15,
        );
        if ($ancestry['exit_code'] !== 0) {
            return null;
        }
        $committed = run_process(
            [
                ...$read,
                'diff',
                '--name-only',
                '-z',
                '--no-renames',
                $baseSha,
                'HEAD',
                '--',
            ],
            $rootPath,
            15,
        );
        if ($committed['exit_code'] !== 0) {
            return null;
        }
    } else {
        $committed = ['stdout' => ''];
    }
    $tracked = run_process(
        [...$read, 'diff', '--name-only', '-z', '--no-renames', 'HEAD', '--'],
        $rootPath,
        15,
    );
    $untracked = run_process(
        [...$read, 'ls-files', '--others', '--exclude-standard', '-z'],
        $rootPath,
        15,
    );
    if ($tracked['exit_code'] !== 0 || $untracked['exit_code'] !== 0) {
        return null;
    }

    $paths = [];
    foreach ([
        $committed['stdout'],
        $tracked['stdout'],
        $untracked['stdout'],
    ] as $output) {
        if ($output !== '' && !str_ends_with($output, "\0")) {
            return null;
        }
        foreach (explode("\0", $output) as $path) {
            // Git's NUL-delimited paths already use repository separators;
            // whitespace belongs to the filename and must survive selection.
            if ($path !== '') {
                $paths[] = $path;
            }
        }
    }

    return array_values(array_unique($paths));
}

/**
 * Select complete lint inputs, expanding evaluator/configuration changes to the whole source tree.
 *
 * @param string $rootPath Repository or isolated fixture root.
 * @param list<string> $extensions Source extensions without leading dots.
 * @param bool $changedOnly Whether the caller requested immutable-delta selection.
 * @param ?string $baseSha Immutable ancestor commit, or null for local working-tree feedback.
 * @param bool $requireGitEvidence Whether absent baseline evidence must block.
 * @param ?array<string,string> $admittedSources Current source inventory keyed by relative path, or null for the existing hosted lint surface.
 * @return array{files:list<string>,fallback:bool,blocked:bool,reason:string} Complete source paths and explicit selection evidence.
 */
function select_lint_targets(
    string $rootPath,
    array $extensions,
    bool $changedOnly,
    ?string $baseSha,
    bool $requireGitEvidence,
    ?array $admittedSources = null,
): array {
    $reason = 'whole-tree';
    if ($changedOnly) {
        $changed = $requireGitEvidence && $baseSha === null
            ? null
            : git_changed_paths($rootPath, $baseSha);
        if ($changed === null && $requireGitEvidence) {
            return [
                'files' => [],
                'fallback' => false,
                'blocked' => true,
                'reason' => 'immutable-baseline-unavailable',
            ];
        }
        $reason = $changed === null
            ? 'git-unavailable-full-tree'
            : 'immutable-delta';
        $authorityChanged = $changed === null
            ? []
            : array_values(array_filter(
                $changed,
                static fn(string $path): bool => (
                    preg_match(
                        '~^(?:scripts/(?:audit[^/]*|cli_guard[.]php|check_source_documentation[.]php|source_contract_debt_baseline[.]json|source_contracts/.*)|[.]github/workflows/.*[.]ya?ml|[.]gitattributes|[.]node-version|[.]nvmrc|[.]user[.]ini|php[.]ini|package[.]json)$~D',
                        $path,
                    ) === 1
                ),
            ));
        if ($authorityChanged !== []) {
            $reason =
                'evaluator-or-configuration-change: '
                . implode(', ', $authorityChanged);
        } elseif ($changed !== null) {
            $extensionMap = array_fill_keys(
                array_map('strtolower', $extensions),
                true,
            );
            $files = [];
            foreach ($changed as $relative) {
                $absolute = $rootPath . '/' . $relative;
                if (
                    isset(
                        $extensionMap[strtolower(pathinfo(
                            $relative,
                            PATHINFO_EXTENSION,
                        ))],
                    )
                    && ($admittedSources === null ? is_file($absolute) : isset($admittedSources[$relative]))
                ) {
                    $files[] = $absolute;
                }
            }
            sort($files, SORT_STRING);
            return [
                'files' => array_values(array_unique($files)),
                'fallback' => false,
                'blocked' => false,
                'reason' => $reason,
            ];
        }
    }
    if ($admittedSources !== null) {
        $files = array_keys(array_filter(
            $admittedSources,
            static fn(string $extension): bool => in_array($extension, $extensions, true),
        ));
        return [
            'files' => array_map(static fn(string $path): string => $rootPath . '/' . $path, $files),
            'fallback' => $changedOnly,
            'blocked' => false,
            'reason' => $reason,
        ];
    }
    return [
        'files' => discover_files($rootPath, $extensions, [
            '.git',
            // The local qualification runner installs Python and Qt packages here.
            '.agent-local',
            '.idea',
            '.vscode',
            'cache',
            'data',
            'galleries',
            'deploy',
            'node_modules',
            'vendor',
            '__pycache__',
            '.pytest_cache',
            '.venv',
            'venv',
        ]),
        'fallback' => $changedOnly,
        'blocked' => false,
        'reason' => $reason,
    ];
}

/**
 * Delegate packaging only to required native Linux/Windows same-candidate owners.
 *
 * This reports delegation, never a local PASS or authorization to change protected
 * refs. Owner-selected feature workflows qualify their exact prepared candidate;
 * independent advisory macOS packaging never establishes required FULL success.
 *
 * @param list<string> $suites Selected central suites before ownership delegation.
 * @param string $profile Central full or release profile being executed.
 * @param array<string,string> $environment Current Actions process identity.
 * @param ?string $actualHead Checked-out immutable candidate SHA.
 * @return array{suites:list<string>,delegated_to_packaging:list<string>} Executed suites and explicit required-owner delegation.
 */
function audit_hosted_packaging_ownership(
    array $suites,
    string $profile,
    array $environment,
    ?string $actualHead,
): array {
    $result = ['suites' => $suites, 'delegated_to_packaging' => []];
    if (
        !in_array($profile, ['full', 'release'], true)
        || ($environment['GITHUB_ACTIONS'] ?? '') !== 'true'
        || ($environment['GITHUB_REPOSITORY'] ?? '') !== 'klusik/PHP_gallery'
        || !in_array(
            $environment['GITHUB_JOB'] ?? '',
            ['real-database-browser', 'runtime-compatibility', 'release-audit'],
            true,
        )
        || ($environment['PHP_GALLERY_PACKAGING_OWNER'] ?? '')
            !== 'production-package'
        || !is_string($actualHead)
        || preg_match('/^[a-f0-9]{40}$/D', $actualHead) !== 1
        || ($environment['PHP_GALLERY_PACKAGING_CANDIDATE'] ?? '')
            !== $actualHead
        || count(array_keys($suites, 'packaging', true)) !== 1
    ) {
        return $result;
    }
    $result['suites'] = array_values(array_diff($suites, ['packaging']));
    $result['delegated_to_packaging'] = ['packaging'];
    return $result;
}

/**
 * Return a single task result in the normalized report shape.
 *
 * @param string $id Stable task identifier.
 * @param string $label Human-readable task label.
 * @param string $status PASS, FAIL, SKIP, or BLOCKED.
 * @param float $duration Duration in seconds.
 * @param array<string,int> $counts Optional named result counts.
 * @param string $summary Compact result summary.
 * @param ?string $logPath Repository-relative detailed log path.
 * @param array<string,mixed> $details Additional structured task details.
 * @return array{id:string,label:string,status:string,duration_seconds:float,counts:array<string,int>,summary:string,log:?string,details:array<string,mixed>} Normalized task result.
 */
function task_result(
    string $id,
    string $label,
    string $status,
    float $duration,
    array $counts = [],
    string $summary = '',
    ?string $logPath = null,
    array $details = [],
): array {
    return [
        'id' => $id,
        'label' => $label,
        'status' => $status,
        'duration_seconds' => round($duration, 4),
        'counts' => $counts,
        'summary' => $summary,
        'log' => $logPath,
        'details' => $details,
    ];
}

/**
 * Identify mandatory PHP regression children without an unambiguous successful result.
 *
 * The central audit may report PASS while unrelated optional children SKIP.
 * Required disposable-database coverage must instead have an individual PASS,
 * a zero child exit code, and no timeout in the structured report.
 *
 * @param array{id?:string,status?:string,counts?:array<string,int>,details?:array{tests?:list<array{name?:string,status?:string,exit_code?:int,timed_out?:bool}>}} $regression Structured evidence from an admitted PHP audit suite.
 * @param list<string> $requiredTests Mandatory standalone PHP test basenames.
 * @param ?string $expectedSuite Exact suite selected by the central capacity registry, or null for a routine suite.
 * @return list<string> Names without verified PASS, or all required names for malformed evidence.
 */
function missing_required_php_test_passes(
    array $regression,
    array $requiredTests,
    ?string $expectedSuite = null,
): array {
    $tests = $regression['details']['tests'] ?? null;
    $reportedCounts = $regression['counts'] ?? null;
    $suiteIds = $expectedSuite === null
        ? ['php-fast', 'php-regression', 'packaging', 'gallery-request']
        : [$expectedSuite];
    if (
        !in_array($regression['id'] ?? null, $suiteIds, true)
        || ($regression['status'] ?? null) !== STATUS_PASS
        || !is_array($tests)
        || !array_is_list($tests)
        || !is_array($reportedCounts)
        || ($reportedCounts['total'] ?? null) !== count($tests)
    ) {
        return $requiredTests;
    }

    $observed = [];
    $counts = ['passed' => 0, 'failed' => 0, 'skipped' => 0, 'blocked' => 0];
    foreach ($tests as $test) {
        if (
            !is_array($test)
            || !is_string($test['name'] ?? null)
            || basename($test['name']) !== $test['name']
            || !str_ends_with($test['name'], '_test.php')
            || array_key_exists($test['name'], $observed)
            || !is_int($test['exit_code'] ?? null)
            || !is_bool($test['timed_out'] ?? null)
        ) {
            return $requiredTests;
        }
        $counter = match ($test['status'] ?? null) {
            STATUS_PASS => 'passed',
            STATUS_FAIL => 'failed',
            STATUS_SKIP => 'skipped',
            STATUS_BLOCKED => 'blocked',
            default => null,
        };
        if ($counter === null) {
            return $requiredTests;
        }
        $counts[$counter]++;
        $observed[$test['name']] =
            $counter === 'passed'
            && $test['exit_code'] === 0
            && !$test['timed_out'];
    }
    foreach ($counts as $counter => $value) {
        if (($reportedCounts[$counter] ?? null) !== $value) {
            return $requiredTests;
        }
    }

    $missing = [];
    foreach ($requiredTests as $testName) {
        if (($observed[$testName] ?? false) !== true) {
            $missing[] = $testName;
        }
    }
    return $missing;
}

/**
 * Match exact allowed skip markers in normalized PHP child gaps.
 *
 * A SKIP child may print successful checks before its final skip marker. Keep
 * that captured output while requiring one exact registered marker and reason.
 *
 * @param list<string> $actualGaps Normalized `<test name>: <child output>` gaps.
 * @param array<string,string> $allowedSkips Map of exact child basename to its registered final SKIP marker and reason.
 * @return bool True only when each allowed child appears once with one exact trailing reason and no other gaps.
 */
function audit_database_skip_gaps_match(
    array $actualGaps,
    array $allowedSkips,
): bool {
    if (count($actualGaps) !== count($allowedSkips)) {
        return false;
    }

    $matchedNames = [];
    foreach ($actualGaps as $gap) {
        if (!is_string($gap)) {
            return false;
        }

        $matchedName = null;
        foreach ($allowedSkips as $name => $reason) {
            if (
                !is_string($name)
                || basename($name) !== $name
                || !is_string($reason)
                || $reason === ''
                || !str_starts_with($gap, $name . ': ')
            ) {
                continue;
            }
            if ($matchedName !== null) {
                return false;
            }
            $matchedName = $name;
        }

        if (
            $matchedName === null
            || isset($matchedNames[$matchedName])
            || !str_ends_with($gap, $allowedSkips[$matchedName])
            || preg_match_all('/\\bSKIP(?::|\\s)/i', $gap) !== 1
        ) {
            return false;
        }
        $reason = $allowedSkips[$matchedName];
        $prefix = substr(
            $gap,
            strlen($matchedName) + 2,
            strlen($gap) - strlen($matchedName) - 2 - strlen($reason),
        );
        if ($prefix !== '' && (
            $matchedName !== 'cli_http_boundary_test.php'
            || !str_starts_with(
                $prefix,
                'Public HTTP opportunities without Admin, cron, JavaScript or response detachment: PASS ',
            )
            || preg_match('/\\b(?:FAIL|BLOCKED|ERROR|TIMEOUT|TIMED OUT)\\b/i', $prefix) === 1
            || preg_match('/\\bPASS\\s*$/i', rtrim($prefix)) !== 1
        )) {
            return false;
        }
        $matchedNames[$matchedName] = true;
    }

    return count($matchedNames) === count($allowedSkips);
}

/**
 * Delegate the repeated generated-artifact freshness suite only in an identified
 * hosted disposable database audit. The preflight is an existing required native
 * job on the same prepared candidate SHA. Shared database profiles retain their
 * own registered full PHP and runtime suites; delegation is not a local PASS.
 *
 * @param array<string,list<string>> $profiles Central audit profile definitions.
 * @param string $profile Selected audit profile.
 * @param array<string,string> $environment Current process environment.
 * @return array{suites:list<string>,delegated_to_preflight:list<string>} Executed suites and delegation labels.
 */
function audit_hosted_full_suite_ownership(
    array $profiles,
    string $profile,
    array $environment,
): array {
    $suites = $profiles[$profile] ?? [];
    $result = ['suites' => $suites, 'delegated_to_preflight' => []];
    $requiredEnvironment = [
        'GITHUB_ACTIONS' => 'true',
        'GITHUB_REPOSITORY' => 'klusik/PHP_gallery',
        'GALLERY_WORKFLOW_ENABLE' => 'disposable-only',
        'GALLERY_WORKFLOW_REQUIRED' => '1',
        'GALLERY_WORKFLOW_DB_HOST' => '127.0.0.1',
        'GALLERY_WORKFLOW_DB_PORT' => '13316',
        'GALLERY_WORKFLOW_DB_USER' => 'gallery_workflow_runner',
        'GALLERY_RUNTIME_NORMALIZATION' => 'unicode',
        'GALLERY_SESSION_REQUIRED' => '1',
    ];
    if ($profile !== 'full') {
        return $result;
    }
    foreach ($requiredEnvironment as $name => $value) {
        if (($environment[$name] ?? null) !== $value) {
            return $result;
        }
    }
    // Every retained mandatory owner must still contain exactly one manifest.
    foreach (['candidate-preflight', 'full', 'release'] as $owner) {
        $ownedSuites = $profiles[$owner] ?? null;
        if (
            !is_array($ownedSuites)
            || count(array_keys($ownedSuites, 'manifest', true)) !== 1
        ) {
            return $result;
        }
    }
    $result['suites'] = array_values(array_diff($suites, ['manifest']));
    $result['delegated_to_preflight'] = ['manifest'];
    return $result;
}

/**
 * Validate a hosted source, portable, sharded-PHP or shared-database FULL owner.
 *
 * The owner and workflow candidate are explicit inputs so an owner cannot claim
 * qualification for another checkout or run outside the intended workflow.
 *
 * @param array<string,string> $environment Current process environment.
 * @param string $profile Selected central profile name.
 * @param ?string $actualHead Immutable checked-out Git HEAD SHA, or null when unavailable.
 * @param ?string $comparisonBase Resolved immutable comparison-base SHA, or null when unavailable.
 * @param int $shardCount Centrally registered PHP shard count.
 * @return array{valid:bool,index:?int,total:?int,owner:?string,candidate:?string,database:?string,error:?string} Validated owner binding, optional database identity and shard coordinates, or a diagnostic.
 */
function audit_hosted_parallel_owner(
    array $environment,
    string $profile,
    ?string $actualHead,
    ?string $comparisonBase,
    int $shardCount,
): array {
    $owners = [
        'source-contracts' => [
            'variable' => 'PHP_GALLERY_SOURCE_OWNER',
            'value' => 'shared-source-contracts',
        ],
        'portable' => [
            'variable' => 'PHP_GALLERY_PORTABLE_OWNER',
            'value' => 'portable-node-winapp',
        ],
        'hosted-full' => [
            'variable' => 'PHP_GALLERY_AUDIT_OWNER',
            'value' => 'hosted-full',
        ],
        'hosted-full-db' => [
            'variable' => 'PHP_GALLERY_AUDIT_OWNER',
            'value' => 'hosted-full-db',
        ],
    ];
    $ownerDefinition = $owners[$profile] ?? null;
    if (!is_array($ownerDefinition)) {
        return [
            'valid' => false,
            'index' => null,
            'total' => null,
            'owner' => null,
            'candidate' => null,
            'database' => null,
            'error' => 'Profile is not a hosted parallel owner.',
        ];
    }
    $candidate = $environment['PHP_GALLERY_AUDIT_CANDIDATE'] ?? '';
    $owner = $environment[$ownerDefinition['variable']] ?? '';
    $database = null;
    if (
        ($environment['GITHUB_ACTIONS'] ?? '') !== 'true'
        || ($environment['GITHUB_REPOSITORY'] ?? '') !== 'klusik/PHP_gallery'
    ) {
        $error = 'Parallel owner profiles require the trusted PHP_gallery GitHub Actions repository.';
    } elseif (
        $actualHead === null
        || preg_match('/^[a-f0-9]{40}$/D', $actualHead) !== 1
        || $candidate !== $actualHead
    ) {
        $error = 'PHP_GALLERY_AUDIT_CANDIDATE must equal the checked-out immutable HEAD SHA.';
    } elseif (
        $comparisonBase === null
        || preg_match('/^[a-f0-9]{40}$/D', $comparisonBase) !== 1
        || $comparisonBase === $actualHead
    ) {
        $error = 'Parallel owner profiles require a distinct resolved immutable comparison-base SHA.';
    } elseif ($owner !== $ownerDefinition['value']) {
        $error =
            $ownerDefinition['variable']
            . ' must equal '
            . $ownerDefinition['value']
            . '.';
    } elseif ($profile === 'hosted-full-db'
        && !in_array($environment['GALLERY_WORKFLOW_CI_DATABASE'] ?? '',
            ['mysql:8.4', 'mariadb:10.11', 'mariadb:11.4'], true)) {
        $error = 'Shared full database owner must identify one registered database engine.';
    } elseif (
        in_array($profile, ['hosted-full', 'hosted-full-db'], true)
        && (
            ($environment['PHP_GALLERY_SOURCE_OWNER'] ?? '')
            !== 'shared-source-contracts'
            || ($environment['PHP_GALLERY_PORTABLE_OWNER'] ?? '')
            !== 'portable-node-winapp'
        )
    ) {
        $error = 'Hosted FULL shards must bind the required shared source and portable owners.';
    } else {
        $error = null;
        if ($profile === 'hosted-full-db') {
            $database = $environment['GALLERY_WORKFLOW_CI_DATABASE'];
        }
    }
    $index = null;
    $total = null;
    if ($profile === 'hosted-full') {
        $indexText = $environment['PHP_GALLERY_AUDIT_SHARD_INDEX'] ?? '';
        $totalText = $environment['PHP_GALLERY_AUDIT_SHARD_TOTAL'] ?? '';
        if (
            preg_match('/^[1-9][0-9]*$/D', $indexText) !== 1
            || preg_match('/^[1-9][0-9]*$/D', $totalText) !== 1
            || (int) $totalText !== $shardCount
            || (int) $indexText < 1
            || (int) $indexText > $shardCount
        ) {
            $error ??= 'Hosted FULL shard index and total must identify one registered one-based shard.';
        } else {
            $index = (int) $indexText;
            $total = (int) $totalText;
        }
    } elseif (
        isset($environment['PHP_GALLERY_AUDIT_SHARD_INDEX'])
        || isset($environment['PHP_GALLERY_AUDIT_SHARD_TOTAL'])
    ) {
        $error ??= 'PHP shard coordinates are supported only by the hosted-full profile.';
    }
    return [
        'valid' => $error === null,
        'index' => $index,
        'total' => $total,
        'owner' => $owner,
        'candidate' => $candidate,
        'database' => $database,
        'error' => $error,
    ];
}

/**
 * Assign sorted PHP regression filenames to deterministic, disjoint hosted shards.
 *
 * The registry remains the sole source of test membership: callers pass the
 * discovered standalone test names and each shard receives every Nth name.
 *
 * @param list<string> $testNames Unique standalone PHP regression filenames.
 * @param int $oneBasedIndex Requested shard number from one through total.
 * @param int $total Number of registered shards.
 * @return list<string> Sorted test filenames owned by the requested shard.
 */
function audit_partition_php_tests(
    array $testNames,
    int $oneBasedIndex,
    int $total,
): array {
    if ($total < 1 || $oneBasedIndex < 1 || $oneBasedIndex > $total) {
        throw new \InvalidArgumentException(
            'PHP regression shard coordinates are outside the registered range.',
        );
    }
    $names = array_values($testNames);
    foreach ($names as $name) {
        if (
            !is_string($name)
            || preg_match('/^[a-z0-9_]+_test[.]php$/D', $name) !== 1
        ) {
            throw new \InvalidArgumentException(
                'PHP regression shard input contains an invalid test filename.',
            );
        }
    }
    if (count($names) !== count(array_unique($names))) {
        throw new \InvalidArgumentException(
            'PHP regression shard input contains duplicate test filenames.',
        );
    }
    sort($names, SORT_STRING);
    $selected = [];
    foreach ($names as $offset => $name) {
        if (($offset % $total) === ($oneBasedIndex - 1)) {
            $selected[] = $name;
        }
    }
    return $selected;
}

/**
 * Require exactly one successful native central-audit suite result.
 *
 * An aggregate PASS must not conceal a skipped, missing, failed or duplicated
 * generated-artifact freshness check in the required candidate preflight.
 *
 * @param list<array<string,mixed>> $tasks Executed central audit tasks.
 * @param string $suiteId Required suite ID.
 * @return bool Whether the suite was observed exactly once with an individual PASS.
 */
function audit_required_suite_pass(array $tasks, string $suiteId): bool
{
    $observed = 0;
    foreach ($tasks as $task) {
        if (!is_array($task)) {
            return false;
        }
        if (($task['id'] ?? null) !== $suiteId) {
            continue;
        }
        $observed++;
        if (($task['status'] ?? null) !== STATUS_PASS) {
            return false;
        }
    }
    return $observed === 1;
}

/**
 * Verify that a hosted database audit which delegated manifest freshness has
 * not changed its checked-out candidate or comparison ref while tests ran.
 *
 * The required candidate preflight owns generator freshness before DB tests.
 * This separate end-of-audit proof protects tracked and non-ignored workspace
 * integrity after those tests without running the generators a second time.
 * It does not authenticate the mutable GitHub Actions workflow publisher.
 *
 * @param array<string,mixed> $before Git source identity captured before suites.
 * @param array<string,mixed> $after Git source identity captured after suites.
 * @return array{status:string,reason:string} Fail-closed integrity result.
 */
function audit_delegated_checkout_integrity(array $before, array $after): array
{
    foreach ([$before, $after] as $identity) {
        $head = $identity['head_sha'] ?? null;
        $base = $identity['comparison_base'] ?? null;
        $requestedBase = $identity['requested_base'] ?? null;
        if (
            !is_string($head)
            || preg_match('/^[a-f0-9]{40,64}$/D', $head) !== 1
            || !is_string($base)
            || preg_match('/^[a-f0-9]{40,64}$/D', $base) !== 1
            || !is_string($requestedBase)
            || $requestedBase === ''
            || !is_bool($identity['worktree_dirty'] ?? null)
        ) {
            return [
                'status' => STATUS_BLOCKED,
                'reason' => 'git-identity-unavailable',
            ];
        }
    }

    if ($before['worktree_dirty']) {
        return ['status' => STATUS_FAIL, 'reason' => 'checkout-dirty-at-start'];
    }
    if (
        $before['head_sha'] !== $after['head_sha']
        || $before['comparison_base'] !== $after['comparison_base']
        || $before['requested_base'] !== $after['requested_base']
    ) {
        return [
            'status' => STATUS_FAIL,
            'reason' => 'checkout-identity-changed-during-tests',
        ];
    }
    if ($after['worktree_dirty']) {
        return [
            'status' => STATUS_FAIL,
            'reason' => 'checkout-dirty-after-tests',
        ];
    }

    return ['status' => STATUS_PASS, 'reason' => 'unchanged-clean-checkout'];
}

/**
 * Return the overall status for a set of normalized task results.
 *
 * @param list<array{status:string,...}> $tasks Normalized task records; only each outcome status is needed for aggregation.
 * @return string Overall status.
 */
function overall_status(array $tasks): string
{
    foreach ($tasks as $task) {
        if (($task['status'] ?? '') === STATUS_FAIL) {
            return STATUS_FAIL;
        }
    }
    foreach ($tasks as $task) {
        if (($task['status'] ?? '') === STATUS_BLOCKED) {
            return STATUS_BLOCKED;
        }
    }
    return STATUS_PASS;
}

/**
 * Return the process exit code for an overall audit status.
 *
 * @param string $status Overall status.
 * @return int Process exit code.
 */
function exit_code_for_status(string $status): int
{
    if ($status === STATUS_FAIL) {
        return 1;
    }
    if ($status === STATUS_BLOCKED) {
        return 2;
    }
    return 0;
}

/**
 * Resolve a caller-supplied report name relative to the checkout if needed.
 * @param string $root Repository root.
 * @param ?string $requested Explicit report filename, or null for the profile default.
 * @param string $default Absolute default filename.
 * @return string Absolute report path on the current host.
 */
function audit_report_path(string $root, ?string $requested, string $default): string
{
    if ($requested === null) {
        return $default;
    }
    return str_starts_with($requested, '/')
        || preg_match('~^[A-Za-z]:[/\\\\]~', $requested) === 1
        ? $requested
        : $root . '/' . $requested;
}

/**
 * Validate an additional authoring report destination before running any checks.
 *
 * Resolve existing ancestors before checking the checkout boundary. Inside the
 * checkout, Git must also confirm the destination is ignored and absent from
 * HEAD. Every additional report is written with exclusive creation.
 *
 * @param string $root Canonical checkout root.
 * @param string $path Absolute requested report destination.
 * @param ?string $git Verified Git executable, or null when unavailable.
 * @return string Canonical destination with any missing parent directories retained.
 * @throws \RuntimeException When the destination points at source, already exists or cannot be verified.
 */
function audit_authoring_report_target(string $root, string $path, ?string $git): string
{
    $root = str_replace('\\', '/', realpath($root) ?: $root);
    $path = str_replace('\\', '/', $path);
    if (
        file_exists($path) || is_link($path) || str_ends_with($path, '/')
        || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) === 1
    ) {
        throw new \RuntimeException('Choose a new report filename without links or navigation components.');
    }
    $suffix = '/' . basename($path);
    $parent = dirname($path);
    while (!is_dir($parent)) {
        if (dirname($parent) === $parent || file_exists($parent) || is_link($parent)) {
            throw new \RuntimeException('The report parent directory is unavailable.');
        }
        $suffix = '/' . basename($parent) . $suffix;
        $parent = dirname($parent);
    }
    $resolved = realpath($parent);
    if ($resolved === false) {
        throw new \RuntimeException('The report parent directory could not be resolved.');
    }
    $resolved = str_replace('\\', '/', $resolved);
    $target = rtrim($resolved, '/') . $suffix;
    $windows = PHP_OS_FAMILY === 'Windows';
    $key = $windows ? strtolower($target) : $target;
    $rootKey = $windows ? strtolower($root) : $root;
    $pathKey = $windows ? strtolower($path) : $path;
    if (str_starts_with($pathKey, $rootKey . '/') && $key !== $pathKey) {
        throw new \RuntimeException('Authoring report paths inside the checkout cannot use linked directories.');
    }
    if (str_starts_with($key, $rootKey . '/')) {
        $relative = substr($target, strlen($root) + 1);
        if (!str_starts_with($relative, 'cache/') || $git === null) {
            throw new \RuntimeException('Choose an ignored report path in cache/ or a new file outside the checkout.');
        }
        $ignored = run_process([$git, 'check-ignore', '-q', '--', $relative], $root);
        $tracked = run_process([$git, '--literal-pathspecs', 'ls-tree', '-z', 'HEAD', '--', $relative], $root);
        if ($ignored['exit_code'] !== 0 || $tracked['exit_code'] !== 0 || $tracked['stdout'] !== '') {
            throw new \RuntimeException('An in-checkout report must be ignored and outside the authored tree.');
        }
    }
    return $target;
}

/**
 * Remove an authoring run's private scratch files without traversing directories.
 * @param string $directory Temporary directory created exclusively for this run.
 * @return bool Whether all owned scratch files and their directory were removed.
 */
function audit_cleanup_authoring_reports(string $directory): bool
{
    $removed = true;
    foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $entry) {
        if ((!$entry->isFile() && !$entry->isLink()) || !@unlink($entry->getPathname())) {
            $removed = false;
        }
    }
    return $removed && @rmdir($directory);
}

/**
 * Write text atomically enough for local audit reporting.
 *
 * @param string $path Destination path.
 * @param string $contents File contents.
 * @param bool $createOnly Require exclusive creation for an additional authoring report.
 * @return void
 */
function write_text_file(string $path, string $contents, bool $createOnly = false): void
{
    $directory = dirname($path);
    if (
        !is_dir($directory)
        && !mkdir($directory, 0775, true)
        && !is_dir($directory)
    ) {
        throw new \RuntimeException('Unable to create report directory: '
            . $directory);
    }
    if ($createOnly) {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException('Unable to create new report: ' . $path);
        }
        $written = fwrite($handle, $contents);
        $closed = fclose($handle);
        if ($written !== strlen($contents) || !$closed) {
            @unlink($path);
            throw new \RuntimeException('Unable to write report: ' . $path);
        }
    } elseif (file_put_contents($path, $contents) === false) {
        throw new \RuntimeException('Unable to write report: ' . $path);
    }
}

/**
 * Return a compact Markdown report with exact source and parallel owner bindings.
 *
 * @param array{status:string,profile:string,started_at:string,duration_seconds:int|float,source?:array{head_sha:?string,comparison_base:?string,requested_base:string,worktree_dirty:?bool,main_sha?:?string,worktree_sha256?:?string,index_sha256?:?string,staged_paths?:int,unstaged_paths?:int,untracked_paths?:int,partially_staged_paths?:int},selected_suites?:list<string>,parallel_owner?:array{profile:string,owner:?string,candidate:?string,comparison_base:?string,database:?string,shard_index:?int,shard_total:?int},database_owner_policy?:array{database:string,allowed_skips:array<string,string>|null},delegated_to_parallel_owners?:list<array{owner:string,profile:?string,candidate:?string,comparison_base:?string,suites:list<string>}>,environment:list<array{component:string,status:string,value:string}>,tasks:list<array{id:string,label:string,status:string,duration_seconds:int|float,summary:string,log?:?string,counts?:array<string,int>,details?:array{problems?:list<string>,gaps?:list<string>,metrics?:list<array{probe:string,included_php_files:int,peak_memory_bytes:int,wall_ms?:int,bootstrap_wall_ms?:int,limits:array{max_included_php_files:int,max_peak_memory_bytes:int}}>}}>,slowest?:list<array{name:string,duration_seconds:int|float}>,manual_review_summary?:string,source_fingerprint_before?:?string,source_fingerprint_after?:?string,report_files:array{json:string,run_directory:string}} $report Structured audit outcomes, exact source identity, and optional same-candidate parallel owner records.
 * @return string Markdown document.
 */
function render_markdown_report(array $report): string
{
    $lines = [
        '# PHP Gallery Audit',
        '',
        '- Result: **' . $report['status'] . '**',
        '- Profile: `' . $report['profile'] . '`',
        '- Started: `' . $report['started_at'] . '`',
        '- Duration: `'
            . format_duration((float) $report['duration_seconds'])
            . '`',
        '',
    ];

    if (isset($report['source'])) {
        $source = $report['source'];
        $lines[] =
            '- Source HEAD: `' . ($source['head_sha'] ?? 'unavailable') . '`';
        $lines[] =
            '- Comparison base: `'
            . ($source['comparison_base'] ?? 'unavailable')
            . '`';
        $lines[] = '- Working tree at start: ' . match (
            $source['worktree_dirty']
        ) {
            true
                => 'modified (checkout feedback, not clean-HEAD qualification)',
            false => 'clean',
            default => 'unavailable',
        };
        if ($report['profile'] === 'authoring') {
            $lines[] = '- Fetched origin/main: `' . ($source['main_sha'] ?? 'unavailable') . '`';
            $lines[] = '- Worktree SHA-256: `' . ($source['worktree_sha256'] ?? 'unavailable') . '`';
            $lines[] = '- Index SHA-256: `' . ($source['index_sha256'] ?? 'unavailable') . '`';
            $lines[] = '- Worktree changes: ' . $source['staged_paths'] . ' staged, '
                . $source['unstaged_paths'] . ' unstaged, ' . $source['untracked_paths'] . ' untracked, '
                . $source['partially_staged_paths'] . ' staged with additional worktree changes.';
            $lines[] = '- Selected suites: `' . implode('`, `', $report['selected_suites']) . '`';
            if ($source['partially_staged_paths'] > 0) {
                $lines[] = '- Review staged content and verify the actual commit before protected integration.';
            }
        }
        if (isset($report['report_files']['source_failures'])) {
            $lines[] =
                '- Complete source findings: `'
                . $report['report_files']['source_failures']
                . '`';
        }
        $lines[] = '';
    }

    if (is_array($report['parallel_owner'] ?? null)) {
        $owner = $report['parallel_owner'];
        $lines[] =
            '- Parallel owner: `' . ($owner['owner'] ?? 'unavailable') . '`';
        $lines[] =
            '- Owner candidate: `'
            . ($owner['candidate'] ?? 'unavailable')
            . '`';
        $lines[] =
            '- Owner comparison base: `'
            . ($owner['comparison_base'] ?? 'unavailable')
            . '`';
        if (is_string($owner['database'] ?? null)) {
            $lines[] = '- Database engine: `' . $owner['database'] . '`';
        }
        if (
            is_int($owner['shard_index'] ?? null)
            && is_int($owner['shard_total'] ?? null)
        ) {
            $lines[] =
                '- PHP shard: `'
                . $owner['shard_index']
                . '/'
                . $owner['shard_total']
                . '`';
        }
        $lines[] = '';
    }
    foreach ($report['delegated_to_parallel_owners'] ?? [] as $owner) {
        if (!is_array($owner)) {
            continue;
        }
        $suites = is_array($owner['suites'] ?? null)
            ? implode(', ', $owner['suites'])
            : '';
        $lines[] =
            '- Expected separate owner: `'
            . ($owner['owner'] ?? 'unavailable')
            . '`'
            . ' (candidate `'
            . ($owner['candidate'] ?? 'unavailable')
            . '`, base `'
            . ($owner['comparison_base'] ?? 'unavailable')
            . '`, suites `'
            . $suites
            . '`)';
    }
    if (($report['delegated_to_parallel_owners'] ?? []) !== []) {
        $lines[] = '';
    }

    array_push(
        $lines,
        '## Environment',
        '',
        '| Component | Status | Value |',
        '| --- | --- | --- |',
    );
    foreach ($report['environment'] as $item) {
        $lines[] =
            '| '
            . markdown_cell((string) $item['component'])
            . ' | '
            . markdown_cell((string) $item['status'])
            . ' | '
            . markdown_cell((string) $item['value'])
            . ' |';
    }

    $lines[] = '';
    $lines[] = '## Suites';
    $lines[] = '';
    $lines[] = '| Suite | Status | Result | Duration |';
    $lines[] = '| --- | --- | --- | ---: |';
    foreach ($report['tasks'] as $task) {
        $lines[] =
            '| '
            . markdown_cell((string) $task['label'])
            . ' | **'
            . markdown_cell((string) $task['status'])
            . '** | '
            . markdown_cell((string) $task['summary'])
            . ' | '
            . format_duration((float) $task['duration_seconds'])
            . ' |';
    }

    $problemTasks = array_values(array_filter(
        $report['tasks'],
        static fn(array $task): bool => in_array(
            $task['status'],
            [STATUS_FAIL, STATUS_BLOCKED],
            true,
        ),
    ));
    if ($problemTasks !== []) {
        $lines[] = '';
        $lines[] = '## Failures and blocked coverage';
        foreach ($problemTasks as $task) {
            $lines[] = '';
            $lines[] = '### ' . $task['label'];
            $lines[] = '';
            $lines[] = '- Status: **' . $task['status'] . '**';
            if ($task['summary'] !== '') {
                $lines[] = '- Summary: ' . $task['summary'];
            }
            if (!empty($task['log'])) {
                $lines[] = '- Log: `' . $task['log'] . '`';
            }
            foreach ($task['details']['problems'] ?? [] as $problem) {
                $lines[] = '- ' . $problem;
            }
        }
    }

    $coverageGaps = array_values(array_filter(
        $report['tasks'],
        static fn(array $task): bool => $task['status'] === STATUS_SKIP,
    ));
    foreach ($report['tasks'] as $task) {
        if (
            ($task['counts']['skipped'] ?? 0) > 0
            || ($task['counts']['blocked'] ?? 0) > 0
        ) {
            $coverageGaps[] = $task;
        }
    }
    if ($coverageGaps !== []) {
        $lines[] = '';
        $lines[] = '## Coverage gaps';
        $seen = [];
        foreach ($coverageGaps as $task) {
            if (isset($seen[$task['id']])) {
                continue;
            }
            $seen[$task['id']] = true;
            $lines[] =
                '- **'
                . $task['label']
                . '**: '
                . (
                    $task['summary'] !== '' ? $task['summary'] : $task['status']
                );
            foreach ($task['details']['gaps'] ?? [] as $gap) {
                $lines[] = '  - ' . $gap;
            }
        }
    }

    foreach ($report['tasks'] as $task) {
        if (
            $task['id'] !== 'runtime-performance'
            || empty($task['details']['metrics'])
        ) {
            continue;
        }
        $lines[] = '';
        $lines[] = '## Runtime performance (include phases and available full route lifecycles)';
        $lines[] = '';
        $lines[] = '| Probe | PHP files / ceiling | Peak bytes / ceiling | Wall ms (observational) |';
        $lines[] = '| --- | ---: | ---: | ---: |';
        foreach ($task['details']['metrics'] as $metric) {
            $lines[] =
                '| '
                . markdown_cell($metric['probe'])
                . ' | '
                . $metric['included_php_files']
                . ' / '
                . $metric['limits']['max_included_php_files']
                . ' | '
                . $metric['peak_memory_bytes']
                . ' / '
                . $metric['limits']['max_peak_memory_bytes']
                . ' | '
                . ($metric['bootstrap_wall_ms'] ?? $metric['wall_ms'])
                . ' |';
        }
    }

    if (($report['slowest'] ?? []) !== []) {
        $lines[] = '';
        $lines[] = '## Slowest checks';
        $lines[] = '';
        foreach ($report['slowest'] as $item) {
            $lines[] =
                '- `'
                . format_duration((float) $item['duration_seconds'])
                . '` '
                . $item['name'];
        }
    }

    $lines[] = '';
    if (isset($report['manual_review_summary'])) {
        $lines[] = '## Release qualification';
        $lines[] = '';
        $lines[] =
            'Source before: '
            . ($report['source_fingerprint_before'] ?? 'unavailable');
        $lines[] = '';
        $lines[] =
            'Source after: '
            . ($report['source_fingerprint_after'] ?? 'unavailable');
        $lines[] = '';
        $lines[] = $report['manual_review_summary'];
        $lines[] = '';
        $lines[] = 'Automated PASS is not human sign-off. Use scripts/release_qualification.php check for the artifact-bound handoff.';
        $lines[] = '';
    }
    $lines[] = '## Report files';
    $lines[] = '';
    $lines[] = '- JSON: `' . $report['report_files']['json'] . '`';
    $lines[] =
        '- Run directory: `' . $report['report_files']['run_directory'] . '`';
    $lines[] = '';

    return implode("\n", $lines);
}

/**
 * Escape Markdown table metacharacters and line breaks.
 *
 * @param string $value Cell value.
 * @return string Escaped value.
 */
function markdown_cell(string $value): string
{
    return str_replace(["\r", "\n", '|'], [' ', ' ', '\\|'], $value);
}

/**
 * Classify source changes conservatively without selecting or skipping audit suites.
 *
 * Only modifications to the four maintained manual TeX sources can be marked
 * as a candidate for a future source-only documentation gate. The caller must
 * independently verify the authored-source SHA and its comparison baseline.
 * Renames, additions, deletions, mixed changes and uncertain history remain full.
 *
 * @param list<array{status:string,path:string}> $changes Git diff name-status entries with repository-relative paths.
 * @param bool $baselineVerified Whether the authored SHA and its correct comparison baseline were independently verified.
 * @return array{scope:string,reason:string} Advisory scope and stable rationale; never a qualification result.
 */
function classify_source_change_scope(
    array $changes,
    bool $baselineVerified,
): array {
    if (!$baselineVerified) {
        return ['scope' => 'full', 'reason' => 'unverified-baseline'];
    }
    if ($changes === []) {
        return ['scope' => 'full', 'reason' => 'empty-diff'];
    }

    // Only maintained manual-source modifications are eligible. This is not
    // evidence that the TeX is prose-only or that its structural checks passed.
    $maintainedManuals = [
        'docs/PHP_Gallery_Manual.tex' => true,
        'docs/PHP_Gallery_Manual_CZ.tex' => true,
        'docs/PHP_Gallery_Manual_DE.tex' => true,
        'docs/PHP_Gallery_Manual_SV.tex' => true,
    ];
    foreach ($changes as $change) {
        if (($change['status'] ?? null) !== 'M') {
            return ['scope' => 'full', 'reason' => 'non-modification-status'];
        }
        $path = $change['path'] ?? null;
        if (!is_string($path) || !isset($maintainedManuals[$path])) {
            return ['scope' => 'full', 'reason' => 'path-out-of-scope'];
        }
    }

    return [
        'scope' => 'manual-source',
        'reason' => 'maintained-manual-modifications-only',
    ];
}
