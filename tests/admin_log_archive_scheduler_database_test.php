<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_scheduler_database_test.php
 * Module Type: Disposable Database Integration Test
 * Purpose: Qualify short and capacity real-scheduler archive workflows.
 * Responsibilities:
 *   - Run a short default regression and an explicit 200,000-row capacity case.
 *   - Seed an owned MariaDB fixture with multiple eligible historical days.
 *   - Execute the actual request scheduler owner across process boundaries.
 *   - Verify orphan reclamation, fresh-row preservation, exact archive identities,
 *     persisted cadence, bounded work and idempotent caught-up retries.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use GalleryWorkflow\Fixture;
use function GalleryWorkflow\fixtureDatabase;

require_once __DIR__ . '/support/gallery_workflow_safety.php';

/** Fixed historical fixture volume. Type: int. Units: rows. Scope: owned scheduler database fixture. Consumers: synthetic incident seeding and exact archive verification. Rationale: exercise more than 200,000 logs while retaining the documented 169,275-row incident day. */
const ARCHIVE_SCHEDULER_SEED_ROWS = 200000;
/** Production-correlated day volume. Type: int. Units: rows. Scope: large eligible date in the owned fixture. Consumers: day distribution and exact row-count assertions. Rationale: preserve the supplied 19 November incident count. */
const ARCHIVE_SCHEDULER_LARGE_DAY_ROWS = 169275;
/** Bound one actual scheduler-owner process. Type: int. Units: seconds. Scope: one request-equivalent fixture process. Consumers: child runner timeout and the per-slice assertion. Rationale: shared-host request slices must finish well below a 90-second host limit. */
const ARCHIVE_SCHEDULER_SLICE_TIMEOUT_SECONDS = 90;
/** Bound total orchestration opportunities. Type: int. Units: owner calls. Scope: two-day segmented archive and cleanup fixture. Consumers: maintenance loop. Rationale: allows 401 segment writes, 401 segment verification calls, 401 exact-delete calls, orphan scan, day transitions and caught-up replay with margin. */
const ARCHIVE_SCHEDULER_MAX_OWNER_CALLS = 1600;
/** Exercise concurrent post-snapshot inserts without unbounded fixture growth. Type: int. Units: rows. Scope: separate current-day writer child. Consumers: fresh-row preservation assertions. Rationale: create a visible concurrent ineligible workload with a finite database bound. */
const ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT = 5000;
/** Bound the complete expensive fixture run. Type: int. Units: seconds. Scope: seed, scheduler slices, verification and repeat. Consumers: outer test watchdog. Rationale: fail a stalled qualification while allowing the full 200,000-row archive lifecycle. */
const ARCHIVE_SCHEDULER_OVERALL_DEADLINE_SECONDS = 1800;
/** Allow timestamp serialization's one-second resolution. Type: int. Units: seconds. Scope: persisted cadence assertion. Consumers: short and daily schedule checks. Rationale: `last_attempt_at` stores whole seconds while `next_run_at` is an epoch. */
const ARCHIVE_SCHEDULER_CADENCE_TOLERANCE_SECONDS = 1;
/** Expected retry after confirmed backlog work. Type: int. Units: seconds. Scope: archive maintenance retry cadence. Consumers: persisted short-cadence assertions. Rationale: match the reviewed one-minute backlog retry. */
const ARCHIVE_SCHEDULER_BACKLOG_CADENCE_SECONDS = 60;
/** Expected retry after reaching caught_up. Type: int. Units: seconds. Scope: archive maintenance daily cadence. Consumers: persisted caught-up assertions. Rationale: match the reviewed one-day normal interval. */
const ARCHIVE_SCHEDULER_DAILY_CADENCE_SECONDS = 86400;
/** Segment-size contract used to budget exact file and owner counts. Type: int. Units: rows per segment. Scope: segmented archive fixture estimates. Consumers: expected segment counts and call-budget comments. Rationale: match the production pipeline's reviewed maximum. */
const ARCHIVE_SCHEDULER_SEGMENT_ROW_LIMIT = 500;
/** Pace database seed commits. Type: int. Units: rows. Scope: 200,000-row fixture seeding. Consumers: transaction batch boundary. Rationale: limits transaction size while avoiding one commit per synthetic row. */
const ARCHIVE_SCHEDULER_SEED_BATCH_ROWS = 5000;
/** Pace concurrent writer commits. Type: int. Units: rows. Scope: fresh current-day writer. Consumers: transaction batch boundary. Rationale: keep concurrent writes visible while bounding transaction duration. */
const ARCHIVE_SCHEDULER_WRITER_BATCH_ROWS = 100;
/** Pace concurrent inserts. Type: int. Units: microseconds. Scope: current-day writer child. Consumers: writer throttle. Rationale: avoid saturating the disposable MariaDB while archive slices are measured. */
const ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS = 1000;
/** Pace child-process polling. Type: int. Units: microseconds. Scope: isolated owner/writer process supervision. Consumers: wall-time watchdog loops. Rationale: detect completion promptly without busy polling. */
const ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS = 50000;
/** Allow writer readiness. Type: int. Units: seconds. Scope: disposable concurrent-writer startup. Consumers: readiness deadline. Rationale: database startup is already complete before this child is launched. */
const ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS = 10;
/** Allow graceful writer stop. Type: int. Units: seconds. Scope: cleanup of the fixture-only writer. Consumers: writer join deadline. Rationale: stop promptly after the first real concurrent archive request. */
const ARCHIVE_SCHEDULER_WRITER_STOP_TIMEOUT_SECONDS = 10;
/** Default CLI regression workload. Type: int. Units: eligible historical rows. Scope: no-argument scheduler fixture. Consumers: seeded day distribution and exact ID verification. Rationale: both dates cross the first 500-row boundary and the larger day crosses the second. */
const ARCHIVE_SCHEDULER_DEFAULT_SEED_ROWS = 1502;
/** Default large-day distribution. Type: int. Units: eligible historical rows. Scope: no-argument scheduler fixture. Consumers: date split and expected segment count. Rationale: 1001 rows exercise a full two-segment boundary plus a third segment. */
const ARCHIVE_SCHEDULER_DEFAULT_LARGE_DAY_ROWS = 1001;
/** Default concurrent writer volume. Type: int. Units: rows. Scope: no-argument scheduler fixture. Consumers: independent fresh-row writer and retention assertions. Rationale: several committed batches provide concurrent ineligible rows without recreating the capacity workload. */
const ARCHIVE_SCHEDULER_DEFAULT_FRESH_ROW_LIMIT = 500;
/** Default continuation budget. Type: int. Units: owner calls. Scope: short two-day fixture. Consumers: actual scheduler maintenance loop. Rationale: allow all five segments to be written, verified and deleted plus lifecycle transitions with margin. */
const ARCHIVE_SCHEDULER_DEFAULT_MAX_OWNER_CALLS = 100;
/** Default complete fixture limit. Type: int. Units: seconds. Scope: no-argument scheduler regression. Consumers: outer run watchdog. Rationale: keep the ordinary two-day workflow bounded while leaving fixture startup margin. */
const ARCHIVE_SCHEDULER_DEFAULT_OVERALL_DEADLINE_SECONDS = 180;
/** Default fresh-writer throttle. Type: int. Units: microseconds per committed batch. Scope: no-argument scheduler regression. Consumers: concurrent row writer. Rationale: keep independent commits in flight across the first real scheduler opportunities. */
const ARCHIVE_SCHEDULER_DEFAULT_WRITER_PAUSE_MICROSECONDS = 100000;

/** Safe assertion failure carrying only test-authored context.
 * @return void Constructed only to terminate a failed fixture invariant.
 */
final class ArchiveSchedulerFixtureAssertion extends RuntimeException
{
}

/** Fail with bounded fixture context only; never print DSNs or credentials.
 * @param bool $condition Expected invariant.
 * @param string $message Safe failure context.
 * @return void Throws when the invariant is false.
 */
function archive_scheduler_db_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new ArchiveSchedulerFixtureAssertion($message);
    }
}

/** Return a SQL-status delta using only scalar per-session counters.
 * @param PDO $pdo The generated workflow connection.
 * @return array<string,int> Monotonic SQL counters for this PHP request.
 */
function archive_scheduler_db_sql_status(PDO $pdo): array
{
    $wanted = [
        'Com_select', 'Com_insert', 'Com_delete', 'Rows_sent',
        'Rows_examined', 'Handler_read_first', 'Handler_read_next',
    ];
    $rows = $pdo->query('SHOW SESSION STATUS')->fetchAll(PDO::FETCH_NUM);
    $status = [];
    foreach ($rows as $row) {
        $name = (string) ($row[0] ?? '');
        if (in_array($name, $wanted, true)) {
            $status[$name] = (int) ($row[1] ?? 0);
        }
    }
    return $status;
}

/** Add nonnegative SQL status deltas into the aggregate measured by the test.
 * @param array<string,int> $total Accumulator.
 * @param array<string,int> $before Start counters.
 * @param array<string,int> $after End counters.
 * @return void Updates the supplied accumulator.
 */
function archive_scheduler_db_accumulate_sql(
    array &$total,
    array $before,
    array $after,
): void {
    foreach ($after as $name => $value) {
        $total[$name] = ($total[$name] ?? 0)
            + max(0, $value - (int) ($before[$name] ?? 0));
    }
}

/** Select the short default workload or the explicit capacity workload.
 * @param bool $capacity Whether the caller selected `--capacity`.
 * @return array{mode:string,seed_rows:int,large_day_rows:int,fresh_row_limit:int,max_owner_calls:int,overall_deadline_seconds:int,writer_pause_microseconds:int} Exact fixture parameters for this invocation.
 */
function archive_scheduler_db_configuration(bool $capacity): array
{
    if ($capacity) {
        return [
            'mode' => 'capacity',
            'seed_rows' => ARCHIVE_SCHEDULER_SEED_ROWS,
            'large_day_rows' => ARCHIVE_SCHEDULER_LARGE_DAY_ROWS,
            'fresh_row_limit' => ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT,
            'max_owner_calls' => ARCHIVE_SCHEDULER_MAX_OWNER_CALLS,
            'overall_deadline_seconds' => ARCHIVE_SCHEDULER_OVERALL_DEADLINE_SECONDS,
            'writer_pause_microseconds' => ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS,
        ];
    }
    return [
        'mode' => 'default',
        'seed_rows' => ARCHIVE_SCHEDULER_DEFAULT_SEED_ROWS,
        'large_day_rows' => ARCHIVE_SCHEDULER_DEFAULT_LARGE_DAY_ROWS,
        'fresh_row_limit' => ARCHIVE_SCHEDULER_DEFAULT_FRESH_ROW_LIMIT,
        'max_owner_calls' => ARCHIVE_SCHEDULER_DEFAULT_MAX_OWNER_CALLS,
        'overall_deadline_seconds' => ARCHIVE_SCHEDULER_DEFAULT_OVERALL_DEADLINE_SECONDS,
        'writer_pause_microseconds' => ARCHIVE_SCHEDULER_DEFAULT_WRITER_PAUSE_MICROSECONDS,
    ];
}

/** Launch one owned PHP worker and collect its small JSON result.
 * @param string $script Current test file, invoked in an explicit worker mode.
 * @param list<string> $arguments Worker mode and its bounded arguments.
 * @param array<string,string> $environment Identity and DB settings from Fixture.
 * @param string $workingDirectory Owned fixture root.
 * @param int $timeout Maximum wall time for one bounded request worker.
 * @return array<string,mixed> Decoded worker evidence.
 */
function archive_scheduler_db_run_worker(
    string $script,
    array $arguments,
    array $environment,
    string $workingDirectory,
    int $timeout = ARCHIVE_SCHEDULER_SLICE_TIMEOUT_SECONDS,
): array {
    $process = proc_open(
        [PHP_BINARY, $script, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $workingDirectory,
        $environment,
        ['bypass_shell' => true],
    );
    archive_scheduler_db_check(is_resource($process), 'Could not start the isolated archive owner process.');
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $started = microtime(true);
    $status = proc_get_status($process);
    while ($status['running']) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        if (microtime(true) - $started > $timeout) {
            proc_terminate($process, 9);
            foreach ([1, 2] as $index) {
                fclose($pipes[$index]);
            }
            proc_close($process);
            throw new RuntimeException('Archive owner exceeded its per-request timeout.');
        }
        usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
        $status = proc_get_status($process);
    }
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    $elapsed = microtime(true) - $started;
    archive_scheduler_db_check(
        ($status['exitcode'] ?? $exitCode) === 0,
        'Archive owner process failed with exit status '
            . (string) ($status['exitcode'] ?? $exitCode) . '.',
    );
    $decoded = json_decode(trim($stdout), true);
    archive_scheduler_db_check(is_array($decoded), 'Archive owner emitted invalid evidence.');
    $decoded['_elapsed_seconds'] = $elapsed;
    return $decoded;
}

/** Advance only the disposable archive due checkpoint between bounded requests.
 * @param string $fixtureRoot Validated workflow application root.
 * @return void Makes the already scheduled owner due in this disposable fixture.
 */
function archive_scheduler_db_make_due(string $fixtureRoot): void
{
    $path = $fixtureRoot . '/cache/admin-log-archive-maintenance-state.json';
    $state = is_file($path)
        ? json_decode((string) file_get_contents($path), true)
        : [];
    archive_scheduler_db_check(is_array($state), 'Archive maintenance due state is unreadable.');
    $state['next_run_at'] = time() - 1;
    $temporary = $path . '.test-tmp';
    archive_scheduler_db_check(
        file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR)) !== false
            && rename($temporary, $path),
        'Could not advance the isolated archive due checkpoint.',
    );
}

/** Count files/bytes below one owned archive root without following links.
 * @param string $root Generated fixture archive directory.
 * @return array{files:int,bytes:int} Physical file inventory.
 */
function archive_scheduler_db_tree_size(string $root): array
{
    $result = ['files' => 0, 'bytes' => 0];
    if (!is_dir($root)) {
        return $result;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isFile()) {
            continue;
        }
        $result['files']++;
        $result['bytes'] += max(0, (int) $entry->getSize());
    }
    return $result;
}

/** Snapshot all immutable archive paths and content hashes for the retry check.
 * @param string $root Generated fixture archive directory.
 * @return array<string,string> Sorted relative path to SHA-256 mapping.
 */
function archive_scheduler_db_hash_tree(string $root): array
{
    $hashes = [];
    if (!is_dir($root)) {
        return $hashes;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isFile()) {
            continue;
        }
        $relative = substr($entry->getPathname(), strlen($root) + 1);
        $hashes[$relative] = hash_file('sha256', $entry->getPathname());
    }
    ksort($hashes, SORT_STRING);
    return $hashes;
}

/** Locate temporary work artifacts that should not survive a caught-up pass.
 * @param string $root Generated fixture archive directory.
 * @return list<string> Relative stray artifact paths.
 */
function archive_scheduler_db_stray_work_files(string $root): array
{
    $strays = [];
    if (!is_dir($root)) {
        return $strays;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isFile()) {
            continue;
        }
        $name = $entry->getFilename();
        if (str_ends_with($name, '.tmp')
            || in_array($name, ['checkpoint.json', '.worker.lock'], true)
            || preg_match('/\A\.admin-log-(?:json|html|zip)-/', $name) === 1
        ) {
            $strays[] = substr($entry->getPathname(), strlen($root) + 1);
        }
    }
    sort($strays, SORT_STRING);
    return $strays;
}

/** Parse the verifier's exact two-date input and reject incomplete identities.
 * @param string $encoded JSON list of exactly two distinct calendar dates.
 * @return list<string> Valid canonical dates.
 */
function archive_scheduler_db_verifier_dates(string $encoded): array
{
    $dates = json_decode($encoded, true);
    if (!is_array($dates) || !array_is_list($dates) || count($dates) !== 2) {
        throw new ArchiveSchedulerFixtureAssertion(
            'Verifier requires exactly two canonical archive dates.',
        );
    }
    foreach ($dates as $date) {
        if (!is_string($date)
            || preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $date) !== 1
            || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
        ) {
            throw new ArchiveSchedulerFixtureAssertion(
                'Verifier rejected an empty or malformed archive date.',
            );
        }
    }
    if ($dates[0] === $dates[1]) {
        throw new ArchiveSchedulerFixtureAssertion(
            'Verifier archive dates must be distinct.',
        );
    }
    return $dates;
}

/** Execute one isolated archive scheduler action.
 * @param string $mode Worker selector.
 * @param list<string> $arguments Complete CLI argument vector.
 * @return never Emits bounded JSON and exits.
 */
function archive_scheduler_db_worker(string $mode, array $arguments): never
{
    $fixtureRoot = (string) getenv('GALLERY_WORKFLOW_FIXTURE');
    $token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
    \GalleryWorkflow\validateFixture($fixtureRoot, $token);
    $GLOBALS['_SESSION'] = [];
    require $fixtureRoot . '/app/bootstrap_full.php';
    if ($mode === '--fresh-writer') {
        $freshLimit = filter_var(
            getenv('ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT')
                ?: (string) ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT,
            FILTER_VALIDATE_INT,
        );
        $writerPause = filter_var(
            getenv('ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS')
                ?: (string) ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS,
            FILTER_VALIDATE_INT,
        );
        archive_scheduler_db_check(
            is_int($freshLimit)
                && $freshLimit > 0
                && $freshLimit <= ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT
                && is_int($writerPause)
                && $writerPause > 0,
            'Concurrent writer fixture configuration is invalid.',
        );
        $pdo = \Gallery\Core\db();
        $insert = $pdo->prepare(
            "INSERT INTO admin_logs (user_id, level, event_key, message, context_json, created_at)"
                . " VALUES (NULL, 'info', 'archive_scheduler_fresh', ?, ?, ?)",
        );
        $date = date('Y-m-d H:i:s');
        $pdo->beginTransaction();
        $written = 0;
        for ($index = 0; $index < $freshLimit; $index++) {
            if (is_file($fixtureRoot . '/tmp/archive-writer-stop')) {
                break;
            }
            $insert->execute([
                'concurrent post-snapshot log ' . $index,
                json_encode(['writer_index' => $index], JSON_THROW_ON_ERROR),
                $date,
            ]);
            $written++;
            if ($written % ARCHIVE_SCHEDULER_WRITER_BATCH_ROWS === 0) {
                $pdo->commit();
                file_put_contents($fixtureRoot . '/tmp/archive-writer-count', (string) $written);
                $pdo->beginTransaction();
                usleep($writerPause);
            }
        }
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
        file_put_contents($fixtureRoot . '/tmp/archive-writer-count', (string) $written);
        echo json_encode(['written' => $written], JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if ($mode === '--scheduler-owner') {
        $pdo = \Gallery\Core\db();
        $before = archive_scheduler_db_sql_status($pdo);
        $started = microtime(true);
        $tick = \Gallery\Services\request_scheduler_tick(
            null,
            '',
            true,
            'logs',
        );
        $elapsed = microtime(true) - $started;
        $after = archive_scheduler_db_sql_status($pdo);
        $sql = [];
        foreach ($after as $name => $value) {
            $sql[$name] = max(0, $value - (int) ($before[$name] ?? 0));
        }
        $archiveState = \Gallery\Services\admin_log_archive_state();
        $schedulerState = \Gallery\Services\request_scheduler_read_state();
        echo json_encode([
            'tick' => $tick,
            'archive_state' => $archiveState,
            'scheduler_state' => [
                'task' => $schedulerState['task'] ?? '',
                'expires_at' => $schedulerState['expires_at'] ?? 0,
                'receipt' => $schedulerState['receipts']['logs'] ?? [],
            ],
            'elapsed_seconds' => $elapsed,
            'peak_memory_bytes' => memory_get_peak_usage(true),
            'sql' => $sql,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    if ($mode === '--verify-archives') {
        $dates = archive_scheduler_db_verifier_dates(
            (string) ($arguments[2] ?? '[]'),
        );
        $root = \Gallery\Services\admin_log_archive_root_dir();
        $all = [];
        foreach ($dates as $date) {
            $published = \Gallery\Services\admin_log_archive_job_published_index((string) $date);
            if (empty($published['ok'])) {
                throw new RuntimeException('Published archive index failed independent verification.');
            }
            $index = (array) $published['index'];
            $ids = [];
            $segments = [];
            foreach ((array) $index['segments'] as $segment) {
                $path = (string) $published['path'] . DIRECTORY_SEPARATOR . (string) $segment['file'];
                $verified = \Gallery\Services\admin_log_archive_job_verify_segment($path);
                if (empty($verified['ok'])) {
                    throw new RuntimeException('Published archive segment failed verification.');
                }
                foreach ((array) $verified['manifest']['rows'] as $row) {
                    $ids[] = (int) ($row['id'] ?? 0);
                }
                $segments[] = [
                    'file' => (string) $segment['file'],
                    'sha256' => (string) $segment['sha256'],
                    'bytes' => max(0, (int) ($segment['bytes'] ?? 0)),
                    'rows' => (int) ($segment['row_count'] ?? 0),
                ];
            }
            if (file_put_contents(
                $fixtureRoot . '/tmp/exported-' . $date . '.ids',
                implode("\n", $ids) . "\n",
            ) === false) {
                throw new ArchiveSchedulerFixtureAssertion('Could not persist exact exported row identity evidence.');
            }
            $all[(string) $date] = [
                'row_count' => count($ids),
                'index_row_count' => (int) ($index['row_count'] ?? -1),
                'segment_count' => count($segments),
                'segments' => $segments,
                'archive_path' => substr((string) $published['path'], strlen($root) + 1),
            ];
        }
        echo json_encode($all, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    throw new RuntimeException('Unknown archive scheduler test worker mode.');
}

/** Worker commands used by the scheduler and archive verification fixture.
 * Type: list<string>. Units: CLI mode tokens. Scope: archive fixture subprocesses.
 * Consumers: command dispatch before workload selection.
 * Rationale: recognize only the three owned worker operations.
 */
const ARCHIVE_SCHEDULER_WORKER_MODES = [
    '--fresh-writer',
    '--scheduler-owner',
    '--verify-archives',
];

$cliArguments = array_slice($argv, 1);
$requestedMode = (string) ($cliArguments[0] ?? '');
if (in_array($requestedMode, ARCHIVE_SCHEDULER_WORKER_MODES, true)) {
    $expectedArgumentCount = $requestedMode === '--verify-archives' ? 2 : 1;
    if (count($cliArguments) !== $expectedArgumentCount) {
        fwrite(STDERR, "Archive scheduler worker received invalid arguments.\n");
        exit(2);
    }
    try {
        archive_scheduler_db_worker($requestedMode, $argv);
    } catch (Throwable $exception) {
        $detail = $exception instanceof ArchiveSchedulerFixtureAssertion
            ? $exception->getMessage()
            : $exception::class;
        fwrite(STDERR, 'Archive scheduler worker failure: ' . $detail . "\n");
        exit(2);
    }
}

$capacityMode = $cliArguments === ['--capacity'];
if ($capacityMode && !in_array(getenv('PHP_GALLERY_AUDIT_CLASS'), [false, 'capacity'], true)) {
    fwrite(STDERR, "Archive capacity is unavailable inside a routine audit child.\n");
    exit(2);
}
if ($cliArguments !== [] && !$capacityMode) {
    fwrite(STDERR, "Archive scheduler database test accepts no arguments or --capacity.\n");
    exit(2);
}
$configuration = archive_scheduler_db_configuration($capacityMode);

$enabled = getenv('GALLERY_WORKFLOW_ENABLE') === 'disposable-only'
    && getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
foreach (['pdo_mysql', 'zip'] as $extension) {
    $enabled = $enabled && extension_loaded($extension);
}
if (!$enabled || !function_exists('proc_open')) {
    $prefix = getenv('GALLERY_WORKFLOW_REQUIRED') === '1' ? 'BLOCKED' : 'SKIP';
    echo $prefix . " archive scheduler database qualification needs the disposable workflow MariaDB configuration\n";
    exit($prefix === 'BLOCKED' ? 1 : 0);
}

require_once __DIR__ . '/support/gallery_workflow_fixture.php';
require_once __DIR__ . '/support/gallery_workflow_safety.php';

$fixture = null;
$writer = null;
$stage = 'fixture startup';
$checks = 0;
$testStartedAt = microtime(true);
$metrics = [
    'mode' => $configuration['mode'],
    'configured_seed_rows' => $configuration['seed_rows'],
    'configured_large_day_rows' => $configuration['large_day_rows'],
    'configured_fresh_row_limit' => $configuration['fresh_row_limit'],
    'owner_calls' => 0,
    'peak_worker_memory_bytes' => 0,
    'max_archive_files' => 0,
    'max_archive_bytes' => 0,
    'max_active_work_bytes' => 0,
    'sql' => [],
    'cadence_short_calls' => 0,
    'cadence_daily_calls' => 0,
    'orphan_files_removed' => 0,
    'orphan_bytes_removed' => 0,
];
$exit = 0;
try {
    archive_scheduler_db_check(
        $configuration['seed_rows'] === ($capacityMode
            ? ARCHIVE_SCHEDULER_SEED_ROWS
            : ARCHIVE_SCHEDULER_DEFAULT_SEED_ROWS)
            && $configuration['large_day_rows'] === ($capacityMode
                ? ARCHIVE_SCHEDULER_LARGE_DAY_ROWS
                : ARCHIVE_SCHEDULER_DEFAULT_LARGE_DAY_ROWS)
            && $configuration['fresh_row_limit'] === ($capacityMode
                ? ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT
                : ARCHIVE_SCHEDULER_DEFAULT_FRESH_ROW_LIMIT)
            && $configuration['max_owner_calls'] === ($capacityMode
                ? ARCHIVE_SCHEDULER_MAX_OWNER_CALLS
                : ARCHIVE_SCHEDULER_DEFAULT_MAX_OWNER_CALLS)
            && $configuration['overall_deadline_seconds'] === ($capacityMode
                ? ARCHIVE_SCHEDULER_OVERALL_DEADLINE_SECONDS
                : ARCHIVE_SCHEDULER_DEFAULT_OVERALL_DEADLINE_SECONDS)
            && $configuration['writer_pause_microseconds'] === ($capacityMode
                ? ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS
                : ARCHIVE_SCHEDULER_DEFAULT_WRITER_PAUSE_MICROSECONDS),
        'Scheduler CLI mode did not select its documented workload bounds.',
    );
    $fixture = new Fixture(dirname(__DIR__), getenv());
    $fixture->start();
    $root = \GalleryWorkflow\validateFixture($fixture->directory, $fixture->token);
    $environment = $fixture->environment();
    $environment['ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT'] = (string) $configuration['fresh_row_limit'];
    $environment['ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS'] = (string) $configuration['writer_pause_microseconds'];
    $pdo = fixtureDatabase($root, $fixture->token);
    $rejectedDateInputs = 0;
    foreach (['[]', '["","2026-10-01"]', '["2026-02-30","2026-10-01"]'] as $invalidDates) {
        try {
            archive_scheduler_db_verifier_dates($invalidDates);
        } catch (ArchiveSchedulerFixtureAssertion) {
            $rejectedDateInputs++;
            continue;
        }
        throw new ArchiveSchedulerFixtureAssertion('Verifier accepted an empty or malformed date list.');
    }
    archive_scheduler_db_check($rejectedDateInputs === 3, 'Verifier negative date controls were incomplete.');
    $checks++;
    $archiveRoot = $root . '/data/admin-log-archives';
    $cacheStatePath = $root . '/cache/admin-log-archive-maintenance-state.json';
    $dateLarge = (new DateTimeImmutable('today'))->modify('-70 days')->format('Y-m-d');
    $dateSmall = (new DateTimeImmutable('today'))->modify('-71 days')->format('Y-m-d');
    mkdir($root . '/tmp', 0700, true);

    $stage = '200,000-row MariaDB seed';
    $pdo->exec('TRUNCATE TABLE admin_logs');
    $insert = $pdo->prepare(
        "INSERT INTO admin_logs (user_id, level, event_key, message, context_json, created_at)"
            . " VALUES (NULL, 'warning', 'auth.schema_inspection_unavailable', ?, ?, ?)",
    );
    $pdo->beginTransaction();
    $seeded = 0;
    $expectedByDate = [$dateSmall => [], $dateLarge => []];
    for ($index = 0; $index < $configuration['seed_rows']; $index++) {
        $date = $index < $configuration['large_day_rows'] ? $dateLarge : $dateSmall;
        $createdAt = $date . ' 16:10:00';
        $insert->execute([
            'Synthetic schema inspection incident row ' . $index,
            json_encode(['synthetic_fixture' => true, 'sequence' => $index], JSON_THROW_ON_ERROR),
            $createdAt,
        ]);
        $seeded++;
        if ($seeded % ARCHIVE_SCHEDULER_SEED_BATCH_ROWS === 0) {
            $pdo->commit();
            $pdo->beginTransaction();
        }
    }
    $pdo->commit();
    $idsQuery = $pdo->prepare(
        'SELECT id FROM admin_logs WHERE event_key = ? AND created_at >= ? AND created_at < ? ORDER BY id ASC',
    );
    foreach ([$dateLarge, $dateSmall] as $date) {
        $start = $date . ' 00:00:00';
        $end = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $idsQuery->execute(['auth.schema_inspection_unavailable', $start, $end]);
        $expectedByDate[$date] = array_map('intval', $idsQuery->fetchAll(PDO::FETCH_COLUMN));
    }
    archive_scheduler_db_check($seeded === $configuration['seed_rows'], 'Synthetic archive seed count mismatched.');
    archive_scheduler_db_check(
        count($expectedByDate[$dateLarge]) === $configuration['large_day_rows'],
        $capacityMode
            ? '169,275-row capacity day was not seeded.'
            : 'Default 1,001-row segment boundary day was not seeded.',
    );
    archive_scheduler_db_check(
        count($expectedByDate[$dateSmall])
            === $configuration['seed_rows'] - $configuration['large_day_rows'],
        'Second eligible archive day has an unexpected row count.',
    );
    foreach ($expectedByDate as $date => $ids) {
        file_put_contents($root . '/tmp/expected-' . $date . '.ids', implode("\n", $ids) . "\n");
    }
    $newOrphanDirectory = $archiveRoot . '/2020/01';
    mkdir($newOrphanDirectory, 0775, true);
    $orphan = tempnam($newOrphanDirectory, '.admin-log-json-');
    archive_scheduler_db_check(is_string($orphan), 'Could not create an authentic legacy tempnam orphan.');
    file_put_contents($orphan, str_repeat('legacy orphan fixture ', 200));
    touch($orphan, time() - 172800);
    $orphanBytes = filesize($orphan);
    $orphanName = basename($orphan);

    $stage = 'concurrent fresh ineligible writer';
    $writer = proc_open(
        [PHP_BINARY, __FILE__, '--fresh-writer'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . '/tmp/archive-writer.log', 'a'], 2 => ['file', $root . '/tmp/archive-writer-error.log', 'a']],
        $writerPipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_scheduler_db_check(is_resource($writer), 'Could not start the concurrent fixture row writer.');
    fclose($writerPipes[0]);
    $writerStarted = microtime(true);
    while (!is_file($root . '/tmp/archive-writer-count')
        && microtime(true) - $writerStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
    ) {
        usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
    }
    archive_scheduler_db_check(is_file($root . '/tmp/archive-writer-count'), 'Concurrent writer did not begin.');

    $stage = 'bounded real scheduler owner slices';
    file_put_contents($cacheStatePath, json_encode([
        'next_run_at' => 0,
        'retention_days' => 30,
    ], JSON_THROW_ON_ERROR));
    $caughtUp = false;
    while ($metrics['owner_calls'] < $configuration['max_owner_calls']) {
        archive_scheduler_db_make_due($root);
        $worker = archive_scheduler_db_run_worker(
            __FILE__,
            ['--scheduler-owner'],
            $environment,
            $root,
        );
        $metrics['owner_calls']++;
        $elapsed = (float) ($worker['_elapsed_seconds'] ?? $worker['elapsed_seconds'] ?? 0.0);
        $metrics['peak_worker_memory_bytes'] = max(
            $metrics['peak_worker_memory_bytes'],
            (int) ($worker['peak_memory_bytes'] ?? 0),
        );
        archive_scheduler_db_check($elapsed <= ARCHIVE_SCHEDULER_SLICE_TIMEOUT_SECONDS, 'Owner slice exceeded the 90-second request limit.');
        archive_scheduler_db_check(($worker['tick']['task'] ?? '') === 'logs', 'Real request scheduler did not admit the logs owner.');
        archive_scheduler_db_check(!empty($worker['tick']['ok']), 'Real request scheduler reported owner failure.');
        archive_scheduler_db_accumulate_sql(
            $metrics['sql'],
            array_fill_keys(array_keys((array) ($worker['sql'] ?? [])), 0),
            (array) ($worker['sql'] ?? []),
        );
        $archiveState = (array) ($worker['archive_state'] ?? []);
        $lastResult = (array) ($archiveState['last_result'] ?? []);
        $metrics['last_owner_progress'] = array_intersect_key(
            $lastResult,
            array_flip([
                'reason', 'archive_date', 'worker_state', 'confirmed_rows',
                'verified_rows', 'reconciled_rows', 'confirmed_deleted_rows',
                'total_rows', 'active_work_bytes', 'cleanup_complete', 'has_more',
            ]),
        );
        $metrics['max_active_work_bytes'] = max(
            $metrics['max_active_work_bytes'],
            max(0, (int) ($lastResult['active_work_bytes'] ?? 0)),
        );
        $nextRunAt = (int) ($archiveState['next_run_at'] ?? 0);
        $lastAttempt = strtotime((string) ($archiveState['last_attempt_at'] ?? ''));
        archive_scheduler_db_check($lastAttempt !== false && $nextRunAt > $lastAttempt, 'Archive owner did not persist its next due time.');
        $cadence = $nextRunAt - $lastAttempt;
        if (!empty($lastResult['has_more']) || !empty($lastResult['busy'])) {
            archive_scheduler_db_check(
                in_array((string) ($worker['tick']['outcome'] ?? ''), ['continued', 'busy'], true),
                'Scheduler receipt did not describe the bounded continuation.',
            );
            archive_scheduler_db_check(
                abs($cadence - ARCHIVE_SCHEDULER_BACKLOG_CADENCE_SECONDS)
                    <= ARCHIVE_SCHEDULER_CADENCE_TOLERANCE_SECONDS,
                'Backlog retry did not record the safe 60-second cadence.',
            );
            $metrics['cadence_short_calls']++;
        } elseif (($lastResult['reason'] ?? '') === 'caught_up') {
            archive_scheduler_db_check(
                ($worker['tick']['outcome'] ?? '') === 'completed',
                'Scheduler did not report completed after caught_up.',
            );
            archive_scheduler_db_check(
                abs($cadence - ARCHIVE_SCHEDULER_DAILY_CADENCE_SECONDS)
                    <= ARCHIVE_SCHEDULER_CADENCE_TOLERANCE_SECONDS,
                'Caught-up maintenance did not record the daily cadence.',
            );
            $metrics['cadence_daily_calls']++;
            $caughtUp = true;
            break;
        }
        $cleanup = (array) ($archiveState['orphan_cleanup'] ?? []);
        $metrics['orphan_files_removed'] = max($metrics['orphan_files_removed'], (int) ($cleanup['removed_files'] ?? 0));
        $metrics['orphan_bytes_removed'] = max($metrics['orphan_bytes_removed'], (int) ($cleanup['removed_bytes'] ?? 0));
        $tree = archive_scheduler_db_tree_size($archiveRoot);
        $metrics['max_archive_files'] = max($metrics['max_archive_files'], $tree['files']);
        $metrics['max_archive_bytes'] = max($metrics['max_archive_bytes'], $tree['bytes']);
        $receipt = (array) ($worker['scheduler_state']['receipt'] ?? []);
        archive_scheduler_db_check(($receipt['outcome'] ?? '') !== 'failed', 'Scheduler persisted a failed logs owner receipt.');
        $checks++;
        if (microtime(true) - $testStartedAt > $configuration['overall_deadline_seconds']) {
            throw new RuntimeException('Archive scheduler qualification exceeded its overall fixture budget.');
        }
    }
    $writerStop = $root . '/tmp/archive-writer-stop';
    file_put_contents($writerStop, 'stop');
    if (is_resource($writer)) {
        $writerStatus = proc_get_status($writer);
        if ($writerStatus['running']) {
            $writerDeadline = microtime(true) + ARCHIVE_SCHEDULER_WRITER_STOP_TIMEOUT_SECONDS;
            while ($writerStatus['running'] && microtime(true) < $writerDeadline) {
                usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
                $writerStatus = proc_get_status($writer);
            }
            if ($writerStatus['running']) {
                proc_terminate($writer, 9);
            }
        }
        proc_close($writer);
        $writer = null;
    }
    archive_scheduler_db_check($caughtUp, 'Archive backlog did not reach caught_up within the bounded owner-call limit.');

    $stage = 'independent archive/index/ID verification';
    $verified = archive_scheduler_db_run_worker(
        __FILE__,
        ['--verify-archives', json_encode([$dateSmall, $dateLarge], JSON_THROW_ON_ERROR)],
        $environment,
        $root,
    );
    foreach ([$dateSmall, $dateLarge] as $date) {
        $expected = (string) file_get_contents($root . '/tmp/expected-' . $date . '.ids');
        $actualPath = $root . '/tmp/exported-' . $date . '.ids';
        archive_scheduler_db_check(
            is_file($actualPath)
                && $expected === (string) file_get_contents($actualPath),
            'Segment manifests exported a different set of row IDs.',
        );
        archive_scheduler_db_check(
            (int) ($verified[$date]['row_count'] ?? 0) === count($expectedByDate[$date])
                && (int) ($verified[$date]['index_row_count'] ?? 0) === count($expectedByDate[$date]),
            'Verified archive index row count differs from the eligible snapshot.',
        );
        $checks++;
    }
    $largeSegments = (int) ($verified[$dateLarge]['segment_count'] ?? 0);
    $smallSegments = (int) ($verified[$dateSmall]['segment_count'] ?? 0);
    $expectedLargeSegments = (int) ceil(
        $configuration['large_day_rows'] / ARCHIVE_SCHEDULER_SEGMENT_ROW_LIMIT,
    );
    $expectedSmallRows = $configuration['seed_rows'] - $configuration['large_day_rows'];
    $expectedSmallSegments = (int) ceil(
        $expectedSmallRows / ARCHIVE_SCHEDULER_SEGMENT_ROW_LIMIT,
    );
    archive_scheduler_db_check(
        $largeSegments === $expectedLargeSegments
            && $smallSegments === $expectedSmallSegments,
        'Archive segment counts differ from the bounded 500-row partition.',
    );
    $checks++;

    $stage = 'row cleanup and fresh-log preservation';
    $freshCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM admin_logs WHERE event_key = 'archive_scheduler_fresh'",
    )->fetchColumn();
    $writerCount = is_file($root . '/tmp/archive-writer-count')
        ? (int) file_get_contents($root . '/tmp/archive-writer-count') : -1;
    // Bind values through a prepared query so the test uses the same fixed cutoff as maintenance.
    $eligible = $pdo->prepare('SELECT COUNT(*) FROM admin_logs WHERE event_key = ? AND created_at < ?');
    $eligible->execute([
        'auth.schema_inspection_unavailable',
        (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d 00:00:00'),
    ]);
    $eligibleRemaining = (int) $eligible->fetchColumn();
    archive_scheduler_db_check($eligibleRemaining === 0, 'Eligible seeded log rows remain after archive cleanup.');
    archive_scheduler_db_check($freshCount > 0, 'Concurrent writer did not create ineligible rows.');
    archive_scheduler_db_check($freshCount === $writerCount, 'A concurrently committed fresh row was not retained.');
    $freshRows = (int) $pdo->query(
        "SELECT COUNT(*) FROM admin_logs WHERE event_key = 'archive_scheduler_fresh' AND created_at >= CURRENT_DATE()",
    )->fetchColumn();
    archive_scheduler_db_check($freshRows === $freshCount, 'A concurrent current-day log was removed by historical cleanup.');
    archive_scheduler_db_check(!file_exists($orphan), 'Authentic old tempnam orphan was not reclaimed.');
    archive_scheduler_db_check($metrics['orphan_files_removed'] === 1, 'Expected exactly one historical tempnam orphan to be reclaimed.');
    archive_scheduler_db_check($metrics['orphan_bytes_removed'] === $orphanBytes, 'Orphan reclaim byte accounting did not match the removed file.');
    archive_scheduler_db_check(
        archive_scheduler_db_stray_work_files($archiveRoot) === [],
        'Obsolete temporary archive work files remain after caught_up.',
    );
    archive_scheduler_db_check($metrics['cadence_short_calls'] > 0 && $metrics['cadence_daily_calls'] > 0, 'Both safe short retry and daily cadence evidence are required.');
    $checks += 6;

    $stage = 'archive idempotence';
    $archiveHashesBefore = archive_scheduler_db_hash_tree($archiveRoot);
    $remainingBefore = (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn();
    archive_scheduler_db_make_due($root);
    $repeat = archive_scheduler_db_run_worker(
        __FILE__,
        ['--scheduler-owner'],
        $environment,
        $root,
    );
    $metrics['owner_calls']++;
    $metrics['peak_worker_memory_bytes'] = max(
        $metrics['peak_worker_memory_bytes'],
        (int) ($repeat['peak_memory_bytes'] ?? 0),
    );
    archive_scheduler_db_check(
        (float) ($repeat['_elapsed_seconds'] ?? 0.0)
            <= ARCHIVE_SCHEDULER_SLICE_TIMEOUT_SECONDS,
        'Idempotent caught-up request exceeded the 90-second limit.',
    );
    $repeatResult = (array) ($repeat['archive_state']['last_result'] ?? []);
    archive_scheduler_db_check(($repeat['tick']['task'] ?? '') === 'logs', 'Caught-up retry did not use the actual logs scheduler.');
    archive_scheduler_db_check(($repeatResult['reason'] ?? '') === 'caught_up', 'Idempotent retry did not remain caught up.');
    $repeatCadence = (int) ($repeat['archive_state']['next_run_at'] ?? 0)
        - (int) strtotime((string) ($repeat['archive_state']['last_attempt_at'] ?? ''));
    archive_scheduler_db_check(
        abs($repeatCadence - ARCHIVE_SCHEDULER_DAILY_CADENCE_SECONDS)
            <= ARCHIVE_SCHEDULER_CADENCE_TOLERANCE_SECONDS,
        'Idempotent caught-up retry lost its daily cadence.',
    );
    $archiveHashesAfter = archive_scheduler_db_hash_tree($archiveRoot);
    archive_scheduler_db_check($archiveHashesAfter === $archiveHashesBefore, 'Idempotent retry changed archive filenames or content hashes.');
    archive_scheduler_db_check(
        archive_scheduler_db_stray_work_files($archiveRoot) === [],
        'Temporary archive work files reappeared after the caught-up retry.',
    );
    $remainingAfter = (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn();
    archive_scheduler_db_check($remainingAfter === $remainingBefore, 'Idempotent retry deleted additional rows.');
    $metrics['last_owner_progress'] = array_intersect_key(
        $repeatResult,
        array_flip([
            'reason', 'archive_date', 'worker_state', 'confirmed_rows',
            'verified_rows', 'reconciled_rows', 'confirmed_deleted_rows',
            'total_rows', 'active_work_bytes', 'cleanup_complete', 'has_more',
        ]),
    );
    $metrics['repeat_sql'] = (array) ($repeat['sql'] ?? []);
    $metrics['idempotent_repeat_owner_calls'] = 1;
    $metrics['archive_paths'] = [
        $dateSmall => $verified[$dateSmall]['archive_path'] ?? '',
        $dateLarge => $verified[$dateLarge]['archive_path'] ?? '',
    ];
    $metrics['segment_counts'] = [$dateSmall => $smallSegments, $dateLarge => $largeSegments];
    $metrics['verified_seed_rows'] = array_sum(array_map('count', $expectedByDate));
    $metrics['fresh_rows_retained'] = $freshCount;
    $metrics['final_archive_files'] = count($archiveHashesAfter);
    $metrics['final_archive_bytes'] = array_sum(array_map(
        static fn(string $relative): int => filesize($archiveRoot . '/' . $relative) ?: 0,
        array_keys($archiveHashesAfter),
    ));
    $checks += 6;
    echo 'PASS admin log scheduler database qualification: '
        . json_encode($metrics, JSON_UNESCAPED_SLASHES) . "\n";
    if ($capacityMode) {
        echo 'AUDIT_METRICS ' . json_encode([
            'verified_capacity_rows' => $metrics['verified_seed_rows'],
        ], JSON_THROW_ON_ERROR) . "\n";
    }
} catch (Throwable $exception) {
    $exit = 1;
    $detail = $exception instanceof ArchiveSchedulerFixtureAssertion
        ? $exception->getMessage()
        : $exception::class;
    fwrite(STDERR, 'FAIL archive scheduler database fixture at ' . $stage . ': '
        . $detail . '; metrics=' . json_encode($metrics, JSON_UNESCAPED_SLASHES) . "\n");
} finally {
    if ($fixture instanceof Fixture) {
        try {
            if (is_resource($writer)) {
                file_put_contents($fixture->directory . '/tmp/archive-writer-stop', 'stop');
                proc_terminate($writer, 9);
                proc_close($writer);
            }
            $fixture->close();
        } catch (Throwable) {
            $exit = 1;
            fwrite(STDERR, "FAIL archive scheduler fixture cleanup\n");
        }
    }
}
exit($exit);
