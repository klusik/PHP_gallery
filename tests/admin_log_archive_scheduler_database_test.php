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
 *   - Exercise fresh production logging and a complete export beside archive work.
 *   - Continue a verified archive during an incomplete orphan inventory.
 *   - Verify bounded publication hashes for every staged segment.
 *   - Verify orphan reclamation, fresh-row preservation, exact archive identities,
 *     persisted cadence, bounded work and idempotent caught-up retries.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use GalleryWorkflow\Fixture;
use function GalleryWorkflow\fixtureDatabase;

require_once __DIR__ . '/support/gallery_workflow_safety.php';

/** Fixed historical fixture volume. Type: int. Units: rows. Scope: owned scheduler database fixture. Consumers: synthetic incident seeding and exact archive verification. Rationale: retain the authenticated 200,000-row archive capacity contract while keeping the observed 172,491-row active-job size. */
const ARCHIVE_SCHEDULER_SEED_ROWS = 200000;
/** Production-correlated day volume. Type: int. Units: rows. Scope: large eligible date in the owned fixture. Consumers: day distribution and exact row-count assertions. Rationale: retain the supplied 172,491-row active archive job with the remaining 27,509 eligible rows on a second day. */
const ARCHIVE_SCHEDULER_LARGE_DAY_ROWS = 172491;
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
/** Identify the owner of the concurrent disposable TXT export. Type: int. Units: administrator IDs. Scope: one isolated export job in the no-argument scheduler regression. Consumers: production export admission, status and download calls. Rationale: this positive synthetic identity is reserved to the test and has no production authority. */
const ARCHIVE_SCHEDULER_EXPORT_OWNER_ID = 910010;
/** Bound the incomplete orphan inventory fixture. Type: int. Units: files. Scope: no-argument scheduler liveness regression only. Consumers: legacy archive orphan scanner's 512-entry opportunities. Rationale: retain sufficient directory entries for repeated progress scans after the verified archive publishes. */
const ARCHIVE_SCHEDULER_ORPHAN_SENTINEL_COUNT = 4096;
/** Allow graceful writer stop. Type: int. Units: seconds. Scope: cleanup of the fixture-only writer. Consumers: writer join deadline. Rationale: stop promptly after the first real concurrent archive request. */
const ARCHIVE_SCHEDULER_WRITER_STOP_TIMEOUT_SECONDS = 10;
/** Default CLI regression workload. Type: int. Units: eligible historical rows. Scope: no-argument scheduler fixture. Consumers: seeded day distribution and exact ID verification. Rationale: both dates cross the first 500-row boundary and the larger day crosses the second. */
const ARCHIVE_SCHEDULER_DEFAULT_SEED_ROWS = 1502;
/** Default large-day distribution. Type: int. Units: eligible historical rows. Scope: no-argument scheduler fixture. Consumers: date split and expected segment count. Rationale: 1001 rows exercise a full two-segment boundary plus a third segment. */
const ARCHIVE_SCHEDULER_DEFAULT_LARGE_DAY_ROWS = 1001;
/** Default concurrent writer volume. Type: int. Units: rows. Scope: no-argument scheduler fixture. Consumers: independent fresh-row writer and retention assertions. Rationale: two committed batches demonstrate that the export and retention cover multiple independent writes. */
const ARCHIVE_SCHEDULER_DEFAULT_FRESH_ROW_LIMIT = 2;
/** Default fresh-writer transaction size. Type: int. Units: rows. Scope: no-argument scheduler fixture. Consumers: synthetic insert and production logger batch. Rationale: exercise two distinct commits at the active scheduler checkpoint. */
const ARCHIVE_SCHEDULER_DEFAULT_WRITER_BATCH_ROWS = 1;
/** Default continuation budget. Type: int. Units: owner calls. Scope: short two-day fixture. Consumers: actual scheduler maintenance loop. Rationale: allow all five segments to be written, verified and deleted plus lifecycle transitions with margin. */
const ARCHIVE_SCHEDULER_DEFAULT_MAX_OWNER_CALLS = 100;
/** Default complete fixture limit. Type: int. Units: seconds. Scope: no-argument scheduler regression. Consumers: outer run watchdog. Rationale: keep the ordinary two-day workflow bounded while leaving fixture startup margin. */
const ARCHIVE_SCHEDULER_DEFAULT_OVERALL_DEADLINE_SECONDS = 180;
/** Default fresh-writer throttle. Type: int. Units: microseconds per committed batch. Scope: no-argument scheduler regression. Consumers: concurrent row writer. Rationale: the active checkpoint barrier already coordinates the routine writer. */
const ARCHIVE_SCHEDULER_DEFAULT_WRITER_PAUSE_MICROSECONDS = 0;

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

/**
 * Count fixture events since the start of the scenario's reference day.
 * @param PDO $pdo Owned disposable database connection.
 * @param string $eventKey Exact fixture event identity.
 * @param string $referenceDayStart SQL timestamp for midnight on the day captured before writes begin.
 * @return int Number of matching rows from that day onward.
 */
function archive_scheduler_db_fresh_row_count(
    PDO $pdo,
    string $eventKey,
    string $referenceDayStart,
): int {
    $count = $pdo->prepare(
        'SELECT COUNT(*) FROM admin_logs WHERE event_key = ? AND created_at >= ?',
    );
    $count->execute([$eventKey, $referenceDayStart]);
    return (int) $count->fetchColumn();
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
    $stderrSummary = trim($stderr);
    foreach ($environment as $name => $value) {
        if ($value !== ''
            && preg_match('/(?:PASSWORD|SECRET|TOKEN|DSN|CREDENTIAL)/i', $name) === 1
        ) {
            $stderrSummary = str_replace($value, '[redacted]', $stderrSummary);
        }
    }
    $stderrSummary = substr($stderrSummary, 0, 1000);
    archive_scheduler_db_check(
        ($status['exitcode'] ?? $exitCode) === 0,
        'Archive owner process failed with exit status '
            . (string) ($status['exitcode'] ?? $exitCode)
            . ($stderrSummary === '' ? '.' : ': ' . $stderrSummary),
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

/** Restart the orphan cursor after adding fixture-owned entries between requests.
 * @param string $fixtureRoot Validated disposable application root.
 * @return void Persists an immediate fresh inventory opportunity.
 */
function archive_scheduler_db_restart_orphan_scan(string $fixtureRoot): void
{
    $path = $fixtureRoot . '/cache/admin-log-archive-maintenance-state.json';
    $state = is_file($path)
        ? json_decode((string) file_get_contents($path), true)
        : [];
    archive_scheduler_db_check(is_array($state), 'Archive maintenance state is unreadable.');
    $orphan = is_array($state['orphan_cleanup'] ?? null)
        ? $state['orphan_cleanup']
        : [];
    $orphan['cursor'] = null;
    $orphan['next_scan_at'] = 0;
    $state['orphan_cleanup'] = $orphan;
    $state['next_run_at'] = 0;
    $temporary = $path . '.test-tmp';
    archive_scheduler_db_check(
        file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR)) !== false
            && rename($temporary, $path),
        'Could not restart the isolated orphan scan after fixture changes.',
    );
}

/** Persist one expired archive-attempt receipt beside a real workspace checkpoint.
 * @param string $fixtureRoot Validated disposable application root.
 * @param string $date Existing checkpoint date whose next real scheduler stage may resume.
 * @param int $lastLogId Exact snapshot boundary for the stale receipt.
 * @param array<string,mixed> $checkpoint Stable checkpoint summary expected before resumption.
 * @return void Writes only the disposable maintenance receipt and test marker.
 */
function archive_scheduler_db_seed_expired_attempt(
    string $fixtureRoot,
    string $date,
    int $lastLogId,
    array $checkpoint,
): void {
    $path = $fixtureRoot . '/cache/admin-log-archive-maintenance-state.json';
    $state = is_file($path)
        ? json_decode((string) file_get_contents($path), true)
        : [];
    archive_scheduler_db_check(is_array($state), 'Archive maintenance state is unreadable.');
    $startedAt = time() - 60;
    $retryNotBefore = time() - 1;
    $state['segment_attempt'] = [
        'date' => $date,
        'last_log_id' => $lastLogId,
        'started_at' => $startedAt,
        'retry_not_before' => $retryNotBefore,
    ];
    $temporary = $path . '.test-tmp';
    archive_scheduler_db_check(
        file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR)) !== false
            && rename($temporary, $path),
        'Could not persist the expired archive attempt receipt.',
    );
    archive_scheduler_db_check(
        file_put_contents(
            $fixtureRoot . '/tmp/archive-expired-attempt-expected.json',
            json_encode([
                'date' => $date,
                'last_log_id' => $lastLogId,
                'started_at' => $startedAt,
                'retry_not_before' => $retryNotBefore,
                'checkpoint' => $checkpoint,
            ], JSON_THROW_ON_ERROR),
        ) !== false,
        'Could not persist expected stale-attempt recovery evidence.',
    );
}

/** Reduce one durable archive checkpoint to allocation and cursor evidence.
 * @param array<string,mixed> $state Production workspace state before/after a scheduler opportunity.
 * @return array{phase:string,confirmed_rows:int,verified_rows:int,verify_cursor:int,segments:list<array{file:string,sha256:string,row_count:int,first_log_id:int,last_log_id:int}>} Stable state for proving restricted continuation did not allocate another segment.
 */
function archive_scheduler_db_checkpoint_summary(array $state): array
{
    $segments = [];
    foreach ((array) ($state['segments'] ?? []) as $segment) {
        if (!is_array($segment)) {
            continue;
        }
        $segments[] = [
            'file' => (string) ($segment['file'] ?? ''),
            'sha256' => (string) ($segment['sha256'] ?? ''),
            'row_count' => max(0, (int) ($segment['row_count'] ?? 0)),
            'first_log_id' => max(0, (int) ($segment['first_log_id'] ?? 0)),
            'last_log_id' => max(0, (int) ($segment['last_log_id'] ?? 0)),
        ];
    }
    return [
        'phase' => (string) ($state['phase'] ?? ''),
        'confirmed_rows' => max(0, (int) ($state['confirmed_rows'] ?? 0)),
        'verified_rows' => max(0, (int) ($state['verified_rows'] ?? 0)),
        'verify_cursor' => max(0, (int) ($state['verify_cursor'] ?? 0)),
        'segments' => $segments,
    ];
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

/** Parse the verifier's one- or two-date input and reject incomplete identities.
 * @param string $encoded JSON list of one or two distinct calendar dates.
 * @return list<string> Valid canonical dates.
 */
function archive_scheduler_db_verifier_dates(string $encoded): array
{
    $dates = json_decode($encoded, true);
    if (!is_array($dates) || !array_is_list($dates)
        || !in_array(count($dates), [1, 2], true)
    ) {
        throw new ArchiveSchedulerFixtureAssertion(
            'Verifier requires one or two canonical archive dates.',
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
    if (count($dates) === 2 && $dates[0] === $dates[1]) {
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
        $configuredPause = getenv('ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS');
        $writerPause = $configuredPause === false
            ? ARCHIVE_SCHEDULER_WRITER_PAUSE_MICROSECONDS
            : filter_var($configuredPause, FILTER_VALIDATE_INT);
        archive_scheduler_db_check(
            is_int($freshLimit)
                && $freshLimit > 0
                && $freshLimit <= ARCHIVE_SCHEDULER_FRESH_ROW_LIMIT
                && is_int($writerPause)
                && $writerPause >= 0,
            'Concurrent writer fixture configuration is invalid.',
        );
        $pdo = \Gallery\Core\db();
        archive_scheduler_db_check(
            file_put_contents($fixtureRoot . '/tmp/archive-writer-ready', 'ready') !== false,
            'Could not announce the concurrent writer process.',
        );
        $waitStarted = microtime(true);
        while (!is_file($fixtureRoot . '/tmp/archive-scheduler-active')
            && microtime(true) - $waitStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
        ) {
            usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
        }
        archive_scheduler_db_check(
            is_file($fixtureRoot . '/tmp/archive-scheduler-active'),
            'Concurrent logger did not observe a real scheduler opportunity.',
        );
        $batchRows = $freshLimit === ARCHIVE_SCHEDULER_DEFAULT_FRESH_ROW_LIMIT
            ? ARCHIVE_SCHEDULER_DEFAULT_WRITER_BATCH_ROWS
            : ARCHIVE_SCHEDULER_WRITER_BATCH_ROWS;
        $logged = 0;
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
            if ($index % $batchRows === 0) {
                $receipt = \Gallery\Services\admin_log_event_result(
                    'info',
                    'archive_scheduler_fresh_logger',
                    'Production logger wrote during archive maintenance ' . $index,
                    ['writer_index' => $index],
                    ['category' => 'system', 'actor_user_id' => null],
                );
                archive_scheduler_db_check(
                    !empty($receipt['ok']),
                    'Production logger failed during concurrent archive maintenance.',
                );
                $logged++;
            }
            $written++;
            if ($written % $batchRows === 0) {
                $pdo->commit();
                file_put_contents($fixtureRoot . '/tmp/archive-writer-count', (string) $written);
                $pdo->beginTransaction();
                if ($writerPause > 0) {
                    usleep($writerPause);
                }
            }
        }
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
        file_put_contents($fixtureRoot . '/tmp/archive-writer-count', (string) $written);
        archive_scheduler_db_check(
            file_put_contents($fixtureRoot . '/tmp/archive-writer-done', 'done') !== false,
            'Could not persist the concurrent writer completion marker.',
        );
        echo json_encode(['written' => $written, 'logged' => $logged], JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if ($mode === '--export-worker') {
        \Gallery\Core\cms_runtime_kernel()->load('archive-maintenance-work');
        $waitStarted = microtime(true);
        while ((!is_file($fixtureRoot . '/tmp/archive-writer-done')
                || !is_file($fixtureRoot . '/tmp/archive-scheduler-ready'))
            && microtime(true) - $waitStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
        ) {
            usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
        }
        archive_scheduler_db_check(
            is_file($fixtureRoot . '/tmp/archive-writer-done')
                && is_file($fixtureRoot . '/tmp/archive-scheduler-ready'),
            'Concurrent logger or active scheduler did not reach export admission.',
        );
        $archiveState = \Gallery\Services\admin_log_archive_job_read_state(
            \Gallery\Services\admin_log_archive_job_workspace(),
        );
        archive_scheduler_db_check(
            in_array($archiveState['phase'] ?? '', ['writing', 'verifying', 'verified'], true),
            'Complete TXT export did not overlap an active archive checkpoint.',
        );
        $job = \Gallery\Services\admin_log_export_job_create(
            ['q' => 'Production logger wrote during archive maintenance'],
            ARCHIVE_SCHEDULER_EXPORT_OWNER_ID,
        );
        $jobId = (string) ($job['id'] ?? '');
        archive_scheduler_db_check(
            $jobId !== '' && (int) ($job['expected_rows'] ?? 0) > 0,
            'Complete TXT export did not snapshot production logger rows.',
        );
        archive_scheduler_db_check(
            file_put_contents($fixtureRoot . '/tmp/archive-export-snapshot-ready', 'ready') !== false,
            'Could not announce the complete TXT export snapshot.',
        );
        $waitStarted = microtime(true);
        while (!is_file($fixtureRoot . '/tmp/archive-scheduler-tick-started')
            && microtime(true) - $waitStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
        ) {
            usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
        }
        archive_scheduler_db_check(
            is_file($fixtureRoot . '/tmp/archive-scheduler-tick-started'),
            'Export worker did not overlap the production scheduler tick.',
        );
        $participantPath = $fixtureRoot . '/tmp/archive-export-participant';
        archive_scheduler_db_check(
            !file_exists($participantPath) || unlink($participantPath),
            'Could not release export/scheduler synchronization.',
        );
        $status = null;
        for ($slice = 0; $slice < 100; $slice++) {
            $status = \Gallery\Services\admin_log_export_job_status(
                $jobId,
                ARCHIVE_SCHEDULER_EXPORT_OWNER_ID,
            );
            archive_scheduler_db_check(is_array($status), 'Complete TXT export status disappeared.');
            if (($status['status'] ?? '') === 'completed') {
                break;
            }
            archive_scheduler_db_check(
                !in_array((string) ($status['status'] ?? ''), ['failed', 'cancelled'], true),
                'Complete TXT export failed during concurrent archive maintenance.',
            );
            \Gallery\Services\admin_log_export_job_process_one($jobId);
        }
        archive_scheduler_db_check(
            is_array($status) && ($status['status'] ?? '') === 'completed',
            'Complete TXT export did not finish through resumable worker slices.',
        );
        $descriptor = \Gallery\Services\admin_log_export_job_download_descriptor(
            $jobId,
            ARCHIVE_SCHEDULER_EXPORT_OWNER_ID,
        );
        archive_scheduler_db_check(
            is_array($descriptor) && is_file((string) ($descriptor['path'] ?? '')),
            'Completed TXT export did not publish a downloadable artifact.',
        );
        $contents = file_get_contents((string) $descriptor['path']);
        archive_scheduler_db_check(is_string($contents), 'Completed TXT export artifact could not be read.');
        preg_match_all('/^ID: ([0-9]+)$/m', $contents, $matches);
        archive_scheduler_db_check(file_put_contents(
            $fixtureRoot . '/tmp/archive-export-result.json',
            json_encode([
                'expected_rows' => (int) ($job['expected_rows'] ?? 0),
                'written_rows' => (int) ($status['written_rows'] ?? 0),
                'archive_phase' => (string) ($archiveState['phase'] ?? ''),
                'ids' => array_map('intval', $matches[1]),
            ], JSON_THROW_ON_ERROR),
        ) !== false, 'Could not persist the complete TXT export evidence.');
        exit(0);
    }
    if ($mode === '--initial-status') {
        \Gallery\Services\set_app_setting('admin_log_retention_days', '7');
        $status = \Gallery\Services\admin_log_archive_status();
        $policy = \Gallery\Controllers\admin_log_archive_policy_view_model($status);
        echo json_encode([
            'status' => $status,
            'policy' => $policy,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    }
    if ($mode === '--hold-archive-lock') {
        $lock = \Gallery\Services\admin_log_archive_acquire_lock();
        archive_scheduler_db_check(is_resource($lock), 'Could not own the isolated archive lock.');
        try {
            archive_scheduler_db_check(
                file_put_contents($fixtureRoot . '/tmp/archive-lock-ready', 'ready') !== false,
                'Could not announce the isolated archive lock owner.',
            );
            $waitStarted = microtime(true);
            while (!is_file($fixtureRoot . '/tmp/archive-lock-release')
                && microtime(true) - $waitStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
            ) {
                usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
            }
            archive_scheduler_db_check(
                is_file($fixtureRoot . '/tmp/archive-lock-release'),
                'The isolated archive lock owner did not receive release.',
            );
        } finally {
            \Gallery\Services\admin_log_archive_release_lock($lock);
        }
        echo json_encode(['released' => true], JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if ($mode === '--backoff-logger') {
        $receipt = \Gallery\Services\admin_log_event_result(
            'warning',
            'archive_scheduler_logger_backoff',
            'Production logger wrote during scheduler lock backoff',
            ['stage' => 'archive_lock_busy'],
            ['category' => 'system', 'actor_user_id' => null],
        );
        echo json_encode($receipt, JSON_THROW_ON_ERROR) . "\n";
        exit(empty($receipt['ok']) ? 2 : 0);
    }
    if ($mode === '--scheduler-owner') {
        $pdo = \Gallery\Core\db();
        $workspace = \Gallery\Services\admin_log_archive_job_workspace();
        $active = \Gallery\Services\admin_log_archive_job_read_state($workspace);
        $checkpointBefore = archive_scheduler_db_checkpoint_summary($active);
        $expiredAttemptExpectedPath = $fixtureRoot
            . '/tmp/archive-expired-attempt-expected.json';
        $expiredAttemptExpected = null;
        if (is_file($expiredAttemptExpectedPath)) {
            $expiredAttemptExpected = json_decode(
                (string) file_get_contents($expiredAttemptExpectedPath),
                true,
            );
            archive_scheduler_db_check(
                is_array($expiredAttemptExpected)
                    && ($expiredAttemptExpected['checkpoint'] ?? null) === $checkpointBefore,
                'Expired-attempt recovery did not start from its exact persisted checkpoint.',
            );
            $maintenance = \Gallery\Services\admin_log_archive_state();
            $staleAttempt = (array) ($maintenance['segment_attempt'] ?? []);
            archive_scheduler_db_check(
                ($staleAttempt['date'] ?? '') === ($expiredAttemptExpected['date'] ?? null)
                    && (int) ($staleAttempt['last_log_id'] ?? 0)
                        === (int) ($expiredAttemptExpected['last_log_id'] ?? -1)
                    && (int) ($staleAttempt['started_at'] ?? 0)
                        === (int) ($expiredAttemptExpected['started_at'] ?? -1)
                    && (int) ($staleAttempt['retry_not_before'] ?? PHP_INT_MAX)
                        === (int) ($expiredAttemptExpected['retry_not_before'] ?? -1)
                    && (int) ($staleAttempt['retry_not_before'] ?? PHP_INT_MAX) < time(),
                'Expired-attempt fixture did not retain the exact stale retry receipt.',
            );
            $lease = \Gallery\Services\admin_log_archive_acquire_lock();
            archive_scheduler_db_check(
                $lease !== false,
                'Expired-attempt fixture unexpectedly retained the archive OS lease.',
            );
            \Gallery\Services\admin_log_archive_release_lock($lease);
        }
        if (in_array($active['phase'] ?? '', ['writing', 'verifying', 'verified'], true)) {
            archive_scheduler_db_check(
                file_put_contents($fixtureRoot . '/tmp/archive-scheduler-active', 'active') !== false,
                'Could not announce the active archive scheduler opportunity.',
            );
            if (is_file($fixtureRoot . '/tmp/archive-export-participant')) {
                archive_scheduler_db_check(
                    file_put_contents($fixtureRoot . '/tmp/archive-scheduler-ready', 'ready') !== false,
                    'Could not announce the export/scheduler synchronization point.',
                );
                $waitStarted = microtime(true);
                while (!is_file($fixtureRoot . '/tmp/archive-export-snapshot-ready')
                    && microtime(true) - $waitStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
                ) {
                    usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
                }
                archive_scheduler_db_check(
                    is_file($fixtureRoot . '/tmp/archive-export-snapshot-ready'),
                    'Complete TXT export did not admit its snapshot beside active archive work.',
                );
                archive_scheduler_db_check(
                    file_put_contents($fixtureRoot . '/tmp/archive-scheduler-tick-started', 'started') !== false,
                    'Could not release the concurrent scheduler and export workers.',
                );
            }
        }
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
        $checkpointAfter = archive_scheduler_db_checkpoint_summary(
            \Gallery\Services\admin_log_archive_job_read_state($workspace),
        );
        $lastResult = (array) ($archiveState['last_result'] ?? []);
        $archiveContinuation = (array) ($lastResult['archive_continuation'] ?? []);
        $expiredAttemptRecovered = false;
        if (is_array($expiredAttemptExpected)) {
            $priorSegments = (array) ($expiredAttemptExpected['checkpoint']['segments'] ?? []);
            $resumedSegments = (array) ($checkpointAfter['segments'] ?? []);
            archive_scheduler_db_check(
                ($lastResult['archive_date'] ?? '') === $expiredAttemptExpected['date']
                    && ($lastResult['reason'] ?? '') !== 'previous_attempt_cooldown'
                    && ($tick['outcome'] ?? '') === 'continued'
                    && count($resumedSegments) >= count($priorSegments)
                    && array_slice($resumedSegments, 0, count($priorSegments)) === $priorSegments
                    && empty($archiveState['segment_attempt']),
                'Expired attempt reset the checkpoint or failed to resume its permitted stage.',
            );
            $expiredAttemptRecovered = true;
            unlink($expiredAttemptExpectedPath);
        }
        $publishedIndex = !empty($archiveContinuation['published'])
            ? \Gallery\Services\admin_log_archive_job_published_index(
                (string) ($archiveContinuation['archive_date'] ?? ''),
            )
            : [];
        echo json_encode([
            'tick' => $tick,
            'archive_state' => $archiveState,
            'active_checkpoint_before' => $checkpointBefore,
            'active_checkpoint_after' => $checkpointAfter,
            'expired_attempt_recovered' => $expiredAttemptRecovered,
            'published_index' => $publishedIndex,
            'active_workspace_exists' => is_dir(
                \Gallery\Services\admin_log_archive_job_workspace(),
            ),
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
    '--export-worker',
    '--initial-status',
    '--hold-archive-lock',
    '--backoff-logger',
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
$exportWorker = null;
$archiveLockWorker = null;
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
    'max_active_work_bytes' => 0,
    'max_publication_hash_cursor' => 0,
    'sql' => [],
    'cadence_short_calls' => 0,
    'cadence_daily_calls' => 0,
    'orphan_files_removed' => 0,
    'orphan_bytes_removed' => 0,
];
if ($capacityMode) {
    $metrics['max_archive_files'] = 0;
    $metrics['max_archive_bytes'] = 0;
}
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
    $fixture->startDatabase();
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
    $referenceTime = time();
    $referenceDayStart = date('Y-m-d 00:00:00', $referenceTime);
    $dateLarge = date('Y-m-d', (int) strtotime('-9 days', $referenceTime));
    $dateSmall = date('Y-m-d', (int) strtotime('-10 days', $referenceTime));
    mkdir($root . '/tmp', 0700, true);

    $stage = '200,000-row MariaDB seed';
    $initialStatus = archive_scheduler_db_run_worker(
        __FILE__,
        ['--initial-status'],
        $environment,
        $root,
    );
    $initialPolicyStatus = (array) ($initialStatus['policy']['status'] ?? []);
    archive_scheduler_db_check(
        (int) ($initialStatus['status']['retention_days'] ?? 0) === 7
            && ($initialPolicyStatus['expired_archives_removed'] ?? null) === null
            && ($initialPolicyStatus['expired_archive_bytes_removed'] ?? null) === null,
        'The seven-day retention fixture or unknown archive-expiry history was not preserved.',
    );
    $checks++;
    $stage = 'UTC midnight live-row cutoff regression';
    // Model a writer spanning UTC midnight independently of the runner clock.
    // The row from a previous day must stay outside the reference-day window.
    $probeEvent = 'archive_scheduler_midnight_probe';
    $insertProbe = $pdo->prepare(
        "INSERT INTO admin_logs (user_id, level, event_key, message, context_json, created_at)"
            . " VALUES (NULL, 'info', ?, 'Archive fixture clock probe', '{}', ?)",
    );
    foreach (['2026-01-07 23:59:59', '2026-01-08 23:59:59', '2026-01-09 00:00:00'] as $timestamp) {
        $insertProbe->execute([$probeEvent, $timestamp]);
    }
    $metrics['midnight_cutoff_counts'] = [
        'scenario_day' => archive_scheduler_db_fresh_row_count($pdo, $probeEvent, '2026-01-08 00:00:00'),
        'next_day' => archive_scheduler_db_fresh_row_count($pdo, $probeEvent, '2026-01-09 00:00:00'),
    ];
    archive_scheduler_db_check(
        $metrics['midnight_cutoff_counts'] === ['scenario_day' => 2, 'next_day' => 1],
        'The reference day must include both sides of midnight and exclude the preceding day.',
    );
    $checks++;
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
            ? '172,491-row capacity day was not seeded.'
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

    file_put_contents($cacheStatePath, json_encode([
        'next_run_at' => 0,
        'retention_days' => 7,
    ], JSON_THROW_ON_ERROR));
    $archiveLockWorker = proc_open(
        [PHP_BINARY, __FILE__, '--hold-archive-lock'],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $root . '/tmp/archive-lock-owner.log', 'a'],
            2 => ['file', $root . '/tmp/archive-lock-owner-error.log', 'a'],
        ],
        $archiveLockPipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_scheduler_db_check(
        is_resource($archiveLockWorker),
        'Could not start the disposable archive-lock owner.',
    );
    fclose($archiveLockPipes[0]);
    $lockStarted = microtime(true);
    while (!is_file($root . '/tmp/archive-lock-ready')
        && microtime(true) - $lockStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
    ) {
        usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
    }
    archive_scheduler_db_check(
        is_file($root . '/tmp/archive-lock-ready'),
        'Disposable archive-lock owner did not become ready.',
    );
    archive_scheduler_db_make_due($root);
    $busyTick = archive_scheduler_db_run_worker(
        __FILE__,
        ['--scheduler-owner'],
        $environment,
        $root,
    );
    $busyReceipt = (array) ($busyTick['scheduler_state']['receipt'] ?? []);
    archive_scheduler_db_check(
        ($busyTick['tick']['task'] ?? '') === 'logs'
            && ($busyTick['tick']['outcome'] ?? '') === 'busy'
            && ($busyReceipt['outcome'] ?? '') === 'busy',
        'A held archive lease did not persist a busy logs-owner receipt.',
    );
    $backoffStarted = date('Y-m-d H:i:s');
    $backoffLogger = archive_scheduler_db_run_worker(
        __FILE__,
        ['--backoff-logger'],
        $environment,
        $root,
    );
    $backoffFinished = date('Y-m-d H:i:s');
    archive_scheduler_db_check(
        !empty($backoffLogger['ok']),
        'Production logger failed while the archive scheduler was in lock backoff.',
    );
    $backoffLoggerRows = $pdo->query(
        "SELECT id, message, created_at FROM admin_logs "
            . "WHERE event_key = 'archive_scheduler_logger_backoff' ORDER BY id ASC",
    )->fetchAll(PDO::FETCH_ASSOC);
    $backoffCreatedAt = (string) ($backoffLoggerRows[0]['created_at'] ?? '');
    archive_scheduler_db_check(
        count($backoffLoggerRows) === 1
            && (int) ($backoffLoggerRows[0]['id'] ?? 0) > 0
            && ($backoffLoggerRows[0]['message'] ?? '')
                === 'Production logger wrote during scheduler lock backoff'
            && $backoffCreatedAt >= $backoffStarted && $backoffCreatedAt <= $backoffFinished,
        'The backoff logger receipt did not correspond to one exact fresh live row.',
    );
    archive_scheduler_db_check(
        file_put_contents($root . '/tmp/archive-lock-release', 'release') !== false,
        'Could not release the disposable archive lock.',
    );
    $lockStatus = proc_get_status($archiveLockWorker);
    while ($lockStatus['running']) {
        usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
        $lockStatus = proc_get_status($archiveLockWorker);
    }
    $lockObservedExit = (int) ($lockStatus['exitcode'] ?? -1);
    $lockExitCode = proc_close($archiveLockWorker);
    $archiveLockWorker = null;
    archive_scheduler_db_check(
        $lockObservedExit === 0 || $lockExitCode === 0,
        'Disposable archive-lock owner failed to release its lease.',
    );
    $checks += 3;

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
    while (!is_file($root . '/tmp/archive-writer-ready')
        && microtime(true) - $writerStarted < ARCHIVE_SCHEDULER_WRITER_READY_TIMEOUT_SECONDS
    ) {
        usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
    }
    archive_scheduler_db_check(is_file($root . '/tmp/archive-writer-ready'), 'Concurrent writer did not start.');
    $exportWorker = proc_open(
        [PHP_BINARY, __FILE__, '--export-worker'],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $root . '/tmp/archive-export-worker.log', 'a'],
            2 => ['file', $root . '/tmp/archive-export-worker-error.log', 'a'],
        ],
        $exportPipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_scheduler_db_check(
        is_resource($exportWorker),
        'Could not start the concurrent complete TXT export worker.',
    );
    fclose($exportPipes[0]);
    archive_scheduler_db_check(
        file_put_contents($root . '/tmp/archive-export-participant', 'participating') !== false,
        'Could not enable the isolated export/scheduler coordination.',
    );

    $stage = 'bounded real scheduler owner slices';
    file_put_contents($cacheStatePath, json_encode([
        'next_run_at' => 0,
        'retention_days' => 7,
    ], JSON_THROW_ON_ERROR));
    $caughtUp = false;
    $cleanupProgressSnapshots = [];
    $verifiedCleanupContinuation = false;
    $publishedDuringIncompleteCleanup = false;
    $orphanSentinelsInstalled = false;
    $expiredAttemptSeeded = false;
    $expiredAttemptRecovered = false;
    $priorArchiveAttemptAt = '';
    $priorArchiveProgressAt = '';
    $lastArchiveProgress = [];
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
        $expiredAttemptRecovered = $expiredAttemptRecovered
            || !empty($worker['expired_attempt_recovered']);
        $lastResult = (array) ($archiveState['last_result'] ?? []);
        $archiveProgress = (array) ($archiveState['archive'] ?? []);
        $continuationResult = (array) ($lastResult['archive_continuation'] ?? []);
        $metrics['max_publication_hash_cursor'] = max(
            (int) $metrics['max_publication_hash_cursor'],
            (int) ($lastResult['publication_hash_cursor'] ?? 0),
            (int) ($continuationResult['publication_hash_cursor'] ?? 0),
            (int) ($archiveProgress['progress']['publication_hash_cursor'] ?? 0),
        );
        if (($lastResult['reason'] ?? '') !== 'orphan_cleanup_progress'
            && (string) ($archiveProgress['last_attempt_at'] ?? '') !== ''
        ) {
            $priorArchiveAttemptAt = (string) $archiveProgress['last_attempt_at'];
            $priorArchiveProgressAt = (string) ($archiveProgress['last_progress_at'] ?? '');
            $lastArchiveProgress = (array) ($archiveProgress['last_progress'] ?? []);
        }
        if (!$capacityMode && !$orphanSentinelsInstalled
            && ($lastResult['worker_state'] ?? '') === 'verified'
            && ($lastResult['archive_date'] ?? '') === $dateLarge
        ) {
            $existingArchive = archive_scheduler_db_run_worker(
                __FILE__,
                ['--verify-archives', json_encode([$dateSmall], JSON_THROW_ON_ERROR)],
                $environment,
                $root,
            );
            $existingDate = (array) ($existingArchive[$dateSmall] ?? []);
            archive_scheduler_db_check(
                (int) ($existingDate['row_count'] ?? -1)
                    === count($expectedByDate[$dateSmall])
                    && (int) ($existingDate['index_row_count'] ?? -1)
                        === count($expectedByDate[$dateSmall])
                    && (string) file_get_contents(
                        $root . '/tmp/exported-' . $dateSmall . '.ids',
                    ) === implode("\n", $expectedByDate[$dateSmall]) . "\n",
                'The previous automatic archive was not a valid exact-ID publication.',
            );
            for ($sentinelIndex = 0;
                $sentinelIndex < ARCHIVE_SCHEDULER_ORPHAN_SENTINEL_COUNT;
                $sentinelIndex++
            ) {
                $sentinel = sprintf(
                    '%s/.fixture-unknown-%04d.bin',
                    $newOrphanDirectory,
                    $sentinelIndex,
                );
                archive_scheduler_db_check(
                    file_put_contents($sentinel, '') !== false,
                    'Could not create an unknown inventory sentinel.',
                );
            }
            archive_scheduler_db_restart_orphan_scan($root);
            $orphanSentinelsInstalled = true;
        }
        $orphanState = (array) ($archiveState['orphan_cleanup'] ?? []);
        if (($lastResult['reason'] ?? '') === 'orphan_cleanup_progress') {
            archive_scheduler_db_check(
                !empty($lastResult['has_more'])
                    && (int) ($orphanState['next_scan_at'] ?? 0) === 0,
                'Incomplete orphan cleanup lost its immediate continuation.',
            );
            if (is_array($orphanState['cursor'] ?? null)) {
                $cleanupProgressSnapshots[json_encode(
                    $orphanState['last_progress'] ?? [],
                    JSON_THROW_ON_ERROR,
                )] = true;
                archive_scheduler_db_check(
                    (string) ($orphanState['last_attempt_at'] ?? '') !== ''
                        && (string) ($orphanState['last_progress_at'] ?? '') !== '',
                    'Incomplete cleanup did not persist separate attempt/progress times.',
                );
            }
            $continuation = (array) ($lastResult['archive_continuation'] ?? []);
            if (($worker['active_checkpoint_before']['phase'] ?? '') === 'verified') {
                $verifiedCleanupContinuation = true;
                archive_scheduler_db_check(
                    is_array($orphanState['inventory'] ?? null)
                        && empty($orphanState['inventory']['complete']),
                    'Verified workspace continued after orphan cleanup had completed.',
                );
            }
            if ($continuation === [] && $priorArchiveAttemptAt !== '') {
                archive_scheduler_db_check(
                    (string) ($archiveProgress['last_progress_at'] ?? '')
                            === $priorArchiveProgressAt
                        && ($worker['active_checkpoint_before'] ?? null)
                            === ($worker['active_checkpoint_after'] ?? null),
                    'Cleanup-only work changed archive progress or allocated a segment.',
                );
            }
            if ($continuation !== []) {
                $currentProgress = (array) ($archiveProgress['last_progress'] ?? []);
                archive_scheduler_db_check(
                    (string) ($archiveProgress['last_attempt_at'] ?? '') !== ''
                        && (string) ($archiveProgress['last_progress_at'] ?? '') !== ''
                        && $currentProgress !== $lastArchiveProgress,
                    'Archive phase or verification cursor progress was not persisted independently.',
                );
                $lastArchiveProgress = $currentProgress;
                $priorArchiveAttemptAt = (string) $archiveProgress['last_attempt_at'];
                $priorArchiveProgressAt = (string) $archiveProgress['last_progress_at'];
                if (in_array(
                    $continuation['worker_state'] ?? '',
                    ['verifying', 'verified'],
                    true,
                )) {
                    archive_scheduler_db_check(
                        ($worker['active_checkpoint_before']['segments'] ?? null)
                            === ($worker['active_checkpoint_after']['segments'] ?? null),
                        'Verified continuation allocated or changed an archive segment.',
                    );
                }
            }
            if (($continuation['worker_state'] ?? '') === 'verified'
                && empty($continuation['published'])) {
                $verifiedCleanupContinuation = true;
                archive_scheduler_db_check(
                    is_array($orphanState['inventory'] ?? null)
                        && empty($orphanState['inventory']['complete']),
                    'Verified workspace continued after orphan cleanup had completed.',
                );
            }
            if (!empty($continuation['published'])) {
                $expectedPublishedRows = count(
                    $expectedByDate[(string) ($continuation['archive_date'] ?? '')] ?? [],
                );
                $index = (array) ($worker['published_index']['index'] ?? []);
                $segments = (array) ($index['segments'] ?? []);
                $checkpointSegments = (array) (
                    $worker['active_checkpoint_before']['segments'] ?? []
                );
                $publishedIdentities = array_map(
                    static fn(array $segment): array => [
                        'file' => (string) ($segment['file'] ?? ''),
                        'sha256' => (string) ($segment['sha256'] ?? ''),
                        'row_count' => max(0, (int) ($segment['row_count'] ?? 0)),
                        'first_log_id' => max(0, (int) ($segment['first_log_id'] ?? 0)),
                        'last_log_id' => max(0, (int) ($segment['last_log_id'] ?? 0)),
                    ],
                    $segments,
                );
                archive_scheduler_db_check(
                    $verifiedCleanupContinuation
                        && ($continuation['worker_state'] ?? '') === 'published'
                        && !empty($index)
                        && (int) ($index['row_count'] ?? -1) === $expectedPublishedRows
                        && count($segments) === (int) ceil(
                            $expectedPublishedRows / ARCHIVE_SCHEDULER_SEGMENT_ROW_LIMIT,
                        )
                        && $publishedIdentities === $checkpointSegments
                        && empty($orphanState['inventory']['complete'])
                        && empty($worker['active_workspace_exists']),
                    'Verified archive did not publish safely during an incomplete orphan scan.',
                );
                archive_scheduler_db_check(
                    (string) ($archiveProgress['last_published_at'] ?? '') !== ''
                        && (string) ($archiveProgress['last_published_date'] ?? '')
                            === (string) ($continuation['archive_date'] ?? ''),
                    'Confirmed publication time was not persisted separately.',
                );
                $date = (string) ($continuation['archive_date'] ?? '');
                archive_scheduler_db_check(
                    isset($expectedByDate[$date]),
                    'Verified publication reported an unknown archive date.',
                );
                $start = $date . ' 00:00:00';
                $end = (new DateTimeImmutable($date))
                    ->modify('+1 day')
                    ->format('Y-m-d') . ' 00:00:00';
                $idsQuery->execute([
                    'auth.schema_inspection_unavailable',
                    $start,
                    $end,
                ]);
                archive_scheduler_db_check(
                    array_map('intval', $idsQuery->fetchAll(PDO::FETCH_COLUMN))
                        === $expectedByDate[$date],
                    'Verified publication deleted or changed live rows before cleanup completed.',
                );
                $publishedDuringIncompleteCleanup = true;
            }
        }
        $metrics['last_owner_progress'] = array_intersect_key(
            $lastResult,
            array_flip([
                'reason', 'archive_date', 'worker_state', 'confirmed_rows',
                'verified_rows', 'reconciled_rows', 'confirmed_deleted_rows',
                'total_rows', 'active_work_bytes', 'cleanup_complete', 'has_more',
                'publication_hash_cursor',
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
        if ($capacityMode) {
            $tree = archive_scheduler_db_tree_size($archiveRoot);
            $metrics['max_archive_files'] = max($metrics['max_archive_files'], $tree['files']);
            $metrics['max_archive_bytes'] = max($metrics['max_archive_bytes'], $tree['bytes']);
        }
        $receipt = (array) ($worker['scheduler_state']['receipt'] ?? []);
        archive_scheduler_db_check(($receipt['outcome'] ?? '') !== 'failed', 'Scheduler persisted a failed logs owner receipt.');
        $checkpointAfter = (array) ($worker['active_checkpoint_after'] ?? []);
        $attemptDate = (string) ($lastResult['archive_date'] ?? '');
        if (!$capacityMode && !$expiredAttemptSeeded
            && $attemptDate === $dateLarge
            && ($checkpointAfter['phase'] ?? '') === 'writing'
            && !empty($checkpointAfter['segments'])
        ) {
            $attemptIds = $expectedByDate[$dateLarge];
            archive_scheduler_db_check($attemptIds !== [], 'Stale-attempt fixture has no exact snapshot IDs.');
            archive_scheduler_db_seed_expired_attempt(
                $root,
                $dateLarge,
                max($attemptIds),
                $checkpointAfter,
            );
            $expiredAttemptSeeded = true;
        }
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
    archive_scheduler_db_check(
        $capacityMode || ($expiredAttemptSeeded && $expiredAttemptRecovered),
        'Short scheduler run did not recover an expired attempt from its exact checkpoint.',
    );
    $expectedLargeSegments = (int) ceil(
        $configuration['large_day_rows'] / ARCHIVE_SCHEDULER_SEGMENT_ROW_LIMIT,
    );
    archive_scheduler_db_check(
        (int) $metrics['max_publication_hash_cursor'] >= $expectedLargeSegments,
        'Publication did not hash every staged segment before completing the dominant day.',
    );
    if (!$capacityMode) {
        archive_scheduler_db_check(
            $verifiedCleanupContinuation
                && $publishedDuringIncompleteCleanup
                && count($cleanupProgressSnapshots) >= 2,
            'Routine FULL did not prove verified publication and continuing orphan progress together.',
        );
        $metrics['verified_cleanup_continuation'] = true;
        $metrics['published_during_incomplete_cleanup'] = true;
        $metrics['incomplete_cleanup_progress_slices'] = count($cleanupProgressSnapshots);
    }
    if (is_resource($exportWorker)) {
        $exportStarted = microtime(true);
        $exportStatus = proc_get_status($exportWorker);
        while ($exportStatus['running']) {
            archive_scheduler_db_check(
                microtime(true) - $exportStarted < ARCHIVE_SCHEDULER_OVERALL_DEADLINE_SECONDS,
                'Concurrent complete TXT export exceeded the archive fixture deadline.',
            );
            usleep(ARCHIVE_SCHEDULER_PROCESS_POLL_MICROSECONDS);
            $exportStatus = proc_get_status($exportWorker);
        }
        $exportObservedExit = (int) ($exportStatus['exitcode'] ?? -1);
        $exportExitCode = proc_close($exportWorker);
        $exportWorker = null;
        archive_scheduler_db_check(
            $exportObservedExit === 0 || $exportExitCode === 0,
            'Concurrent complete TXT export worker failed.',
        );
        $exportResult = json_decode(
            (string) file_get_contents($root . '/tmp/archive-export-result.json'),
            true,
        );
        $loggerIds = $pdo->query(
            "SELECT id FROM admin_logs WHERE event_key = 'archive_scheduler_fresh_logger' ORDER BY id ASC",
        )->fetchAll(PDO::FETCH_COLUMN);
        archive_scheduler_db_check(
            is_array($exportResult)
                && array_map('intval', (array) ($exportResult['ids'] ?? []))
                    === array_map('intval', $loggerIds)
                && (int) ($exportResult['expected_rows'] ?? -1) === count($loggerIds)
                && (int) ($exportResult['written_rows'] ?? -1) === count($loggerIds)
                && in_array(
                    $exportResult['archive_phase'] ?? '',
                    ['writing', 'verifying', 'verified'],
                    true,
                ),
            'Concurrent complete TXT export did not include every exact fresh logger identity.',
        );
        $metrics['concurrent_export_rows'] = count($loggerIds);
    }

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
    $freshLoggerCount = archive_scheduler_db_fresh_row_count(
        $pdo, 'archive_scheduler_fresh_logger', $referenceDayStart,
    );
    $writerCount = is_file($root . '/tmp/archive-writer-count')
        ? (int) file_get_contents($root . '/tmp/archive-writer-count') : -1;
    // Bind values through a prepared query so the test uses the same fixed cutoff as maintenance.
    $eligible = $pdo->prepare('SELECT COUNT(*) FROM admin_logs WHERE event_key = ? AND created_at < ?');
    $eligible->execute([
        'auth.schema_inspection_unavailable',
        date('Y-m-d 00:00:00', (int) strtotime('-7 days', $referenceTime)),
    ]);
    $eligibleRemaining = (int) $eligible->fetchColumn();
    archive_scheduler_db_check($eligibleRemaining === 0, 'Eligible seeded log rows remain after archive cleanup.');
    archive_scheduler_db_check($freshCount > 0, 'Concurrent writer did not create ineligible rows.');
    archive_scheduler_db_check($freshCount === $writerCount, 'A concurrently committed fresh row was not retained.');
    $freshRows = archive_scheduler_db_fresh_row_count(
        $pdo, 'archive_scheduler_fresh', $referenceDayStart,
    );
    archive_scheduler_db_check($freshRows === $freshCount, 'A concurrent current-day log was removed by historical cleanup.');
    archive_scheduler_db_check(
        $freshLoggerCount > 0,
        'The production logger did not persist a fresh event during the actual scheduler opportunity.',
    );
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
    $metrics['capacity_dominant_day_rows'] = count($expectedByDate[$dateLarge]);
    $metrics['capacity_second_day_rows'] = count($expectedByDate[$dateSmall]);
    $metrics['fresh_rows_retained'] = $freshCount;
    $metrics['fresh_logger_rows_retained'] = $freshLoggerCount;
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
            if (is_resource($archiveLockWorker)) {
                file_put_contents(
                    $fixture->directory . '/tmp/archive-lock-release',
                    'release',
                );
                proc_terminate($archiveLockWorker, 9);
                proc_close($archiveLockWorker);
            }
            if (is_resource($exportWorker)) {
                proc_terminate($exportWorker, 9);
                proc_close($exportWorker);
            }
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
