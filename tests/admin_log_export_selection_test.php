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
     * Supply the UTC generation timestamp used by the ZIP formatter.
     * @return string UTC timestamp in the application's SQL format.
     */
    function now_sql(): string
    {
        return gmdate('Y-m-d H:i:s');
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

    /**
     * Require an explicit fixture token at the authenticated export boundary.
     * @return void Returns only when the POST contains a CSRF token.
     */
    function verify_csrf(): void
    {
        if (!is_string($_POST['csrf_token'] ?? null)
            || $_POST['csrf_token'] === '') {
            throw new \RuntimeException('Fixture CSRF token missing.');
        }
        $GLOBALS['log_export_csrf_checks'] =
            (int) ($GLOBALS['log_export_csrf_checks'] ?? 0) + 1;
    }

    /**
     * Require the fixture administrator at the production route boundary.
     * @return void Returns for the authenticated fixture administrator.
     */
    function require_admin(): void
    {
        $GLOBALS['log_export_admin_checks'] =
            (int) ($GLOBALS['log_export_admin_checks'] ?? 0) + 1;
    }

    /**
     * Return the fixture administrator identity to authenticated controllers.
     * @return array{id:int} Authenticated fixture actor.
     */
    function current_user(): array
    {
        return ['id' => 7];
    }

    /**
     * Build an installation-local route URL for controller response fixtures.
     * @param string $route Canonical fixture route name.
     * @param array<string,string|int|list<string>> $params Route query values.
     * @return string Same-installation route URL.
     */
    function url_for(string $route, array $params = []): string
    {
        return '/?page=' . rawurlencode($route)
            . ($params === [] ? '' : '&' . http_build_query($params));
    }

    /**
     * Retain a controller flash call without writing user-facing output.
     * @param string $type Flash kind or lookup key.
     * @param string|null $message Optional message to retain.
     * @return string Empty fixture flash value.
     */
    function flash_message(string $type, ?string $message = null): string
    {
        return '';
    }

    /**
     * Capture redirects without ending the fixture process.
     * @param string $url Same-installation destination URL.
     * @return void Records no output in JSON-negotiated route tests.
     */
    function redirect_to(string $url): void
    {
    }
}

namespace Gallery\Services {
    /**
     * Provide the requested fallback string in the isolated controller fixture.
     * @param string $key Catalog key.
     * @param string $fallback Message fallback.
     * @return string A deterministic label without a language session.
     */
    function t(string $key, string $fallback): string
    {
        return $fallback;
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

    if (class_exists(\Pdo\Sqlite::class)) {
        class_alias(\Pdo\Sqlite::class, 'AdminLogExportFixturePdoBase');
    } else {
        /** Provide the legacy PDO-backed fixture base on PHP before 8.4. */
        class AdminLogExportFixturePdoBase extends \PDO
        {
        }
    }

    /** Adapt the model's MySQL column inventory to the disposable SQLite schema. */
    final class AdminLogExportFixturePdo extends AdminLogExportFixturePdoBase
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
            $registerFunction = method_exists($this, 'createFunction')
                ? 'createFunction'
                : 'sqliteCreateFunction';
            $this->{$registerFunction}(
                'CONCAT_WS',
                static fn(string $separator, mixed ...$values): string =>
                    implode($separator, array_map(
                        static fn(mixed $value): string => (string) $value,
                        $values,
                    )),
                -1,
            );
            $this->{$registerFunction}(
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
    require_once __DIR__ . '/../app/controllers/admin_logs.php';

    $database = new AdminLogExportFixturePdo();
    $GLOBALS['log_export_fixture'] = $database;
    $database->exec(
        'CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)',
    );
    $database->exec("INSERT INTO users VALUES (1, 'operator')");
    $database->exec(
        'CREATE TABLE admin_logs (id INTEGER PRIMARY KEY, user_id INTEGER, created_at TEXT, status TEXT, event_key TEXT, level TEXT, severity TEXT, category TEXT, message TEXT, context_json TEXT, request_id TEXT, route_name TEXT, status_updated_at TEXT)',
    );
    if (class_exists(\ZipArchive::class)) {
        $smallSnapshot = \Gallery\Services\admin_log_export_small_zip_snapshot();
        assert_log_export(
            $smallSnapshot !== null && $smallSnapshot['row_count'] === 0,
            'An empty ZIP must be admitted by the synchronous byte and row budgets.',
        );
        $database->exec("INSERT INTO admin_logs (id, message) VALUES (1, 'empty ZIP fixture line')");
        assert_log_export(
            \Gallery\Services\admin_log_export_small_zip_snapshot()['row_count'] === 1,
            'A single ordinary row must remain eligible for the synchronous download.',
        );
        $database->exec('DELETE FROM admin_logs WHERE id = 1');
    }

    if (($argv[1] ?? '') === '--full-storage-copy-child') {
        $insertCopy = $database->prepare(
            'INSERT INTO admin_logs VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)',
        );
        for ($id = 1; $id <= 1001; $id++) {
            $insertCopy->execute([
                $id, '2026-10-15 00:00:00', 'todo', 'fixture.alpha', 'info',
                'info', 'system', 'Copy ' . $id, '{"unicode":"Příliš žluťoučký"}',
                'request-' . $id, 'admin_logs',
            ]);
        }
        $completed = ['status' => 'completed', 'completed_at' => gmdate('Y-m-d H:i:s')];
        $fixtureJobs = [];
        for ($index = 1; $index <= \Gallery\Services\ADMIN_LOG_EXPORT_JOB_MAX_RETAINED_JOBS; $index++) {
            $jobId = str_pad((string) $index, 32, '0', STR_PAD_LEFT);
            $directory = \Gallery\Services\admin_log_export_job_directory($jobId);
            mkdir($directory, 0700);
            \Gallery\Services\admin_log_export_job_write_state($jobId, $completed + ['id' => $jobId, 'version' => 1]);
            file_put_contents($directory . '/result.txt', 'Retained export');
            $fixtureJobs[] = $jobId;
        }
        $atCapacity = false;
        try {
            \Gallery\Services\admin_log_export_job_create([], 7);
        } catch (\RuntimeException $exception) {
            $atCapacity = $exception->getMessage() === 'Export job count limit reached.';
        }
        assert_log_export($atCapacity, 'The fixture must exhaust the real persistent export quota.');
        $root = \Gallery\Services\admin_log_export_job_ensure_root();
        $beforeCopy = scandir($root);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ACCEPT'] = 'application/json, text/plain';
        $_POST = [
            'csrf_token' => 'fixture-csrf', 'export_scope' => 'filtered',
            'clipboard' => '1', 'category' => 'system', 'severities' => ['info'],
        ];
        $representative = \Gallery\Services\admin_log_find(1001);
        $groupCopy = \Gallery\Services\admin_log_prepare_clipboard_export(
            ['category' => 'system', 'severities' => ['info'], 'q' => '', 'time_sort' => 'desc'],
            [['entry' => $representative, 'group' => true]],
        );
        try {
            assert_log_export(
                log_export_ids((string) stream_get_contents($groupCopy['stream'])) === range(1, 1001),
                'A group larger than the historical small-copy path must copy every member even at capacity.',
            );
        } finally {
            fclose($groupCopy['stream']);
        }
        http_response_code(200);
        \Gallery\Controllers\cms_admin_log_export();
        assert_log_export(
            http_response_code() === 200 && scandir($root) === $beforeCopy,
            'Clipboard export must not allocate a persistent job or evict retained output.',
        );
        foreach ($fixtureJobs as $jobId) {
            $directory = \Gallery\Services\admin_log_export_job_directory($jobId);
            assert_log_export(
                file_get_contents($directory . '/result.txt') === 'Retained export',
                'Clipboard export must preserve existing completed TXT artifacts.',
            );
        }
        fwrite(STDERR, json_encode([
            'status' => http_response_code(),
            'admin_checks' => $GLOBALS['log_export_admin_checks'] ?? 0,
            'csrf_checks' => $GLOBALS['log_export_csrf_checks'] ?? 0,
        ]) . "\n");
        foreach ($fixtureJobs as $jobId) {
            \Gallery\Services\admin_log_export_job_remove_tree($jobId);
        }
        @unlink($root . '/.htaccess');
        @unlink($root . '/queue.lock');
        rmdir($root);
        $cache = $jobRoot . '/cache';
        if (is_dir($cache)) {
            rmdir($cache);
        }
        rmdir($jobRoot);
        exit(0);
    }
    if (($argv[1] ?? '') === '--route-child') {
        $database->exec(
            "INSERT INTO admin_logs VALUES (260, 1, '2026-10-15 00:00:00', 'todo', 'fixture.alpha', 'info', 'info', 'system', 'Message 260', '{\"unicode\":\"Příliš žluťoučký\"}', 'request-260', 'admin_logs', NULL)",
        );
        $entry = \Gallery\Services\admin_log_find(260);
        $hash = \Gallery\Services\admin_log_group_hash_for_entry($entry);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_ACCEPT'] = 'application/json, text/plain';
        $_POST = [
            'csrf_token' => 'fixture-csrf',
            'export_scope' => 'selected',
            'export_tokens_json' => json_encode([
                'group:' . $hash => '260:' . $hash,
            ]),
            'log_ids' => ['group:' . $hash],
            'category' => 'system',
            'severities' => ['info'],
            'q' => 'Message 260',
        ];
        http_response_code(200);
        \Gallery\Controllers\cms_admin_log_export();
        fwrite(STDERR, json_encode([
            'status' => http_response_code(),
            'admin_checks' => $GLOBALS['log_export_admin_checks'] ?? 0,
            'csrf_checks' => $GLOBALS['log_export_csrf_checks'] ?? 0,
        ]) . "\n");
        rmdir($jobRoot);
        exit(0);
    }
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
    \Gallery\Services\admin_log_export_job_remove_tree($completeJobId);
    \Gallery\Services\admin_log_export_job_remove_tree((string) $groupJob['id']);

    $groupFilters = [
        'category' => 'system',
        'severities' => ['info'],
        'q' => 'Message 260',
        'time_sort' => 'desc',
    ];
    $filteredGroup = implode(
        '',
        iterator_to_array(\Gallery\Services\admin_log_selection_text_chunks(
            \Gallery\Services\admin_log_export_selection(['260:' . $hash]),
            $groupFilters,
        )),
    );
    assert_log_export(
        log_export_ids($filteredGroup) === [260]
            && str_contains($filteredGroup, 'Grouped entries: 1'),
        'A selected group must export only members matching its active filters.',
    );
    $smallGroupText = \Gallery\Services\admin_log_small_group_clipboard_text(
        \Gallery\Services\admin_log_export_selection(['260:' . $hash]),
        $groupFilters,
    );
    assert_log_export(
        is_string($smallGroupText)
            && log_export_ids($smallGroupText) === [260],
        'A small selected group must be captured completely for clipboard use.',
    );
    $routeProcess = proc_open(
        [PHP_BINARY, __FILE__, '--route-child'],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $routePipes,
    );
    if (!is_resource($routeProcess)) {
        throw new \RuntimeException('Could not start route output fixture.');
    }
    fclose($routePipes[0]);
    $smallClipboardResponse = stream_get_contents($routePipes[1]);
    $routeMetadataJson = stream_get_contents($routePipes[2]);
    fclose($routePipes[1]);
    fclose($routePipes[2]);
    $routeExitCode = proc_close($routeProcess);
    $routeMetadata = json_decode((string) $routeMetadataJson, true);
    assert_log_export(
        $routeExitCode === 0
            && is_array($routeMetadata)
            && ($routeMetadata['status'] ?? null) === 200
            && log_export_ids($smallClipboardResponse) === [260]
            && (int) ($routeMetadata['admin_checks'] ?? 0) === 1
            && (int) ($routeMetadata['csrf_checks'] ?? 0) === 1,
        'The authenticated clipboard route must return exact small-group text, not an HTML redirect.',
    );
    $updateMessage = $database->prepare(
        'UPDATE admin_logs SET message = ? WHERE id = ?',
    );
    $updateMessage->execute([str_repeat('x', 65537), 260]);
    $fullCopyProcess = proc_open(
        [PHP_BINARY, __FILE__, '--full-storage-copy-child'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $fullCopyPipes,
    );
    if (!is_resource($fullCopyProcess)) {
        throw new \RuntimeException('Could not start full quota clipboard fixture.');
    }
    fclose($fullCopyPipes[0]);
    $fullCopyText = stream_get_contents($fullCopyPipes[1]);
    $fullCopyReceipt = json_decode((string) stream_get_contents($fullCopyPipes[2]), true);
    fclose($fullCopyPipes[1]);
    fclose($fullCopyPipes[2]);
    assert_log_export(
        proc_close($fullCopyProcess) === 0
            && $fullCopyReceipt === ['status' => 200, 'admin_checks' => 1, 'csrf_checks' => 1]
            && log_export_ids((string) $fullCopyText) === range(1, 1001)
            && substr_count((string) $fullCopyText, 'Příliš žluťoučký') === 1001,
        'Clipboard export must return every authorized filtered log with a full persistent export quota.'
            . ' Receipt: ' . json_encode($fullCopyReceipt),
    );
    $oversizedGroupCopy = \Gallery\Services\admin_log_small_group_clipboard_text(
        \Gallery\Services\admin_log_export_selection(['260:' . $hash]),
        ['category' => 'system', 'severities' => ['info'], 'q' => ''],
    );
    $updateMessage->execute(['Message 260', 260]);
    assert_log_export(
        $oversizedGroupCopy === null,
        'An oversized group row must defer instead of materializing a partial clipboard response.',
    );
    http_response_code(200);
    unset($_SERVER['HTTP_ACCEPT']);
    $mixedSelection = \Gallery\Services\admin_log_export_selection([
        '260:' . $hash,
        '520',
    ]);
    $mixedSelectionJob = \Gallery\Services\admin_log_export_job_create(
        $groupFilters,
        7,
        $mixedSelection,
    );
    $duplicateSelectionJob = \Gallery\Services\admin_log_export_job_create(
        $groupFilters,
        7,
        $mixedSelection,
    );
    assert_log_export(
        $mixedSelectionJob['id'] === $duplicateSelectionJob['id'],
        'Reloading the same complete export request must reuse its active job.',
    );
    $differentOwnerRejected = false;
    try {
        \Gallery\Services\admin_log_export_job_create(
            $groupFilters,
            8,
            $mixedSelection,
        );
    } catch (\RuntimeException) {
        $differentOwnerRejected = true;
    }
    assert_log_export(
        $differentOwnerRejected,
        'An exact request from a different owner must not adopt the first owner’s job.',
    );
    $differentScopeRejected = false;
    try {
        \Gallery\Services\admin_log_export_job_create(
            [],
            7,
            \Gallery\Services\admin_log_export_selection(['520']),
        );
    } catch (\RuntimeException) {
        $differentScopeRejected = true;
    }
    assert_log_export(
        $differentScopeRejected,
        'A different selection must remain busy while another export is active.',
    );
    $mixedSelectionStatus = finish_admin_log_export_job(
        (string) $mixedSelectionJob['id'],
    );
    $mixedSelectionDownload =
        \Gallery\Services\admin_log_export_job_download_descriptor(
            (string) $mixedSelectionJob['id'],
            7,
        );
    assert_log_export(
        ($mixedSelectionStatus['status'] ?? '') === 'completed'
            && is_array($mixedSelectionDownload)
            && log_export_ids(
                (string) file_get_contents($mixedSelectionDownload['path']),
            ) === [260, 520],
        'Group members must obey active filters while explicitly selected rows remain exact.',
    );
    \Gallery\Services\admin_log_export_job_remove_tree(
        (string) $mixedSelectionJob['id'],
    );
    $bulkInsert = $database->prepare(
        'INSERT INTO admin_logs VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)',
    );
    for ($id = 521; $id <= 1521; $id++) {
        $bulkInsert->execute([
            $id,
            '2026-10-16 00:00:00',
            'todo',
            'fixture.bulk',
            'info',
            'info',
            'system',
            'bulk-route ' . $id,
            '{"source":"bulk-route"}',
            'bulk-request-' . $id,
            'admin_logs',
        ]);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $_POST = [
        'csrf_token' => 'fixture-csrf',
        'export_scope' => 'filtered',
        'category' => 'system',
        'severities' => ['info'],
        'q' => 'bulk-route',
    ];
    ob_start();
    \Gallery\Controllers\cms_admin_log_export();
    $queuedResponse = (string) ob_get_clean();
    $queuedReceipt = json_decode($queuedResponse, true);
    assert_log_export(
        http_response_code() === 202
            && is_array($queuedReceipt)
            && ($queuedReceipt['status'] ?? '') === 'queued'
            && str_contains((string) ($queuedReceipt['url'] ?? ''), 'export_job='),
        'Large filtered TXT requests must receive a JSON progress receipt, not followed HTML.',
    );
    parse_str((string) parse_url((string) $queuedReceipt['url'], PHP_URL_QUERY), $queuedQuery);
    $queuedJobId = (string) ($queuedQuery['export_job'] ?? '');
    $queuedJobStatus = \Gallery\Services\admin_log_export_job_status(
        $queuedJobId,
        7,
    );
    assert_log_export(
        ($queuedJobStatus['scope'] ?? '') === 'filtered'
            && (int) ($queuedJobStatus['expected_rows'] ?? 0) === 1001,
        'Filtered queue admission must pass a null selector and retain the full matching filter scope.',
    );
    http_response_code(200);
    ob_start();
    \Gallery\Controllers\cms_admin_log_export();
    $reloadedResponse = (string) ob_get_clean();
    $reloadedReceipt = json_decode($reloadedResponse, true);
    assert_log_export(
        ($reloadedReceipt['url'] ?? '') === ($queuedReceipt['url'] ?? ''),
        'Repeated TXT requests must reuse the same owner/filter job after reload.',
    );
    http_response_code(200);
    $_POST['q'] = 'bulk';
    ob_start();
    \Gallery\Controllers\cms_admin_log_export();
    $busyResponse = (string) ob_get_clean();
    $busyReceipt = json_decode($busyResponse, true);
    assert_log_export(
        http_response_code() === 409
            && ($busyReceipt['code'] ?? '') === 'busy',
        'A different complete-export scope must receive a bounded busy response.',
    );
    \Gallery\Services\admin_log_export_job_remove_tree($queuedJobId);
    $_POST = [
        'csrf_token' => 'fixture-csrf', 'export_scope' => 'filtered',
        'clipboard' => '1', 'q' => 'copy-limit',
    ];
    $bulkInsert->execute([
        1522, '2026-10-16 00:00:00', 'todo', 'fixture.bulk', 'info', 'info',
        'system', 'copy-limit', str_repeat('x', \Gallery\Core\ADMIN_LOG_EXPORT_MAX_SOURCE_ROW_BYTES),
        'copy-limit-request', 'admin_logs',
    ]);
    http_response_code(200);
    ob_start();
    \Gallery\Controllers\cms_admin_log_export();
    $limitedCopy = (string) ob_get_clean();
    assert_log_export(
        http_response_code() === 413 && json_decode($limitedCopy, true) === ['code' => 'clipboard_limit'],
        'An oversized copy must refuse the complete response without returning truncated log data.',
    );

    $database->exec('DELETE FROM admin_logs WHERE id = 1522');

    $retentionRoot = \Gallery\Services\admin_log_export_job_ensure_root();
    $expiredId = str_repeat('d', 32);
    $retainedId = str_repeat('e', 32);
    $retentionExpired = gmdate('Y-m-d H:i:s', time() - \Gallery\Services\ADMIN_LOG_EXPORT_JOB_RETENTION_SECONDS - 60);
    foreach ([$expiredId => $retentionExpired, $retainedId => gmdate('Y-m-d H:i:s')] as $jobId => $completedAt) {
        mkdir($retentionRoot . '/' . $jobId, 0700);
        \Gallery\Services\admin_log_export_job_write_state($jobId, [
            'id' => $jobId, 'status' => 'completed', 'completed_at' => $completedAt,
        ]);
        file_put_contents($retentionRoot . '/' . $jobId . '/result.txt', 'Retained export');
    }
    $heldLease = \Gallery\Services\admin_log_export_job_lock($expiredId);
    assert_log_export(is_resource($heldLease), 'The expiry test requires a live worker lease.');
    \Gallery\Services\admin_log_export_job_prune();
    assert_log_export(is_dir($retentionRoot . '/' . $expiredId), 'An expired job must survive an active worker lease.');
    fclose($heldLease);
    $retentionReceipt = \Gallery\Services\admin_log_export_jobs_maintenance_run();
    assert_log_export(
        !empty($retentionReceipt['done']) && !is_dir($retentionRoot . '/' . $expiredId)
            && is_file($retentionRoot . '/' . $retainedId . '/result.txt'),
        'Scheduled maintenance must remove expired results and preserve unexpired ones.',
    );
    $cleanupSchedule = json_decode((string) file_get_contents($jobRoot . '/cache/admin-log-export-cleanup.json'), true);
    assert_log_export(($cleanupSchedule['next_run_at'] ?? 0) > time(), 'A later cleanup must remain scheduled after the queue is idle.');
    \Gallery\Services\admin_log_export_job_remove_tree($retainedId);
    $exportRoot = \Gallery\Services\admin_log_export_job_ensure_root();
    $emptyWorkPath = $exportRoot . DIRECTORY_SEPARATOR . str_repeat('a', 32);
    $emptySegmentsPath = $exportRoot . DIRECTORY_SEPARATOR . str_repeat('b', 32);
    mkdir($emptyWorkPath, 0700);
    mkdir($emptySegmentsPath, 0700);
    mkdir($emptySegmentsPath . DIRECTORY_SEPARATOR . 'segments', 0700);
    $unknownWorkPath = $exportRoot . DIRECTORY_SEPARATOR . 'unknown-work.json';
    file_put_contents($unknownWorkPath, '{"preserve":true}');
    $orphanRejected = false;
    try {
        \Gallery\Services\admin_log_export_job_create([], 7);
    } catch (\RuntimeException $exception) {
        $orphanRejected = $exception->getMessage()
            === 'Export job storage requires recovery.';
    }
    assert_log_export(
        $orphanRejected
            && is_file($unknownWorkPath)
            && !is_dir($emptyWorkPath)
            && !is_dir($emptySegmentsPath),
        'Empty pre-checkpoint work must be removed under the queue lease while ambiguous work stays untouched.',
    );
    unlink($unknownWorkPath);
    $emptySegmentsOnly = $exportRoot . DIRECTORY_SEPARATOR . str_repeat('c', 32);
    mkdir($emptySegmentsOnly, 0700);
    mkdir($emptySegmentsOnly . DIRECTORY_SEPARATOR . 'segments', 0700);
    $recoveredAdmission = \Gallery\Services\admin_log_export_job_create([], 7);
    assert_log_export(
        ($recoveredAdmission['status'] ?? '') === 'queued'
            && !is_dir($emptySegmentsOnly),
        'An empty segments-only allocation must recover and permit bounded admission.',
    );
    \Gallery\Services\admin_log_export_job_remove_tree(
        (string) $recoveredAdmission['id'],
    );
    http_response_code(200);
    unset($_SERVER['HTTP_ACCEPT']);
    $fastBatch = \Gallery\Services\admin_log_export_job_next_batch(100, 100, 0.1, 0, false);
    $stableBatch = \Gallery\Services\admin_log_export_job_next_batch(100, 80, 1, 120, false);
    $deadlineBatch = \Gallery\Services\admin_log_export_job_next_batch(100, 40, 2, 100, true);
    assert_log_export(
        $fastBatch === ['rows' => 150, 'rate' => 1000.0]
            && $stableBatch === ['rows' => 150, 'rate' => 110.0]
            && $deadlineBatch === ['rows' => 30, 'rate' => 80.0],
        'Measured throughput must grow gradually, smooth variation and shrink after a simulated deadline.',
    );
    $emptyJob = \Gallery\Services\admin_log_export_job_create(['q' => 'no-such-export-fixture'], 7);
    $emptyId = (string) $emptyJob['id'];
    $emptyStatus = finish_admin_log_export_job($emptyId);
    assert_log_export(
        $emptyStatus['download_ready'] && $emptyStatus['written_rows'] === 0,
        'An empty TXT snapshot must publish a verified empty artifact.',
    );
    $downloadLease = \Gallery\Services\admin_log_export_job_lock($emptyId);
    assert_log_export(is_resource($downloadLease), 'The download fixture must hold the job lease.');
    assert_log_export(
        \Gallery\Services\admin_log_export_job_mutate($emptyId, 7, 'delete') === 'busy',
        'Deletion must wait for the download lease.',
    );
    fclose($downloadLease);
    assert_log_export(
        \Gallery\Services\admin_log_export_job_mutate($emptyId, 8, 'delete') === 'job_unavailable'
            && \Gallery\Services\admin_log_export_job_mutate($emptyId, 7, 'delete') === 'ok',
        'Only the owner can delete a completed job.',
    );
    assert_log_export(
        \Gallery\Services\admin_log_export_job_mutate('../elsewhere', 7, 'delete') === 'job_unavailable',
        'Invalid path coordinates must be refused.',
    );
    $activeJob = \Gallery\Services\admin_log_export_job_create([], 7);
    $activeId = (string) $activeJob['id'];
    assert_log_export(
        \Gallery\Services\admin_log_export_job_mutate($activeId, 7, 'delete') === 'invalid_state'
            && \Gallery\Services\admin_log_export_job_mutate($activeId, 7, 'cancel') === 'ok'
            && \Gallery\Services\admin_log_export_job_mutate($activeId, 7, 'delete') === 'ok',
        'An active job must be cancelled before it can be deleted.',
    );
    $quotaJob = \Gallery\Services\admin_log_export_job_create(['q' => 'no-such-export-fixture'], 7);
    $quotaId = (string) $quotaJob['id'];
    finish_admin_log_export_job($quotaId);
    $quotaDirectory = \Gallery\Services\admin_log_export_job_directory($quotaId);
    $artifact = fopen($quotaDirectory . '/result.txt', 'c+b');
    if (!is_resource($artifact)) {
        throw new RuntimeException('Quota fixture artifact could not be opened.');
    }
    assert_log_export(
        ftruncate($artifact, \Gallery\Services\ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES),
        'Quota fixture must reach the export storage ceiling without row seeding.',
    );
    fclose($artifact);
    try {
        \Gallery\Services\admin_log_export_job_create([], 7);
        throw new RuntimeException('Byte quota must reject admission.');
    } catch (RuntimeException $exception) {
        assert_log_export(
            $exception->getMessage() === 'Export job byte limit reached.',
            'Byte and job count limits must be reported separately.',
        );
    }
    $replacement = \Gallery\Services\admin_log_export_job_create(
        ['q' => 'no-such-export-fixture'],
        7,
        replaceOldest: true,
    );
    assert_log_export(
        !is_dir($quotaDirectory) && ($replacement['status'] ?? '') === 'queued',
        'Explicit replacement must free owned quota and immediately admit the export.',
    );
    $replacementId = (string) $replacement['id'];
    finish_admin_log_export_job($replacementId);
    assert_log_export(
        \Gallery\Services\admin_log_export_job_clear_results(7) === 'ok'
            && \Gallery\Services\admin_log_export_job_status($replacementId, 7) === null,
        'Clear completed exports must remove the owner result.',
    );
    $unsafeJob = \Gallery\Services\admin_log_export_job_create([], 7);
    $unsafeId = (string) $unsafeJob['id'];
    $unsafeDirectory = \Gallery\Services\admin_log_export_job_directory($unsafeId);
    $outside = $jobRoot . '/unrelated-fixture.txt';
    file_put_contents($outside, 'unrelated');
    if (function_exists('symlink') && @symlink($outside, $unsafeDirectory . '/worker.lock')) {
        assert_log_export(
            \Gallery\Services\admin_log_export_job_mutate($unsafeId, 7, 'cancel') === 'busy'
                && file_get_contents($outside) === 'unrelated',
            'A symlink may neither supply a worker lease nor modify its destination.',
        );
        unlink($unsafeDirectory . '/worker.lock');
    }
    unlink($outside);
    assert_log_export(
        \Gallery\Services\admin_log_export_job_mutate($unsafeId, 7, 'cancel') === 'ok'
            && \Gallery\Services\admin_log_export_job_mutate($unsafeId, 7, 'delete') === 'ok',
        'Recovery after removing the unsafe entry must release the job.',
    );
    if (class_exists(\ZipArchive::class)) {
        $database->prepare('UPDATE admin_logs SET message = ? WHERE id = 1')->execute(['žluťoučký, "kůň"']);
        $recordsBefore = (int) $database->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn();
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_POST = ['csrf_token' => 'fixture-csrf', 'export_all_zip' => '1'];
        ob_start();
        \Gallery\Controllers\cms_admin_log_export();
        $zipReceipt = json_decode((string) ob_get_clean(), true);
        assert_log_export(http_response_code() === 202, 'Large ZIP requests must start resumable work.');
        parse_str((string) parse_url($zipReceipt['url'], PHP_URL_QUERY), $zipQuery);
        $zipId = (string) $zipQuery['export_job'];
        $zipStatus = finish_admin_log_export_job($zipId);
        assert_log_export(
            $zipStatus['download_ready'] && $zipStatus['parts'] > 1,
            'Large ZIP exports must publish all bounded parts.',
        );
        $manifest = \Gallery\Services\admin_log_export_job_download_descriptor($zipId, 7);
        $index = json_decode((string) file_get_contents($manifest['path']), true, flags: JSON_THROW_ON_ERROR);
        $actualIds = [];
        foreach ($index['parts'] as $partRecord) {
            $part = \Gallery\Services\admin_log_export_job_download_descriptor($zipId, 7, $partRecord['number']);
            assert_log_export($part !== null && $part['digest'] === $partRecord['sha256'], 'ZIP part must match its manifest.');
            $archive = new \ZipArchive();
            assert_log_export($archive->open($part['path'], \ZipArchive::CHECKCONS) === true, 'ZIP part must open.');
            $rows = json_decode((string) $archive->getFromName('logs.json'), true, flags: JSON_THROW_ON_ERROR);
            $csv = fopen('php://temp', 'w+b');
            fwrite($csv, (string) $archive->getFromName('logs.csv'));
            rewind($csv);
            assert_log_export(fgetcsv($csv, escape: '') === $rows['columns'], 'CSV and JSON columns must agree.');
            foreach ($rows['logs'] as $exportedRow) {
                $values = fgetcsv($csv, escape: '');
                assert_log_export(
                    is_array($values) && (int) $values[0] === $exportedRow['id']
                        && $values[array_search('message', $rows['columns'], true)] === $exportedRow['message'],
                    'CSV and JSON must preserve matching IDs, Unicode and literal CSV punctuation.',
                );
                $actualIds[] = $exportedRow['id'];
            }
            assert_log_export(fgetcsv($csv, escape: '') === false, 'ZIP part must contain matching row counts.');
            fclose($csv);
            $archive->close();
        }
        $expectedIds = array_map('intval', $database->query('SELECT id FROM admin_logs ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
        assert_log_export($actualIds === $expectedIds, 'ZIP parts must jointly contain every source ID exactly once.');

        $bundlePath = $jobRoot . '/complete.zip';
        $zipLease = \Gallery\Services\admin_log_export_job_lock($zipId);
        assert_log_export(is_resource($zipLease), 'Complete ZIP fixture must hold the download lease.');
        try {
            $foreignDenied = false;
            try {
                \Gallery\Services\admin_log_export_job_bundle_descriptor($zipId, 8);
            } catch (\RuntimeException) {
                $foreignDenied = true;
            }
            assert_log_export($foreignDenied, 'Only the owner may download a complete ZIP.');
            $bundle = \Gallery\Services\admin_log_export_job_bundle_descriptor($zipId, 7);
            $bundleStream = fopen($bundlePath, 'wb');
            foreach ($bundle['files'] as $entry) {
                fwrite($bundleStream, $entry['header']);
                $partStream = fopen($entry['path'], 'rb');
                stream_copy_to_stream($partStream, $bundleStream);
                fclose($partStream);
            }
            fwrite($bundleStream, $bundle['directory']);
            fclose($bundleStream);
            $completeArchive = new \ZipArchive();
            assert_log_export(
                filesize($bundlePath) === $bundle['size']
                    && $completeArchive->open($bundlePath, \ZipArchive::CHECKCONS) === true
                    && $completeArchive->numFiles === count($index['parts']) + 1
                    && $completeArchive->getFromIndex(0) === file_get_contents($manifest['path']),
                'The complete ZIP must contain the retained manifest and every part.',
            );
            foreach ($index['parts'] as $partRecord) {
                $ordinal = $partRecord['number'];
                assert_log_export(
                    $completeArchive->getNameIndex($ordinal) === $partRecord['filename']
                        && $completeArchive->statIndex($ordinal)['comp_method'] === \ZipArchive::CM_STORE
                        && hash('sha256', $completeArchive->getFromIndex($ordinal)) === $partRecord['sha256'],
                    'The complete archive must preserve numbered part order and identical bytes.',
                );
            }
            $completeArchive->close();
            assert_log_export(
                \Gallery\Services\admin_log_export_job_mutate($zipId, 7, 'delete') === 'busy',
                'The download lease must pin the ZIP bundle parts under deletion.',
            );
        } finally {
            fclose($zipLease);
            @unlink($bundlePath);
        }

        assert_log_export(
            \Gallery\Services\admin_log_export_job_mutate($zipId, 7, 'delete') === 'ok'
                && (int) $database->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn() === $recordsBefore,
            'Deleting ZIP artifacts must preserve the real log table.',
        );
        unset($_SERVER['HTTP_ACCEPT']);
    }
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $_POST = ['csrf_token' => 'fixture-csrf', 'export_scope' => 'selected'];
    ob_start();
    \Gallery\Controllers\cms_admin_log_export();
    $errorReceipt = json_decode((string) ob_get_clean(), true);
    assert_log_export(
        http_response_code() === 422 && ($errorReceipt['code'] ?? null) === 'invalid_selection',
        'Empty selections must return a structured error for inline export feedback.',
    );
    http_response_code(200);
    unset($_SERVER['HTTP_ACCEPT']);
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

    $pragueClock = new DateTimeImmutable('2026-03-29 12:00:00', new DateTimeZone('Europe/Prague'));
    assert_log_export(
        \Gallery\Services\admin_log_resolve_time_range(['time_range' => 'today'], $pragueClock) === [
            'created_from' => '2026-03-29 00:00:00',
            'created_before' => '2026-03-30 00:00:00',
        ]
            && \Gallery\Services\admin_log_resolve_time_range(['time_range' => 'day'], $pragueClock)['created_from']
                === '2026-03-28 11:00:00'
            && \Gallery\Services\admin_log_resolve_time_range([
                'time_range' => 'custom', 'time_from_date' => '2026-03-29',
                'time_from_clock' => '02:30', 'time_to_date' => '2026-03-29',
            ], $pragueClock) === ['invalid_time_range' => true],
        'Calendar days must retain midnight boundaries and rolling hours must respect the spring time change.',
    );
    $springRange = \Gallery\Services\admin_log_resolve_time_range(['time_range' => 'day'], $pragueClock);
    $fallClock = (new DateTimeImmutable('2026-10-25 01:15:00 UTC'))->setTimezone($pragueClock->getTimezone());
    assert_log_export(
        count($springRange['created_intervals']) === 2
            && !\Gallery\Services\admin_log_entry_matches_time_range(['created_at' => '2026-03-29 02:15:00'], $springRange)
            && \Gallery\Services\admin_log_resolve_time_range(['time_range' => 'hour'], $fallClock) === [
                'created_from' => '2026-10-25 02:00:00',
                'created_before' => '2026-10-25 03:00:00',
            ],
        'Rolling intervals must exclude skipped wall times and cover both possible occurrences of repeated times.',
    );
    $rangeRequest = [
        'time_range' => 'custom',
        'time_from_date' => '2026-10-15', 'time_from_clock' => '01:10',
        'time_to_date' => '2026-10-15', 'time_to_clock' => '01:11',
    ];
    $updateTime = $database->prepare('UPDATE admin_logs SET created_at = ? WHERE id = ?');
    $updateTime->execute(['2026-10-15 01:10:00', 1]);
    $updateTime->execute(['2026-10-15 01:11:00', 2]);
    $updateTime->execute(['2026-10-15 01:10:01', 520]);
    $timedFilters = \Gallery\Controllers\admin_log_export_request_filters($rangeRequest + ['category' => 'system']);
    $groupRows = \Gallery\Services\admin_log_grouped_list(null, 10, $timedFilters);
    $members = \Gallery\Services\admin_log_group_member_page($groupRows[0], 10, 0, $timedFilters);
    assert_log_export(
        \Gallery\Services\admin_log_count(null, $timedFilters) === 1
            && \Gallery\Services\admin_log_grouped_count(null, $timedFilters) === 1
            && (int) $groupRows[0]['group_count'] === 1
            && array_map('intval', array_column($members, 'id')) === [1],
        'Time and category filters must apply before grouped and ungrouped counts and member expansion.',
    );
    $timedSelection = \Gallery\Services\admin_log_export_selection(['260:' . $hash, '520']);
    $clipboard = \Gallery\Services\admin_log_prepare_clipboard_export($timedFilters, $timedSelection);
    assert_log_export(
        log_export_ids(stream_get_contents($clipboard['stream'])) === [1, 520],
        'Clipboard must intersect group filters and time bounds while preserving exact explicit IDs.',
    );
    fclose($clipboard['stream']);
    if (class_exists(\ZipArchive::class)) {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_POST = $rangeRequest + [
            'csrf_token' => 'fixture-csrf', 'export_scope' => 'filtered',
            'complete_export' => 'zip', 'category' => 'system',
        ];
        ob_start();
        \Gallery\Controllers\cms_admin_log_export();
        $receipt = json_decode((string) ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
        $timedZip = finish_admin_log_export_job($receipt['id']);
        $timedState = \Gallery\Services\admin_log_export_job_read_state($receipt['id']);
        assert_log_export(
            $timedZip['download_ready'] && $timedZip['format'] === 'zip' && $timedZip['written_rows'] === 1
                && $timedState['filters']['created_from'] === '2026-10-15 01:10:00'
                && $timedState['filters']['created_before'] === '2026-10-15 01:11:00',
            'A filtered ZIP must retain its admitted time bounds and export only matching rows.',
        );
        \Gallery\Services\admin_log_export_job_remove_tree($receipt['id']);
    }

    @unlink($jobRoot . DIRECTORY_SEPARATOR . '.htaccess');
    @rmdir($jobRoot);
    fwrite(STDOUT, "Admin log scoped export tests passed.\n");
}
