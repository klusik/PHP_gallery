<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/url_rewrite_settings_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies URL rewrite settings, compatibility detection, and fallback URL generation.
 *
 * Responsibilities:
 *   - Cover default-enabled URL rewrite behavior
 *   - Cover manual admin disabling through the stored setting value
 *   - Cover practical compatibility success and failure detection
 *   - Cover query-string fallback URL generation when rewriting is disabled
 *   - Remain executable with plain PHP on shared-hosting style environments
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
 *   2026-08-11
 */

declare(strict_types=1);

namespace {

use function Gallery\Core\gallery_public_url;
use function Gallery\Core\image_public_asset_version;
use function Gallery\Core\image_public_media_url;
use function Gallery\Core\image_public_thumbnail_url;
use function Gallery\Core\image_public_url;
use function Gallery\Core\url_for;
use function Gallery\Services\url_rewrite_compatibility;
use function Gallery\Services\url_rewrite_enabled;
use function Gallery\Services\url_rewrite_should_emit_clean_urls;

// These tests avoid a live database by priming the app setting cache directly.

/**
 * Minimal config shim used by helpers.php in this isolated test process.
 *
 * @return array{base_url:string} Fixture configuration containing the site base URL.
 */
function cms_config(): array
{
    return ['base_url' => 'https://example.test'];
}

require_once __DIR__ . '/../app/models/app_settings.php';
require_once __DIR__ . '/../app/services/app_settings.php';
require_once __DIR__ . '/../app/helpers.php';

/**
 * Throw when an expectation fails.
 *
 * @template TExpected
 * @template TActual
 * @param TExpected $expected Value expected to match strictly, including its collection shape.
 * @param TActual $actual Value compared by strict equality, including its collection shape.
 * @param string $label Label value.
 * @return void Returns normally only when expected and actual match strictly.
 */
function assert_url_rewrite_same(
    mixed $expected,
    mixed $actual,
    string $label,
): void {
    if ($expected !== $actual) {
        throw new RuntimeException(
            $label . ' expected ' . var_export($expected, true) . ', got '
                . var_export($actual, true),
        );
    }
}

/**
 * Create a temporary project root with optional rewrite marker files.
 *
 * @param bool $withMarkers With markers value.
 * @return string Text result for the caller.
 */
function make_url_rewrite_test_root(bool $withMarkers): string
{
    $root =
        sys_get_temp_dir()
        . '/php-gallery-url-rewrite-test-'
        . bin2hex(random_bytes(4));
    if (!mkdir($root, 0777, true) && !is_dir($root)) {
        throw new RuntimeException('Unable to create temporary test root.');
    }
    if (!mkdir($root . '/public', 0777, true) && !is_dir($root . '/public')) {
        throw new RuntimeException(
            'Unable to create temporary public test root.',
        );
    }
    if ($withMarkers) {
        $rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^ index.php [L]\n</IfModule>\n";
        file_put_contents($root . '/.htaccess', $rules);
        file_put_contents($root . '/public/.htaccess', $rules);
    }
    return $root;
}

/**
 * Remove a temporary test root recursively.
 *
 * @param string $root Path to the temporary test root.
 * @return void
 */
function remove_url_rewrite_test_root(string $root): void
{
    foreach (array_reverse(iterator_to_array(
        new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $root,
                FilesystemIterator::SKIP_DOTS,
            ),
            RecursiveIteratorIterator::SELF_FIRST,
        ),
    )) as $path) {
        $path->isDir() ? rmdir((string) $path) : unlink((string) $path);
    }
    rmdir($root);
}

$GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => null];
assert_url_rewrite_same(true, url_rewrite_enabled(), 'default rewrite setting');

$supportedRoot = make_url_rewrite_test_root(true);
$unsupportedRoot = make_url_rewrite_test_root(false);

try {
    $GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => '1'];
    $supported = url_rewrite_compatibility([
        'SERVER_SOFTWARE' => 'Apache/2.4',
        'REQUEST_URI' => '/index.php?page=admin',
        'SCRIPT_NAME' => '/index.php',
    ], $supportedRoot);
    assert_url_rewrite_same(
        'likely_supported',
        $supported['status'],
        'rewrite detection success status',
    );
    assert_url_rewrite_same(
        true,
        $supported['supported'],
        'rewrite detection success flag',
    );

    $unsupported = url_rewrite_compatibility([
        'SERVER_SOFTWARE' => 'Apache/2.4',
        'REQUEST_URI' => '/index.php?page=admin',
        'SCRIPT_NAME' => '/index.php',
    ], $unsupportedRoot);
    assert_url_rewrite_same(
        'unsupported',
        $unsupported['status'],
        'rewrite detection failure status',
    );
    assert_url_rewrite_same(
        false,
        $unsupported['supported'],
        'rewrite detection failure flag',
    );

    $GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => '0'];
    $disabled = url_rewrite_compatibility([
        'SERVER_SOFTWARE' => 'Apache/2.4',
        'REQUEST_URI' => '/index.php?page=admin',
        'SCRIPT_NAME' => '/index.php',
    ], $supportedRoot);
    assert_url_rewrite_same(
        'disabled',
        $disabled['status'],
        'manual disabled status',
    );
    assert_url_rewrite_same(
        false,
        url_rewrite_should_emit_clean_urls(),
        'manual disabled emit clean URLs',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=tag&slug=friedrichshafen',
        url_for('tag', ['slug' => 'friedrichshafen']),
        'manual disabled tag fallback URL',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=smart_gallery&slug=aviation&source_gallery_id=17',
        url_for('smart_gallery', [
            'slug' => 'aviation',
            'source_gallery_id' => 17,
        ]),
        'manual disabled Smart Gallery source-filter fallback URL',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=upload_automation_upload',
        url_for('upload_automation_upload'),
        'manual disabled upload automation fallback URL',
    );
    $gallery = [
        'url_path' => 'Trips/Prague',
        'folder_path' => 'Trips/Prague',
        'slug' => 'prague',
    ];
    $image = [
        'id' => 91,
        'url_slug' => 'Evening Flight',
        'filename' => 'DSC_0001.JPG',
        'relative_path_hash' => hash('sha256', 'DSC_0001.JPG'),
        'checksum_sha256' => str_repeat('b', 64),
        'modified_at' => '2026-08-21 08:30:00',
        'file_size' => 654321,
        'thumbnail_derivative_version' => 2,
    ];
    $assetVersion = image_public_asset_version($image);
    assert_url_rewrite_same(
        'https://example.test/index.php?page=gallery&public_path=Trips%2FPrague',
        gallery_public_url($gallery),
        'manual disabled gallery fallback URL',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=gallery&public_path=Trips%2FPrague%2Fevening-flight',
        image_public_url($image, $gallery),
        'manual disabled image fallback URL',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=public_media&public_path=Trips%2FPrague%2Fevening-flight&v='
            . $assetVersion,
        image_public_media_url($image, $gallery),
        'manual disabled media fallback URL',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=public_thumb&public_path=Trips%2FPrague%2Fevening-flight&size=300&format=webp&v='
            . $assetVersion,
        image_public_thumbnail_url($image, $gallery, 300, 'webp'),
        'manual disabled thumbnail fallback URL',
    );

    $GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => '1'];
    $_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
    $_SERVER['REQUEST_URI'] = '/gallery/Trips/Prague/';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    assert_url_rewrite_same(
        true,
        url_rewrite_should_emit_clean_urls(),
        'default enabled emit clean URLs',
    );
    assert_url_rewrite_same(
        'https://example.test/tag/friedrichshafen',
        url_for('tag', ['slug' => 'friedrichshafen']),
        'default enabled tag clean URL',
    );
    assert_url_rewrite_same(
        'https://example.test/smart/aviation?source_gallery_id=17',
        url_for('smart_gallery', [
            'slug' => 'aviation',
            'source_gallery_id' => 17,
        ]),
        'default enabled Smart Gallery clean URL preserves source filter query state',
    );
    assert_url_rewrite_same(
        'https://example.test/smart/aviation/3?source_gallery_id=17',
        url_for('smart_gallery', [
            'slug' => 'aviation',
            'photo_page' => 3,
            'source_gallery_id' => 17,
        ]),
        'default enabled Smart Gallery pagination keeps source filter query state',
    );
    assert_url_rewrite_same(
        'https://example.test/index.php?page=upload_automation_upload',
        url_for('upload_automation_upload'),
        'upload automation keeps portable canonical query endpoint when rewrite is enabled',
    );
    assert_url_rewrite_same(
        'https://example.test/gallery/Trips/Prague/evening-flight/',
        image_public_url($image, $gallery),
        'default enabled image clean URL',
    );
    assert_url_rewrite_same(
        'https://example.test/gallery/Trips/Prague/evening-flight/media?v='
            . $assetVersion,
        image_public_media_url($image, $gallery),
        'default enabled media clean URL',
    );
    assert_url_rewrite_same(
        'https://example.test/gallery/Trips/Prague/evening-flight/thumb-300.webp?v='
            . $assetVersion,
        image_public_thumbnail_url($image, $gallery, 300, 'webp'),
        'default enabled thumbnail clean URL',
    );
    assert_url_rewrite_same(
        'https://example.test/gallery/testovaci-fotky',
        rtrim(gallery_public_url([
            'url_path' => '',
            'folder_path' => 'Testovací fotky',
            'slug' => 'testovaci-fotky',
            'title' => 'Testovací fotky',
        ]), '/'),
        'missing public path uses safe stored slug instead of physical folder name',
    );
    $observationServer = [
        'SERVER_SOFTWARE' => 'Apache/2.4',
        'REQUEST_URI' => '/index.php?page=observation',
        'SCRIPT_NAME' => '/index.php',
        'REDIRECT_URL' => '',
    ];
    $markerPaths = [$supportedRoot . '/.htaccess', $supportedRoot . '/public/.htaccess'];
    $validRules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^ index.php [L]\n</IfModule>\n";
    // Each vector changes one actual environment input, including the mount.
    $serverChanges = [
        ['SERVER_SOFTWARE' => 'IIS'],
        ['REQUEST_URI' => '/index.php?page=changed'],
        ['SCRIPT_NAME' => '/nested/public/index.php'],
        ['REDIRECT_URL' => '/gallery/changed'],
    ];
    foreach ($serverChanges as $serverChange) {
        foreach ($markerPaths as $markerPath) {
            file_put_contents($markerPath, $validRules);
        }
        \Gallery\Services\url_rewrite_reset_request_observation();
        $primed = url_rewrite_compatibility($observationServer, $supportedRoot);
        foreach ($markerPaths as $markerPath) {
            file_put_contents($markerPath, '# Invalid rewrite marker');
        }
        assert_url_rewrite_same(
            $primed,
            url_rewrite_compatibility($observationServer, $supportedRoot),
            'same-context hit retains the current request marker snapshot',
        );
        $changed = url_rewrite_compatibility(
            array_replace($observationServer, $serverChange),
            $supportedRoot,
        );
        assert_url_rewrite_same(
            false,
            $changed['details']['root_htaccess'],
            'changed request identity inspects corrupt root marker again',
        );
        assert_url_rewrite_same(
            false,
            $changed['details']['public_htaccess'],
            'changed request identity inspects corrupt public marker again',
        );
    }
    $missing = url_rewrite_compatibility($observationServer, $unsupportedRoot);
    assert_url_rewrite_same('unsupported', $missing['status'], 'changed root refuses missing markers');
    $GLOBALS['cms_app_settings_cache']['url_rewrite_enabled'] = '0';
    assert_url_rewrite_same(
        'disabled',
        url_rewrite_compatibility($observationServer, $unsupportedRoot)['status'],
        'live disabled preference overrides a cached environment',
    );
    $GLOBALS['cms_app_settings_cache']['url_rewrite_enabled'] = '1';
    foreach ($markerPaths as $markerPath) {
        file_put_contents($markerPath, $validRules);
    }
    $primed = url_rewrite_compatibility($observationServer, $supportedRoot);
    foreach ($markerPaths as $markerPath) {
        unlink($markerPath);
        clearstatcache(true, $markerPath);
    }
    assert_url_rewrite_same(
        $primed,
        url_rewrite_compatibility($observationServer, $supportedRoot),
        'external marker deletion is observed at the next request boundary',
    );
    \Gallery\Services\app_settings_reset_request_cache();
    $GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => '1'];
    assert_url_rewrite_same(
        'unsupported',
        url_rewrite_compatibility($observationServer, $supportedRoot)['status'],
        'settings reset invalidates cached marker evidence',
    );
    foreach ($markerPaths as $markerPath) {
        file_put_contents($markerPath, $validRules);
    }
    \Gallery\Services\url_rewrite_reset_request_observation();
    url_rewrite_compatibility($observationServer, $supportedRoot);
    assert_url_rewrite_same(
        false,
        \Gallery\Services\url_rewrite_writer_owner_loaded(),
        'ordinary rewrite observations have no loaded policy writer owner',
    );
    require_once __DIR__
        . '/fixtures/url_rewrite_observation/updates_filesystem.php';
    assert_url_rewrite_same(
        false,
        \Gallery\Services\url_rewrite_writer_owner_loaded(),
        'marked declaration-only owner permits observation reuse',
    );
    $markedSnapshot = url_rewrite_compatibility($observationServer, $supportedRoot);
    foreach ($markerPaths as $markerPath) {
        file_put_contents($markerPath, '# External invalid marker');
    }
    assert_url_rewrite_same(
        $markedSnapshot,
        url_rewrite_compatibility($observationServer, $supportedRoot),
        'marked declaration retains a genuine same-context memo hit',
    );
    foreach ($markerPaths as $markerPath) {
        \Gallery\Services\url_rewrite_fixture_marked_replace(
            $markerPath,
            '# Marked writer invalid marker',
        );
    }
    assert_url_rewrite_same(
        'unsupported',
        url_rewrite_compatibility($observationServer, $supportedRoot)['status'],
        'marked actual write invalidates the prior positive observation',
    );
    \Gallery\Services\app_settings_reset_request_cache();
    $GLOBALS['cms_app_settings_cache'] = ['url_rewrite_enabled' => '1'];
    assert_url_rewrite_same(
        true,
        $GLOBALS['cms_url_rewrite_writer_active'] ?? false,
        'settings reset must never clear request writer activity',
    );
    foreach ($markerPaths as $markerPath) {
        file_put_contents($markerPath, $validRules);
    }
    assert_url_rewrite_same(
        'likely_supported',
        url_rewrite_compatibility($observationServer, $supportedRoot)['status'],
        'writer-active requests continue observing subsequent marker changes',
    );
    // The unmarked legacy owner must still latch independently of writer state.
    require_once __DIR__
        . '/fixtures/url_rewrite_observation/update_server_policy_reconciliation.php';
    assert_url_rewrite_same(
        true,
        \Gallery\Services\url_rewrite_writer_owner_loaded(),
        'late unmarked legacy owner permanently refuses observation reuse',
    );
    $invalidPolicySource = $unsupportedRoot . '/invalid-policy.txt';
    file_put_contents($invalidPolicySource, '# Invalid rewrite marker');
    foreach ($markerPaths as $markerPath) {
        \Gallery\Services\application_update_server_policy_replace_file(
            $invalidPolicySource,
            $markerPath,
        );
    }
    assert_url_rewrite_same(
        'unsupported',
        url_rewrite_compatibility($observationServer, $supportedRoot)['status'],
        'loaded unmarked policy owner keeps observation reuse disabled',
    );
    foreach ($markerPaths as $markerPath) {
        file_put_contents($markerPath, $validRules);
    }
    assert_url_rewrite_same(
        'likely_supported',
        url_rewrite_compatibility($observationServer, $supportedRoot)['status'],
        'loaded updater writer keeps repeated observations fresh',
    );
} finally {
    remove_url_rewrite_test_root($supportedRoot);
    remove_url_rewrite_test_root($unsupportedRoot);
}

echo "URL rewrite settings tests passed.\n";
}
