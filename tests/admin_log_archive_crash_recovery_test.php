<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_crash_recovery_test.php
 * Module Type: Disposable Database Integration Test
 * Purpose: Verify segmented archive publication and recovery after process loss.
 * Responsibilities:
 *   - Resume from a durable fully verified checkpoint in a fresh process
 *   - Kill an owned writer after publication and before row cleanup.
 *   - Kill an owned scheduler after exact deletion and before its receipt.
 *   - Verify receipt replay, exact row cleanup and idempotent retry.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use GalleryWorkflow\Fixture;
use function GalleryWorkflow\fixtureDatabase;
use function GalleryWorkflow\validateFixture;

require_once __DIR__ . '/support/gallery_workflow_safety.php';

/** Fixed eligible day size for each owned recovery phase. Type: int. Units: rows. Scope: disposable crash fixture. Consumers: segment publication, exact-delete observation and recovery assertions. Rationale: two segments exercise an interrupted receipt without a long archive run. */
const ARCHIVE_CRASH_DAY_ROWS = 1000;
/** Bound one child job operation. Type: int. Units: seconds. Scope: owned worker or scheduler process. Consumers: child runner and recovery-loop watchdog. Rationale: small fixtures should complete quickly while avoiding an unbounded child. */
const ARCHIVE_CRASH_CHILD_TIMEOUT_SECONDS = 20;
/** Bound readiness for the publication barrier. Type: int. Units: seconds. Scope: direct segmented writer child. Consumers: publication marker wait. Rationale: two 500-row segments complete promptly in the dedicated MariaDB fixture. */
const ARCHIVE_CRASH_PUBLICATION_TIMEOUT_SECONDS = 30;
/** Bound observation of committed deletion before receipt persistence. Type: int. Units: seconds. Scope: exact-delete interruption probe. Consumers: locked receipt file polling loop. Rationale: each exact delete is a bounded two-segment operation. */
const ARCHIVE_CRASH_DELETE_OBSERVATION_TIMEOUT_SECONDS = 15;
/** Bound calls after SIGKILL. Type: int. Units: owner opportunities. Scope: fixture recovery lifecycle. Consumers: receipt and remaining-row reconciliation loop. Rationale: two dates each contain two segments, with extra calls for publication and completion. */
const ARCHIVE_CRASH_MAX_RECOVERY_CALLS = 12;
/** Bound the complete fixture lifecycle. Type: int. Units: seconds. Scope: database setup, physical interruption and recovery. Consumers: total-runtime check. Rationale: the small two-day case should finish under two minutes including fixture migration. */
const ARCHIVE_CRASH_TOTAL_TIMEOUT_SECONDS = 110;
/** Pace child and database observation without busy waiting. Type: int. Units: microseconds. Scope: crash-recovery fixture loops. Consumers: marker and row-count polls. Rationale: 20 ms observation granularity is sufficient for these bounded local processes. */
const ARCHIVE_CRASH_POLL_MICROSECONDS = 20000;
/** Segment size used by the production worker. Type: int. Units: eligible rows per segment. Scope: small recovery archive fixture. Consumers: exact expected count and receipt assertions. Rationale: two bounded segments expose the point between committed deletion and durable receipt. */
const ARCHIVE_CRASH_SEGMENT_ROWS = 500;
/** Historical age of the first test date. Type: int. Units: days before fixture today. Scope: post-publication interruption phase. Consumers: archive date selection. Rationale: fixture date is old enough for normal maintenance eligibility. */
const ARCHIVE_CRASH_FIRST_DAY_AGE_DAYS = 75;
/** Historical age of the second test date. Type: int. Units: days before fixture today. Scope: receipt interruption phase. Consumers: archive date selection. Rationale: keep the second eligible day distinct and older than the first. */
const ARCHIVE_CRASH_SECOND_DAY_AGE_DAYS = 76;
/** Default fixture retention policy. Type: int. Units: days. Scope: disposable archive state. Consumers: maintenance due checkpoint. Rationale: match the owned installation's bounded default while test dates remain eligible. */
const ARCHIVE_CRASH_RETENTION_DAYS = 30;
/** Segment count per seeded day. Type: int. Units: ZIP segments. Scope: two-segment recovery fixture. Consumers: published index and cleanup receipt checks. Rationale: two 500-row parts are needed to interrupt exactly after one committed segment. */
const ARCHIVE_CRASH_EXPECTED_SEGMENTS = 2;
/** One-based segment identity deleted before receipt interruption. Type: int. Units: segment number. Scope: cleanup receipt recovery. Consumers: receipt membership assertions. Rationale: the first segment is the only one deleted before the process is killed. */
const ARCHIVE_CRASH_FIRST_SEGMENT_NUMBER = 1;

/** Safe fixture assertion that never carries database or process diagnostics. */
final class ArchiveCrashFixtureAssertion extends RuntimeException
{
}

/** Fail with test-authored bounded context only.
 * @param bool $condition Expected invariant.
 * @param string $message Safe assertion message.
 * @return void Returns normally when the invariant is satisfied.
 */
function archive_crash_check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new ArchiveCrashFixtureAssertion($message);
    }
}

/** Load the isolated application's minimal archive and scheduler dependencies.
 * @param string $root Validated application copy owned by the workflow fixture.
 * @return void Loads the isolated application modules into this process.
 */
function archive_crash_boot(string $root): void
{
    $GLOBALS['_SESSION'] = [];
    chdir($root);
    require $root . '/app/bootstrap_full.php';
    require_once $root . '/app/services/logs.php';
    require_once $root . '/app/services/admin_log_archives.php';
    require_once $root . '/app/models/admin_log_archive_jobs.php';
    require_once $root . '/app/services/admin_log_archive_jobs.php';
    require_once $root . '/app/services/admin_log_archive_scheduler.php';
}

/** Publish all bounded segments for a supplied historical day.
 * @param string $date Canonical old fixture date.
 * @param int $expectedRows Expected rows in the published day.
 * @return void Returns only when the day index is published.
 */
function archive_crash_publish(
    string $date,
    int $expectedRows = ARCHIVE_CRASH_DAY_ROWS,
): void
{
    $snapshot = Gallery\Services\admin_log_archive_day_snapshot($date);
    archive_crash_check(
        (int) ($snapshot['row_count'] ?? 0) === $expectedRows,
        'Archive crash fixture snapshot did not match its seeded day.',
    );
    $admission = Gallery\Services\admin_log_archive_job_begin_or_resume($snapshot);
    archive_crash_check(!empty($admission['ok']), 'Archive crash fixture admission failed.');
    $deadline = microtime(true) + ARCHIVE_CRASH_CHILD_TIMEOUT_SECONDS;
    while (microtime(true) < $deadline) {
        $result = Gallery\Services\admin_log_archive_job_run_slice($snapshot);
        if (($result['worker_state'] ?? '') === 'published') {
            return;
        }
        archive_crash_check(!empty($result['ok']), 'Archive crash fixture slice failed.');
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
    }
    throw new ArchiveCrashFixtureAssertion('Archive crash fixture publication timed out.');
}

/** Stop after durable full verification but before publication.
 * @param string $date Canonical old fixture date.
 * @return never Emits the verified checkpoint and exits the owned child.
 */
function archive_crash_verify_to_publication_boundary(string $date): never
{
    $snapshot = Gallery\Services\admin_log_archive_day_snapshot($date);
    archive_crash_check(
        (int) ($snapshot['row_count'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS,
        'Publication boundary snapshot did not match its seeded day.',
    );
    $admission = Gallery\Services\admin_log_archive_job_begin_or_resume(
        $snapshot,
    );
    archive_crash_check(
        !empty($admission['ok']),
        'Publication boundary job admission failed.',
    );
    $workspace = Gallery\Services\admin_log_archive_job_workspace();
    $checkpointPath = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
    $checkpointBefore = hash_file('sha256', $checkpointPath);
    $zipNamesBefore = array_map(
        'basename',
        glob($workspace . DIRECTORY_SEPARATOR . 'segment-*.zip') ?: [],
    );
    sort($zipNamesBefore);
    $restrictedWrite = Gallery\Services\admin_log_archive_job_run_slice([
        'continuation_mode' => 'verify_publish_only',
    ]);
    $zipNamesAfter = array_map(
        'basename',
        glob($workspace . DIRECTORY_SEPARATOR . 'segment-*.zip') ?: [],
    );
    sort($zipNamesAfter);
    archive_crash_check(
        empty($restrictedWrite['ok'])
            && ($restrictedWrite['safe_reason'] ?? '') === 'continuation_phase_not_allowed'
            && is_string($checkpointBefore)
            && hash_equals(
                $checkpointBefore,
                (string) hash_file('sha256', $checkpointPath),
            )
            && $zipNamesAfter === $zipNamesBefore,
        'Restricted continuation must not admit or advance a writing-phase job.',
    );
    $deadline = microtime(true) + ARCHIVE_CRASH_CHILD_TIMEOUT_SECONDS;
    $repairRefusalChecked = false;
    while (microtime(true) < $deadline) {
        $result = Gallery\Services\admin_log_archive_job_run_slice([
            'snapshot' => $snapshot,
        ]);
        archive_crash_check(
            !empty($result['ok']),
            'Publication boundary worker slice failed.',
        );
        $checkpoint = Gallery\Services\admin_log_archive_job_read_state(
            $workspace,
        );
        if (!$repairRefusalChecked
            && ($checkpoint['phase'] ?? '') === 'verifying'
            && isset($checkpoint['segments'][$checkpoint['verify_cursor'] ?? 0])
        ) {
            $cursor = (int) $checkpoint['verify_cursor'];
            $segment = (array) $checkpoint['segments'][$cursor];
            $segmentPath = $workspace . DIRECTORY_SEPARATOR
                . (string) $segment['file'];
            $originalZip = file_get_contents($segmentPath);
            archive_crash_check(
                is_string($originalZip) && $originalZip !== '',
                'Could not retain the owned unverified ZIP for the repair refusal control.',
            );
            $corruptZip = $originalZip;
            $corruptZip[0] = chr(ord($corruptZip[0]) ^ 1);
            archive_crash_check(
                file_put_contents($segmentPath, $corruptZip, LOCK_EX)
                    === strlen($originalZip),
                'Could not corrupt the owned unverified ZIP for the repair refusal control.',
            );
            $checkpointHash = hash_file(
                'sha256',
                $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json',
            );
            $zipNames = array_map(
                'basename',
                glob($workspace . DIRECTORY_SEPARATOR . 'segment-*.zip') ?: [],
            );
            sort($zipNames);
            $refusedRepair = Gallery\Services\admin_log_archive_job_run_slice([
                'continuation_mode' => 'verify_publish_only',
            ]);
            $zipNamesAfterRefusal = array_map(
                'basename',
                glob($workspace . DIRECTORY_SEPARATOR . 'segment-*.zip') ?: [],
            );
            sort($zipNamesAfterRefusal);
            $checkpointAfterRefusal = hash_file(
                'sha256',
                $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json',
            );
            $repairWasRefused = empty($refusedRepair['ok'])
                && ($refusedRepair['safe_reason'] ?? '')
                    === 'verification_repair_deferred';
            $checkpointWasPreserved = is_string($checkpointHash)
                && hash_equals($checkpointHash, (string) $checkpointAfterRefusal);
            $segmentsWerePreserved = $zipNamesAfterRefusal === $zipNames;
            archive_crash_check(
                $repairWasRefused
                    && $checkpointWasPreserved
                    && $segmentsWerePreserved,
                'Restricted verification changed state: '
                    . json_encode([
                        'result' => $refusedRepair,
                        'checkpoint_preserved' => $checkpointWasPreserved,
                        'segments_preserved' => $segmentsWerePreserved,
                    ], JSON_UNESCAPED_SLASHES),
            );
            archive_crash_check(
                file_put_contents($segmentPath, $originalZip, LOCK_EX)
                    === strlen($originalZip)
                    && hash_equals(
                        (string) ($segment['sha256'] ?? ''),
                        (string) hash_file('sha256', $segmentPath),
                    ),
                'Could not restore the owned segment after the repair refusal control.',
            );
            $repairRefusalChecked = true;
        }
        if (($result['worker_state'] ?? '') === 'verified') {
            archive_crash_check(
                $repairRefusalChecked,
                'Restricted corruption refusal was not exercised before verification completed.',
            );
            archive_crash_worker_exit([
                'worker_state' => 'verified',
                'published' => !empty($result['published']),
                'confirmed_rows' => (int) ($result['confirmed_rows'] ?? 0),
                'verified_rows' => (int) ($result['verified_rows'] ?? 0),
            ]);
        }
        archive_crash_check(
            empty($result['published']),
            'Worker published before returning the durable verified boundary.',
        );
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
    }
    throw new ArchiveCrashFixtureAssertion(
        'Archive worker did not reach the durable verified boundary.',
    );
}

/** Publish only an already verified durable workspace in a fresh process.
 * @return never Emits publication evidence and exits the owned child.
 */
function archive_crash_publish_verified_workspace(): never
{
    $result = Gallery\Services\admin_log_archive_job_run_slice([
        'continuation_mode' => 'verify_publish_only',
    ]);
    archive_crash_check(
        !empty($result['ok'])
            && !empty($result['published'])
            && ($result['worker_state'] ?? '') === 'published',
        'Fresh worker did not publish the verified archive checkpoint.',
    );
    archive_crash_worker_exit([
        'worker_state' => (string) $result['worker_state'],
        'published' => !empty($result['published']),
        'verified_rows' => (int) ($result['verified_rows'] ?? 0),
        'archive_date' => (string) ($result['archive']['index']['date'] ?? ''),
        'row_count' => (int) ($result['archive']['index']['row_count'] ?? 0),
    ]);
}

/** Emit one small JSON record and terminate a fixture child successfully.
 * @param array<string,mixed> $record Scalar-safe evidence to return to the parent.
 * @return never Writes one line to stdout then exits the isolated process.
 */
function archive_crash_worker_exit(array $record): never
{
    echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

/** Execute an explicit child mode after revalidating its fixture identity.
 * @param list<string> $arguments CLI arguments supplied to this test file.
 * @return never Child mode exits after writing bounded JSON evidence.
 */
function archive_crash_run_worker(array $arguments): never
{
    $root = (string) getenv('GALLERY_WORKFLOW_FIXTURE');
    $token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
    validateFixture($root, $token);
    archive_crash_boot($root);
    $mode = (string) ($arguments[1] ?? '');
    if ($mode === '--publish-and-hold') {
        $date = (string) ($arguments[2] ?? '');
        $published = Gallery\Services\admin_log_archive_job_published_index($date);
        if (empty($published['ok'])) {
            archive_crash_publish($date);
        }
        archive_crash_check(
            file_put_contents($root . '/tmp/archive-published.marker', 'published') !== false,
            'Could not publish the owned archive barrier marker.',
        );
        while (true) {
            usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
        }
    }
    if ($mode === '--verify-to-publication-boundary') {
        archive_crash_verify_to_publication_boundary(
            (string) ($arguments[2] ?? ''),
        );
    }
    if ($mode === '--publish-verified-workspace') {
        archive_crash_publish_verified_workspace();
    }
    if ($mode === '--scheduler-owner') {
        $outcome = Gallery\Services\request_scheduler_execute_owner('logs', true);
        $state = Gallery\Services\admin_log_archive_state();
        archive_crash_worker_exit([
            'outcome' => $outcome,
            'last_result' => $state['last_result'] ?? [],
            'segment_cleanup' => $state['segment_cleanup'] ?? [],
        ]);
    }
    throw new ArchiveCrashFixtureAssertion('Unknown archive crash worker mode.');
}

/** Run one finite child and return its documented JSON evidence.
 * @param list<string> $arguments Worker mode and its bounded arguments.
 * @param array<string,string> $environment Explicit identity and disposable DB settings.
 * @param string $root Validated fixture working directory.
 * @param int $timeout Worker wall-time bound in seconds.
 * @return array<string,mixed> Decoded one-line child result.
 */
function archive_crash_run_child(
    array $arguments,
    array $environment,
    string $root,
    int $timeout = ARCHIVE_CRASH_CHILD_TIMEOUT_SECONDS,
): array {
    $process = proc_open(
        [PHP_BINARY, __FILE__, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_crash_check(is_resource($process), 'Could not start an owned archive child.');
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
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            throw new ArchiveCrashFixtureAssertion('Owned archive child exceeded its timeout.');
        }
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
        $status = proc_get_status($process);
    }
    $stdout .= (string) stream_get_contents($pipes[1]);
    // Drain stderr continuously and retain only a small sanitized tail on failure.
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if (($status['exitcode'] ?? $exitCode) !== 0) {
        $stderr = preg_replace(
            '/(password|passwd|pwd)\s*[=:]\s*[^\s,;]+/i',
            '$1=[redacted]',
            trim($stderr),
        ) ?? '';
        throw new ArchiveCrashFixtureAssertion(
            'Owned archive child returned a nonzero exit status: '
                . substr($stderr, -1200),
        );
    }
    $decoded = json_decode(trim($stdout), true);
    archive_crash_check(is_array($decoded), 'Owned archive child emitted invalid evidence.');
    return $decoded;
}

/** Send external SIGKILL to a still-running owned child and reap it.
 * @param resource $process Process handle returned by proc_open().
 * @return void Terminates and closes the isolated child process.
 */
function archive_crash_kill_child(mixed $process): void
{
    archive_crash_check(is_resource($process), 'Owned crash child is unavailable.');
    $status = proc_get_status($process);
    archive_crash_check(!empty($status['running']), 'Owned crash child exited before SIGKILL.');
    archive_crash_check(
        proc_terminate($process, 9),
        'Could not send SIGKILL to the owned archive child.',
    );
    $deadline = microtime(true) + ARCHIVE_CRASH_CHILD_TIMEOUT_SECONDS;
    do {
        $status = proc_get_status($process);
        if (empty($status['running'])) {
            break;
        }
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
    } while (microtime(true) < $deadline);
    archive_crash_check(empty($status['running']), 'SIGKILL child did not terminate.');
    proc_close($process);
}

/** Set only the disposable archive next-run checkpoint due, retaining continuation state.
 * @param string $root Validated owned fixture application root.
 * @return void Atomically writes due state while preserving other state fields.
 */
function archive_crash_make_due(string $root): void
{
    $path = $root . '/cache/admin-log-archive-maintenance-state.json';
    $state = is_file($path)
        ? json_decode((string) file_get_contents($path), true)
        : [];
    archive_crash_check(is_array($state), 'Owned archive state could not be decoded.');
    $state['next_run_at'] = 0;
    $state['retention_days'] = $state['retention_days'] ?? ARCHIVE_CRASH_RETENTION_DAYS;
    $temporary = $path . '.crash-test-tmp';
    archive_crash_check(
        file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR)) !== false
            && rename($temporary, $path),
        'Could not advance the owned archive due checkpoint.',
    );
}

/** Count eligible rows for one fixture date.
 * @param PDO $pdo Connection owned by this disposable test.
 * @param string $date Canonical fixture date.
 * @param string $eventKey Fixture event key selected for the date.
 * @return int Number of matching fixture rows.
 */
function archive_crash_day_count(
    PDO $pdo,
    string $date,
    string $eventKey = 'archive_crash_recovery',
): int
{
    $query = $pdo->prepare(
        'SELECT COUNT(*) FROM admin_logs WHERE event_key = ? AND created_at >= ? AND created_at < ?',
    );
    $start = $date . ' 00:00:00';
    $end = (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    $query->execute([$eventKey, $start, $end]);
    return (int) $query->fetchColumn();
}

/** Return the exact fixture log identities for one historical day.
 * @param PDO $pdo Database connection owned by this disposable test.
 * @param string $date Canonical fixture date.
 * @param string $eventKey Fixture event key selected for the date.
 * @return list<int> Ascending seeded row identities.
 */
function archive_crash_day_ids(
    PDO $pdo,
    string $date,
    string $eventKey = 'archive_crash_recovery',
): array
{
    $start = $date . ' 00:00:00';
    $end = (new DateTimeImmutable($date))
        ->modify('+1 day')
        ->format('Y-m-d') . ' 00:00:00';
    $query = $pdo->prepare(
        'SELECT id FROM admin_logs WHERE event_key = ? AND created_at >= ? AND created_at < ? ORDER BY id ASC',
    );
    $query->execute([$eventKey, $start, $end]);
    return array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
}

/** Refuse publication when a verified checkpoint's day or period is corrupted.
 * @param PDO $pdo Database connection owned by this disposable test.
 * @param string $date Canonical date whose rows must remain live.
 * @param string $workspace Canonical active workspace under the fixture app.
 * @return void Verifies refusal and restores the original durable checkpoint.
 */
function archive_crash_reject_mismatched_verified_checkpoint(
    PDO $pdo,
    string $date,
    string $workspace,
): void {
    $checkpointPath = $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json';
    $originalBytes = file_get_contents($checkpointPath);
    $originalState = is_string($originalBytes)
        ? json_decode($originalBytes, true)
        : null;
    archive_crash_check(
        is_string($originalBytes) && is_array($originalState)
            && ($originalState['phase'] ?? '') === 'verified',
        'Could not load the owned fully verified checkpoint for date refusal checks.',
    );
    $originalFiles = archive_crash_hash_tree($workspace);
    $mismatchedDate = $originalState;
    $mismatchedDate['date'] = (new DateTimeImmutable($date))
        ->modify('+1 day')
        ->format('Y-m-d');
    $mismatchedPeriod = $originalState;
    $mismatchedPeriod['snapshot']['period_start'] =
        $mismatchedDate['date'] . ' 00:00:00';
    foreach ([$mismatchedDate, $mismatchedPeriod] as $corruptState) {
        $corruptBytes = json_encode(
            $corruptState,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ) . "\n";
        archive_crash_check(
            file_put_contents($checkpointPath, $corruptBytes, LOCK_EX)
                === strlen($corruptBytes),
            'Could not write an owned mismatched verified checkpoint control.',
        );
        $filesBeforeRefusal = archive_crash_hash_tree($workspace);
        $result = Gallery\Services\admin_log_archive_job_run_slice([
            'continuation_mode' => 'verify_publish_only',
        ]);
        $workspacePreserved = archive_crash_hash_tree($workspace)
            === $filesBeforeRefusal;
        $indexAbsent = empty(
            Gallery\Services\admin_log_archive_job_published_index($date)['ok']
        );
        $rowsPreserved = archive_crash_day_count($pdo, $date)
            === ARCHIVE_CRASH_DAY_ROWS;
        archive_crash_check(
            empty($result['ok'])
                && $workspacePreserved
                && $indexAbsent
                && $rowsPreserved,
            'Mismatched checkpoint refusal failed: ' . json_encode([
                'result' => $result,
                'workspace_preserved' => $workspacePreserved,
                'index_absent' => $indexAbsent,
                'rows_preserved' => $rowsPreserved,
            ], JSON_UNESCAPED_SLASHES),
        );
        archive_crash_check(
            file_put_contents($checkpointPath, $originalBytes, LOCK_EX)
                === strlen($originalBytes)
                && archive_crash_hash_tree($workspace) === $originalFiles,
            'Could not restore the original verified checkpoint after its mismatch control.',
        );
    }
}

/** Refuse publication if verified staged ZIP bytes changed at the same size.
 * @param PDO $pdo Database connection owned by this disposable test.
 * @param string $date Canonical date whose rows must remain live.
 * @param string $workspace Canonical active workspace under the fixture app.
 * @param array<string,mixed> $checkpoint Fully verified durable checkpoint.
 * @return void Verifies refusal and restores the original owned segment bytes.
 */
function archive_crash_reject_modified_verified_segment(
    PDO $pdo,
    string $date,
    string $workspace,
    array $checkpoint,
): void {
    $segment = (array) (($checkpoint['segments'] ?? [])[0] ?? []);
    $segmentPath = $workspace . DIRECTORY_SEPARATOR
        . (string) ($segment['file'] ?? '');
    $originalZip = file_get_contents($segmentPath);
    archive_crash_check(
        is_string($originalZip) && $originalZip !== ''
            && hash_equals(
                (string) ($segment['sha256'] ?? ''),
                (string) hash_file('sha256', $segmentPath),
            ),
        'Could not load the owned verified segment for the publication hash control.',
    );
    $originalFiles = archive_crash_hash_tree($workspace);
    $corruptZip = $originalZip;
    $corruptZip[0] = chr(ord($corruptZip[0]) ^ 1);
    archive_crash_check(
        file_put_contents($segmentPath, $corruptZip, LOCK_EX)
            === strlen($originalZip),
        'Could not alter the verified staged segment for the publication hash control.',
    );
    $filesBeforeRefusal = archive_crash_hash_tree($workspace);
    $checkpointHash = hash_file(
        'sha256',
        $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json',
    );
    $result = Gallery\Services\admin_log_archive_job_run_slice([
        'continuation_mode' => 'verify_publish_only',
    ]);
    archive_crash_check(
        empty($result['ok'])
            && ($result['safe_reason'] ?? '')
                === 'publication_segment_hash_mismatch'
            && archive_crash_hash_tree($workspace) === $filesBeforeRefusal
            && is_string($checkpointHash)
            && hash_equals(
                $checkpointHash,
                (string) hash_file(
                    'sha256',
                    $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json',
                ),
            )
            && empty(
                Gallery\Services\admin_log_archive_job_published_index($date)['ok']
            )
            && archive_crash_day_count($pdo, $date) === ARCHIVE_CRASH_DAY_ROWS,
        'Verified ZIP hash mismatch must preserve the checkpoint, workspace and source rows.',
    );
    archive_crash_check(
        file_put_contents($segmentPath, $originalZip, LOCK_EX)
            === strlen($originalZip)
            && archive_crash_hash_tree($workspace) === $originalFiles,
        'Could not restore the verified segment after its publication hash control.',
    );
}

/** Snapshot all immutable archive paths and content hashes under the fixture root.
 * @param string $root Validated owned archive directory.
 * @return array<string,string> Sorted relative file path to SHA-256 mapping.
 */
function archive_crash_hash_tree(string $root): array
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
        $path = $entry->getPathname();
        $relative = substr($path, strlen($root) + 1);
        $hashes[$relative] = hash_file('sha256', $path) ?: '';
    }
    ksort($hashes);
    return $hashes;
}

if (str_starts_with((string) ($argv[1] ?? ''), '--')) {
    try {
        archive_crash_run_worker($argv);
    } catch (Throwable $exception) {
        $detail = $exception instanceof ArchiveCrashFixtureAssertion
            ? $exception->getMessage()
            : $exception::class;
        fwrite(STDERR, 'Archive crash worker failure: ' . $detail . "\n");
        exit(2);
    }
}

$environment = getenv();
$enabled = ($environment['GALLERY_WORKFLOW_ENABLE'] ?? '') === 'disposable-only'
    && ($environment['GALLERY_WORKFLOW_REQUIRED'] ?? '') === '1';
foreach (['pdo_mysql', 'zip'] as $extension) {
    $enabled = $enabled && extension_loaded($extension);
}
$enabled = $enabled && function_exists('proc_open') && PHP_OS_FAMILY === 'Linux';
if (!$enabled) {
    $required = ($environment['GALLERY_WORKFLOW_REQUIRED'] ?? '') === '1';
    $message = 'SKIP';
    if ($required) {
        $message = 'BLOCKED';
    }
    echo $message . " admin log crash recovery fixture requires disposable MariaDB, ZIP and Linux SIGKILL support\n";
    exit($required ? 1 : 0);
}

require_once __DIR__ . '/support/gallery_workflow_fixture.php';

$fixture = null;
$processes = [];
$receiptLock = null;
$failure = 0;
$testStartedAt = microtime(true);
$stage = 'fixture startup';
try {
    $fixture = new Fixture(dirname(__DIR__), $environment);
    $fixture->startDatabase();
    $root = validateFixture($fixture->directory, $fixture->token);
    $environment = $fixture->environment();
    if (!is_dir($root . '/tmp')) {
        archive_crash_check(mkdir($root . '/tmp', 0700, true), 'Could not create fixture scratch space.');
    }
    $pdo = fixtureDatabase($root, $fixture->token);
    archive_crash_boot($root);
    $pdo->exec('TRUNCATE TABLE admin_logs');
    $referenceDay = new DateTimeImmutable('today');
    $datePublished = $referenceDay
        ->modify('-' . ARCHIVE_CRASH_FIRST_DAY_AGE_DAYS . ' days')
        ->format('Y-m-d');
    $dateReceipt = $referenceDay
        ->modify('-' . ARCHIVE_CRASH_SECOND_DAY_AGE_DAYS . ' days')
        ->format('Y-m-d');
    $dateDatabaseRetry = (new DateTimeImmutable($dateReceipt))
        ->modify('-1 day')
        ->format('Y-m-d');
    archive_crash_check(
        count(array_unique([$datePublished, $dateReceipt, $dateDatabaseRetry])) === 3,
        'Publication, cleanup receipt and database retry fixtures require separate archive days.',
    );
    $insert = $pdo->prepare(
        "INSERT INTO admin_logs (user_id, level, event_key, message, context_json, created_at)"
            . " VALUES (NULL, 'warning', 'archive_crash_recovery', ?, '{}', ?)",
    );
    foreach ([$datePublished, $dateReceipt] as $date) {
        for ($index = 0; $index < ARCHIVE_CRASH_DAY_ROWS; $index++) {
            $insert->execute([$date . ' fixture row ' . $index, $date . ' 12:00:00']);
        }
    }
    $databaseRetryEvent = 'archive_crash_database_retry';
    $databaseRetryInsert = $pdo->prepare(
        "INSERT INTO admin_logs (user_id, level, event_key, message, context_json, created_at)"
            . " VALUES (NULL, 'warning', ?, ?, '{}', ?)",
    );
    $databaseRetryInsert->execute([
        $databaseRetryEvent,
        'Disposable transient database outage row',
        $dateDatabaseRetry . ' 12:00:00',
    ]);
    archive_crash_check(
        archive_crash_day_count($pdo, $datePublished) === ARCHIVE_CRASH_DAY_ROWS
            && archive_crash_day_count($pdo, $dateReceipt) === ARCHIVE_CRASH_DAY_ROWS,
        'Owned archive crash seed did not match both date counts.',
    );

    // Persist full verification in one process, then publish from that checkpoint
    // in a separate process with a fresh worker budget.
    $stage = 'verified checkpoint restart before publication';
    $expectedPublishedIds = archive_crash_day_ids($pdo, $datePublished);
    $boundary = archive_crash_run_child(
        ['--verify-to-publication-boundary', $datePublished],
        $environment,
        $root,
    );
    archive_crash_check(
        ($boundary['worker_state'] ?? '') === 'verified'
            && empty($boundary['published'])
            && (int) ($boundary['verified_rows'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS,
        'Worker did not stop at the durable, fully verified publication boundary.',
    );
    $workspace = Gallery\Services\admin_log_archive_job_workspace();
    $verifiedCheckpoint = Gallery\Services\admin_log_archive_job_read_state($workspace);
    archive_crash_check(
        ($verifiedCheckpoint['phase'] ?? '') === 'verified'
            && (int) ($verifiedCheckpoint['verified_rows'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS
            && empty(Gallery\Services\admin_log_archive_job_published_index($datePublished)['ok'])
            && archive_crash_day_count($pdo, $datePublished) === ARCHIVE_CRASH_DAY_ROWS,
        'Verified staging must remain unpublished and retain every live source row.',
    );
    archive_crash_reject_mismatched_verified_checkpoint(
        $pdo,
        $datePublished,
        $workspace,
    );
    archive_crash_reject_modified_verified_segment(
        $pdo,
        $datePublished,
        $workspace,
        $verifiedCheckpoint,
    );
    $repairSegment = (array) $verifiedCheckpoint['segments'][0];
    $repairSegmentPath = $workspace . DIRECTORY_SEPARATOR
        . (string) $repairSegment['file'];
    $repairOriginalZip = file_get_contents($repairSegmentPath);
    archive_crash_check(
        is_string($repairOriginalZip) && $repairOriginalZip !== '',
        'Could not load the staged ZIP for normal verified-suffix recovery.',
    );
    $repairCorruptZip = $repairOriginalZip;
    $repairCorruptZip[0] = chr(ord($repairCorruptZip[0]) ^ 1);
    archive_crash_check(
        file_put_contents($repairSegmentPath, $repairCorruptZip, LOCK_EX)
            === strlen($repairOriginalZip),
        'Could not alter the staged ZIP for normal verified-suffix recovery.',
    );
    $normalRepair = Gallery\Services\admin_log_archive_job_run_slice();
    $repairedCheckpoint = Gallery\Services\admin_log_archive_job_read_state(
        $workspace,
    );
    archive_crash_check(
        !empty($normalRepair['ok'])
            && ($normalRepair['worker_state'] ?? '') === 'writing'
            && ($normalRepair['safe_reason'] ?? '')
                === 'publication_hash_mismatch_suffix_repaired'
            && ($repairedCheckpoint['phase'] ?? '') === 'writing'
            && (int) ($repairedCheckpoint['confirmed_rows'] ?? -1) === 0
            && (glob($workspace . DIRECTORY_SEPARATOR . 'segment-*.zip') ?: []) === []
            && archive_crash_day_count($pdo, $datePublished)
                === ARCHIVE_CRASH_DAY_ROWS,
        'Normal eligible work must safely discard a corrupt unpublished suffix and retain live rows.',
    );
    $boundary = archive_crash_run_child(
        ['--verify-to-publication-boundary', $datePublished],
        $environment,
        $root,
    );
    archive_crash_check(
        ($boundary['worker_state'] ?? '') === 'verified'
            && empty($boundary['published'])
            && (int) ($boundary['verified_rows'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS,
        'Rebuilt archive did not reach its durable publication boundary.',
    );
    $verifiedCheckpoint = Gallery\Services\admin_log_archive_job_read_state(
        $workspace,
    );
    unset($verifiedCheckpoint['publication_hash_cursor']);
    Gallery\Services\admin_log_archive_job_write_state(
        $workspace,
        $verifiedCheckpoint,
    );
    $verifiedCheckpoint = Gallery\Services\admin_log_archive_job_read_state(
        $workspace,
    );
    archive_crash_check(
        ($verifiedCheckpoint['phase'] ?? '') === 'verified'
            && !array_key_exists(
                'publication_hash_cursor',
                $verifiedCheckpoint,
            ),
        'Pre-cursor verified checkpoint shape was not retained before fresh-process resume.',
    );
    $stagedIds = [];
    $stagedHashes = [];
    foreach ((array) ($verifiedCheckpoint['segments'] ?? []) as $segment) {
        $segmentName = (string) ($segment['file'] ?? '');
        $segmentPath = $workspace . DIRECTORY_SEPARATOR . $segmentName;
        $segmentHash = hash_file('sha256', $segmentPath);
        $segmentVerification = Gallery\Services\admin_log_archive_job_verify_segment(
            $segmentPath,
        );
        archive_crash_check(
            is_string($segmentHash)
                && hash_equals((string) ($segment['sha256'] ?? ''), $segmentHash)
                && !empty($segmentVerification['ok']),
            'Verified staged segment hash or payload validation changed before publication.',
        );
        $stagedHashes[] = $segmentHash;
        foreach ((array) ($segmentVerification['manifest']['rows'] ?? []) as $row) {
            $stagedIds[] = (int) ($row['id'] ?? 0);
        }
    }
    archive_crash_check(
        $stagedIds === $expectedPublishedIds,
        'Verified staged segment identities differ from the live snapshot.',
    );
    $expiredPublication = Gallery\Services\admin_log_archive_job_run_slice([
        'continuation_mode' => 'verify_publish_only',
        'deadline' => microtime(true) - 1,
    ]);
    $expiredCheckpoint = Gallery\Services\admin_log_archive_job_read_state(
        $workspace,
    );
    $expiredIndexAbsent = empty(
        Gallery\Services\admin_log_archive_job_published_index(
            $datePublished,
        )['ok']
    );
    $expiredRowsPreserved = archive_crash_day_count($pdo, $datePublished)
        === ARCHIVE_CRASH_DAY_ROWS;
    $expiredCursorPreserved = (int) (
        $expiredPublication['publication_hash_cursor'] ?? -1
    ) === (int) ($expiredCheckpoint['publication_hash_cursor'] ?? 0);
    archive_crash_check(
        !empty($expiredPublication['ok'])
            && ($expiredPublication['worker_state'] ?? '') === 'verified'
            && empty($expiredPublication['published'])
            && in_array(
                $expiredPublication['safe_reason'] ?? '',
                [
                    'slice_deadline',
                    'publication_integrity_budget_exhausted',
                ],
                true,
            )
            && $expiredCursorPreserved
            && $expiredIndexAbsent
            && $expiredRowsPreserved,
        'Expired publication opportunity failed: ' . json_encode([
            'result' => $expiredPublication,
            'cursor_preserved' => $expiredCursorPreserved,
            'index_absent' => $expiredIndexAbsent,
            'rows_preserved' => $expiredRowsPreserved,
        ], JSON_UNESCAPED_SLASHES),
    );
    $freshPublication = archive_crash_run_child(
        ['--publish-verified-workspace'],
        $environment,
        $root,
    );
    $publishedIndex = Gallery\Services\admin_log_archive_job_published_index(
        $datePublished,
    );
    archive_crash_check(
        ($freshPublication['worker_state'] ?? '') === 'published'
            && !empty($freshPublication['published'])
            && ($freshPublication['archive_date'] ?? '') === $datePublished
            && (int) ($freshPublication['row_count'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS
            && !empty($publishedIndex['ok'])
            && archive_crash_day_count($pdo, $datePublished) === ARCHIVE_CRASH_DAY_ROWS,
        'Fresh-budget publication must expose one complete index without deleting source rows.',
    );
    $publishedHashes = [];
    $publishedIds = [];
    foreach ((array) ($publishedIndex['index']['segments'] ?? []) as $segment) {
        $segmentPath = (string) $publishedIndex['path']
            . DIRECTORY_SEPARATOR . (string) ($segment['file'] ?? '');
        $segmentHash = hash_file('sha256', $segmentPath);
        $segmentVerification = Gallery\Services\admin_log_archive_job_verify_segment(
            $segmentPath,
        );
        archive_crash_check(
            is_string($segmentHash)
                && hash_equals((string) ($segment['sha256'] ?? ''), $segmentHash)
                && !empty($segmentVerification['ok']),
            'Published segment hash or payload validation changed during atomic publication.',
        );
        $publishedHashes[] = $segmentHash;
        foreach ((array) ($segmentVerification['manifest']['rows'] ?? []) as $row) {
            $publishedIds[] = (int) ($row['id'] ?? 0);
        }
    }
    archive_crash_check(
        $publishedHashes === $stagedHashes
            && $publishedIds === $expectedPublishedIds,
        'Atomic publication changed segment hashes or exact archived row identities.',
    );
    $stage = 'temporary database outage before exact deletion';
    archive_crash_publish($dateDatabaseRetry, 1);
    $databaseRetryIndex = Gallery\Services\admin_log_archive_job_published_index(
        $dateDatabaseRetry,
    );
    $databaseRetryIds = archive_crash_day_ids(
        $pdo,
        $dateDatabaseRetry,
        $databaseRetryEvent,
    );
    archive_crash_check(
        !empty($databaseRetryIndex['ok'])
            && count($databaseRetryIds) === 1
            && archive_crash_day_count(
                $pdo,
                $dateDatabaseRetry,
                $databaseRetryEvent,
            ) === 1,
        'Transient database recovery day was not safely published with its live row.',
    );
    $databaseRetryZipHashes = [];
    foreach ((array) ($databaseRetryIndex['index']['segments'] ?? []) as $segment) {
        $segmentName = (string) ($segment['file'] ?? '');
        $databaseRetryZipHashes[$segmentName] = hash_file(
            'sha256',
            (string) $databaseRetryIndex['path'] . DIRECTORY_SEPARATOR . $segmentName,
        );
    }
    $databaseRetryReceipt = (string) $databaseRetryIndex['path']
        . DIRECTORY_SEPARATOR . '.cleanup-state.json';
    $tableRenamed = false;
    try {
        $pdo->exec(
            'RENAME TABLE admin_logs TO admin_logs_temporarily_unavailable',
        );
        $tableRenamed = true;
        $outageRefusedDeletion = false;
        try {
            Gallery\Services\admin_log_archive_job_delete_published_segment(
                $dateDatabaseRetry,
                1,
            );
        } catch (Throwable) {
            $outageRefusedDeletion = true;
        }
    } finally {
        if ($tableRenamed) {
            $pdo->exec(
                'RENAME TABLE admin_logs_temporarily_unavailable TO admin_logs',
            );
        }
    }
    $hashesAfterDatabaseFailure = [];
    foreach ((array) ($databaseRetryIndex['index']['segments'] ?? []) as $segment) {
        $segmentName = (string) ($segment['file'] ?? '');
        $hashesAfterDatabaseFailure[$segmentName] = hash_file(
            'sha256',
            (string) $databaseRetryIndex['path'] . DIRECTORY_SEPARATOR . $segmentName,
        );
    }
    archive_crash_check(
        $outageRefusedDeletion
            && archive_crash_day_count(
                $pdo,
                $dateDatabaseRetry,
                $databaseRetryEvent,
            ) === 1
            && !file_exists($databaseRetryReceipt)
            && !file_exists($databaseRetryReceipt . '.tmp')
            && $databaseRetryZipHashes === $hashesAfterDatabaseFailure
            && !empty(Gallery\Services\admin_log_archive_job_published_index(
                $dateDatabaseRetry,
            )['ok']),
        'A transient PDO failure must preserve the published ZIP, cleanup receipt and exact live row.',
    );
    archive_crash_make_due($root);
    $databaseRetryOwner = archive_crash_run_child(
        ['--scheduler-owner'],
        $environment,
        $root,
    );
    $databaseRetryCleanup = Gallery\Services\admin_log_archive_job_published_index(
        $dateDatabaseRetry,
    );
    $databaseRetryReceiptState = is_file($databaseRetryReceipt)
        ? json_decode((string) file_get_contents($databaseRetryReceipt), true)
        : null;
    $hashesAfterDatabaseRetry = [];
    foreach ((array) ($databaseRetryIndex['index']['segments'] ?? []) as $segment) {
        $segmentName = (string) ($segment['file'] ?? '');
        $hashesAfterDatabaseRetry[$segmentName] = hash_file(
            'sha256',
            (string) $databaseRetryIndex['path'] . DIRECTORY_SEPARATOR . $segmentName,
        );
    }
    archive_crash_check(
        ($databaseRetryOwner['outcome'] ?? '') !== 'failed'
            && archive_crash_day_count(
                $pdo,
                $dateDatabaseRetry,
                $databaseRetryEvent,
            ) === 0
            && !empty($databaseRetryCleanup['ok'])
            && is_array($databaseRetryReceiptState)
            && ($databaseRetryReceiptState['completed_segments'] ?? null) === [1]
            && $databaseRetryZipHashes === $hashesAfterDatabaseRetry,
        'The real logs owner must resume exact cleanup after the disposable database recovers.',
    );
    $corruptPath = (string) $publishedIndex['path']
        . DIRECTORY_SEPARATOR
        . (string) (($publishedIndex['index']['segments'][0]['file'] ?? ''));
    $originalZip = file_get_contents($corruptPath);
    archive_crash_check(
        is_string($originalZip) && $originalZip !== '',
        'Could not retain the owned ZIP bytes for the integrity negative control.',
    );
    $corruptZip = $originalZip;
    $corruptZip[0] = chr(ord($corruptZip[0]) ^ 1);
    archive_crash_check(
        file_put_contents($corruptPath, $corruptZip, LOCK_EX) === strlen($originalZip),
        'Could not alter the disposable segment for the integrity negative control.',
    );
    $corruptVerification = Gallery\Services\admin_log_archive_job_verify_published_segment(
        $datePublished,
        1,
    );
    $deleteRefused = false;
    try {
        Gallery\Services\admin_log_archive_job_delete_published_segment(
            $datePublished,
            1,
        );
    } catch (RuntimeException) {
        $deleteRefused = true;
    }
    archive_crash_check(
        empty($corruptVerification['ok'])
            && $deleteRefused
            && archive_crash_day_count($pdo, $datePublished) === ARCHIVE_CRASH_DAY_ROWS,
        'A same-size segment hash mismatch must refuse exact-row deletion.',
    );
    archive_crash_check(
        file_put_contents($corruptPath, $originalZip, LOCK_EX) === strlen($originalZip)
            && hash_equals(
                (string) ($publishedIndex['index']['segments'][0]['sha256'] ?? ''),
                (string) hash_file('sha256', $corruptPath),
            ),
        'Could not restore the disposable segment after its integrity negative control.',
    );

    // Kill after publication, before the next maintenance opportunity can delete rows.
    $stage = 'post-publication SIGKILL';
    $publishProcess = proc_open(
        [PHP_BINARY, __FILE__, '--publish-and-hold', $datePublished],
        [0 => ['pipe', 'r'], 1 => ['file', $root . '/tmp/publish-child.out', 'w'], 2 => ['file', $root . '/tmp/publish-child.err', 'w']],
        $publishPipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_crash_check(is_resource($publishProcess), 'Could not start publication barrier child.');
    $processes[] = $publishProcess;
    fclose($publishPipes[0]);
    $marker = $root . '/tmp/archive-published.marker';
    $publishDeadline = microtime(true) + ARCHIVE_CRASH_PUBLICATION_TIMEOUT_SECONDS;
    while (!is_file($marker) && microtime(true) < $publishDeadline) {
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
    }
    clearstatcache(true, $marker);
    archive_crash_check(is_file($marker), 'Archive child did not publish before its deadline.');
    $publishedIndex = Gallery\Services\admin_log_archive_job_published_index($datePublished);
    archive_crash_check(!empty($publishedIndex['ok']), 'Published index was unavailable before SIGKILL.');
    archive_crash_check(
        count((array) ($publishedIndex['index']['segments'] ?? []))
                === ARCHIVE_CRASH_EXPECTED_SEGMENTS
            && (int) ($publishedIndex['index']['row_count'] ?? 0) === ARCHIVE_CRASH_DAY_ROWS,
        'Publication barrier did not expose both exact bounded segments.',
    );
    archive_crash_kill_child($publishProcess);
    $processes = [];
    clearstatcache(true, $publishedIndex['path']);
    archive_crash_check(
        is_dir((string) $publishedIndex['path'])
            && archive_crash_day_count($pdo, $datePublished) === ARCHIVE_CRASH_DAY_ROWS,
        'Post-publication SIGKILL must preserve the published archive and all source rows.',
    );
    clearstatcache(true, (string) $publishedIndex['path']);
    $publishedAfterKill = Gallery\Services\admin_log_archive_job_published_index($datePublished);
    archive_crash_check(
        !empty($publishedAfterKill['ok'])
            && count((array) ($publishedAfterKill['index']['segments'] ?? []))
                === ARCHIVE_CRASH_EXPECTED_SEGMENTS,
        'Published index and both segments did not survive process loss.',
    );

    // Publish the second day, then hold the cleanup receipt's exclusive write lock.
    $stage = 'receipt-write SIGKILL setup';
    archive_crash_publish($dateReceipt);
    $receiptIndex = Gallery\Services\admin_log_archive_job_published_index($dateReceipt);
    archive_crash_check(!empty($receiptIndex['ok']), 'Receipt test day was not published.');
    archive_crash_check(
        count((array) ($receiptIndex['index']['segments'] ?? []))
            === ARCHIVE_CRASH_EXPECTED_SEGMENTS,
        'Receipt barrier day did not publish exactly two bounded segments.',
    );
    $segmentDirectory = (string) $receiptIndex['path'];
    $archiveRoot = Gallery\Services\admin_log_archive_root_dir();
    archive_crash_check(
        str_starts_with($segmentDirectory, $archiveRoot . DIRECTORY_SEPARATOR)
            && !is_link($segmentDirectory),
        'Published segment path escaped the owned archive root.',
    );
    $cleanupTemp = $segmentDirectory . DIRECTORY_SEPARATOR . '.cleanup-state.tmp';
    $receiptLock = fopen($cleanupTemp, 'c+');
    archive_crash_check(is_resource($receiptLock), 'Could not create cleanup receipt barrier file.');
    archive_crash_check(
        flock($receiptLock, LOCK_EX | LOCK_NB),
        'Could not acquire exclusive cleanup receipt barrier.',
    );
    archive_crash_make_due($root);
    $receiptProcess = proc_open(
        [PHP_BINARY, __FILE__, '--scheduler-owner'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . '/tmp/receipt-child.out', 'w'], 2 => ['file', $root . '/tmp/receipt-child.err', 'w']],
        $receiptPipes,
        $root,
        $environment,
        ['bypass_shell' => true],
    );
    archive_crash_check(is_resource($receiptProcess), 'Could not start cleanup scheduler child.');
    $processes[] = $receiptProcess;
    fclose($receiptPipes[0]);
    $deleteDeadline = microtime(true) + ARCHIVE_CRASH_DELETE_OBSERVATION_TIMEOUT_SECONDS;
    $remainingAtCommit = ARCHIVE_CRASH_DAY_ROWS;
    while ($remainingAtCommit === ARCHIVE_CRASH_DAY_ROWS && microtime(true) < $deleteDeadline) {
        usleep(ARCHIVE_CRASH_POLL_MICROSECONDS);
        $remainingAtCommit = archive_crash_day_count($pdo, $dateReceipt);
    }
    archive_crash_check(
        $remainingAtCommit === ARCHIVE_CRASH_DAY_ROWS - ARCHIVE_CRASH_SEGMENT_ROWS,
        'Scheduler did not commit exactly one bounded segment before the receipt barrier.',
    );
    $receiptPath = $segmentDirectory . DIRECTORY_SEPARATOR . '.cleanup-state.json';
    archive_crash_check(is_file($cleanupTemp), 'Receipt writer did not reach its locked temp path.');
    clearstatcache(true, $receiptPath);
    archive_crash_check(!file_exists($receiptPath), 'Cleanup receipt unexpectedly existed before SIGKILL.');
    archive_crash_kill_child($receiptProcess);
    $processes = [];
    flock($receiptLock, LOCK_UN);
    fclose($receiptLock);
    clearstatcache(true, $receiptPath);
    archive_crash_check(
        !file_exists($receiptPath)
            && archive_crash_day_count($pdo, $dateReceipt)
                === ARCHIVE_CRASH_DAY_ROWS - ARCHIVE_CRASH_SEGMENT_ROWS,
        'SIGKILL before the receipt must leave the exact deletion and missing receipt observable.',
    );

    // Recover through the real request-scheduler owner and preserve continuation state.
    $stage = 'actual scheduler recovery';
    $recoveredReceipt = false;
    $remainingPublished = ARCHIVE_CRASH_DAY_ROWS;
    $remainingReceipt = ARCHIVE_CRASH_DAY_ROWS - ARCHIVE_CRASH_SEGMENT_ROWS;
    $recoveryCalls = 0;
    $receiptEvidence = [];
    while ($recoveryCalls < ARCHIVE_CRASH_MAX_RECOVERY_CALLS) {
        archive_crash_check(
            microtime(true) - $testStartedAt <= ARCHIVE_CRASH_TOTAL_TIMEOUT_SECONDS,
            'Archive crash recovery fixture exceeded its total runtime budget.',
        );
        archive_crash_make_due($root);
        $owner = archive_crash_run_child(['--scheduler-owner'], $environment, $root);
        $recoveryCalls++;
        $remainingPublished = archive_crash_day_count($pdo, $datePublished);
        $remainingReceipt = archive_crash_day_count($pdo, $dateReceipt);
        clearstatcache(true, $receiptPath);
        if (is_file($receiptPath)) {
            $receipt = json_decode((string) file_get_contents($receiptPath), true);
            archive_crash_check(is_array($receipt), 'Recovered cleanup receipt was malformed.');
            $completed = array_map('intval', (array) ($receipt['completed_segments'] ?? []));
            $recoveredReceipt = in_array(
                ARCHIVE_CRASH_FIRST_SEGMENT_NUMBER,
                $completed,
                true,
            );
            $receiptEvidence = $receipt;
        }
        if ($recoveredReceipt && $remainingPublished === 0 && $remainingReceipt === 0) {
            break;
        }
        archive_crash_check(
            ($owner['outcome'] ?? '') !== 'failed',
            'Actual scheduler owner reported failure during crash recovery.',
        );
    }
    archive_crash_check(
        $recoveredReceipt
            && $remainingPublished === 0
            && $remainingReceipt === 0,
        'Actual scheduler owner did not recover receipts and remove all eligible rows.',
    );
    archive_crash_check(
        (int) ($receiptEvidence['segment_count'] ?? 0) === ARCHIVE_CRASH_EXPECTED_SEGMENTS
            && in_array(
                ARCHIVE_CRASH_FIRST_SEGMENT_NUMBER,
                array_map('intval', (array) ($receiptEvidence['completed_segments'] ?? [])),
                true,
            ),
        'Recovered receipt omitted the already-deleted segment identity.',
    );

    // An additional owner opportunity must not delete rows or rewrite published bytes.
    $stage = 'idempotent repeat';
    $beforeHashes = archive_crash_hash_tree($archiveRoot);
    $beforeReceipt = (string) file_get_contents($receiptPath);
    archive_crash_make_due($root);
    $repeat = archive_crash_run_child(['--scheduler-owner'], $environment, $root);
    archive_crash_check(
        ($repeat['outcome'] ?? '') !== 'failed'
            && archive_crash_day_count($pdo, $datePublished) === 0
            && archive_crash_day_count($pdo, $dateReceipt) === 0
            && (int) ($repeat['last_result']['confirmed_deleted_rows'] ?? 0) === 0,
        'Repeated scheduler opportunity changed row cleanup state.',
    );
    clearstatcache(true, $receiptPath);
    archive_crash_check(
        is_file($receiptPath)
            && hash_equals($beforeReceipt, (string) file_get_contents($receiptPath))
            && $beforeHashes === archive_crash_hash_tree($archiveRoot),
        'Repeated owner opportunity changed the cleanup receipt or published archive hashes.',
    );
    archive_crash_check(
        microtime(true) - $testStartedAt <= ARCHIVE_CRASH_TOTAL_TIMEOUT_SECONDS,
        'Archive crash recovery fixture exceeded its total runtime budget.',
    );
    echo 'PASS admin log crash recovery: ' . json_encode([
        'verified_checkpoint_published_after_restart' => true,
        'same_size_hash_mismatch_preserved_rows' => ARCHIVE_CRASH_DAY_ROWS,
        'post_publication_sigkill_preserved_rows' => ARCHIVE_CRASH_DAY_ROWS,
        'receipt_sigkill_deleted_rows_before_kill' => ARCHIVE_CRASH_SEGMENT_ROWS,
        'recovered_missing_segment_receipt' => true,
        'recovery_owner_calls' => $recoveryCalls,
        'remaining_eligible_rows' => $remainingPublished + $remainingReceipt,
        'repeat_owner_outcome' => $repeat['outcome'] ?? '',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $exception) {
    foreach ($processes as $process) {
        if (is_resource($process)) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
    $detail = $exception instanceof ArchiveCrashFixtureAssertion
        ? $exception->getMessage()
        : $exception::class;
    fwrite(STDERR, 'Archive crash recovery failure at ' . $stage . ': ' . $detail . "\n");
    $failure = 1;
} finally {
    if (is_resource($receiptLock)) {
        flock($receiptLock, LOCK_UN);
        fclose($receiptLock);
    }
    if ($fixture instanceof Fixture) {
        try {
            $fixture->close();
        } catch (Throwable) {
            fwrite(STDERR, "Archive crash recovery fixture cleanup failed.\n");
            $failure = 1;
        }
    }
}
exit($failure ?? 0);
