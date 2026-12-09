<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_export_job_load_test.php
 * Module Type: Database and Load Regression Test
 * Purpose: Measure complete resumable Admin log export behavior on MariaDB.
 * Responsibilities:
 *   - Seed and remove only uniquely keyed synthetic log rows in the owned workflow database
 *   - Verify bounded work slices, interruption recovery, exact IDs and owner readiness
 *   - Measure elapsed time, SQL reads and artifact filesystem bounds
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/support/gallery_workflow_safety.php';

use function GalleryWorkflow\check;
use function GalleryWorkflow\fixtureDatabase;
use function GalleryWorkflow\validateFixture;
use const Gallery\Services\ADMIN_LOG_EXPORT_JOB_BATCH_ROWS;
use const Gallery\Services\ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS;

/**
 * Type: int. Units: rows. Scope: one large export job fixture.
 * Consumers: synthetic row seeding and exact artifact expectations.
 * Rationale: this is the mandated 200000-row historical log volume.
 */
const ADMIN_LOG_EXPORT_LOAD_ROWS = 200000;

/**
 * Type: int. Units: matching rows. Scope: one large selectable event group.
 * Consumers: primary export selection, status count and exact artifact checks.
 * Rationale: this is the mandated 169275-row dominant group while the remaining
 * synthetic history proves filters exclude unrelated rows.
 */
const ADMIN_LOG_EXPORT_LOAD_GROUP_ROWS = 169275;

/**
 * Type: int. Units: rows. Scope: one insert transaction batch.
 * Consumers: load fixture row seeding.
 * Rationale: commits every 1000 rows to bound undo and client memory.
 */
const ADMIN_LOG_EXPORT_LOAD_INSERT_BATCH = 1000;

/**
 * Type: int. Units: seconds. Scope: entire measured end-to-end export.
 * Consumers: worker continuation deadline.
 * Rationale: the request budget is 90 seconds; slices must each remain well below it.
 */
const ADMIN_LOG_EXPORT_LOAD_REQUEST_BUDGET_SECONDS = 90;

/**
 * Type: float. Units: seconds. Scope: one manual worker opportunity.
 * Consumers: per-slice duration assertion.
 * Rationale: production service policy caps work at two seconds and leaves request headroom.
 */
const ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS = 3.0;

/**
 * Type: int. Units: bytes. Scope: one complete export fixture artifact.
 * Consumers: artifact size ceiling assertion.
 * Rationale: match the production 128 MiB artifact limit.
 */
const ADMIN_LOG_EXPORT_LOAD_ARTIFACT_LIMIT_BYTES = 134217728;

/**
 * Type: int. Units: files per segment. Scope: one worker-created segment.
 * Consumers: segment and manifest inventory budget.
 * Rationale: each segment has one text payload and one manifest.
 */
const ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT = 2;

/**
 * Type: int. Units: files. Scope: one completed export job directory.
 * Consumers: state, lease, assembled artifact and checkpoint overhead bound.
 * Rationale: eight files reserve bounded fixed metadata around segments.
 */
const ADMIN_LOG_EXPORT_LOAD_JOB_FILE_OVERHEAD = 8;

/**
 * Type: int. Units: worker opportunities. Scope: one mutation-fault fixture.
 * Consumers: terminal mutation-detection loop.
 * Rationale: the 2000-row mutation dataset needs multiple build and two-pass
 * verification opportunities before its terminal stale-fingerprint result.
 */
const ADMIN_LOG_EXPORT_LOAD_MUTATION_ATTEMPTS = 100;

/**
 * Type: int. Units: rows. Scope: source-mutation test job.
 * Consumers: mutation fault dataset seeding and stale-fingerprint verification.
 * Rationale: enough segments exceed the worker's ten-phase opportunity ceiling.
 */
const ADMIN_LOG_EXPORT_LOAD_MUTATION_ROWS = 2000;

/**
 * Type: int. Units: administrator IDs. Scope: synthetic ownership checks.
 * Consumers: job create, status and descriptor owner assertions.
 * Rationale: reserved positive fixture identities do not refer to persisted users.
 */
const ADMIN_LOG_EXPORT_LOAD_OWNER_ID = 910001;

/**
 * Identify the simulated administrator who must be refused access.
 * Type: int. Units: administrator IDs. Scope: synthetic ownership checks.
 * Consumers: job status and download entitlement assertions.
 * Rationale: a distinct positive fixture ID exercises foreign-owner refusal.
 */
const ADMIN_LOG_EXPORT_LOAD_FOREIGN_OWNER_ID = 910002;

/**
 * Identify the simulated administrator who competes for admission.
 * Type: int. Units: administrator IDs. Scope: one concurrent-job check.
 * Consumers: second job creation and single-active-job assertion.
 * Rationale: the competing requester has a separate fixture identity.
 */
const ADMIN_LOG_EXPORT_LOAD_COMPETING_OWNER_ID = 910003;

/**
 * Identify the simulated administrator for the source-mutation job.
 * Type: int. Units: administrator IDs. Scope: the separate mutation scenario.
 * Consumers: mutated job creation and terminal availability assertions.
 * Rationale: a distinct fixture identity keeps the mutation controls independent.
 */
const ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID = 910004;

/**
 * Type: int. Units: matching rows. Scope: one routine export regression.
 * Consumers: real database keyset, interruption, exact-ID and artifact checks.
 * Rationale: exceeding the 200-row production batch forces a second source slice.
 */
const ADMIN_LOG_EXPORT_ROUTINE_ROWS = 240;

/**
 * Type: int. Units: rows. Scope: one routine export regression.
 * Consumers: filter exclusion and high-water cursor controls.
 * Rationale: a small number of synthetic nonmatching rows keeps the no-argument
 *     database regression short while checking selection boundaries.
 */
const ADMIN_LOG_EXPORT_ROUTINE_DECOY_ROWS = 3;

/**
 * Type: int. Units: source rows. Scope: one routine mutation regression.
 * Consumers: interrupted build followed by two-pass source verification.
 * Rationale: one row beyond the worker batch ensures mutation recovery spans
 *     more than one keyset chunk.
 */
const ADMIN_LOG_EXPORT_ROUTINE_MUTATION_ROWS = 201;

/**
 * Type: float. Units: seconds. Scope: one deliberate routine interruption.
 * Consumers: caller deadline for the first keyset progress checkpoint.
 * Rationale: ten milliseconds permits a short real query while leaving the
 *     240-row workload unfinished for the resume path.
 */
const ADMIN_LOG_EXPORT_ROUTINE_INTERRUPT_SECONDS = 0.01;

/**
 * Fail with a safe, test-authored message when a load invariant is violated.
 * @param bool $condition Expected invariant.
 * @param string $message Safe diagnostic without fixture credentials or data.
 * @return void Returns normally when the assertion holds.
 */
function admin_log_export_load_check(bool $condition, string $message): void
{
    check($condition, $message);
}

/**
 * Read statement counters for this MariaDB session.
 * @param PDO $pdo The application connection to the verified workflow database.
 * @return array{Com_select:int,Com_insert:int,Com_update:int,Com_delete:int}
 *     Session statement counters by MariaDB status variable name.
 */
function admin_log_export_load_sql_status(PDO $pdo): array
{
    $statement = $pdo->query(
        "SHOW SESSION STATUS WHERE Variable_name IN "
            . "('Com_select','Com_insert','Com_update','Com_delete')",
    );
    $counts = ['Com_select' => 0, 'Com_insert' => 0, 'Com_update' => 0, 'Com_delete' => 0];
    foreach ($statement->fetchAll(PDO::FETCH_NUM) as $row) {
        $counts[(string) $row[0]] = (int) $row[1];
    }
    return $counts;
}

/**
 * Remove only the test-owned export directory and its descendants.
 * @param string $root Canonical path under the validated workflow fixture.
 * @return void Deletes this fixture's private export artifacts.
 */
function admin_log_export_load_remove_tree(string $root): void
{
    if (!is_dir($root) || is_link($root)) {
        return;
    }
    $resolved = realpath($root);
    if (!is_string($resolved) || !str_starts_with(
        $resolved,
        realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR,
    )) {
        throw new RuntimeException('Refusing unowned export fixture cleanup.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $resolved,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($resolved);
}

/**
 * Exercise the real resumable export path against a compact disposable dataset.
 * @param PDO $pdo The application connection to the verified workflow database.
 * @return void Returns after exact artifact, ownership, cursor and mutation checks.
 */
function admin_log_export_load_run_routine(PDO $pdo): void
{
    $marker = 'export-routine-' . bin2hex(random_bytes(12));
    $eventKey = 'fixture.' . $marker;
    $decoyEventKey = 'fixture.export-routine-decoy-'
        . bin2hex(random_bytes(8));
    $mutationMarker = 'export-routine-mutation-' . bin2hex(random_bytes(12));
    $mutationEventKey = 'fixture.' . $mutationMarker;
    $message = 'Synthetic routine export ' . $marker;
    $mutationMessage = 'Synthetic routine mutation ' . $mutationMarker;
    $now = gmdate('Y-m-d H:i:s', time() - 86400);
    $insert = $pdo->prepare(
        'INSERT INTO admin_logs '
            . '(level, category, severity, event_key, message, created_at, '
            . 'status, status_updated_at) VALUES '
            . '(\'error\', \'security\', \'warning\', ?, ?, ?, \'todo\', NULL)',
    );
    try {
        $pdo->beginTransaction();
        for ($index = 0; $index < ADMIN_LOG_EXPORT_ROUTINE_ROWS; $index++) {
            $insert->execute([$eventKey, $message, $now]);
        }
        for ($index = 0; $index < ADMIN_LOG_EXPORT_ROUTINE_DECOY_ROWS; $index++) {
            $insert->execute([$decoyEventKey, 'Unmatched routine control', $now]);
        }
        $pdo->commit();

        $idsQuery = $pdo->prepare(
            'SELECT id FROM admin_logs WHERE event_key = ? AND message = ? ORDER BY id ASC',
        );
        $idsQuery->execute([$eventKey, $message]);
        $expectedIds = array_map('intval', $idsQuery->fetchAll(PDO::FETCH_COLUMN));
        admin_log_export_load_check(
            count($expectedIds) === ADMIN_LOG_EXPORT_ROUTINE_ROWS,
            'Routine source rows must be committed exactly once.',
        );
        $lastId = max($expectedIds);
        $job = \Gallery\Services\admin_log_export_job_create(
            ['category' => 'security', 'severities' => ['warning'], 'q' => $marker],
            ADMIN_LOG_EXPORT_LOAD_OWNER_ID,
        );
        $jobId = (string) ($job['id'] ?? '');
        admin_log_export_load_check(
            $jobId !== '' && (int) ($job['expected_rows'] ?? 0)
                === ADMIN_LOG_EXPORT_ROUTINE_ROWS,
            'Routine selection snapshot must exclude all decoys.',
        );
        $concurrentRefused = false;
        try {
            \Gallery\Services\admin_log_export_job_create(
                ['category' => 'security', 'severities' => ['warning'], 'q' => $marker],
                ADMIN_LOG_EXPORT_LOAD_COMPETING_OWNER_ID,
            );
        } catch (RuntimeException $exception) {
            $concurrentRefused = $exception->getMessage()
                === 'Another complete log export is active.';
        }
        admin_log_export_load_check(
            $concurrentRefused,
            'Routine export must refuse a second concurrent active job.',
        );
        admin_log_export_load_check(
            \Gallery\Services\admin_log_export_job_status(
                $jobId,
                ADMIN_LOG_EXPORT_LOAD_FOREIGN_OWNER_ID,
            ) === null
                && \Gallery\Services\admin_log_export_job_download_descriptor(
                    $jobId,
                    ADMIN_LOG_EXPORT_LOAD_FOREIGN_OWNER_ID,
                ) === null,
            'Foreign administrators must not observe or download routine work.',
        );

        // A near-immediate caller deadline leaves durable keyset progress to resume.
        $sliceStarted = microtime(true);
        $first = \Gallery\Services\admin_log_export_job_process_one(
            $jobId,
            microtime(true) + ADMIN_LOG_EXPORT_ROUTINE_INTERRUPT_SECONDS,
        );
        $elapsed = microtime(true) - $sliceStarted;
        admin_log_export_load_check(
            ($first['ok'] ?? false) === true
                && (int) ($first['rows_written'] ?? 0) > 0
                && $elapsed <= ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS
                && $elapsed < ADMIN_LOG_EXPORT_LOAD_REQUEST_BUDGET_SECONDS,
            'The interrupted routine slice must persist bounded progress.',
        );
        $jobDirectory = \Gallery\Services\admin_log_export_job_directory($jobId);
        $statePath = $jobDirectory . DIRECTORY_SEPARATOR . 'state.json';
        $state = json_decode((string) file_get_contents($statePath), true);
        admin_log_export_load_check(
            is_array($state)
                && (int) ($state['cursor_id'] ?? 0) > 0
                && (int) ($state['written_rows'] ?? 0) > 0
                && ($state['status'] ?? '') !== 'completed',
            'The interruption checkpoint must retain a resumable keyset cursor.',
        );
        $insert->execute([$eventKey, $message . ' concurrent-tail', $now]);
        $tailId = (int) $pdo->lastInsertId();
        admin_log_export_load_check(
            $tailId > $lastId,
            'A concurrent high-water control must have a larger ID.',
        );

        $terminal = $first;
        $opportunities = 0;
        while (($terminal['done'] ?? false) !== true
            && $opportunities < ADMIN_LOG_EXPORT_LOAD_MUTATION_ATTEMPTS
        ) {
            $sliceStarted = microtime(true);
            $terminal = \Gallery\Services\admin_log_export_job_process_one($jobId);
            $elapsed = microtime(true) - $sliceStarted;
            $opportunities++;
            admin_log_export_load_check(
                ($terminal['ok'] ?? false) === true
                    && $elapsed <= ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS
                    && $elapsed < ADMIN_LOG_EXPORT_LOAD_REQUEST_BUDGET_SECONDS,
                'Each resumed routine opportunity must succeed within request bounds.',
            );
        }
        admin_log_export_load_check(
            ($terminal['done'] ?? false) === true,
            'Routine export must finish through bounded resumable opportunities.',
        );
        $status = \Gallery\Services\admin_log_export_job_status(
            $jobId,
            ADMIN_LOG_EXPORT_LOAD_OWNER_ID,
        );
        $descriptor = \Gallery\Services\admin_log_export_job_download_descriptor(
            $jobId,
            ADMIN_LOG_EXPORT_LOAD_OWNER_ID,
        );
        admin_log_export_load_check(
            is_array($status)
                && ($status['status'] ?? '') === 'completed'
                && (int) ($status['written_rows'] ?? 0)
                    === ADMIN_LOG_EXPORT_ROUTINE_ROWS
                && is_array($descriptor)
                && is_file((string) ($descriptor['path'] ?? '')),
            'Only the owner must receive the completed routine artifact.',
        );
        $handle = fopen((string) $descriptor['path'], 'rb');
        admin_log_export_load_check(is_resource($handle), 'Routine artifact must be readable.');
        $emitted = [];
        while (($line = fgets($handle)) !== false) {
            if (preg_match('/^ID: ([0-9]+)\r?\n?$/D', $line, $match) === 1) {
                $emitted[] = (int) $match[1];
            }
        }
        fclose($handle);
        admin_log_export_load_check(
            $emitted === $expectedIds && !in_array($tailId, $emitted, true),
            'Artifact IDs must exactly match the snapshot and omit the higher tail.',
        );
        $artifactBytes = filesize((string) $descriptor['path']);
        admin_log_export_load_check(
            is_int($artifactBytes) && $artifactBytes > 0
                && $artifactBytes < ADMIN_LOG_EXPORT_LOAD_ARTIFACT_LIMIT_BYTES,
            'Routine artifact must remain under the production size ceiling.',
        );
        $segmentFiles = glob(
            $jobDirectory . DIRECTORY_SEPARATOR . 'segments'
                . DIRECTORY_SEPARATOR . '*',
        ) ?: [];
        $segmentCount = intdiv(
            count($segmentFiles),
            ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT,
        );
        admin_log_export_load_check(
            count($segmentFiles) % ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT === 0
                && count($segmentFiles)
                    <= ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS
                        * ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT
                && $segmentCount >= (int) ceil(
                    ADMIN_LOG_EXPORT_ROUTINE_ROWS
                        / ADMIN_LOG_EXPORT_JOB_BATCH_ROWS,
                )
                && $segmentCount <= ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS,
            'Routine segment inventory must honor per-segment row and global count limits.',
        );

        // Mutation follows the same persisted build boundary and must refuse publication.
        $pdo->beginTransaction();
        try {
            for ($index = 0; $index < ADMIN_LOG_EXPORT_ROUTINE_MUTATION_ROWS; $index++) {
                $insert->execute([$mutationEventKey, $mutationMessage, $now]);
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        $mutationIdsQuery = $pdo->prepare(
            'SELECT id FROM admin_logs WHERE event_key = ? AND message = ? ORDER BY id ASC',
        );
        $mutationIdsQuery->execute([$mutationEventKey, $mutationMessage]);
        $mutationIds = array_map('intval', $mutationIdsQuery->fetchAll(PDO::FETCH_COLUMN));
        admin_log_export_load_check(
            count($mutationIds) === ADMIN_LOG_EXPORT_ROUTINE_MUTATION_ROWS,
            'Mutation source rows must be committed exactly once.',
        );
        $mutationJob = \Gallery\Services\admin_log_export_job_create(
            ['category' => 'security', 'severities' => ['warning'], 'q' => $mutationMarker],
            ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID,
        );
        $mutationJobId = (string) ($mutationJob['id'] ?? '');
        $mutationFirst = \Gallery\Services\admin_log_export_job_process_one(
            $mutationJobId,
            microtime(true) + ADMIN_LOG_EXPORT_ROUTINE_INTERRUPT_SECONDS,
        );
        admin_log_export_load_check(
            ($mutationFirst['ok'] ?? false) === true
                && (int) ($mutationFirst['rows_written'] ?? 0) > 0
                && ($mutationFirst['done'] ?? false) !== true,
            'Mutation fixture must persist a resumable source segment first.',
        );
        $pdo->prepare('UPDATE admin_logs SET message = ? WHERE id = ?')
            ->execute(['Changed after routine snapshot ' . $mutationMarker, $mutationIds[0]]);
        $mutationResult = $mutationFirst;
        $opportunities = 0;
        while (($mutationResult['done'] ?? false) !== true
            && $opportunities < ADMIN_LOG_EXPORT_LOAD_MUTATION_ATTEMPTS
        ) {
            $sliceStarted = microtime(true);
            $mutationResult = \Gallery\Services\admin_log_export_job_process_one($mutationJobId);
            $elapsed = microtime(true) - $sliceStarted;
            $opportunities++;
            admin_log_export_load_check(
                $elapsed <= ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS
                    && $elapsed < ADMIN_LOG_EXPORT_LOAD_REQUEST_BUDGET_SECONDS,
                'Each mutation recovery opportunity must remain within request bounds.',
            );
        }
        $mutationStatus = \Gallery\Services\admin_log_export_job_status(
            $mutationJobId,
            ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID,
        );
        admin_log_export_load_check(
            ($mutationResult['done'] ?? false) === true
                && ($mutationStatus['status'] ?? '') === 'failed'
                && ($mutationStatus['error_code'] ?? '') === 'dataset_changed'
                && \Gallery\Services\admin_log_export_job_download_descriptor(
                    $mutationJobId,
                    ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID,
                ) === null,
            'A changed source fingerprint must fail closed without an artifact.',
        );
        echo 'PASS admin log export routine selected_rows='
            . ADMIN_LOG_EXPORT_ROUTINE_ROWS
            . ' mutation_rows=' . ADMIN_LOG_EXPORT_ROUTINE_MUTATION_ROWS
            . ' resumed_opportunities=' . $opportunities
            . ' artifact_bytes=' . $artifactBytes . "\n";
    } finally {
        $cleanup = $pdo->prepare('DELETE FROM admin_logs WHERE event_key IN (?, ?, ?)');
        $cleanup->execute([$eventKey, $decoyEventKey, $mutationEventKey]);
    }
}

$arguments = array_slice($argv, 1);
if ($arguments !== [] && $arguments !== ['--capacity']) {
    fwrite(STDERR, "Unknown argument. Use no arguments for the routine fixture or --capacity for the full fixture.\n");
    exit(2);
}
$capacityMode = $arguments === ['--capacity'];
if ($capacityMode && !in_array(getenv('PHP_GALLERY_AUDIT_CLASS'), [false, 'capacity'], true)) {
    fwrite(STDERR, "TXT export capacity is unavailable inside a routine audit child.\n");
    exit(2);
}

if (!getenv('GALLERY_WORKFLOW_FIXTURE') || !getenv('GALLERY_WORKFLOW_TOKEN')) {
    $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
    echo ($required ? 'BLOCKED' : 'SKIP')
        . " Admin log export load test requires the owned workflow fixture\n";
    exit($required ? 1 : 0);
}

$token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
$fixtureDirectory = validateFixture(
    (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
    $token,
);
$pdo = fixtureDatabase($fixtureDirectory, $token);
$testRoot = $fixtureDirectory . DIRECTORY_SEPARATOR . 'admin-log-export-load';
if (!mkdir($testRoot, 0700)) {
    throw new RuntimeException('Could not allocate private export load root.');
}
/**
 * Route export storage into the verified disposable load fixture.
 * Type: string. Units: absolute path. Scope: this load test process.
 * Consumers: production export storage path policy and fixture cleanup.
 * Rationale: all artifacts remain inside the owned disposable workflow tree.
 */
define('ADMIN_LOG_EXPORT_JOB_TEST_ROOT', $testRoot);
try {
    require $fixtureDirectory . '/app/bootstrap_full.php';
    require_once dirname(__DIR__) . '/app/models/admin_log_export_jobs.php';
    require_once dirname(__DIR__) . '/app/services/admin_log_export_jobs.php';
    $applicationPdo = \Gallery\Core\db();
    admin_log_export_load_check(
        $applicationPdo->query('SELECT DATABASE()')->fetchColumn()
            === $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'The export service must use the owned workflow database.',
    );

    if (!$capacityMode) {
        admin_log_export_load_run_routine($applicationPdo);
        return;
    }

    $marker = 'export-load-' . bin2hex(random_bytes(12));
    $eventKey = 'fixture.' . $marker;
    $secondaryEventKey = 'fixture.export-secondary-'
        . bin2hex(random_bytes(8));
    $message = 'Synthetic large export selection ' . $marker;
    $insert = $applicationPdo->prepare(
        'INSERT INTO admin_logs '
            . '(level, category, severity, event_key, message, created_at, '
            . 'status, status_updated_at) VALUES '
            . '(\'error\', \'security\', \'warning\', ?, ?, ?, \'todo\', NULL)',
    );
    $now = gmdate('Y-m-d H:i:s', time() - 86400);
    $applicationPdo->beginTransaction();
    try {
        for ($index = 0; $index < ADMIN_LOG_EXPORT_LOAD_ROWS; $index++) {
            $isSelected = $index < ADMIN_LOG_EXPORT_LOAD_GROUP_ROWS;
            $insert->execute([
                $isSelected ? $eventKey : $secondaryEventKey,
                $message,
                $now,
            ]);
            if (($index + 1) % ADMIN_LOG_EXPORT_LOAD_INSERT_BATCH === 0) {
                $applicationPdo->commit();
                if ($index + 1 < ADMIN_LOG_EXPORT_LOAD_ROWS) {
                    $applicationPdo->beginTransaction();
                }
            }
        }
        if ($applicationPdo->inTransaction()) {
            $applicationPdo->commit();
        }
    } catch (Throwable $exception) {
        if ($applicationPdo->inTransaction()) {
            $applicationPdo->rollBack();
        }
        throw $exception;
    }
    $expectedIdsStatement = $applicationPdo->prepare(
        'SELECT id FROM admin_logs WHERE message = ? ORDER BY id ASC',
    );
    $expectedIdsStatement->execute([$message]);
    $expectedIds = array_map(
        'intval',
        $expectedIdsStatement->fetchAll(PDO::FETCH_COLUMN),
    );
    admin_log_export_load_check(
        count($expectedIds) === ADMIN_LOG_EXPORT_LOAD_ROWS,
        'All synthetic history rows must match the export filter.',
    );
    $mainGroupCount = (int) $applicationPdo->query(
        'SELECT COUNT(*) FROM admin_logs WHERE event_key = '
            . $applicationPdo->quote($eventKey),
    )->fetchColumn();
    admin_log_export_load_check(
        $mainGroupCount === ADMIN_LOG_EXPORT_LOAD_GROUP_ROWS,
        'The dominant event group must retain its required exact size.',
    );
    $lastId = max($expectedIds);

    $startedAt = microtime(true);
    $job = \Gallery\Services\admin_log_export_job_create(
        ['category' => 'security', 'severities' => ['warning'], 'q' => $marker],
        ADMIN_LOG_EXPORT_LOAD_OWNER_ID,
    );
    $jobId = (string) ($job['id'] ?? '');
    $activeAdmissionRefused = false;
    try {
        \Gallery\Services\admin_log_export_job_create(
            ['category' => 'security', 'severities' => ['warning'], 'q' => $marker],
            ADMIN_LOG_EXPORT_LOAD_COMPETING_OWNER_ID,
        );
    } catch (RuntimeException $exception) {
        $activeAdmissionRefused = $exception->getMessage()
            === 'Another complete log export is active.';
    }
    admin_log_export_load_check(
        $activeAdmissionRefused,
        'Concurrent export admission must refuse a second active job.',
    );
    admin_log_export_load_check(
        (int) ($job['expected_rows'] ?? 0) === ADMIN_LOG_EXPORT_LOAD_ROWS,
        'The captured selection count must include all 200000 rows.',
    );
    admin_log_export_load_check(
        \Gallery\Services\admin_log_export_job_status(
            $jobId,
            ADMIN_LOG_EXPORT_LOAD_FOREIGN_OWNER_ID,
        ) === null,
        'Foreign administrators must not observe export job state.',
    );
    admin_log_export_load_check(
        \Gallery\Services\admin_log_export_job_download_descriptor(
            $jobId,
            ADMIN_LOG_EXPORT_LOAD_OWNER_ID,
        ) === null,
        'An incomplete export must not be downloadable.',
    );
    $jobDirectory = \Gallery\Services\admin_log_export_job_directory($jobId);
    $statePath = $jobDirectory . DIRECTORY_SEPARATOR . 'state.json';
    $state = json_decode((string) file_get_contents($statePath), true);
    admin_log_export_load_check(
        is_array($state) && (int) ($state['snapshot']['row_count'] ?? 0)
            === ADMIN_LOG_EXPORT_LOAD_ROWS,
        'The resumable checkpoint must retain the exact selection count.',
    );

    // One completed slice is the interruption boundary; the next call resumes it.
    $sqlBefore = admin_log_export_load_sql_status($applicationPdo);
    $sliceStarted = microtime(true);
    $firstSlice = \Gallery\Services\admin_log_export_job_process_one($jobId);
    $firstSliceSeconds = microtime(true) - $sliceStarted;
    admin_log_export_load_check(
        $firstSlice['ok'] === true && (int) ($firstSlice['rows_written'] ?? 0) > 0,
        'The first bounded slice must persist forward progress.',
    );
    admin_log_export_load_check(
        $firstSliceSeconds <= ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS,
        'One export work slice exceeded its safe request budget.',
    );
    $afterInterruption = json_decode((string) file_get_contents($statePath), true);
    admin_log_export_load_check(
        is_array($afterInterruption)
            && (int) ($afterInterruption['cursor_id'] ?? 0) > 0
            && (int) ($afterInterruption['written_rows'] ?? 0) > 0,
        'Interrupted work must leave a durable keyset checkpoint.',
    );

    // A later insert is outside the already captured high-water snapshot.
    $insert->execute([$eventKey, $message . ' concurrent-tail', $now]);
    $tailId = (int) $applicationPdo->lastInsertId();
    admin_log_export_load_check($tailId > $lastId, 'Tail row must have a higher ID.');

    $sliceCount = 1;
    $sliceDurations = [$firstSliceSeconds];
    $terminal = $firstSlice;
    while (($terminal['done'] ?? false) !== true) {
        $sliceStarted = microtime(true);
        $terminal = \Gallery\Services\admin_log_export_job_process_one($jobId);
        $elapsed = microtime(true) - $sliceStarted;
        $sliceDurations[] = $elapsed;
        $sliceCount++;
        admin_log_export_load_check(
            $elapsed < ADMIN_LOG_EXPORT_LOAD_REQUEST_BUDGET_SECONDS,
            'One continuation request exceeded the simulated 90-second limit.',
        );
        admin_log_export_load_check(
            $elapsed <= ADMIN_LOG_EXPORT_LOAD_SLICE_BOUND_SECONDS,
            'A resumed export slice exceeded its safe request budget.',
        );
        admin_log_export_load_check(
            $terminal['ok'] === true,
            'A valid resumed export slice must not fail.',
        );
    }
    $totalSeconds = microtime(true) - $startedAt;
    $sqlAfter = admin_log_export_load_sql_status($applicationPdo);
    $completed = \Gallery\Services\admin_log_export_job_status($jobId, 910001);
    admin_log_export_load_check(
        is_array($completed)
            && ($completed['status'] ?? '') === 'completed'
            && ($completed['download_ready'] ?? false) === true
            && (int) ($completed['written_rows'] ?? 0)
                === ADMIN_LOG_EXPORT_LOAD_ROWS,
        'Completed owner status must report all selected rows ready.',
    );
    $descriptor = \Gallery\Services\admin_log_export_job_download_descriptor(
        $jobId,
        910001,
    );
    admin_log_export_load_check(
        is_array($descriptor) && is_file((string) ($descriptor['path'] ?? '')),
        'Only the owner must receive an existing verified artifact.',
    );
    admin_log_export_load_check(
        \Gallery\Services\admin_log_export_job_download_descriptor(
            $jobId,
            ADMIN_LOG_EXPORT_LOAD_FOREIGN_OWNER_ID,
        ) === null,
        'A completed artifact must remain private to its owner.',
    );
    $artifactHandle = fopen((string) $descriptor['path'], 'rb');
    admin_log_export_load_check(
        is_resource($artifactHandle),
        'Verified artifact must be readable for exact ID validation.',
    );
    $emittedCount = 0;
    while (($line = fgets($artifactHandle)) !== false) {
        if (preg_match('/^ID: ([0-9]+)\r?\n?$/D', $line, $match) !== 1) {
            continue;
        }
        admin_log_export_load_check(
            (int) $match[1] === ($expectedIds[$emittedCount] ?? -1),
            'The completed artifact IDs must exactly match the captured dataset.',
        );
        $emittedCount++;
    }
    fclose($artifactHandle);
    admin_log_export_load_check(
        $emittedCount === ADMIN_LOG_EXPORT_LOAD_ROWS,
        'The completed artifact must emit each selected row exactly once.',
    );
    admin_log_export_load_check(
        $tailId > $lastId && !in_array($tailId, $expectedIds, true),
        'A concurrent higher ID must remain outside the captured selection.',
    );
    $segmentFiles = glob(
        $jobDirectory . DIRECTORY_SEPARATOR . 'segments'
            . DIRECTORY_SEPARATOR . '*',
    ) ?: [];
    $jobFiles = iterator_count(new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $jobDirectory,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ),
        RecursiveIteratorIterator::LEAVES_ONLY,
    ));
    $artifactBytes = filesize((string) $descriptor['path']);
    admin_log_export_load_check(
        is_int($artifactBytes) && $artifactBytes > 0
        && $artifactBytes < ADMIN_LOG_EXPORT_LOAD_ARTIFACT_LIMIT_BYTES,
        'The fixture artifact must remain within the declared 128 MiB cap.',
    );
    admin_log_export_load_check(
        count($segmentFiles) <= ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS
            * ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT,
        'Segment and manifest files exceeded the predictable bounded inventory.',
    );
    admin_log_export_load_check(
        intdiv(count($segmentFiles), ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT)
            <= ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS
            && intdiv(count($segmentFiles), ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT)
                >= (int) ceil(
                    ADMIN_LOG_EXPORT_LOAD_ROWS
                        / ADMIN_LOG_EXPORT_JOB_BATCH_ROWS,
                ),
        'The export must respect its maximum rows per segment.',
    );
    admin_log_export_load_check(
        $jobFiles <= ADMIN_LOG_EXPORT_JOB_MAX_SEGMENTS
            * ADMIN_LOG_EXPORT_LOAD_FILES_PER_SEGMENT
            + ADMIN_LOG_EXPORT_LOAD_JOB_FILE_OVERHEAD,
        'The export job file inventory exceeded its safe segment-based bound.',
    );

    $mutationMarker = 'export-mutation-' . bin2hex(random_bytes(12));
    $mutationEventKey = 'fixture.' . $mutationMarker;
    $mutationIds = [];
    $applicationPdo->beginTransaction();
    try {
        for ($index = 0; $index < ADMIN_LOG_EXPORT_LOAD_MUTATION_ROWS; $index++) {
            $insert->execute([
                $mutationEventKey,
                'Synthetic mutation selection ' . $mutationMarker,
                $now,
            ]);
            if ($index === 0) {
                $mutationIds[] = (int) $applicationPdo->lastInsertId();
            }
        }
        $applicationPdo->commit();
    } catch (Throwable $exception) {
        if ($applicationPdo->inTransaction()) {
            $applicationPdo->rollBack();
        }
        throw $exception;
    }
    $mutationJob = \Gallery\Services\admin_log_export_job_create(
        [
            'category' => 'security',
            'severities' => ['warning'],
            'q' => $mutationMarker,
        ],
        ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID,
    );
    $mutationJobId = (string) ($mutationJob['id'] ?? '');
    $mutationBuild = \Gallery\Services\admin_log_export_job_process_one(
        $mutationJobId,
    );
    $mutationBuiltState = json_decode(
        (string) file_get_contents(
            \Gallery\Services\admin_log_export_job_directory($mutationJobId)
                . DIRECTORY_SEPARATOR . 'state.json',
        ),
        true,
    );
    admin_log_export_load_check(
        ($mutationBuild['ok'] ?? false) === true
            && is_array($mutationBuiltState)
            && (int) ($mutationBuiltState['written_rows'] ?? 0) > 0
            && ($mutationBuiltState['status'] ?? '') !== 'completed',
        'The mutation fixture must first durably build its source segment.',
    );
    $applicationPdo->prepare(
        'UPDATE admin_logs SET message = ? WHERE id = ?',
    )->execute([
        'Changed after export snapshot ' . $mutationMarker,
        $mutationIds[0],
    ]);
    $mutationResult = ['done' => false];
    for (
        $attempt = 0;
        $attempt < ADMIN_LOG_EXPORT_LOAD_MUTATION_ATTEMPTS
            && ($mutationResult['done'] ?? false) !== true;
        $attempt++
    ) {
        $mutationResult = \Gallery\Services\admin_log_export_job_process_one(
            $mutationJobId,
        );
    }
    $mutationStatus = \Gallery\Services\admin_log_export_job_status(
        $mutationJobId,
        ADMIN_LOG_EXPORT_LOAD_MUTATION_OWNER_ID,
    );
    admin_log_export_load_check(
        ($mutationStatus['status'] ?? '') === 'failed'
            && ($mutationStatus['error_code'] ?? '') === 'dataset_changed',
        'A source mutation after snapshot must fail closed before download.',
    );
    $sessionWrites = max(
        0,
        $sqlAfter['Com_insert'] - $sqlBefore['Com_insert'],
    ) + max(
        0,
        $sqlAfter['Com_update'] - $sqlBefore['Com_update'],
    ) + max(
        0,
        $sqlAfter['Com_delete'] - $sqlBefore['Com_delete'],
    );
    echo 'PASS admin log export load historical_rows=' . ADMIN_LOG_EXPORT_LOAD_ROWS
        . ' selected_rows=' . ADMIN_LOG_EXPORT_LOAD_ROWS
        . ' group_rows=' . ADMIN_LOG_EXPORT_LOAD_GROUP_ROWS
        . ' slices=' . $sliceCount
        . ' max_slice_seconds=' . number_format(max($sliceDurations), 3)
        . ' total_seconds=' . number_format($totalSeconds, 3)
        . ' session_selects=' . max(0, $sqlAfter['Com_select'] - $sqlBefore['Com_select'])
        . ' session_writes=' . $sessionWrites
        . ' artifact_bytes=' . $artifactBytes
        . ' segment_files=' . count($segmentFiles)
        . ' job_files=' . $jobFiles . "\n";
    echo 'AUDIT_METRICS ' . json_encode([
        'verified_capacity_rows' => $emittedCount,
    ], JSON_THROW_ON_ERROR) . "\n";
} finally {
    try {
        $applicationPdo ??= null;
        if ($applicationPdo instanceof PDO && isset($eventKey)) {
            $cleanup = $applicationPdo->prepare(
                'DELETE FROM admin_logs WHERE event_key IN (?, ?, ?)',
            );
            $cleanup->execute([
                $eventKey,
                $secondaryEventKey ?? 'fixture.no-secondary-row',
                $mutationEventKey ?? 'fixture.no-mutation-row',
            ]);
        }
    } finally {
        admin_log_export_load_remove_tree($testRoot);
    }
}
