<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/maintenance_center_export_step.php
 * Module Type: Regression Fixture
 * Purpose: Run one selective Maintenance Center operation against the owned export fixture.
 * Responsibilities: Bootstrap one fresh request module, record deferred loads and report persisted results.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

require_once __DIR__ . '/gallery_workflow_safety.php';

use function Gallery\Services\maintenance_center_analysis_step;
use function Gallery\Services\maintenance_center_analyze_log_exports;
use function Gallery\Services\maintenance_center_execution_step;
use function Gallery\Services\maintenance_center_load_task_dependencies;
use function Gallery\Services\maintenance_center_start_analysis;
use function Gallery\Services\maintenance_center_start_execution;
use function GalleryWorkflow\check;
use function GalleryWorkflow\validateFixture;

$fixture = validateFixture(
    (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
    (string) getenv('GALLERY_WORKFLOW_TOKEN'),
);
$operation = $argv[1];
$actorId = (int) $argv[2];
$jobId = (int) $argv[3];
/**
 * Type: string. Units: absolute path. Scope: one isolated export step.
 * Consumers: export storage and scheduler marker policy.
 * Rationale: share the parent's disposable fixture and isolate the broken cache control.
 */
define(
    'ADMIN_LOG_EXPORT_JOB_TEST_ROOT',
    $fixture . '/admin-log-export-load'
        . ($operation === 'blocked-analysis' ? '/blocked-marker' : ''),
);

require $fixture . '/app/bootstrap.php';
$kernel = \Gallery\Core\cms_runtime_kernel();
$kernel->load('domain-admin-maintenance-center');
$scheduler = 'Gallery\Services\admin_log_export_jobs_scheduler_status';
$worker = 'Gallery\Services\admin_log_export_jobs_maintenance_run';
check(
    !function_exists($scheduler) && !function_exists($worker),
    'The passive Maintenance Center route module must leave the export owner unloaded.',
);

$loads = [];
/**
 * Record and load one reviewed runtime dependency within this process.
 *
 * @param string $module Module selected by the Maintenance Center task.
 * @return void Returns after the actual runtime kernel loads the module.
 */
$load = static function (string $module) use ($kernel, &$loads): void {
    $loads[] = $module;
    $kernel->load($module);
};

if ($operation === 'idle') {
    maintenance_center_load_task_dependencies('logs.export', 'analysis', $load);
    $result = maintenance_center_analyze_log_exports([]);
} elseif ($operation === 'foreign-execution') {
    $refused = false;
    try {
        maintenance_center_execution_step($jobId, $actorId, $load);
    } catch (RuntimeException $exception) {
        $refused = $exception->getMessage() === 'Maintenance Center job was not found.';
    }
    $result = ['refused' => $refused];
} else {
    $result = match ($operation) {
        'start' => maintenance_center_start_analysis($actorId),
        'analysis', 'blocked-analysis' => maintenance_center_analysis_step($jobId, $actorId, $load),
        'admit' => maintenance_center_start_execution($jobId, $actorId, ['logs.export']),
        'execute' => maintenance_center_execution_step($jobId, $actorId, $load),
        'status' => \Gallery\Services\maintenance_center_job_status($jobId, $actorId),
    };
    $row = \Gallery\Models\maintenance_center_model_job($result['id']);
    $result['state'] = \Gallery\Services\maintenance_center_json_decode($row['state_json']);
}
echo json_encode([
    'result' => $result,
    'loads' => $loads,
    'export_loaded' => function_exists($scheduler) && function_exists($worker),
], JSON_THROW_ON_ERROR);
