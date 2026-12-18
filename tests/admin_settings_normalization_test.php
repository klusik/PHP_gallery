<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/admin_settings_normalization_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies normalization boundaries used by centralized Admin Settings.
 *
 * Responsibilities:
 *   - Cover progressive renderer fallback behavior
 *   - Cover bounded browser-upload numeric normalization
 *   - Cover central site-name normalization
 *   - Ensure unknown central setting identifiers cannot be persisted
 *
 * Author:
 *   Rudolf Klusal
 *
 * Contact:
 *   https://github.com/klusik
 *
 * License:
 *   MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

$GLOBALS['admin_settings_test_store'] = [];

/** Read an application setting from the test-local in-memory store.
 *
 * @param string $key Setting identifier to read.
 * @param ?string $default Value returned when the key is not stored.
 * @return ?string Stored string value or the supplied default.
 */
function app_setting(string $key, ?string $default = null): ?string
{
    return array_key_exists($key, $GLOBALS['admin_settings_test_store'])
        ? (string) $GLOBALS['admin_settings_test_store'][$key]
        : $default;
}

/** Persist an application setting in the test-local in-memory store.
 *
 * @param string $key Setting identifier to write.
 * @param string $value String value retained by the fixture.
 * @return void The value is available to later fixture reads.
 */
function set_app_setting(string $key, string $value): void
{
    $GLOBALS['admin_settings_test_store'][$key] = $value;
}

/** Build the minimal Admin URL required by settings normalization tests.
 *
 * @param string $page Admin route name encoded as the page query value.
 * @param array<array-key,mixed> $params Ignored compatibility route parameters.
 * @return string Relative Admin entry URL containing the encoded page name.
 */
function url_for(string $page, array $params = []): string
{
    return '/index.php?page=' . rawurlencode($page);
}

require_once __DIR__ . '/../app/bootstrap/configuration.php';
require_once __DIR__ . '/../app/services/public_thumbnail_rendering.php';
require_once __DIR__ . '/../app/services/browser_uploads.php';
require_once __DIR__ . '/../app/services/admin_settings_registry.php';
require_once __DIR__ . '/../app/services/translations.php';

use function Gallery\Services\admin_settings_normalize_editable_value;
use function Gallery\Services\admin_settings_save_editable_value;
use function Gallery\Services\browser_upload_normalize_settings;
use function Gallery\Services\public_thumbnail_rendering_mode_save;

/**
 * Assert strict equality and report a descriptive settings-test failure.
 *
 * @template TExpected
 * @template TActual
 * @param TExpected $expected Expected normalized value.
 * @param TActual $actual Actual normalized value.
 * @param string $label Assertion label for failure diagnostics.
 * @return void Throws when the values differ strictly.
 */
function assert_admin_settings_same(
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

assert_admin_settings_same(
    'progressive',
    public_thumbnail_rendering_mode_save('progressive'),
    'valid thumbnail mode persists',
);
assert_admin_settings_same(
    'progressive',
    public_thumbnail_rendering_mode_save('invalid'),
    'invalid thumbnail mode uses progressive fallback',
);

$browser = browser_upload_normalize_settings([
    'enabled' => '1',
    'default_worker_count' => 999,
    'max_worker_count' => 999,
    'hard_worker_cap' => 999,
    'max_items_per_batch' => 999,
    'max_zip_batch_bytes' => PHP_INT_MAX,
    'zip_size_threshold_ratio' => 50,
]);
assert_admin_settings_same(
    32,
    $browser['hard_worker_cap'],
    'browser hard worker cap is clamped',
);
assert_admin_settings_same(
    32,
    $browser['max_worker_count'],
    'browser max worker count is clamped',
);
assert_admin_settings_same(
    32,
    $browser['default_worker_count'],
    'browser default worker count is clamped to max',
);
assert_admin_settings_same(
    64,
    $browser['max_items_per_batch'],
    'browser batch item count is clamped',
);
assert_admin_settings_same(
    128 * 1024 * 1024,
    $browser['max_zip_batch_bytes'],
    'browser ZIP cap is clamped',
);
assert_admin_settings_same(
    0.95,
    $browser['zip_size_threshold_ratio'],
    'browser ZIP ratio is clamped',
);

$siteEntry = ['id' => 'site_name', 'central_editable' => true];
assert_admin_settings_same(
    'Gallery CMS',
    admin_settings_normalize_editable_value($siteEntry, '   '),
    'empty site name uses existing fallback',
);
assert_admin_settings_same(
    str_repeat('x', 120),
    admin_settings_normalize_editable_value($siteEntry, str_repeat('x', 200)),
    'site name preserves existing 120-character clamp',
);

$_SESSION = ['cms_translation_context' => 'admin'];
$adminLanguageEntry = ['id' => 'admin_language', 'central_editable' => true];
assert_admin_settings_same(
    'cs',
    admin_settings_normalize_editable_value($adminLanguageEntry, 'CS'),
    'Admin language uses the existing language normalizer',
);
$beforeAdminLanguage = $GLOBALS['admin_settings_test_store'];
admin_settings_save_editable_value('admin_language', 'de');
assert_admin_settings_same(
    'de',
    \Gallery\Services\translation_active_language(),
    'Admin language updates the existing browser preference',
);
assert_admin_settings_same(
    $beforeAdminLanguage,
    $GLOBALS['admin_settings_test_store'],
    'Admin language creates no public language or shadow database setting',
);

$design = \Gallery\Services\translation_public_language_selector_design();
$basicDesign = admin_settings_normalize_editable_value([
    'id' => 'public_language_selector_design',
    'central_editable' => true,
], ['basic_only' => '1', 'preset' => 'outline']);
assert_admin_settings_same(
    false,
    $basicDesign['show_flags'],
    'unchecked flags can be disabled from the basic editor',
);
assert_admin_settings_same(
    $design['presets'],
    $basicDesign['presets'],
    'basic design saves preserve detailed preset styles',
);

$unknownEntry = ['id' => 'arbitrary_database_key', 'central_editable' => true];
try {
    admin_settings_normalize_editable_value($unknownEntry, 'value');
    throw new RuntimeException(
        'Unknown central setting normalization was accepted.',
    );
} catch (InvalidArgumentException) {
}

try {
    admin_settings_save_editable_value('arbitrary_database_key', 'value');
    throw new RuntimeException('Unknown central setting write was accepted.');
} catch (InvalidArgumentException) {
}

$controllerSource = file_get_contents(__DIR__
    . '/../app/controllers/admin_settings.php');
if (
    !is_string($controllerSource)
    || preg_match(
        '/\$allowedEntries\s*=\s*admin_settings_registry_projection\(\s*true,\s*\$section,\s*editableOnly:\s*true,?\s*\)/',
        $controllerSource,
    ) !== 1
    || !str_contains($controllerSource, '!isset($allowedEntries[$id])')
) {
    throw new RuntimeException(
        'Central controller does not restrict writes to registry-whitelisted editable settings.',
    );
}

echo "Admin Settings normalization tests passed.\n";
