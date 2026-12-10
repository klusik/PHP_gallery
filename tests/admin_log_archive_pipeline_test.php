<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_log_archive_pipeline_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Checks segmented archive fingerprints, caps, and deterministic recovery cleanup.
 *
 * Responsibilities:
 *   - Verify fingerprints track persisted row fields but ignore joined usernames
 *   - Exercise repeated interrupted-work reconciliation without a database
 *   - Confirm scratch and uncommitted outputs do not accumulate across retries
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in this repository)
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/models/admin_log_archive_jobs.php';
require_once __DIR__ . '/../app/helpers_runtime.php';
require_once __DIR__ . '/../app/services/admin_log_archive_jobs.php';

use function Gallery\Models\admin_log_archive_job_row_fingerprint;

/**
 * Throw when one focused segmented-archive contract assertion fails.
 * @param bool $condition Whether the checked invariant holds.
 * @param string $label Failure message for the invariant.
 * @return void Returns normally when the invariant holds; otherwise throws.
 */
function assert_admin_log_archive_pipeline(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$row = [
    'id' => 42,
    'user_id' => 7,
    'level' => 'warning',
    'event_key' => 'auth.schema_inspection_unavailable',
    'message' => 'fixture',
    'context_json' => '{"attempt":1}',
    'created_at' => '2020-06-05 12:00:00',
    'status' => 'todo',
    'category' => 'auth',
    'status_updated_at' => null,
    'resolved_at' => null,
    'resolution_note' => null,
    'subject_type' => null,
    'subject_id' => null,
    'request_id' => null,
    'route_name' => null,
    'fingerprint' => null,
    'http_method' => null,
    'is_ajax' => 0,
    'severity' => 'warning',
    'username' => 'operator',
];
$fingerprint = admin_log_archive_job_row_fingerprint($row);
assert_admin_log_archive_pipeline(
    preg_match('/^[a-f0-9]{64}$/D', $fingerprint) === 1,
    'Segment row fingerprints must be SHA-256 digests.',
);
$row['username'] = 'renamed operator';
assert_admin_log_archive_pipeline(
    hash_equals($fingerprint, admin_log_archive_job_row_fingerprint($row)),
    'Joined usernames must not invalidate an archived database row.',
);
$row['message'] = 'changed after export';
assert_admin_log_archive_pipeline(
    !hash_equals($fingerprint, admin_log_archive_job_row_fingerprint($row)),
    'A changed persisted field must invalidate segment cleanup.',
);
assert_admin_log_archive_pipeline(
    Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES === 134217728
        && Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_SCRATCH_BYTES === 8388608
        && Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_ROWS === 500
        && Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_ROW_BYTES === 1048576
        && Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENTS === 4096,
    'Segmented archives must retain their documented hard size and row caps.',
);

$workspace = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . 'gallery-archive-reconcile-' . bin2hex(random_bytes(6));
$firstWorkspace = $workspace . '-first-checkpoint';
if (!mkdir($workspace, 0700) || !is_dir($workspace)) {
    throw new RuntimeException('Unable to create the disposable archive recovery fixture.');
}
if (!mkdir($firstWorkspace, 0700) || !is_dir($firstWorkspace)) {
    rmdir($workspace);
    throw new RuntimeException('Unable to create the first-checkpoint recovery fixture.');
}
$checkpoint = "{\"format\":\"php-gallery-admin-log-segments-v1\",\"segments\":[]}\n";
file_put_contents($workspace . DIRECTORY_SEPARATOR . '.worker.lock', '');
file_put_contents($workspace . DIRECTORY_SEPARATOR . 'checkpoint.json', $checkpoint);
$boundedJson = $workspace . DIRECTORY_SEPARATOR . 'bounded.json';
file_put_contents($boundedJson, '{"ok":true}');
assert_admin_log_archive_pipeline(
    Gallery\Services\admin_log_archive_job_read_json_file($boundedJson, 64) === ['ok' => true],
    'Bounded job JSON reads must accept valid content under the byte limit.',
);
file_put_contents($boundedJson, str_repeat('x', 65));
assert_admin_log_archive_pipeline(
    Gallery\Services\admin_log_archive_job_read_json_file($boundedJson, 64) === [],
    'Bounded job JSON reads must reject content over the byte limit.',
);
file_put_contents($boundedJson, '{"ok":true}');
$boundedSymlink = $workspace . DIRECTORY_SEPARATOR . 'bounded-link.json';
if (@symlink($boundedJson, $boundedSymlink)) {
    assert_admin_log_archive_pipeline(
        Gallery\Services\admin_log_archive_job_read_json_file($boundedSymlink, 64) === [],
        'Bounded job JSON reads must reject symlinked state files.',
    );
    unlink($boundedSymlink);
}
unlink($boundedJson);
$state = ['phase' => 'writing', 'segments' => [], 'confirmed_rows' => 0];
$baselineBytes = strlen($checkpoint);
$peakBytes = $baselineBytes;
$attemptedFailures = 0;
$enospcAttempts = 0;
$failureKinds = [
    'serialization' => '.segment-000001.json.tmp',
    'html_write' => '.segment-000001.html.tmp',
    'compression' => '.segment-000001.zip.tmp',
    'verification' => '.segment-000001.zip.tmp',
    'libzip_scratch' => '.segment-000001.zip.tmp.s6vc0a.part',
    'hard_kill_after_close' => 'segment-000001.zip',
];
try {
    $firstSnapshot = [
        'date' => '2020-06-05',
        'period_start' => '2020-06-05 00:00:00',
        'period_end' => '2020-06-06 00:00:00',
        'row_count' => 4,
        'first_log_id' => 10,
        'last_log_id' => 13,
        'first_created_at' => '2020-06-05 00:01:00',
        'last_created_at' => '2020-06-05 23:59:00',
    ];
    $firstState = [
        'format' => 'php-gallery-admin-log-segments-v1',
        'date' => $firstSnapshot['date'],
        'phase' => 'writing',
        'snapshot' => $firstSnapshot,
        'cursor_id' => 9,
        'confirmed_rows' => 0,
        'segments' => [],
    ];
    $firstTemp = $firstWorkspace . DIRECTORY_SEPARATOR . '.checkpoint.tmp';
    file_put_contents($firstTemp, json_encode($firstState, JSON_UNESCAPED_SLASHES));
    $firstRecovery = Gallery\Services\admin_log_archive_job_recover_first_checkpoint($firstWorkspace, $firstSnapshot);
    assert_admin_log_archive_pipeline(
        !empty($firstRecovery['ok']) && !empty($firstRecovery['recovered'])
            && Gallery\Services\admin_log_archive_job_read_state($firstWorkspace)['snapshot'] === $firstSnapshot,
        'A complete atomic-rename-pending first checkpoint must resume without requerying rows.',
    );
    unlink($firstWorkspace . DIRECTORY_SEPARATOR . 'checkpoint.json');
    file_put_contents($firstTemp, '{"format":');
    $partialRecovery = Gallery\Services\admin_log_archive_job_recover_first_checkpoint($firstWorkspace, $firstSnapshot);
    assert_admin_log_archive_pipeline(
        !empty($partialRecovery['ok']) && empty($partialRecovery['recovered']) && !file_exists($firstTemp),
        'A partial metadata-only first checkpoint must be safely discarded before fresh admission.',
    );
    $hardlinkSource = $firstWorkspace . DIRECTORY_SEPARATOR . 'outside-owner';
    file_put_contents($hardlinkSource, 'owned elsewhere');
    if (@link($hardlinkSource, $firstTemp)) {
        $hardlinkRecovery = Gallery\Services\admin_log_archive_job_recover_first_checkpoint($firstWorkspace, $firstSnapshot);
        assert_admin_log_archive_pipeline(
            empty($hardlinkRecovery['ok']) && is_file($firstTemp) && is_file($hardlinkSource),
            'First-checkpoint recovery must reject hardlinked scratch instead of unlinking another owner\'s data.',
        );
        unlink($firstTemp);
    }
    unlink($hardlinkSource);
    $symlinkTarget = $firstWorkspace . DIRECTORY_SEPARATOR . 'outside-target';
    file_put_contents($symlinkTarget, 'target');
    if (@symlink($symlinkTarget, $firstTemp)) {
        $symlinkRecovery = Gallery\Services\admin_log_archive_job_recover_first_checkpoint($firstWorkspace, $firstSnapshot);
        assert_admin_log_archive_pipeline(
            empty($symlinkRecovery['ok']) && is_link($firstTemp) && is_file($symlinkTarget),
            'First-checkpoint recovery must reject symlinked scratch without touching its target.',
        );
        unlink($firstTemp);
    }
    unlink($symlinkTarget);
    $verifiedPrefix = $firstWorkspace . DIRECTORY_SEPARATOR . 'segment-000001.zip';
    file_put_contents($verifiedPrefix, 'verified prefix bytes');
    $corruptSegment = $firstWorkspace . DIRECTORY_SEPARATOR . 'segment-000002.zip';
    file_put_contents($corruptSegment, 'corrupt committed segment');
    $corruptSegmentThree = $firstWorkspace . DIRECTORY_SEPARATOR . 'segment-000003.zip';
    file_put_contents($corruptSegmentThree, 'corrupt later segment');
    $corruptState = [
        'format' => 'php-gallery-admin-log-segments-v1',
        'date' => $firstSnapshot['date'],
        'phase' => 'verifying',
        'snapshot' => $firstSnapshot,
        'cursor_id' => 13,
        'confirmed_rows' => 4,
        'verify_cursor' => 1,
        'verified_rows' => 1,
        'verified_first_id' => 10,
        'verified_last_id' => 10,
        'segments' => [
            [
                'file' => 'segment-000001.zip',
                'row_count' => 1,
                'first_log_id' => 10,
                'last_log_id' => 10,
                'bytes' => filesize($verifiedPrefix),
            ],
            [
                'file' => 'segment-000002.zip',
                'row_count' => 2,
                'first_log_id' => 11,
                'last_log_id' => 12,
                'bytes' => filesize($corruptSegment),
            ],
            [
                'file' => 'segment-000003.zip',
                'row_count' => 1,
                'first_log_id' => 13,
                'last_log_id' => 13,
                'bytes' => filesize($corruptSegmentThree),
            ],
        ],
    ];
    Gallery\Services\admin_log_archive_job_write_state($firstWorkspace, $corruptState);
    $repair = Gallery\Services\admin_log_archive_job_repair_unverified_suffix($firstWorkspace, $corruptState);
    $resumedState = Gallery\Services\admin_log_archive_job_read_state($firstWorkspace);
    assert_admin_log_archive_pipeline(
        !empty($repair['ok']) && (int) $repair['removed_files'] === 2
            && $resumedState['phase'] === 'writing'
            && count($resumedState['segments']) === 1
            && $resumedState['segments'][0]['file'] === 'segment-000001.zip'
            && (int) $resumedState['confirmed_rows'] === 1
            && (int) $resumedState['cursor_id'] === 10
            && is_file($verifiedPrefix)
            && !file_exists($corruptSegment)
            && !file_exists($corruptSegmentThree),
        'A corrupted unverified segment must be discarded and resume from the durable confirmed prefix.',
    );
    if (class_exists(ZipArchive::class)) {
        $validJsonl = json_encode(['id' => 10], JSON_UNESCAPED_SLASHES) . "\n";
        $validHtml = '<!doctype html><meta charset="utf-8"><p>fixture</p>';
        $validManifest = [
            'format' => 'php-gallery-admin-log-segment-v1',
            'date' => $firstSnapshot['date'],
            'segment' => 'segment-000001',
            'row_count' => 1,
            'first_log_id' => 10,
            'last_log_id' => 10,
            'sha256' => [
                'logs.jsonl' => hash('sha256', $validJsonl),
                'report.html' => hash('sha256', $validHtml),
            ],
            'rows' => [[
                'id' => 10,
                'fingerprint' => str_repeat('a', 64),
            ]],
        ];
        $validZipPath = $firstWorkspace . DIRECTORY_SEPARATOR . 'valid-segment.zip';
        $zip = new ZipArchive();
        if ($zip->open($validZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true
            || !$zip->addFromString('logs.jsonl', $validJsonl)
            || !$zip->addFromString('report.html', $validHtml)
            || !$zip->addFromString('segment.json', json_encode($validManifest, JSON_UNESCAPED_SLASHES))
            || !$zip->close()) {
            throw new RuntimeException('Unable to build a verified segment acceptance fixture.');
        }
        assert_admin_log_archive_pipeline(
            !empty(Gallery\Services\admin_log_archive_job_verify_segment($validZipPath)['ok']),
            'A compressed segment with matching rows and hashes must verify successfully.',
        );
    }
    assert_admin_log_archive_pipeline(
        !function_exists('Gallery\\Core\\db'),
        'Interrupted-work reconciliation must not initialize or write to the database.',
    );
    $reclaimedAttemptBytes = 0;
    for ($attempt = 0; $attempt < 1000; $attempt++) {
        $kind = array_keys($failureKinds)[$attempt % count($failureKinds)];
        $name = $failureKinds[$kind];
        $path = $workspace . DIRECTORY_SEPARATOR . $name;
        $partial = "partial fixture bytes for " . $kind;
        if ($kind === 'hard_kill_after_close' && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true
                || !$zip->addFromString('partial-member.txt', $partial)
                || !$zip->close()) {
                throw new RuntimeException('Unable to build the pre-checkpoint ZIP fixture.');
            }
            $partial = file_get_contents($path);
        } elseif ($kind === 'verification' && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true
                || !$zip->addFromString('segment.json', '{"format":"broken"}')
                || !$zip->close()) {
                throw new RuntimeException('Unable to build the corrupt verification fixture.');
            }
            assert_admin_log_archive_pipeline(
                empty(Gallery\Services\admin_log_archive_job_verify_segment($path)['ok']),
                'Corrupt segment verification fixtures must be rejected.',
            );
            $partial = file_get_contents($path);
        } else {
            file_put_contents($path, $partial);
            if ($kind === 'compression') {
                assert_admin_log_archive_pipeline(
                    empty(Gallery\Services\admin_log_archive_job_verify_segment($path)['ok']),
                    'Incomplete ZIP output must be rejected before publication.',
                );
            }
        }
        if (!is_string($partial)) {
            throw new RuntimeException('Unable to read the interrupted artifact fixture.');
        }
        if ($kind === 'html_write') {
            $scratch = fopen($path, 'r+b');
            assert_admin_log_archive_pipeline(
                is_resource($scratch) && ftruncate(
                    $scratch,
                    Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_SEGMENT_SOURCE_BYTES,
                ),
                'The fixture must represent a large interrupted HTML work file.',
            );
            fclose($scratch);
        }
        clearstatcache(true, $path);
        $scratchBytes = (int) filesize($path);
        $peakBytes = max($peakBytes, $baselineBytes + $scratchBytes);
        $attemptedFailures++;
        $result = Gallery\Services\admin_log_archive_job_reconcile_workspace($workspace, $state);
        assert_admin_log_archive_pipeline(
            !empty($result['ok']) && (int) $result['removed_files'] === 1,
            'Every known interrupted-work artifact must be removed before retry.',
        );
        assert_admin_log_archive_pipeline(
            (int) $result['removed_bytes'] === $scratchBytes,
            'Recovery must report the bytes actually reclaimed from its controlled fixture.',
        );
        $reclaimedAttemptBytes += (int) $result['removed_bytes'];
        assert_admin_log_archive_pipeline(
            file_get_contents($workspace . DIRECTORY_SEPARATOR . 'checkpoint.json') === $checkpoint,
            'Recovery must preserve the last confirmed job checkpoint.',
        );
        $entries = array_values(array_diff(scandir($workspace) ?: [], ['.', '..']));
        sort($entries);
        assert_admin_log_archive_pipeline(
            $entries === ['.worker.lock', 'checkpoint.json']
                && (int) $result['active_bytes'] === $baselineBytes,
            'Repeated controlled failures must leave no orphan artifacts or growing workspace.',
        );
        if ($kind === 'html_write') {
            $hasFullDevice = is_writable('/dev/full');
            $full = @fopen($hasFullDevice ? '/dev/full' : __FILE__, $hasFullDevice ? 'wb' : 'rb');
            assert_admin_log_archive_pipeline(
                is_resource($full),
                'The fixture needs an ENOSPC or a read-only stream.',
            );
            assert_admin_log_archive_pipeline(
                !Gallery\Services\admin_log_archive_job_write_all($full, str_repeat('x', 8192)),
                'ENOSPC and refused writes must leave the checkpoint intact.',
            );
            if ($hasFullDevice) {
                $enospcAttempts++;
                $healthyScratchPath = $workspace
                    . DIRECTORY_SEPARATOR . '.segment-000001.json.tmp';
                $healthyScratchBytes = 'healthy retry after simulated ENOSPC';
                $healthyScratch = fopen($healthyScratchPath, 'wb');
                assert_admin_log_archive_pipeline(
                    is_resource($healthyScratch)
                        && Gallery\Services\admin_log_archive_job_write_all(
                            $healthyScratch,
                            $healthyScratchBytes,
                        ),
                    'A healthy scratch write must succeed after simulated ENOSPC.',
                );
                fclose($healthyScratch);
                assert_admin_log_archive_pipeline(
                    file_get_contents($healthyScratchPath) === $healthyScratchBytes,
                    'The healthy retry sink must retain its exact payload before reconciliation.',
                );
                $healthyRecovery = Gallery\Services\admin_log_archive_job_reconcile_workspace(
                    $workspace,
                    $state,
                );
                $healthyEntries = array_values(
                    array_diff(scandir($workspace) ?: [], ['.', '..']),
                );
                sort($healthyEntries);
                assert_admin_log_archive_pipeline(
                    !empty($healthyRecovery['ok'])
                        && (int) ($healthyRecovery['removed_files'] ?? 0) === 1
                        && (int) ($healthyRecovery['removed_bytes'] ?? 0)
                            === strlen($healthyScratchBytes)
                        && file_get_contents(
                            $workspace . DIRECTORY_SEPARATOR . 'checkpoint.json',
                        ) === $checkpoint
                        && $healthyEntries === ['.worker.lock', 'checkpoint.json'],
                    'Healthy retry reconciliation must preserve the checkpoint and leave no extra artifact.',
                );
            }
            fclose($full);
        }
    }
    assert_admin_log_archive_pipeline(
        !function_exists('Gallery\\Core\\db'),
        'All controlled pre-publication failures must leave the database untouched.',
    );
    assert_admin_log_archive_pipeline(
        $attemptedFailures === 1000 && (!is_writable('/dev/full') || $enospcAttempts > 0)
            && $peakBytes < Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES
            && $reclaimedAttemptBytes > Gallery\Services\ADMIN_LOG_ARCHIVE_JOB_MAX_BYTES,
        'The recovery fixture must complete exactly 1,000 failure attempts and exercise refused writes.',
    );
    echo 'PASS archive pipeline recovery: attempts=' . $attemptedFailures
        . ' enospc_attempts=' . $enospcAttempts
        . ' peak_bytes=' . $peakBytes
        . ' reclaimed_attempt_bytes=' . $reclaimedAttemptBytes
        . ' final_bytes=' . $baselineBytes . PHP_EOL;
} finally {
    foreach (glob($workspace . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
    foreach (glob($workspace . DIRECTORY_SEPARATOR . '.*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
    rmdir($workspace);
    foreach (glob($firstWorkspace . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
    foreach (glob($firstWorkspace . DIRECTORY_SEPARATOR . '.*') ?: [] as $path) {
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }
    rmdir($firstWorkspace);
}
