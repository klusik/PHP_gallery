<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_legacy_exact_ids_test.php
 * Module Type: Regression Test
 * Purpose: Prove v1 ZIP cleanup uses exact verified IDs and preserves late rows.
 * Responsibilities:
 *   - Stream and validate legacy JSON member IDs, date, count and digest
 *   - Exercise bounded explicit-ID reads/deletes against disposable SQLite
 *   - Retain malformed archive and late lower-ID negative controls
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /**
     * Return this test's disposable SQL fixture.
     * @return \PDO In-memory SQLite connection containing synthetic logs only.
     */
    function db(): \PDO
    {
        return $GLOBALS['admin_log_legacy_exact_ids_pdo'];
    }
}

namespace {
    use function Gallery\Models\admin_log_archive_model_count_day_rows;
    use function Gallery\Models\admin_log_archive_model_delete_verified_ids_batch;
    use function Gallery\Models\admin_log_archive_model_existing_legacy_ids;
    use function Gallery\Services\admin_log_archive_legacy_verified_ids;

    require_once __DIR__ . '/../app/models/admin_log_archives.php';
    require_once __DIR__ . '/../app/services/admin_log_archives.php';

    /**
     * Type: int. Units: random bytes. Scope: one legacy archive test workspace.
     * Consumers: private temporary directory identity.
     * Rationale: eight bytes give each disposable workspace a unique name.
     */
    const ADMIN_LOG_LEGACY_EXACT_TEST_RANDOM_BYTES = 8;

    /**
     * Throw with test-authored context when one reconciliation invariant fails.
     * @param bool $condition Expected invariant.
     * @param string $message Safe assertion message.
     * @return void Returns normally when the assertion holds.
     */
    function admin_log_legacy_exact_check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    /**
     * Build one bounded v1 ZIP with the real line-oriented legacy JSON shape.
     * @param string $path Temporary ZIP path owned by this test.
     * @param string $date Canonical archive day.
     * @param list<array{id:int,created_at:string}> $rows Ordered fixture rows.
     * @param bool $duplicateLast Whether to repeat the final row ID as a negative.
     * @return array<string,mixed> Outer manifest embedded into the ZIP.
     */
    function admin_log_legacy_exact_create_zip(
        string $path,
        string $date,
        array $rows,
        bool $duplicateLast = false,
    ): array {
        $bounds = \Gallery\Services\admin_log_archive_day_bounds($date);
        $jsonName = 'admin-logs-' . $date . '.json';
        $htmlName = 'admin-logs-' . $date . '.html';
        $manifestRows = $rows;
        if ($duplicateLast && $rows !== []) {
            $manifestRows[] = $rows[array_key_last($rows)];
        }
        $json = "{\n  \"archive\": {},\n  \"logs\": [\n";
        foreach ($manifestRows as $index => $row) {
            $encoded = json_encode(
                $row,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR,
            );
            $json .= '    ' . $encoded
                . ($index + 1 < count($manifestRows) ? ',' : '')
                . "\n";
        }
        $json .= "  ]\n}\n";
        $html = '<!doctype html><title>synthetic archive</title>';
        $manifest = [
            'schema' => \Gallery\Services\ADMIN_LOG_ARCHIVE_SCHEMA,
            'archive_version' => 1,
            'application_version' => 'fixture',
            'date' => $date,
            'period_start' => $bounds['start'],
            'period_end' => $bounds['end'],
            'created_at' => $bounds['start'],
            'row_count' => count($manifestRows),
            'first_log_id' => (int) $manifestRows[0]['id'],
            'last_log_id' => (int) $manifestRows[array_key_last($manifestRows)]['id'],
            'first_created_at' => $manifestRows[0]['created_at'],
            'last_created_at' => $manifestRows[array_key_last($manifestRows)]['created_at'],
            'json_file' => $jsonName,
            'html_file' => $htmlName,
            'json_bytes' => strlen($json),
            'html_bytes' => strlen($html),
            'json_sha256' => hash('sha256', $json),
            'html_sha256' => hash('sha256', $html),
        ];
        $zip = new \ZipArchive();
        admin_log_legacy_exact_check(
            $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true,
            'Could not open the disposable legacy ZIP.',
        );
        $manifestJson = json_encode(
            $manifest,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        admin_log_legacy_exact_check(
            $zip->addFromString($jsonName, $json)
                && $zip->addFromString($htmlName, $html)
                && $zip->addFromString('manifest.json', $manifestJson . "\n")
                && $zip->close(),
            'Could not create the disposable legacy ZIP members.',
        );
        return $manifest;
    }

    /**
     * Remove one temporary tree created by this test.
     * @param string $directory Owned temporary workspace.
     * @return void Deletes only files below the workspace.
     */
    function admin_log_legacy_exact_remove_tree(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $resolved = realpath($directory);
        $temporary = realpath(sys_get_temp_dir());
        admin_log_legacy_exact_check(
            is_string($resolved)
                && is_string($temporary)
                && dirname($resolved) === $temporary,
            'Refusing cleanup outside the owned temporary workspace.',
        );
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $resolved,
                \RecursiveDirectoryIterator::SKIP_DOTS,
            ),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($resolved);
    }

    if (!class_exists(\ZipArchive::class)
        || !in_array('sqlite', \PDO::getAvailableDrivers(), true)
    ) {
        $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
        echo ($required ? 'BLOCKED' : 'SKIP')
            . " legacy archive exact-ID regression needs ZipArchive and PDO SQLite\n";
        exit($required ? 1 : 0);
    }

    $pdo = new \PDO('sqlite::memory:', null, null, [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]);
    $GLOBALS['admin_log_legacy_exact_ids_pdo'] = $pdo;
    $pdo->exec(
        'CREATE TABLE admin_logs (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL)',
    );
    $date = '2020-06-05';
    $start = $date . ' 00:00:00';
    $end = '2020-06-06 00:00:00';
    // Structural vectors deliberately leave IDs 110 and 130 as gaps.
    $archivedRows = [
        ['id' => 100, 'created_at' => $date . ' 12:00:00'],
        ['id' => 120, 'created_at' => $date . ' 12:01:00'],
        ['id' => 140, 'created_at' => $date . ' 12:02:00'],
    ];
    $insert = $pdo->prepare(
        'INSERT INTO admin_logs (id, created_at) VALUES (?, ?)',
    );
    foreach ($archivedRows as $row) {
        $insert->execute([$row['id'], $row['created_at']]);
    }
    // This late row has a lower ID inside the archived range but is absent from the ZIP.
    $insert->execute([130, $date . ' 12:03:00']);
    $insert->execute([150, '2020-06-07 12:00:00']);

    $temporary = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'admin-log-legacy-exact-'
        . bin2hex(random_bytes(ADMIN_LOG_LEGACY_EXACT_TEST_RANDOM_BYTES));
    admin_log_legacy_exact_check(mkdir($temporary, 0700), 'Could not create fixture workspace.');
    try {
        $validPath = $temporary . '/valid.zip';
        $manifest = admin_log_legacy_exact_create_zip(
            $validPath,
            $date,
            $archivedRows,
        );
        $verifiedZip = \Gallery\Services\admin_log_archive_verify_file(
            $validPath,
            $date,
        );
        admin_log_legacy_exact_check(
            ($verifiedZip['ok'] ?? false) === true,
            'A valid legacy ZIP must pass the complete archive verifier.',
        );
        $manifest = (array) $verifiedZip['manifest'];
        $parsed = admin_log_archive_legacy_verified_ids($validPath, $manifest);
        admin_log_legacy_exact_check(
            ($parsed['ok'] ?? false) === true
                && $parsed['ids'] === [100, 120, 140],
            'Valid legacy JSON must yield its exact ordered unique IDs.',
        );
        $tamperedZip = new \ZipArchive();
        admin_log_legacy_exact_check(
            $tamperedZip->open($validPath) === true,
            'Could not reopen the disposable legacy ZIP for digest injection.',
        );
        $tamperedJson = $tamperedZip->getFromName($manifest['json_file']);
        admin_log_legacy_exact_check(is_string($tamperedJson), 'Could not read the v1 JSON member.');
        admin_log_legacy_exact_check(
            $tamperedZip->deleteName($manifest['json_file']),
            'Could not remove the original JSON member for digest injection.',
        );
        admin_log_legacy_exact_check(
            $tamperedZip->addFromString(
            $manifest['json_file'],
            str_replace('"id":120', '"id":121', $tamperedJson),
            ),
            'Could not replace the JSON member for digest injection.',
        );
        $tamperedZip->close();
        $digestFailure = admin_log_archive_legacy_verified_ids(
            $validPath,
            $manifest,
        );
        admin_log_legacy_exact_check(
            ($digestFailure['ok'] ?? true) === false
                && ($digestFailure['reason'] ?? '')
                    === 'legacy_archive_rows_or_digest_invalid',
            'A valid-shape legacy member with changed bytes must fail its digest.',
        );
        $tamperedVerification = \Gallery\Services\admin_log_archive_verify_file(
            $validPath,
            $date,
        );
        admin_log_legacy_exact_check(
            ($tamperedVerification['ok'] ?? true) === false,
            'The full ZIP verifier must refuse a changed JSON member digest.',
        );
        // Restore the independently generated valid ZIP before using its IDs.
        $manifest = admin_log_legacy_exact_create_zip(
            $validPath,
            $date,
            $archivedRows,
        );
        $parsed = admin_log_archive_legacy_verified_ids($validPath, $manifest);
        $liveRows = admin_log_archive_model_existing_legacy_ids($parsed['ids']);
        admin_log_legacy_exact_check(
            array_column($liveRows, 'id') === [100, 120, 140],
            'Explicit-ID reads must return only archived identities.',
        );
        $deleted = admin_log_archive_model_delete_verified_ids_batch(
            $parsed['ids'],
            $start,
            $end,
        );
        admin_log_legacy_exact_check(
            $deleted === 3
                && admin_log_archive_model_existing_legacy_ids($parsed['ids']) === []
                && admin_log_archive_model_count_day_rows($start, $end) === 1
                && (int) $pdo->query(
                    'SELECT COUNT(*) FROM admin_logs WHERE id = 130',
                )->fetchColumn() === 1
                && (int) $pdo->query(
                    'SELECT COUNT(*) FROM admin_logs WHERE id = 150',
                )->fetchColumn() === 1,
            'Exact-ID cleanup must preserve the late gap row and out-of-day row.',
        );
        admin_log_legacy_exact_check(
            admin_log_archive_model_delete_verified_ids_batch(
                $parsed['ids'],
                $start,
                $end,
            ) === 0
                && admin_log_archive_model_count_day_rows($start, $end) === 1,
            'Retry must remain idempotent and preserve unrepresented day rows.',
        );

        $duplicatePath = $temporary . '/duplicate.zip';
        $duplicateManifest = admin_log_legacy_exact_create_zip(
            $duplicatePath,
            $date,
            [['id' => 160, 'created_at' => $date . ' 13:00:00']],
            true,
        );
        $duplicate = admin_log_archive_legacy_verified_ids(
            $duplicatePath,
            $duplicateManifest,
        );
        admin_log_legacy_exact_check(
            ($duplicate['ok'] ?? true) === false
                && ($duplicate['reason'] ?? '') === 'legacy_archive_rows_invalid',
            'Duplicate legacy IDs must be rejected before database cleanup.',
        );
        $oversizedManifest = $manifest;
        $oversizedManifest['row_count'] = 2001;
        $oversized = admin_log_archive_legacy_verified_ids(
            $validPath,
            $oversizedManifest,
        );
        admin_log_legacy_exact_check(
            ($oversized['ok'] ?? true) === false
                && ($oversized['reason'] ?? '') === 'legacy_manifest_out_of_bounds',
            'An archive beyond the bounded legacy row count must fail closed.',
        );
        echo "PASS legacy archive exact IDs, date scope, digest and retry\n";
    } finally {
        admin_log_legacy_exact_remove_tree($temporary);
    }
}
