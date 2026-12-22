<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_incident_test.php
 * Module Type: Regression Test
 * Purpose:
 *   Verify bounded, recoverable operational incident aggregation.
 * Responsibilities:
 *   - Exercise production-volume observations and real receipt writes
 *   - Verify contended and interrupted checkpoint behavior
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use Gallery\Services\AdminLogIncidents;

require_once dirname(__DIR__) . '/app/services/log_incidents.php';
require_once __DIR__ . '/support/gallery_workflow_safety.php';

/**
 * Type: int. Units: occurrences. Scope: one synthetic authentication burst.
 * Consumers: incident stress loop and exact request-local assertion.
 * Rationale: exercise more occurrences than the production incident.
 */
const INCIDENT_FIXTURE_OCCURRENCES = 200000;

/**
 * Type: int. Units: bytes. Scope: memory growth over a repeated event.
 * Consumers: process-local stress assertion.
 * Rationale: allow negligible allocator variation while detecting a per-event buffer.
 */
const INCIDENT_FIXTURE_MEMORY_BUDGET = 2 * 1024 * 1024;

/**
 * Type: int. Units: bytes. Scope: active slot checkpoint and its temporary state.
 * Consumers: persisted diagnostic state assertion.
 * Rationale: keep every record well inside the production four KiB cap.
 */
const INCIDENT_FIXTURE_STATE_BUDGET = 4096;

/**
 * Type: int. Units: seconds. Scope: a synthetic maintenance tick.
 * Consumers: cooldown and report publication assertions.
 * Rationale: advance past both the checkpoint and active receipt intervals.
 */
const INCIDENT_FIXTURE_ELAPSED_SECONDS = 301;

/**
 * Report fixture failure at the assertion source.
 * @param bool $condition Assertion outcome.
 * @param string $message Explanation with fixture-authored data only.
 * @return void Returns on success and throws on failure.
 */
function incident_fixture_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$directory = sys_get_temp_dir() . '/gallery-incident-test-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
$mysql = getenv('GALLERY_WORKFLOW_FIXTURE') !== false;
if ($mysql) {
    $pdo = GalleryWorkflow\fixtureDatabase(
        (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
        (string) getenv('GALLERY_WORKFLOW_TOKEN'),
    );
    $pdo->exec('CREATE TEMPORARY TABLE incident_fixture (state VARCHAR(20), occurrences INT)');
} else {
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE incident_fixture (state TEXT, occurrences INT)');
}
$insert = $pdo->prepare('INSERT INTO incident_fixture (state, occurrences) VALUES (?, ?)');
$writes = 0;
$reporter = static function (array $state) use ($insert, &$writes): bool {
    $insert->execute([$state['state'], $state['occurrences']]);
    $writes++;
    return true;
};
$event = 'auth.schema_inspection_unavailable';
$scope = 'default';
$path = $directory . '/' . $event . '-' . $scope . '.json';
$incidents = new AdminLogIncidents($directory, $reporter);

try {
    $startMemory = memory_get_usage();
    for ($i = 0; $i < INCIDENT_FIXTURE_OCCURRENCES; $i++) {
        $incidents->observe($event, 'schema_unknown', [
            'sqlstate' => 'HY000', 'driver_code' => 2002,
            'cookie' => 'FIXTURE_CREDENTIAL_SHOULD_BE_REMOVED',
        ], 'warning', $scope);
    }
    incident_fixture_assert($writes === 0 && !is_file($path), 'Buffering performed persistent writes.');
    $incidents->checkpoint();
    $state = $incidents->snapshots()[0] ?? [];
    $size = filesize($path);
    $memory = memory_get_usage() - $startMemory;
    incident_fixture_assert($writes === 1, 'Expected exactly one successful SQL insert.');
    incident_fixture_assert($state['occurrences'] === INCIDENT_FIXTURE_OCCURRENCES, 'Request-local occurrences were lost.');
    incident_fixture_assert($state['state'] === 'active', 'A failure must remain active until confirmed recovery.');
    incident_fixture_assert($size <= INCIDENT_FIXTURE_STATE_BUDGET, 'Checkpoint exceeds the configured budget.');
    incident_fixture_assert($memory <= INCIDENT_FIXTURE_MEMORY_BUDGET, 'Repeated events exceed the memory budget.');
    incident_fixture_assert($state['diagnostics'] === [
        'sqlstate' => 'HY000', 'driver_code' => 2002,
    ], 'Checkpoint admitted unapproved diagnostics.');

    $sameWindow = time();
    for ($i = 0; $i < INCIDENT_FIXTURE_OCCURRENCES; $i++) {
        // Simulate fresh request-local buffers and stat caches within one window.
        clearstatcache(true, $path);
        $sampleRequest = new AdminLogIncidents($directory, $reporter);
        $sampleRequest->observe($event, 'schema_unknown', [], 'warning', $scope);
        $sampleRequest->checkpoint($sameWindow);
    }
    incident_fixture_assert($writes === 1, 'Cross-request sampling amplified receipt writes.');
    incident_fixture_assert($incidents->snapshots()[0]['occurrences'] === INCIDENT_FIXTURE_OCCURRENCES, 'Skipped sample windows were presented as exact counts.');

    $otherWorker = new AdminLogIncidents($directory, $reporter);
    incident_fixture_assert($incidents->probe($event, $scope), 'First live recovery probe refused.');
    incident_fixture_assert(!$otherWorker->probe($event, $scope), 'Probe cooldown did not coordinate across workers.');
    $otherWorker->observe($event, 'schema_unknown', [], 'warning', $scope);
    $otherWorker->checkpoint();
    incident_fixture_assert($writes === 1, 'A cooldown observation should not issue SQL.');

    // Simulate a process interrupted after staging a temporary checkpoint.
    file_put_contents($path . '.tmp', '{"state":"recovered"}');
    $lock = fopen($path . '.lock', 'c');
    incident_fixture_assert(flock($lock, LOCK_EX | LOCK_NB), 'Fixture could not hold the incumbent lock.');
    $otherWorker->recover($event, $scope);
    incident_fixture_assert($incidents->snapshots()[0]['state'] === 'active', 'A busy slot or incomplete write fabricated recovery.');
    fclose($lock);

    $otherWorker->recover($event, $scope);
    incident_fixture_assert($incidents->snapshots()[0]['state'] === 'recovered', 'Fresh evidence did not recover an active incident.');
    incident_fixture_assert($incidents->probe($event, $scope), 'Confirmed recovery should immediately admit live validation.');
    incident_fixture_assert(!is_file($path . '.tmp'), 'An atomic checkpoint left stale scratch storage.');

    $incidents->observe($event, 'schema_unknown', [], 'warning', $scope);
    $incidents->checkpoint(time() + INCIDENT_FIXTURE_ELAPSED_SECONDS);
    incident_fixture_assert($writes === 2, 'A new incident outside the report window did not emit exactly one receipt.');
    $recurrence = $incidents->snapshots()[0];
    incident_fixture_assert($recurrence['state'] === 'active' && $recurrence['occurrences'] === 1, 'Recurrence reused closed incident counts.');
    incident_fixture_assert($recurrence['fingerprint'] === $state['fingerprint'], 'Incident grouping fingerprint changed.');
    $failureAttempts = 0;
    $retry = new AdminLogIncidents(
        $directory,
        static function (array $state) use (&$failureAttempts, $reporter): bool {
            $failureAttempts++;
            return $failureAttempts > 1 && $reporter($state);
        },
    );
    $retryEvent = 'telemetry.database_observer_flush_failed';
    $retry->observe($retryEvent, 'write_failed_connection', [], 'warning', $scope);
    $retry->checkpoint();
    $retry->flush();
    incident_fixture_assert($failureAttempts === 1 && $writes === 2, 'Failed receipt immediately retried.');
    $retry->flush(time() + INCIDENT_FIXTURE_ELAPSED_SECONDS);
    $retry->flush(time() + 2 * INCIDENT_FIXTURE_ELAPSED_SECONDS);
    incident_fixture_assert($failureAttempts === 2 && $writes === 3, 'Lost receipt was not recovered exactly once after confirmation.');

    $failureEvent = 'telemetry.ingest_failed';
    $incidents->observe($failureEvent, 'write_failed', [], 'warning', 'client');
    $incidents->observe($failureEvent, 'write_failed', [], 'warning', 'server');
    $incidents->observe('thumbnail_warmup.busy', 'busy', ['batch_count' => 3], 'info', 'default');
    $incidents->checkpoint();
    $incidents->recover($failureEvent, 'client');
    $collection = [];
    $expectedBusy = false;
    foreach ($incidents->snapshots() as $incident) {
        if ($incident['event_key'] === $failureEvent) {
            $collection[$incident['scope']] = $incident['state'];
        }
        if ($incident['event_key'] === 'thumbnail_warmup.busy') {
            $expectedBusy = $incident['state'] === 'observed';
        }
    }
    incident_fixture_assert(
        ($collection['client'] ?? '') === 'recovered' && ($collection['server'] ?? '') === 'active' && $expectedBusy,
        'Recovery must be producer-specific and busy warmup attempts must be expected observations.',
    );

    $persisted = (int) $pdo->query('SELECT COUNT(*) FROM incident_fixture')->fetchColumn();
    incident_fixture_assert($persisted === $writes, 'SQL receipt count differs from successful inserts.');

    echo sprintf(
        "Incident regression passed (%s). Burst: %d observations, 1 SQL insert. Same-window requests: %d, 0 additional inserts. Total fixture inserts: %d. Checkpoint: %d bytes. Memory growth: %d bytes.\n",
        $mysql ? 'MariaDB/MySQL' : 'SQLite',
        INCIDENT_FIXTURE_OCCURRENCES,
        INCIDENT_FIXTURE_OCCURRENCES,
        $persisted,
        $size,
        $memory,
    );
} finally {
    foreach (glob($directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($directory);
}
