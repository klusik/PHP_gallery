<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 *
 * File: app/views/admin_integrity.php
 * Module Type: View
 *
 * Purpose:
 *   Renders system-integrity summaries and the full Admin integrity page.
 *
 * Responsibilities:
 *   - Render dashboard integrity summary and detailed path lists
 *   - Render the manual integrity-check page from controller-prepared state
 *
 * Author:
 *   Rudolf Klusal
 *
 * Notes:
 *   - Keep comments and docstrings intact when modifying this file.
 *   - Integrity checks, logging, request handling, URL generation, and CSRF issuance stay in the controller.
 *
 * Last Updated:
 *   2026-09-13
 */

declare(strict_types=1);

namespace Gallery\Views;

use function Gallery\Core\e;
use function Gallery\Core\render_footer;
use function Gallery\Core\render_header;
use function Gallery\Services\t;

/**
 * Render a titled list of integrity paths.
 *
 * @param string $title Heading for the path list.
 * @param list<string> $paths Integrity paths to display.
 * @return void Emits the heading and path list or its empty state.
 */
function view_render_admin_integrity_path_list(
    string $title,
    array $paths,
): void {
    echo '<h3>' . e($title) . '</h3>';
    if (!$paths) {
        echo
            '<p class="muted">'
                . e(t('admin.integrity.none', 'None.'))
                . '</p>';
        return;
    }
    echo '<ul>';
    foreach ($paths as $path) {
        echo '<li><code>' . e((string) $path) . '</code></li>';
    }
    echo '</ul>';
}

/**
 * Render the full Admin integrity page.
 *
 * @param array<string,mixed> $viewModel Controller-prepared status, action
 *     URLs, CSRF markup, and completion state.
 * @return void Emits the integrity page.
 */
function view_render_admin_integrity_page(array $viewModel): void
{
    $status = (array) ($viewModel['status'] ?? []);
    render_header(t('admin.integrity.title', 'System integrity'));
    echo
        '<header class="admin-workspace-header"><h1>'
            . e(t('admin.integrity.title', 'System integrity'))
            . '</h1><nav class="nav"><a class="ui-button ui-button--secondary" href="'
            . e((string) ($viewModel['dashboard_url'] ?? ''))
            . '">'
            . e(t('admin.common.back_to_dashboard', 'Back to dashboard'))
            . '</a>';
    echo
        '<form method="post" action="'
            . e((string) ($viewModel['check_url'] ?? ''))
            . '" class="inline-action-form">'
            . (string) ($viewModel['csrf_html'] ?? '')
            . '<button type="submit" class="ui-button">'
            . e(t('admin.integrity.check_now', 'Check now'))
            . '</button></form></nav></header>';
    if (!empty($viewModel['checked'])) {
        echo
            '<div class="ui-feedback ui-feedback--notice" data-ui-state="success" role="status">'
                . e(t(
                    'admin.integrity.completed',
                    'Integrity check completed.',
                ))
                . '</div>';
    }
    echo
        '<section class="ui-surface admin-integrity-panel"><h2>'
            . e(t('admin.integrity.status_value', 'Status: {status}', [
                'status' => (string) ($viewModel['status_label'] ?? ''),
            ]))
            . '</h2>';
    echo
        '<p><strong>'
            . e(t('admin.integrity.manifest_version', 'Manifest version'))
            . ':</strong> '
            . e((string) ($status['version'] ?? ''))
            . '</p><p><strong>'
            . e(t('admin.integrity.last_checked', 'Last checked'))
            . ':</strong> '
            . e((string) ($status['checked_at_iso'] ?? ''))
            . '</p>';
    if (!empty($status['manifest_error'])) {
        echo
            '<p class="ui-feedback ui-feedback--notice" data-ui-state="error">'
                . e((string) $status['manifest_error'])
                . '</p>';
    }
    view_render_admin_integrity_path_list(
        t('admin.integrity.modified_core_files', 'Modified core files'),
        (array) ($status['modified'] ?? []),
    );
    view_render_admin_integrity_path_list(
        t('admin.integrity.missing_core_files', 'Missing core files'),
        (array) ($status['missing'] ?? []),
    );
    view_render_admin_integrity_path_list(
        t('admin.integrity.unknown_core_files', 'Unknown core-like files'),
        (array) ($status['unknown'] ?? []),
    );
    echo
        '<p class="muted">'
            . e(t(
                'admin.integrity.ignored_folders',
                'Ignored folders include cache, galleries, custom CSS, local config, and common hosting/runtime files.',
            ))
            . '</p></section>';
    render_footer();
}
