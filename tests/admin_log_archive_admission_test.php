<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/admin_log_archive_admission_test.php
 * Module Type: Test Script
 * Purpose: Verify safe recovery and cleanup of the legacy single-file archive workspace.
 * Responsibilities:
 *   - Reclaim only recognized, single-link workspace payload and libzip scratch files
 *   - Recover a torn owner marker only when it is the sole workspace entry
 *   - Preserve unknown, symlinked, and hard-linked files on refusal
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Services {
    /** Return the disposable archive root selected by this fixture.
     * @return string Absolute temporary root path.
     */
    function admin_log_archive_root_dir(): string
    {
        return (string) $GLOBALS['archive_admission_test_root'];
    }

    /** Ensure only the fixture-owned temporary archive root exists.
     * @return string Absolute temporary archive root path.
     */
    function admin_log_archive_ensure_root_dir(): string
    {
        $root = admin_log_archive_root_dir();
        if (!is_dir($root)) {
            mkdir($root, 0700, true);
        }
        return $root;
    }
}

namespace {

require_once __DIR__ . '/../app/services/admin_log_archive_admission.php';

use function Gallery\Services\admin_log_archive_prepare_single_file_workspace;

$testRoot = sys_get_temp_dir() . '/php-gallery-archive-admission-' . bin2hex(random_bytes(6));
$GLOBALS['archive_admission_test_root'] = $testRoot;
mkdir($testRoot, 0700, true);
$workspace = $testRoot . '/.single-file-work';
$outside = $testRoot . '/outside.txt';
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$refuses = static function () use ($assert): void {
    try {
        admin_log_archive_prepare_single_file_workspace();
    } catch (RuntimeException) {
        $assert(true, 'Expected workspace refusal.');
        return;
    }
    $assert(false, 'Unsafe workspace contents were accepted.');
};
$resetWorkspace = static function () use ($workspace): void {
    if (is_dir($workspace) && !is_link($workspace)) {
        foreach (new FilesystemIterator($workspace) as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($workspace);
    }
};

try {
    $returned = admin_log_archive_prepare_single_file_workspace();
    $assert($returned === $workspace, 'Workspace helper returned a different path.');
    $identity = 'php-gallery-single-file-archive-v1';
    $assert(file_get_contents($workspace . '/.owner') === $identity, 'Initial ownership marker was not written.');

    foreach ([
        'records.json', 'report.html', 'archive.zip',
        'archive.zip.s6vc0a.part', 'archive.zip.Gj4I6B',
    ] as $name) {
        file_put_contents($workspace . '/' . $name, 'fixture');
    }
    admin_log_archive_prepare_single_file_workspace();
    $assert(count(scandir($workspace) ?: []) === 3, 'Recognized payloads or libzip scratch were not reclaimed.');
    $assert(file_get_contents($workspace . '/.owner') === $identity, 'Cleanup removed the ownership marker.');

    file_put_contents($workspace . '/records.json', 'keep on refusal');
    file_put_contents($workspace . '/unknown.bin', 'unknown');
    $refuses();
    $assert(file_exists($workspace . '/records.json') && file_exists($workspace . '/unknown.bin'), 'Unknown entry caused recognized payload deletion.');
    unlink($workspace . '/unknown.bin');
    unlink($workspace . '/records.json');

    file_put_contents($outside, 'outside owner data');
    symlink($outside, $workspace . '/records.json');
    $refuses();
    $assert(file_get_contents($outside) === 'outside owner data' && is_link($workspace . '/records.json'), 'Symlink candidate was altered.');
    unlink($workspace . '/records.json');

    file_put_contents($workspace . '/records.json', 'hardlink data');
    unlink($outside);
    link($workspace . '/records.json', $outside);
    $refuses();
    $assert(file_exists($workspace . '/records.json') && file_get_contents($outside) === 'hardlink data', 'Hardlinked payload was removed.');
    unlink($workspace . '/records.json');
    unlink($outside);

    $resetWorkspace();
    mkdir($workspace, 0700);
    file_put_contents($workspace . '/.owner', 'php-gallery-single-file');
    admin_log_archive_prepare_single_file_workspace();
    $assert(file_get_contents($workspace . '/.owner') === $identity, 'Sole truncated ownership marker was not recovered.');

    file_put_contents($workspace . '/.owner', 'torn marker');
    file_put_contents($workspace . '/records.json', 'ambiguous payload');
    $refuses();
    $assert(file_get_contents($workspace . '/.owner') === 'torn marker' && file_exists($workspace . '/records.json'), 'Ambiguous marker recovery changed payload data.');
    unlink($workspace . '/records.json');
    file_put_contents($workspace . '/.owner', $identity);

    $resetWorkspace();
    mkdir($workspace, 0700);
    file_put_contents($workspace . '/.owner', $identity);
    link($workspace . '/.owner', $outside);
    $refuses();
    $assert(file_get_contents($outside) === $identity, 'Hardlinked owner marker was modified.');
    unlink($outside);

    $resetWorkspace();
    mkdir($workspace, 0700);
    file_put_contents($workspace . '/records.json', 'no owner proof');
    $refuses();
    $assert(file_exists($workspace . '/records.json') && !file_exists($workspace . '/.owner'), 'Missing marker with payload was adopted.');
} finally {
    $resetWorkspace();
    if (file_exists($outside) || is_link($outside)) {
        unlink($outside);
    }
    @rmdir($testRoot);
}

echo 'Admin archive admission workspace: PASS (' . $checks . " checks)\n";

}
