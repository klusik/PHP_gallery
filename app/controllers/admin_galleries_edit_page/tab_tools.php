<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_galleries_edit_page/tab_tools.php
 * Module Type: Controller
 *
 * Purpose:
 *   Renders the Organizer, File renamer, and API tabs of the gallery editor.
 *
 * Responsibilities:
 *   - Delegate the metadata organizer and media renamer panels to their owners
 *   - Present upload API keys, AI reprocessing, and gallery transfer tools
 *   - Hide each tool whose global feature flag is disabled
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
 *   - Loaded by app/controllers/admin_galleries_edit_page.php; do not require this file directly.
 *   - These tabs render after the shared editor form is closed.
 *   - Keep comments and docstrings intact when modifying this file.
 *
 * Last Updated:
 *   2026-09-06
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use function Gallery\Core\render_admin_tab_panel;
use function Gallery\Views\view_render_admin_tab_panel;
use function Gallery\Core\url_for;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Services\t;
use function Gallery\Views\view_render_admin_gallery_advanced_tools;
use function Gallery\Views\view_render_admin_upload_automation_manager_action;

/**
 * Render the metadata Organizer tab panel.
 *
 * @param array<string, mixed> $gallery Gallery row being edited.
 * @param string $activeEditTab Currently selected editor tab.
 * @return void Render the Organizer panel when its feature is enabled.
 */
function admin_edit_gallery_render_organizer_tab(
    array $gallery,
    string $activeEditTab,
): void {
    if (!feature_capability_effective_enabled('metadata_organizer')) {
        return;
    }
    ob_start();
    render_admin_gallery_metadata_organizer_panel($gallery);
    view_render_admin_tab_panel(
        'admin-edit-organizer',
        (string) ob_get_clean(),
        $activeEditTab === 'admin-edit-organizer',
        'ui-surface ui-surface--flat',
    );
}

/**
 * Render the File renamer tab panel when the feature is enabled.
 *
 * @param array<string, mixed> $gallery Gallery row being edited.
 * @param string $activeEditTab Currently selected editor tab.
 * @param array<string, mixed> $capabilities Resolved editor capabilities.
 * @param bool $deferred Whether the drawer defers its image-dependent renaming plan until requested.
 * @return void Render the plan or its demand-load placeholder.
 */
function admin_edit_gallery_render_renamer_tab(
    array $gallery,
    string $activeEditTab,
    array $capabilities,
    bool $deferred = false,
): void {
    if (!$capabilities['media_renamer_feature_enabled']) {
        return;
    }
    ob_start();
    if ($deferred) {
        \Gallery\Views\view_render_admin_gallery_tool_placeholder([
            'endpoint' => url_for('admin_edit_gallery', [
                'id' => (int) $gallery['id'],
                'tab' => 'admin-edit-renamer',
            ]),
            'label' => t(
                'admin.gallery_editor.images_preparing',
                'Preparing photos…',
            ),
        ]);
    } elseif (function_exists(
        'Gallery\\Controllers\\render_admin_media_renamer_gallery_panel',
    )) {
        render_admin_media_renamer_gallery_panel($gallery);
    }
    view_render_admin_tab_panel(
        'admin-edit-renamer',
        (string) ob_get_clean(),
        $activeEditTab === 'admin-edit-renamer',
        'ui-surface ui-surface--flat',
    );
}

/**
 * Render the API tab panel with upload keys, AI reset, and transfer tools.
 *
 * @param array<string, mixed> $gallery Gallery row being edited.
 * @param string $activeEditTab Currently selected editor tab.
 * @param array<string, mixed> $capabilities Resolved editor capabilities.
 * @return void Render the API tab.
 */
function admin_edit_gallery_render_api_tab(
    array $gallery,
    string $activeEditTab,
    array $capabilities,
): void {
    ob_start();
    if ($capabilities['upload_api_feature_enabled']) {
        render_admin_gallery_upload_automation_panel(
            $gallery,
            'admin-edit-api',
        );
    }
    ob_start();
    render_admin_gallery_ai_reprocess_panel($gallery);
    if ($capabilities['gallery_migration_feature_enabled']) {
        render_admin_gallery_migration_panel($gallery);
    }
    if ($capabilities['upload_api_feature_enabled']) {
        view_render_admin_upload_automation_manager_action([
            'href' => url_for('admin_api_manager'),
            'label' => t(
                'admin.upload_automation.open_manager',
                'Open API manager',
            ),
        ]);
    }
    $advancedTools = (string) ob_get_clean();
    if (trim($advancedTools) !== '') {
        view_render_admin_gallery_advanced_tools(
            t('admin.gallery_editor.advanced_api_tools', 'Advanced API tools'),
            $advancedTools,
        );
    }
    render_admin_tab_panel(
        'admin-edit-api',
        (string) ob_get_clean(),
        $activeEditTab === 'admin-edit-api',
    );
}
