<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/controllers/admin_theme.php
 * Module Type: Controller
 *
 * Purpose:
 *   Loads focused Theme controller modules and coordinates the Theme request lifecycle.
 *
 * Responsibilities:
 *   - Validate and route incoming request data
 *   - Call service-layer functions where possible
 *   - Return redirects, rendered views, or HTTP responses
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

namespace Gallery\Controllers;

use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Services\feature_capability_effective_enabled;
use function Gallery\Views\view_render_admin_component_catalog;

require_once __DIR__ . '/admin_theme_actions.php';
require_once __DIR__ . '/admin_theme_appearance.php';
require_once __DIR__ . '/admin_theme_media.php';
require_once __DIR__ . '/admin_theme_layout.php';
require_once __DIR__ . '/admin_theme_language.php';
require_once __DIR__ . '/admin_theme_custom_css.php';
require_once __DIR__ . '/admin_theme_page.php';
require_once __DIR__ . '/admin_public_widgets.php';

/**
 * Render and process visual theme settings.
 * @return void Applies isolated Admin actions or renders the configured Theme view.
 */
function cms_admin_theme(): void
{
    require_admin();
    if (array_key_exists('components', $_GET)) {
        if (request_method() !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            return;
        }
        $palette = match ($_GET['palette'] ?? '') {
            'light' => 'light',
            'dark' => 'dark',
            default => 'active',
        };
        view_render_admin_component_catalog($palette);
        return;
    }
    if (
        ($_GET['widgets'] ?? null) === '1'
        || array_key_exists('widget_action', $_POST)
    ) {
        cms_admin_public_widgets();
        return;
    }

    // $gpsMapsFeatureEnabled stores whether GPS-related theme controls should be visible and saved.
    $gpsMapsFeatureEnabled =
        !function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        ) || feature_capability_effective_enabled('gallery_maps');
    // $lightboxModesFeatureEnabled stores whether lightbox browsing-mode theme controls should be visible and saved.
    $lightboxModesFeatureEnabled =
        !function_exists(
            'Gallery\\Services\\feature_capability_effective_enabled',
        ) || feature_capability_effective_enabled('lightbox_modes');

    if (isset($_GET['download_language_pack'])) {
        admin_theme_download_language_pack();
        return;
    }

    if (request_method() === 'POST') {
        admin_theme_process_post(
            $gpsMapsFeatureEnabled,
            $lightboxModesFeatureEnabled,
        );
        return;
    }

    render_admin_theme_page(
        $gpsMapsFeatureEnabled,
        $lightboxModesFeatureEnabled,
    );
}
