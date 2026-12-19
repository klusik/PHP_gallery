<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/telemetry_database_observer_contract_test.php
 * Module Type: Regression Test
 *
 * Purpose:
 *   Protects central privacy-safe database query telemetry and recursion suppression.
 *
 * Responsibilities:
 *   - Verify normal and Admin PDO paths observe executed statements centrally
 *   - Verify request-local aggregation stores only safe SQL shape metadata
 *   - Verify SELECT rowCount values are not misreported as rows returned
 *   - Verify telemetry's own tables are excluded from observation
 *   - Verify shutdown-style persistence is suppression guarded and batched by fingerprint
 *
 * Author:
 *   Rudolf Klusal
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return deterministic request data for the isolated observer fixture.
     *
     * @param ?string $bucket Request-data bucket requested by the service.
     * @return array{page:string}|array<never,never> Gallery route data or an empty bucket.
     */
    function request_data(?string $bucket = null): array
    {
        return $bucket === 'query' ? ['page' => 'gallery'] : [];
    }

    /** Return deterministic persistence time for the isolated observer fixture.
     *
     * @return string Fixed SQL datetime used for observer records.
     */
    function now_sql(): string
    {
        return '2026-09-19 09:00:00';
    }
}

namespace Gallery\Core {
    /** Capture prepared telemetry statements without connecting to a database. */
    class TelemetryObserverFixturePDO extends \PDO
    {
        /**
         * Construct an isolated PDO boundary without opening a connection.
         * @return void Initializes only the fixture object.
         */
        public function __construct()
        {
        }

        /**
         * Capture generated SQL and return an execution recorder.
         * @param string $query Model-owned SQL statement.
         * @param array<int|string,int|string|bool> $options Unused driver options.
         * @return \PDOStatement|false Fixture execution recorder.
         */
        public function prepare(string $query, array $options = []): \PDOStatement|false
        {
            $GLOBALS['telemetry_db_observer_fixture_sql'][] = $query;
            return new TelemetryObserverFixtureStatement();
        }

        /**
         * Serve the real settings owner's bulk read separately from writes.
         * @param string $query Model-owned settings query.
         * @param ?int $fetchMode Unused fixture fetch mode.
         * @param int|string|object{}|array<array-key,mixed> ...$fetchModeArgs Unused column index, class, object or constructor arguments.
         * @return \PDOStatement|false Fixture settings result.
         */
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
        {
            return new TelemetryObserverFixtureStatement();
        }

        /**
         * Report that the isolated autocommit fixture owns no transaction.
         * @return bool False because this fixture never starts transactions.
         */
        public function inTransaction(): bool
        {
            return false;
        }
    }

    /** Record real model execution parameters and exercise observer suppression. */
    class TelemetryObserverFixtureStatement extends \PDOStatement
    {
        /**
         * Construct a statement recorder without a native prepared statement.
         * @return void Initializes only the fixture object.
         */
        public function __construct()
        {
        }

        /**
         * Return the durable settings rows visible to this request.
         * @param int $mode Unused fixture fetch mode.
         * @param int|string|object{}|array<array-key,mixed> ...$args Unused column index, class, object or constructor arguments.
         * @return list<array{setting_key:string,setting_value:string}> Fixture settings.
         */
        public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
        {
            $rows = [];
            foreach ($GLOBALS['telemetry_db_observer_fixture_settings'] as $key => $value) {
                $rows[] = ['setting_key' => $key, 'setting_value' => $value];
            }
            return $rows;
        }

        /**
         * Capture a batch or inject an execution failure.
         * @param list<string|int>|null $params Flattened aggregate parameters.
         * @return bool True after recording; injected failures throw.
         */
        public function execute(?array $params = null): bool
        {
            $failures = &$GLOBALS['telemetry_db_observer_fixture_failures'];
            if (is_array($failures) && $failures !== []) {
                $failure = array_shift($failures);
                if ($failure instanceof \Throwable) {
                    throw $failure;
                }
            }
            if (!empty($GLOBALS['telemetry_db_observer_fixture_fail'])) {
                throw new \RuntimeException('private driver error');
            }
            $GLOBALS['telemetry_db_observer_fixture_batches'][] = $params;
            // Each row has thirteen schema columns, matching the model INSERT.
            foreach (array_chunk($params ?? [], 13) as $row) {
                $GLOBALS['telemetry_db_observer_fixture_writes'][] = $row;
            }
            \Gallery\Services\telemetry_observe_db_query(
                'INSERT INTO images (filename) VALUES (?)', 3.0, true, 1, null,
            );
            return true;
        }
    }

    /**
     * Supply the isolated PDO boundary to the real telemetry model.
     * @return \PDO Capturing fixture connection.
     */
    function db(): \PDO
    {
        return new TelemetryObserverFixturePDO();
    }
}

namespace Gallery\Services {
    /** Keep the telemetry capability enabled for the isolated fixture.
     *
     * @param string $feature Capability identifier queried by the service.
     * @return bool True only for the telemetry capability.
     */
    function feature_capability_effective_enabled(string $feature): bool
    {
        return $feature === 'telemetry';
    }

    /** Report the complete telemetry schema as available for the fixture.
     *
     * @return true The fixture provides every schema shape used by the observer.
     */
    function telemetry_schema_ready(): bool
    {
        return true;
    }

    /** Supply the confirmed schema state used by the real settings owner.
     *
     * @return array{state:string} Available fixture settings schema.
     */
    function presentation_telemetry_settings_schema_status(): array
    {
        return ['state' => 'available'];
    }

    /**
     * Admit the verified settings schema.
     * @param array{state:string} $status Schema observation.
     * @param string $operation Owning operation.
     * @return bool Whether the schema is available.
     */
    function presentation_schema_render_available(array $status, string $operation): bool
    {
        return $status['state'] === 'available';
    }

    /**
     * Normalize one bounded identifier for the isolated fixture.
     *
     * @param string|int|float|bool|\Stringable|null $value Identifier value before normalization.
     * @param int $maxLength Maximum normalized identifier length.
     * @return string|null Normalized identifier, or null when it is empty.
     */
    function telemetry_short_identifier(
        mixed $value,
        int $maxLength = 80,
    ): ?string {
        $text = trim((string) $value);
        return $text === '' ? null : substr($text, 0, $maxLength);
    }

    /** Capture centralized incident observations without database or log writes.
     *
     * @param string $eventKey Bounded operational incident key.
     * @param string $reason Fixed incident reason code.
     * @param array<string,int|string> $diagnostics Privacy-safe scalar diagnostics.
     * @param string $severity Incident severity.
     * @param string $scope Stable bounded incident scope.
     * @return void Records the call in the isolated fixture.
     */
    function admin_log_incident_observe(
        string $eventKey,
        string $reason,
        array $diagnostics = [],
        string $severity = 'warning',
        string $scope = 'default',
    ): void {
        $GLOBALS['telemetry_db_observer_incident_active'] = true;
        $GLOBALS['telemetry_db_observer_incidents'][] = [
            $eventKey,
            $reason,
            $diagnostics,
            $severity,
            $scope,
        ];
    }

    /** Capture centralized incident recovery without database or log writes.
     *
     * @param string $eventKey Bounded operational incident key.
     * @param string $scope Stable bounded incident scope.
     * @return void Records the call in the isolated fixture.
     */
    function admin_log_incident_recover(
        string $eventKey,
        string $scope = 'default',
    ): void {
        if (!empty($GLOBALS['telemetry_db_observer_incident_active'])) {
            $GLOBALS['telemetry_db_observer_incident_active'] = false;
            $GLOBALS['telemetry_db_observer_recoveries'][] = [$eventKey, $scope];
        }
    }
}

namespace {
    require_once __DIR__ . '/support/php_source.php';
    use function Gallery\Services\telemetry_database_observer_state;
    use function Gallery\Services\telemetry_flush_db_query_buffer;
    use function Gallery\Services\telemetry_observe_db_query;
    use function Gallery\Services\telemetry_sql_fingerprint;

    /**
     * Throw when one database-observer contract fails.
     *
     * @param bool $condition Whether the contract assertion passed.
     * @param string $label Failure message identifying the violated contract.
     * @return void
     */
    function telemetry_database_observer_contract_assert(
        bool $condition,
        string $label,
    ): void {
        if (!$condition) {
            throw new RuntimeException($label);
        }
    }

    $root = dirname(__DIR__);
    require_once $root . '/app/models/telemetry.php';
    require_once $root . '/app/services/telemetry_settings.php';
    require_once $root . '/app/services/database_observer.php';

    unset($GLOBALS['cms_telemetry_database_observer_state']);
    $GLOBALS['telemetry_db_observer_fixture_writes'] = [];
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [];
    $GLOBALS['telemetry_db_observer_incidents'] = [];
    $GLOBALS['telemetry_db_observer_recoveries'] = [];
    $GLOBALS['telemetry_db_observer_incident_active'] = false;
    $GLOBALS['telemetry_db_observer_fixture_settings'] = [
        'telemetry_enabled' => '1',
        'telemetry_database_enabled' => '1',
        'telemetry_database_fingerprints_enabled' => '1',
        'telemetry_slow_query_threshold_ms' => '250',
    ];

    telemetry_observe_db_query(
        "SELECT id FROM images WHERE email = 'private@example.invalid' AND id = 123",
        10.4,
        true,
        99,
        null,
    );
    telemetry_observe_db_query(
        "SELECT id FROM images WHERE email = 'another@example.invalid' AND id = 456",
        300.2,
        true,
        88,
        null,
    );
    telemetry_observe_db_query(
        "UPDATE galleries SET title = 'Private title' WHERE id = 5",
        21.0,
        false,
        0,
        'driver detail that must not persist',
    );
    telemetry_observe_db_query(
        'INSERT INTO images (filename) VALUES (?)',
        12.0,
        true,
        3,
        null,
    );
    telemetry_observe_db_query(
        'INSERT INTO telemetry_events (event_name) VALUES (?)',
        8.0,
        true,
        1,
        null,
    );

    $state = &telemetry_database_observer_state();
    telemetry_database_observer_contract_assert(
        count($state['buffer']) === 3,
        'Equivalent SELECT shapes must aggregate while telemetry table writes remain excluded.',
    );

    $bufferJson = json_encode(
        $state['buffer'],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    telemetry_database_observer_contract_assert(
        is_string($bufferJson),
        'Observer buffer must be serializable for the isolated fixture.',
    );
    telemetry_database_observer_contract_assert(
        !str_contains($bufferJson, 'private@example.invalid'),
        'Observer buffer must never retain SQL string literals.',
    );
    telemetry_database_observer_contract_assert(
        !str_contains($bufferJson, 'Private title'),
        'Observer buffer must never retain user-entered SQL values.',
    );
    telemetry_database_observer_contract_assert(
        !str_contains($bufferJson, 'driver detail'),
        'Observer buffer must never retain database error text.',
    );

    $selectRows = array_values(array_filter(
        $state['buffer'],
        static fn(array $row): bool => ($row['operation'] ?? '') === 'select',
    ));
    telemetry_database_observer_contract_assert(
        count($selectRows) === 1,
        'Equivalent SELECT literals must collapse to one fingerprint bucket.',
    );
    telemetry_database_observer_contract_assert(
        (int) $selectRows[0]['query_count'] === 2,
        'Equivalent SELECT executions must aggregate query count in memory.',
    );
    telemetry_database_observer_contract_assert(
        (int) $selectRows[0]['slow_count'] === 1,
        'Slow threshold must be applied per execution before aggregation.',
    );
    telemetry_database_observer_contract_assert(
        (int) $selectRows[0]['rows_returned_sum'] === 0,
        'PDO rowCount must not be treated as portable SELECT rows returned.',
    );
    telemetry_database_observer_contract_assert(
        (int) $selectRows[0]['latency_ms_max'] === 300,
        'Aggregate must retain the maximum rounded query latency.',
    );

    $fingerprintA = telemetry_sql_fingerprint(
        "SELECT id FROM images WHERE email = 'private@example.invalid' AND id = 123",
    );
    $fingerprintB = telemetry_sql_fingerprint(
        "SELECT id FROM images WHERE email = 'other@example.invalid' AND id = 999",
    );
    telemetry_database_observer_contract_assert(
        $fingerprintA === $fingerprintB
            && preg_match('/^[a-f0-9]{16}$/', $fingerprintA) === 1,
        'SQL fingerprint must be stable across literal values and expose only a short hash.',
    );

    telemetry_flush_db_query_buffer();
    $state = &telemetry_database_observer_state();
    telemetry_database_observer_contract_assert(
        count($GLOBALS['telemetry_db_observer_fixture_writes']) === 3,
        'Flush must persist one row per request-local aggregate bucket.',
    );
    telemetry_database_observer_contract_assert(
        $state['buffer'] === [],
        'Successful flush must clear the request-local aggregate buffer.',
    );
    telemetry_database_observer_contract_assert(
        $state['suppressed'] === false,
        'Observer suppression must be released after flush.',
    );

    telemetry_database_observer_contract_assert(
        count($GLOBALS['telemetry_db_observer_fixture_batches']) === 1
            && count($GLOBALS['telemetry_db_observer_fixture_batches'][0]) === 39,
        'Three aggregates must share one statement with thirteen bound fields each.',
    );
    $selectWrite = $GLOBALS['telemetry_db_observer_fixture_writes'][0];
    telemetry_database_observer_contract_assert(
        array_slice($selectWrite, 5, 7) === [2, 0, 1, 310, 300, 0, 0],
        'Batching must retain exact SELECT counts, rounded sums/max and portable row semantics.',
    );
    telemetry_database_observer_contract_assert(
        array_slice($GLOBALS['telemetry_db_observer_fixture_writes'][1], 5, 7)
            === [1, 1, 0, 21, 21, 0, 0]
            && array_slice($GLOBALS['telemetry_db_observer_fixture_writes'][2], 5, 7)
                === [1, 0, 0, 12, 12, 0, 3],
        'Failure and affected-row counters must survive batch flattening exactly.',
    );
    telemetry_database_observer_contract_assert(
        substr_count($GLOBALS['telemetry_db_observer_fixture_sql'][0], '?')
            === count($GLOBALS['telemetry_db_observer_fixture_batches'][0]),
        'Generated placeholders must match the complete flattened parameter list.',
    );
    $batchRow = $selectWrite;
    $batchLimit = \Gallery\Models\TELEMETRY_MODEL_QUERY_METRIC_BATCH_ROWS;
    $GLOBALS['telemetry_db_observer_fixture_batches'] = [];
    // One row beyond the configured bound must require exactly two statements.
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
        array_fill(0, $batchLimit + 1, $batchRow),
    );
    telemetry_database_observer_contract_assert(
        array_map('count', $GLOBALS['telemetry_db_observer_fixture_batches'])
            === [$batchLimit * count($batchRow), count($batchRow)],
        'A boundary overflow must preserve every row in two bounded executions.',
    );
    $beforeEmpty = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates([]);
    $rejected = false;
    try {
        \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
            [$batchRow, []],
        );
    } catch (\InvalidArgumentException) {
        $rejected = true;
    }
    telemetry_database_observer_contract_assert(
        $rejected && count($GLOBALS['telemetry_db_observer_fixture_sql']) === $beforeEmpty,
        'Empty batches perform no SQL and malformed later rows must reject before any write.',
    );

    $makePdoFailure = static function (
        string $sqlState,
        int $driverCode,
    ): \PDOException {
        $exception = new \PDOException('private driver details');
        $exception->errorInfo = [$sqlState, $driverCode, 'private driver details'];
        return $exception;
    };
    $writesBeforeRetry = count($GLOBALS['telemetry_db_observer_fixture_writes']);
    $statementsBeforeRetry = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [
        $makePdoFailure('40001', 1213),
    ];
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
        [$batchRow],
    );
    telemetry_database_observer_contract_assert(
        count($GLOBALS['telemetry_db_observer_fixture_sql'])
            === $statementsBeforeRetry + 2
            && count($GLOBALS['telemetry_db_observer_fixture_writes'])
                === $writesBeforeRetry + 1,
        'A known deadlock must retry only its atomic statement once and persist one copy.',
    );

    $statementsBeforeExhaustion = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [
        $makePdoFailure('40001', 1213),
        $makePdoFailure('40001', 1213),
    ];
    $retryExhausted = false;
    try {
        \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
            [$batchRow],
        );
    } catch (\PDOException) {
        $retryExhausted = true;
    }
    telemetry_database_observer_contract_assert(
        $retryExhausted
            && count($GLOBALS['telemetry_db_observer_fixture_sql'])
                === $statementsBeforeExhaustion + 2,
        'Repeated deadlocks must stop after the single allowed retry.',
    );

    $writesBeforeChunks = count($GLOBALS['telemetry_db_observer_fixture_writes']);
    $statementsBeforeChunks = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [
        null,
        $makePdoFailure('HY000', 1205),
    ];
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
        array_fill(0, $batchLimit + 1, $batchRow),
    );
    telemetry_database_observer_contract_assert(
        count($GLOBALS['telemetry_db_observer_fixture_sql'])
            === $statementsBeforeChunks + 3
            && count($GLOBALS['telemetry_db_observer_fixture_writes'])
                === $writesBeforeChunks + $batchLimit + 1,
        'A later chunk retry must not replay a previously committed 64-row chunk.',
    );

    $writesBeforePermanent = count($GLOBALS['telemetry_db_observer_fixture_writes']);
    $statementsBeforePermanent = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [
        $makePdoFailure('42S02', 1146),
    ];
    $permanentFailurePropagated = false;
    try {
        \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates(
            [$batchRow],
        );
    } catch (\PDOException) {
        $permanentFailurePropagated = true;
    }
    telemetry_database_observer_contract_assert(
        $permanentFailurePropagated
            && count($GLOBALS['telemetry_db_observer_fixture_sql'])
                === $statementsBeforePermanent + 1
            && count($GLOBALS['telemetry_db_observer_fixture_writes'])
                === $writesBeforePermanent,
        'A missing telemetry table must not be retried or counted as persisted.',
    );

    telemetry_observe_db_query('SELECT id FROM images', 1.0, true);
    $statementsBeforeAmbiguous = count($GLOBALS['telemetry_db_observer_fixture_sql']);
    $GLOBALS['telemetry_db_observer_fixture_failures'] = [
        $makePdoFailure('08S01', 2013),
    ];
    telemetry_flush_db_query_buffer();
    telemetry_database_observer_contract_assert(
        $state['buffer'] === []
            && $state['suppressed'] === false,
        'Ambiguous persistence failure must be dropped, fail open and release suppression.',
    );
    telemetry_database_observer_contract_assert(
        count($GLOBALS['telemetry_db_observer_fixture_sql'])
            === $statementsBeforeAmbiguous + 1,
        'A lost connection reply must not be retried because commit outcome is ambiguous.',
    );
    $incident = $GLOBALS['telemetry_db_observer_incidents'][0] ?? null;
    telemetry_database_observer_contract_assert(
        is_array($incident)
            && $incident[1] === 'write_failed_connection'
            && ($incident[2]['sqlstate'] ?? null) === '08S01'
            && ($incident[2]['driver_code'] ?? null) === 2013
            && !isset($incident[2]['exception'], $incident[2]['message']),
        'Failure diagnostics must expose bounded PDO codes without exception text.',
    );

    // A later PHP request gets fresh request-local state but must still recover
    // the incident that the central checkpoint persisted in the prior request.
    unset($GLOBALS['cms_telemetry_database_observer_state']);
    telemetry_observe_db_query('SELECT id FROM images WHERE id = 2', 1.0, true);
    telemetry_flush_db_query_buffer();
    $recoveredState = &telemetry_database_observer_state();
    telemetry_database_observer_contract_assert(
        $recoveredState['suppressed'] === false
            && $GLOBALS['telemetry_db_observer_incident_active'] === false
            && $GLOBALS['telemetry_db_observer_recoveries']
                === [['telemetry.database_observer_flush_failed', 'default']],
        'A later request must close a persisted incident after a successful flush.',
    );

    unset($GLOBALS['cms_telemetry_database_observer_state']);
    $GLOBALS['telemetry_db_observer_fixture_settings']['telemetry_database_enabled'] = '0';
    \Gallery\Services\telemetry_settings_snapshot(true);
    telemetry_observe_db_query(
        'SELECT id FROM images WHERE id = 1',
        1.0,
        true,
        1,
        null,
    );
    $disabledState = &telemetry_database_observer_state();
    telemetry_database_observer_contract_assert(
        $disabledState['buffer'] === [],
        'Disabled database telemetry must not allocate query aggregates.',
    );

    unset($GLOBALS['cms_telemetry_database_observer_state']);
    $GLOBALS['telemetry_db_observer_fixture_settings'] = [
        'telemetry_enabled' => '0',
        'telemetry_database_enabled' => '1',
        'telemetry_slow_query_threshold_ms' => '250',
    ];
    \Gallery\Services\telemetry_settings_snapshot(true);
    telemetry_observe_db_query(
        'SELECT id FROM galleries WHERE id = 1',
        1.0,
        true,
        1,
        null,
    );
    $masterDisabledState = &telemetry_database_observer_state();
    telemetry_database_observer_contract_assert(
        $masterDisabledState['buffer'] === [],
        'Telemetry master switch must disable the database observer even when its sub-switch remains enabled.',
    );

    $databaseSource = (string) file_get_contents($root . '/app/database.php');
    $modelSource = (string) file_get_contents($root
        . '/app/models/telemetry.php');
    telemetry_database_observer_contract_assert(
        php_source_contains(
            $databaseSource,
            'class TelemetryPDOStatement extends PDOStatement',
        )
            && php_source_contains($databaseSource, 'class TelemetryPDO extends PDO')
            && php_source_contains(
                $databaseSource,
                '$pdoClass = $traceActive ? AdminTestRunPDO::class : TelemetryPDO::class;',
            )
            && php_source_contains(
                $databaseSource,
                '$statementClass = $traceActive ? AdminTestRunPDOStatement::class : TelemetryPDOStatement::class;',
            )
            && php_source_contains($databaseSource, 'telemetry_observe_db_query'),
        'Normal and Admin PDO execution paths must dispatch central query observations without patching models individually.',
    );
    telemetry_database_observer_contract_assert(
        php_source_contains(
            $modelSource,
            'function telemetry_model_upsert_db_query_metric_aggregate(array $params): void',
        )
            && php_source_contains(
                $modelSource,
                'query_count = query_count + VALUES(query_count)',
            ),
        'Database telemetry persistence must accept request-local aggregate counts instead of one write per executed query.',
    );

    unset($GLOBALS['cms_telemetry_database_observer_state']);
    $GLOBALS['telemetry_db_observer_fixture_settings'] = [
        'telemetry_enabled' => '1',
        'telemetry_database_enabled' => '1',
    ];
    \Gallery\Services\telemetry_settings_snapshot(true);
    telemetry_observe_db_query('SELECT id FROM images', 300, true);
    telemetry_observe_db_query('SELECT id FROM galleries WHERE id = 227', 20, false);
    $lightweight = array_values(telemetry_database_observer_state()['buffer']);
    telemetry_database_observer_contract_assert(
        count($lightweight) === 1
            && $lightweight[0]['query_fingerprint'] === '' && $lightweight[0]['table_name'] === ''
            && $lightweight[0]['query_count'] === 2 && $lightweight[0]['failed_count'] === 1
            && $lightweight[0]['slow_count'] === 1 && $lightweight[0]['latency_ms_sum'] === 320
            && $lightweight[0]['latency_ms_max'] === 300,
        'Default Lightweight collection must keep exact route totals without exposing fingerprints.',
    );
    telemetry_flush_db_query_buffer();

    $adminControllerSource = (string) file_get_contents($root
        . '/app/controllers/admin_telemetry.php');
    $adminViewSource = (string) file_get_contents($root
        . '/app/views/admin_telemetry.php');
    telemetry_database_observer_contract_assert(
        php_source_contains(
            $adminControllerSource,
            "telemetry_setting_enabled('telemetry_enabled', '0')",
        )
            && php_source_contains(
                $adminControllerSource,
                "telemetry_setting_enabled('telemetry_database_enabled', '1')",
            )
            && php_source_contains(
                $adminControllerSource,
                'admin.telemetry.export.no_samples',
            )
            && php_source_contains($adminViewSource, "'database_scope_note'")
            && php_source_contains($adminViewSource, '$dbQueryCountDisplay'),
        'Database telemetry reporting must honor the master/database switches, distinguish Disabled/No samples, and disclose the central PDO privacy scope.',
    );

    echo "telemetry_database_observer_contract_test: ok\n";
}
