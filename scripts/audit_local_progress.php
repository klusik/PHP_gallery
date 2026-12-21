<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: scripts/audit_local_progress.php
 * Module Type: Local audit reporting
 * Purpose: Retain the current local qualification state across process interruption.
 * Responsibilities: Publish compact atomic checkpoints and interpret the writer's liveness.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace PhpGallery\Audit;

use DateTimeImmutable;
use RuntimeException;

/**
 * Own one local audit's progress lease and non-authoritative sidecar.
 * The existing complete audit report remains the qualification evidence.
 */
final class LocalAuditProgress
{
    /** @var resource Exclusive run lease, released by the OS even after a hard interruption. */
    private $lease;
    /** @var array<string,mixed> Compact checkpoint with immutable identity and mutable outcomes. */
    private array $state;

    /**
     * Start a private checkpoint for the validated run directory.
     * @param string $directory Exclusive central audit run directory.
     * @param string $startedAt ISO 8601 start of the central audit.
     * @param float $startedClock Monotonic start in seconds.
     * @param list<string> $suites Ordered suite IDs from the central registry.
     * @param array<string,mixed> $source Exact commit, base, index and source fingerprint.
     * @param list<array<string,string>> $environment Resolved runtime identities.
     * @param bool $preflightOnly Whether this run evaluates prerequisites alone.
     * @param bool $diagnosticOnly Whether this run executes a selected repair batch.
     * @return void
     * @throws RuntimeException When the run lease or checkpoint cannot be retained.
     */
    public function __construct(
        private readonly string $directory,
        string $startedAt,
        private readonly float $startedClock,
        array $suites,
        array $source,
        array $environment,
        bool $preflightOnly,
        bool $diagnosticOnly = false,
    ) {
        // Close on exec so an orphaned child cannot keep the coordinator's lease active.
        $lease = fopen($directory . '/progress.lock', 'xbe');
        if ($lease === false || !flock($lease, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Cannot create the local audit progress lease.');
        }
        $this->lease = $lease;
        $this->state = [
            'schema_version' => 1,
            'profile' => 'local-integration',
            'preflight_only' => $preflightOnly,
            'diagnostic_only' => $diagnosticOnly,
            'qualification_complete' => false,
            'status' => 'RUNNING',
            'source' => array_intersect_key($source, array_flip([
                'head_sha', 'head_tree', 'head_parents', 'comparison_base',
                'worktree_sha256', 'index_sha256', 'status_sha256',
            ])),
            'environment' => $environment,
            'platform' => PHP_OS_FAMILY . '/' . php_uname('m'),
            'started_at' => $startedAt,
            'finished_at' => null,
            'current_suite' => null,
            'total_suites' => count($suites),
            'completed_suites' => 0,
            'remaining_suites' => count($suites),
            'preflight' => ['status' => 'NOT RUN'],
            'suites' => array_fill_keys($suites, ['status' => 'NOT RUN']),
            'exit_code' => null,
            'report_file' => null,
        ];
        $this->publish();
    }

    /**
     * Record the start before calling the existing suite runner.
     * @param string $id Registry suite ID, or local preflight's independent stage ID.
     * @return void
     */
    public function start(string $id): void
    {
        $this->state['current_suite'] = $id;
        $this->store($id, ['status' => 'RUNNING', 'started_at' => (new DateTimeImmutable())->format(DATE_ATOM)]);
    }

    /**
     * Checkpoint the outcome and the first actionable child failure.
     * @param string $id Registry suite ID, or local preflight's independent stage ID.
     * @param array<string,mixed> $task Normalized central task result.
     * @return void
     */
    public function record(string $id, array $task): void
    {
        $details = $task['details'] ?? [];
        $process = $details['process'] ?? [];
        $status = $task['status'] === STATUS_BLOCKED ? 'ERROR' : $task['status'];
        $failure = null;
        foreach (array_merge([$process], $details['partition_processes'] ?? [], $details['tests'] ?? []) as $child) {
            $exit = $child['exit_code'] ?? null;
            $timedOut = ($child['timed_out'] ?? false) === true;
            $signaled = is_int($exit) && $exit < 0;
            // PHP reports an uncaught fatal error as 255 without a process signal.
            $runtimeError = $exit === 255;
            if ($timedOut || $signaled || (is_int($exit) && $exit !== 0)) {
                $failure ??= [
                    'child' => $child['name'] ?? $child['partition'] ?? null,
                    'exit_code' => $exit,
                    'timed_out' => $timedOut,
                    'abnormal_exit' => $signaled,
                ];
                if ($timedOut || $signaled || $runtimeError) {
                    $status = $timedOut ? 'TIMEOUT' : 'ERROR';
                    $failure = [
                        'child' => $child['name'] ?? $child['partition'] ?? null,
                        'exit_code' => $exit,
                        'timed_out' => $timedOut,
                        'abnormal_exit' => $signaled,
                    ];
                    break;
                }
            }
        }
        $this->state['current_suite'] = null;
        if ($id !== 'preflight') {
            $this->state['completed_suites']++;
            $this->state['remaining_suites']--;
        }
        $previous = $id === 'preflight' ? $this->state['preflight'] : $this->state['suites'][$id];
        $outcome = [
            'status' => $status,
            'started_at' => $previous['started_at'] ?? null,
            'finished_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'duration_seconds' => $task['duration_seconds'],
            'counts' => $task['counts'] ?: new \stdClass(),
            'exit_code' => $process['exit_code'] ?? $failure['exit_code'] ?? null,
            'failure' => $failure,
            'summary' => $task['summary'],
            'log_file' => $task['log'],
        ];
        if ($id === 'preflight') {
            $outcome['observations'] = $details['observations'] ?? [];
        }
        // Commit per-suite evidence before advancing the checkpoint. A failed
        // diagnostic write must leave the normal audit outcome intact.
        $taskPath = $this->directory . '/task-' . $id . '.json';
        $bytes = json_encode([
            'schema_version' => 1,
            'checkpoint_only' => true,
            'profile' => $this->state['profile'],
            'diagnostic_only' => $this->state['diagnostic_only'],
            'owner' => $id,
            'started_at' => $outcome['started_at'],
            'finished_at' => $outcome['finished_at'],
            'source' => $this->state['source'],
            'environment' => $this->state['environment'],
            'platform' => $this->state['platform'],
            'tasks' => [$task],
        ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if (is_string($bytes) && @file_put_contents($taskPath . '.tmp', $bytes) === strlen($bytes)
            && @rename($taskPath . '.tmp', $taskPath)) {
            $outcome['task_file'] = basename($taskPath);
        }
        $this->store($id, $outcome);
    }

    /**
     * Publish a terminal state after checking source and retaining the final report.
     * @param string $status Central audit status.
     * @param int $exitCode Central CLI exit status.
     * @param string|null $reportFile Relative path to the authoritative completed audit JSON.
     * @return void
     */
    public function finish(string $status, int $exitCode, ?string $reportFile = null): void
    {
        $outcomes = array_column($this->state['suites'], 'status');
        $outcomes[] = $this->state['preflight']['status'];
        $this->state['status'] = match (true) {
            in_array('TIMEOUT', $outcomes, true) => 'TIMEOUT',
            $status === STATUS_BLOCKED || in_array('ERROR', $outcomes, true) => 'ERROR',
            default => $status,
        };
        $this->state['finished_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $this->state['exit_code'] = $exitCode;
        $this->state['report_file'] = $reportFile;
        $this->state['qualification_complete'] =
            $this->state['status'] === STATUS_PASS && $exitCode === 0 && $reportFile !== null
            && !$this->state['diagnostic_only'] && !$this->state['preflight_only'] && $this->state['remaining_suites'] === 0;
        $this->publish();
        fclose($this->lease);
    }

    /**
     * Write the next checkpoint for one stage, then atomically replace the old snapshot.
     * @param string $id Registry suite or the preflight stage.
     * @param array<string,mixed> $outcome Compact stage result.
     * @return void
     */
    private function store(string $id, array $outcome): void
    {
        if ($id === 'preflight') {
            $this->state['preflight'] = $outcome;
        } else {
            $this->state['suites'][$id] = $outcome;
        }
        $this->publish();
    }

    /**
     * Keep an intact previous checkpoint if writing is interrupted.
     * @return void
     * @throws RuntimeException When progress cannot be safely persisted.
     */
    private function publish(): void
    {
        $this->state['updated_at'] = (new DateTimeImmutable())->format(DATE_ATOM);
        $this->state['elapsed_seconds'] = (hrtime(true) / 1e9) - $this->startedClock;
        $path = $this->directory . '/progress.json';
        $temporary = $path . '.tmp';
        $bytes = json_encode($this->state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) . "\n";
        if (file_put_contents($temporary, $bytes) !== strlen($bytes) || !rename($temporary, $path)) {
            throw new RuntimeException('Cannot retain the local audit checkpoint.');
        }
    }
}

/**
 * Read one retained local audit checkpoint and decide whether its writer is still running.
 * @param string $root Repository root owning cache/test-audit.
 * @param string $requested Absolute or repo-relative local progress JSON path.
 * @return array<string,mixed> Diagnostic state; an abandoned RUNNING record becomes INTERRUPTED.
 * @throws RuntimeException When the checkpoint cannot be safely read or interpreted.
 */
function audit_read_local_progress(string $root, string $requested): array
{
    $reportRoot = realpath($root . '/cache/test-audit');
    $path = realpath(audit_report_path($root, $requested, ''));
    if ($reportRoot === false || $path === false || basename($path) !== 'progress.json'
        || !str_starts_with($path, $reportRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Select a progress.json from this checkout’s local audit reports.');
    }
    $leasePath = dirname($path) . '/progress.lock';
    $lease = is_link($leasePath) ? false : @fopen($leasePath, 'rb');
    if ($lease === false) {
        throw new RuntimeException('The local audit progress lease is unavailable.');
    }
    try {
        $inactive = flock($lease, LOCK_SH | LOCK_NB, $wouldBlock);
        if (!$inactive && $wouldBlock !== 1) {
            throw new RuntimeException('Cannot determine local audit liveness.');
        }
        // This depth is structural: snapshot, suite map, outcome, and failure.
        $state = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($state) || ($state['schema_version'] ?? null) !== 1
            || ($state['profile'] ?? null) !== 'local-integration') {
            throw new RuntimeException('Unrecognized local audit checkpoint.');
        }
        if ($inactive && $state['status'] === 'RUNNING') {
            $state['status'] = 'INTERRUPTED';
            $state['qualification_complete'] = false;
            $owner = $state['current_suite'];
            if ($owner === 'preflight' && $state['preflight']['status'] === 'RUNNING') {
                $state['preflight']['status'] = 'INTERRUPTED';
            } elseif (($state['suites'][$owner]['status'] ?? null) === 'RUNNING') {
                $state['suites'][$owner]['status'] = 'INTERRUPTED';
            }
        }
        if (str_starts_with(basename(dirname($path)), 'local-')) {
            $fixturePath = dirname($path) . '/fixture-outcome.json';
            $fixture = !is_link($fixturePath) && is_file($fixturePath)
                // The fixture outcome contains scalar status, exit and timestamp fields.
                ? json_decode((string) file_get_contents($fixturePath), true, 4)
                : null;
            $state['fixture_exit_code'] = $fixture['exit_code'] ?? null;
            if (($fixture['status'] ?? null) === 'TIMEOUT') {
                $state['status'] = 'TIMEOUT';
            } elseif (($fixture['status'] ?? null) === 'ERROR' && $state['status'] === STATUS_PASS) {
                $state['status'] = 'ERROR';
            }
            $state['qualification_complete'] = $state['qualification_complete']
                && ($fixture['status'] ?? null) === STATUS_PASS && $state['fixture_exit_code'] === 0;
        }
        return $state;
    } finally {
        fclose($lease);
    }
}
