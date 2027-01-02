<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/support/configuration_audit_engine_probe.php
 * Module Type: Test Fixture Child
 * Purpose: Run the real Configuration Audit engine against the disposable installed application.
 * Responsibilities: Report sanitized engine vectors and verify stale/confirmed restore behavior.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

require_once __DIR__ . '/gallery_workflow_safety.php';

use function GalleryWorkflow\check;
use function GalleryWorkflow\validateFixture;

$token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
$application = validateFixture((string) getenv('GALLERY_WORKFLOW_FIXTURE'), $token);
require_once $application . '/app/bootstrap_full.php';
foreach ([
    'admin_settings_registry', 'configuration_audit_policy',
    'configuration_audit_status', 'configuration_audit_engine', 'configuration_audit',
] as $owner) {
    require_once $application . '/app/services/' . $owner . '.php';
}
$database = \Gallery\Core\db();
$adminId = (int) $database->query(
    "SELECT id FROM users WHERE username='workflow_admin' AND role='admin'",
)->fetchColumn();
check($adminId > 0, 'Fixture administrator identity is unavailable.');
$noticeSetting = 'thumbnail_maintenance_notice_enabled';
$dismissalUntil = 'thumbnail_notice_dismissed_until';
$dismissalInventory = 'thumbnail_notice_dismissed_inventory';
$summary = ['inventory_fingerprint' => \Gallery\Services\thumbnail_inventory_fingerprint()];
$changedSummary = ['inventory_fingerprint' => 'changed-inventory'];
$entry = \Gallery\Services\admin_settings_registry_projection(
    true, 'media', onlyIds: [$noticeSetting],
)[$noticeSetting];
check($entry['central_editable'] && $entry['input_type'] === 'checkbox'
    && $entry['current'] === '1' && $entry['default'] === '1'
    && !\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($summary),
    'An existing installation without a preference must show its missing thumbnail notice.');
$warmupBefore = \Gallery\Services\thumbnail_warmup_enabled();
\Gallery\Services\set_app_setting($dismissalUntil, '2099-01-01 00:00:00');
\Gallery\Services\set_app_setting($dismissalInventory, $summary['inventory_fingerprint']);
check(\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($summary),
    'A temporary dismissal must hide the warning for its matching inventory.');
check(\Gallery\Services\thumbnail_maintenance_notice_is_dismissed([])
    && !\Gallery\Services\thumbnail_maintenance_notice_is_dismissed(['inventory_fingerprint' => '']),
    'Only an absent summary fingerprint may fall back to the live inventory.');

$dismissalRows = $database->prepare(
    'SELECT setting_key, setting_value, updated_at FROM app_settings '
    . 'WHERE setting_key IN (?, ?) ORDER BY setting_key',
);
$dismissalRows->execute([$dismissalUntil, $dismissalInventory]);
$activeDismissal = $dismissalRows->fetchAll(PDO::FETCH_ASSOC);
check(!\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($changedSummary),
    'An inventory change must invalidate the temporary dismissal.');
$dismissalRows->execute([$dismissalUntil, $dismissalInventory]);
check(count($activeDismissal) === 2 && $dismissalRows->fetchAll(PDO::FETCH_ASSOC) === $activeDismissal,
    'Passive evaluation must retain both mismatched dismissal rows.');
\Gallery\Services\set_app_setting($dismissalUntil, gmdate('Y-m-d H:i:s'));
check(!\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($summary),
    'A matching dismissal expires at its deadline.');

\Gallery\Services\admin_settings_save_editable_value($noticeSetting, '0');
\Gallery\Services\set_app_setting($dismissalUntil, '2000-01-01 00:00:00');
\Gallery\Services\app_settings_reset_request_cache();
check(\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($changedSummary)
    && \Gallery\Services\thumbnail_warmup_enabled() === $warmupBefore,
    'The saved off preference must survive inventory changes and expiry without changing warm-up.');
$run = \Gallery\Services\configuration_audit_run();
check(($run['ok'] ?? false) && ($run['done'] ?? false),
    'The real Configuration Audit evaluator did not publish its snapshot.');
$view = \Gallery\Services\configuration_audit_read($adminId, true);
$trashProjection = \Gallery\Services\admin_settings_registry_projection(
    false, onlyIds: ['gallery_trash_purge_batch'],
);
$trashRawQuery = $database->prepare('SELECT COUNT(*) FROM app_settings WHERE setting_key=?');
$trashRawQuery->execute(['gallery_trash_purge_batch']);
$trashStoredRows = (int) $trashRawQuery->fetchColumn();
$byId = [];
foreach ($view['findings'] as $finding) {
    $byId[$finding['id']] = $finding;
}
$requiredIds = [
    'setting.public_language_selector_languages',
    'setting.browser_upload_max_zip_batch_bytes',
    'setting.pagination_columns',
    'setting.thumbnail_compatibility_mode',
    'feature.picture_game',
    'setting.admin_legacy_upload_navigation_enabled',
    'setting.' . $noticeSetting,
];
foreach ($requiredIds as $id) {
    check(isset($byId[$id]), 'Expected deterministic engine finding is absent: ' . $id);
}
check(($trashProjection['gallery_trash_purge_batch']['current'] ?? null) === '25'
    && ($trashProjection['gallery_trash_purge_batch']['default'] ?? null) === '25'
    && $trashStoredRows === 0
    && !in_array('setting.gallery_trash_purge_batch', array_column($view['findings'], 'id'), true),
    'An absent Trash batch setting must use the owner default 25 and stay uncustomized.');
$secretProbe = 'configuration-audit-private-probe';
$payload = (string) $database->query(
    'SELECT payload FROM configuration_audit_state WHERE id=1',
)->fetchColumn();
check(!str_contains($payload, $secretProbe), 'A synthetic private configuration value reached persistence.');

// Model an independent Admin changing the restored preference after publication.
$database->prepare('UPDATE app_settings SET setting_value=? WHERE setting_key=?')
    ->execute(['0', 'admin_legacy_upload_navigation_enabled']);
$stale = \Gallery\Services\configuration_audit_action(
    $adminId, 'restore', 'setting.admin_legacy_upload_navigation_enabled',
    $byId['setting.admin_legacy_upload_navigation_enabled']['fingerprint'], true,
);
$afterStale = $database->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
$afterStale->execute(['admin_legacy_upload_navigation_enabled']);
check($stale['outcome'] === 'stale' && $afterStale->fetchColumn() === '0',
    'A second Admin change must make restore stale and preserve the newer value.');

// Restore the published current value, then exercise the actual safe default reset.
$database->prepare('UPDATE app_settings SET setting_value=? WHERE setting_key=?')
    ->execute(['1', 'admin_legacy_upload_navigation_enabled']);
\Gallery\Services\app_settings_reset_request_cache();
$safeRestore = \Gallery\Services\configuration_audit_action(
    $adminId, 'restore', 'setting.admin_legacy_upload_navigation_enabled',
    $byId['setting.admin_legacy_upload_navigation_enabled']['fingerprint'], true,
);
\Gallery\Services\app_settings_reset_request_cache();
$afterRestore = $database->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
$afterRestore->execute(['admin_legacy_upload_navigation_enabled']);
$stored = $afterRestore->fetchColumn();
check($safeRestore['outcome'] === 'ok' && ($stored === '0' || $stored === false)
    && !in_array('setting.admin_legacy_upload_navigation_enabled',
        array_column($safeRestore['audit']['findings'], 'id'), true),
    'Confirmed restore must reset the canonical preference and remove its verified finding.');

// Probe expiry with the notice enabled and confirm the subsequent Admin re-enable clears an active dismissal.
\Gallery\Services\delete_app_settings([$noticeSetting]);
$dismissalRows->execute([$dismissalUntil, $dismissalInventory]);
$expiredDismissal = $dismissalRows->fetchAll(PDO::FETCH_ASSOC);
check(!\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($summary),
    'An expired temporary dismissal must allow the warning again.');
$dismissalRows->execute([$dismissalUntil, $dismissalInventory]);
check(count($expiredDismissal) === 2 && $dismissalRows->fetchAll(PDO::FETCH_ASSOC) === $expiredDismissal,
    'Passive evaluation must retain both expired dismissal rows.');
\Gallery\Services\set_app_setting($dismissalUntil, '2099-01-01 00:00:00');
\Gallery\Services\admin_settings_save_editable_value($noticeSetting, '0');
\Gallery\Services\admin_settings_save_editable_value($noticeSetting, '1');
\Gallery\Services\app_settings_reset_request_cache();
check(!\Gallery\Services\thumbnail_maintenance_notice_is_dismissed($summary)
    && \Gallery\Services\app_setting($noticeSetting) === '1',
    'Re-enabling must persist the preference and restore warnings even with a prior active dismissal.');

$selected = [];
foreach ($requiredIds as $id) {
    $finding = $byId[$id];
    $selected[$id] = [
        'status' => $finding['status'],
        'reason' => $finding['reason'],
        'source' => $finding['source'],
        'effective' => $finding['effective'],
        'default' => $finding['default'],
        'value_format' => $finding['value_format'],
        'reset' => $finding['reset'],
    ];
}
$selected['redacted'] = !str_contains($payload, $secretProbe)
    && !str_contains($payload, 'private-test-user')
    && !str_contains($payload, 'private-test-password');
$selected['trash_absent_default'] = [
    'stored_rows' => $trashStoredRows,
    'effective' => $trashProjection['gallery_trash_purge_batch']['current'],
    'default' => $trashProjection['gallery_trash_purge_batch']['default'],
    'finding' => in_array('setting.gallery_trash_purge_batch', array_column($view['findings'], 'id'), true),
];
$selected['stale_restore'] = $stale['outcome'];
$selected['safe_restore'] = ['outcome' => $safeRestore['outcome'], 'stored' => $stored];
echo json_encode($selected, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
