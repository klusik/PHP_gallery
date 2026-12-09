<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_export_selection_test.php
 * Module Type: Regression Test
 * Purpose: Exercise scoped diagnostic text exports against a disposable SQLite log table.
 * Responsibilities:
 *   - Verify whole-group expansion, selection deduplication and invalid identity rejection.
 *   - Verify filtered keyset exports across batch boundaries and timestamp ties.
 *   - Preserve escaped native download and selection markup.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return the disposable log-export database owned by this test process.
     * @return \PDO In-memory SQLite fixture, never an installation database.
     */
    function db(): \PDO
    {
        return $GLOBALS['log_export_fixture'];
    }

    /**
     * Escape fixture view values with the production HTML escaping semantics.
     * @param string $value Untrusted presentation text.
     * @return string HTML-safe UTF-8 text.
     */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

namespace {
    /**
     * Bound worker opportunities for one in-memory complete export fixture.
     * Type: int. Units: maintenance slices. Scope: one isolated export job test.
     * Consumers: complete log export worker regression.
     * Rationale: this is far above the expected slice count for 520 fixture rows.
     * Value: 100 worker calls before the fixture treats a job as stalled.
     */
    const ADMIN_LOG_EXPORT_JOB_TEST_MAX_SLICES = 100;

    /** Adapt the model's MySQL column inventory to the disposable SQLite schema. */
    final class AdminLogExportFixturePdo extends \PDO
    {
        /**
         * Initialize a disposable relational fixture with associative row results.
         * @return void Creates only an in-memory database.
         */
        public function __construct()
        {
            parent::__construct('sqlite::memory:', null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $this->sqliteCreateFunction(
                'CONCAT_WS',
                static fn(string $separator, mixed ...$values): string =>
                    implode($separator, array_map(
                        static fn(mixed $value): string => (string) $value,
                        $values,
                    )),
                -1,
            );
            $this->sqliteCreateFunction(
                'SHA2',
                static fn(string $value, int $bits): string =>
                    $bits === 256 ? hash('sha256', $value) : '',
                2,
            );
        }

        /**
         * Translate MySQL schema observation while executing all export reads unchanged.
         * @param string $query Model-owned SQL query.
         * @param int|null $fetchMode Optional PDO fetch mode.
         * @param int|string $fetchModeArgs Additional fetch-mode arguments forwarded unchanged.
         * @return \PDOStatement|false Executed SQLite statement, or the PDO failure result.
         */
        public function query(
            string $query,
            ?int $fetchMode = null,
            mixed ...$fetchModeArgs,
        ): \PDOStatement|false {
            if ($query === 'SHOW COLUMNS FROM admin_logs') {
                $query = "SELECT name AS Field FROM pragma_table_info('admin_logs')";
            }
            return $fetchMode === null
                ? parent::query($query)
                : parent::query($query, $fetchMode, ...$fetchModeArgs);
        }
    }

    /**
     * Fail when a scoped export violates its observable data contract.
     * @param bool $condition Expected invariant.
     * @param string $message Diagnostic shown on failure.
     * @return void Returns only when the invariant holds.
     */
    function assert_log_export(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    /**
     * Advance one isolated complete export until it reaches a terminal state.
     * @param string $jobId Generated test job identifier.
     * @return array<string,mixed> Safe owner-scoped terminal status.
     */
    function finish_admin_log_export_job(string $jobId): array
    {
        for ($slice = 0; $slice < ADMIN_LOG_EXPORT_JOB_TEST_MAX_SLICES; $slice++) {
            $status = \Gallery\Services\admin_log_export_job_status(
                $jobId,
                7,
            );
            if (is_array($status)
                && in_array(
                    (string) ($status['status'] ?? ''),
                    ['completed', 'failed'],
                    true,
                )) {
                return $status;
            }
            \Gallery\Services\admin_log_export_job_process_one($jobId);
        }
        throw new \RuntimeException('Complete export fixture exceeded its slice bound.');
    }

    /**
     * Read emitted diagnostic IDs without depending on translated report labels.
     * @param string $text Complete diagnostic export.
     * @return array<int,int> Ordered emitted log IDs.
     */
    function log_export_ids(string $text): array
    {
        preg_match_all('/^ID: ([0-9]+)$/m', $text, $matches);
        return array_map('intval', $matches[1]);
    }

    require_once __DIR__ . '/../app/models/admin_logs.php';
    require_once __DIR__ . '/../app/models/admin_log_exports.php';
    require_once __DIR__ . '/../app/models/admin_log_export_jobs.php';
    require_once __DIR__ . '/../app/services/logs.php';
    require_once __DIR__ . '/../app/services/admin_log_exports.php';
    $jobRoot = sys_get_temp_dir()
        . '/admin-log-export-jobs-'
        . bin2hex(random_bytes(12));
    if (!mkdir($jobRoot, 0700)) {
        throw new \RuntimeException('Could not allocate isolated export state.');
    }
    /**
     * Route export job storage into a newly created selection fixture.
     * Type: string. Units: absolute path. Scope: this selection test process.
     * Consumers: production export storage policy and fixture cleanup.
     * Rationale: private storage keeps selection fixtures outside installation data.
     */
    define('ADMIN_LOG_EXPORT_JOB_TEST_ROOT', $jobRoot);
    require_once __DIR__ . '/../app/services/admin_log_export_jobs.php';
    require_once __DIR__ . '/../app/views/admin_logs.php';

    $database = new AdminLogExportFixturePdo();
    $GLOBALS['log_export_fixture'] = $database;
    $database->exec(
        'CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)',
    );
    $database->exec("INSERT INTO users VALUES (1, 'operator')");
    $database->exec(
        'CREATE TABLE admin_logs (id INTEGER PRIMARY KEY, user_id INTEGER, created_at TEXT, status TEXT, event_key TEXT, level TEXT, severity TEXT, category TEXT, message TEXT, context_json TEXT, request_id TEXT, route_name TEXT, status_updated_at TEXT)',
    );
    $insert = $database->prepare(
        'INSERT INTO admin_logs VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)',
    );
    for ($id = 1; $id <= 520; $id++) {
        $firstGroup = $id <= 260;
        $insert->execute([
            $id,
            '2026-10-15 00:00:00',
            'todo',
            $firstGroup ? 'fixture.alpha' : 'fixture.beta',
            $firstGroup ? 'info' : 'warning',
            $firstGroup ? 'info' : 'warning',
            $firstGroup ? 'system' : 'upload',
            'Message ' . $id,
            '{"unicode":"Příliš žluťoučký","source_id":' . $id . '}',
            'request-' . $id,
            'admin_logs',
        ]);
    }
    $entry = \Gallery\Services\admin_log_find(260);
    $hash = \Gallery\Services\admin_log_group_hash_for_entry($entry);
    $selection = \Gallery\Services\admin_log_export_selection([
        '260:' . $hash,
        '1',
        '260:' . $hash,
        '259:' . $hash,
        '520',
        '520',
    ]);
    $selectedText = implode(
        '',
        iterator_to_array(\Gallery\Services\admin_log_selection_text_chunks(
            $selection,
        )),
    );
    assert_log_export(
        log_export_ids($selectedText) === array_merge(range(260, 1), [520]),
        'Entire groups must cross batch boundaries exactly once and suppress overlapping individual selections.',
    );
    assert_log_export(
        str_contains($selectedText, 'Příliš žluťoučký')
            && str_contains($selectedText, 'request-1'),
        'Exports must retain complete Unicode context and request metadata.',
    );
    $individuals = \Gallery\Services\admin_log_export_selection([
        '520',
        '1',
        '520',
    ]);
    assert_log_export(
        log_export_ids(implode(
            '',
            iterator_to_array(\Gallery\Services\admin_log_selection_text_chunks(
                $individuals,
            )),
        )) === [520, 1],
        'Individual selection order and deduplication must be stable.',
    );
    foreach ([
        '0',
        'abc',
        '9999',
        '260:' . str_repeat('0', 64),
        '260:' . $hash . ':extra',
    ] as $invalid) {
        $rejected = false;
        try {
            \Gallery\Services\admin_log_export_selection([$invalid]);
        } catch (\RuntimeException) {
            $rejected = true;
        }
        assert_log_export(
            $rejected,
            'Missing, malformed and mismatched group identities must be rejected before streaming.',
        );
    }
    $filters = [
        'category' => 'system',
        'severities' => ['info'],
        'q' => 'Příliš',
        'time_sort' => 'asc',
    ];
    $filteredText = implode(
        '',
        iterator_to_array(\Gallery\Services\admin_log_filtered_text_chunks(
            $filters,
        )),
    );
    assert_log_export(
        log_export_ids($filteredText) === range(1, 260),
        'Combined filters must export all matching pages with stable timestamp-tie ordering.',
    );
    $filters['time_sort'] = 'desc';
    assert_log_export(
        log_export_ids(implode(
            '',
            iterator_to_array(\Gallery\Services\admin_log_filtered_text_chunks(
                $filters,
            )),
        )) === range(260, 1),
        'Descending filtered export must retain all timestamp-tied rows across batches.',
    );
    $filters['severities'] = ['warning'];
    assert_log_export(
        implode(
            '',
            iterator_to_array(\Gallery\Services\admin_log_filtered_text_chunks(
                $filters,
            )),
        ) === '',
        'Conflicting filters must not export unrelated records.',
    );

    $diagnosticFilters = [
        'category' => 'system',
        'severities' => ['info'],
        'q' => 'Příliš',
        'time_sort' => 'asc',
    ];
    $diagnosticText = implode(
        '',
        iterator_to_array(
            \Gallery\Services\admin_log_diagnostic_text_chunks(
                $diagnosticFilters,
            ),
        ),
    );
    assert_log_export(
        str_contains($diagnosticText, 'Report type: SAMPLED (not a complete export)')
            && str_contains($diagnosticText, 'Matching groups at report start: 1')
            && str_contains($diagnosticText, 'Matching records at report start: 260')
            && str_contains($diagnosticText, 'Total records in group: 260')
            && str_contains($diagnosticText, 'Individual records exported for this group: 4')
            && str_contains($diagnosticText, 'Total individual records exported in this report: 4'),
        'Diagnostic export must identify sampling and report source and emitted counts.',
    );
    assert_log_export(
        log_export_ids($diagnosticText) === [260, 259, 258, 257],
        'Diagnostic export must sample a deterministic bounded set from each matching group.',
    );
    $diagnosticFilters['q'] = 'Message 260';
    $filteredDiagnostic = implode(
        '',
        iterator_to_array(
            \Gallery\Services\admin_log_diagnostic_text_chunks(
                $diagnosticFilters,
            ),
        ),
    );
    assert_log_export(
        log_export_ids($filteredDiagnostic) === [260]
            && str_contains($filteredDiagnostic, 'Matching records at report start: 1'),
        'Each diagnostic sample must continue to satisfy the active search filter.',
    );
    $selectedGroupDiagnostic = implode(
        '',
        iterator_to_array(
            \Gallery\Services\admin_log_diagnostic_selection_text_chunks(
                \Gallery\Services\admin_log_export_selection([
                    '260:' . $hash,
                ]),
            ),
        ),
    );
    assert_log_export(
        str_contains($selectedGroupDiagnostic, 'Selection type: group')
            && str_contains($selectedGroupDiagnostic, 'Total records represented: 260')
            && str_contains($selectedGroupDiagnostic, 'Individual records exported for this selection: 4')
            && count(log_export_ids($selectedGroupDiagnostic)) === 4,
        'Explicit group diagnostics must preserve the whole group summary and identify bounded samples.',
    );
    $selectedRowsDiagnostic = implode(
        '',
        iterator_to_array(
            \Gallery\Services\admin_log_diagnostic_selection_text_chunks(
                \Gallery\Services\admin_log_export_selection(['1', '520']),
            ),
        ),
    );
    assert_log_export(
        log_export_ids($selectedRowsDiagnostic) === [1, 520]
            && str_contains($selectedRowsDiagnostic, 'Total individual records exported in this report: 2'),
        'Explicit individual selections must be represented exactly in the diagnostic report.',
    );
    $completeFilters = [
        'category' => 'system',
        'severities' => ['info'],
        'q' => 'Příliš',
    ];
    $completeJob = \Gallery\Services\admin_log_export_job_create(
        $completeFilters,
        7,
    );
    $completeJobId = (string) $completeJob['id'];
    assert_log_export(
        ($completeJob['status'] ?? '') === 'queued'
            && (int) ($completeJob['expected_rows'] ?? 0) === 260,
        'Complete export admission must capture the filtered count and queued state.',
    );
    assert_log_export(
        \Gallery\Services\admin_log_export_job_status($completeJobId, 8)
            === null,
        'A different administrator must not observe another owner’s job.',
    );
    $completeStatus = finish_admin_log_export_job($completeJobId);
    $completeDownload =
        \Gallery\Services\admin_log_export_job_download_descriptor(
            $completeJobId,
            7,
        );
    assert_log_export(
        ($completeStatus['status'] ?? '') === 'completed'
            && is_array($completeDownload)
            && (int) $completeDownload['size'] > 0,
        'Complete export must publish only after the row verification and artifact digest phases.',
    );
    $completeText = (string) file_get_contents($completeDownload['path']);
    assert_log_export(
        log_export_ids($completeText) === range(1, 260)
            && !str_contains($completeText, 'Report type: SAMPLED'),
        'The resumable TXT artifact must include each selected row exactly once and never claim sampling.',
    );
    $groupJob = \Gallery\Services\admin_log_export_job_create(
        [],
        7,
        \Gallery\Services\admin_log_export_selection(['260:' . $hash]),
    );
    $groupJobStatus = finish_admin_log_export_job((string) $groupJob['id']);
    $groupDownload =
        \Gallery\Services\admin_log_export_job_download_descriptor(
            (string) $groupJob['id'],
            7,
        );
    assert_log_export(
        ($groupJobStatus['status'] ?? '') === 'completed'
            && is_array($groupDownload)
            && log_export_ids(
                (string) file_get_contents($groupDownload['path']),
            ) === range(1, 260),
        'A complete job created from a validated group token must export every member exactly once.',
    );
    $oversizedDiagnosticEntry = \Gallery\Services\admin_log_diagnostic_bounded_entry([
        'id' => 999,
        'message' => 'remember_token=message-secret ' . str_repeat('m', 5000),
        'resolution_note' => str_repeat('n', 5000),
        'context_json' => json_encode([
            'remember_token' => 'context-secret',
            'detail' => str_repeat('x', 5000),
        ]),
    ]);
    $safeDiagnosticEntry = \Gallery\Services\admin_log_export_text(
        $oversizedDiagnosticEntry,
    );
    assert_log_export(
        strlen((string) $oversizedDiagnosticEntry['message']) < 1100
            && strlen((string) $oversizedDiagnosticEntry['resolution_note']) < 1100
            && strlen((string) $oversizedDiagnosticEntry['context_json']) < 200
            && !str_contains($safeDiagnosticEntry, 'message-secret')
            && !str_contains($safeDiagnosticEntry, 'context-secret')
            && str_contains($safeDiagnosticEntry, '[REDACTED]'),
        'Diagnostic sample fields must be bounded and redact credential-shaped legacy content.',
    );

    $labels = [
        'copy' => 'Copy log',
        'save' => 'Save log',
        'copy_group' => 'Copy entire group',
        'save_group' => 'Save entire group',
        'select_log' => 'Select log',
    ];
    $row = array_merge($entry, [
        'group_count' => 260,
        'selection_value' => 'group:' . $hash,
        'export_token' => '260:' . $hash,
        'export_url' => '?page=admin_log_export&id=260&group=' . $hash,
        'single_export_url' => '?page=admin_log_export&id=260',
        'message' => '<script>alert(1)</script>',
    ]);
    $html = \Gallery\Views\view_render_admin_log_table_rows([$row], $labels);
    assert_log_export(
        str_contains($html, '&lt;script&gt;')
            && !str_contains($html, '<script>'),
        'Diagnostic messages must stay escaped in compact rows.',
    );
    assert_log_export(
        str_contains($html, 'aria-label="Copy entire group"')
            && str_contains($html, 'form="admin-log-bulk-form"'),
        'Compact controls must preserve accessible scope and native form ownership.',
    );
    assert_log_export(
        str_contains($html, 'download target="_blank" rel="noopener"'),
        'Row exports must retain an authenticated native HTTP download path.',
    );
    $logPageHtml = (string) file_get_contents(
        __DIR__ . '/../app/views/admin_logs.php',
    );
    assert_log_export(
        str_contains($logPageHtml, 'name="diagnostic" value="selection"')
            && str_contains($logPageHtml, "labels['save_diagnostic']"),
        'The Admin Logs export toolbar must expose an explicit row/group diagnostic action.',
    );
    $contextRow = array_merge($row, [
        'event_key' => 'migrations.ran',
        'message' => 'Admin ran migrations.',
        'context_pretty_json' => '{"migration":"cache_regions","unsafe":"<img src=x>"}',
    ]);
    $contextHtml = \Gallery\Views\view_render_admin_log_table_rows(
        [$contextRow],
        $labels,
        'cache',
    );
    assert_log_export(
        str_contains($contextHtml, 'data-admin-log-context-match')
            && str_contains($contextHtml, 'Match in details')
            && str_contains($contextHtml, '&lt;img src=x&gt;')
            && !str_contains($contextHtml, '<img'),
        'A context-only search match must be explained while its JSON remains escaped.',
    );
    assert_log_export(
        !str_contains(
            \Gallery\Views\view_render_admin_log_table_rows(
                [$contextRow],
                $labels,
                'migrations',
            ),
            'data-admin-log-context-match',
        ),
        'A visible event-name match needs no hidden-context explanation.',
    );
    foreach ([$completeJobId, (string) $groupJob['id']] as $jobId) {
        \Gallery\Services\admin_log_export_job_remove_tree($jobId);
    }
    @unlink($jobRoot . DIRECTORY_SEPARATOR . '.htaccess');
    @rmdir($jobRoot);
    fwrite(STDOUT, "Admin log scoped export tests passed.\n");
}
