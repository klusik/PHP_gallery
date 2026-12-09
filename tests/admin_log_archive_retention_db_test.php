<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_retention_db_test.php
 * Module Type: Test fixture
 * Purpose: Exercise direct and completed archive retention against an owned disposable database.
 * Responsibilities: Prove fail-safe defaults, Forever preservation, explicit bounded deletion, and no-Zip receipt-backed cleanup.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Core {
    /** Return the one disposable connection owned by this fixture.
     * @return \PDO Disposable database connection.
     */
    function db(): \PDO
    {
        return $GLOBALS['admin_log_retention_fixture_pdo'];
    }
}

namespace Gallery\Services {
    /** Type: string. Units: schema identifier. Scope: retained legacy ZIP test metadata. Consumers: receipt proof. Rationale: match the active daily archive manifest contract. */
    const ADMIN_LOG_ARCHIVE_SCHEMA = 'php-gallery-admin-log-archive-v1';

    /** Return the isolated archive root.
     * @return string Fixture-owned absolute directory.
     */
    function admin_log_archive_root_dir(): string
    {
        return $GLOBALS['admin_log_retention_fixture_root'];
    }

    /** Return the isolated archive cache directory.
     * @return string Fixture-owned absolute directory.
     */
    function admin_log_archive_cache_dir(): string
    {
        return $GLOBALS['admin_log_retention_fixture_cache'];
    }

    /** Validate a daily archive date for the stubbed archive service.
     * @param string $date Candidate canonical day.
     * @return bool Whether the date is a valid Gregorian day.
     */
    function admin_log_archive_valid_date(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $match) !== 1) {
            return false;
        }
        return checkdate((int) $match[2], (int) $match[3], (int) $match[1]);
    }

    /** Return the actual segmented index fixture stored for this test day.
     * @param string $date Canonical date selected by the retention service.
     * @return array<string,mixed> Published index, path, cleanup receipt, or unavailable result.
     */
    function admin_log_archive_job_published_index(string $date): array
    {
        $published = $GLOBALS['admin_log_retention_fixture_published'] ?? null;
        return is_array($published) && ($published['index']['date'] ?? null) === $date
            ? $published
            : ['ok' => false, 'reason' => 'index_missing'];
    }
}

namespace {
    /** Read a fixture-local persisted setting.
     * @param string $name Setting key.
     * @param string $default Fallback value.
     * @return string Persisted or fallback string.
     */
    function app_setting(string $name, string $default = ''): string
    {
        return (string) ($GLOBALS['admin_log_retention_fixture_settings'][$name] ?? $default);
    }

    /** Persist a fixture-local setting.
     * @param string $name Setting key.
     * @param string $value New value.
     * @return void Stores only in process memory.
     */
    function set_app_setting(string $name, string $value): void
    {
        $GLOBALS['admin_log_retention_fixture_settings'][$name] = $value;
    }
}

namespace Gallery\Tests\AdminLogArchiveRetentionDbFixture {
    /** Type: int. Units: indexed segment files. Scope: one disposable retirement recovery case. Consumers: marker cursor and cleanup receipt vectors. Rationale: exercise multiple bounded validation and deletion launches. */
    const SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS = 6;

    use DateTimeImmutable;
    use PDO;
    use RuntimeException;
    use function GalleryWorkflow\databaseOptions;
    use function GalleryWorkflow\validateDatabaseName;

    require_once __DIR__ . '/support/gallery_workflow_safety.php';

    /** Throw a safe test-authored failure when a database retention contract fails.
     * @param bool $condition Whether the tested contract holds.
     * @param string $message Safe assertion message.
     * @return void Returns normally when the condition is true.
     */
    function retention_db_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    /** Remove only the fixed paths owned by this fixture.
     * @param string $root Unique temporary archive root.
     * @param string $cache Unique temporary cache root.
     * @return void Removes fixed fixture files and directories only.
     */
    function retention_db_cleanup_paths(string $root, string $cache): void
    {
        $zip = $root . '/2025/01/admin-logs-2025-01-10.zip';
        @unlink($zip . '.verified.json');
        @unlink($zip);
        $segments = $root . '/2025/01/.admin-logs-2025-01-11.segments';
        for ($part = 1; $part <= SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS; $part++) {
            @unlink($segments . '/segment-' . sprintf('%06d', $part) . '.zip');
        }
        foreach ([
            '.retirement-state.json.tmp',
            '.retirement-state.json',
            'day-index.json',
            '.cleanup-state.json',
            'checkpoint.json',
            '.worker.lock',
            '.foreign-retained-file',
        ] as $name) {
            @unlink($segments . '/' . $name);
        }
        @rmdir($segments);
        @rmdir($root . '/2025/01');
        @rmdir($root . '/2025');
        @unlink($root . '/retirement-scratch-source');
        @rmdir($root);
        @unlink($root . '-redirect');
        @unlink($cache . '/admin-log-retention-cursor.txt.tmp');
        @unlink($cache . '/admin-log-retention-cursor.txt');
        @rmdir($cache);
    }

    /** Build a temporary php.ini from the primary and scanned configuration files,
     * retaining loaded extensions except ZipArchive.
     * @return array{directory:string,ini:string} Owned temporary configuration identity.
     */
    function retention_db_nozip_configuration(): array
    {
        $loadedIni = php_ini_loaded_file();
        $files = is_string($loadedIni) && is_file($loadedIni) ? [$loadedIni] : [];
        $scanned = php_ini_scanned_files();
        if (is_string($scanned) && trim($scanned) !== '') {
            foreach (explode(',', $scanned) as $path) {
                $path = trim($path);
                if ($path !== '' && is_file($path)) {
                    $files[] = $path;
                }
            }
        }
        if ($files === []) {
            throw new RuntimeException('No loaded PHP configuration can disable ZipArchive for the child.');
        }
        $configuration = [];
        foreach ($files as $file) {
            $contents = file_get_contents($file);
            if (!is_string($contents)) {
                throw new RuntimeException('The active PHP configuration could not be copied.');
            }
            foreach (preg_split('/\R/', $contents) ?: [] as $line) {
                if (preg_match('/^\s*extension\s*=\s*[\'\"]?([^\'\";\s]+)/i', $line, $match) === 1
                    && strtolower(pathinfo($match[1], PATHINFO_FILENAME)) === 'zip'
                ) {
                    continue;
                }
                $configuration[] = $line;
            }
        }
        $directory = sys_get_temp_dir() . '/gallery-retention-nozip-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new RuntimeException('A temporary no-Zip PHP configuration directory could not be created.');
        }
        // The child scans this directory. Keep the explicit -c file out of that scan.
        $ini = $directory . '/php.conf';
        if (file_put_contents($ini, implode("\n", $configuration) . "\n") === false) {
            @rmdir($directory);
            throw new RuntimeException('A temporary no-Zip PHP configuration could not be written.');
        }
        return ['directory' => $directory, 'ini' => $ini];
    }

    /** Relaunch this fixture with the active extensions except ZipArchive.
     * @param array<string,string> $environment Current disposable workflow environment.
     * @return int Child exit status.
     */
    function retention_db_run_without_zip(array $environment): int
    {
        $configuration = retention_db_nozip_configuration();
        try {
            $childEnvironment = $environment;
            $childEnvironment['PHP_INI_SCAN_DIR'] = $configuration['directory'];
            $childEnvironment['GALLERY_WORKFLOW_RETENTION_NOZIP_CHILD'] = '1';
            $process = proc_open(
                [PHP_BINARY, '-c', $configuration['ini'], __FILE__],
                [0 => STDIN, 1 => STDOUT, 2 => STDERR],
                $pipes,
                dirname(__DIR__, 2),
                $childEnvironment,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('The no-Zip PHP child could not be started.');
            }
            return proc_close($process);
        } finally {
            @unlink($configuration['ini']);
            @rmdir($configuration['directory']);
        }
    }

    $env = getenv();
    if (($env['GALLERY_WORKFLOW_ENABLE'] ?? '') !== 'disposable-only') {
        fwrite(STDOUT, "SKIP: Admin log retention requires explicit disposable database credentials.\n");
        exit(0);
    }
    if (class_exists(\ZipArchive::class)) {
        if (($env['GALLERY_WORKFLOW_RETENTION_NOZIP_CHILD'] ?? '') === '1') {
            throw new RuntimeException('The no-Zip child still has ZipArchive enabled.');
        }
        exit(retention_db_run_without_zip($env));
    }
    $options = databaseOptions($env);
    $token = bin2hex(random_bytes(12));
    $databaseName = 'gallery_workflow_' . $token;
    validateDatabaseName($databaseName);
    $dsn = 'mysql:host=127.0.0.1;port=' . $options['port'] . ';charset=utf8mb4';
    $server = new PDO($dsn, $options['user'], $options['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server->exec('CREATE DATABASE `' . $databaseName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo = null;
    $root = sys_get_temp_dir() . '/gallery-retention-root-' . $token;
    $cache = sys_get_temp_dir() . '/gallery-retention-cache-' . $token;
    $monthDirectory = $root . '/2025/01';
    try {
        $pdo = new PDO(
            $dsn . ';dbname=' . $databaseName,
            $options['user'],
            $options['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
        );
        retention_db_assert(
            $pdo->query('SELECT DATABASE()')->fetchColumn() === $databaseName,
            'The disposable retention database identity did not match.',
        );
        $GLOBALS['admin_log_retention_fixture_pdo'] = $pdo;
        $GLOBALS['admin_log_retention_fixture_settings'] = [
            'admin_log_retention_days' => '30',
        ];
        retention_db_assert(mkdir($root, 0700) && mkdir($cache, 0700), 'Could not create fixture directories.');
        retention_db_assert(mkdir($root . '/2025', 0700) && mkdir($monthDirectory, 0700), 'Could not create archive month directory.');
        $GLOBALS['admin_log_retention_fixture_root'] = $root;
        $GLOBALS['admin_log_retention_fixture_cache'] = $cache;

        $pdo->exec(
            'CREATE TABLE admin_logs ('
                . 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,'
                . 'created_at DATETIME NOT NULL,'
                . 'KEY admin_logs_created_at_index (created_at)'
                . ') ENGINE=InnoDB',
        );

        require_once __DIR__ . '/../app/models/admin_logs.php';
        require_once __DIR__ . '/../app/models/admin_log_archives.php';
        require_once __DIR__ . '/../app/services/admin_log_archive_retention.php';
        retention_db_assert(!class_exists(\ZipArchive::class), 'The no-Zip PHP control unexpectedly loaded ZipArchive.');

        $insert = $pdo->prepare('INSERT INTO admin_logs (created_at) VALUES (?)');
        $insert->execute(['2020-01-01 00:00:00']);
        $now = new DateTimeImmutable('2026-12-09 00:00:00');
        retention_db_assert(
            \Gallery\Services\admin_log_archive_delete_expired_live_batch($now) === 0
                && (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn() === 1,
            'Missing delete-mode configuration must retain expired rows.',
        );

        set_app_setting('admin_log_retention_mode', 'delete');
        set_app_setting('admin_log_retention_days', '0');
        retention_db_assert(
            \Gallery\Services\admin_log_archive_delete_expired_live_batch($now) === 0
                && (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn() === 1,
            'Forever live retention must preserve database rows in explicit delete mode.',
        );

        set_app_setting('admin_log_retention_days', '2garbage');
        retention_db_assert(
            \Gallery\Services\admin_log_archive_delete_expired_live_batch($now) === 0
                && (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn() === 1,
            'Malformed live-retention configuration must never activate destructive expiry.',
        );

        set_app_setting('admin_log_retention_days', '2');
        $insert->execute(['2026-12-06 23:59:59']);
        $insert->execute(['2026-12-08 12:00:00']);
        $deleted = \Gallery\Services\admin_log_archive_delete_expired_live_batch($now, 1);
        retention_db_assert($deleted === 1, 'Explicit delete mode must delete one indexed expired row per batch.');
        retention_db_assert(
            (int) $pdo->query("SELECT COUNT(*) FROM admin_logs WHERE created_at = '2026-12-08 12:00:00'")->fetchColumn() === 1,
            'Direct expiry must retain rows newer than the live cutoff.',
        );
        $pdo->exec("DELETE FROM admin_logs WHERE created_at = '2026-12-08 12:00:00'");
        retention_db_assert(
            \Gallery\Services\admin_log_archive_delete_expired_live_batch($now, 100) === 1
                && (int) $pdo->query('SELECT COUNT(*) FROM admin_logs')->fetchColumn() === 0,
            'The explicit bounded delete batch must clear the remaining expired fixture row.',
        );

        $date = '2025-01-10';
        $zipPath = $monthDirectory . '/admin-logs-' . $date . '.zip';
        file_put_contents($zipPath, 'owned bounded no-Zip archive fixture');
        touch($zipPath, strtotime('2025-01-11 00:00:00'));
        $stat = lstat($zipPath);
        $receipt = [
            'schema' => 'php-gallery-admin-log-verified-receipt-v1',
            'date' => $date,
            'basename' => basename($zipPath),
            'published_at' => strtotime('2025-01-11 00:00:00'),
            'byte_size' => (int) $stat['size'],
            'dev' => (int) $stat['dev'],
            'inode' => (int) $stat['ino'],
            'mtime' => (int) $stat['mtime'],
            'manifest_sha256' => str_repeat('a', 64),
        ];
        file_put_contents($zipPath . '.verified.json', json_encode($receipt, JSON_THROW_ON_ERROR));
        \Gallery\Services\admin_log_archive_retention_cursor_write($date);
        set_app_setting('admin_log_archive_retention_days', '7');
        unset($GLOBALS['admin_log_retention_fixture_settings']['admin_log_archive_cleanup_enabled']);
        retention_db_assert(
            !\Gallery\Services\admin_log_completed_archive_cleanup_enabled(),
            'An absent completed-archive cleanup preference must remain disabled on upgrade.',
        );
        $cutoff = time() - (7 * 86400) - 1;
        $disabledCleanup = \Gallery\Services\admin_log_archive_cleanup_completed_slice(
            $root,
            $cutoff,
            microtime(true) + 10,
        );
        retention_db_assert(
            $disabledCleanup['deleted_files'] === 0 && is_file($zipPath),
            'An absent upgrade preference must preserve a positively identified expired archive.',
        );
        set_app_setting('admin_log_archive_cleanup_enabled', '1');
        $rootAlias = $root . '-redirect';
        retention_db_assert(symlink($root, $rootAlias), 'Could not create the disposable redirected-root control.');
        $GLOBALS['admin_log_retention_fixture_root'] = $rootAlias;
        $redirectedCleanup = \Gallery\Services\admin_log_archive_cleanup_completed_slice(
            $root,
            $cutoff,
            microtime(true) + 10,
        );
        $GLOBALS['admin_log_retention_fixture_root'] = $root;
        unlink($rootAlias);
        retention_db_assert(
            $redirectedCleanup['deleted_files'] === 0 && is_file($zipPath),
            'A configured archive root redirected through a symlink must not authorize expiry.',
        );
        $cleanup = \Gallery\Services\admin_log_archive_cleanup_completed_slice(
            $root,
            $cutoff,
            microtime(true) + 10,
        );
        retention_db_assert(
            $cleanup['deleted_files'] === 2
                && !is_file($zipPath)
                && !is_file($zipPath . '.verified.json'),
            'Explicitly enabled archive cleanup must expire a verified old ZIP without live backlog or ZipArchive.',
        );

        $segmentDate = '2025-01-11';
        $segmentDirectory = $monthDirectory . '/.admin-logs-' . $segmentDate . '.segments';
        retention_db_assert(mkdir($segmentDirectory, 0700), 'Could not create the disposable segmented day.');
        $segments = [];
        $segmentNames = [];
        for ($part = 1; $part <= SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS; $part++) {
            $name = 'segment-' . sprintf('%06d', $part) . '.zip';
            $segmentPath = $segmentDirectory . '/' . $name;
            $payload = 'disposable verified segment ' . $part;
            file_put_contents($segmentPath, $payload);
            touch($segmentPath, strtotime('2025-01-13 00:00:00'));
            $segments[] = [
                'file' => $name,
                'segment_number' => $part,
                'row_count' => 1,
                'first_log_id' => $part,
                'last_log_id' => $part,
                'bytes' => strlen($payload),
                'sha256' => hash('sha256', $payload),
            ];
            $segmentNames[] = $name;
        }
        $publishedAt = '2025-01-12 00:00:00';
        $segmentIndex = [
            'format' => 'php-gallery-admin-log-segments-v1',
            'date' => $segmentDate,
            'published_at' => $publishedAt,
            'row_count' => SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS,
            'segments' => $segments,
        ];
        $cleanupReceipt = [
            'format' => 'php-gallery-admin-log-segment-cleanup-v1',
            'updated_at' => '2025-01-13 00:00:00',
            'completed_segments' => range(1, SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS),
            'confirmed_deleted_rows' => SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS,
            'segment_count' => SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS,
        ];
        $indexJson = json_encode($segmentIndex, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $cleanupJson = json_encode($cleanupReceipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        file_put_contents($segmentDirectory . '/day-index.json', $indexJson);
        file_put_contents($segmentDirectory . '/.cleanup-state.json', $cleanupJson);
        file_put_contents(
            $segmentDirectory . '/checkpoint.json',
            json_encode([
                'format' => 'php-gallery-admin-log-segments-v1',
                'date' => $segmentDate,
                'phase' => 'verified',
                'segments' => $segments,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
        file_put_contents($segmentDirectory . '/.worker.lock', '');
        file_put_contents($segmentDirectory . '/.foreign-retained-file', 'unknown content must remain');
        $GLOBALS['admin_log_retention_fixture_published'] = [
            'ok' => true,
            'path' => $segmentDirectory,
            'index' => $segmentIndex,
            'cleanup' => $cleanupReceipt,
            'retirement' => [],
        ];

        $retirementMarker = $segmentDirectory . '/.retirement-state.json';
        $scratch = $retirementMarker . '.tmp';
        $markerSeed = [
            'format' => 'php-gallery-admin-log-segment-retirement-v1',
            'date' => $segmentDate,
            'state' => 'validating',
            'published_at' => $publishedAt,
            'next_segment' => 1,
            'segment_count' => SEGMENT_RETENTION_DB_FIXTURE_SEGMENTS,
            'updated_at' => '2025-01-14 00:00:00',
            'max_segment_mtime' => 0,
            'index_sha256' => hash('sha256', $indexJson),
            'cleanup_sha256' => hash('sha256', $cleanupJson),
            'metadata_next' => 0,
        ];
        $scratchSource = $root . '/retirement-scratch-source';
        file_put_contents($scratchSource, 'owned scratch target');
        retention_db_assert(link($scratchSource, $scratch), 'Could not create the disposable hard-link control.');
        retention_db_assert(
            !\Gallery\Services\admin_log_archive_segment_retention_write_marker($retirementMarker, $markerSeed)
                && is_file($scratchSource) && is_file($scratch),
            'A hard-linked retirement scratch file must block mutation.',
        );
        unlink($scratch);
        retention_db_assert(symlink($scratchSource, $scratch), 'Could not create the disposable symlink control.');
        retention_db_assert(
            !\Gallery\Services\admin_log_archive_segment_retention_write_marker($retirementMarker, $markerSeed)
                && is_link($scratch),
            'A symlink retirement scratch file must block mutation.',
        );
        unlink($scratch);
        unlink($scratchSource);
        file_put_contents(
            $scratch,
            '{"format":"php-gallery-admin-log-segment-retirement-v1","date":"2025-01-11","state":"validating","updated_at":"stale-and-truncated',
        );

        $segmentCutoff = strtotime('2026-12-01 00:00:00');
        $firstSegmentSlice = \Gallery\Services\admin_log_archive_segment_retention_slice(
            $segmentDate,
            $segmentCutoff,
            microtime(true) + 10,
        );
        $currentMarker = json_decode((string) file_get_contents($retirementMarker), true);
        retention_db_assert(
            ($firstSegmentSlice['reason'] ?? '') === 'segment_validation_progress'
                && !file_exists($scratch)
                && is_array($currentMarker)
                && ($currentMarker['state'] ?? null) === 'validating',
            'A stale truncated owned scratch must be safely reclaimed and validation resumed.',
        );
        $lastSegmentSlice = $firstSegmentSlice;
        for ($launch = 0; $launch < 8 && empty($lastSegmentSlice['done']); $launch++) {
            $lastSegmentSlice = \Gallery\Services\admin_log_archive_segment_retention_slice(
                $segmentDate,
                $segmentCutoff,
                microtime(true) + 10,
            );
        }
        $currentMarker = json_decode((string) file_get_contents($retirementMarker), true);
        retention_db_assert(
            is_array($currentMarker)
                && ($currentMarker['state'] ?? null) === 'retired'
                && ($lastSegmentSlice['reason'] ?? '') === 'retired_unknown_content_preserved'
                && is_file($segmentDirectory . '/.foreign-retained-file'),
            'Repeated retirement launches must finish known metadata while preserving unknown content and its tombstone.',
        );
        foreach ($segmentNames as $name) {
            retention_db_assert(!file_exists($segmentDirectory . '/' . $name), 'A retired segment remained in the published day.');
        }
        retention_db_assert(
            !file_exists($segmentDirectory . '/day-index.json')
                && !file_exists($segmentDirectory . '/.cleanup-state.json')
                && !file_exists($segmentDirectory . '/checkpoint.json')
                && !file_exists($segmentDirectory . '/.worker.lock'),
            'Recognized retired metadata should be removed after the tombstone is durable.',
        );
        $repeatedRetirement = \Gallery\Services\admin_log_archive_segment_retention_slice(
            $segmentDate,
            $segmentCutoff,
            microtime(true) + 10,
        );
        retention_db_assert(
            ($repeatedRetirement['reason'] ?? '') === 'retired_unknown_content_preserved'
                && is_file($retirementMarker),
            'Repeated retirement must keep the exact retired identity while unknown data remains.',
        );
        fwrite(STDOUT, "PASS: disposable database Admin log retention without ZipArchive.\n");
    } finally {
        $pdo = null;
        retention_db_cleanup_paths($root, $cache);
        $server->exec('DROP DATABASE `' . $databaseName . '`');
    }
}
