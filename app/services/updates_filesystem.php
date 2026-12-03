<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/services/updates_filesystem.php
 * Module Type: Service
 *
 * Purpose:
 *   Handles updater staging filesystem validation, backup/copy cleanup, protected paths, and OPcache invalidation.
 *
 * Responsibilities:
 *   - Keep domain logic reusable outside controllers
 *   - Protect existing behavior with small focused functions
 *   - Return predictable values for callers
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Prefer small, readable changes over broad rewrites.
 *
 * Last Updated:
 *   2026-05-04
 */

declare(strict_types=1);

namespace Gallery\Services;

use DateTimeImmutable;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;
use const Gallery\Core\CMS_GITHUB_REPOSITORY;
use const Gallery\Core\CMS_UPDATE_BRANCHES;
use function Gallery\Core\cms_current_version;
use function Gallery\Core\e;
use function Gallery\Core\release_file_policy_archive_updater_paths;
use function Gallery\Core\release_file_policy_is_updater_path;
use function Gallery\Core\release_file_policy_is_protected_path;
use function Gallery\Core\release_file_policy_prior_updater_paths;
use function Gallery\Core\release_file_policy_resolves_to_expected_path;
use function Gallery\Core\run_migrations;

/**
 * Promise that this owner invalidates rewrite observations before marker mutations.
 * Type: boolean.
 * Units: writer-contract support flag. Scope: this loaded implementation only.
 * Consumers: request-local rewrite observation compatibility detection.
 * Rationale: loading a compliant writer is read-only; invoking a potentially
 *     mutating boundary permanently latches bypass before writes or failures.
 */
const UPDATES_FILESYSTEM_INVALIDATES_REWRITE_OBSERVATIONS = true;

/**
 * Bound the default wall-clock admission budget for one updater cleanup slice.
 * Type: float. Units: seconds. Scope: one request-owned trash-tree slice.
 * Consumers: application_update_delete_tree_slice default argument.
 * Rationale: 180 milliseconds keeps automatic update cleanup responsive while
 *     the existing per-slice entry and hard-time limits remain authoritative.
 */
const APPLICATION_UPDATE_DELETE_TREE_SLICE_DEFAULT_BUDGET_SECONDS = 0.18;

/**
 * Application update service model.
 *
 * This module owns GitHub version checks, cached update status, release ZIP download,
 * beta install/restore helpers, protected-path rules, filesystem copy logic, and
 * OPcache invalidation for application updates.
 *
 * The functions remain deliberately procedural because the rest of PHP Gallery uses
 * function-based services. Keeping the original public function names avoids route,
 * controller, installer, and admin template changes while allowing the legacy
 * app/services.php file to shrink safely.
 */

/**
 * Create an updater working directory when needed.
 *
 * @param string $path Filesystem path.
 * @return void Ensures a writable directory exists; throws when creation or
 *     writability checks fail.
 */
function application_update_ensure_dir(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0775, true)) {
        throw new RuntimeException('Could not create update directory: '
            . $path);
    }
    if (!is_writable($path)) {
        throw new RuntimeException('Update directory is not writable: '
            . $path);
    }
}

/**
 * Return the application project root that contains index.php, app, public, and cache.
 *
 * @return string Validated production installation root; a defined CACHE_LIFECYCLE_TEST_ROOT confines disposable fixtures without requiring a complete installed application tree.
 */
function application_update_project_root(): string
{
    if (defined('CACHE_LIFECYCLE_TEST_ROOT'))
        return (string) constant('CACHE_LIFECYCLE_TEST_ROOT');
    // $root stores an intermediate value used by the surrounding gallery workflow.
    $root = dirname(__DIR__, 2);
    application_update_assert_project_root($root);
    return $root;
}

/**
 * Reject dangerous updater destinations before any files are copied or removed.
 *
 * @param string $root Project root to validate.
 * @return void No value is returned when the root contains the required files and directories.
 * @throws RuntimeException When the path resolves to the app directory or required targets are missing or redirected.
 */
function application_update_assert_project_root(string $root): void
{
    // $normalizedRoot stores an intermediate value used by the surrounding gallery workflow.
    $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
    if ($normalizedRoot === '' || basename($normalizedRoot) === 'app') {
        throw new RuntimeException(
            'Updater refused to run because the destination root resolved to the app directory instead of the project root.',
        );
    }

    // $requiredPaths stores an intermediate value used by the surrounding gallery workflow.
    $requiredPaths = [
        'index.php',
        'app/bootstrap.php',
        'app/services/updates.php',
        'public/assets/styles.css',
    ];
    foreach ($requiredPaths as $requiredPath) {
        // $absolutePath stores an intermediate value used by the surrounding gallery workflow.
        $absolutePath =
            $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $requiredPath);
        application_update_assert_safe_target($root, $requiredPath);
        if (!is_file($absolutePath)) {
            throw new RuntimeException('Updater refused to run because the project root is missing: '
                . $requiredPath);
        }
    }

    foreach (['app', 'public', 'cache'] as $requiredDirectory) {
        // $absoluteDirectory stores an intermediate value used by the surrounding gallery workflow.
        $absoluteDirectory = $root . '/' . $requiredDirectory;
        application_update_assert_safe_target($root, $requiredDirectory);
        if (!is_dir($absoluteDirectory)) {
            throw new RuntimeException(
                'Updater refused to run because the project root is missing directory: '
                    . $requiredDirectory,
            );
        }
    }
}

/**
 * Validate that the extracted archive looks like a PHP Gallery repository snapshot.
 *
 * @param string $sourceRoot Source root value.
 * @param bool $installedOverlay Whether this is an installed FTP overlay whose unowned local files must be preserved.
 * @param bool $publisherMetadataRequired Whether ordinary installation requires the publisher manifest/inventory; explicit Admin recovery skips only those metadata conditions.
 * @return void Refuses incomplete application archives before activation.
 */
function application_update_assert_source_root(
    string $sourceRoot,
    bool $installedOverlay = false,
    bool $publisherMetadataRequired = true,
): void
{
    // $requiredPaths stores files that must exist before the active installation is touched.
    $requiredPaths = [
        'index.php',
        'public/index.php',
        'app/bootstrap.php',
        'app/bootstrap_full.php',
        'app/runtime/autoload.php',
        'app/runtime/bridge.php',
        'app/runtime/modules.php',
        'app/runtime/Kernel.php',
        'app/runtime/ModuleLoader.php',
        'app/runtime/Request.php',
        'app/runtime/Router.php',
        'app/runtime/RouteDefinition.php',
        'app/runtime/RouteRegistry.php',
        'app/bootstrap/configuration.php',
        'app/bootstrap/dispatch.php',
        'app/bootstrap/maintenance.php',
        'app/bootstrap/request.php',
        'app/bootstrap/routing.php',
        'app/bootstrap/session.php',
        'app/controllers.php',
        'app/controllers/admin_galleries_edit.php',
        'app/controllers/admin_galleries_edit_actions.php',
        'app/controllers/admin_galleries_edit_metadata.php',
        'app/controllers/admin_galleries_edit_page.php',
        'app/controllers/admin_galleries_edit_views.php',
        'app/controllers/admin_theme.php',
        'app/controllers/admin_theme_actions.php',
        'app/controllers/admin_theme_appearance.php',
        'app/controllers/admin_theme_custom_css.php',
        'app/controllers/admin_theme_language.php',
        'app/controllers/admin_theme_layout.php',
        'app/controllers/admin_theme_media.php',
        'app/controllers/admin_theme_page.php',
        'app/controllers/public_gallery.php',
        'app/controllers/public_gallery_cards.php',
        'app/controllers/public_gallery_controls.php',
        'app/controllers/public_gallery_home.php',
        'app/controllers/public_gallery_lightbox.php',
        'app/controllers/public_gallery_page.php',
        'app/database.php',
        'app/helpers.php',
        'app/helpers_admin_rendering.php',
        'app/helpers_files.php',
        'app/helpers_page_rendering.php',
        'app/helpers_public_urls.php',
        'app/helpers_request.php',
        'app/helpers_runtime.php',
        'app/integrity.php',
        'app/core-manifest.json',
        'app/migrations.php',
        'app/security.php',
        'app/services.php',
        'app/services/schema_inspection.php',
        'app/services/mutation_schema_policy.php',
        'app/services/updates.php',
        'app/services/updates_filesystem.php',
        'app/services/updates_install.php',
        'app/services/updates_request.php',
        'app/services/updates_job_lookup.php',
        'app/services/updates_jobs.php',
        'app/services/updates_patch_notes.php',
        'app/services/updates_remote.php',
        'app/services/updates_status.php',
        'app/views.php',
        'app/views/layout.php',
        'app/lang/en.php',
        'public/assets/styles.css',
    ];
    foreach ($requiredPaths as $requiredPath) {
        if (!$publisherMetadataRequired && $requiredPath === 'app/core-manifest.json') {
            // Explicit overwrite/FTP recovery does not depend on this publisher
            // sidecar. Every independent runtime/path prerequisite stays below.
            continue;
        }
        // $absolutePath stores the required file inside the extracted release snapshot.
        $absolutePath =
            $sourceRoot
            . '/'
            . str_replace('/', DIRECTORY_SEPARATOR, $requiredPath);
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            throw new RuntimeException(
                'Downloaded update archive is incomplete. Missing or unreadable: '
                    . $requiredPath,
            );
        }
        application_update_assert_safe_target($sourceRoot, $requiredPath);
    }

    // A current release must provide at least one migration-definition implementation.
    if (
        !is_file($sourceRoot . '/app/migration_definitions.php')
        && !is_file($sourceRoot . '/app/migrations.php')
    ) {
        throw new RuntimeException(
            'Downloaded update archive is incomplete. Missing migration support files.',
        );
    }

    // Current source archives activate the exact reviewed updater inventory; older
    // stable archives remain compatible through their bounded core-manifest list.
    if (!$publisherMetadataRequired) {
        return;
    }
    if ($installedOverlay) {
        \Gallery\Core\release_file_policy_paths($sourceRoot, 'updater');
    } else {
        release_file_policy_archive_updater_paths($sourceRoot);
    }
}

/**
 * Locate a flat production archive or the historical GitHub source wrapper.
 *
 * @param string $extractDir Absolute extraction directory owned by this job.
 * @return string Validated-layout candidate, either a flat production tree or a GitHub source wrapper; required-file validation remains with the caller.
 */
function application_update_extracted_root(string $extractDir): string
{
    // Published production.zip stores paths directly at its root. GitHub
    // source ZIPs retain the historical owner-repository-commit wrapper.
    if (is_file($extractDir . '/app/bootstrap.php')) {
        return $extractDir;
    }
    // $entries stores an intermediate value used by the surrounding gallery workflow.
    $entries = array_values(array_filter(
        scandir($extractDir) ?: [],
        static fn(string $entry): bool => $entry !== '.' && $entry !== '..',
    ));
    foreach ($entries as $entry) {
        // $path stores an intermediate value used by the surrounding gallery workflow.
        $path = $extractDir . '/' . $entry;
        if (is_dir($path)) {
            return $path;
        }
    }
    throw new RuntimeException(
        'Extracted update archive did not contain an application directory.',
    );
}

/**
 * Copy update files, backing up overwritten files and preserving local data.
 *
 * @param string $sourceRoot Prepared release root, validated before staging.
 * @param string $destinationRoot Installed project root; protected local paths are preserved.
 * @param string $backupPath Caller-selected rollback ZIP path.
 * @param bool $cleanUnexpectedFiles Whether reviewed obsolete-path cleanup may include unexpected managed files.
 * @return array{files_copied:int,removed_paths:list<string>,removed_count:int} Committed file count and relative paths backed up before removal; throws on incomplete staging/activation.
 */
function application_update_copy_files(
    string $sourceRoot,
    string $destinationRoot,
    string $backupPath,
    bool $cleanUnexpectedFiles = false,
): array {
    // Never reuse marker observations after a writer starts, including partial
    // failure or a live update that leaves an older settings owner in memory.
    $GLOBALS['cms_url_rewrite_writer_active'] = true;
    unset($GLOBALS['cms_url_rewrite_request_observation']);

    application_update_assert_project_root($destinationRoot);
    application_update_assert_source_root($sourceRoot);
    application_update_assert_gallery_edit_enforcement($sourceRoot);
    $previousUpdaterFiles =
        release_file_policy_prior_updater_paths($destinationRoot);

    // $backup stores the rollback archive for overwritten and removed files.
    $backup = new ZipArchive();
    if (
        $backup->open($backupPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)
        !== true
    ) {
        throw new RuntimeException('Could not create update backup archive.');
    }

    // $stagedFiles maps temporary sibling files to their final destinations.
    $stagedFiles = [];
    // $copied stores the number of release files committed to the installation.
    $copied = 0;
    // $removed stores obsolete managed paths removed only after all replacements succeed.
    $removed = [];

    try {
        // Stage only the canonical updater inventory; source ZIP development files stay inactive.
        foreach (release_file_policy_archive_updater_paths(
            $sourceRoot,
        )['files'] as $relativePath) {
            application_update_assert_safe_target($sourceRoot, $relativePath);
            application_update_assert_safe_target(
                $destinationRoot,
                $relativePath,
                true,
            );
            $sourcePath =
                $sourceRoot
                . '/'
                . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            // $destination stores the corresponding active-installation path.
            $destination =
                $destinationRoot
                . '/'
                . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if (is_dir($destination)) {
                throw new RuntimeException('Cannot replace directory with file during update: '
                    . $relativePath);
            }

            $parent = dirname($destination);
            application_update_ensure_dir($parent);
            $temporaryPath =
                $parent
                . '/.php-gallery-update-'
                . bin2hex(random_bytes(8))
                . '.tmp';
            if (!copy($sourcePath, $temporaryPath)) {
                throw new RuntimeException('Could not stage update file: '
                    . $relativePath);
            }
            $expectedSize = filesize($sourcePath);
            $stagedSize = filesize($temporaryPath);
            if (
                $expectedSize === false
                || $stagedSize === false
                || $expectedSize !== $stagedSize
            ) {
                @unlink($temporaryPath);
                throw new RuntimeException('Staged update file failed size verification: '
                    . $relativePath);
            }
            $stagedFiles[] = [
                'temporary' => $temporaryPath,
                'destination' => $destination,
                'relative' => $relativePath,
            ];
        }

        // Commit dependency files before bootstrap and public entry points.
        usort($stagedFiles, static function (array $left, array $right): int {
            $priority = static function (string $path): int {
                return match ($path) {
                    'index.php' => 40,
                    'public/index.php' => 30,
                    'app/bootstrap.php' => 20,
                    'app/helpers.php',
                    'app/controllers/admin_galleries_edit.php',
                    'app/controllers/admin_theme.php',
                    'app/controllers/public_gallery.php',
                    'app/services/updates.php',
                        => 10,
                    default => 0,
                };
            };
            $priorityComparison = $priority(
                (string) $left['relative'],
            ) <=> $priority((string) $right['relative']);
            return $priorityComparison !== 0
                ? $priorityComparison
                : strcmp(
                    (string) $left['relative'],
                    (string) $right['relative'],
                );
        });

        foreach ($stagedFiles as $stagedFile) {
            $destination = (string) $stagedFile['destination'];
            $temporaryPath = (string) $stagedFile['temporary'];
            $relativePath = (string) $stagedFile['relative'];
            if (is_file($destination)) {
                $backup->addFile($destination, $relativePath);
            }
            if (!rename($temporaryPath, $destination)) {
                throw new RuntimeException('Could not atomically replace update file: '
                    . $relativePath);
            }
            application_update_invalidate_opcache_for_path($destination);
            $copied++;
        }
        $stagedFiles = [];

        // Cleanup happens only after the complete replacement snapshot is active.
        application_update_backup_and_remove_misplaced_project_copy(
            $destinationRoot,
            $backup,
        );
        $removed = array_values(array_unique(array_merge(
            application_update_remove_malformed_root_files(
                $destinationRoot,
                $backup,
            ),
            application_update_remove_obsolete_managed_paths(
                $sourceRoot,
                $destinationRoot,
                $backup,
                $cleanUnexpectedFiles,
                $previousUpdaterFiles,
            ),
        )));
    } finally {
        foreach ($stagedFiles as $stagedFile) {
            $temporaryPath = (string) ($stagedFile['temporary'] ?? '');
            if ($temporaryPath !== '' && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
        $backup->close();
    }

    return [
        'files_copied' => $copied,
        'removed_paths' => $removed,
        'removed_count' => count($removed),
    ];
}

/**
 * Back up and remove malformed root files created by broken ZIP extraction or path flattening.
 *
 * Only regular, non-symlink files directly inside the verified project root are eligible. Directories and
 * files below the root are intentionally untouched.
 *
 * @param string $root Verified application project root.
 * @param ZipArchive $backup Open updater rollback archive.
 * @return array<int, string> Removed root filenames.
 */
function application_update_remove_malformed_root_files(
    string $root,
    ZipArchive $backup,
): array {
    // Never reuse marker observations after a writer starts, including partial
    // failure or a live update that leaves an older settings owner in memory.
    $GLOBALS['cms_url_rewrite_writer_active'] = true;
    unset($GLOBALS['cms_url_rewrite_request_observation']);

    application_update_assert_project_root($root);

    // $removed stores literal malformed filenames removed from the project root.
    $removed = [];
    // $entries limits inspection to immediate children of the verified project root.
    $entries = new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS);
    foreach ($entries as $entry) {
        if (!$entry->isFile() || $entry->isLink()) {
            continue;
        }

        // $filename may contain a literal backslash or be a known app module flattened into the project root.
        $filename = $entry->getFilename();
        if (
            !str_contains($filename, '\\')
            && !application_update_root_filename_is_misplaced($filename)
        ) {
            continue;
        }

        // Store the artifact under a safe, non-restoring diagnostic path in the rollback archive.
        $backupName =
            'malformed-root-files/'
            . str_replace('\\', '__BACKSLASH__', $filename);
        // $contents is loaded before deletion because ZipArchive may defer reading addFile sources until close().
        $contents = file_get_contents($entry->getPathname());
        if (
            $contents === false
            || !$backup->addFromString($backupName, $contents)
        ) {
            throw new RuntimeException('Could not back up malformed root file before removal: '
                . $filename);
        }
        if (!unlink($entry->getPathname())) {
            throw new RuntimeException('Could not remove malformed root file: '
                . $filename);
        }
        $removed[] = $filename;
    }

    return $removed;
}

/**
 * Return true only for known application files that belong directly inside app/, never the project root.
 *
 * @param string $filename Immediate project-root filename.
 * @return bool True when the filename is a known flattened app module.
 */
function application_update_root_filename_is_misplaced(string $filename): bool
{
    static $misplacedApplicationFiles = [
        'bootstrap.php' => true,
        'controllers.php' => true,
        'core-manifest.json' => true,
        'database.php' => true,
        'helpers.php' => true,
        'helpers_admin_rendering.php' => true,
        'helpers_files.php' => true,
        'helpers_page_rendering.php' => true,
        'helpers_public_urls.php' => true,
        'helpers_request.php' => true,
        'helpers_runtime.php' => true,
        'integrity.php' => true,
        'migration_definitions.php' => true,
        'migration_repairs.php' => true,
        'migrations.php' => true,
        'security.php' => true,
        'services.php' => true,
        'views.php' => true,
    ];

    return isset($misplacedApplicationFiles[$filename]);
}

/**
 * Run the misplaced root-file cleanup as a standalone administrator maintenance action.
 *
 * @return array{removed_paths: array<int, string>, removed_count: int, backup: string}
 *     Paths captured and removed, their count, and the backup archive path.
 */
function application_update_cleanup_malformed_root_files(): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(
            'The PHP ZipArchive extension is required for misplaced file cleanup.',
        );
    }

    // $root stores the verified application root inspected by this narrowly scoped cleanup.
    $root = application_update_project_root();
    // $backupDir stores standalone cleanup rollback archives.
    $backupDir = $root . '/cache/updates/backups';
    application_update_ensure_dir($backupDir);
    // $backupPath stores any malformed files before they are removed.
    $backupPath =
        $backupDir
        . '/before-malformed-root-cleanup-'
        . date('Ymd-His')
        . '-'
        . bin2hex(random_bytes(3))
        . '.zip';
    // $backup stores the rollback archive passed to the shared guarded cleanup.
    $backup = new ZipArchive();
    if (
        $backup->open($backupPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)
        !== true
    ) {
        throw new RuntimeException(
            'Could not create misplaced file cleanup backup archive.',
        );
    }

    try {
        // $removed stores the literal root filenames deleted by the cleanup.
        $removed = application_update_remove_malformed_root_files(
            $root,
            $backup,
        );
        if ($removed === []) {
            $backup->addFromString(
                'cleanup-result.txt',
                "No malformed root files were found.\n",
            );
        }
    } finally {
        $backup->close();
    }

    return [
        'removed_paths' => $removed,
        'removed_count' => count($removed),
        'backup' => str_replace(
            '\\',
            '/',
            substr($backupPath, strlen($root) + 1),
        ),
    ];
}

/**
 * Return application-owned Apache policy files that the online updater must keep current.
 *
 * These exact files are release artifacts even when they live inside otherwise protected
 * runtime-data directories. Other dotfiles and all neighboring gallery/cache/data content
 * remain outside updater ownership.
 *
 * @return array<int,string> Project-relative server policy files.
 */
function application_update_managed_server_policy_files(): array
{
    return application_update_server_policy_files();
}

/**
 * Return true when a path is within a directory that the updater owns.
 *
 * @param string $relativePath Relative path filesystem path.
 * @param bool $cleanUnexpectedFiles Clean unexpected files value.
 * @return bool True when the condition matches.
 */
function application_update_path_is_managed_by_updater(
    string $relativePath,
    bool $cleanUnexpectedFiles,
): bool {
    // $relativePath stores the normalized project-relative path tested against managed areas.
    $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '') {
        return false;
    }
    if (application_update_path_is_protected($relativePath)) {
        return false;
    }
    if ($cleanUnexpectedFiles) {
        return true;
    }
    return release_file_policy_is_updater_path($relativePath);
}

/**
 * Remove local application files that are not present in the incoming release snapshot.
 *
 * @param string $sourceRoot Source root value.
 * @param string $destinationRoot Destination root value.
 * @param ZipArchive $backup Backup value.
 * @param bool $cleanUnexpectedFiles Clean unexpected files value.
 * @param list<string> $previousUpdaterFiles Files proven to belong to the prior installed release.
 * @return array<int,string> Project-relative paths removed after being backed up.
 */
function application_update_remove_obsolete_managed_paths(
    string $sourceRoot,
    string $destinationRoot,
    ZipArchive $backup,
    bool $cleanUnexpectedFiles,
    array $previousUpdaterFiles = [],
): array {
    // $removed stores normalized relative paths removed from the installation.
    $removed = [];
    if (!$cleanUnexpectedFiles) {
        $incoming = array_fill_keys(
            release_file_policy_archive_updater_paths($sourceRoot)['files'],
            true,
        );
        $root = realpath($destinationRoot);
        if ($root === false) {
            throw new RuntimeException(
                'Updater destination root is unavailable during obsolete-file cleanup.',
            );
        }
        foreach ($previousUpdaterFiles as $relativePath) {
            if (
                !is_string($relativePath)
                || !\Gallery\Core\release_file_policy_is_safe_relative_path(
                    $relativePath,
                )
                || isset($incoming[$relativePath])
                || application_update_path_is_protected($relativePath)
            ) {
                continue;
            }
            $absolute =
                $root
                . '/'
                . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            if (!is_file($absolute) && !is_link($absolute)) {
                continue;
            }
            application_update_assert_safe_target($root, $relativePath);
            if (
                is_link($absolute)
                || !release_file_policy_resolves_to_expected_path(
                    $root,
                    $relativePath,
                    $absolute,
                )
            ) {
                throw new RuntimeException(
                    'Updater refuses to remove an obsolete path through a link or redirected directory.',
                );
            }
            application_update_add_path_to_backup(
                $backup,
                $absolute,
                'removed-before-update/' . $relativePath,
            );
            application_update_remove_path($absolute);
            $removed[] = $relativePath;
        }
        sort($removed, SORT_STRING);
        return $removed;
    }

    // $iterator stores destination entries checked from deepest to shallowest so directories can be removed safely.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $destinationRoot,
            FilesystemIterator::SKIP_DOTS,
        ),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        // $relativePath stores the candidate path relative to the project root.
        $relativePath = str_replace(
            '\\',
            '/',
            substr($item->getPathname(), strlen($destinationRoot) + 1),
        );
        if (
            $relativePath === ''
            || $item->isLink()
            || application_update_path_is_protected($relativePath)
        ) {
            continue;
        }
        if (!application_update_path_is_managed_by_updater(
            $relativePath,
            $cleanUnexpectedFiles,
        )) {
            continue;
        }
        // $sourcePath stores the corresponding path in the downloaded release snapshot.
        $sourcePath =
            $sourceRoot
            . '/'
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (file_exists($sourcePath)) {
            continue;
        }
        application_update_add_path_to_backup(
            $backup,
            $item->getPathname(),
            'removed-before-update/' . $relativePath,
        );
        application_update_remove_path($item->getPathname());
        $removed[] = $relativePath;
    }
    sort($removed);
    return $removed;
}

/**
 * Remove stale ZIP files and temporary update extraction folders from cache.
 *
 * @param string $root Root value.
 * @param string $activeBackupPath Active backup path filesystem path.
 * @return array{zip_files_removed:int,temporary_paths_removed:list<string>} Removed ZIP count and project-relative temporary paths.
 */
function application_update_clean_cache_artifacts(
    string $root,
    string $activeBackupPath = '',
): array {
    // $cacheRoot stores the cache directory whose generated archives can be safely cleaned.
    $cacheRoot = $root . '/cache';
    if (!is_dir($cacheRoot)) {
        return ['zip_files_removed' => 0, 'temporary_paths_removed' => []];
    }
    // $activeBackupRealPath stores the current rollback backup, which must survive the reinstall.
    $activeBackupRealPath = $activeBackupPath !== ''
        ? realpath($activeBackupPath)
        : false;
    // $zipFilesRemoved stores how many generated ZIP files were deleted.
    $zipFilesRemoved = 0;
    // $temporaryPathsRemoved stores cache/update working directories removed after extraction.
    $temporaryPathsRemoved = [];
    // $iterator stores all cache entries, deepest first for safe directory cleanup.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $cacheRoot,
            FilesystemIterator::SKIP_DOTS,
        ),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        // $path stores the absolute cache item path.
        $path = $item->getPathname();
        // $pathRealPath stores a canonical path used to avoid deleting the active backup.
        $pathRealPath = realpath($path);
        if (
            $activeBackupRealPath !== false
            && $pathRealPath !== false
            && $activeBackupRealPath === $pathRealPath
        ) {
            continue;
        }
        if ($item->isFile() && preg_match('/\.zip$/i', $item->getFilename())) {
            if (!unlink($path)) {
                throw new RuntimeException('Could not remove cached ZIP file: '
                    . $path);
            }
            $zipFilesRemoved++;
            continue;
        }
        if (
            $item->isDir()
            && preg_match(
                '/^(extract|beta-extract|stable-restore)-[0-9]{8}-[0-9]{6}$/',
                $item->getFilename(),
            )
        ) {
            application_update_remove_path($path);
            $temporaryPathsRemoved[] = str_replace(
                '\\',
                '/',
                substr($path, strlen($root) + 1),
            );
        }
    }
    sort($temporaryPathsRemoved);
    return [
        'zip_files_removed' => $zipFilesRemoved,
        'temporary_paths_removed' => $temporaryPathsRemoved,
    ];
}

/**
 * Return persistent cache paths whose contents are derived from application code or remote metadata.
 *
 * User assets, generated image derivatives, diagnostics, installation locks, OIDC keys,
 * and updater rollback data are deliberately excluded. These paths can be atomically
 * moved out of their canonical locations after a successful update so the next request
 * starts from a clean logical cache state without recursively deleting files inline.
 *
 * @param string $root Project root.
 * @return array<string,string> Relative cache path => absolute path.
 */
function application_update_version_sensitive_cache_paths(string $root): array
{
    $cacheRoot = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'cache';
    return [
        'github-api' => $cacheRoot . DIRECTORY_SEPARATOR . 'github-api',
        'patch-notes' => $cacheRoot . DIRECTORY_SEPARATOR . 'patch-notes',
        'thumbnail-warmup' =>
            $cacheRoot . DIRECTORY_SEPARATOR . 'thumbnail-warmup',
        'integrity-status.json' =>
            $cacheRoot . DIRECTORY_SEPARATOR . 'integrity-status.json',
        'admin-database-maintenance-report.json' =>
            $cacheRoot
                . DIRECTORY_SEPARATOR
                . 'admin-database-maintenance-report.json',
    ];
}

/**
 * Return the updater-owned trash root used for bounded post-update deletion.
 *
 * @param string $root Installation root.
 * @return string Absolute updater prune-trash root under cache/updates.
 */
function application_update_prune_trash_root(string $root): string
{
    return (
        rtrim($root, '/\\')
            . DIRECTORY_SEPARATOR
            . 'cache'
            . DIRECTORY_SEPARATOR
            . 'updates'
            . DIRECTORY_SEPARATOR
            . 'prune-trash'
    );
}

/**
 * Atomically advance the application cache generation marker after an update.
 *
 * The marker is diagnostic and future-cache friendly. Actual invalidation is performed
 * by moving known version-sensitive persistent caches away from their canonical paths.
 *
 * @param string $root Installation root containing cache/.
 * @param string $jobId Durable updater job identifier.
 * @param string $version Installed release version.
 * @return array{generation:int,updated_at:int,job_id:string,version:string} Persisted cache-generation marker data.
 */
function application_update_bump_cache_generation(
    string $root,
    string $jobId,
    string $version,
): array {
    $cacheRoot = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . 'cache';
    application_update_ensure_dir($cacheRoot);
    $path =
        $cacheRoot . DIRECTORY_SEPARATOR . 'application-cache-generation.json';
    $current = [];
    if (is_file($path)) {
        $decoded = json_decode((string) @file_get_contents($path), true);
        if (is_array($decoded)) {
            $current = $decoded;
        }
    }
    $payload = [
        'generation' => max(0, (int) ($current['generation'] ?? 0)) + 1,
        'updated_at' => time(),
        'job_id' => $jobId,
        'version' => $version,
    ];
    $encoded = json_encode(
        $payload,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
    );
    if (!is_string($encoded)) {
        throw new RuntimeException(
            'Could not encode application cache generation state.',
        );
    }
    $temporary = $path . '.tmp-' . bin2hex(random_bytes(6));
    if (file_put_contents($temporary, $encoded, LOCK_EX) === false) {
        @unlink($temporary);
        throw new RuntimeException(
            'Could not persist application cache generation state.',
        );
    }
    if (!@rename($temporary, $path)) {
        // Windows may refuse rename-over-existing even within one filesystem.
        // Cache generation is advisory, so a narrow replace fallback is sufficient.
        @unlink($path);
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException(
                'Could not persist application cache generation state.',
            );
        }
    }
    return $payload;
}

/**
 * Atomically invalidate version-sensitive persistent caches after files and migrations are complete.
 *
 * Renaming a cache directory is intentionally preferred over recursive deletion here: canonical
 * cache paths disappear immediately, while physical deletion is deferred to the bounded cleanup
 * stage. Replays are idempotent because an already-staged path is never moved twice.
 *
 * @param string $root Installation root containing persistent caches.
 * @param string $jobId Durable update job identifier used in prune paths.
 * @param string $version Installed release version for cache generation metadata.
 * @return array{strategy:string,moved:list<string>,already_invalidated:list<string>,errors:array<string,string>,generation:?array{generation:int,updated_at:int,job_id:string,version:string},elapsed_ms:float} Cache invalidation outcome recorded in the update result.
 */
function application_update_invalidate_persistent_caches(
    string $root,
    string $jobId,
    string $version,
): array {
    $startedAt = microtime(true);
    $trashRoot =
        application_update_prune_trash_root($root)
        . DIRECTORY_SEPARATOR
        . 'cache-invalidated'
        . DIRECTORY_SEPARATOR
        . $jobId;
    $moved = [];
    $alreadyInvalidated = [];
    $errors = [];

    foreach (application_update_version_sensitive_cache_paths(
        $root,
    ) as $relative => $source) {
        $target =
            $trashRoot
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (file_exists($target) || is_link($target)) {
            $alreadyInvalidated[] = $relative;
            continue;
        }
        if (!file_exists($source) && !is_link($source)) {
            continue;
        }
        try {
            application_update_ensure_dir(dirname($target));
            if (!@rename($source, $target)) {
                throw new RuntimeException(
                    'Could not atomically stage cache path for deletion.',
                );
            }
            $moved[] = $relative;
        } catch (Throwable $exception) {
            $errors[$relative] = 'cache_invalidation_failed';
        }
    }

    $generation = null;
    try {
        $generation = application_update_bump_cache_generation(
            $root,
            $jobId,
            $version,
        );
    } catch (Throwable $exception) {
        $errors['application-cache-generation.json'] = 'cache_generation_persist_failed';
    }

    clearstatcache(true);
    return [
        'strategy' => 'atomic canonical-path invalidation followed by bounded physical deletion',
        'moved' => $moved,
        'already_invalidated' => $alreadyInvalidated,
        'errors' => $errors,
        'generation' => $generation,
        'elapsed_ms' => (microtime(true) - $startedAt) * 1000,
    ];
}

/**
 * Move one updater-owned path into prune-trash without traversing its contents.
 *
 * @param string $source Existing path to stage, or an already-staged/missing path.
 * @param string $target Destination path under updater-owned prune-trash.
 * @return bool True when the source was moved or had already been staged.
 */
function application_update_stage_path_for_prune(
    string $source,
    string $target,
): bool {
    // Never reuse marker observations after a writer starts, including partial
    // failure or a live update that leaves an older settings owner in memory.
    $GLOBALS['cms_url_rewrite_writer_active'] = true;
    unset($GLOBALS['cms_url_rewrite_request_observation']);

    if (file_exists($target) || is_link($target)) {
        // A source that still exists has not been staged yet. Do not report success
        // merely because an older same-name trash entry is awaiting deletion.
        return !file_exists($source) && !is_link($source);
    }
    if (!file_exists($source) && !is_link($source)) {
        return true;
    }
    application_update_ensure_dir(dirname($target));
    return @rename($source, $target);
}

/**
 * Preserve legacy updater artifacts whose current/previous recovery identity cannot be proven.
 * @param string $root Installation root retained for the historical owner interface.
 * @param int $maxMoves Historical move budget retained for compatibility; unknown legacy artifacts are never admitted.
 * @return array{moved:int,remaining:bool} No automatic moves; the lifecycle inventory reports this protected storage for explicit owner migration.
 */
function application_update_stage_legacy_cache_artifacts(
    string $root,
    int $maxMoves = 12,
): array {
    // Legacy timestamps cannot identify the selected rollback version. Preserve
    // pre-job-format backups and extraction directories until an owner migration
    // supplies version identity; age alone must never remove recovery storage.
    return ['moved' => 0, 'remaining' => false];
}

/**
 * Delete a bounded slice of one updater-owned trash tree.
 *
 * The caller controls both entry count and wall-clock duration. This prevents a large historical
 * cache from turning one automatic-update request into a long-running shared-hosting worker.
 *
 * @param string $path Owner-approved tree to reclaim; callers must validate its ancestors.
 * @param int $maxEntries Maximum filesystem observations and mutation attempts per slice.
 * @param float $maxSeconds Wall-clock admission budget in seconds; defaults to
 *     the 180ms slice policy and is clamped to the existing 10..500ms range.
 *     Blocking filesystem calls may overrun the admission deadline.
 * @param list<string> $cursor Relative directory stack from the preceding slice, never trusted as an absolute path.
 * @return array{removed:int,done:bool,elapsed_ms:float,bytes_removed:int,visited:int,blocked:bool,cursor:list<string>,failure_code:string,failure_operation:string,object_token:string} Actual reclamation, safe failure classification and a bounded continuation stack.
 */
function application_update_delete_tree_slice(
    string $path,
    int $maxEntries = 180,
    float $maxSeconds = APPLICATION_UPDATE_DELETE_TREE_SLICE_DEFAULT_BUDGET_SECONDS,
    array $cursor = [],
): array {
    // Never reuse marker observations after a writer starts, including partial
    // failure or a live update that leaves an older settings owner in memory.
    $GLOBALS['cms_url_rewrite_writer_active'] = true;
    unset($GLOBALS['cms_url_rewrite_request_observation']);

    $startedAt = microtime(true);
    $deadline = $startedAt + max(0.01, min(0.50, $maxSeconds));
    $removed = 0;
    $bytes = 0;
    $visited = 0;
    $blocked = false;
    $failureCode = '';
    $failureOperation = '';
    $failureObject = '';
    $path = rtrim($path, '/\\');
    $stack = [''];
    // A checkpoint is only a hint. Validate every component again, including links,
    // before resuming; a moved/replaced directory must never redirect deletion.
    $previous = '';
    foreach (array_slice($cursor, 1, 64) as $relative) {
        if (
            !is_string($relative)
            || str_contains($relative, '\\')
            || str_contains($relative, ':')
            || str_contains($relative, "\0")
            || dirname($relative) !== ($previous === '' ? '.' : $previous)
            || in_array(basename($relative), ['', '.', '..'], true)
        ) {
            $blocked = true;
            $failureCode = 'invalid_cursor';
            $failureOperation = 'validate_cursor';
            break;
        }
        $candidate =
            $path
            . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_link($candidate) || !is_dir($candidate)) {
            break;
        }
        if (
            realpath($candidate)
            !== realpath($path)
                . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $relative)
        ) {
            $blocked = true;
            $failureCode = 'unsafe_redirect';
            $failureOperation = 'validate_cursor';
            break;
        }
        $stack[] = $relative;
        $previous = $relative;
    }

    $handle = null;
    $opened = null;
    try {
        while (
            !$blocked
            && $stack !== []
            && $visited < max(1, $maxEntries)
            && microtime(true) < $deadline
        ) {
            $relative = $stack[count($stack) - 1];
            $directory =
                $path
                . (
                    $relative === ''
                        ? ''
                        : DIRECTORY_SEPARATOR
                        . str_replace('/', DIRECTORY_SEPARATOR, $relative)
                );
            if (is_link($directory) || is_file($directory)) {
                $visited++;
                $size = is_link($directory)
                    ? 0
                    : max(0, (int) @filesize($directory));
                error_clear_last();
                if (@unlink($directory)) {
                    $removed++;
                    $bytes += $size;
                    array_pop($stack);
                    continue;
                }
                $blocked = true;
                $failureCode = application_update_prune_failure_code();
                $failureOperation = 'unlink';
                $failureObject = $relative;
                break;
            }
            if (!file_exists($directory)) {
                $visited++;
                array_pop($stack);
                continue;
            }
            if ($opened !== $directory) {
                if (is_resource($handle)) {
                    closedir($handle);
                }
                error_clear_last();
                $handle = @opendir($directory);
                $opened = $directory;
                if ($handle === false) {
                    $blocked = true;
                    $failureCode = application_update_prune_failure_code();
                    $failureOperation = 'opendir';
                    $failureObject = $relative;
                    break;
                }
            }
            $name = readdir($handle);
            $visited++;
            if ($name === false) {
                closedir($handle);
                $handle = null;
                $opened = null;
                error_clear_last();
                if (@rmdir($directory)) {
                    array_pop($stack);
                } else {
                    $blocked = true;
                    $failureCode = application_update_prune_failure_code();
                    $failureOperation = 'rmdir';
                    $failureObject = $relative;
                }
                continue;
            }
            if ($name === '.' || $name === '..') {
                continue;
            }
            $itemPath = $directory . DIRECTORY_SEPARATOR . $name;
            if (is_dir($itemPath) && !is_link($itemPath)) {
                // Bound persisted traversal depth without allocating a recursive iterator.
                // Type: int. Units: directory levels. Scope: one prune slice/checkpoint.
                // Consumers: resumable updater trash deletion.
                // Rationale: 64 nested levels cover updater trees; deeper or redirected
                // trees require operator review rather than unbounded traversal state.
                if (count($stack) >= 65) {
                    $blocked = true;
                    $failureCode = 'depth_limit';
                    $failureOperation = 'descend';
                    $failureObject = $relative === ''
                        ? $name
                        : $relative . '/' . $name;
                    break;
                }
                if (
                    realpath($itemPath)
                    !== realpath($path)
                        . DIRECTORY_SEPARATOR
                        . str_replace(
                            '/',
                            DIRECTORY_SEPARATOR,
                            $relative === '' ? $name : $relative . '/' . $name,
                        )
                ) {
                    $blocked = true;
                    $failureCode = 'unsafe_redirect';
                    $failureOperation = 'descend';
                    $failureObject = $relative === ''
                        ? $name
                        : $relative . '/' . $name;
                    break;
                }
                $stack[] = $relative === '' ? $name : $relative . '/' . $name;
                continue;
            }
            $size = is_link($itemPath) ? 0 : max(0, (int) @filesize($itemPath));
            error_clear_last();
            if (@unlink($itemPath)) {
                $removed++;
                $bytes += $size;
            } else {
                $blocked = true;
                $failureCode = application_update_prune_failure_code();
                $failureOperation = 'unlink';
                $failureObject = $relative === ''
                    ? $name
                    : $relative . '/' . $name;
            }
        }
    } finally {
        if (is_resource($handle)) {
            closedir($handle);
        }
    }
    clearstatcache(true, $path);
    return [
        'removed' => $removed,
        'done' => !file_exists($path) && !is_link($path),
        'elapsed_ms' => (microtime(true) - $startedAt) * 1000,
        'bytes_removed' => $bytes,
        'visited' => $visited,
        'blocked' => $blocked,
        'cursor' => $stack,
        'failure_code' => $failureCode,
        'failure_operation' => $failureOperation,
        'object_token' => $blocked
            ? substr(hash('sha256', $failureObject), 0, 16)
            : '',
    ];
}

/**
 * Classify the last failed filesystem operation without retaining its raw warning.
 * @return string Stable permission_denied, read_only, directory_not_empty, file_in_use or io_failed reason.
 */
function application_update_prune_failure_code(): string
{
    $message = strtolower((string) (error_get_last()['message'] ?? ''));
    foreach ([
        'permission denied' => 'permission_denied',
        'read-only' => 'read_only',
        'not empty' => 'directory_not_empty',
        'being used' => 'file_in_use',
    ] as $needle => $code) {
        if (str_contains($message, $needle)) {
            return $code;
        }
    }
    return 'io_failed';
}

/**
 * Back up and remove a full project copy that was accidentally written inside app.
 *
 * @param string $root Root value.
 * @param ZipArchive $backup Backup value.
 * @return void Archives and removes known misplaced project-copy paths under app/.
 */
function application_update_backup_and_remove_misplaced_project_copy(
    string $root,
    ZipArchive $backup,
): void {
    // $appDirectory stores an intermediate value used by the surrounding gallery workflow.
    $appDirectory = $root . '/app';
    if (!is_dir($appDirectory)) {
        return;
    }

    // $misplacedPaths stores an intermediate value used by the surrounding gallery workflow.
    $misplacedPaths = application_update_misplaced_project_paths($root);
    foreach ($misplacedPaths as $relativePath) {
        // $absolutePath stores an intermediate value used by the surrounding gallery workflow.
        $absolutePath =
            $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!file_exists($absolutePath)) {
            continue;
        }
        application_update_add_path_to_backup(
            $backup,
            $absolutePath,
            'misplaced-before-update/' . $relativePath,
        );
        application_update_remove_path($absolutePath);
    }
}

/**
 * Return known wrong locations created when the updater used app as the project root.
 *
 * @param string $root Project root from the backup/removal workflow; this fixed
 *     candidate list does not inspect the root or filesystem.
 * @return list<string> Known misplaced project-copy paths under app/ that the
 *     updater can archive before removing.
 */
function application_update_misplaced_project_paths(string $root): array
{
    // Only remove paths that unambiguously represent a complete project copied inside app.
    // Never infer misplaced files from a whitelist of valid app entries, because that list
    // becomes stale whenever a legitimate top-level module or directory is added.
    return [
        'app/app',
        'app/public',
        'app/database',
        'app/galleries',
        'app/cache',
        'app/custom_css',
        'app/scripts',
        'app/_for_codex',
        'app/.git',
        'app/.github',
        'app/.htaccess',
        'app/index.php',
        'app/install.php',
        'app/reset.php',
        'app/setup-gallery.php',
        'app/deploy.bat',
        'app/config.php',
        'app/config.example.php',
        'app/README.md',
        'app/PATCH_NOTES.md',
        'app/ARCHITECTURE.md',
    ];
}

/**
 * Add one file or directory tree to the updater backup archive.
 *
 * @param ZipArchive $backup Backup value.
 * @param string $path Filesystem path.
 * @param string $archivePath Archive path filesystem path.
 * @return void Adds the file tree to the archive when the source exists; omits symbolic links and directories as archive entries.
 */
function application_update_add_path_to_backup(
    ZipArchive $backup,
    string $path,
    string $archivePath,
): void {
    // $archivePath stores an intermediate value used by the surrounding gallery workflow.
    $archivePath = ltrim(str_replace('\\', '/', $archivePath), '/');
    if (is_file($path)) {
        $backup->addFile($path, $archivePath);
        return;
    }
    if (!is_dir($path)) {
        return;
    }

    // $iterator stores an intermediate value used by the surrounding gallery workflow.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        if ($item->isLink() || $item->isDir()) {
            continue;
        }
        // $relativePath stores an intermediate value used by the surrounding gallery workflow.
        $relativePath = str_replace(
            '\\',
            '/',
            substr($item->getPathname(), strlen($path) + 1),
        );
        $backup->addFile(
            $item->getPathname(),
            rtrim($archivePath, '/') . '/' . $relativePath,
        );
    }
}

/**
 * Remove a file or directory tree after it has been captured in the updater backup.
 *
 * @param string $path Filesystem path.
 * @return void Removes the path recursively, or throws RuntimeException when removal fails.
 */
function application_update_remove_path(string $path): void
{
    // Never reuse marker observations after a writer starts, including partial
    // failure or a live update that leaves an older settings owner in memory.
    $GLOBALS['cms_url_rewrite_writer_active'] = true;
    unset($GLOBALS['cms_url_rewrite_request_observation']);

    if (is_file($path) || is_link($path)) {
        if (!unlink($path)) {
            throw new RuntimeException('Could not remove misplaced updater artifact: '
                . $path);
        }
        return;
    }
    if (!is_dir($path)) {
        return;
    }

    // $iterator stores an intermediate value used by the surrounding gallery workflow.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            if (!rmdir($item->getPathname())) {
                throw new RuntimeException(
                    'Could not remove misplaced updater directory: '
                        . $item->getPathname(),
                );
            }
            continue;
        }
        if (!unlink($item->getPathname())) {
            throw new RuntimeException(
                'Could not remove misplaced updater file: '
                    . $item->getPathname(),
            );
        }
    }
    if (!rmdir($path)) {
        throw new RuntimeException('Could not remove misplaced updater directory: '
            . $path);
    }
}

/**
 * Remove stale temporary extraction directories from cache/updates.
 *
 * @param string $updateDir Update dir value.
 * @param string $activeExtractDir Active extract dir value.
 * @return void Removes stale extraction folders while preserving the active extraction directory and backups.
 */
function application_update_cleanup_transient_extracts(
    string $updateDir,
    string $activeExtractDir = '',
): void {
    if (!is_dir($updateDir)) {
        return;
    }

    // $entries stores an intermediate value used by the surrounding gallery workflow.
    $entries = scandir($updateDir) ?: [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry === 'backups') {
            continue;
        }
        if (!preg_match(
            '/^(extract|beta-extract|stable-restore)-[0-9]{8}-[0-9]{6}$/',
            $entry,
        )) {
            continue;
        }
        // $path stores an intermediate value used by the surrounding gallery workflow.
        $path = $updateDir . '/' . $entry;
        // $activeExtractRealPath stores an intermediate value used by the surrounding gallery workflow.
        $activeExtractRealPath = $activeExtractDir !== ''
            ? realpath($activeExtractDir)
            : false;
        // $pathRealPath stores an intermediate value used by the surrounding gallery workflow.
        $pathRealPath = realpath($path);
        if (
            $activeExtractRealPath !== false
            && $pathRealPath !== false
            && $activeExtractRealPath === $pathRealPath
        ) {
            continue;
        }
        if (is_dir($path)) {
            application_update_remove_path($path);
        }
    }
}

/**
 * Invalidate cached PHP bytecode for a freshly copied file when opcache is enabled.
 *
 * @param string $path Filesystem path.
 * @return void Invalidates the OPcache entry for an existing PHP file when the
 *     OPcache API is available; otherwise does nothing.
 */
function application_update_invalidate_opcache_for_path(string $path): void
{
    if (!function_exists('opcache_invalidate')) {
        return;
    }
    if (is_file($path) && preg_match('/\.php$/i', $path)) {
        @opcache_invalidate($path, true);
    }
}

/**
 * Invalidate cached PHP bytecode for restored application files under a source tree.
 *
 * @param string $destinationRoot Destination root value.
 * @param string $sourceRoot Source root value.
 * @return void Invalidates OPcache for PHP files restored from the source tree when OPcache is available.
 */
function application_update_invalidate_opcache(
    string $destinationRoot,
    string $sourceRoot,
): void {
    if (!function_exists('opcache_invalidate')) {
        return;
    }
    // $iterator stores an intermediate value used by the surrounding gallery workflow.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $sourceRoot,
            FilesystemIterator::SKIP_DOTS,
        ),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        if ($item->isDir() || $item->isLink()) {
            continue;
        }
        // $relativePath stores an intermediate value used by the surrounding gallery workflow.
        $relativePath = str_replace(
            '\\',
            '/',
            substr($item->getPathname(), strlen($sourceRoot) + 1),
        );
        // $destination stores an intermediate value used by the surrounding gallery workflow.
        $destination =
            $destinationRoot
            . '/'
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        application_update_invalidate_opcache_for_path($destination);
    }
}

/**
 * Read the CMS version from a local bootstrap file.
 *
 * @param string $bootstrapPath Bootstrap path filesystem path.
 * @return ?string Text result for the caller.
 */
function application_update_version_from_local_bootstrap(string $bootstrapPath): ?string
{
    if (!is_file($bootstrapPath)) {
        return null;
    }
    // $bootstrap stores an intermediate value used by the surrounding gallery workflow.
    $bootstrap = (string) file_get_contents($bootstrapPath);
    return application_update_version_from_bootstrap($bootstrap);
}

/**
 * Keep local-only files and directories out of automated updates.
 *
 * @param string $relativePath Relative path filesystem path.
 * @return bool True when the condition matches.
 */
function application_update_path_is_protected(string $relativePath): bool
{
    return release_file_policy_is_protected_path($relativePath);
}

/**
 * Return whether the admin log table exists.
 */
/**
 * Ensure the admin log table has the workflow columns used by the log UI.
 */
/**
 * Store one admin-visible log entry for operational failures or notices.
 */
/**
 * Allowed workflow states for admin log entries.
 */
/**
 * Human label for one admin log status.
 */
/**
 * Return recent admin log entries for the dashboard.
 */
/**
 * Return admin log entries with optional status filtering.
 */
/**
 * Update the workflow status for one admin log entry.
 */
