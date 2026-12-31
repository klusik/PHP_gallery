<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_failure_inventory.php
 * Module Type: Audit diagnostics
 * Purpose: Normalize retained test and CI outcomes for focused diagnosis.
 * Responsibilities: Preserve occurrences, bound summaries and validate rerun selection.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

use InvalidArgumentException;
use RuntimeException;

/**
 * Native crash statuses emitted as negative POSIX signals by child process owners.
 * @var list<int> Units: exit status. Scope: explicit child results only.
 * Consumers: failure inventory classification. Rationale: SIGILL, SIGABRT,
 * SIGBUS, SIGFPE and SIGSEGV identify native termination without assigning a root cause.
 */
const FAILURE_INVENTORY_NATIVE_CRASH_STATUSES = [-4, -6, -7, -8, -11];

/**
 * Remove recognizable credentials and current private environment values from diagnostic text.
 * @param array<int|string,mixed>|string|int|float|bool|null $value Decoded JSON tree with keyed child values.
 * @return array<int|string,mixed>|string|int|float|bool|null Redacted tree with its original value types.
 */
function failure_inventory_redact(mixed $value): mixed
{
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            $value[$key] = is_string($key)
                && preg_match('/^(?:password|passwd|secret|token|credential|api[_-]?key|authorization|cookie|csrf(?:[_-]?token)?)$/i', $key)
                ? '[redacted]' : failure_inventory_redact($child);
        }
        return $value;
    }
    if (!is_string($value)) {
        return $value;
    }
    static $secrets = null;
    $secrets ??= array_filter(
        getenv(),
        static fn(string $name): bool => preg_match('/(?:password|passwd|secret|token|credential|api_key)/i', $name) === 1,
        ARRAY_FILTER_USE_KEY,
    );
    $value = str_replace(array_values(array_filter($secrets)), '[redacted]', $value);
    return preg_replace(
        ['~(https?://)[^/\s@]+@~i', '~\b(?:gh[pousr]_|github_pat_)[a-z0-9_]+~i',
            '~\b(Bearer|Basic)\s+[a-z0-9+/=_.-]+~i',
            '~\b(password|passwd|secret|token|api[_-]?key|cookie|csrf(?:[_-]?token)?|sig)(["\']?\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;&]+)~i'],
        ['$1[redacted]@', '[redacted]', '$1 [redacted]', '$1$2[redacted]'],
        $value,
    ) ?? '[redacted]';
}

/**
 * Map explicit producer statuses without assigning a root cause.
 * @param string|null $status Original producer status.
 * @param array<string,mixed> $record Producer outcome and optional process state.
 * @return string Normalized diagnostic status.
 */
function failure_inventory_status(?string $status, array $record): string
{
    if (($record['timed_out'] ?? false) === true) {
        return 'TIMEOUT';
    }
    return match (strtoupper($status ?? '')) {
        'PASS', 'SUCCESS', 'HEALTHY' => 'PASS',
        'FAIL', 'FAILED', 'FAILURE', 'UNEXPECTED_SUCCESS' => 'FAIL',
        'ERROR' => 'ERROR',
        'BLOCKED' => 'BLOCKED',
        'SKIP', 'SKIPPED', 'EXPECTED_FAILURE' => 'SKIP',
        'DEADLINE', 'TIMEOUT', 'TIMED_OUT' => 'TIMEOUT',
        'CANCELLED', 'CANCELED' => 'CANCELLED',
        'MISSING' => 'MISSING',
        'NOT RUN' => 'NOT_RUN',
        'COMPLETED' => match (true) {
            ($record['report_present'] ?? null) === false => 'MISSING',
            ($record['report_valid'] ?? null) === false => 'INCOMPLETE',
            is_int($record['exit_code'] ?? null) && $record['exit_code'] !== 0 => 'ERROR',
            ($record['coverage_complete'] ?? false) === true && ($record['exit_code'] ?? null) === 0 => 'PASS',
            default => 'INCOMPLETE',
        },
        'TERMINAL' => match (true) {
            str_starts_with((string) ($record['reason'] ?? ''), 'BROWSER FAIL') => 'FAIL',
            str_starts_with((string) ($record['reason'] ?? ''), 'BROWSER PASS') => 'PASS',
            default => 'INCOMPLETE',
        },
        default => 'INCOMPLETE',
    };
}

/**
 * Collect a report into occurrence rows and explicit gaps, without opening linked raw logs.
 * @param string $path Operator-selected JSON evidence path.
 * @param string|null $root Repository root for local progress liveness checks.
 * @return list<array<string,mixed>> Diagnostic rows with per-report provenance.
 */
function failure_inventory_read(string $path, ?string $root = null): array
{
    $bytes = is_file($path) ? @file_get_contents($path) : false;
    $report = is_string($bytes) ? json_decode($bytes, true) : null;
    return failure_inventory_rows(is_array($report) ? $report : null, $path, $root);
}

/**
 * Normalize decoded owner evidence for the diagnostic inventory and Actions.
 * @param array<string,mixed>|null $report Original producer report, null when unreadable.
 * @param string $path Original evidence path.
 * @param string|null $root Repository root for local progress liveness checks.
 * @return list<array<string,mixed>> Diagnostic occurrences with original status and provenance.
 */
function failure_inventory_rows(?array $report, string $path, ?string $root = null): array
{
    $source = $report['source'] ?? $report['frozen'] ?? null;
    $run = $report['run'] ?? $report['diagnostic_run'] ?? null;
    $localObservations = $report['local_preflight']['details']['observations']
        ?? $report['preflight']['observations'] ?? [];
    $databaseObservation = null;
    foreach ((array) $localObservations as $observation) {
        if (is_string($observation) && str_starts_with($observation, 'Disposable database ')) {
            $databaseObservation = $observation;
        }
    }
    $environment = [
        'runtime' => $report['environment'] ?? $report['runtime'] ?? null,
        'platform' => $report['platform'] ?? null,
        'database' => $report['parallel_owner']['database'] ?? $report['database_owner_policy']['database'] ?? $databaseObservation,
    ];
    $owner = $report['parallel_owner']['owner'] ?? $report['profile'] ?? null;
    $rows = [];
    /**
     * Append one result while preserving distinct evidence coordinates.
     * @param array<string,mixed> $entry Producer row.
     * @param string|null $suite Registered owner when available.
     * @param string|null $test Test or subtest identity.
     * @param string $pointer JSON pointer into the retained evidence.
     * @param array<string,mixed> $parent Enclosing task carrying phase, process and artifact references.
     * @return void
     */
    $append = static function (array $entry, ?string $suite, ?string $test, string $pointer, array $parent = []) use (
        &$rows, $path, $source, $run, $environment, $owner,
    ): void {
        $rawStatus = $entry['status'] ?? $entry['conclusion'] ?? null;
        $rawStatus = is_string($rawStatus) ? $rawStatus : null;
        $status = failure_inventory_status($rawStatus, $entry);
        $category = match (true) {
            ($entry['environment_problem'] ?? false) === true => 'environment',
            $status === 'BLOCKED' => 'blocked',
            $status === 'CANCELLED' => 'interrupted',
            in_array($status, ['MISSING', 'INCOMPLETE', 'NOT_RUN'], true) => 'evidence',
            in_array($status, ['PASS', 'SKIP'], true) => strtolower($status),
            default => 'failure',
        };
        $phase = $entry['phase'] ?? $entry['stage'] ?? $parent['details']['progress_snapshot']['phase'] ?? null;
        $exit = $entry['exit_code'] ?? $entry['process']['exit_code'] ?? null;
        $reason = $entry['reason'] ?? $entry['summary'] ?? null;
        $browser = $entry['browser'] ?? [];
        $cause = match (true) {
            $status === 'TIMEOUT' && $phase !== null
                && in_array($suite, ['browser-map', 'browser-linking', 'website'], true) => 'outer_watchdog_failure',
            $status === 'TIMEOUT' => 'timeout',
            $status === 'CANCELLED' => 'cancellation',
            in_array($status, ['MISSING', 'INCOMPLETE', 'NOT_RUN'], true) => 'incomplete_evidence',
            in_array($status, ['PASS', 'SKIP'], true) => null,
            ($browser['category'] ?? null) === 'protocol-timeout' => 'protocol_timeout',
            ($browser['category'] ?? null) === 'protocol' => 'protocol_failure',
            ($browser['category'] ?? null) === 'spawn' => 'spawn_failure',
            ($browser['category'] ?? null) === 'startup' => 'startup_failure',
            ($browser['category'] ?? null) === 'transport' => 'transport_failure',
            ($browser['category'] ?? null) === 'navigation' => 'navigation_failure',
            ($browser['category'] ?? null) === 'application' => 'application_assertion_failure',
            ($browser['category'] ?? null) === 'cleanup' => 'cleanup_failure',
            ($browser['category'] ?? null) === 'teardown' => 'teardown_failure',
            ($browser['category'] ?? null) === 'timeout' => 'result_timeout',
            ($browser['category'] ?? null) === 'dependency' => 'dependency_failure',
            in_array($exit, FAILURE_INVENTORY_NATIVE_CRASH_STATUSES, true) => 'native_crash',
            ($entry['permission_refused'] ?? false) === true => 'permission_refusal',
            ($entry['baseline_failure_confirmed'] ?? false) === true => 'baseline_defect',
            ($entry['application_regression_confirmed'] ?? false) === true => 'application_regression',
            ($entry['environment_problem'] ?? false) === true && $phase === 'startup' => 'startup_failure',
            ($entry['environment_problem'] ?? false) === true => 'infrastructure_failure',
            $phase === 'fixture-setup' => 'fixture_failure',
            default => 'unclassified_failure',
        };
        $references = array_values(array_filter([
            $path . '#' . $pointer,
            $entry['url'] ?? $parent['url'] ?? null,
            $entry['log'] ?? $entry['log_file'] ?? $parent['log'] ?? null,
            $entry['report_file'] ?? $entry['checkpoint'] ?? $parent['details']['report_file'] ?? null,
            $parent['details']['progress_file'] ?? null,
            $run['url'] ?? null,
        ], 'is_string'));
        foreach ((array) ($entry['evidence'] ?? []) as $reference) {
            if (is_string($reference)) {
                $references[] = $reference;
            }
        }
        $rows[] = failure_inventory_redact([
            'source' => $source, 'run' => $run, 'environment' => $environment,
            'owner' => $owner, 'cause' => $cause, 'duration_seconds' => $entry['duration_seconds'] ?? null,
            'coverage' => $entry['counts'] ?? null, 'browser' => $browser,
            'suite' => $suite, 'test' => $test, 'original_status' => $rawStatus,
            'status' => $status, 'category' => $category,
            'completed_child' => ($entry['completed_child'] ?? false) === true,
            'phase' => $phase,
            'exit_code' => $exit,
            'assertion_location' => $entry['assertion_location'] ?? $entry['location'] ?? null,
            'expected' => $entry['expected'] ?? null, 'actual' => $entry['actual'] ?? null,
            'reason' => $reason,
            'dependency' => $entry['dependency'] ?? null,
            'reproduction' => $suite === null ? null : ['suite' => $suite, 'environment' => $environment],
            'evidence' => $references,
        ]);
    };
    if (!is_array($report)) {
        $append(['status' => is_file($path) ? 'INCOMPLETE' : 'MISSING',
            'reason' => is_file($path) ? 'Unreadable or corrupt JSON' : 'Report unavailable'], null, null, '');
        return $rows;
    }
    if (($report['schema'] ?? null) === 'php-gallery.integration-diagnostic.v1') {
        $artifactLinks = [];
        foreach ((array) ($report['artifacts'] ?? []) as $artifact) {
            if (is_string($artifact['download_url'] ?? null)) {
                $artifactLinks[] = $artifact['download_url'];
            }
        }
        $append($report + ['evidence' => $artifactLinks], null, null, '');
        foreach (['owners', 'failing_checks', 'dependencies'] as $collection) {
            foreach ((array) ($report[$collection] ?? []) as $index => $entry) {
                if (!is_array($entry)) {
                    $append(['status' => 'INCOMPLETE'], null, null, "/$collection/$index");
                    continue;
                }
                $entry['status'] = $entry['conclusion'] ?? $entry['result'] ?? $entry['status'] ?? null;
                if ($collection === 'dependencies') {
                    $entry['dependency'] = $entry['name'] ?? null;
                }
                $append($entry, null, is_string($entry['name'] ?? $entry['owner'] ?? null) ? ($entry['name'] ?? $entry['owner']) : null, "/$collection/$index");
            }
        }
        return $rows;
    }
    if (isset($report['identity'], $report['stage'], $report['outcome']) && is_string($report['identity'])) {
        $append([
            'status' => $report['outcome'], 'phase' => $report['stage'],
            'reason' => $report['result'] ?? null, 'actual' => $report['state'] ?? null,
        ], null, $report['identity'], '');
        return $rows;
    }
    if (isset($report['phase'], $report['completed_children']) && is_array($report['completed_children'])) {
        $append(['status' => 'INCOMPLETE', 'phase' => $report['phase'],
            'reason' => 'WinApp coordinator checkpoint'], null, null, '');
        $children = $report['completed_children'];
        if (is_array($report['last_started_child'] ?? null)) {
            $child = $report['last_started_child'];
            $append($child + ['phase' => $report['phase']], null,
                is_string($child['id'] ?? null) ? $child['id'] : null, '/last_started_child');
        }
        foreach ($children as $index => $child) {
            $child = (array) $child;
            $append($child + ['phase' => $report['phase']], null,
                is_string($child['id'] ?? null) ? $child['id'] : null, '/completed_children/' . $index);
        }
        return $rows;
    }
    if (is_array($report['suites'] ?? null) && isset($report['preflight'])) {
        if ($root !== null && basename($path) === 'progress.json') {
            try {
                $report = audit_read_local_progress($root, $path);
            } catch (RuntimeException) {
                // A downloaded checkpoint may have no live lease. Preserve its recorded state.
            }
        }
        $append($report, null, null, '');
        if (($report['qualification_complete'] ?? false) !== true && ($report['report_file'] ?? null) === null) {
            $append(['status' => 'INCOMPLETE', 'reason' => 'Final audit report unavailable'], null, null, '');
        }
        $preflight = $report['preflight'] ?? [];
        $append($preflight + ['environment_problem' => ($preflight['status'] ?? null) === 'ERROR'], null, null, '/preflight');
        foreach ($report['suites'] as $suite => $entry) {
            $entry = is_array($entry) ? $entry : ['status' => 'INCOMPLETE'];
            $child = $entry['failure']['child'] ?? null;
            $append($entry, is_string($suite) ? $suite : null, is_scalar($child) ? (string) $child : null, '/suites/' . $suite);
            if (basename($path) === 'progress.json' && is_string($suite) && preg_match('/^[a-z0-9-]+$/D', $suite) === 1
                && ($entry['task_file'] ?? null) === 'task-' . $suite . '.json') {
                $taskPath = dirname($path) . '/' . $entry['task_file'];
                if (!is_link($taskPath)) {
                    $rows = array_merge($rows, failure_inventory_read($taskPath));
                }
            }
        }
        return $rows;
    }
    if (!is_array($report['tasks'] ?? $report['tests'] ?? null)) {
        $append(['status' => 'INCOMPLETE', 'reason' => 'Unrecognized or incomplete report'], null, null, '');
        return $rows;
    }
    $tasks = $report['tasks'] ?? [[
        'id' => null, 'status' => isset($report['successful']) ? ($report['successful'] ? 'PASS' : 'FAIL') : 'INCOMPLETE',
        'details' => $report,
    ]];
    if (isset($report['tasks']) && $report['tasks'] === []) {
        $append(['status' => 'INCOMPLETE', 'reason' => 'Audit task evidence is empty'], null, null, '/tasks');
    }
    foreach ((array) $tasks as $taskIndex => $task) {
        if (!is_array($task)) {
            $append(['status' => 'INCOMPLETE', 'reason' => 'Malformed task row'], null, null, '/tasks/' . $taskIndex);
            continue;
        }
        $pointer = isset($report['tasks']) ? '/tasks/' . $taskIndex : '';
        $suite = is_string($task['id'] ?? null) ? $task['id'] : null;
        $details = (array) ($task['details'] ?? []);
        $append((array) ($details['process'] ?? []) + $task, $suite, null, $pointer, $task);
        foreach (['tests', 'fixture_errors', 'fixture_skips', 'partition_processes'] as $collection) {
            foreach ((array) ($details[$collection] ?? []) as $index => $entry) {
                if (!is_array($entry)) {
                    $append(['status' => 'INCOMPLETE', 'reason' => 'Malformed child row'], $suite, null, "$pointer/$collection/$index", $task);
                    continue;
                }
                $id = $entry['id'] ?? $entry['name'] ?? $entry['partition'] ?? null;
                $id = is_scalar($id) ? (string) $id : null;
                $childPointer = $pointer . (isset($report['tasks']) ? '/details' : '') . "/$collection/$index";
                $entry['status'] ??= match ($collection) {
                    'fixture_errors' => 'ERROR',
                    'fixture_skips' => 'SKIP',
                    'partition_processes' => match (true) {
                        ($entry['report_present'] ?? null) === false => 'MISSING',
                        ($entry['coverage_complete'] ?? null) === false => 'INCOMPLETE',
                        ($entry['exit_code'] ?? null) === 0 => 'PASS',
                        default => 'ERROR',
                    },
                    default => null,
                };
                $entry['completed_child'] = ($report['checkpoint_only'] ?? false) !== true
                    && $collection === 'tests'
                    && (($task['status'] ?? null) === 'PASS')
                    && (($details['report_schema_valid'] ?? true) === true);
                $append($entry, $suite, $id, $childPointer, $task);
                foreach ((array) ($entry['subtests'] ?? []) as $subIndex => $subtest) {
                    $subtest = is_array($subtest) ? $subtest : ['status' => 'INCOMPLETE'];
                    $append($subtest + ['dependency' => $id], $suite, is_string($subtest['id'] ?? null) ? $subtest['id'] : null, "$childPointer/subtests/$subIndex", $task);
                }
            }
        }
        $childrenByName = array_column(array_filter((array) ($details['tests'] ?? []), 'is_array'), null, 'name');
        foreach ((array) ($details['problems'] ?? []) as $index => $problem) {
            if (is_string($problem)) {
                $name = strstr($problem, ':', true);
                $child = $name !== false ? ($childrenByName[$name] ?? []) : [];
                $append(
                    array_replace(['status' => $task['status'] ?? null], $child, ['reason' => $problem]),
                    $suite, $child['name'] ?? null, "$pointer/details/problems/$index", $task,
                );
            }
        }
        $checkpoint = $details['progress_snapshot'] ?? [];
        if (isset($checkpoint['last_started_child'])) {
            $child = (array) $checkpoint['last_started_child'];
            $append($child, $suite, is_string($child['id'] ?? null) ? $child['id'] : null,
                "$pointer/details/progress_snapshot/last_started_child", $task);
        }
        foreach ((array) ($checkpoint['completed_children'] ?? []) as $index => $child) {
            $child = (array) $child;
            $append($child, $suite, is_string($child['id'] ?? null) ? $child['id'] : null,
                "$pointer/details/progress_snapshot/completed_children/$index", $task);
        }
        if (($details['report_schema_valid'] ?? null) === false) {
            $append(['status' => 'INCOMPLETE', 'reason' => 'Child report schema unavailable or invalid'], $suite, null, "$pointer/details", $task);
        }
    }
    return $rows;
}

/**
 * Read the harness's latest typed Chromium failure record without copying child output.
 * @param string $output Captured process output containing the optional browser record.
 * @return array<string,string|int|null> Allowlisted scalar browser observations, empty if absent or malformed.
 */
function failure_inventory_browser(string $output): array
{
    if (!preg_match_all('/^BROWSER FAILURE (\{[^\r\n]+\})$/m', $output, $matches)) {
        return [];
    }
    $record = json_decode(end($matches[1]), true);
    if (!is_array($record) || !in_array($record['category'] ?? null, [
        'dependency', 'spawn', 'startup', 'transport', 'protocol', 'protocol-timeout',
        'navigation', 'application', 'timeout', 'teardown', 'cleanup',
    ], true)) {
        return [];
    }
    $fields = [
        'category' => $record['category'], 'phase' => $record['phase'] ?? null,
        'endpoint_state' => $record['endpoint_state'] ?? null,
        'cdp_method' => $record['cdp']['method'] ?? null, 'cdp_state' => $record['cdp']['state'] ?? null,
        'process_exit' => $record['process_exit'] ?? null, 'process_signal' => $record['process_signal'] ?? null,
        'cleanup_category' => $record['cleanup_category'] ?? null, 'process_settled' => $record['process_settled'] ?? null,
        'checkpoint' => $record['checkpoint'] ?? null,
    ];
    return array_filter($fields, static fn(mixed $value): bool => is_int($value)
        || is_string($value) && preg_match('/^[a-zA-Z0-9._-]+$/D', $value) === 1);

}

/**
 * Publish bounded diagnostic results in the Actions console and job summary.
 * @param array<string,mixed> $report Exact audit report produced by this process.
 * @param string $path Retained report path for provenance.
 * @return void Preserves the caller's qualification status and exit code.
 */
function failure_inventory_publish(array $report, string $path): void
{
    $rows = array_values(array_filter(
        failure_inventory_rows($report, $path),
        static fn(array $row): bool => $row['cause'] !== null,
    ));
    // Prefer actionable children over their enclosing suite summaries.
    usort($rows, static fn(array $left, array $right): int => ($right['test'] !== null) <=> ($left['test'] !== null));
    $lines = [];
    foreach (array_slice($rows, 0, FAILURE_INVENTORY_SUMMARY_GROUPS) as $row) {
        $suite = $row['suite'];
        $fields = [
            'owner' => $row['owner'], 'suite' => $suite, 'test' => $row['test'],
            'status' => $row['status'], 'cause' => $row['cause'], 'phase' => $row['phase'],
            'exit' => $row['exit_code'], 'duration_seconds' => $row['duration_seconds'], 'sha' => $row['source']['head_sha'] ?? null,
            'dependency' => $row['dependency'], 'php' => PHP_VERSION, 'database' => $row['environment']['database'],
            'assertion' => $row['assertion_location'], 'expected' => $row['expected'], 'actual' => $row['actual'],
            'reason' => $row['reason'],
            'reproduce' => match (true) {
                $suite === 'local-preflight' => 'php scripts/gallery_workflow_run.php --preflight-local-integration',
                is_string($suite) && preg_match('/^[a-z0-9-]+$/D', $suite) === 1
                    && $row['test'] !== null =>
                    'php scripts/audit.php --suite=' . $suite . ' (with the original fixture and runtime)',
                default => null,
            },
        ];
        foreach (['category', 'phase', 'endpoint_state', 'cdp_method', 'cdp_state', 'process_exit', 'process_signal',
            'cleanup_category', 'process_settled', 'checkpoint'] as $name) {
            $fields['browser_' . $name] = $row['browser'][$name] ?? null;
        }
        foreach ($fields as $key => $value) {
            // Console evidence is bounded scalar text. Full values stay in the original artifact.
            $fields[$key] = is_string($value) ? substr($value, 0, FAILURE_INVENTORY_SUMMARY_BYTES)
                : (is_scalar($value) ? $value : null);
        }
        $lines[] = 'CI result ' . json_encode(
            array_filter($fields, static fn(string|int|float|bool|null $value): bool => $value !== null),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR,
        );
    }
    if (count($rows) > count($lines)) {
        $lines[] = 'CI result additional occurrences are available in the retained report.';
    }
    if ($lines === []) {
        return;
    }
    $text = implode("\n", $lines) . "\n";
    fwrite(STDOUT, $text);
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if (is_string($summary) && $summary !== '') {
        // Indented code avoids interpreting fixture text as Markdown or HTML.
        @file_put_contents($summary, "\n### Qualification diagnostics\n\n    "
            . implode("\n    ", $lines) . "\n", FILE_APPEND);
    }
}

/**
 * Build a deterministic compact summary while preserving the original row list separately.
 * @param list<array<string,mixed>> $rows All normalized results.
 * @return string Bounded terminal summary with per-category occurrence totals.
 */
function failure_inventory_summary(array $rows): string
{
    $groups = [];
    $counts = [];
    foreach ($rows as $row) {
        $category = $row['category'];
        $counts[$category] = ($counts[$category] ?? 0) + 1;
        if ($category === 'pass') {
            continue;
        }
        $signatureParts = array_intersect_key($row, array_flip([
            'category', 'status', 'environment', 'phase', 'exit_code', 'assertion_location', 'expected', 'actual', 'reason',
        ]));
        if ($row['reason'] === null && $row['assertion_location'] === null) {
            $signatureParts += ['suite' => $row['suite'], 'test' => $row['test']];
        }
        $signature = json_encode($signatureParts, JSON_INVALID_UTF8_SUBSTITUTE);
        $groups[$signature]['count'] = ($groups[$signature]['count'] ?? 0) + 1;
        $groups[$signature]['sample'] ??= $row;
    }
    ksort($counts);
    ksort($groups);
    $priority = array_flip(['failure', 'blocked', 'environment', 'interrupted', 'evidence', 'skip']);
    uasort($groups, static fn(array $left, array $right): int => [
        $priority[$left['sample']['category']], -$left['count'],
    ] <=> [
        $priority[$right['sample']['category']], -$right['count'],
    ]);
    $lines = ['Diagnostic only | ' . json_encode($counts)];
    foreach (array_slice($groups, 0, FAILURE_INVENTORY_SUMMARY_GROUPS) as $group) {
        $row = $group['sample'];
        $text = implode(' ', array_filter([
            $row['suite'], $row['test'], $row['phase'], $row['reason'], $row['evidence'][0],
        ], 'is_string'));
        $text = preg_replace('/[[:cntrl:]]+/', ' ', $text) ?? '';
        $lines[] = sprintf('%s %s ×%d %s', $row['category'], $row['status'], $group['count'],
            substr($text, 0, FAILURE_INVENTORY_SUMMARY_BYTES));
    }
    if (count($groups) > FAILURE_INVENTORY_SUMMARY_GROUPS) {
        $lines[] = 'Additional groups in failure-inventory.json: ' . (count($groups) - FAILURE_INVENTORY_SUMMARY_GROUPS);
    }
    return implode("\n", $lines) . "\n";
}

/**
 * Bound the number of printed groups while retaining all diagnostic rows.
 * Type: int. Units: groups. Scope: one summary.
 * Consumers: failure_inventory_summary. Rationale: 20 lines fit a compact agent context.
 */
const FAILURE_INVENTORY_SUMMARY_GROUPS = 20;

/**
 * Bound free-form text per printed group.
 * Type: int. Units: bytes. Scope: one summary row.
 * Consumers: failure_inventory_summary. Rationale: 240 bytes fit a case and a short evidence reference.
 */
const FAILURE_INVENTORY_SUMMARY_BYTES = 240;

/**
 * Admit one explicit Chromium capture in the canonical diagnostic-only invocation.
 * @param array<string,mixed> $inventory Versioned selection document with no failure rows.
 * @param list<string> $allowed Ordinary integration owners available for diagnostic selection.
 * @param list<string> $extra Explicit suite additions, prohibited for a scoped profile.
 * @param array<string,mixed> $current Verified current checkout identity.
 * @return array{browser-map:list<string>} One canonical browser-map owner selection.
 * @throws InvalidArgumentException On malformed selection, unavailable registry or wrong source.
 */
function failure_inventory_chromium_profile(array $inventory, array $allowed, array $extra, array $current): array
{
    $request = $inventory['chromium_performance'];
    $path = dirname(__DIR__) . '/tests/support/chromium_performance_registry.json';
    $registry = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (($registry['schema_version'] ?? null) !== 1 || !is_array($request)
        || $inventory['occurrences'] !== [] || $extra !== [] || !in_array('browser-map', $allowed, true)
        || !preg_match('/^[a-f0-9]{40}$/D', $current['head_sha'])
        || ($request['candidate_sha'] ?? null) !== $current['head_sha']
        || !in_array($request['mode'] ?? null, $registry['modes'], true)
        || !is_string($request['target'] ?? null)) {
        throw new InvalidArgumentException('Chromium profiling requires one explicit mode, target and exact diagnostic checkout.');
    }
    $scenario = null;
    $target = $request['target'];
    if (($request['kind'] ?? null) === 'scenario') {
        $scenario = $target;
        $target = $registry['scenarios'][$scenario]['fixture'] ?? '';
    } elseif (($request['kind'] ?? null) !== 'fixture') {
        throw new InvalidArgumentException('Choose a Chromium fixture or named scenario.');
    }
    if (!preg_match('/^[a-z][a-z0-9_-]*_test\.mjs$/D', $target)) {
        throw new InvalidArgumentException('Unknown Chromium profiling target.');
    }
    if (PHP_OS_FAMILY !== 'Linux') {
        throw new InvalidArgumentException('Chromium profiling requires Linux process-bound diagnostic admission.');
    }
    $cache = dirname(__DIR__) . '/cache';
    $leasePath = tempnam($cache, 'chromium-profile-lease-');
    if ($leasePath === false || dirname($leasePath) !== $cache) {
        if (is_string($leasePath)) unlink($leasePath);
        throw new InvalidArgumentException('Could not allocate the private Chromium profiling lease.');
    }
    register_shutdown_function(static fn(): bool => !is_file($leasePath) || unlink($leasePath));
    $nonce = bin2hex(random_bytes(16));
    $lease = json_encode([
        'audit_parent_pid' => getmypid(), 'candidate_sha' => $current['head_sha'],
        'fixture' => $target, 'scenario' => $scenario, 'mode' => $request['mode'], 'nonce' => $nonce,
    ], JSON_THROW_ON_ERROR);
    if (file_put_contents($leasePath, $lease, LOCK_EX) !== strlen($lease)) {
        throw new InvalidArgumentException('Could not persist the private Chromium profiling lease.');
    }
    putenv('PHP_GALLERY_CHROMIUM_PROFILE_LEASE=' . $leasePath);
    putenv('PHP_GALLERY_CHROMIUM_PROFILE_NONCE=' . $nonce);
    return ['browser-map' => [$target]];
}

/**
 * Compile selection from existing registry owners and an explicit diagnostic request or reported result identities.
 * @param array<string,mixed> $inventory Versioned diagnostic inventory or one explicit Chromium profile.
 * @param list<string> $allowed Ordinary local integration owners.
 * @param list<string> $extra Explicit whole-suite additions.
 * @param array<string,mixed> $current Verified current checkout identity.
 * @return array<string,list<string>|null> Ordered suite map; null requests the whole suite.
 * @throws InvalidArgumentException On malformed, unbound or unsupported selection.
 */
function failure_inventory_select(array $inventory, array $allowed, array $extra, array $current): array
{
    if (($inventory['schema_version'] ?? null) !== 1 || !is_array($inventory['occurrences'] ?? null)
        || ($current['blocker'] ?? null) !== null || !is_string($current['head_sha'] ?? null)
        || !is_string($current['comparison_base'] ?? null)) {
        throw new InvalidArgumentException('A readable inventory and verified checkout identity are required.');
    }
    if (array_key_exists('chromium_performance', $inventory)) {
        return failure_inventory_chromium_profile($inventory, $allowed, $extra, $current);
    }
    $selection = [];
    foreach ($inventory['occurrences'] as $row) {
        if (!is_array($row) || !in_array($row['status'] ?? null, ['FAIL', 'ERROR', 'TIMEOUT', 'BLOCKED'], true)
            || ($row['suite'] ?? null) === null) {
            continue;
        }
        $suite = $row['suite'];
        if (!is_string($suite) || !in_array($suite, $allowed, true)) {
            throw new InvalidArgumentException('Unsupported reported suite. Use an inventory for ordinary local owners.');
        }
        $head = $row['source']['head_sha'] ?? null;
        $base = $row['source']['comparison_base'] ?? null;
        if (!is_string($head) || preg_match('/^[a-f0-9]{40}$/D', $head) !== 1
            || ($head !== $current['head_sha'] && $base !== $current['comparison_base'])) {
            throw new InvalidArgumentException('Reported candidate does not match the checkout or its comparison base.');
        }
        $test = $row['test'] ?? null;
        if ($test === null) {
            // A suite-level diagnostic supplies the fallback if no child selected this suite.
            if (!array_key_exists($suite, $selection)) {
                $selection[$suite] = [];
            }
            continue;
        }
        $supportsChildren = in_array($suite, ['php-regression', 'packaging', 'node-full', 'browser-map', 'website'], true);
        if (!$supportsChildren) {
            $selection[$suite] = [];
            continue;
        }
        if (!is_string($test) || preg_match('/^[a-zA-Z0-9_.-]+$/D', $test) !== 1) {
            throw new InvalidArgumentException('Unsafe reported test identity.');
        }
        $selection[$suite][] = $test;
    }
    foreach ($extra as $suite) {
        if (!in_array($suite, $allowed, true)) {
            throw new InvalidArgumentException('Unknown or inadmissible additional suite.');
        }
        $selection[$suite] = [];
    }
    if ($selection === []) {
        throw new InvalidArgumentException('No runnable diagnostic owners were selected.');
    }
    $ordered = [];
    foreach ($allowed as $suite) {
        if (array_key_exists($suite, $selection)) {
            $children = array_values(array_unique($selection[$suite]));
            $ordered[$suite] = $children !== [] && in_array($suite, [
                'php-regression', 'packaging', 'node-full', 'browser-map', 'website',
            ], true) ? $children : null;
        }
    }
    return $ordered;
}

/**
 * Compare explicit child outcomes in equivalent environments.
 * @param list<array<string,mixed>> $before Baseline occurrence rows with source provenance.
 * @param list<array<string,mixed>> $after Selected rerun occurrence rows.
 * @return array<string,list<array<string,mixed>>> Diagnostic changes with original evidence.
 */
function failure_inventory_compare(array $before, array $after): array
{
    /** @var array<string,list<array<string,mixed>>> $observed Rerun results indexed by exact test context. */
    $observed = [];
    /** @var array<string,true> $previous Previously failing test contexts. */
    $previous = [];
    $changes = ['resolved' => [], 'persistent' => [], 'new' => [], 'blocked' => [], 'unverified' => []];
    /**
     * Match only identifiable registered children with a recorded execution environment and base.
     * @param array<string,mixed> $row One inventory occurrence.
     * @return string|null Comparable context, or null when evidence is insufficient.
     */
    $identity = static function (array $row): ?string {
        if (!is_string($row['suite'] ?? null) || !is_string($row['test'] ?? null)
            || !is_string($row['source']['comparison_base'] ?? null)
            || !is_string($row['source']['head_sha'] ?? null)
            || ($row['environment']['runtime'] ?? null) === null) {
            return null;
        }
        return json_encode([
            $row['suite'], $row['test'], $row['source']['comparison_base'], $row['environment'],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    };
    foreach ($after as $row) {
        $key = $identity($row);
        if ($key !== null) {
            $observed[$key][] = $row;
        }
    }
    foreach ($before as $row) {
        if (!in_array($row['status'], ['FAIL', 'ERROR', 'TIMEOUT'], true)) {
            continue;
        }
        $key = $identity($row);
        if ($key !== null) {
            $previous[$key] = true;
        }
        $matches = $observed[$key ?? ''] ?? [];
        // Checkpoints and fixture-level results cannot prove equivalent execution.
        $verifiedPass = count($matches) === 1 && ($matches[0]['status'] ?? null) === 'PASS'
            && ($matches[0]['completed_child'] ?? false);
        $statuses = array_column($matches, 'status');
        $state = match (true) {
            array_intersect(['FAIL', 'ERROR', 'TIMEOUT'], $statuses) !== [] => 'persistent',
            array_intersect(['BLOCKED', 'SKIP'], $statuses) !== [] => 'blocked',
            $verifiedPass => 'resolved',
            default => 'unverified',
        };
        $changes[$state][] = ['before' => $row, 'after' => $matches];
    }
    foreach ($after as $row) {
        $key = $identity($row);
        if ($key !== null && !isset($previous[$key]) && in_array($row['status'], ['FAIL', 'ERROR', 'TIMEOUT'], true)) {
            $changes['new'][] = ['before' => null, 'after' => [$row]];
        }
    }
    return $changes;
}
