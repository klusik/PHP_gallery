<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/telemetry_storage_compaction_database_test.php
 * Module Type: Database Regression Test
 * Purpose: Exercise populated telemetry upgrade and atomic archival on real engines.
 * Responsibilities:
 *   - Preserve aggregate identity, totals, segments and unknown metric dimensions.
 *   - Verify migration replay, compaction replay and rollback after insert failure.
 *   - Execute bounded query-metric UPSERTs against temporary private tables.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Supply the independently validated disposable fixture connection.
     * @return \PDO Connection whose telemetry tables are private temporary copies.
     */
    function db(): \PDO
    {
        return $GLOBALS['telemetry_compact_pdo'];
    }

    /**
     * Supply a deterministic timestamp to the settings owner.
     * @return string Local SQL timestamp.
     */
    function now_sql(): string
    {
        return '2026-01-02 00:00:00';
    }
}

namespace Gallery\Services {
    /**
     * Supply conclusive schema status for the private settings test table.
     * @return array{state:string} Current test schema status.
     */
    function presentation_telemetry_settings_schema_status(): array
    {
        return ['state' => $GLOBALS['telemetry_settings_fixture_schema'] ?? 'available'];
    }

    /**
     * Allow fixture reads only when schema observation is conclusive.
     * @param array{state:string} $status Observed schema status.
     * @param string $operation Owning operation.
     * @return bool Whether the schema is available.
     */
    function presentation_schema_render_available(array $status, string $operation): bool
    {
        return $status['state'] === 'available';
    }

    /**
     * Distinguish a missing fixture schema from an unknown one.
     * @param array{state:string} $status Observed schema status.
     * @return bool Whether a schema object is conclusively missing.
     */
    function schema_inspection_is_missing(array $status): bool
    {
        return $status['state'] === 'missing';
    }

    /**
     * Keep writes confined to the available private table.
     * @param array{state:string} $status Observed schema status.
     * @param string $operation Owning operation.
     * @param string $missingMessage Failure text for missing schema.
     * @param string $unknownMessage Failure text for unknown schema.
     * @return void Returns only when a write is allowed.
     */
    function presentation_schema_assert_write_available(
        array $status, string $operation, string $missingMessage, string $unknownMessage,
    ): void {
        if ($status['state'] !== 'available') {
            throw new \RuntimeException(
                schema_inspection_is_missing($status) ? $missingMessage : $unknownMessage,
            );
        }
    }
}

namespace {
    require_once __DIR__ . '/support/gallery_workflow_safety.php';
    require_once dirname(__DIR__) . '/app/models/telemetry.php';
    require_once dirname(__DIR__) . '/app/migrations.php';
    require_once dirname(__DIR__) . '/app/services/telemetry.php';
    require_once dirname(__DIR__) . '/app/services/telemetry_settings.php';
    use function GalleryWorkflow\check;
    use function GalleryWorkflow\fixtureDatabase;
    use function Gallery\Models\telemetry_model_rollup_daily;
    use function Gallery\Models\telemetry_model_compact_daily;

    if (!getenv('GALLERY_WORKFLOW_FIXTURE')) {
        $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
        echo
            ($required ? 'BLOCKED' : 'SKIP')
                . " telemetry compaction needs disposable database\n";
        exit($required ? 1 : 0);
    }
    $pdo = fixtureDatabase(
        (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
        (string) getenv('GALLERY_WORKFLOW_TOKEN'),
    );
    $GLOBALS['telemetry_compact_pdo'] = $pdo;
    $lightweightDefaults = [
        'telemetry_database_fingerprints_enabled' => '0',
        'telemetry_media_detail_enabled' => '0',
    ];
    $freshDetail = $pdo->query("SELECT setting_key, setting_value FROM telemetry_settings"
        . " WHERE setting_key IN ('telemetry_database_fingerprints_enabled', 'telemetry_media_detail_enabled')"
        . ' ORDER BY setting_key')->fetchAll(PDO::FETCH_KEY_PAIR);
    check($freshDetail === $lightweightDefaults, 'Fresh install must seed both benchmarked Lightweight flags.');
    // Shadow real fixture tables on this connection, isolating concurrent shards.
    $original = require
        dirname(__DIR__)
            . '/database/migrations/202605050002_anonymous_telemetry.php';
    foreach ($original as $sql) {
        if (
            preg_match(
                '/^CREATE TABLE IF NOT EXISTS telemetry_(hourly_metrics|daily_metrics|db_query_metrics|settings|events|sessions) /',
                $sql,
            ) === 1
        ) {
            // The permanent schema has foreign keys. These temporary test
            // tables exercise writes atomically without touching fixture rows.
            $definition = preg_replace('/,\s+CONSTRAINT [^\r\n,]+/', '', $sql);
            $pdo->exec(str_replace(
                'CREATE TABLE IF NOT EXISTS',
                'CREATE TEMPORARY TABLE',
                $definition,
            ));
        }
    }
    $lightweightMigration = require dirname(__DIR__)
        . '/database/migrations/202612190001_telemetry_lightweight_defaults.php';
    check(count($lightweightMigration) === 1, 'The upgrade must seed both flags atomically.');
    $readSettings = static fn(): array => $pdo->query(
        'SELECT setting_key, setting_value, updated_at FROM telemetry_settings ORDER BY setting_key',
    )->fetchAll(PDO::FETCH_ASSOC);
    $legacy = [
        'telemetry_respect_dnt' => '0',
        'telemetry_admin_excluded' => '1',
        'telemetry_performance_sample_rate' => '0.35',
        'telemetry_database_retention_days' => '11',
        'telemetry_raw_retention_days' => '23',
        'telemetry_hourly_retention_days' => '120',
        'telemetry_daily_retention_days' => '1200',
    ];
    $writeLegacy = $pdo->prepare(
        "INSERT INTO telemetry_settings VALUES (?, ?, '2026-01-01 01:00:00')",
    );
    foreach ([['1', '1', 'lightweight'], ['1', '0', 'off'], ['0', '1', 'lightweight']] as [$master, $database, $mode]) {
        $pdo->exec('DELETE FROM telemetry_settings');
        foreach ($legacy + ['telemetry_enabled' => $master, 'telemetry_database_enabled' => $database] as $key => $value) {
            $writeLegacy->execute([$key, $value]);
        }
        $before = $readSettings();
        \Gallery\Core\apply_migration_statement($pdo, $lightweightMigration[0]);
        $after = $readSettings();
        check(array_values(array_filter($after, static fn(array $row): bool =>
            !isset($lightweightDefaults[$row['setting_key']]))) === $before,
            'Legacy consent, SQL Off, privacy, sampling, retention and timestamps must survive.');
        \Gallery\Services\telemetry_settings_snapshot(true);
        $settings = \Gallery\Services\telemetry_settings_snapshot()['settings'];
        check(array_intersect_key($settings, $lightweightDefaults) === $lightweightDefaults
            && \Gallery\Services\telemetry_database_mode($settings) === $mode,
            'Upgrade settings must resolve to the intended SQL mode and aggregate-only media collection.');
        \Gallery\Core\apply_migration_statement($pdo, $lightweightMigration[0]);
        check($readSettings() === $after, 'Replay after an interrupted upgrade must preserve every setting.');
    }
    check(\Gallery\Services\telemetry_admin_setting_save('telemetry_database_mode', 'full') === 'full',
        'An administrator must be able to opt in to Full diagnostics.');
    $manuallyConfigured = $readSettings();
    \Gallery\Services\telemetry_settings_snapshot(true);
    $current = \Gallery\Services\telemetry_admin_editable_settings();
    check($current['telemetry_database_mode']['current'] === 'full'
        && $current['telemetry_media_detail_enabled']['current'] === '0',
        'A cold read must retain explicit Full diagnostics and independent aggregate-only media collection.');
    \Gallery\Core\apply_migration_statement($pdo, $lightweightMigration[0]);
    check($readSettings() === $manuallyConfigured, 'Reapplying the seed must respect a later explicit Full choice.');
    $pdo->exec('DELETE FROM telemetry_settings');
    \Gallery\Services\telemetry_settings_snapshot(true);

    // Same photo/hour/segment with different legacy browser dimensions must merge.
    $insert = $pdo->prepare(
        'INSERT INTO telemetry_hourly_metrics'
            . ' (bucket_start, metric_name, image_id, device_type, browser_family,'
            . ' sample_count, event_count, value_sum, value_min, value_max, updated_at)'
            . " VALUES ('2026-01-01 01:00:00', ?, 42, ?, ?, 1, 2, 3.5, 1, 4, NOW())",
    );
    $insert->execute(['photo.views', 'desktop', 'chrome']);
    $insert->execute(['photo.views', 'desktop', 'firefox']);
    $insert->execute(['photo.views', 'bot', 'chrome']);
    $insert->execute(['future.metric', 'desktop', 'chrome']);
    $insert->execute(['future.metric', 'desktop', 'firefox']);
    $columns = \Gallery\Models\telemetry_model_daily_columns();
    $pdo->exec(
        'INSERT INTO telemetry_daily_metrics ('
            . $columns
            . ') SELECT '
            . str_replace('bucket_date', 'DATE(bucket_start)', $columns)
            . ' FROM telemetry_hourly_metrics',
    );
    $migration = require
        dirname(__DIR__)
            . '/database/migrations/202610190001_telemetry_compact_indexes.php';
    foreach ($migration as $sql) {
        \Gallery\Core\apply_migration_statement($pdo, $sql);
    }
    foreach ($migration as $sql) {
        \Gallery\Core\apply_migration_statement($pdo, $sql);
    }
    check(
        (int) $pdo->query(
            'SELECT COUNT(*) FROM telemetry_hourly_metrics',
        )->fetchColumn() === 5,
        'Populated upgrade and DDL replay must preserve every hourly row.',
    );
    // The retained logical unique key must still reject duplicate aggregate identities.
    $duplicateRejected = false;
    try {
        $insert->execute(['photo.views', 'desktop', 'chrome']);
    } catch (PDOException) {
        $duplicateRejected = true;
    }
    check(
        $duplicateRejected,
        'Compact primary identity must retain logical uniqueness.',
    );
    telemetry_model_compact_daily('2026-01-01');
    check(
        (int) $pdo->query(
            'SELECT COUNT(*) FROM telemetry_daily_metrics',
        )->fetchColumn() === 4
            && (int) $pdo->query(
                'SELECT SUM(event_count) FROM telemetry_daily_metrics',
            )->fetchColumn() === 10,
        'Populated historical daily upgrade merges redundant dimensions without changing totals.',
    );
    telemetry_model_rollup_daily(
        '2026-01-01',
        '2026-01-01',
        '2026-01-02 00:00:00',
    );
    $rows = $pdo->query(
        'SELECT * FROM telemetry_daily_metrics ORDER BY metric_name, device_type, browser_family',
    )->fetchAll(PDO::FETCH_ASSOC);
    check(
        count($rows) === 4,
        'Known browser dimensions merge; bot and future dimensions remain.',
    );
    $desktop = $pdo->query(
        "SELECT * FROM telemetry_daily_metrics WHERE metric_name = 'photo.views' AND device_type = 'desktop'",
    )->fetch(PDO::FETCH_ASSOC);
    check(
        (int) $desktop['event_count'] === 4
            && (int) $desktop['sample_count'] === 2
            && (float) $desktop['value_sum'] === 7.0
            && (float) $desktop['value_min'] === 1.0
            && (float) $desktop['value_max'] === 4.0
            && (int) $desktop['image_id'] === 42,
        'Daily normalization preserves all measurements and photo ranking identity.',
    );
    telemetry_model_compact_daily('2026-01-01');
    telemetry_model_compact_daily('2026-01-01');
    check(
        (int) $pdo->query(
            'SELECT SUM(event_count) FROM telemetry_daily_metrics',
        )->fetchColumn() === 10,
        'Repeated compaction must neither lose nor duplicate counts.',
    );
    // Historical archive has no hourly source and must compact from daily data alone.
    $pdo->exec("UPDATE telemetry_daily_metrics SET bucket_date = '2025-12-01'");
    telemetry_model_compact_daily('2025-12-01');
    check(
        (int) $pdo->query(
            "SELECT SUM(event_count) FROM telemetry_daily_metrics WHERE bucket_date = '2025-12-01'",
        )->fetchColumn() === 10,
        'Expired hourly source cannot erase historical daily totals.',
    );
    telemetry_model_rollup_daily(
        '2026-01-01',
        '2026-01-01',
        '2026-01-02 00:00:00',
    );
    // A real driver failure after DELETE must roll the whole daily replacement back.
    $pdo->exec(
        'ALTER TABLE telemetry_daily_metrics ADD CONSTRAINT telemetry_fixture_event_cap CHECK (event_count <= 4)',
    );
    $pdo->exec(
        "UPDATE telemetry_hourly_metrics SET event_count = 9 WHERE metric_name = 'photo.views'",
    );
    $failed = false;
    try {
        telemetry_model_rollup_daily(
            '2026-01-01',
            '2026-01-01',
            '2026-01-02 00:00:00',
        );
    } catch (PDOException) {
        $failed = true;
    }
    check(
        $failed
            && (int) $pdo->query(
                "SELECT SUM(event_count) FROM telemetry_daily_metrics WHERE bucket_date = '2026-01-01'",
            )->fetchColumn() === 10,
        'Failed archival insert must restore the previous full daily partition.',
    );
    // All writes below use the existing temporary shadow table on the already
    // validated disposable connection. No production table is created or reset.
    $queryMetricBase = [
        '2026-01-01 02:00:00', 'batch-main', 'update', 'images',
        'aaaaaaaaaaaaaaaa', 2, 1, 1, 10, 8, 3, 4, '2026-01-01 02:01:00',
    ];
    $queryMetricSecond = $queryMetricBase;
    // Tuple positions are the thirteen model-owned INSERT columns.
    $queryMetricSecond[5] = 3;
    $queryMetricSecond[6] = 0;
    $queryMetricSecond[7] = 2;
    $queryMetricSecond[8] = 20;
    $queryMetricSecond[9] = 6;
    $queryMetricSecond[10] = 5;
    $queryMetricSecond[11] = 7;
    $queryMetricSecond[12] = '2026-01-01 02:02:00';
    $otherRoute = $queryMetricBase;
    $otherRoute[1] = 'batch-other';
    $otherFingerprint = $queryMetricBase;
    $otherFingerprint[4] = 'bbbbbbbbbbbbbbbb';
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates([
        $queryMetricBase, $queryMetricSecond, $otherRoute, $otherFingerprint,
    ]);
    $readQueryMetric = $pdo->prepare(
        'SELECT query_count, failed_count, slow_count, latency_ms_sum,'
            . ' latency_ms_max, rows_returned_sum, rows_affected_sum, updated_at'
            . ' FROM telemetry_db_query_metrics'
            . ' WHERE bucket_start = ? AND route_name = ? AND operation = ?'
            . ' AND table_name = ? AND query_fingerprint = ?',
    );
    $readQueryMetric->execute(array_slice($queryMetricBase, 0, 5));
    $sameStatement = $readQueryMetric->fetch(PDO::FETCH_NUM);
    check(
        is_array($sameStatement)
            && array_map('intval', array_slice($sameStatement, 0, 7))
                === [5, 1, 3, 30, 8, 8, 11]
            && $sameStatement[7] === '2026-01-01 02:02:00',
        'Same-key rows in one real UPSERT must add every counter, retain max and use the last supplied timestamp.',
    );
    foreach ([$otherRoute, $otherFingerprint] as $independentMetric) {
        $readQueryMetric->execute(array_slice($independentMetric, 0, 5));
        $independentRow = $readQueryMetric->fetch(PDO::FETCH_NUM);
        check(
            is_array($independentRow)
                && array_map('intval', array_slice($independentRow, 0, 7))
                    === [2, 1, 1, 10, 8, 3, 4]
                && $independentRow[7] === '2026-01-01 02:01:00',
            'Route and fingerprint identities must remain independent in a real multi-row UPSERT.',
        );
    }
    $boundaryBase = $queryMetricBase;
    $boundaryBase[1] = 'batch-boundary';
    $boundaryLast = $queryMetricSecond;
    $boundaryLast[1] = 'batch-boundary';
    // Exactly one row beyond the production row cap crosses a statement boundary.
    $batchRows = \Gallery\Models\TELEMETRY_MODEL_QUERY_METRIC_BATCH_ROWS;
    $boundaryRows = array_fill(0, $batchRows, $boundaryBase);
    $boundaryRows[] = $boundaryLast;
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregates($boundaryRows);
    $readQueryMetric->execute(array_slice($boundaryBase, 0, 5));
    $boundaryResult = $readQueryMetric->fetch(PDO::FETCH_NUM);
    check(
        is_array($boundaryResult)
            && array_map('intval', array_slice($boundaryResult, 0, 7)) === [
                $batchRows * 2 + 3, $batchRows, $batchRows + 2,
                $batchRows * 10 + 20, 8,
                $batchRows * 3 + 5, $batchRows * 4 + 7,
            ]
            && $boundaryResult[7] === '2026-01-01 02:02:00',
        'Real bounded UPSERTs must preserve exact sums and maximum across the configured statement boundary.',
    );
    $compatibilityMetric = $queryMetricBase;
    $compatibilityMetric[1] = 'batch-compatible';
    \Gallery\Models\telemetry_model_upsert_db_query_metric_aggregate($compatibilityMetric);
    // Historical writer omits the query_count column and contributes one query.
    $legacyMetric = array_merge(
        array_slice($compatibilityMetric, 0, 5),
        array_slice($compatibilityMetric, 6),
    );
    \Gallery\Models\telemetry_model_upsert_db_query_metric($legacyMetric);
    $readQueryMetric->execute(array_slice($compatibilityMetric, 0, 5));
    $compatibilityResult = $readQueryMetric->fetch(PDO::FETCH_NUM);
    check(
        is_array($compatibilityResult)
            && array_map('intval', array_slice($compatibilityResult, 0, 7))
                === [3, 2, 2, 20, 8, 6, 8]
            && $compatibilityResult[7] === '2026-01-01 02:01:00',
        'Single-aggregate and historical single-query writers must preserve their real SQL compatibility contracts.',
    );
    check(
        (int) $pdo->query('SELECT COUNT(*) FROM telemetry_db_query_metrics')->fetchColumn() === 5,
        'Same-key batch aggregation and compatibility calls must create exactly five independent identities.',
    );

    \Gallery\Services\telemetry_set_setting('telemetry_enabled', '1');
    check(\Gallery\Services\telemetry_setting('telemetry_enabled') === '1', 'Cold settings read confirms the stored value.');
    $pdo->beginTransaction();
    $pdo->exec("UPDATE telemetry_settings SET setting_value = '0' WHERE setting_key = 'telemetry_enabled'");
    check(\Gallery\Services\telemetry_setting('telemetry_enabled') === '0', 'Transactional settings bypass a previous snapshot.');
    \Gallery\Services\telemetry_set_setting('telemetry_within_transaction', '1');
    check(\Gallery\Services\telemetry_setting('telemetry_within_transaction') === '1', 'Readback sees the active transaction.');
    $pdo->rollBack();
    check(\Gallery\Services\telemetry_setting('telemetry_enabled') === '1'
        && \Gallery\Services\telemetry_setting('telemetry_within_transaction') === null,
        'Rolling back cannot publish uncommitted settings to the request snapshot.');
    foreach (['missing', 'unknown'] as $state) {
        $GLOBALS['telemetry_settings_fixture_schema'] = $state;
        check(\Gallery\Services\telemetry_settings_snapshot() === ['status' => $state, 'settings' => []],
            'Unavailable schema stays distinct from a missing preference or an explicit zero.');
    }
    unset($GLOBALS['telemetry_settings_fixture_schema']);

    $now = $pdo->query('SELECT NOW()')->fetchColumn();
    $bucket = substr($now, 0, 13) . ':00:00';
    $sessionHash = str_repeat('a', 16);
    $event = [
        $now, $now, 'public.page.viewed', 'client', $sessionHash, 'pg574-fixture',
        'gallery', 'gallery', null, null, 'direct', 'chrome', null, 'linux',
        'desktop', 'md', null, null, null, null, null, null, null, 'unknown',
        'unknown', null, null, '0.5000', null,
    ];
    $session = \Gallery\Services\telemetry_session_delta($sessionHash, 'public.page.viewed', $now, null, [
        'route_name' => 'gallery', 'gallery_id' => null, 'image_id' => null,
        'referrer_category' => 'direct', 'browser_family' => 'chrome',
        'browser_major_bucket' => null, 'os_family' => 'linux', 'device_type' => 'desktop',
        'viewport_class' => 'md', 'locale_bucket' => null, 'country_code' => null,
    ]);
    $metric = [
        $bucket, 'public.page_views', 'gallery', 'gallery', 0, 0, 'unknown', 'unknown', 'desktop', 'unknown',
        '', 'unknown', 'unknown', 'unknown', 1, 1, '1.0000', '1.0000', '1.0000', $now,
    ];
    \Gallery\Models\telemetry_model_store_collection([$event, $event], [$session, $session], [$metric, $metric]);
    $storedSession = $pdo->query('SELECT page_view_count, bounced FROM telemetry_sessions')->fetch(PDO::FETCH_NUM);
    check(array_map('intval', $storedSession) === [2, 0]
        && (int) $pdo->query('SELECT COUNT(*) FROM telemetry_events')->fetchColumn() === 2,
        'One multi-row write keeps raw ordering semantics and increments the shared session exactly twice.');
    $metricFailure = $metric;
    $metricFailure[1] = null; // Reject the hourly statement after the other two stores have written.
    try {
        \Gallery\Models\telemetry_model_store_collection([$event], [$session], [$metricFailure]);
        throw new RuntimeException('Expected an hourly database constraint error.');
    } catch (PDOException) {
        check(!$pdo->inTransaction()
            && (int) $pdo->query('SELECT COUNT(*) FROM telemetry_events')->fetchColumn() === 2
            && (int) $pdo->query('SELECT page_view_count FROM telemetry_sessions')->fetchColumn() === 2,
            'A failed hourly write rolls back raw history and session changes.');
    }

    $oldDay = $pdo->query('SELECT DATE_SUB(CURDATE(), INTERVAL 9 DAY)')->fetchColumn();
    $cutoff = $pdo->query('SELECT DATE_SUB(CURDATE(), INTERVAL 1 DAY)')->fetchColumn();
    $historical = $metric;
    $historical[0] = $oldDay . ' 11:00:00';
    $historical[1] = 'media.thumbnail.bytes';
    $historical[8] = 'bot';
    $historical[16] = $historical[17] = $historical[18] = '823.0000';
    \Gallery\Models\telemetry_model_upsert_hourly_metrics([$historical]);
    telemetry_model_rollup_daily($oldDay, $oldDay, $now);
    $hourlyTrend = \Gallery\Models\telemetry_model_report_daily_trends(12);
    $archivedTrend = \Gallery\Models\telemetry_model_report_daily_trends(12, 'all', $cutoff, 7);
    check($hourlyTrend === $archivedTrend
        && (int) $archivedTrend[0]['image_bytes'] === 823,
        'Trend parity covers media bytes and excludes the overlapping old hourly source.');
    $pdo->prepare('DELETE FROM telemetry_hourly_metrics WHERE bucket_start = ?')->execute([$historical[0]]);
    $archivedAfterPurge = \Gallery\Models\telemetry_model_report_daily_trends(12, 'all', $cutoff, 7);
    check($archivedAfterPurge === $archivedTrend
        && \Gallery\Models\telemetry_model_report_daily_trends(12, 'non_bot', $cutoff, 7)[0]['report_date']
            !== $oldDay,
        'Purged hourly data remains visible in finalized daily totals with the original segment.');
    echo "telemetry_storage_compaction_database_test: ok\n";
}
