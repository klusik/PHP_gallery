<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/maintenance_center_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects the central Maintenance Center orchestration and safety contracts.
 *
 * Responsibilities:
 *   - Validate the canonical task registry, ordering, and state machine
 *   - Protect optional-task selection and server-authoritative dependency expansion
 *   - Verify read-only analysis and one-table-per-step physical DB boundaries
 *   - Verify activity records across persisted execution and recovery checkpoints
 *   - Protect persisted resume, lock, HTTP, UI, translation, and migration contracts
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - The job checkpoint and physical DB boundaries use deterministic fixture data.
 *   - Real physical table rebuild behavior remains environment-dependent and is not claimed here.
 */

declare(strict_types=1);

namespace Gallery\Services {
    /** Supply bounded orphan cleanup results without a live database.
     * @return array{removed:int,has_more:bool} Fixture-owned cleanup outcome.
     */
    function music_catalog_prune_unbacked_songs(): array
    {
        $GLOBALS['maintenance_music_prune_calls'] =
            ($GLOBALS['maintenance_music_prune_calls'] ?? 0) + 1;
        return $GLOBALS['maintenance_music_prune_result'];
    }

    /**
     * Supply one controlled source outcome to the real maintenance executor.
     * @param array{gallery_id:int,track_id:string}|null $cursor Last durable
     *     source key, or null for the initial scan.
     * @return array{cursor:?array{gallery_id:int,track_id:string},moved:int,
     *     bytes:int,complete:bool,error:?array{gallery_id:int,track_id:string,
     *     code:string}} Fixture-owned source result without filesystem writes.
     */
    function gallery_music_migrate_repository(?array $cursor = null): array
    {
        $GLOBALS['maintenance_music_calls'][] = $cursor;
        return $GLOBALS['maintenance_music_result'];
    }

    /** Return a controlled schema capability to the actual usage analyzer.
     * @return array{state:string,feature:string,requirements:list<array{state:string,
     *     object_type:string,table:string,object:string,error_code:string,
     *     diagnostic:string}>} Fixture-owned schema status without database access.
     */
    function presentation_gallery_attachment_usage_schema_status(): array
    {
        $GLOBALS['maintenance_attachment_usage_schema_calls'] =
            ($GLOBALS['maintenance_attachment_usage_schema_calls'] ?? 0) + 1;
        return $GLOBALS['maintenance_attachment_usage_schema'];
    }

    /** Supply one controlled worker slice to the actual task executor.
     * @param array{cursor_gallery_id:int,scanned:int,ready:int,failed:int} $state
     *     Last cumulative worker checkpoint.
     * @return array{done:bool,cursor_gallery_id:int,scanned:int,ready:int,failed:int}
     *     Fixture-owned result for exactly one worker slice.
     */
    function gallery_attachment_usage_reconcile_batch(array $state): array
    {
        $GLOBALS['maintenance_attachment_usage_calls'][] = $state;
        $result = array_shift(
            $GLOBALS['maintenance_attachment_usage_results'],
        );
        if (!is_array($result)) {
            throw new \RuntimeException(
                'Attachment usage fixture has no remaining worker result.',
            );
        }
        return $result;
    }

    /** Supply the fixture's current feature state to execution admission.
     * @param string $key Capability requested by the maintenance registry.
     * @return bool True while the fixture leaves the capability enabled.
     */
    function feature_capability_effective_enabled(string $key): bool
    {
        return $key !== ($GLOBALS['maintenance_disabled_capability'] ?? null);
    }

    /** Interpolate the English message and allow one deliberately blank result.
     * @param string $key Translation key selected by the real task.
     * @param string $fallback English text supplied by that task.
     * @param array<string,string|int|float> $parameters Placeholder replacements.
     * @return string Fixture text or blank for the configured activity key.
     */
    function t(string $key, string $fallback, array $parameters = []): string
    {
        if ($key === ($GLOBALS['maintenance_blank_activity_key'] ?? null)) {
            return '';
        }
        foreach ($parameters as $name => $value) {
            $fallback = str_replace('{' . $name . '}', (string) $value, $fallback);
        }
        return $fallback;
    }

    /** Supply a deterministic inventory to the real physical-task adapters.
     * @return array{tables:array<string,array{engine:string,estimated_rows:int,total_bytes:int,reclaimable_bytes_estimate:int}>}
     *     Fixture tables with stable sizes and free-space evidence.
     */
    function database_maintenance_schema_inventory(): array
    {
        return ['tables' => $GLOBALS['maintenance_inventory_tables']];
    }

    /** Capture the durable cursor visible at the physical database boundary.
     * @param 'ANALYZE'|'OPTIMIZE' $operation Physical statement selected by execution.
     * @param list<string> $tables Server-authorized targets for this slice.
     * @return array{ok:bool,failed_table_count:int} Controlled physical outcome.
     */
    function maintenance_center_test_physical_result(
        string $operation,
        array $tables,
    ): array {
        $state = maintenance_center_json_decode(
            $GLOBALS['maintenance_center_checkpoint_row']['state_json'],
        );
        $inflight = $state['execution']['atomic_inflight'];
        $GLOBALS['maintenance_physical_attempts'][] = [$operation, $tables];
        $key = 'database.' . strtolower($operation);
        $taskState = $state['execution']['task_states'][$key];
        \maintenance_center_test_assert(
            $inflight['operation'] === $operation
                && [$inflight['table']] === $tables
                && $taskState['tables'][$taskState['cursor'] - 1] === $inflight['table'],
            'The selected table and advanced cursor must be durable before physical work.',
        );
        $failed = $inflight['table'] === ($GLOBALS['maintenance_failed_table'] ?? null);
        return ['ok' => !$failed, 'failed_table_count' => (int) $failed];
    }

    /** Exercise the ANALYZE owner boundary without issuing a database statement.
     * @param list<string> $selectedTables Server-authorized ANALYZE targets.
     * @return array{ok:bool,failed_table_count:int} Controlled statement outcome.
     */
    function database_maintenance_analyze_tables(array $selectedTables): array
    {
        return maintenance_center_test_physical_result('ANALYZE', $selectedTables);
    }

    /** Exercise the OPTIMIZE owner boundary without issuing a database statement.
     * @param list<string> $selectedTables Server-authorized OPTIMIZE targets.
     * @return array{ok:bool,failed_table_count:int} Controlled statement outcome.
     */
    function database_maintenance_optimize_tables(array $selectedTables): array
    {
        return maintenance_center_test_physical_result('OPTIMIZE', $selectedTables);
    }
}

namespace {
    require_once __DIR__ . '/support/maintenance_center_checkpoint_fixture.php';
    require_once __DIR__ . '/support/php_source.php';

    use function Gallery\Models\maintenance_center_model_schema_revision;
    use function Gallery\Services\maintenance_center_app_version;
    use function Gallery\Services\maintenance_center_exception_diagnostic;
    use function Gallery\Services\maintenance_center_execution_step_unlocked;
    use function Gallery\Services\maintenance_center_expand_selection;
    use function Gallery\Services\maintenance_center_json_decode;
    use function Gallery\Services\maintenance_center_json_encode;
    use function Gallery\Services\maintenance_center_monotonic_percent;
    use function Gallery\Services\maintenance_center_run_download_cleanup_operation
    ;
    use function Gallery\Services\maintenance_center_registry_order;
    use function Gallery\Services\maintenance_center_task_registry;
    use function Gallery\Services\maintenance_center_task_runtime_modules;
    use function Gallery\Services\maintenance_center_transition_allowed;
    use const Gallery\Services\MAINTENANCE_CENTER_RECOMMEND_RECLAIM_BYTES;
    use const Gallery\Services\MAINTENANCE_CENTER_REGISTRY_REVISION;

    /**
     * Throw when one Maintenance Center regression contract fails.
     *
     * @param bool $condition Whether the asserted contract holds.
     * @param string $label Failure description included in the exception.
     * @return void Returns normally only when the condition is true.
     */
    function maintenance_center_test_assert(
        bool $condition,
        string $label,
    ): void {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    /**
     * Read one repository source file or fail the regression test.
     *
     * @param string $root Repository root directory.
     * @param string $relativePath Source path relative to the repository root.
     * @return string Complete source contents for the requested file.
     */
    function maintenance_center_test_source(
        string $root,
        string $relativePath,
    ): string {
        $source = @file_get_contents($root . '/' . ltrim($relativePath, '/'));
        if (!is_string($source)) {
            throw new RuntimeException(
                'Maintenance Center test could not read ' . $relativePath . '.',
            );
        }
        return $source;
    }

    /** Seed a running job with a fresh immutable plan and durable checkpoint.
     * @param list<string> $selected Task keys in the approved execution order.
     * @param array<string,array{tables:list<string>,cursor:int}> $taskStates
     *     Optional resumed physical task checkpoint.
     * @param array{operation:string,table:string,started_at:string}|null $inflight
     *     Optional atomic attempt whose outcome was lost.
     * @return void Seeds the isolated job row consumed by the real execution step.
     */
    function maintenance_center_test_seed_job(
        array $selected,
        array $taskStates = [],
        ?array $inflight = null,
    ): void {
        $appVersion = maintenance_center_app_version();
        $schemaRevision = maintenance_center_model_schema_revision();
        // Two work units make the halfway checkpoint observable for two tables.
        $workUnits = 2;
        $plan = maintenance_center_json_encode([
            'app_version' => $appVersion,
            'schema_revision' => $schemaRevision,
            'registry_revision' => MAINTENANCE_CENTER_REGISTRY_REVISION,
            'tasks' => array_map(
                static fn(string $key): array => [
                    'key' => $key,
                    'available' => true,
                    'work_units' => $workUnits,
                ],
                $selected,
            ),
        ]);
        $GLOBALS['maintenance_center_checkpoint_row'] = [
            'id' => 1,
            'actor_id' => 2,
            'status' => 'running',
            'lock_key' => 'central',
            'app_version' => $appVersion,
            'schema_revision' => $schemaRevision,
            'registry_revision' => MAINTENANCE_CENTER_REGISTRY_REVISION,
            'plan_json' => $plan,
            'plan_hash' => hash('sha256', $plan),
            'state_json' => maintenance_center_json_encode([
                'execution' => [
                    'selected_tasks' => $selected,
                    'task_states' => $taskStates,
                    'atomic_inflight' => $inflight,
                ],
            ]),
            'progress_total' => $workUnits * count($selected),
            'progress_percent' => 0.0,
        ];
        $GLOBALS['maintenance_physical_attempts'] = [];
    }

    /** Execute and read the serialized checkpoint through the fixture model.
     * @return array{status:string,progress_done:int,progress_total:int,progress_percent:float,task_index:int,activity:list<array{at:string,level:string,message:string,context:array<string,string>}>,warnings:list<array{code:string,message:string}>,report:array{tables_analyzed?:list<string>,tables_optimized?:list<string>,...},...}
     *     Actual status with the activity persisted by the production service.
     */
    function maintenance_center_test_step_job(): array
    {
        $row = $GLOBALS['maintenance_center_checkpoint_row'];
        $status = maintenance_center_execution_step_unlocked(
            $row['id'],
            $row['actor_id'],
        );
        $persisted = maintenance_center_json_decode(
            $GLOBALS['maintenance_center_checkpoint_row']['state_json'],
        );
        maintenance_center_test_assert(
            $status['activity'] === $persisted['activity']
                && $status['progress_percent'] >= $row['progress_percent'],
            'Step status must show the saved activity and monotonic progress.',
        );
        return $status;
    }

    $root = dirname(__DIR__);
    require_once $root . '/app/services/maintenance_center.php';

    /** Set the allocated size of each table in the physical-maintenance fixture.
     * Type: int. Units: bytes. Scope: a fixture table inventory row.
     * Consumers: physical-maintenance eligibility and activity assertions.
     * Rationale: an OPTIMIZE candidate has a 50 percent reclaimable share.
     * Value: twice the production recommendation floor.
     */
    const MAINTENANCE_CENTER_TEST_TABLE_BYTES =
        2 * MAINTENANCE_CENTER_RECOMMEND_RECLAIM_BYTES;

    $registry = maintenance_center_task_registry();
    $order = maintenance_center_registry_order($registry);
    $expectedKeys = [
        'preflight',
        'trash.reconcile',
        'telemetry.retention',
        'logs.retention',
        'logs.export',
        'trash.retention',
        'security.cleanup',
        'downloads.cache',
        'thumbnail.metadata',
        'music.repository',
        'media.attachment_usage',
        'media.deep_verify',
        'database.logical',
        'maintenance.history',
        'database.inventory',
        'database.analyze',
        'database.optimize',
        'verify',
    ];
    maintenance_center_test_assert(
        array_keys($registry) === $expectedKeys,
        'Maintenance Center registry keys/order must remain explicit and stable.',
    );
    maintenance_center_test_assert(
        $order === $expectedKeys,
        'Maintenance Center dependency order must remain deterministic.',
    );
    maintenance_center_test_assert(
        array_search('database.logical', $order, true) < array_search(
            'database.optimize',
            $order,
            true,
        ),
        'Logical cleanup must precede physical optimization.',
    );
    maintenance_center_test_assert(
        array_search('database.inventory', $order, true) < array_search(
            'database.analyze',
            $order,
            true,
        ),
        'Fresh DB inventory must precede table statistics maintenance.',
    );
    maintenance_center_test_assert(
        array_search('database.analyze', $order, true) < array_search(
            'database.optimize',
            $order,
            true,
        ),
        'DB ANALYZE stage must precede OPTIMIZE in the canonical pipeline.',
    );
    maintenance_center_test_assert(
        !empty($registry['verify']['required'])
            && ($registry['verify']['dependencies'] ?? []) === ['preflight'],
        'Required verification must not force optional deep-media or physical-DB work.',
    );
    maintenance_center_test_assert(
        empty($registry['media.deep_verify']['default_selected']),
        'Deep media verification must remain opt-in by default.',
    );
    maintenance_center_test_assert(
        $registry['music.repository']['default_selected'] === true
            && $registry['music.repository']['required'] === false
            && $registry['music.repository']['mutates'] === true
            && $registry['music.repository']['dependencies'] === ['preflight']
            && $registry['music.repository']['feature_requirement']
                === 'gallery_music',
        'Music migration must default on while remaining optional and protected by preflight.',
    );
    maintenance_center_test_assert(
        $registry['media.attachment_usage']['default_selected'] === true
            && $registry['media.attachment_usage']['required'] === false
            && $registry['media.attachment_usage']['mutates'] === true
            && $registry['media.attachment_usage']['resumable'] === true
            && $registry['media.attachment_usage']['dependencies']
                === ['preflight']
            && $registry['media.attachment_usage']['group'] === 'media'
            && $registry['media.attachment_usage']['progress_unit']
                === 'galleries',
        'Media-count reconciliation must be optional, default-selected, resumable, and protected by preflight.',
    );
    foreach (['analysis', 'execution'] as $phase) {
        maintenance_center_test_assert(
            maintenance_center_task_runtime_modules('music.repository', $phase)
                === ['gallery-pdf-documents'],
            'Music migration must reuse the complete deferred attachment owner.',
        );
        maintenance_center_test_assert(
            maintenance_center_task_runtime_modules(
                'media.attachment_usage',
                $phase,
            ) === ['gallery-pdf-documents'],
            'Media-count reconciliation must reuse the existing attachment owner.',
        );
        maintenance_center_test_assert(
            maintenance_center_task_runtime_modules('media.deep_verify', $phase)
                === ['domain-admin-thumbnails'],
            'Deep verification must load its thumbnail service in each request phase.',
        );
    }
    $GLOBALS['maintenance_attachment_usage_schema_calls'] = 0;
    $GLOBALS['maintenance_attachment_usage_schema'] = [
        'state' => 'available',
        'feature' => 'gallery.card_attachment_usage',
        'requirements' => [],
    ];
    $usageAnalysis = \Gallery\Services\maintenance_center_analyze_attachment_usage(
        [],
    );
    maintenance_center_test_assert(
        $usageAnalysis['available'] === true
            && $usageAnalysis['has_work'] === true
            && $usageAnalysis['candidate_count_known'] === false
            && $usageAnalysis['work_units']
                === \Gallery\Services\MAINTENANCE_CENTER_ATTACHMENT_USAGE_WEIGHT
            && $GLOBALS['maintenance_attachment_usage_schema_calls'] === 1,
        'Attachment usage analysis must inspect schema only and advertise bounded unknown-count work.',
    );
    $GLOBALS['maintenance_attachment_usage_schema'] = [
        'state' => 'unknown',
        'feature' => 'gallery.card_attachment_usage',
        'requirements' => [],
    ];
    $unknownUsageAnalysis =
        \Gallery\Services\maintenance_center_analyze_attachment_usage([]);
    maintenance_center_test_assert(
        $unknownUsageAnalysis['available'] === false
            && $unknownUsageAnalysis['has_work'] === true
            && $GLOBALS['maintenance_attachment_usage_schema_calls'] === 2,
        'Unknown usage schema must block availability without scanning or mutating data.',
    );
    $usageCheckpoint = [
        'cursor_gallery_id' => 20,
        'scanned' => 10,
        'ready' => 9,
        'failed' => 1,
    ];
    $GLOBALS['maintenance_attachment_usage_calls'] = [];
    $GLOBALS['maintenance_attachment_usage_results'] = [
        [
            'done' => false,
            'cursor_gallery_id' => 24,
            'scanned' => 14,
            'ready' => 12,
            'failed' => 2,
        ],
        [
            'done' => true,
            'cursor_gallery_id' => 28,
            'scanned' => 18,
            'ready' => 15,
            'failed' => 3,
        ],
    ];
    $usageSlice =
        \Gallery\Services\maintenance_center_execute_attachment_usage([
            'task_state' => $usageCheckpoint,
        ]);
    maintenance_center_test_assert(
        $GLOBALS['maintenance_attachment_usage_calls'] === [$usageCheckpoint]
            && $usageSlice['done'] === false
            && $usageSlice['task_state'] === [
                'cursor_gallery_id' => 24,
                'scanned' => 14,
                'ready' => 12,
                'failed' => 2,
            ]
            && $usageSlice['metrics'] === [
                'galleries_scanned' => 4,
                'galleries_ready' => 3,
                'galleries_failed' => 1,
            ],
        'Attachment usage execution must resume cumulatively and report this-slice metrics.',
    );
    $usageTerminal =
        \Gallery\Services\maintenance_center_execute_attachment_usage([
            'task_state' => $usageSlice['task_state'],
        ]);
    maintenance_center_test_assert(
        $GLOBALS['maintenance_attachment_usage_calls'] === [
            $usageCheckpoint,
            $usageSlice['task_state'],
        ]
            && $usageTerminal['done'] === true
            && $usageTerminal['task_state'] === [
                'cursor_gallery_id' => 28,
                'scanned' => 18,
                'ready' => 15,
                'failed' => 3,
            ]
            && $usageTerminal['metrics'] === [
                'galleries_scanned' => 4,
                'galleries_ready' => 3,
                'galleries_failed' => 1,
            ]
            && isset($usageTerminal['warning']),
        'Terminal failures must retain cumulative state, report slice metrics, and warn for omitted badges.',
    );
    // Distinct fixture byte values prove per-slice metrics versus lifetime totals.
    $checkpoint = [
        'cursor' => ['gallery_id' => 7, 'track_id' => str_repeat('a', 32)],
        'moved' => 1,
        'bytes' => 17,
    ];
    $nextCursor = ['gallery_id' => 7, 'track_id' => str_repeat('b', 32)];
    $GLOBALS['maintenance_music_calls'] = [];
    $GLOBALS['maintenance_music_result'] = [
        'cursor' => $nextCursor,
        'moved' => 1,
        'bytes' => 23,
        'complete' => false,
        'error' => null,
    ];
    $slice = \Gallery\Services\maintenance_center_execute_music_repository([
        'task_state' => $checkpoint,
    ]);
    maintenance_center_test_assert(
        $GLOBALS['maintenance_music_calls'] === [$checkpoint['cursor']]
            && $slice['done'] === false
            && $slice['task_state']['cursor'] === $nextCursor
            && $slice['task_state']['moved'] === 2
            && $slice['task_state']['bytes'] === 40
            && $slice['metrics']['music_tracks_moved'] === 1
            && $slice['metrics']['music_bytes_moved'] === 23,
        'A maintenance step must call one source slice and retain its cursor.',
    );
    $GLOBALS['maintenance_music_result']['error'] = [
        'gallery_id' => 7,
        'track_id' => str_repeat('b', 32),
        'code' => 'source_unverified',
    ];
    $failed = false;
    try {
        \Gallery\Services\maintenance_center_execute_music_repository([
            'task_state' => $checkpoint,
        ]);
    } catch (RuntimeException) {
        $failed = true;
    }
    maintenance_center_test_assert(
        $failed && $checkpoint['cursor']['track_id'] === str_repeat('a', 32),
        'A refused source must not publish a successful advanced checkpoint.',
    );
    $GLOBALS['maintenance_music_prune_calls'] = 0;
    // A full production-sized 20-record batch needs a follow-up check; the
    // following single-row tail proves cumulative counts and phase retention.
    $GLOBALS['maintenance_music_prune_result'] = [
        'removed' => 20,
        'has_more' => true,
    ];
    $GLOBALS['maintenance_music_result']['error'] = null;
    $GLOBALS['maintenance_music_result']['complete'] = true;
    $cleanup = \Gallery\Services\maintenance_center_execute_music_repository([
        'task_state' => $checkpoint,
    ]);
    maintenance_center_test_assert(
        !$cleanup['done']
            && $cleanup['task_state']['migration_complete']
            && $cleanup['task_state']['orphans_removed'] === 20
            && $cleanup['metrics']['rows_removed']['music_songs'] === 20,
        'Completed relocation must enter resumable catalog-only cleanup.',
    );
    $migrationCalls = $GLOBALS['maintenance_music_calls'];
    $GLOBALS['maintenance_music_prune_result'] = [
        'removed' => 1,
        'has_more' => false,
    ];
    $cleaned = \Gallery\Services\maintenance_center_execute_music_repository([
        'task_state' => $cleanup['task_state'],
    ]);
    maintenance_center_test_assert(
        $cleaned['done']
            && $cleaned['task_state']['orphans_removed'] === 21
            && $GLOBALS['maintenance_music_prune_calls'] === 2
            && $GLOBALS['maintenance_music_calls'] === $migrationCalls,
        'Later cleanup batches must preserve totals without repeating migration.',
    );
    maintenance_center_test_assert(
        !empty($registry['database.optimize']['atomic']),
        'Physical DB optimization must remain an explicit atomic operation.',
    );

    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules('preflight', 'analysis') === [
            'site-maintenance-work',
        ],
        'Preflight analysis must deferred-load migration inspection through the site-maintenance worker module.',
    );
    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules(
            'telemetry.retention',
            'execution',
        ) === ['site-maintenance-work'],
        'Site maintenance owners must stay behind the reviewed site-maintenance worker module.',
    );
    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules(
            'logs.retention',
            'analysis',
        ) === ['archive-maintenance-work'],
        'Admin log retention must use the dedicated archive worker module.',
    );
    foreach (['analysis', 'execution'] as $phase) {
        maintenance_center_test_assert(
            maintenance_center_task_runtime_modules('logs.export', $phase)
                === ['archive-maintenance-work'],
            'Complete Admin log exports must use the dedicated archive worker module in ' . $phase . '.',
        );
    }
    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules(
            'database.logical',
            'execution',
        ) === ['domain-admin-database-maintenance'],
        'Database maintenance tasks must load the existing database-maintenance domain module.',
    );
    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules('verify', 'analysis') === []
            && maintenance_center_task_runtime_modules(
                'verify',
                'execution',
            ) === ['domain-admin-database-maintenance'],
        'Verification must load database maintenance only for post-mutation execution checks.',
    );
    maintenance_center_test_assert(
        maintenance_center_task_runtime_modules(
            'maintenance.history',
            'analysis',
        ) === [],
        'Maintenance history retention must not load unrelated heavy modules.',
    );

    foreach ($registry as $key => $task) {
        maintenance_center_test_assert(
            isset($task['analyzer'], $task['executor']),
            'Every Maintenance Center task requires stable analyze/execute adapters: '
                . $key,
        );
        maintenance_center_test_assert(
            is_array($task['dependencies'] ?? null),
            'Every Maintenance Center task requires explicit dependencies: '
                . $key,
        );
        foreach ((array) $task['dependencies'] as $dependency) {
            maintenance_center_test_assert(
                array_search((string) $dependency, $order, true) < array_search(
                    (string) $key,
                    $order,
                    true,
                ),
                'Dependency must sort before task: '
                    . $dependency
                    . ' -> '
                    . $key,
            );
        }
    }

    maintenance_center_test_assert(
        maintenance_center_transition_allowed('analyzing', 'ready'),
        'Analyze -> ready transition must remain valid.',
    );
    maintenance_center_test_assert(
        maintenance_center_transition_allowed('ready', 'running'),
        'Ready -> running transition must remain valid.',
    );
    maintenance_center_test_assert(
        maintenance_center_transition_allowed('running', 'paused'),
        'Running -> paused transition must remain valid.',
    );
    maintenance_center_test_assert(
        maintenance_center_transition_allowed('paused', 'running'),
        'Paused -> running transition must remain valid.',
    );
    maintenance_center_test_assert(
        maintenance_center_transition_allowed('running', 'completed'),
        'Running -> completed transition must remain valid.',
    );
    maintenance_center_test_assert(
        !maintenance_center_transition_allowed('completed', 'running'),
        'Terminal jobs must never restart.',
    );
    maintenance_center_test_assert(
        !maintenance_center_transition_allowed('ready', 'completed'),
        'Unexecuted plans must not jump directly to completed.',
    );

    $planTasks = [];
    foreach ($registry as $key => $task) {
        $planTasks[] = ['key' => $key, 'available' => true];
    }
    $verifyOnly = maintenance_center_expand_selection([], $planTasks);
    maintenance_center_test_assert(
        $verifyOnly === ['preflight', 'verify'],
        'Required verification must expand only its true preflight dependency.',
    );
    maintenance_center_test_assert(
        !in_array('music.repository', $verifyOnly, true),
        'Deselecting the default music move must prevent implicit migration.',
    );
    maintenance_center_test_assert(
        !in_array('media.attachment_usage', $verifyOnly, true)
            && maintenance_center_expand_selection(
                ['media.attachment_usage'],
                $planTasks,
            ) === ['preflight', 'media.attachment_usage', 'verify'],
        'Attachment usage stays optional and runs only after explicit selection with preflight.',
    );
    maintenance_center_test_assert(
        maintenance_center_expand_selection(['music.repository'], $planTasks)
            === ['preflight', 'music.repository', 'verify'],
        'An approved music move must retain both automatic safety boundaries.',
    );
    $physicalSelection = maintenance_center_expand_selection(
        ['database.optimize'],
        $planTasks,
    );
    maintenance_center_test_assert(
        in_array('database.logical', $physicalSelection, true),
        'Physical optimization must bring safe logical cleanup into its dependency chain.',
    );
    maintenance_center_test_assert(
        in_array('database.inventory', $physicalSelection, true)
            && in_array('database.analyze', $physicalSelection, true),
        'Physical optimization must bring inventory/statistics prerequisites into its dependency chain.',
    );
    maintenance_center_test_assert(
        !in_array('media.deep_verify', $physicalSelection, true),
        'Physical optimization must not implicitly enable optional deep-media verification.',
    );
    maintenance_center_test_assert(
        maintenance_center_monotonic_percent(68.0, 10, 100) === 68.0,
        'Progress percentage must never regress.',
    );
    maintenance_center_test_assert(
        maintenance_center_monotonic_percent(10.0, 75, 100) === 75.0,
        'Progress percentage must advance from work units.',
    );

    $runtimeDiagnostic = maintenance_center_exception_diagnostic(
        new RuntimeException('private path must not be logged'),
    );
    maintenance_center_test_assert(
        ($runtimeDiagnostic['exception_class'] ?? '')
            === RuntimeException::class,
        'Maintenance diagnostics must preserve the bounded exception class.',
    );
    maintenance_center_test_assert(
        ($runtimeDiagnostic['error_code'] ?? '') === 'runtime_exception',
        'Maintenance diagnostics must classify generic runtime failures without persisting raw exception text.',
    );
    maintenance_center_test_assert(
        !in_array('private path must not be logged', $runtimeDiagnostic, true),
        'Maintenance diagnostics must not contain raw exception messages.',
    );
    maintenance_center_test_assert(
        $runtimeDiagnostic['error_site'] === 'maintenance_center_test.php'
            && $runtimeDiagnostic['error_line'] > 0
            && !isset($runtimeDiagnostic['error_symbol']),
        'Failure provenance must retain the PHP basename and line without a private path.',
    );
    foreach ([
        'Call to undefined function Gallery\\Services\\missing_thumbnail_owner()'
            => 'Gallery\\Services\\missing_thumbnail_owner',
        'Class "Gallery\\Services\\MissingThumbnailOwner" not found'
            => 'Gallery\\Services\\MissingThumbnailOwner',
        'Undefined constant "Gallery\\Services\\MISSING_THUMBNAIL_OWNER"'
            => 'Gallery\\Services\\MISSING_THUMBNAIL_OWNER',
    ] as $engineMessage => $missingSymbol) {
        $engineDiagnostic = maintenance_center_exception_diagnostic(
            new Error($engineMessage),
        );
        maintenance_center_test_assert(
            ($engineDiagnostic['error_symbol'] ?? null) === $missingSymbol
                && $engineDiagnostic['error_code'] === 'php_error',
            'Engine-shaped missing PHP identifiers must have actionable bounded diagnostics.',
        );
    }
    foreach ([
        new RuntimeException('Call to undefined function private_value()'),
        new Error('Call to undefined function /private/password=value()'),
        new Error('Host failure: password=private_value'),
    ] as $privateFailure) {
        maintenance_center_test_assert(
            !isset(maintenance_center_exception_diagnostic(
                $privateFailure,
            )['error_symbol']),
            'Only exact PHP engine identifier shapes may contribute a symbol.',
        );
    }
    $reasonDiagnostic = maintenance_center_exception_diagnostic(new /** Exception fixture exposing one stable diagnostic reason. */ class(
        'safe localized text',
    ) extends RuntimeException {
        /**
         * Return the fixed safe reason used by bounded diagnostic coverage.
         * @return string Stable synthetic diagnostic text.
         */
        public function reason(): string
        {
            return 'legacy_cache_not_writable';
        }
    });
    maintenance_center_test_assert(
        ($reasonDiagnostic['error_code'] ?? '') === 'legacy_cache_not_writable',
        'Stable application exception reasons must survive bounded maintenance diagnostics.',
    );

    $isolatedCleanup = maintenance_center_run_download_cleanup_operation(
        0,
        'test_owner',
        static function (): array {
            throw new RuntimeException('private cleanup detail');
        },
    );
    maintenance_center_test_assert(
        empty($isolatedCleanup['ok']),
        'Optional download/cache owner failures must be isolated instead of escaping the browser step.',
    );
    maintenance_center_test_assert(
        ($isolatedCleanup['diagnostic']['operation'] ?? '') === 'test_owner',
        'Isolated cache failures must identify the exact sub-operation.',
    );
    maintenance_center_test_assert(
        ($isolatedCleanup['diagnostic']['error_code'] ?? '')
            === 'runtime_exception',
        'Isolated cache failures must carry a stable diagnostic code.',
    );

    // A completed regional discovery/cleanup is not whole-cache completion.
    // Integer skipped counts describe preserved files, not a scheduler yield.
    $regionalWorker = [
        'ok' => true,
        'registry' => true,
        'phase' => 'complete',
        'skipped' => 1,
    ];
    $regionalProgress =
        \Gallery\Services\maintenance_center_cache_lifecycle_continuation(
            $regionalWorker,
            1,
        );
    maintenance_center_test_assert(
        !$regionalProgress['advance']
            && $regionalProgress['reason'] === 'working',
        'A completed region must allow other due regions to run.',
    );
    $sliceLimit = \Gallery\Services\MAINTENANCE_CENTER_CACHE_LIFECYCLE_SLICES;
    $beforeLimit =
        \Gallery\Services\maintenance_center_cache_lifecycle_continuation(
            $regionalWorker,
            $sliceLimit - 1,
        );
    $atLimit =
        \Gallery\Services\maintenance_center_cache_lifecycle_continuation(
            $regionalWorker,
            $sliceLimit,
        );
    maintenance_center_test_assert(
        !$beforeLimit['advance']
            && $atLimit['advance']
            && $atLimit['reason'] === 'central_slice_limit',
        'Rotating cache work must yield at the central bound without resetting checkpoints.',
    );
    foreach ([
        [['ok' => false], 'worker_unavailable'],
        [['ok' => true, 'busy' => true], 'worker_busy'],
        [['ok' => true, 'cleanup_blocked' => true], 'cleanup_blocked'],
        [['ok' => true, 'skipped' => true], 'worker_deferred'],
        [['ok' => true, 'phase' => 'complete'], 'completed'],
    ] as [$workerOutcome, $expectedReason]) {
        $yield =
            \Gallery\Services\maintenance_center_cache_lifecycle_continuation(
                $workerOutcome,
                1,
            );
        maintenance_center_test_assert(
            $yield['advance'] && $yield['reason'] === $expectedReason,
            'Cache stop outcomes must admit the following maintenance task: '
                . $expectedReason,
        );
    }

    $migration = maintenance_center_test_source(
        $root,
        'database/migrations/202609200004_maintenance_center.php',
    );
    foreach ([
        'plan_json',
        'state_json',
        'plan_hash',
        'registry_revision',
        'progress_done',
        'progress_total',
        'cancel_requested',
        'error_category',
        'lock_key',
    ] as $field) {
        maintenance_center_test_assert(
            php_source_contains($migration, $field),
            'Maintenance Center persistence migration must include field: '
                . $field,
        );
    }
    maintenance_center_test_assert(
        php_source_contains(
            $migration,
            'UNIQUE KEY maintenance_jobs_mutation_lock (lock_key)',
        ),
        'Persistent central mutation claim must be schema-enforced as unique.',
    );

    $migrationRuntimeSource = maintenance_center_test_source(
        $root,
        'app/migrations.php',
    );
    $pendingMigrationMatch = preg_match(
        '/function\s+pending_migrations_exist\s*\(\s*\)\s*:\s*bool\b/',
        $migrationRuntimeSource,
        $pendingMigrationDeclaration,
        PREG_OFFSET_CAPTURE,
    );
    maintenance_center_test_assert(
        $pendingMigrationMatch === 1,
        'Pending-migration inspection must remain available.',
    );
    $pendingMigrationSource = substr(
        $migrationRuntimeSource,
        $pendingMigrationDeclaration[0][1],
    );
    maintenance_center_test_assert(
        !php_source_contains(
            $pendingMigrationSource,
            'CREATE TABLE IF NOT EXISTS schema_migrations',
        ),
        'Pending-migration inspection used by Analyze must remain read-only and must not create migration storage.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $pendingMigrationSource,
            "db()->query('SELECT version FROM schema_migrations')",
        ),
        'Pending-migration inspection must use a read-only audit-row query and fail closed when storage is unavailable.',
    );

    $modelSource = maintenance_center_test_source(
        $root,
        'app/models/maintenance_center.php',
    );
    maintenance_center_test_assert(
        php_source_contains($modelSource, 'GET_LOCK(')
            && php_source_contains($modelSource, 'RELEASE_LOCK('),
        'Per-job browser-step serialization must use a short-lived database advisory lock.',
    );
    maintenance_center_test_assert(
        php_source_contains($modelSource, 'pg_mc_analysis_'),
        'Concurrent actor-level Analyze starts must be serialized by a short-lived database advisory lock.',
    );
    maintenance_center_test_assert(
        php_source_contains($modelSource, "lock_key = 'central'")
            || php_source_contains($modelSource, "'central'"),
        'The model must own the durable central mutation claim.',
    );
    maintenance_center_test_assert(
        php_source_contains($modelSource, 'DELETE FROM maintenance_jobs')
            && php_source_contains($modelSource, 'LIMIT'),
        'Maintenance job history retention must remain bounded.',
    );

    $analysisSource = maintenance_center_test_source(
        $root,
        'app/services/maintenance_center/analysis.php',
    );
    foreach ([
        'database_maintenance_optimize_tables(',
        'database_maintenance_analyze_tables(',
        'purge_expired_gallery_trash(',
        'telemetry_run_maintenance(',
        'viewer_security_maintenance_cleanup(',
        'cleanup_expired_zip_cache(',
    ] as $mutationBoundary) {
        maintenance_center_test_assert(
            !php_source_contains($analysisSource, $mutationBoundary),
            'Analyze must remain read-only and must not call mutation owner: '
                . $mutationBoundary,
        );
    }
    maintenance_center_test_assert(
        php_source_contains(
            $analysisSource,
            'maintenance_center_model_schema_revision()',
        ),
        'Plans must bind to current schema/migration revision.',
    );
    maintenance_center_test_assert(
        php_source_contains($analysisSource, 'MAINTENANCE_CENTER_REGISTRY_REVISION'),
        'Plans must bind to task-registry revision.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $analysisSource,
            'maintenance_center_model_acquire_analysis_start_lock($actorId)',
        ),
        'Repeated Analyze admission must serialize before replacing/creating the persisted actor plan.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $analysisSource,
            "maintenance_center_load_task_dependencies(\$key, 'analysis', \$loadDependencies)",
        ),
        'Each read-only analysis step must load its reviewed heavy subsystem dependencies before invoking the dynamic analyzer.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $analysisSource,
            'maintenance_center_exception_diagnostic($exception)',
        )
            && php_source_contains(
                $analysisSource,
                "['task' => \$key] + \$diagnostic",
            ),
        'Analysis failures must persist bounded exception class/error-code diagnostics without raw exception text.',
    );

    $executionSource = maintenance_center_test_source(
        $root,
        'app/services/maintenance_center/execution.php',
    );
    maintenance_center_test_assert(
        php_source_contains($executionSource, 'atomic_inflight'),
        'Atomic DB operations must checkpoint in-flight state before execution.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            'maintenance_center_model_acquire_step_lock($jobId)',
        ),
        'Execute start/step requests must serialize per job to make double-click admission idempotent.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            'database_maintenance_analyze_tables([$table])',
        ),
        'ANALYZE orchestration must pass exactly one server-selected table per step.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            'database_maintenance_optimize_tables([$table])',
        ),
        'OPTIMIZE orchestration must pass exactly one server-selected table per step.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            'maintenance_center_physical_table_allowed($currentTable)',
        ),
        'Physical DB execution must re-check current server-side eligibility immediately before mutation.',
    );
    maintenance_center_test_assert(
        php_source_contains($executionSource, "['has_more']"),
        'Telemetry/resumable execution must honor subsystem has_more checkpoints.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            "['updater_prune_trash', 'download_manifests', 'legacy_download_artifacts', 'zip_cache', 'cache_lifecycle']",
        ),
        'Download/cache cleanup must keep independent server-owned sub-operations explicit.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            'maintenance_center_run_download_cleanup_operation',
        ),
        'Download/cache owner failures must be isolated and logged with bounded diagnostics.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            "'maintenance_center.task_suboperation_failed'",
        ),
        'Download/cache sub-operation failures must emit a diagnosable Admin log event.',
    );
    maintenance_center_test_assert(
        php_source_contains($executionSource, 'current_subtask'),
        'Download/cache progress must expose the current bounded sub-operation.',
    );
    maintenance_center_test_assert(
        php_source_contains($executionSource, 'cancel_requested'),
        'Execution must cooperatively check persisted cancellation.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $executionSource,
            "maintenance_center_load_task_dependencies(\$key, 'execution', \$loadDependencies)",
        ),
        'Each execution slice must load its reviewed heavy subsystem dependencies before invoking the dynamic executor.',
    );

    $siteMaintenanceSource = maintenance_center_test_source(
        $root,
        'app/services/site_maintenance.php',
    );
    $centralClaimPosition = strpos(
        $siteMaintenanceSource,
        'maintenance_center_model_mutation_owner();',
    );
    $telemetryPosition = strpos(
        $siteMaintenanceSource,
        'telemetry_run_scheduled_maintenance()',
        $centralClaimPosition === false ? 0 : $centralClaimPosition,
    );
    maintenance_center_test_assert(
        $centralClaimPosition !== false
            && $telemetryPosition !== false
            && $centralClaimPosition < $telemetryPosition,
        'Automatic site maintenance must yield to the central mutation claim before its first mutation slice.',
    );

    $controllerSource = maintenance_center_test_source(
        $root,
        'app/controllers/admin_maintenance_center.php',
    );
    foreach ([
        'require_admin()',
        "request_method() !== 'POST'",
        'verify_csrf(',
        'admin_mutation_success_envelope(',
        'admin_mutation_error_envelope(',
    ] as $httpContract) {
        maintenance_center_test_assert(
            php_source_contains($controllerSource, $httpContract),
            'Maintenance Center mutation controller must preserve Admin HTTP/mutation contract: '
                . $httpContract,
        );
    }
    maintenance_center_test_assert(
        php_source_contains(
            $controllerSource,
            "url_for('admin_storage_statistics', ['tab' => 'maintenance'])",
        ),
        'Maintenance Center must prepare a direct URL back to Storage > DB maintenance.',
    );
    maintenance_center_test_assert(
        php_source_contains($controllerSource, 'cms_runtime_kernel()->load($module)')
            && php_source_contains(
                $controllerSource,
                'maintenance_center_analysis_step($jobId, $actorId, $loadDependencies)',
            )
            && php_source_contains(
                $controllerSource,
                'maintenance_center_execution_step($jobId, $actorId, $loadDependencies)',
            ),
        'Selective Maintenance Center endpoints must inject the request-local runtime module loader into bounded task steps.',
    );
    maintenance_center_test_assert(
        !php_source_contains($controllerSource, 'OPTIMIZE TABLE')
            && !php_source_contains($controllerSource, 'ANALYZE TABLE'),
        'Controller must never own SQL or physical-table statements.',
    );

    $dynamicDependencySource = maintenance_center_test_source(
        $root,
        'scripts/runtime_dynamic_dependencies.php',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $dynamicDependencySource,
            'Gallery\\Services\\maintenance_center_load_task_dependencies|variable_callable|$loadDependencies()',
        )
            && php_source_contains(
                $dynamicDependencySource,
                'injected-module-loader:maintenance-center-task-worker',
            ),
        'The deferred Maintenance Center worker loader must remain explicitly reviewed by runtime dynamic-dependency policy.',
    );
    $runtimeModulesSource = maintenance_center_test_source(
        $root,
        'app/runtime/modules.php',
    );
    foreach ([
        'site-maintenance-work',
        'archive-maintenance-work',
        'domain-admin-database-maintenance',
    ] as $workerModule) {
        maintenance_center_test_assert(
            php_source_contains($runtimeModulesSource, "'" . $workerModule . "' =>"),
            'Maintenance Center deferred worker target must exist in the checked-in runtime plan: '
                . $workerModule,
        );
    }

    $maintenanceViewSource = maintenance_center_test_source(
        $root,
        'app/views/admin_maintenance_center.php',
    );
    maintenance_center_test_assert(
        php_source_contains($maintenanceViewSource, "'storage_maintenance_url'")
            && php_source_contains(
                $maintenanceViewSource,
                "'admin.storage.tab_database_maintenance'",
            ),
        'Maintenance Center must expose its direct return link to the DB maintenance tab.',
    );
    $storageViewSource = maintenance_center_test_source(
        $root,
        'app/views/admin_storage_statistics.php',
    );

    $databaseMaintenanceViewSource = maintenance_center_test_source(
        $root,
        'app/views/admin_database_maintenance.php',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $databaseMaintenanceViewSource,
            "url_for('admin_maintenance_center')",
        )
            && php_source_contains(
                $databaseMaintenanceViewSource,
                "'admin.storage.open_maintenance_center'",
            ),
        'Storage > DB maintenance must link directly to the Maintenance Center with a localized label.',
    );
    $sourcePatternOffset = static function (
        string $source,
        string $pattern,
        int $start = 0,
    ): int|false {
        $matched = preg_match(
            $pattern,
            substr($source, $start),
            $match,
            PREG_OFFSET_CAPTURE,
        );
        return $matched === 1 ? $start + $match[0][1] : false;
    };
    $advancedDisclosureStart = strpos(
        $databaseMaintenanceViewSource,
        '<details class="admin-database-section-disclosure admin-database-advanced-tools ui-disclosure"><summary class="ui-disclosure__summary">',
    );
    $cleanupPanelCall = $sourcePatternOffset(
        $databaseMaintenanceViewSource,
        '/view_render_admin_database_cleanup_panel\s*\(\s*\$cleanupState\s*,\s*\$mutationsEnabled\s*,?\s*\)/',
    );
    $repairPanelCall = $sourcePatternOffset(
        $databaseMaintenanceViewSource,
        '/view_render_admin_database_schema_repair_panel\s*\(\s*\$repairReadiness\s*,\s*\$mutationsEnabled\s*,?\s*\)/',
    );
    $physicalPanelCall = $sourcePatternOffset(
        $databaseMaintenanceViewSource,
        '/view_render_admin_database_physical_operations_panel\s*\(\s*\$tables\s*,\s*\$mutationsEnabled\s*,?\s*\)/',
    );
    $advancedDisclosureEnd = strpos(
        $databaseMaintenanceViewSource,
        "echo '</div></div></details>';",
        $advancedDisclosureStart === false ? 0 : $advancedDisclosureStart,
    );
    maintenance_center_test_assert(
        $advancedDisclosureStart !== false
            && $cleanupPanelCall !== false
            && $repairPanelCall !== false
            && $physicalPanelCall !== false
            && $advancedDisclosureEnd !== false
            && $advancedDisclosureStart < $cleanupPanelCall
            && $cleanupPanelCall < $repairPanelCall
            && $repairPanelCall < $physicalPanelCall
            && $physicalPanelCall < $advancedDisclosureEnd,
        'Logical cleanup, schema repair, ANALYZE, and OPTIMIZE panels must remain inside the collapsed native advanced-tools disclosure.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $databaseMaintenanceViewSource,
            "t('admin.database_maintenance.advanced_tools_help_label'",
        )
            && php_source_contains(
                $databaseMaintenanceViewSource,
                '<details class="admin-database-help ui-help"><summary class="ui-help__trigger" aria-label="',
            ),
        'Advanced operation explanation must remain inside a keyboard-accessible native question-mark disclosure.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $databaseMaintenanceViewSource,
            "t('admin.database_maintenance.report_timestamp'",
        )
            && php_source_contains(
                $databaseMaintenanceViewSource,
                "t('admin.database_maintenance.report_duration'",
            ),
        'The database report must keep a concise visible timestamp and move inspection duration into report help.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $databaseMaintenanceViewSource,
            "if (\$candidateCount === 0 && \$legacyFindings === [] && \$inspectionErrorCount === 0)",
        )
            && php_source_contains(
                $databaseMaintenanceViewSource,
                "t('admin.database_maintenance.no_findings'",
            ),
        'The no-findings statement must describe only a completed report with no candidates, legacy findings, or inspection errors.',
    );
    foreach ([
        "url_for('admin_database_maintenance_cleanup')",
        "url_for('admin_database_maintenance_repair')",
        "view_render_admin_database_table_selection_form('admin_database_maintenance_analyze', \$tables, false, \$mutationsEnabled)",
        "view_render_admin_database_table_selection_form('admin_database_maintenance_optimize', \$tables, true, \$mutationsEnabled)",
        'name="confirmation_text" autocomplete="off"',
        'name="dry_run" value="1"',
        "t('admin.database_maintenance.type_clean'",
        "t('admin.database_maintenance.type_repair'",
        "t('admin.database_maintenance.type_optimize'",
        "t('admin.database_maintenance.optimize_warning'",
        "t('admin.database_maintenance.cleanup_warning'",
        "t('admin.database_maintenance.repair_ddl_warning'",
        'csrf_field()',
    ] as $advancedFormContract) {
        maintenance_center_test_assert(
            php_source_contains($databaseMaintenanceViewSource, $advancedFormContract),
            'Advanced database controls must preserve native POST, CSRF, dry-run, destructive confirmation, and visible warning behavior: '
                . $advancedFormContract,
        );
    }

    $dispatchSource = maintenance_center_test_source(
        $root,
        'app/bootstrap/dispatch.php',
    );
    foreach ([
        'admin_maintenance_center',
        'admin_maintenance_center_status',
        'admin_maintenance_center_analyze_start',
        'admin_maintenance_center_analyze_step',
        'admin_maintenance_center_execute_start',
        'admin_maintenance_center_execute_step',
        'admin_maintenance_center_pause',
        'admin_maintenance_center_cancel',
    ] as $route) {
        maintenance_center_test_assert(
            php_source_contains($dispatchSource, "'" . $route . "'"),
            'Maintenance Center route must remain registered: ' . $route,
        );
    }

    $javascriptSource = maintenance_center_test_source(
        $root,
        'public/assets/gallery-modules/admin-maintenance-center.js',
    );
    maintenance_center_test_assert(
        php_source_contains($javascriptSource, 'window.setTimeout')
            && php_source_contains($javascriptSource, 'endpoints.analyzeStep')
            && php_source_contains($javascriptSource, 'endpoints.executeStep'),
        'Browser orchestration must drive repeated bounded persisted steps without page navigation.',
    );
    maintenance_center_test_assert(
        !php_source_contains($javascriptSource, 'location.reload('),
        'Maintenance Center must not reload the page between bounded steps.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $maintenanceViewSource,
            '<details class="maintenance-center-review ui-disclosure" data-maintenance-review',
        )
            && php_source_contains(
                $maintenanceViewSource,
                'data-maintenance-task-panels',
            )
            && php_source_contains(
                $maintenanceViewSource,
                'data-maintenance-full-optimize',
            ),
        'Maintenance Center must keep the plan and full-optimization selection as native, accessible form controls.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $maintenanceViewSource,
            'data-maintenance-task-tabs role="tablist"',
        )
            && php_source_contains(
                $javascriptSource,
                "checkbox.setAttribute('role', 'switch')",
            ),
        'The compact plan must use accessible task tabs and switches instead of a separate safety banner.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $javascriptSource,
            "review.open = !['completed', 'failed', 'cancelled'].includes(status)",
        )
            && php_source_contains(
                $javascriptSource,
                "checkbox.disabled = !task.available || Boolean(task.required) || status !== 'ready'",
            )
            && php_source_contains(
                $javascriptSource,
                "fullOptimize.disabled = status !== 'ready'",
            ),
        'Plan selection must remain editable only at Ready and read-only during or after execution.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $javascriptSource,
            "if (['preflight', 'verify'].includes(String(task?.key || '')))",
        ),
        'Required safety steps must remain automatic rather than selectable task rows.',
    );
    maintenance_center_test_assert(
        php_source_contains($javascriptSource, "task.group === 'media'")
            && php_source_contains(
                $javascriptSource,
                'optimizeTask.analysis?.full_optimization_available',
            ),
        'Media tasks and eligible full optimization must stay discoverable in their owning tabs.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $javascriptSource,
            'checkbox.checked = task.required || (executionStarted ? selectedPersisted.has(taskKey) : previousSelections.has(taskKey) ? Boolean(previousSelections.get(taskKey)) : Boolean(task.default_selected))',
        )
            && php_source_contains(
                $javascriptSource,
                "const executionStarted = ['running', 'paused', 'completed', 'failed', 'cancelled'].includes(status) && selectedPersisted.size > 0",
            ),
        'Redrawing the task groups must preserve required selections, server-persisted choices, and initial defaults.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $javascriptSource,
            "const activeTabBeforeRender = taskTabs.dataset.activeTab || 'cleanup'",
        )
            && php_source_contains(
                $javascriptSource,
                'activateTaskTab(activeTabBeforeRender, false)',
            )
            && php_source_contains($javascriptSource, 'analysisFacts(task, strings)'),
        'Rerendering must preserve the active category and retain every task analysis fact in its contextual help.',
    );
    maintenance_center_test_assert(
        php_source_contains($javascriptSource, 'strings.required_automatic')
            && php_source_contains($javascriptSource, 'strings.no_work'),
        'Automatic steps and compact no-work status must use localized labels.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $javascriptSource,
            "section.className = 'maintenance-center-report-detail ui-disclosure'",
        )
            && php_source_contains(
                $javascriptSource,
                "document.createElement('details')",
            )
            && php_source_contains(
                $javascriptSource,
                'heading.textContent = `${title} (${formatNumber(entries.length)})`',
            ),
        'Completed report breakdowns must remain collapsed count-labeled disclosures.',
    );
    maintenance_center_test_assert(
        php_source_contains(
            $maintenanceViewSource,
            '<progress class="ui-progress__bar" max="100" aria-labelledby="maintenance-center-status" data-maintenance-progress-bar>',
        )
            && php_source_contains($javascriptSource, 'progressBar.value = percent')
            && php_source_contains($javascriptSource, "progressBar.removeAttribute('value')"),
        'Maintenance Center exposes the measured server value through named native progress and leaves unknown work indeterminate.',
    );

    $dashboardSource = maintenance_center_test_source(
        $root,
        'app/views/admin_dashboard_sections.php',
    );
    $navigationSource = maintenance_center_test_source(
        $root,
        'app/views/admin_chrome.php',
    );
    maintenance_center_test_assert(
        php_source_contains($dashboardSource, 'maintenance_center'),
        'Admin Dashboard must expose Maintenance Center status/action entry.',
    );
    maintenance_center_test_assert(
        php_source_contains($navigationSource, "'admin_maintenance_center'"),
        'Maintenance navigation must expose the dedicated Maintenance Center page.',
    );

    $referenceKeys = null;
    foreach (['en', 'cs', 'de', 'sv'] as $language) {
        $catalog = json_decode(
            maintenance_center_test_source(
                $root,
                'app/lang/' . $language . '.json',
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $keys = array_values(array_filter(
            array_keys($catalog),
            static fn(string $key): bool => str_starts_with(
                $key,
                'admin.maintenance_center.',
            ),
        ));
        sort($keys);
        maintenance_center_test_assert(
            count($keys) >= 70,
            'Every maintained language must contain the Maintenance Center catalog: '
                . $language,
        );
        if ($referenceKeys === null) {
            $referenceKeys = $keys;
        } else {
            maintenance_center_test_assert(
                $keys === $referenceKeys,
                'Maintenance Center translation keys must remain consistent in '
                    . $language
                    . '.',
            );
        }
    }

    $tableBytes = MAINTENANCE_CENTER_TEST_TABLE_BYTES;
    $analyzeTables = ['analyze_early', 'analyze_final'];
    $optimizeTables = ['optimize_early', 'optimize_final'];
    $GLOBALS['maintenance_inventory_tables'] = [];
    foreach (array_merge($analyzeTables, $optimizeTables) as $table) {
        $GLOBALS['maintenance_inventory_tables'][$table] = [
            'engine' => 'InnoDB',
            'estimated_rows' => 1,
            'total_bytes' => $tableBytes,
            'reclaimable_bytes_estimate' => in_array($table, $optimizeTables, true)
                ? MAINTENANCE_CENTER_RECOMMEND_RECLAIM_BYTES
                : 0,
        ];
    }
    $terminalUsage = [
        'done' => true, 'cursor_gallery_id' => 2,
        'scanned' => 2, 'ready' => 1, 'failed' => 1,
    ];
    $GLOBALS['maintenance_attachment_usage_results'] = [
        [
            'done' => false, 'cursor_gallery_id' => 1,
            'scanned' => 1, 'ready' => 1, 'failed' => 0,
        ],
        $terminalUsage,
    ];
    $musicSlices = [
        [
            'cursor' => ['gallery_id' => 1, 'track_id' => str_repeat('a', 32)],
            'moved' => 0, 'bytes' => 0, 'complete' => false, 'error' => null,
        ],
        [
            'cursor' => ['gallery_id' => 1, 'track_id' => str_repeat('b', 32)],
            'moved' => 0, 'bytes' => 0, 'complete' => false, 'error' => null,
        ],
        [
            'cursor' => null,
            'moved' => 1, 'bytes' => 23, 'complete' => true, 'error' => null,
        ],
    ];
    $GLOBALS['maintenance_music_calls'] = [];
    $GLOBALS['maintenance_music_prune_result'] = ['removed' => 0, 'has_more' => false];
    maintenance_center_test_seed_job([
        'preflight', 'media.attachment_usage', 'music.repository',
        'database.inventory', 'database.analyze', 'database.optimize', 'verify',
    ]);
    $usageWarning = 'Some gallery media counts could not be rebuilt; their badges remain omitted.';
    $activitySteps = [
        ['preflight', true, 'info', 'Preflight safety checks passed.'],
        ['media.attachment_usage', false, 'info', 'Checked 1 galleries: 1 ready, 0 failed.'],
        ['media.attachment_usage', true, 'warning', 'Checked 2 galleries: 1 ready, 1 failed.'],
        ['music.repository', false, 'info', 'Moved 0 original(s) to the music repository.'],
        ['music.repository', false, 'info', 'Moved 0 original(s) to the music repository.'],
        ['music.repository', true, 'info', 'Moved 1 original(s) to the music repository. Removed 0 catalog record(s) without originals.'],
        ['database.inventory', true, 'info', 'Refreshed database inventory for 4 table(s) after logical cleanup.'],
    ];
    $expectedCalls = [];
    foreach (['ANALYZE' => $analyzeTables, 'OPTIMIZE' => $optimizeTables] as $operation => $tables) {
        $task = 'database.' . strtolower($operation);
        foreach ($tables as $index => $table) {
            $activitySteps[] = [
                $task, $index === array_key_last($tables), 'info',
                "$operation TABLE completed for $table ($tableBytes -> $tableBytes bytes reported).",
            ];
            $expectedCalls[] = [$operation, [$table]];
        }
    }
    $activitySteps[] = [
        'verify', true, 'info', 'Postcondition verification completed; before/after report is ready.',
    ];

    $finishedTasks = 0;
    foreach ($activitySteps as $index => [$task, $done, $level, $message]) {
        if ($task === 'music.repository') {
            $GLOBALS['maintenance_music_result'] = array_shift($musicSlices);
        }
        $status = maintenance_center_test_step_job();
        $finishedTasks += (int) $done;
        $completed = $task === 'verify';
        $entry = $status['activity'][$index] ?? [];
        maintenance_center_test_assert(
            count($status['activity']) === ($index + ($completed ? 2 : 1))
                && ($entry['message'] ?? null) === $message
                && ($entry['level'] ?? null) === $level
                && ($entry['context'] ?? null) === ['task' => $task]
                && $status['task_index'] === $finishedTasks
                && $status['status'] === ($completed ? 'completed' : 'running'),
            'Each execution slice must persist one activity with its own severity and task: ' . $message,
        );
        if ($level === 'warning') {
            maintenance_center_test_assert(
                $status['warnings'] === [[
                    'code' => 'task_warning.media_attachment_usage.1',
                    'message' => $usageWarning,
                ]],
                'Completing a warning slice must preserve its diagnostic record.',
            );
        }
    }
    $finalActivity = $status['activity'][array_key_last($status['activity'])];
    maintenance_center_test_assert(
        $finalActivity['message'] === 'Maintenance completed and central mutation claim released.'
            && $finalActivity['context'] === []
            && $status['progress_percent'] === 100.0
            && $status['progress_done'] === $status['progress_total']
            && $status['report']['tables_analyzed'] === $analyzeTables
            && $status['report']['tables_optimized'] === $optimizeTables
            && $GLOBALS['maintenance_physical_attempts'] === $expectedCalls
            && $GLOBALS['maintenance_center_checkpoint_row']['lock_key'] === null
            && $GLOBALS['maintenance_music_calls'] === [
                null,
                ['gallery_id' => 1, 'track_id' => str_repeat('a', 32)],
                ['gallery_id' => 1, 'track_id' => str_repeat('b', 32)],
            ],
        'Persisted continuation must preserve both equal-text music events and finish with one separate verified job result.',
    );
    $repeatedStatus = maintenance_center_test_step_job();
    maintenance_center_test_assert(
        $repeatedStatus['activity'] === $status['activity']
            && $GLOBALS['maintenance_physical_attempts'] === $expectedCalls,
        'Retrying a terminal job must preserve its activity without running SQL again.',
    );

    // A blank executor activity leaves the informational fallback and warning separate.
    maintenance_center_test_seed_job(['media.attachment_usage']);
    $GLOBALS['maintenance_blank_activity_key'] = 'admin.maintenance_center.runtime.attachment_usage_progress';
    $GLOBALS['maintenance_attachment_usage_results'] = [$terminalUsage];
    $fallback = maintenance_center_test_step_job();
    unset($GLOBALS['maintenance_blank_activity_key']);
    maintenance_center_test_assert(
        count($fallback['activity']) === 2
            && $fallback['activity'][0]['message'] === 'Completed task: media.attachment_usage.'
            && $fallback['activity'][0]['level'] === 'info'
            && $fallback['activity'][0]['context'] === ['task' => 'media.attachment_usage']
            && $fallback['warnings'] === [[
                'code' => 'task_warning.media_attachment_usage.0', 'message' => $usageWarning,
            ]],
        'An absent terminal activity must use the existing fallback and keep the warning.',
    );

    $analyzeState = ['database.analyze' => ['tables' => $analyzeTables, 'cursor' => 0]];
    $resumedState = $analyzeState;
    $resumedState['database.analyze']['cursor'] = 1;
    maintenance_center_test_seed_job(['database.analyze'], $resumedState, [
        'operation' => 'ANALYZE', 'table' => 'analyze_early', 'started_at' => \Gallery\Core\now_sql(),
    ]);
    $recovered = maintenance_center_test_step_job();
    $recoveredState = maintenance_center_json_decode($GLOBALS['maintenance_center_checkpoint_row']['state_json']);
    maintenance_center_test_assert(
        $recovered['status'] === 'completed'
            && count($recovered['activity']) === 3
            && $recovered['activity'][0]['level'] === 'warning'
            && $recovered['activity'][0]['context'] === ['operation' => 'ANALYZE', 'table' => 'analyze_early']
            && $recovered['warnings'][0]['code'] === 'atomic_outcome_unknown.ANALYZE.analyze_early'
            && $recovered['activity'][1]['message'] === "ANALYZE TABLE completed for analyze_final ($tableBytes -> $tableBytes bytes reported)."
            && $recoveredState['execution']['atomic_inflight'] === null
            && $GLOBALS['maintenance_physical_attempts'] === [['ANALYZE', ['analyze_final']]],
        'Recovery must report the unknown result and execute only the next table once.',
    );

    maintenance_center_test_seed_job(['database.analyze'], $analyzeState);
    $beforeCancel = maintenance_center_test_step_job();
    $GLOBALS['maintenance_center_checkpoint_row']['cancel_requested'] = 1;
    $cancelled = maintenance_center_test_step_job();
    maintenance_center_test_assert(
        $cancelled['status'] === 'cancelled'
            && $cancelled['progress_percent'] === $beforeCancel['progress_percent']
            && $beforeCancel['progress_percent'] === 50.0
            && count($cancelled['activity']) === 2
            && $cancelled['activity'][0] === $beforeCancel['activity'][0]
            && $cancelled['activity'][1]['level'] === 'warning'
            && $GLOBALS['maintenance_center_checkpoint_row']['lock_key'] === null
            && $GLOBALS['maintenance_physical_attempts'] === [['ANALYZE', ['analyze_early']]],
        'Cancellation must preserve the previous checkpoint and stop before the next operation.',
    );

    maintenance_center_test_seed_job(['database.optimize']);
    $GLOBALS['maintenance_disabled_capability'] = 'advanced_database_maintenance';
    $skipped = maintenance_center_test_step_job();
    unset($GLOBALS['maintenance_disabled_capability']);
    $skippedState = maintenance_center_json_decode($GLOBALS['maintenance_center_checkpoint_row']['state_json']);
    maintenance_center_test_assert(
        $skipped['status'] === 'completed'
            && count($skipped['activity']) === 2
            && $skipped['activity'][0]['message'] === 'Skipped disabled task: database.optimize.'
            && $skipped['activity'][0]['level'] === 'info'
            && $skipped['activity'][0]['context'] === ['task' => 'database.optimize']
            && $skipped['warnings'][0]['code'] === 'feature_disabled.database_optimize'
            && $skippedState['execution']['task_states']['database.optimize']['skipped'] === true
            && $GLOBALS['maintenance_physical_attempts'] === [],
        'A disabled optional task must persist one skip activity and its warning without physical work.',
    );

    maintenance_center_test_seed_job(['database.analyze'], $analyzeState);
    $GLOBALS['maintenance_failed_table'] = 'analyze_early';
    $failedStatus = maintenance_center_test_step_job();
    unset($GLOBALS['maintenance_failed_table']);
    $failedState = maintenance_center_json_decode($GLOBALS['maintenance_center_checkpoint_row']['state_json']);
    maintenance_center_test_assert(
        $failedStatus['status'] === 'failed'
            && count($failedStatus['activity']) === 1
            && $failedStatus['activity'][0]['level'] === 'error'
            && $failedStatus['activity'][0]['context'] === ['task' => 'database.analyze']
            && $failedState['execution']['atomic_inflight']['table'] === 'analyze_early'
            && $failedState['execution']['task_states']['database.analyze']['cursor'] === 1
            && $GLOBALS['maintenance_physical_attempts'] === [['ANALYZE', ['analyze_early']]],
        'Physical failure must preserve its durable attempt and record one error activity.',
    );

    echo "Maintenance Center regression contracts passed.\n";
}
