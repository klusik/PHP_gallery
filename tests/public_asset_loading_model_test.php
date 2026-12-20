<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: tests/public_asset_loading_model_test.php
 * Module Type: Test Script
 *
 * Purpose:
 *   Verifies that anonymous public pages use the reduced public asset set while
 *   admin and logged-in public views keep the legacy admin asset set.
 *
 * Responsibilities:
 *   - Prevent anonymous public pages from loading admin-only stylesheets by default
 *   - Confirm shared public CSS stays present for footer, pagination, votes, tags, and hero controls
 *   - Confirm admin pages and logged-in public tooling still receive the full legacy entrypoint
 *   - Keep the test database-free for plain PHP execution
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
 *   2026-06-09
 */

declare(strict_types=1);

use function Gallery\Controllers\shared_layout_admin_stylesheet_files;
use function Gallery\Controllers\shared_layout_stylesheet_files_for_context;
use function Gallery\Views\view_script_asset_for_context;

require_once __DIR__ . '/../app/controllers/shared_layout.php';
require_once __DIR__ . '/../app/helpers_page_rendering.php';

if (\Gallery\Core\cms_browser_i18n_strings() !== []) {
    throw new RuntimeException('An unavailable browser formatter must not expose a raw dictionary.');
}

if (!function_exists('e')) {
    /**
     * Minimal HTML escaping shim for layout helper tests.
     *
     * @param ?string $value Value to process.
     * @return string Text result for the caller.
     */
    function e(?string $value): string
    {
        return htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );
    }
}

require_once __DIR__ . '/../app/views/layout.php';

/**
 * Throw when two values are not identical.
 *
 * @template TExpected
 * @template TActual
 * @param TExpected $expected Expected value, including its collection shape when applicable.
 * @param TActual $actual Actual value, including its collection shape when applicable.
 * @param string $label Label value.
 * @return void Throws when strict comparison fails.
 */
function assert_public_asset_same(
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
 * Throw when an array does not contain an expected value.
 *
 * @param string $needle Needle value.
 * @param list<string> $haystack Collected asset paths.
 * @param string $label Label value.
 * @return void Throws when the required asset path is absent.
 */
function assert_public_asset_contains(
    string $needle,
    array $haystack,
    string $label,
): void {
    if (!in_array($needle, $haystack, true)) {
        throw new RuntimeException(
            $label
                . ' did not contain '
                . var_export($needle, true)
                . '. Assets: '
                . implode(', ', $haystack),
        );
    }
}

/**
 * Throw when an array contains an unexpected value.
 *
 * @param string $needle Needle value.
 * @param list<string> $haystack Collected asset paths.
 * @param string $label Label value.
 * @return void Throws when the forbidden asset path is present.
 */
function assert_public_asset_not_contains(
    string $needle,
    array $haystack,
    string $label,
): void {
    if (in_array($needle, $haystack, true)) {
        throw new RuntimeException(
            $label
                . ' unexpectedly contained '
                . var_export($needle, true)
                . '. Assets: '
                . implode(', ', $haystack),
        );
    }
}

$anonymousPublicStyles = shared_layout_stylesheet_files_for_context(
    'public-page',
    null,
    false,
);
$viewerCollectionStyles = shared_layout_stylesheet_files_for_context(
    'public-page',
    null,
    false,
    'viewer_collections',
);
assert_public_asset_same(
    ['assets/styles/ui-table.css'],
    array_values(array_diff($viewerCollectionStyles, $anonymousPublicStyles)),
    'Viewer Collections adds only its canonical list asset',
);
assert_public_asset_same(
    array_search('assets/styles/public.css', $viewerCollectionStyles, true) - 1,
    array_search('assets/styles/ui-table.css', $viewerCollectionStyles, true),
    'the route-specific component keeps its place in the shared cascade',
);
assert_public_asset_same(
    $anonymousPublicStyles,
    shared_layout_stylesheet_files_for_context('public-page', null, false, 'gallery'),
    'visitor galleries retain the common asset set',
);
assert_public_asset_contains(
    'assets/styles/public-shared.css',
    $anonymousPublicStyles,
    'anonymous public styles include extracted shared public CSS',
);
assert_public_asset_contains(
    'assets/styles/public.css',
    $anonymousPublicStyles,
    'anonymous public styles include public CSS',
);
assert_public_asset_contains(
    'assets/styles/lightbox.css',
    $anonymousPublicStyles,
    'anonymous public styles include lightbox CSS',
);
assert_public_asset_contains(
    'assets/styles/breadcrumbs.css',
    $anonymousPublicStyles,
    'anonymous public styles include shared breadcrumb presentation',
);
assert_public_asset_contains(
    'assets/styles/ui-button.css',
    $anonymousPublicStyles,
    'anonymous public styles include shared button presentation',
);
assert_public_asset_contains(
    'assets/styles/ui-switch.css',
    $anonymousPublicStyles,
    'anonymous public styles include shared switch presentation',
);

$sharedUiStyles = [
    'assets/styles/ui-tokens.css',
    'assets/styles/ui-field.css',
    'assets/styles/ui-surface.css',
    'assets/styles/ui-help.css',
    'assets/styles/ui-disclosure.css',
    'assets/styles/ui-feedback.css',
    'assets/styles/ui-progress.css',
    'assets/styles/ui-dialog.css',
    'assets/styles/ui-chip.css',
    'assets/styles/ui-tabs.css',
];
foreach ([$anonymousPublicStyles, shared_layout_admin_stylesheet_files()] as $styles) {
    assert_public_asset_same(
        $sharedUiStyles,
        array_slice($styles, 1, count($sharedUiStyles)),
        'shared UI tokens and components follow base CSS in both layouts',
    );
}

foreach (shared_layout_admin_stylesheet_files() as $styleFile) {
    if (in_array(
        $styleFile,
        [
            'assets/styles/base.css',
            ...$sharedUiStyles,
            'assets/styles/public.css',
            'assets/styles/lightbox.css',
            'assets/styles/utilities.css',
            'assets/styles.css',
            'assets/styles/breadcrumbs.css',
            'assets/styles/ui-switch.css',
            'assets/styles/ui-button.css',
        ],
        true,
    )) {
        continue;
    }
    assert_public_asset_not_contains(
        $styleFile,
        $anonymousPublicStyles,
        'anonymous public styles exclude admin-only CSS',
    );
}

$loggedInUser = ['id' => 1, 'username' => 'admin'];
$loggedInPublicStyles = shared_layout_stylesheet_files_for_context(
    'public-page',
    $loggedInUser,
    false,
);
assert_public_asset_contains(
    'assets/styles/public-shared.css',
    $loggedInPublicStyles,
    'logged-in public styles keep shared visitor presentation CSS',
);
assert_public_asset_contains(
    'assets/styles/admin.css',
    $loggedInPublicStyles,
    'logged-in public styles keep admin CSS',
);
assert_public_asset_contains(
    'assets/styles/ui-table.css',
    $loggedInPublicStyles,
    'authorized public overlays keep the table styles for injected editors',
);
assert_public_asset_contains(
    'assets/styles/side-panel.css',
    $loggedInPublicStyles,
    'logged-in public styles keep side panel CSS',
);
assert_public_asset_contains(
    'assets/styles/admin-duplicate-photo-detector.css',
    $loggedInPublicStyles,
    'logged-in public styles include duplicate detector CSS',
);

$anonymousPreviewStyles = shared_layout_stylesheet_files_for_context(
    'public-page',
    $loggedInUser,
    true,
);
assert_public_asset_same(
    $anonymousPublicStyles,
    $anonymousPreviewStyles,
    'anonymous preview uses the anonymous public CSS set',
);

$adminStyles = shared_layout_stylesheet_files_for_context(
    'admin-page',
    $loggedInUser,
    false,
);
assert_public_asset_contains(
    'assets/styles/ui-table.css',
    $adminStyles,
    'admin pages keep the shared table and list styles',
);
assert_public_asset_contains(
    'assets/styles/admin.css',
    $adminStyles,
    'admin pages include admin CSS',
);
assert_public_asset_contains(
    'assets/styles/admin-layout.css',
    $adminStyles,
    'admin pages include admin layout CSS',
);
assert_public_asset_contains(
    'assets/styles/side-panel.css',
    $adminStyles,
    'admin pages include side panel CSS',
);
assert_public_asset_contains(
    'assets/styles/admin-duplicate-photo-detector.css',
    $adminStyles,
    'admin pages include duplicate detector CSS',
);

assert_public_asset_same(
    'assets/public-gallery.js',
    view_script_asset_for_context(false, null, false),
    'anonymous public pages use the public entrypoint',
);
assert_public_asset_same(
    'assets/gallery.js',
    view_script_asset_for_context(false, $loggedInUser, false),
    'logged-in public pages keep the full entrypoint',
);
assert_public_asset_same(
    'assets/public-gallery.js',
    view_script_asset_for_context(false, $loggedInUser, true),
    'anonymous preview uses the public entrypoint',
);
assert_public_asset_same(
    'assets/gallery.js',
    view_script_asset_for_context(true, null, false),
    'admin pages keep the full entrypoint',
);

$anonymousEntrypointSource = file_get_contents(__DIR__
    . '/../public/assets/public-gallery.js');
if (
    !is_string($anonymousEntrypointSource)
    || !str_contains(
        $anonymousEntrypointSource,
        'progressive-thumbnail-renderer.js',
    )
    || !str_contains(
        $anonymousEntrypointSource,
        "'img[data-progressive-thumbnail]'",
    )
) {
    throw new RuntimeException(
        'Anonymous public entrypoint does not conditionally load progressive thumbnail behavior from matching markup.',
    );
}
if (
    !str_contains(
        $anonymousEntrypointSource,
        'public-thumbnail-render-diagnostics.js',
    )
    || !str_contains(
        $anonymousEntrypointSource,
        "'[data-public-thumbnail-diagnostics]'",
    )
) {
    throw new RuntimeException(
        'Anonymous-preview entrypoint does not keep Admin thumbnail diagnostics behind matching profile markup.',
    );
}

$loggedInEntrypointSource = file_get_contents(__DIR__
    . '/../public/assets/gallery.js');
if (
    !is_string($loggedInEntrypointSource)
    || !str_contains(
        $loggedInEntrypointSource,
        'setupProgressiveThumbnailRendererWhenPresent',
    )
    || !str_contains(
        $loggedInEntrypointSource,
        "document.querySelector('img[data-progressive-thumbnail]')",
    )
) {
    throw new RuntimeException(
        'Logged-in entrypoint does not guard progressive thumbnail loading behind matching public markup.',
    );
}
if (!str_contains(
    $loggedInEntrypointSource,
    'setupPublicThumbnailRenderDiagnostics',
)) {
    throw new RuntimeException(
        'Logged-in entrypoint does not initialize the Admin-only public thumbnail diagnostics panel.',
    );
}

// Public browser catalogs must never inherit new private translation keys.
foreach (['en', 'cs', 'de', 'sv'] as $language) {
    $strings = json_decode(
        (string) file_get_contents(__DIR__ . '/../app/lang/' . $language . '.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $strings['private.fixture.unclassified'] = 'Private fixture value';
    $public = \Gallery\Views\view_cms_browser_i18n_strings($strings);
    $admin = \Gallery\Views\view_cms_browser_i18n_strings($strings, true);
    assert_public_asset_same(false, isset($public['private.fixture.unclassified']), 'Unclassified public key');
    assert_public_asset_same(false, isset($public['admin.simbrief.js_html_response']), 'Public diagnostic exclusion');
    assert_public_asset_same(false, isset($public['admin.bulk.select_gallery_delete']), 'Public mutation exclusion');
    assert_public_asset_same('Private fixture value', $admin['private.fixture.unclassified'], 'Authorized catalog retains existing keys');
    assert_public_asset_same(true, isset($admin['admin.bulk.select_gallery_delete']), 'Authorized mutation translations');
    // Include alternatives selected dynamically by the lightbox and download modules.
    foreach ([
        'votes.liked',
        'votes.no_like',
        'lightbox.no_gps_title',
        'lightbox.map_route_start',
        'lightbox.map_route_end',
        'lightbox.map_waypoint',
        'lightbox.photo_location',
        'viewer.favourites.add',
        'viewer.favourites.remove',
        'viewer.favourites.unavailable',
        'download.progress.failed',
        'download.progress.committed',
        'download.progress.handed_off',
    ] as $key) {
        assert_public_asset_same(true, isset($public[$key]), 'Required browser consumer ' . $language . ':' . $key);
    }
    foreach ($public as $key => $value) {
        assert_public_asset_same($admin[$key], $value, 'Localized public consumer ' . $language . ':' . $key);
    }
    assert_public_asset_same(false, isset($public['lightbox.description_edit']), 'Public description-editor exclusion');
    $visit = \Gallery\Views\view_cms_browser_i18n_strings($strings, false, ['visit']);
    assert_public_asset_same(
        $strings['gallery.visit.partial'],
        $visit['gallery.visit.partial'],
        'Visit progress uses the active catalog',
    );
    assert_public_asset_same(false, isset($visit['gallery.visit.empty']), 'Unused visit message');
    assert_public_asset_same(false, isset($visit['download.progress.failed']), 'Unrelated download status');
    $lightbox = \Gallery\Views\view_cms_browser_i18n_strings($strings, false, ['lightbox', 'music']);
    assert_public_asset_same($strings['music.stop'], $lightbox['music.stop'], 'Music playback label');
    assert_public_asset_same(false, isset($lightbox['lightbox.no_gps_title']), 'Disabled map status');
    assert_public_asset_same(false, isset($lightbox['viewer.favourites.add']), 'Absent favourite controls');
    $download = \Gallery\Views\view_cms_browser_i18n_strings($strings, false, ['downloads']);
    assert_public_asset_same(false, isset($download['download.progress.cancel']), 'Download controls keep their server-rendered names');
    assert_public_asset_same($public['download.progress.failed'], $download['download.progress.failed'], 'Dynamic download error');
    assert_public_asset_same([], \Gallery\Views\view_cms_browser_i18n_strings($strings, false, []), 'Empty page projection');
    $overlay = \Gallery\Views\view_cms_browser_i18n_strings($strings, true, ['music']);
    assert_public_asset_same($admin['admin.bulk.select_gallery_delete'], $overlay['admin.bulk.select_gallery_delete'], 'Authorized overlay mutation label');
    assert_public_asset_same($strings['music.play'], $overlay['music.play'], 'Authorized overlay public feature');
    assert_public_asset_same(false, isset($overlay['private.fixture.unclassified']), 'Overlay excludes unclassified server strings');
    assert_public_asset_same(false, isset($overlay['admin.dashboard.open_maintenance_hint']), 'Overlay excludes unrelated workspace strings');
    $prefix = 'window.PHP_GALLERY_I18N = ';
    foreach ([false, true] as $adminScope) {
        $script = \Gallery\Views\view_browser_i18n_javascript($language, $strings, $adminScope);
        $payload = json_decode(substr($script, strlen($prefix), -1), true, 512, JSON_THROW_ON_ERROR);
        assert_public_asset_same($language, $payload['language'], 'Browser language');
        assert_public_asset_same($adminScope ? $admin : $public, $payload['strings'], 'Browser audience serialization');
    }
}

echo "Public asset loading model tests passed.\n";
