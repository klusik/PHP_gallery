<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/maintenance_center/analysis.php
 * Module Type: Service Part
 *
 * Purpose:
 *   Builds immutable, reviewable Maintenance Center plans using read-only analysis.
 *
 * Responsibilities:
 *   - Start and advance one persisted analysis job in bounded steps
 *   - Adapt existing maintenance owners to read-only plan summaries
 *   - Classify database physical work without executing ANALYZE/OPTIMIZE
 *   - Bind plans to application, schema, and registry revisions
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Loaded only by app/services/maintenance_center.php.
 *   - Analysis must never perform a mutation or write a subsystem report/cache.
 *
 * Last Updated:
 *   2026-09-20
 */

declare(strict_types=1);

namespace Gallery\Services;

use RuntimeException;
use Throwable;
use function Gallery\Core\now_sql;
use function Gallery\Core\pending_migrations_exist;
use function Gallery\Models\maintenance_center_model_create_job;
use function Gallery\Models\maintenance_center_model_finish_job;
use function Gallery\Models\maintenance_center_model_job;
use function Gallery\Models\maintenance_center_model_acquire_step_lock;
use function Gallery\Models\maintenance_center_model_acquire_analysis_start_lock
;
use function Gallery\Models\maintenance_center_model_release_step_lock;
use function Gallery\Models\maintenance_center_model_release_analysis_start_lock
;
use function Gallery\Models\maintenance_center_model_latest_unfinished_actor_job
;
use function Gallery\Models\maintenance_center_model_mutation_owner;
use function Gallery\Models\maintenance_center_model_schema_ready;
use function Gallery\Models\maintenance_center_model_schema_revision;
use function Gallery\Models\maintenance_center_model_update_job;

/**
 * Return whether a registry task's optional feature requirement is available.
 *
 * @param array{feature_requirement?:string|null} $task Registry task feature setting.
 * @return bool True when the requested condition is satisfied; false otherwise.
 */
function maintenance_center_task_feature_available(array $task): bool
{
    $feature = trim((string) ($task['feature_requirement'] ?? ''));
    if ($feature === '') {
        return true;
    }
    return (
        function_exists(__NAMESPACE__
            . '\\feature_capability_effective_enabled')
            && feature_capability_effective_enabled($feature)
    );
}

/** Return a compact read-only inventory suitable for bounded plan/state JSON.
 * @param array{tables?:array<string,array{engine?:string|null,estimated_rows?:int|string|null,data_bytes?:int|string|null,index_bytes?:int|string|null,total_bytes?:int|string|null,reclaimable_bytes_estimate?:int|string|null,category?:string|null,policy?:array{cleanup_mode?:string|null,physical_optimization?:string|null}}>} $inventory Database table inventory to compact for bounded plan state.
 * @return array{table_count:int,total_bytes:int,reclaimable_bytes_estimate:int,tables:array<string,array{table_name:string,engine:string,estimated_rows:int,data_bytes:int,index_bytes:int,total_bytes:int,reclaimable_bytes_estimate:int,category:string,cleanup_mode:string,physical_optimization:string}>} Compact table records and aggregate counts/bytes.
 */
function maintenance_center_compact_database_inventory(array $inventory): array
{
    $tables = [];
    $totalBytes = 0;
    $reclaimableBytes = 0;
    foreach ((array) ($inventory['tables'] ?? []) as $name => $table) {
        if (!is_array($table)) {
            continue;
        }
        $record = [
            'table_name' => (string) $name,
            'engine' => (string) ($table['engine'] ?? ''),
            'estimated_rows' => max(0, (int) ($table['estimated_rows'] ?? 0)),
            'data_bytes' => max(0, (int) ($table['data_bytes'] ?? 0)),
            'index_bytes' => max(0, (int) ($table['index_bytes'] ?? 0)),
            'total_bytes' => max(0, (int) ($table['total_bytes'] ?? 0)),
            'reclaimable_bytes_estimate' => max(
                0,
                (int) ($table['reclaimable_bytes_estimate'] ?? 0),
            ),
            'category' => (string) ($table['category'] ?? ''),
            'cleanup_mode' => (string) (
                $table['policy']['cleanup_mode'] ?? 'disabled'
            ),
            'physical_optimization' => (string) (
                $table['policy']['physical_optimization'] ?? 'manual'
            ),
        ];
        $totalBytes += $record['total_bytes'];
        $reclaimableBytes += $record['reclaimable_bytes_estimate'];
        $tables[(string) $name] = $record;
    }
    ksort($tables, SORT_NATURAL | SORT_FLAG_CASE);
    return [
        'table_count' => count($tables),
        'total_bytes' => $totalBytes,
        'reclaimable_bytes_estimate' => $reclaimableBytes,
        'tables' => $tables,
    ];
}

/** Return whether one compact inventory row is eligible for central physical maintenance.
 * @param array{table_name?:string,category?:string,physical_optimization?:string,engine?:string} $table Compact database table policy record.
 * @return bool True when the requested condition is satisfied; false otherwise.
 */
function maintenance_center_physical_table_allowed(array $table): bool
{
    $name = trim((string) ($table['table_name'] ?? ''));
    if ($name === '' || preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1) {
        return false;
    }
    if ((string) ($table['category'] ?? '') === 'unknown/unclassified') {
        return false;
    }
    if ((string) ($table['physical_optimization'] ?? 'manual') === 'disabled') {
        return false;
    }
    return in_array(
        strtoupper((string) ($table['engine'] ?? '')),
        ['INNODB', 'MYISAM', 'ARIA'],
        true,
    );
}

/**
 * Classify compact table inventory into bounded central physical-maintenance sets.
 *
 * @param array{tables?:array<string,array<string,mixed>>} $compactInventory Compact table inventory returned by read-only analysis.
 * @return array{eligible:array<string,array<string,mixed>>,eligible_count:int,recommended:array<string,array<string,mixed>>,recommended_count:int,analyze_candidates:array<string,array<string,mixed>>,analyze_candidate_count:int,large:array<string,array<string,mixed>>,large_count:int,blocked:list<string>,blocked_count:int,recommended_reclaimable_bytes:int,recommended_work_units:int} Classified physical-maintenance table sets and work totals.
 */
function maintenance_center_classify_physical_tables(array $compactInventory): array
{
    $eligible = [];
    $recommended = [];
    $large = [];
    $blocked = [];
    $analyzeCandidates = [];
    $units = 0;
    foreach ((array) ($compactInventory['tables'] ?? []) as $name => $table) {
        if (!is_array($table)) {
            continue;
        }
        $table['table_name'] = (string) $name;
        if (!maintenance_center_physical_table_allowed($table)) {
            $blocked[] = (string) $name;
            continue;
        }
        $bytes = max(0, (int) ($table['total_bytes'] ?? 0));
        $free = max(0, (int) ($table['reclaimable_bytes_estimate'] ?? 0));
        $isLarge = $bytes >= MAINTENANCE_CENTER_LARGE_TABLE_BYTES;
        $entry = $table
        + [
            'large' => $isLarge,
            'recommended' => false,
            'work_units' => max(1, min(
                300,
                (int) ceil(max(1, $bytes) / 1048576),
            )),
        ];
        if ($isLarge) {
            $large[(string) $name] = $entry;
            continue;
        }
        $eligible[(string) $name] = $entry;
        $ratioSignal = $bytes > 0 && ($free / $bytes) >= 0.05;
        if (
            $free >= MAINTENANCE_CENTER_RECOMMEND_RECLAIM_BYTES
            && (
                $ratioSignal
                || $free >= 8388608
            )
        ) {
            $entry['recommended'] = true;
            $recommended[(string) $name] = $entry;
            $eligible[(string) $name] = $entry;
            $units += $entry['work_units'];
        } elseif ((int) ($table['estimated_rows'] ?? 0) > 0) {
            $analyzeCandidates[(string) $name] = $entry;
        }
    }
    return [
        'eligible' => $eligible,
        'eligible_count' => count($eligible),
        'recommended' => $recommended,
        'recommended_count' => count($recommended),
        'analyze_candidates' => $analyzeCandidates,
        'analyze_candidate_count' => count($analyzeCandidates),
        'large' => $large,
        'large_count' => count($large),
        'blocked' => $blocked,
        'blocked_count' => count($blocked),
        'recommended_reclaimable_bytes' => array_sum(array_map(
            static fn(array $table): int => (int) (
                $table['reclaimable_bytes_estimate'] ?? 0
            ),
            $recommended,
        )),
        'recommended_work_units' => max(count($recommended), $units),
    ];
}

/** Start a new read-only analysis job, serializing actor-level replacement/create admission.
 * @param int $actorId Administrator account identifier.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_start_analysis(int $actorId): array
{
    if ($actorId <= 0) {
        throw new RuntimeException(
            'Maintenance Center requires an authenticated administrator.',
        );
    }
    if (!maintenance_center_model_acquire_analysis_start_lock($actorId)) {
        throw new RuntimeException(
            'A Maintenance Center analysis request is already starting for this administrator.',
        );
    }
    try {
        return maintenance_center_start_analysis_unlocked($actorId);
    } finally {
        maintenance_center_model_release_analysis_start_lock($actorId);
    }
}

/** Create/replace one read-only analysis job while the actor start lock is held.
 * @param int $actorId Administrator account identifier.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_start_analysis_unlocked(int $actorId): array
{
    if ($actorId <= 0) {
        throw new RuntimeException(
            'Maintenance Center requires an authenticated administrator.',
        );
    }
    if (!maintenance_center_model_schema_ready()) {
        throw new RuntimeException(
            'Maintenance Center storage is not installed. Apply pending database migrations first.',
        );
    }
    $owner = maintenance_center_model_mutation_owner();
    if (is_array($owner)) {
        throw new RuntimeException(
            'A central maintenance job is already running or paused. Resume or cancel it first.',
        );
    }

    $existing = maintenance_center_model_latest_unfinished_actor_job($actorId);
    if (is_array($existing)) {
        $status = (string) ($existing['status'] ?? '');
        if (in_array($status, ['running', 'paused'], true)) {
            throw new RuntimeException(
                'Your existing maintenance job must be resumed or cancelled first.',
            );
        }
        if (in_array($status, ['analyzing', 'ready'], true)) {
            $state = maintenance_center_json_decode(
                (string) ($existing['state_json'] ?? '{}'),
            );
            maintenance_center_activity(
                $state,
                'warning',
                maintenance_center_runtime_text(
                    'admin.maintenance_center.runtime.analysis_superseded',
                    'Analysis was superseded by a newer analysis request.',
                ),
            );
            maintenance_center_model_finish_job(
                (int) $existing['id'],
                $actorId,
                'cancelled',
                'superseded',
                maintenance_center_json_encode($state),
                (float) ($existing['progress_percent'] ?? 0),
                now_sql(),
                'superseded',
                'Replaced by a newer analysis.',
            );
        }
    }

    $order = maintenance_center_registry_order();
    $now = now_sql();
    $state = [
        'analysis_index' => 0,
        'analysis_order' => $order,
        'analysis_results' => [],
        'activity' => [],
        'warnings' => [],
        'errors' => [],
        'metrics' => [],
    ];
    maintenance_center_activity(
        $state,
        'info',
        maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.analysis_started',
            'Read-only maintenance analysis started.',
        ),
    );
    $jobId = maintenance_center_model_create_job([
        'actor_id' => $actorId,
        'status' => 'analyzing',
        'mode' => 'standard',
        'phase' => 'analyze',
        'state_json' => maintenance_center_json_encode($state),
        'app_version' => maintenance_center_app_version(),
        'schema_revision' => maintenance_center_model_schema_revision(),
        'registry_revision' => MAINTENANCE_CENTER_REGISTRY_REVISION,
        'progress_done' => 0,
        'progress_total' => count($order),
        'progress_percent' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    maintenance_center_log_lifecycle(
        'info',
        'maintenance_center.analysis_started',
        'Maintenance Center read-only analysis started.',
        $jobId,
        ['task_count' => count($order)],
    );
    return maintenance_center_job_status($jobId, $actorId);
}

/** Run exactly one read-only registry analysis task.
 * @param int $jobId Maintenance Center job identifier.
 * @param int $actorId Administrator account identifier.
 * @param callable|null $loadDependencies Optional callback that loads the modules required by the selected task.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analysis_step(
    int $jobId,
    int $actorId,
    ?callable $loadDependencies = null,
): array {
    if (!maintenance_center_model_acquire_step_lock($jobId)) {
        return maintenance_center_job_status($jobId, $actorId);
    }
    try {
        return maintenance_center_analysis_step_unlocked(
            $jobId,
            $actorId,
            $loadDependencies,
        );
    } finally {
        maintenance_center_model_release_step_lock($jobId);
    }
}

/** Run one analysis task while the per-job single-flight lock is held.
 * @param int $jobId Maintenance Center job identifier.
 * @param int $actorId Administrator account identifier.
 * @param callable|null $loadDependencies Optional callback that loads the modules required by the selected task.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analysis_step_unlocked(
    int $jobId,
    int $actorId,
    ?callable $loadDependencies = null,
): array {
    $row = maintenance_center_model_job($jobId);
    if (!is_array($row) || (int) ($row['actor_id'] ?? 0) !== $actorId) {
        throw new RuntimeException('Maintenance Center job was not found.');
    }
    if ((string) ($row['status'] ?? '') !== 'analyzing') {
        return maintenance_center_job_status($jobId, $actorId);
    }
    $state = maintenance_center_json_decode(
        (string) ($row['state_json'] ?? '{}'),
    );
    if (!empty($row['cancel_requested'])) {
        maintenance_center_activity(
            $state,
            'warning',
            maintenance_center_runtime_text(
                'admin.maintenance_center.runtime.analysis_cancelled',
                'Analysis cancelled before the next bounded step.',
            ),
        );
        maintenance_center_model_finish_job(
            $jobId,
            $actorId,
            'cancelled',
            'cancelled',
            maintenance_center_json_encode($state),
            (float) ($row['progress_percent'] ?? 0),
            now_sql(),
            'cancelled',
            'Cancelled by administrator.',
        );
        maintenance_center_log_lifecycle(
            'info',
            'maintenance_center.cancelled',
            'Maintenance Center analysis was cancelled.',
            $jobId,
        );
        return maintenance_center_job_status($jobId, $actorId);
    }

    $registry = maintenance_center_task_registry();
    $order = is_array($state['analysis_order'] ?? null)
        ? $state['analysis_order']
        : maintenance_center_registry_order($registry);
    $index = max(0, (int) ($state['analysis_index'] ?? 0));
    if (!isset($order[$index])) {
        return maintenance_center_finalize_analysis(
            $row,
            $state,
            $registry,
            $order,
        );
    }

    $key = (string) $order[$index];
    $task = $registry[$key] ?? null;
    if (!is_array($task)) {
        throw new RuntimeException(
            'Maintenance Center registry changed during analysis.',
        );
    }
    $analyzer = (string) ($task['analyzer'] ?? '');
    if ($analyzer === '' || !is_callable($analyzer)) {
        throw new RuntimeException(
            'Maintenance Center analyzer is unavailable for ' . $key . '.',
        );
    }

    $featureAvailable = maintenance_center_task_feature_available($task);
    try {
        maintenance_center_load_task_dependencies(
            $key,
            'analysis',
            $loadDependencies,
        );
        $result = $featureAvailable
            ? $analyzer([
                'job' => $row,
                'state' => $state,
                'results' => (array) ($state['analysis_results'] ?? []),
                'task' => $task,
            ])
            : [
                'available' => false,
                'reason' => 'feature_disabled',
                'has_work' => false,
                'work_units' => 0,
            ];
        if (!is_array($result)) {
            throw new RuntimeException(
                'Maintenance Center analyzer returned invalid data.',
            );
        }
    } catch (Throwable $exception) {
        $diagnostic = maintenance_center_exception_diagnostic($exception);
        $result = [
            'available' => false,
            'reason' => 'analysis_failed',
            'has_work' => false,
            'work_units' => 0,
            'warning' => maintenance_center_runtime_text(
                'admin.maintenance_center.runtime.analysis_subsystem_failed',
                'Analysis failed for this subsystem.',
            ),
        ];
        maintenance_center_warning(
            $state,
            'analysis.' . str_replace('.', '_', $key),
            maintenance_center_runtime_text(
                'admin.maintenance_center.runtime.analysis_task_failed',
                'Analysis failed for {task}; the task will not be runnable.',
                ['task' => $key],
            ),
        );
        if (!empty($task['required'])) {
            maintenance_center_error(
                $state,
                'analysis_required_failed',
                maintenance_center_runtime_text(
                    'admin.maintenance_center.runtime.analysis_required_failed',
                    'Required analysis failed for {task}.',
                    ['task' => $key],
                ),
            );
            maintenance_center_model_finish_job(
                $jobId,
                $actorId,
                'failed',
                'analysis_failed',
                maintenance_center_json_encode($state),
                (float) ($row['progress_percent'] ?? 0),
                now_sql(),
                'analysis_failed',
                maintenance_center_runtime_text(
                    'admin.maintenance_center.runtime.analysis_required_failed_generic',
                    'Required read-only analysis failed.',
                ),
            );
            maintenance_center_log_lifecycle(
                'error',
                'maintenance_center.failed',
                'Maintenance Center analysis failed.',
                $jobId,
                ['task' => $key] + $diagnostic,
            );
            return maintenance_center_job_status($jobId, $actorId);
        }
        maintenance_center_log_lifecycle(
            'warning',
            'maintenance_center.analysis_task_failed',
            'Optional Maintenance Center analysis task failed and was disabled.',
            $jobId,
            ['task' => $key] + $diagnostic,
        );
    }

    $state['analysis_results'][$key] = $result;
    $state['analysis_index'] = $index + 1;
    maintenance_center_activity(
        $state,
        'info',
        maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.analyzed_task',
            'Analyzed: {task}.',
            ['task' => $key],
        ),
        [
            'available' => !empty($result['available']),
            'work_units' => (int) ($result['work_units'] ?? 0),
        ],
    );
    $done = $index + 1;
    $total = max(1, count($order));
    $percent = maintenance_center_monotonic_percent(
        (float) ($row['progress_percent'] ?? 0),
        $done,
        $total,
    );
    maintenance_center_model_update_job($jobId, $actorId, [
        'state_json' => maintenance_center_json_encode($state),
        'progress_done' => $done,
        'progress_total' => $total,
        'progress_percent' => $percent,
        'updated_at' => now_sql(),
    ]);

    if ($done >= $total) {
        $row = maintenance_center_model_job($jobId) ?? $row;
        return maintenance_center_finalize_analysis(
            $row,
            $state,
            $registry,
            $order,
        );
    }
    return maintenance_center_job_status($jobId, $actorId);
}

/** Finalize accumulated read-only analysis into an immutable review plan.
 * @param array<string,mixed> $row Persisted maintenance job row.
 * @param array<string,mixed> $state Decoded mutable maintenance job state.
 * @param array<string,mixed> $registry Validated task registry keyed by stable task identifiers.
 * @param list<string> $order Dependency-ordered task identifiers.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_finalize_analysis(
    array $row,
    array $state,
    array $registry,
    array $order,
): array {
    $jobId = (int) ($row['id'] ?? 0);
    $actorId = (int) ($row['actor_id'] ?? 0);
    $results = (array) ($state['analysis_results'] ?? []);
    $tasks = [];
    $estimatedRows = 0;
    $estimatedBytes = 0;
    $selectedUnits = 0;
    foreach ($order as $key) {
        $task = $registry[$key];
        $analysis = is_array($results[$key] ?? null)
            ? $results[$key]
            : ['available' => false, 'reason' => 'not_analyzed'];
        $available =
            !array_key_exists('available', $analysis)
            || !empty($analysis['available']);
        $workUnits = max(
            (int) ($task['weight_floor'] ?? 1),
            (int) ($analysis['work_units'] ?? 0),
        );
        if (!$available) {
            $workUnits = 0;
        }
        $defaultSelected = $available && !empty($task['default_selected']);
        if ($defaultSelected) {
            $selectedUnits += $workUnits;
        }
        $estimatedRows += max(
            0,
            (int) (
                $analysis['affected_rows']
                ?? $analysis['eligible_rows']
                ?? 0
            ),
        );
        $estimatedBytes += max(
            0,
            (int) (
                $analysis['estimated_bytes']
                ?? $analysis['recommended_reclaimable_bytes']
                ?? 0
            ),
        );
        $tasks[] = [
            'key' => $key,
            'group' => (string) ($task['group'] ?? 'system'),
            'label_key' => (string) ($task['label_key'] ?? ''),
            'label' => (string) ($task['label'] ?? $key),
            'risk' => (string) ($task['risk'] ?? 'low'),
            'mutates' => !empty($task['mutates']),
            'resumable' => !empty($task['resumable']),
            'progress_unit' => (string) ($task['progress_unit'] ?? 'units'),
            'dependencies' => array_values(
                (array) ($task['dependencies'] ?? []),
            ),
            'required' => !empty($task['required']),
            'available' => $available,
            'default_selected' => $defaultSelected,
            'work_units' => $workUnits,
            'analysis' => $analysis,
        ];
    }
    $plan = [
        'version' => 1,
        'job_id' => $jobId,
        'created_at' => now_sql(),
        'read_only_analysis' => true,
        'app_version' => (string) (
            $row['app_version'] ?? maintenance_center_app_version()
        ),
        'schema_revision' => (string) (
            $row['schema_revision'] ?? maintenance_center_model_schema_revision()
        ),
        'registry_revision' => MAINTENANCE_CENTER_REGISTRY_REVISION,
        'estimated_affected_rows' => $estimatedRows,
        'estimated_reclaimable_bytes' => $estimatedBytes,
        'estimated_work_units' => $selectedUnits,
        'tasks' => $tasks,
        'warnings' => array_values((array) ($state['warnings'] ?? [])),
    ];
    $planJson = maintenance_center_json_encode($plan);
    $planHash = hash('sha256', $planJson);
    maintenance_center_assert_transition('analyzing', 'ready');
    $state['analysis_complete_at'] = now_sql();
    $state['plan_hash'] = $planHash;
    maintenance_center_activity(
        $state,
        'info',
        maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.analysis_completed',
            'Read-only analysis completed. Review the plan before execution.',
        ),
    );
    maintenance_center_model_update_job($jobId, $actorId, [
        'status' => 'ready',
        'phase' => 'review',
        'plan_json' => $planJson,
        'plan_hash' => $planHash,
        'state_json' => maintenance_center_json_encode($state),
        'progress_done' => 0,
        'progress_total' => $selectedUnits,
        'progress_percent' => 0,
        'updated_at' => now_sql(),
    ]);
    maintenance_center_log_lifecycle(
        'info',
        'maintenance_center.analysis_completed',
        'Maintenance Center read-only analysis completed.',
        $jobId,
        [
            'task_count' => count($tasks),
            'estimated_affected_rows' => $estimatedRows,
            'estimated_work_units' => $selectedUnits,
        ],
    );
    return maintenance_center_job_status($jobId, $actorId);
}

/** Read-only preflight analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_preflight(array $context): array
{
    $schemaRevision = maintenance_center_model_schema_revision();
    $owner = maintenance_center_model_mutation_owner();
    $pending = pending_migrations_exist();
    return [
        'available' =>
            maintenance_center_model_schema_ready()
                && $schemaRevision !== 'unknown'
                && !is_array($owner),
        'has_work' => false,
        'work_units' => 5,
        'maintenance_schema_ready' => maintenance_center_model_schema_ready(),
        'schema_revision' => $schemaRevision,
        'pending_migrations' => $pending,
        'central_mutation_owner' => is_array($owner)
            ? (int) ($owner['id'] ?? 0)
            : 0,
        'warning' => $pending
            ? maintenance_center_runtime_text(
                'admin.maintenance_center.runtime.pending_migrations',
                'Pending application migrations were detected. They will not be applied by Maintenance Center.',
            )
            : '',
    ];
}

/** Read-only interrupted Trash analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_trash_reconcile(array $context): array
{
    $summary = gallery_trash_summary();
    $available = !empty($summary['available']);
    $count =
        max(0, (int) ($summary['transitional_count'] ?? 0))
        + max(0, (int) ($summary['problem_count'] ?? 0));
    return [
        'available' => $available,
        'has_work' => $count > 0,
        'affected_rows' => $count,
        'work_units' => max(1, $count),
        'summary' => $summary,
    ];
}

/** Read-only telemetry analyzer owned by telemetry services/models.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_telemetry(array $context): array
{
    $analysis = telemetry_maintenance_analysis();
    return $analysis
        + [
            'affected_rows' => max(0, (int) ($analysis['eligible_rows'] ?? 0)),
            'work_units' => max(2, min(
                200,
                max(0, (int) ($analysis['eligible_rows'] ?? 0))
                    + (max(0, (int) ($analysis['rollup_days'] ?? 0)) * 4),
            )),
        ];
}

/** Read-only Admin log archival analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_logs(array $context): array
{
    $analysis = admin_log_archive_maintenance_analysis();
    return $analysis
        + [
            'affected_rows' => max(0, (int) ($analysis['eligible_rows'] ?? 0)),
            'work_units' => max(
                1,
                max(0, (int) ($analysis['eligible_days'] ?? 0)) * 4,
            ),
        ];
}

/** Read-only observation of resumable complete Admin log export work.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Safe marker-based work estimate.
 */
function maintenance_center_analyze_log_exports(array $context): array
{
    $receipt = \Gallery\Services\admin_log_export_jobs_scheduler_status();
    $active = !empty($receipt['enabled']);
    return [
        'available' => true,
        'has_work' => $active,
        'affected_rows' => $active ? 1 : 0,
        'estimated_bytes' => 0,
        'work_units' => $active ? 1 : 0,
        'summary' => ['active' => $active],
    ];
}

/**
 * Read-only normal Trash retention analyzer.
 *
 * @param array<string,mixed> $context Shared analyzer context required by the
 *     registry contract; this calculation reads the current Trash summary.
 * @return array{available:bool,has_work:bool,affected_rows:int,estimated_bytes:int,work_units:int,summary:array{available:bool,count:int,trashed_count:int,broken_count:int,transitional_count:int,problem_count:int,purgeable_count:int,active_count:int,bytes:int,expired:int,next_purge_at:string}} Current Trash availability, expired-row work estimate, and the complete read-only summary.
 */
function maintenance_center_analyze_trash_retention(array $context): array
{
    $summary = gallery_trash_summary();
    $available = !empty($summary['available']);
    $expired = max(0, (int) ($summary['expired'] ?? 0));
    return [
        'available' => $available,
        'has_work' => $expired > 0,
        'affected_rows' => $expired,
        'estimated_bytes' => $expired > 0
            ? max(0, (int) ($summary['bytes'] ?? 0))
            : 0,
        'work_units' => max(1, $expired),
        'summary' => $summary,
    ];
}

/** Read-only security cleanup analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_security(array $context): array
{
    $schema = schema_inspection_feature('maintenance_center.security_cleanup', [
        schema_inspection_table('viewer_accounts'),
        schema_inspection_table('viewer_sessions'),
        schema_inspection_table('viewer_rate_limits'),
    ]);
    $available =
        schema_inspection_is_available($schema)
        || schema_inspection_is_missing($schema);
    return [
        'available' => $available,
        'has_work' => true,
        'work_units' => 8,
        'candidate_count_known' => false,
        'note' => maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.security_note',
            'Existing security owners re-check expiry and schema preconditions immediately before each bounded cleanup slice.',
        ),
    ];
}

/**
 * Report existing owner policy and committed updater GC evidence without a tree scan.
 * @param array<string,mixed> $context Unused shared Maintenance Center analyzer context.
 * @return array{available:bool,has_work:bool,work_units:int,candidate_count_known:bool,note:string} Safe analysis note; unknown candidate counts are never represented as zero.
 */
function maintenance_center_analyze_downloads(array $context): array
{
    $note = maintenance_center_runtime_text(
        'admin.maintenance_center.runtime.cache_note',
        'Bounded cache owners determine safe expired/stale entries again at execution time.',
    );
    $gc = application_update_cache_cleanup_status();
    $lifecycle = cache_lifecycle_status();
    $note .= ' '
    . maintenance_center_runtime_text(
        'admin.cache_lifecycle.analysis',
        'Lifecycle preview {phase}: {bytes} observed bytes, {eligible} eligible bytes; partial: {partial}. Active leases and recovery references are revalidated at execution.',
        [
            'phase' => $lifecycle['phase'],
            'bytes' => $lifecycle['bytes'],
            'eligible' => $lifecycle['candidate_bytes'],
            'partial' => $lifecycle['partial'] ? '1' : '0',
        ],
    );
    $note .= ' '
    . maintenance_center_runtime_text(
        'admin.maintenance_center.runtime.updater_gc_note',
        'Updater GC has reclaimed {bytes} bytes. Queue present: {pending}; blocked: {blocked}. Queue size is not yet measured.',
        [
            'bytes' => $gc['bytes_reclaimed'],
            'pending' => $gc['pending'] ? '1' : '0',
            'blocked' => $gc['blocked'] ? '1' : '0',
        ],
    );
    return [
        'available' => true,
        'has_work' => true,
        'work_units' => 10,
        'candidate_count_known' => false,
        'note' => $note,
    ];
}

/** Read-only thumbnail metadata orphan analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_thumbnail_metadata(array $context): array
{
    $analysis = site_maintenance_thumbnail_orphan_analysis();
    $count = max(0, (int) ($analysis['total'] ?? 0));
    return $analysis
        + [
            'has_work' => $count > 0,
            'affected_rows' => $count,
            'work_units' => max(1, $count),
        ];
}

/** Determine whether expensive deep thumbnail verification is justified.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_media_deep(array $context): array
{
    $summary = cached_thumbnail_maintenance_summary_if_available(null, 1000);
    $recommended =
        !empty($summary['images_with_missing'])
        || !empty($summary['missing_variants'])
        || !empty($summary['limited']);
    return [
        'available' => true,
        'has_work' => $recommended,
        'recommended' => $recommended,
        'default_selected' => false,
        'work_units' => $recommended
            ? max(20, (int) ($summary['images_scanned'] ?? 0))
            : 20,
        'sample' => [
            'images_scanned' => max(0, (int) ($summary['images_scanned'] ?? 0)),
            'images_with_missing' => max(
                0,
                (int) ($summary['images_with_missing'] ?? 0),
            ),
            'missing_variants' => max(
                0,
                (int) ($summary['missing_variants'] ?? 0),
            ),
            'limited' => !empty($summary['limited']),
        ],
        'note' => maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.deep_media_note',
            'This central option performs a bounded full verification only; regeneration remains an explicit targeted thumbnail repair workflow.',
        ),
    ];
}

/** Read-only database logical cleanup analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_database_logical(array $context): array
{
    $inventory = database_maintenance_schema_inventory();
    $rules = array_values(array_filter(
        database_maintenance_cleanup_rules($inventory),
        static fn(array $rule): bool => (
            !empty($rule['automatic'])
            && (string) ($rule['confidence'] ?? '') === 'high'
        ),
    ));
    $candidates = database_maintenance_inspect_cleanup_candidates($rules);
    $count = array_sum(array_map(static fn(array $candidate): int => max(
        0,
        (int) ($candidate['candidate_count'] ?? 0),
    ), $candidates));
    return [
        'available' => true,
        'has_work' => $count > 0,
        'affected_rows' => $count,
        'work_units' => max(4, min(300, $count + (count($rules) * 2))),
        'rule_count' => count($rules),
        'candidates' => array_map(static fn(array $candidate): array => [
            'key' => (string) ($candidate['key'] ?? ''),
            'table_name' => (string) ($candidate['table_name'] ?? ''),
            'candidate_count' => max(
                0,
                (int) ($candidate['candidate_count'] ?? 0),
            ),
            'inspection_error' => (string) (
                $candidate['inspection_error'] ?? ''
            ),
        ], $candidates),
    ];
}

/** Read-only Maintenance Center history policy analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_history(array $context): array
{
    return [
        'available' => true,
        'has_work' => true,
        'work_units' => 2,
        'retention_days' => MAINTENANCE_CENTER_HISTORY_RETENTION_DAYS,
    ];
}

/**
 * Read-only database inventory and physical eligibility analyzer.
 *
 * @param array<string,mixed> $context Shared analyzer context required by the
 *     registry contract; this calculation queries the current database inventory.
 * @return array{available:true,has_work:true,work_units:int,table_count:int,total_bytes:int,reclaimable_bytes_estimate:int,physical:array{eligible:array<string,array<string,mixed>>,eligible_count:int,recommended:array<string,array<string,mixed>>,recommended_count:int,analyze_candidates:array<string,array<string,mixed>>,analyze_candidate_count:int,large:array<string,array<string,mixed>>,large_count:int,blocked:list<string>,blocked_count:int,recommended_reclaimable_bytes:int,recommended_work_units:int}} Current compact schema totals with physically classified table sets and estimates.
 */
function maintenance_center_analyze_database_inventory(array $context): array
{
    $inventory = database_maintenance_schema_inventory();
    $compact = maintenance_center_compact_database_inventory($inventory);
    $physical = maintenance_center_classify_physical_tables($compact);
    return [
        'available' => true,
        'has_work' => true,
        'work_units' => max(3, (int) ($compact['table_count'] ?? 0)),
        'table_count' => (int) ($compact['table_count'] ?? 0),
        'total_bytes' => (int) ($compact['total_bytes'] ?? 0),
        'reclaimable_bytes_estimate' => (int) (
            $compact['reclaimable_bytes_estimate'] ?? 0
        ),
        'physical' => $physical,
    ];
}

/** Read-only ANALYZE plan analyzer derived from the central physical classification.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_database_analyze(array $context): array
{
    $inventoryResult = (array) (
        $context['results']['database.inventory'] ?? []
    );
    $physical = (array) ($inventoryResult['physical'] ?? []);
    $count = max(0, (int) ($physical['analyze_candidate_count'] ?? 0));
    return [
        'available' => !empty($inventoryResult['available']),
        'has_work' => $count > 0,
        'table_count' => $count,
        'work_units' => max(1, $count * 2),
        'tables' => array_keys((array) ($physical['analyze_candidates'] ?? [])),
    ];
}

/** Read-only OPTIMIZE plan analyzer derived from the central physical classification.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_database_optimize(array $context): array
{
    $inventoryResult = (array) (
        $context['results']['database.inventory'] ?? []
    );
    $physical = (array) ($inventoryResult['physical'] ?? []);
    $count = max(0, (int) ($physical['recommended_count'] ?? 0));
    return [
        'available' => !empty($inventoryResult['available']),
        'has_work' => $count > 0,
        'table_count' => $count,
        'work_units' => max(
            1,
            (int) ($physical['recommended_work_units'] ?? $count),
        ),
        'recommended_tables' => array_keys(
            (array) ($physical['recommended'] ?? []),
        ),
        'eligible_tables' => array_keys((array) ($physical['eligible'] ?? [])),
        'large_tables' => array_keys((array) ($physical['large'] ?? [])),
        'recommended_reclaimable_bytes' => max(
            0,
            (int) ($physical['recommended_reclaimable_bytes'] ?? 0),
        ),
        'full_optimization_available' => !empty($physical['eligible']),
    ];
}

/**
 * Offer music relocation and bounded orphan cleanup without scanning files.
 * @param array{task:array{mutates:bool}} $context Shared analyzer context;
 *     task metadata is supplied by the registry and is not inspected here.
 * @return array{available:bool,has_work:bool,work_units:int,
 *     candidate_count_known:bool,note:string} Readiness and an explicit
 *     unknown source count; unavailable schema never authorizes a move.
 */
function maintenance_center_analyze_music_repository(array $context): array
{
    $status = music_repository_schema_status();
    return [
        'available' => $status['state'] === 'available',
        'has_work' => true,
        'work_units' => MAINTENANCE_CENTER_MUSIC_WEIGHT,
        'candidate_count_known' => false,
        'note' => maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.music_repository_note',
            'Move existing gallery audio to the shared music repository. '
                . 'Playlists, permissions and song identities remain unchanged. '
                . 'One original is verified per step; this task runs only '
                . 'when selected. Afterwards, bounded cleanup removes catalog '
                . 'records without gallery use or repository assets; dirty '
                . 'sources and registered originals stay protected.',
        ),
    ];
}

/** Inspect readiness for optional gallery media-count projections.
 * @param array<string,mixed> $context Shared analyzer context; unused because
 *     only the named presentation schema capability is inspected.
 * @return array{available:bool,has_work:bool,work_units:int,
 *     candidate_count_known:bool,note:string} Read-only capability status
 *     and bounded-work guidance; source galleries are not scanned here.
 */
function maintenance_center_analyze_attachment_usage(array $context): array
{
    $status = presentation_gallery_attachment_usage_schema_status();
    return [
        'available' => $status['state'] === 'available',
        'has_work' => true,
        'work_units' => MAINTENANCE_CENTER_ATTACHMENT_USAGE_WEIGHT,
        'candidate_count_known' => false,
        'note' => maintenance_center_runtime_text(
            'admin.maintenance_center.runtime.attachment_usage_note',
            'Reconcile optional public PDF and music counts in bounded steps. '
                . 'Each step checks up to 25 galleries and hashes at most one '
                . 'legacy OFP candidate up to 25 MiB. Missing or dirty '
                . 'projections stay omitted; originals remain authoritative.',
        ),
    ];
}

/** Read-only final verification analyzer.
 * @param array<string,mixed> $context Shared task context containing prior analysis results and job state.
 * @return array<string,mixed> Structured result for this operation following the Maintenance Center state or plan contract.
 */
function maintenance_center_analyze_verify(array $context): array
{
    return [
        'available' => true,
        'has_work' => true,
        'work_units' => 10,
        'checks' => [
            'schema_revision',
            'maintenance_lock',
            'database_inventory',
            'subsystem_postconditions',
        ],
    ];
}
