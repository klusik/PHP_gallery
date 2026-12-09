<?php

/**
 * Project: PHP Gallery
 * Module Type: Regression Test
 * Purpose: Protect recoverable gallery trash behavior.
 * Responsibilities:
 *   - Verify retention, path/token rules, fixture file moves and schema refusal.
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/gallery_trash_model_test.php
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
/**
 * Regression contracts for the recoverable gallery trash bin.
 *
 * The tests cover the pure retention/token/path model, the real filesystem move
 * used to take a gallery out of galleries_root(), and the source contracts that
 * keep an unverifiable trash schema from silently falling back to permanent
 * deletion. No live database or browser is required.
 */

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/support/php_source.php';
    require_once __DIR__ . '/support/gallery_edit_writer_source.php';

    /** Fail this standalone test with one concise contract message.
     *
     * @param bool $condition Whether the asserted trash contract holds.
     * @param string $message Failure explanation written to stderr.
     * @return void Exit with failure when the condition is false.
     */
    function gallery_trash_assert(bool $condition, string $message): void
    {
        if (!$condition) {
            fwrite(STDERR, "FAIL: {$message}\n");
            exit(1);
        }
    }

    /** Remove a temporary fixture tree created by this test.
     *
     * @param string $path File or directory path owned by this fixture.
     * @return void Remove files and recursively remove directories when present.
     */
    function gallery_trash_test_rmtree(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            gallery_trash_test_rmtree($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
    }
}

namespace Gallery\Core {
    require_once __DIR__ . '/support/php_source.php';
    /** Test double for normalize_relative_path().
     *
     * @param string $path Candidate relative path to normalize.
     * @return string Slash-separated relative path; parent traversal throws.
     */
    function normalize_relative_path(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \RuntimeException('Invalid relative path.');
            }
            $segments[] = $segment;
        }
        return implode('/', $segments);
    }

    /** Test double for now_sql().
     *
     * @return string Current timestamp formatted for MySQL DATETIME fields.
     */
    function now_sql(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** Test double for path_inside().
     *
     * @param string $root Allowed parent path.
     * @param string $path Candidate path to check.
     * @return bool Whether the normalized candidate equals or descends from root.
     */
    function path_inside(string $root, string $path): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return $path === $root || str_starts_with($path, $root . '/');
    }

    /**
     * Test double for db(); trash model tests must never reach a query.
     *
     * @return \PDO Declared database handle type; this double always throws.
     */
    function db(): \PDO
    {
        throw new \RuntimeException(
            'The trash model test must not reach the database.',
        );
    }
}

namespace Gallery\Services {
    /** Test double for app_setting().
     *
     * @param string $key Setting identifier requested by the trash service.
     * @param string|null $default Value used when the setting is absent.
     * @return string|null Stored fixture value, or the supplied default.
     */
    function app_setting(string $key, ?string $default = null): ?string
    {
        return $GLOBALS['gallery_trash_test_settings'][$key] ?? $default;
    }

    /** Test double for set_app_setting().
     *
     * @param string $key Setting identifier to update.
     * @param string|null $value New value, or null to retain the owner's null semantics.
     * @return void Store the value in fixture state.
     */
    function set_app_setting(string $key, ?string $value): void
    {
        $GLOBALS['gallery_trash_test_settings'][$key] = $value;
    }

    /** Test double for delete_directory_tree() used by the cross-device move fallback.
     *
     * @param string $directory Directory selected for removal.
     * @param string $allowedRoot Root boundary that the directory must stay below.
     * @return void Remove the owned tree, or throw when the path is unsafe.
     */
    function delete_directory_tree(string $directory, string $allowedRoot): void
    {
        if (
            $directory === ''
            || $directory === $allowedRoot
            || !\str_starts_with($directory, $allowedRoot)
        ) {
            throw new \RuntimeException('Refusing to delete an unsafe path.');
        }
        \gallery_trash_test_rmtree($directory);
    }

    /** Test double for schema_inspection_is_available().
     *
     * @param array{state?:string} $status Schema inspection result.
     * @return bool Whether the inspection state is available.
     */
    function schema_inspection_is_available(array $status): bool
    {
        return (string) ($status['state'] ?? '') === 'available';
    }

    /**
     * Test double for schema_inspection_column().
     *
     * @param string $table Table name whose known columns are checked.
     * @param string $column Column name to look up in the fixture map.
     * @return array{state:'available'|'missing'} Whether the column is present.
     */
    function schema_inspection_column(string $table, string $column): array
    {
        $known = $GLOBALS['gallery_trash_test_columns'][$table] ?? [];
        return [
            'state' => in_array($column, $known, true)
                ? 'available'
                : 'missing',
        ];
    }

    /**
     * Test double for galleries_root().
     *
     * @return string Configured gallery root, or the deterministic temporary fallback.
     */
    function galleries_root(): string
    {
        return (
            $GLOBALS['gallery_trash_test_galleries_root']
                ?? sys_get_temp_dir()
                . DIRECTORY_SEPARATOR
                . 'gallery_trash_root'
        );
    }

    require_once __DIR__ . '/../app/services/gallery_trash.php';
}

namespace Gallery\Models {
    require_once __DIR__ . '/../app/models/gallery_trash.php';
}

namespace {
    $root = dirname(__DIR__);
    $GLOBALS['gallery_trash_test_settings'] = [];
    $GLOBALS['gallery_trash_test_columns'] = [];

    \Gallery\Models\gallery_trash_model_assert_complete_delete_count(2, 2);
    $partialDeleteRejected = false;
    try {
        \Gallery\Models\gallery_trash_model_assert_complete_delete_count(1, 2);
    } catch (RuntimeException) {
        $partialDeleteRejected = true;
    }
    gallery_trash_assert(
        $partialDeleteRejected,
        'A partial row delete is rejected before the Trash transition can commit.',
    );

    $completeTrashResult = [
        'requested_root_count' => 1,
        'root_count' => 1,
        'row_count' => 1,
        'expected_row_count' => 1,
        'missing_folders' => 0,
        'failed_root_count' => 0,
        'entries' => ['durable-entry'],
        'failures' => [],
    ];
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_result_complete(
            $completeTrashResult,
            1,
        ),
        'A durable single-root result with rows and files is complete.',
    );
    foreach ([
        ['missing_folders' => 1],
        ['failed_root_count' => 1],
        ['root_count' => 0],
        ['row_count' => 0],
        ['expected_row_count' => 2],
        ['entries' => []],
        ['failures' => [['gallery_id' => 1, 'error' => 'partial']]],
    ] as $incompleteFields) {
        gallery_trash_assert(
            !\Gallery\Services\gallery_trash_result_complete(
                array_replace($completeTrashResult, $incompleteFields),
                1,
            ),
            'Missing files, rows, durable entries, or any failed root prevent completion.',
        );
    }

    // ---------------------------------------------------------------------
    // 1. Retention model
    // ---------------------------------------------------------------------
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_retention_days()
            === \Gallery\Services\GALLERY_TRASH_DEFAULT_RETENTION_DAYS,
        'An unconfigured trash bin keeps galleries for the documented 30-day default.',
    );
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_normalize_retention_days(0) === 1
            && \Gallery\Services\gallery_trash_normalize_retention_days(-99)
                === 1
            && \Gallery\Services\gallery_trash_normalize_retention_days(100000)
                === 365
            && \Gallery\Services\gallery_trash_normalize_retention_days(30)
                === 30,
        'Retention length is clamped to the supported one-to-365-day range.',
    );

    $GLOBALS['gallery_trash_test_settings']['gallery_trash_retention_days'] = '7';
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_retention_days() === 7,
        'A configured retention value is read back through app settings.',
    );

    gallery_trash_assert(
        \Gallery\Services\gallery_trash_enabled(),
        'The trash bin is enabled by default so an ordinary delete stays recoverable.',
    );
    $GLOBALS['gallery_trash_test_settings']['gallery_trash_enabled'] = '0';
    gallery_trash_assert(
        !\Gallery\Services\gallery_trash_enabled(),
        'An explicit opt-out disables the trash bin.',
    );
    $GLOBALS['gallery_trash_test_settings']['gallery_trash_enabled'] = '1';

    gallery_trash_assert(
        !\Gallery\Services\gallery_trash_auto_purge_enabled()
            && !\Gallery\Services\gallery_trash_auto_purge_active(),
        'Automatic retention purge is disabled by default.',
    );

    gallery_trash_assert(
        \Gallery\Services\gallery_trash_purge_batch_size() === 25,
        'Scheduled purging uses a bounded default batch size.',
    );

    \Gallery\Services\set_gallery_trash_settings(true, false, 500, 100000);
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_retention_days() === 365
            && \Gallery\Services\gallery_trash_purge_batch_size() === 100
            && \Gallery\Services\gallery_trash_enabled()
            && !\Gallery\Services\gallery_trash_auto_purge_enabled(),
        'Saving settings clamps retention/batch values and preserves the independent auto-purge opt-in.',
    );

    // ---------------------------------------------------------------------
    // 2. Token and path safety
    // ---------------------------------------------------------------------
    $tokenRejected = false;
    foreach ([
        '',
        '../etc',
        'ZZZZ',
        str_repeat('a', 31),
        str_repeat('a', 33),
        'a/b',
    ] as $badToken) {
        try {
            \Gallery\Services\gallery_trash_assert_token($badToken);
            $tokenRejected = false;
            break;
        } catch (\RuntimeException) {
            $tokenRejected = true;
        }
    }
    gallery_trash_assert(
        $tokenRejected,
        'Every non-hexadecimal trash token is rejected before a path is built from it.',
    );

    $goodToken = str_repeat('ab', 16);
    \Gallery\Services\gallery_trash_assert_token($goodToken);
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_relative_path($goodToken)
            === 'data/gallery-trash/' . $goodToken,
        'The stored trash path stays project-relative and inside persistent runtime data.',
    );
    gallery_trash_assert(
        !str_contains(
            \Gallery\Services\gallery_trash_relative_path($goodToken),
            'galleries/',
        ),
        'The trash store never lives inside the gallery root that discovery and scanning walk.',
    );

    // A restore names its destination before the ancestor chain is recreated, so the
    // gallery path helper must not require the folder or its parent to exist yet.
    gallery_trash_assert(
        str_ends_with(
            \Gallery\Services\gallery_trash_gallery_path(
                'trips/does-not-exist-yet',
            ),
            DIRECTORY_SEPARATOR
                . 'trips'
                . DIRECTORY_SEPARATOR
                . 'does-not-exist-yet',
        ),
        'A future gallery destination can be named before its folder or parent exists.',
    );
    $traversalRejected = 0;
    foreach (['', '.', '..', 'a/../../etc', 'trips/../..'] as $badPath) {
        try {
            \Gallery\Services\gallery_trash_gallery_path($badPath);
        } catch (\RuntimeException) {
            $traversalRejected++;
        }
    }
    gallery_trash_assert(
        $traversalRejected === 5,
        'Empty and traversal gallery paths are rejected before any filesystem work.',
    );

    gallery_trash_assert(
        \Gallery\Services\gallery_trash_normalize_origin('dashboard_bulk')
            === 'dashboard_bulk'
            && \Gallery\Services\gallery_trash_normalize_origin('public_inline')
                === 'public_inline'
            && \Gallery\Services\gallery_trash_normalize_origin('<script>')
                === 'other',
        'The stored deletion origin is restricted to a bounded vocabulary.',
    );

    // ---------------------------------------------------------------------
    // 3. Retention countdown
    // ---------------------------------------------------------------------
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_days_remaining(['purge_after' => date(
            'Y-m-d H:i:s',
            time() + (86400 * 10) + 60,
        )]) === 11,
        'A future retention deadline rounds partial remaining days up for the countdown.',
    );
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_days_remaining(['purge_after' => date(
            'Y-m-d H:i:s',
            time() - 86400,
        )]) === 0
            && \Gallery\Services\gallery_trash_days_remaining([
                'purge_after' => '',
            ]) === 0,
        'An elapsed or unreadable deadline never reports a negative countdown.',
    );

    // ---------------------------------------------------------------------
    // 4. Restorable column filtering
    // ---------------------------------------------------------------------
    $GLOBALS['gallery_trash_test_columns'] = [
        'galleries' => ['visibility', 'sort_order', 'access_password_hash'],
        'images' => ['title', 'sort_order'],
    ];
    $galleryColumns = \Gallery\Services\gallery_trash_existing_columns(
        'galleries',
        \Gallery\Services\gallery_trash_restorable_gallery_columns(),
    );
    gallery_trash_assert(
        in_array('visibility', $galleryColumns, true)
            && in_array('access_password_hash', $galleryColumns, true)
            && !in_array('nsfw_enabled', $galleryColumns, true)
            && !in_array('gps_map_enabled', $galleryColumns, true),
        'Restore re-applies only gallery columns whose presence was positively confirmed.',
    );
    $imageColumns = \Gallery\Services\gallery_trash_existing_columns(
        'images',
        \Gallery\Services\gallery_trash_restorable_image_columns(),
    );
    gallery_trash_assert(
        $imageColumns === ['title', 'sort_order'],
        'Restore re-applies only image columns whose presence was positively confirmed.',
    );
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_existing_columns('galleries', ['id'])
            === [],
        'An unconfirmed optional column is omitted instead of guessed.',
    );

    // ---------------------------------------------------------------------
    // 5. Real filesystem move behavior
    // ---------------------------------------------------------------------
    $fixtureRoot =
        sys_get_temp_dir()
        . DIRECTORY_SEPARATOR
        . 'gallery_trash_test_'
        . bin2hex(random_bytes(6));
    $source =
        $fixtureRoot
        . DIRECTORY_SEPARATOR
        . 'galleries'
        . DIRECTORY_SEPARATOR
        . 'trip';
    mkdir($source . DIRECTORY_SEPARATOR . 'sub', 0775, true);
    file_put_contents(
        $source . DIRECTORY_SEPARATOR . 'gallery.json',
        '{"title":"Trip"}',
    );
    file_put_contents($source . DIRECTORY_SEPARATOR . 'a.jpg', str_repeat(
        'x',
        1024,
    ));
    file_put_contents($source
        . DIRECTORY_SEPARATOR
        . 'sub'
        . DIRECTORY_SEPARATOR
        . 'b.jpg', str_repeat('y', 2048));

    // Trash storage must be disjoint from the configured live gallery root in both directions.
    $liveRoot = $fixtureRoot . DIRECTORY_SEPARATOR . 'live-root';
    $separateTrashRoot = $fixtureRoot . DIRECTORY_SEPARATOR . 'separate-trash';
    $nestedTrashRoot = $liveRoot . DIRECTORY_SEPARATOR . 'trash';
    mkdir($liveRoot, 0775, true);
    mkdir($separateTrashRoot, 0775, true);
    mkdir($nestedTrashRoot, 0775, true);
    $GLOBALS['gallery_trash_test_galleries_root'] = $liveRoot;
    \Gallery\Services\gallery_trash_assert_storage_root_disjoint(
        $separateTrashRoot,
    );
    $overlapRejected = false;
    try {
        \Gallery\Services\gallery_trash_assert_storage_root_disjoint(
            $nestedTrashRoot,
        );
    } catch (\RuntimeException) {
        $overlapRejected = true;
    }
    gallery_trash_assert(
        $overlapRejected,
        'Trash storage nested under galleries_root is rejected.',
    );
    $parentOverlapRejected = false;
    try {
        \Gallery\Services\gallery_trash_assert_storage_root_disjoint(
            $fixtureRoot,
        );
    } catch (\RuntimeException) {
        $parentOverlapRejected = true;
    }
    gallery_trash_assert(
        $parentOverlapRejected,
        'A trash root that contains galleries_root is also rejected.',
    );
    unset($GLOBALS['gallery_trash_test_galleries_root']);

    gallery_trash_assert(
        \Gallery\Services\gallery_trash_directory_size($source)
            === (1024 + 2048 + 16),
        'The recorded payload size sums every file in the moved subtree.',
    );

    $destination =
        $fixtureRoot
        . DIRECTORY_SEPARATOR
        . 'trash'
        . DIRECTORY_SEPARATOR
        . 'payload'
        . DIRECTORY_SEPARATOR
        . 'trip';
    \Gallery\Services\gallery_trash_move_directory(
        $source,
        $destination,
        $fixtureRoot,
    );
    gallery_trash_assert(
        !is_dir($source)
            && is_file($destination . DIRECTORY_SEPARATOR . 'gallery.json')
            && is_file(
                $destination
                    . DIRECTORY_SEPARATOR
                    . 'sub'
                    . DIRECTORY_SEPARATOR
                    . 'b.jpg',
            ),
        'Trashing moves the whole subtree, including sidecars and nested subgalleries, out of the gallery root.',
    );

    // The reverse move is the restore path and must reproduce the original tree.
    \Gallery\Services\gallery_trash_move_directory(
        $destination,
        $source,
        $fixtureRoot,
    );
    gallery_trash_assert(
        is_file($source . DIRECTORY_SEPARATOR . 'a.jpg')
            && is_file(
                $source
                    . DIRECTORY_SEPARATOR
                    . 'sub'
                    . DIRECTORY_SEPARATOR
                    . 'b.jpg',
            )
            && !is_dir($destination),
        'Restoring moves the complete payload back to its original location.',
    );

    $moveRefused = false;
    try {
        \Gallery\Services\gallery_trash_move_directory(
            $fixtureRoot . DIRECTORY_SEPARATOR . 'missing',
            $destination,
            $fixtureRoot,
        );
    } catch (\RuntimeException) {
        $moveRefused = true;
    }
    gallery_trash_assert(
        $moveRefused,
        'Moving a missing source folder fails instead of creating an empty trash entry.',
    );

    $overwriteRefused = false;
    try {
        \Gallery\Services\gallery_trash_move_directory(
            $source,
            $source,
            $fixtureRoot,
        );
    } catch (\RuntimeException) {
        $overwriteRefused = true;
    }
    gallery_trash_assert(
        $overwriteRefused,
        'A move never overwrites an existing destination folder.',
    );

    // The copy fallback used across filesystems must reproduce the tree exactly.
    $copyTarget = $fixtureRoot . DIRECTORY_SEPARATOR . 'copied';
    \Gallery\Services\gallery_trash_copy_directory($source, $copyTarget);
    gallery_trash_assert(
        is_file(
            $copyTarget
                . DIRECTORY_SEPARATOR
                . 'sub'
                . DIRECTORY_SEPARATOR
                . 'b.jpg',
        )
            && (int) filesize(
                $copyTarget
                    . DIRECTORY_SEPARATOR
                    . 'sub'
                    . DIRECTORY_SEPARATOR
                    . 'b.jpg',
            ) === 2048,
        'The cross-filesystem copy fallback reproduces nested files with their exact content length.',
    );

    gallery_trash_assert(
        \Gallery\Services\gallery_trash_directory_signature(
            $source,
        ) === \Gallery\Services\gallery_trash_directory_signature($copyTarget),
        'Cross-filesystem verification includes deterministic path, size, and SHA-256 content identity.',
    );
    file_put_contents($copyTarget . DIRECTORY_SEPARATOR . 'a.jpg', str_repeat(
        'z',
        1024,
    ));
    gallery_trash_assert(
        \Gallery\Services\gallery_trash_directory_signature(
            $source,
        ) !== \Gallery\Services\gallery_trash_directory_signature($copyTarget),
        'Same-size content corruption changes the trash copy verification signature.',
    );

    // Same-filesystem rename historically preserves a descendant link without
    // following it; the separate cross-filesystem copy refuses such a link.
    $linkSource = $fixtureRoot . DIRECTORY_SEPARATOR . 'link-source';
    $linkDestination = $fixtureRoot . DIRECTORY_SEPARATOR . 'link-moved';
    $linkTarget = $fixtureRoot . DIRECTORY_SEPARATOR . 'link-target.txt';
    mkdir($linkSource);
    file_put_contents($linkTarget, 'owned fixture target');
    $linkPath = $linkSource . DIRECTORY_SEPARATOR . 'linked.txt';
    if (function_exists('symlink') && @symlink($linkTarget, $linkPath)) {
        \Gallery\Services\gallery_trash_move_directory(
            $linkSource,
            $linkDestination,
            $fixtureRoot,
        );
        $movedLink = $linkDestination . DIRECTORY_SEPARATOR . 'linked.txt';
        gallery_trash_assert(
            is_link($movedLink) && readlink($movedLink) === $linkTarget
                && file_get_contents($linkTarget) === 'owned fixture target',
            'Same-filesystem moves preserve descendant links without following them.',
        );
        $copyLinkRefused = false;
        try {
            \Gallery\Services\gallery_trash_copy_directory(
                $linkDestination,
                $fixtureRoot . DIRECTORY_SEPARATOR . 'link-copy',
            );
        } catch (\RuntimeException) {
            $copyLinkRefused = true;
        }
        gallery_trash_assert(
            $copyLinkRefused && file_get_contents($linkTarget) === 'owned fixture target',
            'Cross-filesystem fallback refuses descendant links without changing their targets.',
        );
        unlink($movedLink);
    }

    gallery_trash_test_rmtree($fixtureRoot);

    // ---------------------------------------------------------------------
    // 6. Source contracts
    // ---------------------------------------------------------------------
    $service = (string) file_get_contents($root
        . '/app/services/gallery_trash.php');
    $trashModel = (string) file_get_contents($root
        . '/app/models/gallery_trash.php');
    $trashFinalize = gallery_writer_functions($trashModel)[
        'gallery_trash_model_finalize_preparing_delete'
    ]['body'] ?? '';
    $bulk = (string) file_get_contents($root
        . '/app/controllers/admin_galleries_bulk.php');
    $inline = (string) file_get_contents($root
        . '/app/controllers/admin_public_inline.php');
    $maintenance = (string) file_get_contents($root
        . '/app/services/site_maintenance.php');
    $policy = (string) file_get_contents($root
        . '/app/services/mutation_schema_policy.php');
    $dispatch = (string) file_get_contents($root
        . '/app/bootstrap/dispatch.php');
    $controller = (string) file_get_contents($root
        . '/app/controllers/admin_trash.php');

    $restoreWrapper = gallery_writer_functions($service)[
        'restore_gallery_trash_entry'
    ]['body'] ?? '';
    $restoreBegin = strpos($restoreWrapper, 'gallery_edit_writer_begin');
    $restoreGuard = strpos($restoreWrapper, 'gallery_linked_reservation_assert_admin_write');
    $restoreOwned = strpos($restoreWrapper, 'restore_gallery_trash_entry_owned');
    $restoreEnd = strpos($restoreWrapper, 'gallery_edit_writer_end');
    gallery_trash_assert(
        $restoreBegin !== false && $restoreGuard !== false
            && $restoreOwned !== false && $restoreEnd !== false
            && $restoreBegin < $restoreGuard && $restoreGuard < $restoreOwned
            && $restoreOwned < $restoreEnd
            && strpos($restoreWrapper, 'finally') !== false,
        'Trash restore checks reservations inside the writer lease before the owned workflow and releases it in finally.',
    );

    $trashFunction = gallery_writer_functions($service)[
        'move_gallery_subtrees_to_trash_owned'
    ]['body'] ?? '';
    $trashWrapper = gallery_writer_functions($service)[
        'move_gallery_subtrees_to_trash'
    ]['body'] ?? '';
    $trashBegin = strpos($trashWrapper, 'gallery_edit_writer_begin');
    $trashGuard = strpos($trashWrapper, 'gallery_linked_reservation_assert_admin_write');
    $trashOwned = strpos($trashWrapper, 'move_gallery_subtrees_to_trash_owned');
    $trashEnd = strpos($trashWrapper, 'gallery_edit_writer_end');
    gallery_trash_assert(
        $trashBegin !== false && $trashGuard !== false
            && $trashOwned !== false && $trashEnd !== false
            && $trashBegin < $trashGuard && $trashGuard < $trashOwned
            && $trashOwned < $trashEnd
            && strpos($trashWrapper, 'finally') !== false,
        'Moving to Trash checks reservations under the writer lease before any owned work.',
    );
    gallery_trash_assert(
        strpos($trashFunction, 'gallery_trash_assert_available') < strpos(
            $trashFunction,
            'gallery_trash_move_directory',
        ),
        'Trash storage schema is asserted before the first irreversible filesystem move.',
    );
    gallery_trash_assert(
        strpos($trashFunction, 'write_gallery_sidecar') < strpos(
            $trashFunction,
            'gallery_trash_move_directory',
        ),
        'Every gallery sidecar is refreshed before the folder leaves the gallery root, so the payload carries current metadata.',
    );
    // Persistence now owns the atomic subtree-row deletion plus PREPARING -> TRASHED transition.
    // The service must still capture the snapshot and isolate the payload before invoking that model operation.
    $finalRowDeletion = (int) strrpos(
        $trashFunction,
        'gallery_trash_model_finalize_preparing_delete',
    );
    gallery_trash_assert(
        strpos($trashFunction, 'gallery_trash_capture_snapshot')
            < $finalRowDeletion,
        'The restore snapshot is captured while the gallery rows still exist.',
    );
    gallery_trash_assert(
        strpos($trashFunction, 'gallery_trash_move_directory')
            < $finalRowDeletion,
        'The folder move happens before row deletion so a failed database step can put the gallery back.',
    );
    gallery_trash_assert(
        strpos($trashFinalize, 'gallery_trash_model_assert_complete_delete_count')
            < strpos($trashFinalize, 'gallery_trash_model_transition_in_transaction('),
        'The Trash state transition cannot commit unless every selected gallery row was deleted.',
    );
    gallery_trash_assert(
        php_source_contains(
            $trashFunction,
            'gallery_trash_move_directory($payloadPath, $absolutePath, gallery_trash_root())',
        ),
        'A failed trash operation restores the moved folder through the guarded move helper instead of hiding a live gallery.',
    );
    gallery_trash_assert(
        php_source_contains(
            $trashFunction,
            'gallery_trash_refresh_after_structure_change()',
        ),
        'Trashing refreshes hierarchy and public paths after the gallery tree changed.',
    );
    gallery_trash_assert(
        php_source_contains($service, 'sync_gallery_parent_ids();')
            && php_source_contains($service, 'refresh_gallery_public_paths();'),
        'The trash service reuses the shared hierarchy and public-path repair helpers.',
    );

    gallery_trash_assert(
        php_source_contains($service, "path_inside(galleries_root(), \$absolutePath)")
            && php_source_contains(
                $service,
                'Refusing to trash a gallery path outside the gallery root.',
            ),
        'Trashing refuses any path that is not inside the configured gallery root.',
    );
    gallery_trash_assert(
        php_source_contains(
            $service,
            'delete_directory_tree($directory, gallery_trash_entry_storage_root($trashToken))',
        ),
        'Purging destroys files only through the allowed-root guard of the current or legacy managed trash store.',
    );

    gallery_trash_assert(
        php_source_contains($policy, 'function gallery_trash_schema_status')
            && php_source_contains($policy, "'mutation.gallery_trash'")
            && php_source_contains($policy, "'gallery_trash_entries'"),
        'The trash bin registers a dedicated three-state mutation schema capability.',
    );

    foreach ([
        'bulk delete action' => $bulk,
        'public inline delete action' => $inline,
    ] as $label => $source) {
        gallery_trash_assert(
            php_source_contains($source, '$trashEnabled = gallery_trash_enabled();')
                && php_source_contains(
                    $source,
                    'if ($trashEnabled && !gallery_trash_available())',
                ),
            "The {$label} freezes the delete policy and stops on an enabled but unverifiable trash bin instead of deleting permanently.",
        );
        gallery_trash_assert(
            php_source_contains($source, 'move_gallery_subtrees_to_trash'),
            "The {$label} routes an administrator delete through the trash bin.",
        );
        gallery_trash_assert(
            strpos($source, 'trash_requires_migration') < strpos(
                $source,
                'delete_gallery_subtrees(',
            ),
            "The {$label} reports missing trash storage before it can reach the permanent deletion path.",
        );
    }

    gallery_trash_assert(
        php_source_contains($maintenance, 'purge_expired_gallery_trash()'),
        'Scheduled maintenance purges expired trash entries during its cleanup phase.',
    );
    gallery_trash_assert(
        php_source_contains($trashModel, "status = 'trashed' AND purge_after <= ?"),
        'Automatic purging delegates to model persistence that selects only trashed entries whose retention window has elapsed.',
    );
    gallery_trash_assert(
        php_source_contains(
            $service,
            'gallery_trash_normalize_purge_batch_size($limit ?? gallery_trash_purge_batch_size())',
        ),
        'Automatic purging stays bounded per maintenance slice.',
    );
    gallery_trash_assert(
        !php_source_contains($service, 'gmdate(')
            && !php_source_contains($service, " . ' UTC'"),
        'Trash retention and reconciliation timestamps use the same local application timezone as now_sql().',
    );
    gallery_trash_assert(
        php_source_contains(
            $trashFunction,
            "'requested_root_count' => count(\$rootIds)",
        ),
        'Bulk trash results preserve the normalized requested-root count for partial-success reporting.',
    );
    gallery_trash_assert(
        php_source_contains($service, "'gallery.trash_auto_purged'"),
        'Each successful retention-based permanent purge leaves an Admin audit event.',
    );

    foreach ([
        'admin_trash',
        'admin_trash_restore',
        'admin_trash_purge',
        'admin_trash_empty',
    ] as $route) {
        gallery_trash_assert(
            php_source_contains(
                $dispatch,
                "'"
                    . $route
                    . "' => '\\\\Gallery\\\\Controllers\\\\cms_"
                    . $route
                    . "'",
            ),
            'Route ' . $route . ' is registered in the central dispatch table.',
        );
    }

    foreach ([
        'cms_admin_trash_restore',
        'cms_admin_trash_purge',
        'cms_admin_trash_empty',
    ] as $handler) {
        $body = gallery_writer_functions($controller)[$handler]['body'] ?? '';
        gallery_trash_assert(
            strpos($body, 'require_admin()') !== false
                && strpos($body, "request_method() !== 'POST'") !== false
                && strpos($body, 'verify_csrf()') !== false
                && strpos($body, 'require_admin()') < strpos(
                    $body,
                    'verify_csrf()',
                ),
            $handler
                . ' authenticates the administrator, stays POST-only, and validates CSRF before mutating.',
        );
    }
    gallery_trash_assert(
        php_source_contains($controller, 'admin_mutation_success_envelope')
            && php_source_contains($controller, 'admin_mutation_error_envelope')
            && php_source_contains($controller, 'admin_mutation_panel_metadata'),
        'Trash mutations answer enhanced requests with the canonical Admin mutation envelope.',
    );

    // ---------------------------------------------------------------------
    // 7. Migration and translation contracts
    // ---------------------------------------------------------------------
    $migration = (string) file_get_contents($root
        . '/database/migrations/202609070001_gallery_trash_bin.php');
    $stateMachineMigration = (string) file_get_contents($root
        . '/database/migrations/202609070002_gallery_trash_state_machine.php');
    gallery_trash_assert(
        php_source_contains(
            $migration,
            'CREATE TABLE IF NOT EXISTS gallery_trash_entries',
        )
            && php_source_contains($migration, 'trash_token CHAR(32) NOT NULL')
            && php_source_contains($migration, 'purge_after DATETIME NOT NULL')
            && php_source_contains($migration, 'gallery_trash_entries_token_unique')
            && php_source_contains(
                $migration,
                'gallery_trash_entries_status_purge_index',
            )
            && str_contains(
                $stateMachineMigration,
                "status VARCHAR(24) NOT NULL DEFAULT 'preparing'",
            )
            && str_contains(
                $stateMachineMigration,
                'snapshot_json LONGTEXT NULL',
            )
            && str_contains(
                $stateMachineMigration,
                'snapshot_version SMALLINT UNSIGNED NOT NULL DEFAULT 1',
            )
            && str_contains(
                $stateMachineMigration,
                'operation_started_at DATETIME NULL',
            )
            && str_contains(
                $stateMachineMigration,
                'last_error_code VARCHAR(64) NULL',
            ),
        'The create and upgrade migrations together provide the crash-safe recoverable-deletion schema.',
    );
    gallery_trash_assert(
        !preg_match('/REFERENCES\s+galleries\s*\(/i', $migration),
        'Trash entries have no foreign key to galleries because they must outlive the rows they describe.',
    );

    $catalogs = [];
    foreach (['en', 'cs', 'de', 'sv'] as $language) {
        $catalogs[$language] = json_decode(
            (string) file_get_contents(
                $root . '/app/lang/' . $language . '.json',
            ),
            true,
        );
        gallery_trash_assert(
            is_array($catalogs[$language]),
            'Catalog ' . $language . ' is valid JSON.',
        );
    }
    foreach ([
        'admin.trash.title',
        'admin.trash.restore',
        'admin.trash.restore_confirm',
        'admin.trash.purge',
        'admin.trash.empty',
        'admin.trash.empty_confirm',
        'admin.trash.retention_label',
        'admin.trash.enabled_label',
        'admin.trash.auto_purge_enabled_label',
        'admin.galleries.trashed_result',
        'admin.galleries.trash_requires_migration',
        'admin.dashboard.mutation_schema_feature_gallery_trash',
    ] as $key) {
        foreach ($catalogs as $language => $catalog) {
            gallery_trash_assert(
                isset($catalog[$key]) && trim((string) $catalog[$key]) !== '',
                'Translation key '
                    . $key
                    . ' exists in the '
                    . $language
                    . ' catalog.',
            );
        }
    }

    echo "gallery_trash_model_test: PASS\n";
}
