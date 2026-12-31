<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_workflow_browser_test.php
 * Module Type: Regression Test
 * Purpose: Register real browser workflow coverage in PHP regression.
 * Responsibilities:
 *   - Delegate to the disposable workflow runner under its existing opt-in guards.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 * Real browser workflow registration through the ordinary central PHP regression suite.
 */
declare(strict_types=1);

require_once __DIR__ . '/support/gallery_workflow_safety.php';
use function GalleryWorkflow\check;
use function GalleryWorkflow\fixtureDatabase;
use function GalleryWorkflow\validateFixture;
use function Gallery\Services\admin_log_export_text;
use function Gallery\Services\admin_log_export_job_ensure_root;
use function Gallery\Services\admin_log_export_job_storage_usage;
use const Gallery\Services\ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES;

/**
 * Type: int. Units: records. Scope: one short browser clipboard regression.
 * Consumers: Admin Logs browser fixture seeding and exact payload validation.
 * Rationale: verify multiple ordered Unicode records in the browser; the export selection test covers the 1000-record boundary.
 */
const BROWSER_LOG_COPY_ROWS = 3;

/**
 * Prepare expected transport records from the independently seeded database rows.
 *
 * @param PDO $pdo Private migrated fixture database connection.
 * @param string $eventKey Exact event key owned by one export scenario.
 * @return array{records:list<array{string,string}>,digest:string} Ordered IDs and Unicode messages, plus the digest of the complete canonical TXT stream.
 */
function workflow_admin_log_export_expectation(PDO $pdo, string $eventKey): array
{
    $select = $pdo->prepare(
        'SELECT * FROM admin_logs WHERE event_key = ? ORDER BY created_at ASC, id ASC',
    );
    $select->execute([$eventKey]);
    $records = [];
    $digest = hash_init('sha256');
    foreach ($select as $row) {
        $records[] = [(string) $row['id'], (string) $row['message']];
        hash_update($digest, admin_log_export_text($row) . "\n");
    }
    return ['records' => $records, 'digest' => hash_final($digest)];
}

$browserTestStartedNs = hrtime(true);
$browser = (string) getenv('GALLERY_WORKFLOW_BROWSER');
if (
    $browser === 'disabled'
    && getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') !== '1'
) {
    echo
        "SKIP gallery workflow Chromium explicitly disabled by GALLERY_WORKFLOW_BROWSER\n";
    exit(0);
}
if (
    !getenv('GALLERY_WORKFLOW_FIXTURE')
    || $browser === ''
    || $browser === 'disabled'
) {
    $required =
        getenv('GALLERY_WORKFLOW_REQUIRED') === '1'
        || getenv('GALLERY_WORKFLOW_BROWSER_REQUIRED') === '1';
    echo
        ($required ? 'BLOCKED' : 'SKIP')
            . " gallery workflow full stack browser requires isolated fixture and Chromium\n";
    exit($required ? 1 : 0);
}
try {
    $token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
    $directory = validateFixture(
        (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
        $token,
    );
    check(is_file($browser), 'Browser unavailable.');
    $pdo = fixtureDatabase($directory, $token);
    $seed = json_decode(
        (string) file_get_contents($directory . '/seed.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    // Own one unlisted definition over the fixture's real public and gated
    // media. A one-photo grid exposes the native second page of either source.
    $pdo->prepare(
        "INSERT INTO smart_galleries
            (title, slug, rules_json, enabled, visibility, placement_mode,
             presentation_json, created_at, updated_at)
         VALUES ('Browser Smart read', 'browser-smart-read', ?, 1, 'public',
                 'unlisted', ?, NOW(), NOW())",
    )->execute([
        json_encode([
            'version' => 1,
            'root' => [
                'type' => 'group',
                'operator' => 'OR',
                'children' => array_map(
                    static fn(int $id): array => [
                        'type' => 'condition', 'field' => 'gallery',
                        'operator' => 'equals', 'value' => $id,
                    ],
                    [(int) $seed['root_id'], (int) $seed['protected_id']],
                ),
            ],
        ], JSON_THROW_ON_ERROR),
        json_encode([
            'version' => 1, 'grid_columns' => 1, 'grid_rows' => 1,
            'pagination_enabled' => true, 'lightbox_enabled' => true,
        ], JSON_THROW_ON_ERROR),
    ]);
    $smartId = (int) $pdo->lastInsertId();
    $pdo->exec(
        "INSERT INTO tags (name, slug, media_type, created_at, updated_at)
         VALUES ('Browser appearance', 'browser-appearance', 'image', NOW(), NOW())",
    );
    $appearanceTagId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO gallery_tags (gallery_id, tag_id) VALUES (?, ?)')
        ->execute([(int) $seed['root_id'], $appearanceTagId]);
    $pdo->prepare(
        'INSERT INTO image_tags (image_id, tag_id)
         SELECT id, ? FROM images WHERE gallery_id = ? ORDER BY id LIMIT 1',
    )->execute([$appearanceTagId, (int) $seed['root_id']]);
    $logEventKey = 'browser-log-' . $token;
    $severitySettingKey = 'admin_logs_severity_filter_json';
    $savedSeveritySetting = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key = ?',
    );
    $savedSeveritySetting->execute([$severitySettingKey]);
    $previousSeveritySetting = $savedSeveritySetting->fetchColumn();
    $logFixturePath = $directory . '/browser-log-records.json';
    require_once $directory . '/app/services/translations.php';
    require_once $directory . '/app/services/logs.php';
    require_once $directory . '/app/services/admin_log_export_jobs.php';
    $exportRoot = admin_log_export_job_ensure_root();
    $quotaDirectory = $exportRoot . '/' . $token . '00000000';
    $quotaPath = $quotaDirectory . '/artifact.txt';
    $ownsQuotaDirectory = false;
    try {
        $insertLog = $pdo->prepare(
            'INSERT INTO admin_logs '
                . '(level, category, severity, event_key, message, request_id, context_json, created_at, status) '
                . "VALUES (?, 'admin', ?, ?, ?, ?, ?, NOW(), 'todo')",
        );
        $pdo->beginTransaction();
        foreach (['info', 'warning', 'error'] as $severity) {
            $message = 'Příliš žluťoučký ' . $severity;
            $insertLog->execute([
                $severity,
                $severity,
                $logEventKey . '-sample',
                $message,
                'id' . $token,
                null,
            ]);
        }
        // The copy records are independent of the sample whose status changes in the bulk action.
        for ($index = 0; $index < BROWSER_LOG_COPY_ROWS; $index++) {
            $message = 'Příliš žluťoučký záznam ' . $index;
            $insertLog->execute([
                'info', 'info', $logEventKey . '-copy', $message, 'id' . $token,
                '{"source":"browser","detail":"Příliš žluťoučký"}',
            ]);
        }
        $pdo->commit();
        $clipboard = workflow_admin_log_export_expectation($pdo, $logEventKey . '-copy');
        $download = workflow_admin_log_export_expectation($pdo, $logEventKey . '-sample');
        check(count($clipboard['records']) === BROWSER_LOG_COPY_ROWS
            && count($download['records']) === 3, 'Admin Logs fixture has every intended record.');
        check(file_put_contents($logFixturePath, json_encode([
            'clipboard' => $clipboard,
            'download' => $download,
        ], JSON_THROW_ON_ERROR)) !== false, 'Admin Logs expected records were not written.');
        // A sparse file fills the logical persistent quota without a large write.
        check(mkdir($quotaDirectory, 0700), 'Admin Logs quota fixture directory unavailable.');
        $ownsQuotaDirectory = true;
        $quota = fopen($quotaPath, 'x');
        check(is_resource($quota), 'Admin Logs quota artifact unavailable.');
        try {
            check(ftruncate($quota, ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES),
                'Admin Logs could not fill its fixture quota.');
        } finally {
            fclose($quota);
        }
        check(admin_log_export_job_storage_usage() === ADMIN_LOG_EXPORT_JOB_MAX_TOTAL_STORAGE_BYTES,
            'Admin Logs must observe the full persistent export quota.');
        $browserRegistry = (static fn(): array => require dirname(__DIR__) . '/scripts/audit_registry.php')();
        $browserWatchdogSeconds = $browserRegistry['php_test_requirements'][basename(__FILE__)]['timeout'];
        /**
         * Reserve PHP fixture rollback after the owned browser finishes.
         * Type: integer. Units: milliseconds. Scope: one complete live Gallery browser test.
         * Consumers: PHP worker's propagation of the registry budget to Chromium.
         * Rationale: PHP owns database, Apache and filesystem cleanup outside the Node fixture.
         * @var int $browserParentCleanupMs
         */
        $browserParentCleanupMs = 5000;
        $browserRemainingMs = (int) floor($browserWatchdogSeconds * 1000
            - (hrtime(true) - $browserTestStartedNs) / 1000000 - $browserParentCleanupMs);
        check($browserRemainingMs > 0, 'No remaining Chromium lifecycle budget within the audit watchdog.');
        $process = proc_open(
            [
                (string) (getenv('GALLERY_WORKFLOW_NODE') ?: 'node'),
                __DIR__ . '/gallery_workflow_browser.mjs',
                $directory,
                $token,
                $browser,
                (string) $browserRemainingMs,
            ],
            [
                0 => ['pipe', 'r'],
                1 => STDOUT,
                2 => ['file', $directory . '/node.log', 'w'],
            ],
            $pipes,
            dirname(__DIR__),
            null,
            ['bypass_shell' => true],
        );
        check(is_resource($process), 'Browser runner unavailable.');
        fclose($pipes[0]);
        $browserStatus = proc_close($process);
        if ($browserStatus === 0) {
            $logStatus = $pdo->prepare(
                'SELECT severity, status FROM admin_logs WHERE event_key = ? ORDER BY id',
            );
            $logStatus->execute([$logEventKey . '-sample']);
            check(
                $logStatus->fetchAll(PDO::FETCH_KEY_PAIR) === [
                    'info' => 'todo', 'warning' => 'done', 'error' => 'todo',
                ],
                'Admin Logs bulk update must persist only the selected warning row.',
            );
            $exportDirectories = glob($exportRoot . '/*', GLOB_ONLYDIR);
            check($exportDirectories === [$quotaDirectory],
                'Admin Logs clipboard export must not create persistent export jobs.');
        }
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->prepare('DELETE FROM smart_galleries WHERE id = ?')->execute([$smartId]);
        $pdo->prepare('DELETE FROM admin_logs WHERE event_key IN (?, ?)')
            ->execute([$logEventKey . '-copy', $logEventKey . '-sample']);
        if (is_file($logFixturePath)) {
            unlink($logFixturePath);
        }
        if ($ownsQuotaDirectory) {
            if (is_file($quotaPath)) {
                unlink($quotaPath);
            }
            rmdir($quotaDirectory);
        }
        if ($previousSeveritySetting === false) {
            $pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')
                ->execute([$severitySettingKey]);
        } else {
            $pdo->prepare(
                'INSERT INTO app_settings (setting_key, setting_value, updated_at) '
                    . 'VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE '
                    . 'setting_value = VALUES(setting_value), updated_at = NOW()',
            )->execute([$severitySettingKey, $previousSeveritySetting]);
        }
    }
    if ($browserStatus !== 0) {
        // The Node runner emits only safe categorized fixture records; preserve
        // those in the central PHP child log before its temporary owner cleans up.
        $nodeLog = (string) @file_get_contents($directory . '/node.log');
        foreach (explode("\n", substr($nodeLog, -8192)) as $line) {
            if (
                preg_match(
                    '/^FAIL gallery workflow [a-zA-Z0-9 .:_()-]{1,500}$/D',
                    trim($line),
                ) === 1
            ) {
                fwrite(STDERR, trim($line) . "\n");
            }
        }
    }
    check(
        $browserStatus === 0,
        'Browser journey failed; see the categorized browser fixture record.',
    );
    $rows = $pdo->query(
        'SELECT id, title, folder_path, visibility FROM galleries '
            . "WHERE folder_path LIKE 'browser-%'",
    )->fetchAll(PDO::FETCH_ASSOC);
    check(
        count($rows) === 1 && $rows[0]['title'] === 'Browser edited 2',
        'Browser duplicate suppression or edit persistence failed.',
    );
    check(
        $rows[0]['visibility'] === 'public',
        'Browser visibility persistence failed.',
    );
    $breadcrumbSetting = $pdo->prepare(
        'SELECT setting_value FROM app_settings WHERE setting_key = ?',
    );
    $breadcrumbSetting->execute([
        'gallery_breadcrumb_style.' . (int) $rows[0]['id'],
    ]);
    check(
        $breadcrumbSetting->fetchColumn() === 'gradient',
        'Browser-selected gallery breadcrumb style was not persisted through the side panel.',
    );
    $sidecar = json_decode(
        (string) file_get_contents(
            $directory
                . '/galleries/'
                . $rows[0]['folder_path']
                . '/gallery.json',
        ),
        true,
    );
    check(
        ($sidecar['title'] ?? '') === 'Browser edited 2',
        'Browser sidecar mismatch.',
    );
    check(
        ($sidecar['breadcrumb_style'] ?? '') === 'gradient',
        'Browser-selected breadcrumb style was not preserved in the gallery sidecar.',
    );
    $statement = $pdo->prepare(
        'SELECT relative_path, width, height FROM images WHERE gallery_id = ?',
    );
    $statement->execute([$rows[0]['id']]);
    $images = $statement->fetchAll(PDO::FETCH_ASSOC);
    check(
        count($images) === 1
            && (int) $images[0]['width'] === 48
            && (int) $images[0]['height'] === 32,
        'Browser upload or restore image persistence failed.',
    );
    $result = json_decode(
        (string) file_get_contents($directory . '/browser-result.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    check(
        preg_match('/^[a-f0-9]{64}$/D', (string) ($result['imageHash'] ?? ''))
            === 1,
        'Browser upload digest missing.',
    );
    check(
        hash_file(
            'sha256',
            $directory
                . '/galleries/'
                . $rows[0]['folder_path']
                . '/'
                . $images[0]['relative_path'],
        ) === $result['imageHash'],
        'Browser uploaded and restored original hash mismatch.',
    );
    $statement = $pdo->prepare(
        "SELECT COUNT(*) FROM gallery_trash_entries WHERE original_folder_path = ? AND status = 'restored'",
    );
    $statement->execute([$rows[0]['folder_path']]);
    check(
        (int) $statement->fetchColumn() === 1,
        'Browser recoverable delete and restore ledger mismatch.',
    );

    // Own a small anonymous tag result set after the authenticated workflow has
    // completed. Browser edited 2 sorts before the seeded Seed gallery.
    $tagSlug = 'seo-tag-' . $token;
    $pdo->prepare(
        'INSERT INTO tags (name, slug, media_type, created_at, updated_at) '
            . "VALUES ('SEO pagination fixture', ?, 'image', NOW(), NOW())",
    )->execute([$tagSlug]);
    $tagId = (int) $pdo->lastInsertId();
    $tagLink = $pdo->prepare(
        'INSERT INTO gallery_tags (gallery_id, tag_id) VALUES (?, ?)',
    );
    foreach ([(int) $rows[0]['id'], (int) $seed['root_id']] as $galleryId) {
        $tagLink->execute([$galleryId, $tagId]);
    }
    $saveSetting = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value, updated_at) '
            . 'VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE '
            . 'setting_value = VALUES(setting_value), updated_at = NOW()',
    );
    foreach ([
        'pagination_enabled' => '1',
        'pagination_columns' => '1',
        'pagination_rows' => '1',
        'tag_page_gallery_grid_columns' => '1',
        'tag_page_gallery_grid_rows' => '1',
    ] as $key => $value) {
        $saveSetting->execute([$key, $value]);
    }
    $endpoint = (string) json_decode(
        (string) file_get_contents($directory . '/endpoint.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    )['url'];
    $runSeoBrowser = static function (string $mode) use (
        $directory,
        $endpoint,
        $tagSlug,
        $rows,
        $seed,
        $browser,
    ): string {
        $seoBrowserLog = $directory . '/seo-tag-pagination-' . $mode . '.log';
        $seoProcess = proc_open(
            [
                (string) (getenv('GALLERY_WORKFLOW_NODE') ?: 'node'),
                __DIR__ . '/seo_tag_pagination_browser.mjs',
                $endpoint,
                $tagSlug,
                (string) $rows[0]['id'],
                (string) $seed['root_id'],
                $browser,
                $mode,
            ],
            [
                0 => ['pipe', 'r'],
                1 => ['file', $seoBrowserLog, 'w'],
                2 => ['file', $seoBrowserLog, 'a'],
            ],
            $seoPipes,
            dirname(__DIR__),
            null,
            ['bypass_shell' => true],
        );
        check(is_resource($seoProcess), 'SEO pagination browser runner unavailable.');
        fclose($seoPipes[0]);
        $seoStatus = proc_close($seoProcess);
        $seoOutput = (string) @file_get_contents($seoBrowserLog);
        $seoFailure = '';
        foreach (explode("\n", $seoOutput) as $line) {
            if (preg_match(
                '/^BROWSER FAIL SEO tag pagination [a-zA-Z0-9 .:_()-]{1,300}$/D',
                trim($line),
            ) === 1) {
                $seoFailure = trim($line);
                break;
            }
        }
        check(
            $seoStatus === 0
                && str_contains($seoOutput, 'BROWSER PASS SEO tag pagination '),
            'Anonymous generated tag pagination browser regression failed.'
                . ($seoFailure !== '' ? ' ' . $seoFailure : ''),
        );
        return $seoOutput;
    };
    $enabledOutput = $runSeoBrowser('enabled');
    check(
        str_contains($enabledOutput, 'generated next link'),
        'Enabled tag pagination must exercise its generated next link.',
    );
    $saveSetting->execute(['pagination_enabled', '0']);
    $disabledOutput = $runSeoBrowser('disabled');
    check(
        str_contains($disabledOutput, 'pagination disabled canonical'),
        'Disabled tag pagination must canonicalize to the base tag URL.',
    );
    echo "PASS gallery workflow browser database and sidecar postconditions\n";
} catch (Throwable $exception) {
    // Assertions use authored labels. Database exceptions may contain private
    // connection details, so retain their category and argument-free locations.
    $reason = $exception instanceof PDOException
        ? 'database dependency or persistence failure'
        : $exception->getMessage();
    $reason = substr(
        (string) preg_replace('/[^a-zA-Z0-9 .:_()-]/', ' ', $reason),
        0,
        400,
    );
    fwrite(STDERR, 'FAIL gallery workflow ' . $reason . "\n");
    foreach (array_slice($exception->getTrace(), 0, 8) as $frame) {
        fwrite(
            STDERR,
            'FAIL gallery workflow stack '
                . basename((string) ($frame['file'] ?? 'unknown'))
                . ':'
                . (int) ($frame['line'] ?? 0)
                . ' '
                . (string) ($frame['function'] ?? 'unknown')
                . "\n",
        );
    }
    exit(1);
}
