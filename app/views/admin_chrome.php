<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_chrome.php
 * Module Type: View Module
 *
 * Purpose:
 *   Renders reusable admin navigation and tab chrome.
 *
 * Responsibilities:
 *   - Keep admin navigation presentation out of generic helpers
 *   - Render tab lists and tab panels from caller-provided view models
 *   - Preserve existing admin HTML structure for CSS and JS modules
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
 *   2026-05-24
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Controllers\thumbnail_maintenance_notice_is_dismissed;
use function Gallery\Core\csrf_field;
use function Gallery\Core\e;
use function Gallery\Core\url_for;
use function Gallery\Services\t;

/**
 * Prepare Admin menu groups from controller-supplied navigation preferences.
 *
 * Used by server-rendered view helpers.
 *
 * @param array{update_pending?:bool,update_label?:string,feature_enabled?:array<string,bool>,admin_legacy_upload_navigation_enabled?:bool,theme_widgets_active?:bool} $model Prepared sidebar state; missing legacy preference keeps old entries hidden and missing Widgets state selects ordinary Theme.
 * @return list<array{label:string,items:list<array{label:string,page:string,url:string,feature?:string,highlight?:bool,icon?:string,active?:bool}>}> Navigation groups with optional feature ownership, explicit same-route selection and decorative icons.
 */
function view_admin_menu_structure(array $model = []): array
{
    $updatePending = !empty($model['update_pending']);
    $legacyUploadsEnabled =
        !empty($model['admin_legacy_upload_navigation_enabled']);
    $updateLabel = trim((string) ($model['update_label'] ?? ''));
    if ($updateLabel === '') {
        $updateLabel = t('admin.menu.updates', 'Updates');
    }
    return [
        [
            'label' => t('admin.menu.dashboard', 'Dashboard'),
            'items' => [
                [
                    'label' => t('admin.menu.overview', 'Overview'),
                    'page' => 'admin',
                    'url' => url_for('admin'),
                    'icon' => 'overview',
                ],
                [
                    'label' => t('admin.menu.settings', 'Settings'),
                    'page' => 'admin_settings',
                    'url' => url_for('admin_settings'),
                    'icon' => 'settings',
                ],
            ],
        ],
        [
            'label' => t('admin.menu.galleries', 'Galleries'),
            'items' => [
                [
                    'label' => t('admin.menu.all_galleries', 'All galleries'),
                    'page' => 'admin',
                    'url' => url_for('admin') . '#admin-tab-galleries',
                    'icon' => 'galleries',
                ],
                [
                    'label' => t('admin.menu.create_gallery', 'Create gallery'),
                    'page' => 'admin_new_gallery',
                    'url' => url_for('admin_new_gallery'),
                    'icon' => 'create',
                ],
                [
                    'label' => t(
                        'admin.menu.smart_galleries',
                        'Smart Galleries',
                    ),
                    'page' => 'admin_smart_galleries',
                    'url' => url_for('admin_smart_galleries'),
                    'feature' => 'smart_galleries',
                    'icon' => 'smart',
                ],
                ...(
                    $legacyUploadsEnabled
                        ? [
                            [
                                'label' => t(
                                    'admin.menu.legacy_upload_photos',
                                    'Legacy uploads',
                                ),
                                'page' => 'admin_upload',
                                'url' => url_for('admin_upload'),
                                'icon' => 'upload',
                            ],
                            [
                                'label' => t(
                                    'admin.menu.legacy_upload_settings',
                                    'Legacy upload settings',
                                ),
                                'page' => 'admin_upload_settings',
                                'url' => url_for('admin_upload_settings'),
                                'icon' => 'settings',
                            ],
                            [
                                'label' => t(
                                    'admin.menu.legacy_upload_mobile',
                                    'Legacy mobile uploads',
                                ),
                                'page' => 'admin_mobile_uploads',
                                'url' => url_for('admin_mobile_uploads'),
                                'feature' => 'mobile_webdav',
                                'icon' => 'mobile',
                            ],
                        ] : []
                ),
                [
                    'label' => t('admin.menu.media_renamer', 'Media renamer'),
                    'page' => 'admin_media_renamer',
                    'url' => url_for('admin_media_renamer'),
                    'feature' => 'media_renamer',
                    'icon' => 'rename',
                ],
                [
                    'label' => t('admin.menu.music_manager', 'Music Manager'),
                    'page' => 'admin_music',
                    'url' => url_for('admin_music'),
                    'feature' => 'gallery_music',
                    'icon' => 'music',
                ],
                [
                    'label' => t('admin.menu.api_manager', 'API manager'),
                    'page' => 'admin_api_manager',
                    'url' => url_for('admin_api_manager'),
                    'feature' => 'upload_api',
                    'icon' => 'api',
                ],
                [
                    'label' => t('admin.menu.edit_tags', 'Edit tags'),
                    'page' => 'admin_tags',
                    'url' => url_for('admin_tags'),
                    'icon' => 'tags',
                ],
            ],
        ],
        [
            'label' => t('admin.menu.appearance', 'Appearance'),
            'items' => [
                [
                    'label' => t('admin.menu.theme', 'Theme'),
                    'page' => 'admin_theme',
                    'url' => url_for('admin_theme'),
                    'icon' => 'theme',
                    'active' => empty($model['theme_widgets_active']),
                ],
                [
                    'label' => t('admin.menu.widgets', 'Widgets'),
                    'page' => 'admin_theme',
                    'url' => url_for('admin_theme', ['widgets' => '1']),
                    'icon' => 'theme',
                    'active' => !empty($model['theme_widgets_active']),
                ],
                [
                    'label' => t('admin.menu.features', 'Features'),
                    'page' => 'admin_features',
                    'url' => url_for('admin_features'),
                    'icon' => 'features',
                ],
            ],
        ],
        [
            'label' => t('admin.menu.maintenance', 'Maintenance'),
            'items' => [
                [
                    'label' => t('admin.cron.title', 'Cron Overview'),
                    'page' => 'admin_cron_overview',
                    'url' => url_for('admin_cron_overview'),
                    'icon' => 'clock',
                ],
                [
                    'label' => t('admin.menu.trash', 'Trash'),
                    'page' => 'admin_trash',
                    'url' => url_for('admin_trash'),
                    'icon' => 'trash',
                ],
                [
                    'label' => t('admin.menu.logs', 'Logs'),
                    'page' => 'admin_logs',
                    'url' => url_for('admin_logs'),
                    'icon' => 'logs',
                ],
                [
                    'label' => t('admin.menu.telemetry', 'Telemetry'),
                    'page' => 'admin_telemetry',
                    'url' => url_for('admin_telemetry'),
                    'feature' => 'telemetry',
                    'icon' => 'telemetry',
                ],
                [
                    'label' => t(
                        'admin.menu.maintenance_center',
                        'Maintenance Center',
                    ),
                    'page' => 'admin_maintenance_center',
                    'url' => url_for('admin_maintenance_center'),
                    'icon' => 'maintenance',
                ],
                [
                    'label' => t(
                        'admin.menu.gallery_report',
                        'Complete report',
                    ),
                    'page' => 'admin_gallery_report',
                    'url' => url_for('admin_gallery_report'),
                    'feature' => 'complete_gallery_report',
                    'icon' => 'report',
                ],
                [
                    'label' => t('admin.menu.integrity', 'Integrity'),
                    'page' => 'admin_integrity',
                    'url' => url_for('admin_integrity'),
                    'icon' => 'integrity',
                ],
                [
                    'label' => t('admin.menu.navdata', 'Navigation data'),
                    'page' => 'admin_navdata',
                    'url' => url_for('admin_navdata'),
                    'feature' => 'navigation_data',
                    'icon' => 'navigation',
                ],
                [
                    'label' => $updateLabel,
                    'page' => 'admin_update',
                    'url' => url_for('admin_update'),
                    'highlight' => $updatePending,
                    'icon' => 'update',
                    'permanent_only' => true,
                ],
            ],
        ],
        [
            'label' => t('admin.menu.account', 'Account'),
            'items' => [
                [
                    'label' => t('admin.menu.profile', 'Profile'),
                    'page' => 'admin_account',
                    'url' => url_for('admin_account'),
                    'icon' => 'profile',
                    'permanent_only' => true,
                ],
                [
                    'label' => t(
                        'viewer.admin.invites.menu',
                        'Viewer accounts',
                    ),
                    'page' => 'admin_viewer_invitations',
                    'url' => url_for('admin_viewer_invitations'),
                    'feature' => 'viewer_accounts',
                    'icon' => 'viewers',
                    'permanent_only' => true,
                ],
                [
                    'label' => t(
                        'admin.support.title',
                        'Temporary admin access',
                    ),
                    'page' => 'admin_support',
                    'url' => url_for('admin_support'),
                    'icon' => 'support',
                    'permanent_only' => true,
                ],
                [
                    'label' => t('admin.menu.logout', 'Logout'),
                    'page' => 'admin_logout',
                    'url' => url_for('admin_logout'),
                    'icon' => 'logout',
                ],
            ],
        ],
    ];
}

/**
 * Select the sidebar destination for the current route and prepared surface state.
 *
 * @param array{page?:string,url?:string,active?:bool,...} $item Navigation identity with optional explicit same-route selection.
 * @param string $currentPage Current normalized Admin route.
 * @return bool Whether this destination represents the current page or gallery editor context.
 */
function view_admin_menu_item_is_active(array $item, string $currentPage): bool
{
    $itemPage = (string) ($item['page'] ?? '');
    if ($itemPage === '') {
        return false;
    }
    if ($currentPage === $itemPage) {
        if (array_key_exists('active', $item)) {
            return $item['active'];
        }
        if ($itemPage === 'admin') {
            return !str_contains((string) ($item['url'] ?? ''), '#');
        }
        return true;
    }
    if (
        $itemPage === 'admin'
        && in_array(
            $currentPage,
            ['admin_edit_gallery', 'admin_edit_image'],
            true,
        )
    ) {
        return str_contains(
            (string) ($item['url'] ?? ''),
            '#admin-tab-galleries',
        );
    }
    return false;
}

/**
 * Render accessible top-level Admin tab controls from prepared definitions.
 * @param list<array{id:string,label?:string,href?:string,active?:bool,badge?:int|string|null,disabled?:bool}> $tabs Prepared controls; disabled entries have no navigation target until their owner enables them.
 * @param string $activeId Preferred active identity; a disabled entry falls back to the first enabled tab.
 * @param string $contextClass Optional feature class for the navigation wrapper.
 * @param bool $useDestinationUrls Whether tab changes store their prepared destination URL instead of a fragment.
 * @return void Emit tab controls and optional count badges.
 */
function view_render_admin_tabs(
    array $tabs,
    string $activeId = '',
    string $contextClass = '',
    bool $useDestinationUrls = false,
): void {
    $resolvedActiveId = $activeId;
    if ($resolvedActiveId === '') {
        foreach ($tabs as $tab) {
            if (!empty($tab['active']) && !empty($tab['id'])) {
                $resolvedActiveId = (string) $tab['id'];
                break;
            }
        }
    }
    if ($resolvedActiveId === '' && isset($tabs[0]['id'])) {
        $resolvedActiveId = (string) $tabs[0]['id'];
    }

    foreach ($tabs as $tab) {
        if (
            (string) ($tab['id'] ?? '') === $resolvedActiveId
            && !empty($tab['disabled'])
        ) {
            foreach ($tabs as $candidate) {
                if (empty($candidate['disabled'])) {
                    $resolvedActiveId = (string) ($candidate['id'] ?? '');
                    break;
                }
            }
            break;
        }
    }

    echo
        '<nav class="admin-tabs ui-tabs' . ($contextClass === '' ? '' : ' ' . e($contextClass))
            . '" data-admin-tabs'
            . ($useDestinationUrls ? ' data-admin-tabs-url-mode="href"' : '')
            . ' aria-label="'
            . e(t('admin.tabs.aria_sections', 'Admin sections'))
            . '">';
    echo '<div class="admin-tab-list ui-tabs__list" role="tablist">';
    foreach ($tabs as $tab) {
        $tabId = trim((string) ($tab['id'] ?? ''));
        if ($tabId === '') {
            continue;
        }
        $tabLabel = (string) ($tab['label'] ?? $tabId);
        $tabHref = (string) ($tab['href'] ?? '#' . $tabId);
        $disabled = (bool) ($tab['disabled'] ?? false);
        $isActive = !$disabled && $tabId === $resolvedActiveId;
        $controlId = $tabId . '-control';
        echo
            '<a class="admin-tab ui-tabs__item'
                . ($isActive ? ' is-active' : '')
                . '" id="'
                . e($controlId)
                . '"'
                . (
                    $disabled
                        ? ' aria-disabled="true"'
                        : ' href="' . e($tabHref) . '"'
                )
                . ' role="tab" aria-controls="'
                . e($tabId)
                . '" aria-selected="'
                . ($isActive ? 'true' : 'false')
                . '" tabindex="'
                . ($isActive ? '0' : '-1')
                . '" data-admin-tab-target="'
                . e($tabId)
                . '">';
        echo '<span>' . e($tabLabel) . '</span>';
        if (
            array_key_exists('badge', $tab)
            && $tab['badge'] !== null
            && $tab['badge'] !== ''
        ) {
            echo
                '<span class="ui-chip-badge admin-tab-badge" data-ui-state="neutral">'
                    . e((string) $tab['badge'])
                    . '</span>';
        }
        echo '</a>';
    }
    echo '</div></nav>';
}

/**
 * Render one Admin tab panel.
 *
 * Used by server-rendered view helpers.
 *
 * @param string $id Identifier value.
 * @param string $contentHtml Content html HTML markup.
 * @param bool $active Active value.
 * @param string $surfaceClass Presentation classes selected by the workspace; defaults to the legacy panel class.
 * @return void Emits the panel section and its prepared HTML.
 */
function view_render_admin_tab_panel(
    string $id,
    string $contentHtml,
    bool $active = false,
    string $surfaceClass = 'panel',
): void {
    $controlId = $id . '-control';
    echo
        '<section class="' . e($surfaceClass) . ' admin-tab-panel'
            . ($active ? ' is-active' : '')
            . '" id="'
            . e($id)
            . '" role="tabpanel" aria-labelledby="'
            . e($controlId)
            . '" data-admin-tab-panel>';
    echo $contentHtml;
    echo '</section>';
}

/**
 * Render one reusable admin subtab control row.
 *
 * Subtabs are intentionally separate from the top-level Admin tabs. They do not
 * own the browser URL hash and can therefore be nested inside normal tab panels
 * without fighting the parent tab state. Callers should keep ids unique inside
 * the page and render matching panels with view_render_admin_subtab_panel().
 *
 * @param list<array{id:string,label?:string,active?:bool,badge?:string|int|null,icon?:string}> $tabs Prepared subtab labels and optional decorative icon identifiers.
 * @param string $activeId Preferred active subtab id. The first subtab is used when empty.
 * @param string $ariaLabel Accessible label for this subtab group.
 * @return void Emits escaped labels and fixed decorative SVG for recognized icons.
 */
function view_render_admin_subtabs(
    array $tabs,
    string $activeId = '',
    string $ariaLabel = '',
): void {
    $resolvedActiveId = $activeId;
    if ($resolvedActiveId === '') {
        foreach ($tabs as $tab) {
            if (!empty($tab['active']) && !empty($tab['id'])) {
                $resolvedActiveId = (string) $tab['id'];
                break;
            }
        }
    }
    if ($resolvedActiveId === '' && isset($tabs[0]['id'])) {
        $resolvedActiveId = (string) $tabs[0]['id'];
    }

    $resolvedAriaLabel = $ariaLabel !== ''
        ? $ariaLabel
        : t('admin.subtabs.aria_sections', 'Admin subsection tabs');
    echo
        '<nav class="admin-subtabs ui-tabs ui-tabs--nested" data-admin-subtabs aria-label="'
            . e($resolvedAriaLabel)
            . '">';
    echo '<div class="admin-subtab-list ui-tabs__list" role="tablist">';
    foreach ($tabs as $tab) {
        $tabId = trim((string) ($tab['id'] ?? ''));
        if ($tabId === '') {
            continue;
        }
        $tabLabel = (string) ($tab['label'] ?? $tabId);
        $isActive = $tabId === $resolvedActiveId;
        $controlId = $tabId . '-control';
        echo
            '<button type="button" class="admin-subtab ui-tabs__item'
                . ($isActive ? ' is-active' : '')
                . '" id="'
                . e($controlId)
                . '" role="tab" aria-controls="'
                . e($tabId)
                . '" aria-selected="'
                . ($isActive ? 'true' : 'false')
                . '" tabindex="'
                . ($isActive ? '0' : '-1')
                . '" data-admin-subtab-target="'
                . e($tabId)
                . '">';
        echo
            '<span>'
                . view_admin_menu_icon((string) ($tab['icon'] ?? ''))
                . e($tabLabel)
                . '</span>';
        if (
            array_key_exists('badge', $tab)
            && $tab['badge'] !== null
            && $tab['badge'] !== ''
        ) {
            echo
                '<span class="ui-chip-badge admin-subtab-badge" data-ui-state="neutral">'
                    . e((string) $tab['badge'])
                    . '</span>';
        }
        echo '</button>';
    }
    echo '</div></nav>';
}

/**
 * Render one reusable admin subtab panel.
 *
 * Panels are left visible in the server-rendered response. The browser module
 * hides inactive panels after binding, preserving full form usability when
 * JavaScript is unavailable or a future admin screen opts out of scripting.
 *
 * @param string $id Panel id referenced by the matching subtab.
 * @param string $contentHtml Trusted admin HTML rendered by the caller.
 * @param bool $active Whether the panel should start selected.
 * @return void Emits the panel section and its prepared HTML.
 */
function view_render_admin_subtab_panel(
    string $id,
    string $contentHtml,
    bool $active = false,
): void {
    $controlId = $id . '-control';
    echo
        '<section class="admin-subtab-panel'
            . ($active ? ' is-active' : '')
            . '" id="'
            . e($id)
            . '" role="tabpanel" aria-labelledby="'
            . e($controlId)
            . '" data-admin-subtab-panel>';
    echo $contentHtml;
    echo '</section>';
}

/**
 * Handle view render admin feature flag.
 *
 * Used by server-rendered view helpers.
 *
 * @param bool $enabled Enabled flag.
 * @param string $symbolHtml Symbol html HTML markup.
 * @param string $label Label value.
 * @return string Text result for the caller.
 */
function view_render_admin_feature_flag(
    bool $enabled,
    string $symbolHtml,
    string $label,
): string {
    if (!$enabled) {
        return '';
    }
    return (
        '<span class="admin-flag is-enabled" title="'
            . e($label)
            . '" aria-label="'
            . e($label)
            . '">'
            . $symbolHtml
            . '</span>'
    );
}

/**
 * Render the thumbnail maintenance notice when repairs are needed.
 *
 * Used by server-rendered view helpers.
 *
 * @param array{images_with_missing:int,missing_variants:int,limited:bool} $summary Prepared thumbnail maintenance totals.
 * @return void Emits a notice unless it has no findings or was dismissed.
 */
function view_render_admin_thumbnail_maintenance_notice(array $summary): void
{
    if (($summary['images_with_missing'] ?? 0) <= 0) {
        return;
    }

    if (thumbnail_maintenance_notice_is_dismissed($summary)) {
        return;
    }

    echo '<div class="notice admin-thumbnail-maintenance-notice">';
    echo '<div class="admin-thumbnail-maintenance-copy">';
    if (($summary['images_with_missing'] ?? 0) > 0) {
        echo
            '<strong>'
                . e(t(
                    'admin.thumbnails.maintenance_required',
                    'Thumbnail maintenance required.',
                ))
                . '</strong> ';
        echo
            e(t(
                'admin.thumbnails.missing_images_value',
                '{count} image(s) are missing optimized thumbnails or have stale thumbnail files.',
                ['count' => (string) $summary['images_with_missing']],
            )) . ' ';
        echo
            e(t(
                'admin.thumbnails.missing_variants_value',
                '{count} thumbnail variant(s) need to be created.',
                ['count' => (string) $summary['missing_variants']],
            )) . ' ';
        if (!empty($summary['limited'])) {
            echo
                e(t(
                    'admin.thumbnails.limited_scan_value',
                    'Only the first {count} image(s) were checked, so more may be pending.',
                    ['count' => (string) $summary['images_scanned']],
                )) . ' ';
        }
        echo t(
            'admin.thumbnails.public_visitors_do_not_generate',
            'Public visitors will not generate these thumbnails while browsing. Use <strong>Create all thumbnails</strong> in the admin toolbar.',
        );
    }
    if (($summary['webp_skipped'] ?? 0) > 0) {
        echo ($summary['images_with_missing'] ?? 0) > 0 ? '<br>' : '';
        echo e(t(
            'admin.thumbnails.webp_skipped_exif',
            'Some WebP variants are intentionally skipped because the source images contain EXIF metadata and this server cannot preserve EXIF during WebP conversion.',
        ));
    }
    echo '</div>';
    echo
        '<form method="post" action="'
            . e(url_for('admin_dismiss_thumbnail_notice'))
            . '" class="admin-thumbnail-maintenance-dismiss" data-thumbnail-maintenance-form>';
    echo csrf_field();
    echo
        '<input type="hidden" name="thumbnail_inventory_fingerprint" value="'
            . e((string) ($summary['inventory_fingerprint'] ?? ''))
            . '">';
    echo
        '<a class="button secondary ui-button ui-button--secondary" href="'
            . e(url_for('admin_maintenance_center', [
                'tab' => 'tools', 'maintenance_tab' => 'media',
            ])) . '">'
            . e(t(
                'admin.dashboard.thumbnail_maintenance',
                'Thumbnail maintenance',
            ))
            . '</a>';
    echo
        '<button type="submit" class="secondary ui-button ui-button--secondary">'
            . e(t('admin.thumbnails.dismiss_7_days', 'Dismiss for 7 days'))
            . '</button>';
    echo '</form>';
    echo '</div>';
}

/**
 * Render Admin sidebar links from prepared preferences and effective capabilities.
 *
 * Used by server-rendered view helpers.
 *
 * @param string $currentPage Normalized Admin route used for link selection.
 * @param array{update_pending?:bool,update_label?:string,feature_enabled?:array<string,bool>,admin_legacy_upload_navigation_enabled?:bool,theme_widgets_active?:bool,support_access?:bool} $model Controller-prepared preferences, effective capabilities and temporary-access state.
 * @return void Outputs grouped navigation and localized browser controls without
 * reading feature, storage or setting policy.
 */
function view_render_admin_sidebar(string $currentPage, array $model = []): void
{
    echo
        '<aside class="admin-sidebar" data-admin-navigation aria-label="'
            . e(t('admin.menu.aria_navigation', 'Admin navigation'))
            . '">';
    echo
        '<div class="admin-sidebar-header ui-surface ui-surface--subtle">'
            . '<span class="admin-sidebar-title">'
            . e(t('admin.menu.title', 'Admin'))
            . '</span>';
    echo '<button type="button" class="admin-navigation-toggle ui-button ui-button--quiet" '
        . 'data-admin-navigation-toggle hidden '
        . 'aria-controls="admin-navigation-links" '
        . 'data-collapse-label="'
        . e(t('admin.menu.collapse', 'Collapse menu'))
        . '" data-expand-label="'
        . e(t('admin.menu.expand', 'Expand menu'))
        . '" data-open-label="'
        . e(t('admin.menu.open', 'Open Admin menu'))
        . '" data-close-label="'
        . e(t('admin.menu.close', 'Close Admin menu')) . '">';
    echo '<svg class="admin-navigation-chevron" width="16" height="16" '
        . 'viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" '
        . 'stroke-linejoin="round" aria-hidden="true" focusable="false">'
        . '<path d="m13 7-5 5 5 5m6-10-5 5 5 5"/></svg>';
    echo '<svg class="admin-navigation-hamburger" width="16" height="16" '
        . 'viewBox="0 0 24 24" fill="none" stroke="currentColor" '
        . 'stroke-width="1.7" stroke-linecap="round" '
        . 'aria-hidden="true" focusable="false">'
        . '<path d="M4 6h16M4 12h16M4 18h16"/></svg>';
    echo '<span class="admin-navigation-mobile-label">'
        . e(t('admin.menu.mobile', 'Admin menu'))
        . '</span></button></div>';
    echo '<div class="admin-navigation-links ui-surface ui-surface--translucent ui-surface--elevated"'
        . ' id="admin-navigation-links">';
    foreach (view_admin_menu_structure($model) as $groupIndex => $group) {
        echo '<section class="admin-menu-group">';
        echo '<h2 id="admin-menu-group-' . e((string) $groupIndex) . '">'
            . e((string) $group['label']) . '</h2>';
        echo '<nav class="admin-menu-links ui-navigation" aria-labelledby="admin-menu-group-'
            . e((string) $groupIndex) . '">';
        foreach ((array) $group['items'] as $item) {
            if (
                !empty($model['support_access'])
                && !empty($item['permanent_only'])
            ) {
                continue;
            }
            $featureKey = (string) ($item['feature'] ?? '');
            $featureStates = is_array($model['feature_enabled'] ?? null)
                ? $model['feature_enabled']
                : [];
            $featureEnabled =
                $featureKey === '' || !empty($featureStates[$featureKey]);
            if (!$featureEnabled) {
                continue;
            }
            $activeClass = view_admin_menu_item_is_active($item, $currentPage)
                ? ' is-active'
                : '';
            $highlightClass = !empty($item['highlight'])
                ? ' is-update-pending'
                : '';
            echo
                '<a class="admin-menu-link ui-navigation__link'
                    . e($activeClass . $highlightClass)
                    . '" href="'
                    . e((string) $item['url'])
                    . '" title="' . e((string) $item['label']) . '"'
                    . ($activeClass !== '' ? ' aria-current="page"' : '')
                    . '>'
                    . view_admin_menu_icon((string) ($item['icon'] ?? ''))
                    . '<span class="admin-menu-label">'
                    . e((string) $item['label'])
                    . '</span></a>';
        }
        echo '</nav></section>';
    }
    echo '</div></aside>';
}

/**
 * Render a notice when the signed-in administrator has no recovery email.
 *
 * Used by server-rendered view helpers.
 *
 * @param array{id?:int|string,email?:string|null,role?:string,
 *     support_access?:bool}|null $user Signed-in administrator, or no identity.
 * @param string $currentPage Current route used to omit authentication pages.
 * @param string $accountUrl Controller-prepared account email destination; an
 *     empty value suppresses the notice when email storage is unavailable.
 * @return void Emits the notice when applicable.
 */
function view_render_missing_admin_email_notice(
    ?array $user,
    string $currentPage,
    string $accountUrl,
): void {
    if (
        !$user
        || $accountUrl === ''
        || ($user['role'] ?? '') !== 'admin'
        || !empty($user['support_access'])
        || $currentPage === 'admin_login'
        || $currentPage === 'admin_logout'
        || $currentPage === 'setup'
    ) {
        return;
    }
    if (trim((string) ($user['email'] ?? '')) !== '') {
        return;
    }

    echo '<div class="notice admin-account-notice" role="status">';
    echo
        '<strong>'
            . e(t(
                'admin.account.notice_recovery_email_missing_title',
                'Recovery email missing.',
            ))
            . '</strong> ';
    echo e(t(
        'admin.account.notice_recovery_email_missing_body',
        'Add an email address to your account so username-or-email login works and the app is ready for future account recovery.',
    ));
    echo
        ' <a class="ui-button" href="'
            . e($accountUrl)
            . '">'
            . e(t(
                'admin.account.open_account_settings',
                'Open account settings',
            ))
            . '</a>';
    echo '</div>';
}
